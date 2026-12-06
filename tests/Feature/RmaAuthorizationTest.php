<?php

use App\Enums\WarrantyClassification;
use App\Models\Employee;
use App\Models\ProductHandoverEvidence;
use App\Models\ProductWarrantyRule;
use App\Models\RepairCommand;
use App\Models\RepairOrder;
use App\Models\RepairRequest;
use App\Models\User;
use App\Models\WarrantyAssessment;
use App\Policies\ProductHandoverEvidencePolicy;
use App\Policies\ProductWarrantyRulePolicy;
use App\Policies\RepairOrderPolicy;
use App\Policies\RepairRequestPolicy;
use App\Policies\WarrantyAssessmentPolicy;
use App\Services\Admin\RmaService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\RmaServiceFixture;

beforeEach(function (): void {
    RefreshDatabaseState::$migrated = false;
    Artisan::call('migrate:fresh', ['--seeder' => RolesAndPermissionsSeeder::class]);
});

/** @return array<string, int> */
function rmaAuthorizationCounts(): array
{
    $counts = [];
    foreach (['repair_commands', 'repair_requests', 'repair_request_items', 'repair_orders', 'active_repair_claims',
        'product_warranty_rules', 'product_handover_evidences', 'warranty_assessments', 'repair_status_histories', 'activity_log'] as $table) {
        $counts[$table] = DB::table($table)->count();
    }

    return $counts;
}

it('seeds only the accepted first-slice permissions idempotently without ordinary role grants', function (): void {
    $names = ['repair-requests.view', 'repair-requests.create', 'repair-orders.view', 'repair-orders.warranty', 'repair-orders.warranty-override'];
    $before = Permission::orderBy('id')->get()->toArray();
    $roles = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toJson();
    Artisan::call('db:seed', ['--class' => RolesAndPermissionsSeeder::class]);
    expect(Permission::orderBy('id')->get()->toArray())->toBe($before)
        ->and(DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toJson())->toBe($roles)
        ->and(Permission::whereIn('name', $names)->where('guard_name', 'web')->count())->toBe(5);
    foreach (Role::with('permissions')->where('name', '!=', 'super-admin')->get() as $role) {
        expect(array_intersect($names, $role->permissions->pluck('name')->all()))->toBe([]);
    }
    // Warm permission cache before revocation; the standard invalidation must still work.
    $f = new RmaServiceFixture;
    expect(Gate::forUser($f->data->actor)->allows('create', RepairRequest::class))->toBeTrue();
    $f->data->actor->revokePermissionTo('repair-requests.create');
    expect(Gate::forUser($f->data->actor)->allows('create', RepairRequest::class))->toBeFalse();
});

it('discovers the dedicated policies and protects entity reads and immutable operations', function (): void {
    $f = new RmaServiceFixture;
    $f->open();
    $f->rule();
    $evidence = $f->handover();
    $order = RepairOrder::firstOrFail();
    $assessment = app(RmaService::class)->assessWarranty('pending', $order->id, WarrantyClassification::PendingAssessment, 'Awaiting proof');
    foreach ([RepairRequest::class => RepairRequestPolicy::class, RepairOrder::class => RepairOrderPolicy::class,
        ProductWarrantyRule::class => ProductWarrantyRulePolicy::class, ProductHandoverEvidence::class => ProductHandoverEvidencePolicy::class,
        WarrantyAssessment::class => WarrantyAssessmentPolicy::class] as $model => $policy) {
        expect(Gate::getPolicyFor($model))->toBeInstanceOf($policy);
        foreach (['update', 'delete', 'release', 'close', 'execute'] as $ability) {
            expect(method_exists($policy, $ability))->toBeFalse();
        }
    }
    $models = [RepairRequest::firstOrFail(), $order, ProductWarrantyRule::firstOrFail(),
        ProductHandoverEvidence::findOrFail($evidence['id']), WarrantyAssessment::findOrFail($assessment['id'])];
    foreach ($models as $model) {
        expect(Gate::forUser($f->data->actor)->allows('view', $model))->toBeTrue()
            ->and(Gate::forUser($f->data->actor)->allows('update', $model))->toBeFalse()
            ->and(Gate::forUser($f->data->actor)->allows('delete', $model))->toBeFalse();
    }
    expect(Gate::forUser($f->data->actor)->allows('viewHistory', $order))->toBeTrue()
        ->and(Gate::forUser($f->data->actor)->allows('viewHistory', $models[0]))->toBeTrue();
    $f->data->actor->syncPermissions([]);
    foreach ($models as $model) {
        expect(Gate::forUser($f->data->actor)->allows('view', $model))->toBeFalse();
    }
});

