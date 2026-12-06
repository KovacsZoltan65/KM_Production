<?php

use App\Enums\WarrantyClassification;
use App\Enums\WarrantyDurationUnit;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\ProductHandoverEvidence;
use App\Models\ProductWarrantyRule;
use App\Models\RepairCommand;
use App\Models\RepairOrder;
use App\Models\RepairRequest;
use App\Models\RepairStatusHistory;
use App\Models\User;
use App\Models\WarrantyAssessment;
use App\Services\Admin\RmaService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Support\RmaServiceFixture;

// Real root commits, fresh guarded database per test; no enclosing test transaction.
beforeEach(function (): void {
    RefreshDatabaseState::$migrated = false;
    Artisan::call('migrate:fresh', ['--seeder' => RolesAndPermissionsSeeder::class]);
});

it('commits a multi-serial case with stable server numbers histories trigger claims and immutable audit', function (): void {
    $f = new RmaServiceFixture;
    $second = $f->secondSerial();
    $before = $f->data->serial->fresh()?->getAttributes();
    $service = app(RmaService::class);
    $members = [$f->member($second), $f->member()];
    $result = $service->openCase("Key\0\xFF", $f->data->owner->id, 'Reporter', ['email' => 'fixture'], $members);
    $replay = $service->openCase("Key\0\xFF", $f->data->owner->id, 'Reporter', ['email' => 'fixture'], array_reverse($members));
    expect($replay)->toBe($result)->and($result['number'])->toMatch('/^RMA-[0-9A-HJKMNP-TV-Z]{26}$/')
        ->and(RepairOrder::count())->toBe(2)->and(DB::table('active_repair_claims')->count())->toBe(2)
        ->and(RepairStatusHistory::count())->toBe(3)->and(DB::table('activity_log')->where('log_name', 'rma')->count())->toBe(1)
        ->and(DB::transactionLevel())->toBe(0)->and(DB::getPdo()->inTransaction())->toBeFalse()
        ->and($f->data->serial->fresh()?->getAttributes())->toBe($before)
        ->and(DB::table('stock_movements')->count())->toBe(0);
    foreach (RepairOrder::all() as $order) {
        expect($order->work_order_number)->toMatch('/^RWO-[0-9A-HJKMNP-TV-Z]{26}$/')
            ->and($order->execution_status->value)->toBe('awaiting_receipt');
    }
    $request = RepairRequest::findOrFail($result['id']);
    expect($request->created_by)->toBe($f->data->actor->id)->and($request->creator_employee_id)->toBe($f->data->employee->id)
        ->and($request->reporter_employee_id)->toBeNull()->and($request->reporter_name)->toBe('Reporter');
    $audit = DB::table('activity_log')->where('log_name', 'rma')->first();
    expect((int) $audit->causer_id)->toBe($f->data->actor->id)->and((int) $audit->subject_id)->toBe($request->id)
        ->and(json_decode($audit->properties, true)['command_id'])->toBe(RepairCommand::firstOrFail()->id);
    expect(fn () => DB::table('activity_log')->where('id', $audit->id)->update(['description' => 'forged']))->toThrow(QueryException::class);
});

it('rejects reused identities with different payloads or actors and rechecks authorization on replay', function (): void {
    $f = new RmaServiceFixture;
    $f->open();
    expect(fn () => app(RmaService::class)->openCase('open', $f->data->owner->id, 'Changed reporter', ['phone' => 'fixture'], [$f->member()]))->toThrow(DomainException::class);
    $other = User::factory()->create();
    Employee::factory()->create(['user_id' => $other->id, 'is_active' => true, 'left_at' => null]);
    $other->givePermissionTo('repair-requests.create');
    Auth::login($other);
    expect(fn () => $f->open())->toThrow(DomainException::class);
    Auth::login($f->data->actor);
    $f->data->actor->revokePermissionTo('repair-requests.create');
    expect(fn () => $f->open())->toThrow(AuthorizationException::class);
    expect(RepairCommand::count())->toBe(1)->and(RepairRequest::count())->toBe(1);
});

it('rejects unauthenticated inactive departed and unauthorized actors before command persistence', function (string $kind): void {
    $f = new RmaServiceFixture;
    match ($kind) {
        'guest' => Auth::logout(),
        'inactive' => $f->data->employee->update(['is_active' => false]),
        'departed' => $f->data->employee->update(['left_at' => '2020-01-01']),
        'permission' => $f->data->actor->revokePermissionTo('repair-requests.create'),
        'no_employee' => $f->data->employee->delete(),
        default => throw new InvalidArgumentException,
    };
    expect(fn () => $f->open())->toThrow(AuthorizationException::class)
        ->and(RepairCommand::count())->toBe(0);
})->with(['guest', 'inactive', 'departed', 'permission', 'no_employee']);

it('rejects invalid origin owner serial QC and claim conflicts atomically', function (string $kind): void {
    $f = new RmaServiceFixture;
    match ($kind) {
        'serial' => $f->data->serial->update(['serial_number' => 'Changed identity']),
        'origin' => $f->data->origin->update(['status' => 'planned']),
        'owner' => $f->data->origin->customerOrderItem?->customerOrder?->update(['customer_id' => Customer::factory()->create()->id]),
        'QC' => DB::table('quality_checks')->update(['result' => 'rejected']),
        'claim' => $f->open('first'),
        default => throw new InvalidArgumentException,
    };
    $member = $f->member();
    if ($kind === 'serial') {
        $member['serial_number'] = 'Invalid identity';
    }
    expect(fn () => app(RmaService::class)->openCase('negative', $f->data->owner->id, 'Reporter', [], [$member]))->toThrow(DomainException::class);
    expect(RepairCommand::count())->toBe($kind === 'claim' ? 1 : 0)
        ->and(RepairRequest::count())->toBe($kind === 'claim' ? 1 : 0);
})->with(['serial', 'origin', 'owner', 'QC', 'claim']);

it('rejects payload actor injection and duplicate serials', function (): void {
    $f = new RmaServiceFixture;
    expect(fn () => app(RmaService::class)->openCase('inject', $f->data->owner->id, 'Reporter', [], [$f->member() + ['actor_id' => 999]]))->toThrow(ValidationException::class)
        ->and(fn () => app(RmaService::class)->openCase('duplicate', $f->data->owner->id, 'Reporter', [], [$f->member(), $f->member()]))->toThrow(ValidationException::class)
        ->and(RepairCommand::count())->toBe(0);
});

it('allocates rule versions independently of effective-date ordering and replays without another audit', function (): void {
    $f = new RmaServiceFixture;
    $service = app(RmaService::class);
    $first = $service->publishRule('future', $f->data->serial->item_id, CarbonImmutable::parse('2030-01-01', 'UTC'), 2, WarrantyDurationUnit::Year, 'Future');
    $second = $f->rule();
    expect($first['version'])->toBe(1)->and($second['version'])->toBe(2)
        ->and($service->applicableRule($f->data->serial->item_id, CarbonImmutable::parse('2026-02-01', 'UTC'))?->id)->toBe($second['id'])
        ->and($service->applicableRule($f->data->serial->item_id, CarbonImmutable::parse('2020-01-01', 'UTC')))->toBeNull()
        ->and($f->rule())->toBe($second)->and(ProductWarrantyRule::count())->toBe(2)
        ->and(DB::table('activity_log')->where('log_name', 'rma')->count())->toBe(2)
        ->and(RepairStatusHistory::count())->toBe(0);
});

it('preserves verified handover history and rejects stale corrections and damaged evidence', function (): void {
    $f = new RmaServiceFixture;
    $first = $f->handover();
    $second = $f->handover('correction', $first['id']);
    expect(ProductHandoverEvidence::findOrFail($second['id'])->supersedes_evidence_id)->toBe($first['id'])
        ->and(ProductHandoverEvidence::count())->toBe(2);
    expect(fn () => $f->handover('stale', $first['id']))->toThrow(DomainException::class);
    $document = $f->document();
    Storage::disk('rma_service_test')->put((string) $document->path, 'tampered');
    expect(fn () => app(RmaService::class)->recordHandover('damaged', $f->data->serial->id, $f->data->owner->id, CarbonImmutable::parse('2026-01-31', 'UTC'), 'Proof', $document->id))->toThrow(DomainException::class, 'checksum');
    expect(RepairCommand::count())->toBe(2);
});