it('denies every direct business mutation before side effects when any required permission is absent', function (): void {
    $f = new RmaServiceFixture;
    $f->open();
    $rule = $f->rule();
    $proof = $f->handover();
    $service = app(RmaService::class);
    $order = RepairOrder::firstOrFail();
    $document = $f->document();
    $operations = [
        'case' => [fn () => $f->open('denied'), ['repair-requests.create']],
        'rule' => [fn () => $f->rule('denied'), ['repair-orders.warranty']],
        'handover' => [fn () => $service->recordHandover('denied', $f->data->serial->id, $f->data->owner->id, CarbonImmutable::parse('2026-01-31', 'UTC'), 'Proof', $document->id), ['repair-orders.warranty', 'documents.view']],
        'correction' => [fn () => $service->recordHandover('denied', $f->data->serial->id, $f->data->owner->id, CarbonImmutable::parse('2026-01-31', 'UTC'), 'Proof', $document->id, $proof['id']), ['repair-orders.warranty', 'documents.view']],
        'assessment' => [fn () => $service->assessWarranty('denied', $order->id, WarrantyClassification::Warranty, 'Proof', $proof['id'], $rule['id']),
            ['repair-orders.warranty', 'repair-orders.view', 'repair-requests.view', 'documents.view']],
        'override' => [fn () => $service->assessWarranty('denied', $order->id, WarrantyClassification::Warranty, 'Proof', $proof['id'], $rule['id'], 'Exception', $document->id),
            ['repair-orders.warranty', 'repair-orders.warranty-override', 'repair-orders.view', 'repair-requests.view', 'documents.view']],
    ];
    $before = rmaAuthorizationCounts();
    $writes = new class
    {
        public int $count = 0;
    };
    DB::listen(function ($query) use ($writes): void {
        if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1) {
            $writes->count++;
        }
    });
    foreach ($operations as [$operation, $permissions]) {
        foreach ($permissions as $permission) {
            $f->data->actor->revokePermissionTo($permission);
            $writes->count = 0;
            expect($operation)->toThrow(AuthorizationException::class)->and($writes->count)->toBe(0)
                ->and(rmaAuthorizationCounts())->toBe($before)->and(DB::transactionLevel())->toBe(0);
            $f->data->actor->givePermissionTo($permission);
        }
    }
});

it('protects all direct business reads independently of mutation permissions', function (): void {
    $f = new RmaServiceFixture;
    $f->open();
    $f->rule();
    $f->handover();
    $order = RepairOrder::firstOrFail();
    $service = app(RmaService::class);
    $service->assessWarranty('pending', $order->id, WarrantyClassification::PendingAssessment, 'Waiting');
    $reads = [fn () => $service->applicableRule($f->data->serial->item_id, CarbonImmutable::parse('2026-02-01', 'UTC')),
        fn () => $service->handoverHistory($f->data->serial->id), fn () => $service->assessmentHistory($order->id)];
    $before = rmaAuthorizationCounts();
    $f->data->actor->revokePermissionTo('repair-orders.warranty');
    foreach ($reads as $read) {
        expect($read())->not->toBeNull();
    }
    $f->data->actor->revokePermissionTo('repair-orders.view');
    foreach ($reads as $read) {
        expect($read)->toThrow(AuthorizationException::class);
    }
    $f->data->actor->givePermissionTo('repair-orders.view');
    $f->data->actor->revokePermissionTo('repair-requests.view');
    expect($reads[2])->toThrow(AuthorizationException::class);
    $f->data->actor->givePermissionTo('repair-requests.view');
    $f->data->actor->revokePermissionTo('documents.view');
    expect($reads[1])->toThrow(AuthorizationException::class)->and(rmaAuthorizationCounts())->toBe($before);
});

it('rejects missing inactive departed and forged actors even for super-admin service calls', function (): void {
    $f = new RmaServiceFixture;
    $service = app(RmaService::class);
    $before = rmaAuthorizationCounts();
    $read = fn () => $service->handoverHistory($f->data->serial->id);
    Auth::logout();
    expect(fn () => $f->open())->toThrow(AuthorizationException::class)->and($read)->toThrow(AuthorizationException::class);
    Auth::login($f->data->actor);
    $f->data->actor->assignRole('super-admin');
    // A forged loaded Employee relation cannot replace the association resolved from the server.
    $fake = Employee::factory()->create(['is_active' => true, 'left_at' => null]);
    $f->data->employee->update(['is_active' => false]);
    $f->data->actor->setRelation('employee', $fake);
    expect(fn () => $f->open())->toThrow(AuthorizationException::class)->and($read)->toThrow(AuthorizationException::class);
    $f->data->employee->update(['is_active' => true, 'left_at' => '2020-01-01']);
    expect(fn () => $f->open())->toThrow(AuthorizationException::class);
    $f->data->employee->delete();
    expect(fn () => $f->open())->toThrow(AuthorizationException::class)->and(rmaAuthorizationCounts())->toBe($before);
});