it('records manual assessment versions with snapshots inclusive microseconds and typed override authority', function (): void {
    $f = new RmaServiceFixture;
    $opened = $f->open();
    $order = RepairOrder::firstOrFail();
    $rule = $f->rule();
    $evidence = $f->handover();
    $service = app(RmaService::class);
    $pending = $service->assessWarranty('pending', $order->id, WarrantyClassification::PendingAssessment, 'Awaiting proof');
    $nonWarranty = $service->assessWarranty('manual', $order->id, WarrantyClassification::NonWarranty, 'Manual damage finding', $evidence['id'], $rule['id']);
    $document = $f->document();
    $overridden = $service->assessWarranty('override', $order->id, WarrantyClassification::Warranty, 'Authorized decision', $evidence['id'], $rule['id'], 'Contract exception', $document->id);
    expect($pending['classification'])->toBe('pending_assessment')->and($nonWarranty['classification'])->toBe('non_warranty')
        ->and($overridden['version'])->toBe(3)->and(WarrantyAssessment::count())->toBe(3);
    $assessment = WarrantyAssessment::findOrFail($overridden['id']);
    expect($assessment->warranty_start?->format('Y-m-d H:i:s.u'))->toBe('2026-01-31 10:30:00.123456')
        ->and($assessment->warranty_end?->format('Y-m-d H:i:s.u'))->toBe('2027-01-31 10:30:00.123456')
        ->and($assessment->assessed_by)->toBe($f->data->actor->id)
        ->and($assessment->rule_snapshot['version'])->toBe(1);
    $history = RepairStatusHistory::where('command_id', $assessment->command_id)->firstOrFail();
    expect($history->authorization_document_id)->toBe($document->id)->and($history->repair_order_id)->toBe($order->id)
        ->and($history->actor_id)->toBe($assessment->assessed_by)->and($history->from_state)->toBe('non_warranty')
        ->and($history->metadata['assessment_id'])->toBe($assessment->id);
    expect($service->assessWarranty('override', $order->id, WarrantyClassification::Warranty, 'Authorized decision', $evidence['id'], $rule['id'], 'Contract exception', $document->id))->toBe($overridden);
    expect($opened['id'])->toBe($order->repairRequestItem?->repair_request_id);
});

it('requires pending without proof and prevents unauthorized override and mismatched references', function (): void {
    $f = new RmaServiceFixture;
    $f->open();
    $order = RepairOrder::firstOrFail();
    $service = app(RmaService::class);
    expect(fn () => $service->assessWarranty('missing', $order->id, WarrantyClassification::Warranty, 'Missing proof'))->toThrow(DomainException::class);
    $f->data->actor->revokePermissionTo('repair-orders.warranty-override');
    expect(fn () => $service->assessWarranty('denied', $order->id, WarrantyClassification::Warranty, 'Override', null, null, 'Reason', $f->document()->id))->toThrow(AuthorizationException::class);
    expect(fn () => $service->assessWarranty('wrong', $order->id, WarrantyClassification::PendingAssessment, 'Wrong tuple', 999, 999))->toThrow(DomainException::class)
        ->and(WarrantyAssessment::count())->toBe(0)->and(RepairCommand::count())->toBe(1);
});

it('preserves domain guards for super-admin actors', function (): void {
    $f = new RmaServiceFixture;
    $f->data->actor->assignRole('super-admin');
    $f->data->origin->update(['status' => 'planned']);
    expect(fn () => $f->open())->toThrow(DomainException::class)
        ->and(RepairCommand::count())->toBe(0);
    $f->data->employee->update(['is_active' => false]);
    expect(fn () => $f->open())->toThrow(AuthorizationException::class);
});