it('authorizes current permissions on every command replay without changing committed facts', function (): void {
    $f = new RmaServiceFixture;
    $case = $f->open();
    $rule = $f->rule();
    $evidence = $f->handover();
    $correction = $f->handover('correction', $evidence['id']);
    $order = RepairOrder::firstOrFail();
    $service = app(RmaService::class);
    $document = $f->document();
    $assessment = $service->assessWarranty('override', $order->id, WarrantyClassification::Warranty, 'Manual', $correction['id'], $rule['id'], 'Authority', $document->id);
    $operations = [
        [fn () => $f->open(), $case, 'repair-requests.create'],
        [fn () => $f->rule(), $rule, 'repair-orders.warranty'],
        [fn () => $f->handover(), $evidence, 'documents.view'],
        [fn () => $f->handover('correction', $evidence['id']), $correction, 'repair-orders.warranty'],
        [fn () => $service->assessWarranty('override', $order->id, WarrantyClassification::Warranty, 'Manual', $correction['id'], $rule['id'], 'Authority', $document->id), $assessment, 'repair-orders.warranty-override'],
    ];
    // Handover fixture generates a new document each call: replay uses the original exact payload.
    $first = ProductHandoverEvidence::findOrFail($evidence['id']);
    $second = ProductHandoverEvidence::findOrFail($correction['id']);
    $operations[2][0] = fn () => $service->recordHandover('handover', $first->item_instance_id, $first->recipient_customer_id, $first->handed_over_at, $first->handover_reference, $first->evidence_document_id);
    $operations[3][0] = fn () => $service->recordHandover('correction', $second->item_instance_id, $second->recipient_customer_id, $second->handed_over_at, $second->handover_reference, $second->evidence_document_id, $first->id);
    $before = rmaAuthorizationCounts();
    $commands = RepairCommand::orderBy('id')->get()->toArray();
    foreach ($operations as [$operation, $result, $permission]) {
        expect($operation())->toBe($result);
        $f->data->actor->revokePermissionTo($permission);
        expect($operation)->toThrow(AuthorizationException::class);
        $f->data->actor->givePermissionTo($permission);
    }
    $other = User::factory()->create();
    Employee::factory()->create(['user_id' => $other->id, 'is_active' => true, 'left_at' => null]);
    $other->givePermissionTo(['repair-requests.create', 'repair-requests.view', 'repair-orders.view', 'repair-orders.warranty', 'repair-orders.warranty-override', 'documents.view']);
    Auth::login($other);
    foreach ($operations as [$operation]) {
        expect($operation)->toThrow(DomainException::class, 'actor or payload');
    }
    Auth::login($f->data->actor);
    expect(fn () => $service->openCase('open', $f->data->owner->id, 'Different reporter', [], [$f->member()]))->toThrow(DomainException::class);
    expect(rmaAuthorizationCounts())->toBe($before)->and(RepairCommand::orderBy('id')->get()->toArray())->toBe($commands);
});

it('requires both assessment and override permissions plus immutable documentary justification', function (): void {
    $f = new RmaServiceFixture;
    $f->open();
    $rule = $f->rule();
    $proof = $f->handover();
    $order = RepairOrder::firstOrFail();
    $service = app(RmaService::class);
    $document = $f->document();
    $before = rmaAuthorizationCounts();
    expect(fn () => $service->assessWarranty('no-reason', $order->id, WarrantyClassification::Warranty, 'Manual', $proof['id'], $rule['id'], '', $document->id))->toThrow(DomainException::class);
    expect(fn () => $service->assessWarranty('no-doc', $order->id, WarrantyClassification::Warranty, 'Manual', $proof['id'], $rule['id'], 'Reason'))->toThrow(DomainException::class);
    $f->data->actor->revokePermissionTo('repair-orders.warranty');
    expect(fn () => $service->assessWarranty('override-only', $order->id, WarrantyClassification::Warranty, 'Manual', $proof['id'], $rule['id'], 'Reason', $document->id))->toThrow(AuthorizationException::class);
    $f->data->actor->givePermissionTo('repair-orders.warranty');
    $f->data->actor->revokePermissionTo('repair-orders.warranty-override');
    expect(fn () => $service->assessWarranty('assessment-only', $order->id, WarrantyClassification::Warranty, 'Manual', $proof['id'], $rule['id'], 'Reason', $document->id))->toThrow(AuthorizationException::class);
    expect(rmaAuthorizationCounts())->toBe($before);
    $f->data->actor->givePermissionTo('repair-orders.warranty-override');
    $result = $service->assessWarranty('authorized', $order->id, WarrantyClassification::Warranty, 'Manual', $proof['id'], $rule['id'], 'Reason', $document->id);
    expect(WarrantyAssessment::findOrFail($result['id'])->assessed_by)->toBe($f->data->actor->id);
    expect(fn () => DB::table('warranty_assessments')->where('id', $result['id'])->update(['justification' => 'forged']))->toThrow(QueryException::class);
});