it('persists inclusive warranty support at database microsecond precision without choosing classification', function (int $offset, bool $within): void {
    $f = new RmaServiceFixture;
    $f->open();
    $rule = $f->rule();
    $evidence = $f->handover();
    $order = RepairOrder::firstOrFail();
    $instant = CarbonImmutable::parse('2027-01-31 10:30:00.123456', 'UTC')->addMicroseconds($offset);
    CarbonImmutable::setTestNow($instant);
    try {
        $result = app(RmaService::class)->assessWarranty('boundary', $order->id, WarrantyClassification::NonWarranty, 'Manual damage finding', $evidence['id'], $rule['id']);
        $assessment = WarrantyAssessment::findOrFail($result['id']);
        expect($assessment->rule_snapshot['within_calculated_period'])->toBe($within)
            ->and($assessment->classification)->toBe(WarrantyClassification::NonWarranty)
            ->and($assessment->assessed_at->format('Y-m-d H:i:s.u'))->toBe($instant->format('Y-m-d H:i:s.u'));
        if (! $within) {
            expect(fn () => app(RmaService::class)->assessWarranty('outside', $order->id, WarrantyClassification::Warranty, 'No authority', $evidence['id'], $rule['id']))->toThrow(DomainException::class, 'override');
        }
    } finally {
        CarbonImmutable::setTestNow();
    }
})->with([[-1, true], [0, true], [1, false]]);

it('retrieves full evidence and assessment history and rejects superseded proof for a final decision', function (): void {
    $f = new RmaServiceFixture;
    $f->open();
    $rule = $f->rule();
    $first = $f->handover();
    $second = $f->handover('correction', $first['id']);
    $order = RepairOrder::firstOrFail();
    $service = app(RmaService::class);
    expect(fn () => $service->assessWarranty('stale-assess', $order->id, WarrantyClassification::Warranty, 'Old proof', $first['id'], $rule['id']))->toThrow(DomainException::class);
    $assessment = $service->assessWarranty('current-assess', $order->id, WarrantyClassification::Warranty, 'Corrected proof', $second['id'], $rule['id']);
    expect($service->handoverHistory($f->data->serial->id)->modelKeys())->toBe([$first['id'], $second['id']])
        ->and($service->assessmentHistory($order->id)->modelKeys())->toBe([$assessment['id']]);
});

it('retrieves exact case and order identities and scoped typed history without writes or transactions', function (): void {
    $f = new RmaServiceFixture;
    $first = $f->open();
    $second = app(RmaService::class)->openCase('second-read-case', $f->data->owner->id, 'Reporter', [], [$f->member($f->secondSerial())]);
    $service = app(RmaService::class);
    $caseId = (int) $first['id'];
    $orderId = (int) $first['orders'][0]['id'];
    $service->assessWarranty('first-read-history', $orderId, WarrantyClassification::PendingAssessment, 'First order only');
    $service->assessWarranty('second-read-history', (int) $second['orders'][0]['id'], WarrantyClassification::PendingAssessment, 'Unrelated order');
    $counts = [];
    foreach (['repair_commands', 'repair_requests', 'repair_request_items', 'repair_orders', 'active_repair_claims',
        'product_warranty_rules', 'product_handover_evidences', 'warranty_assessments', 'repair_status_histories', 'activity_log'] as $table) {
        $counts[$table] = DB::table($table)->count();
    }
    $writes = new class
    {
        public int $count = 0;
    };
    DB::listen(function ($query) use ($writes): void {
        if (preg_match('/^\s*(insert|update|delete|begin|start transaction)\b/i', $query->sql) === 1) {
            $writes->count++;
        }
    });
    expect($service->getCase($caseId)->id)->toBe($caseId)
        ->and($service->getOrder($orderId)->id)->toBe($orderId)
        ->and($service->caseHistory($caseId)->pluck('repair_request_id')->unique()->all())->toBe([$caseId])
        ->and($service->caseHistory($caseId)->count())->toBe(2)
        ->and($service->caseHistory((int) $second['id'])->pluck('id')->intersect($service->caseHistory($caseId)->pluck('id'))->all())->toBe([])
        ->and($service->orderHistory($orderId)->pluck('repair_order_id')->all())->toBe([$orderId])
        ->and($service->orderHistory($orderId)->first()?->state_dimension->value)->toBe('warranty')
        ->and($writes->count)->toBe(0)->and(DB::transactionLevel())->toBe(0);
    foreach ($counts as $table => $count) {
        expect(DB::table($table)->count())->toBe($count);
    }
    foreach (['getCase', 'caseHistory', 'getOrder', 'orderHistory'] as $method) {
        expect(fn () => $service->$method(PHP_INT_MAX))->toThrow(ModelNotFoundException::class);
    }
});