it('keeps global super-admin behavior while preserving RMA domain and root transaction guards', function (): void {
    $f = new RmaServiceFixture;
    $f->data->actor->syncPermissions([]);
    $f->data->actor->assignRole('super-admin');
    expect(Gate::forUser($f->data->actor)->allows('users.delete'))->toBeTrue();
    $f->data->origin->update(['status' => 'planned']);
    expect(fn () => $f->open())->toThrow(DomainException::class);
    $f->data->origin->update(['status' => 'completed']);
    $f->open();
    $before = rmaAuthorizationCounts();
    expect(fn () => $f->open('conflict'))->toThrow(DomainException::class);
    $order = RepairOrder::firstOrFail();
    expect(fn () => app(RmaService::class)->assessWarranty('no-proof', $order->id, WarrantyClassification::Warranty, 'Missing'))->toThrow(DomainException::class);
    DB::beginTransaction();
    try {
        expect(fn () => $f->open('nested'))->toThrow(LogicException::class);
    } finally {
        DB::rollBack();
    }
    expect(rmaAuthorizationCounts())->toBe($before);
});

it('rechecks grants revoked through another User instance before replay or protected reads', function (): void {
    $f = new RmaServiceFixture;
    $result = $f->open();
    $service = app(RmaService::class);
    $service->handoverHistory($f->data->serial->id);
    $before = rmaAuthorizationCounts();
    $administratorTarget = User::findOrFail($f->data->actor->id);
    $administratorTarget->revokePermissionTo('repair-requests.create');
    expect(fn () => $f->open())->toThrow(AuthorizationException::class);
    $administratorTarget->revokePermissionTo('repair-orders.view');
    expect(fn () => $service->handoverHistory($f->data->serial->id))->toThrow(AuthorizationException::class);
    expect(rmaAuthorizationCounts())->toBe($before)
        ->and(RepairCommand::firstOrFail()->result_snapshot)->toBe($result);
});

it('protects all four direct identity reads with fresh permissions and mandatory employee eligibility', function (): void {
    $f = new RmaServiceFixture;
    $result = $f->open();
    $service = app(RmaService::class);
    $operations = [
        [fn () => $service->getCase((int) $result['id']), 'repair-requests.view'],
        [fn () => $service->caseHistory((int) $result['id']), 'repair-requests.view'],
        [fn () => $service->getOrder((int) $result['orders'][0]['id']), 'repair-orders.view'],
        [fn () => $service->orderHistory((int) $result['orders'][0]['id']), 'repair-orders.view'],
    ];
    $before = rmaAuthorizationCounts();
    foreach ($operations as [$operation, $permission]) {
        $operation(); // Warm the authenticated instance's relationships before external revocation.
        User::findOrFail($f->data->actor->id)->revokePermissionTo($permission);
        expect($operation)->toThrow(AuthorizationException::class);
        $f->data->actor->givePermissionTo($permission);
    }
    Auth::logout();
    foreach ($operations as [$operation]) {
        expect($operation)->toThrow(AuthorizationException::class);
    }
    Auth::login($f->data->actor);
    $f->data->actor->syncPermissions([]);
    $f->data->actor->assignRole('super-admin');
    foreach ($operations as [$operation]) {
        expect($operation())->not->toBeNull();
    }
    $f->data->employee->update(['is_active' => false]);
    foreach ($operations as [$operation]) {
        expect($operation)->toThrow(AuthorizationException::class);
    }
    $f->data->employee->delete();
    foreach ($operations as [$operation]) {
        expect($operation)->toThrow(AuthorizationException::class);
    }
    expect(rmaAuthorizationCounts())->toBe($before);
});
