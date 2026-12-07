<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\ProductWarrantyRule;
use App\Models\RepairCommand;
use App\Models\RepairRequest;
use App\Models\User;
use App\Services\Admin\RmaService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\RmaServiceFixture;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\call;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\partialMock;
use function Pest\Laravel\postJson;
use function Pest\Laravel\withSession;

/** Enforce the real framework CSRF checks; disable only its unit-test shortcut. */
final class RmaProductionCsrf extends PreventRequestForgery
{
    protected function runningUnitTests(): bool
    {
        return false;
    }
}

beforeEach(function (): void {
    RefreshDatabaseState::$migrated = false;
    Artisan::call('migrate:fresh', ['--seeder' => RolesAndPermissionsSeeder::class]);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

/** @return array<string, mixed> */
function rmaProductionCase(RmaServiceFixture $f, string $key = 'production-case'): array
{
    return ['idempotency_key' => $key, 'owner_customer_id' => $f->data->owner->id,
        'reporter_name' => 'Production route reporter', 'reporter_contact' => ['phone' => 'private-phone'],
        'members' => [$f->member()]];
}

/** @return array<string, int> */
function rmaProductionCounts(): array
{
    $counts = [];
    foreach (['repair_commands', 'repair_requests', 'repair_request_items', 'repair_orders', 'active_repair_claims',
        'product_warranty_rules', 'product_handover_evidences', 'warranty_assessments', 'repair_status_histories', 'activity_log'] as $table) {
        $counts[$table] = DB::table($table)->count();
    }

    return $counts;
}

/** @return list<array{string, string, string}> */
function rmaProductionTargets(RmaServiceFixture $f, int $case, int $order): array
{
    return [
        ['POST', route('admin.rma.cases.store', [], false), 'repair-requests.create'],
        ['GET', route('admin.rma.cases.show', ['case' => $case], false), 'repair-requests.view'],
        ['GET', route('admin.rma.cases.history', ['case' => $case], false), 'repair-requests.view'],
        ['GET', route('admin.rma.orders.show', ['order' => $order], false), 'repair-orders.view'],
        ['GET', route('admin.rma.orders.history', ['order' => $order], false), 'repair-orders.view'],
        ['POST', route('admin.rma.warranty-rules.store', [], false), 'repair-orders.warranty'],
        ['GET', route('admin.rma.items.warranty-rule', ['item' => $f->data->serial->item_id], false).'?'.http_build_query(['at' => '2026-02-01T00:00:00.000000+00:00']), 'repair-orders.view'],
        ['POST', route('admin.rma.serials.handovers.store', ['serial' => $f->data->serial->id], false), 'repair-orders.warranty'],
        ['GET', route('admin.rma.serials.handovers.index', ['serial' => $f->data->serial->id], false), 'repair-orders.view'],
        ['POST', route('admin.rma.orders.warranty-assessments.store', ['order' => $order], false), 'repair-orders.warranty'],
        ['GET', route('admin.rma.orders.warranty-assessments.index', ['order' => $order], false), 'repair-orders.view'],
    ];
}

it('executes all eleven production operations with scoped histories protected responses UTC evidence and replay', function (): void {
    CarbonImmutable::setTestNow('2026-12-01 12:00:00 UTC');
    $f = new RmaServiceFixture;
    actingAs($f->data->actor);
    $f->data->serial->update(['serial_number' => '01']);
    $second = $f->secondSerial();
    $second->update(['serial_number' => '1']);
    $casePayload = rmaProductionCase($f, "  production\0é  ");
    $casePayload['members'][] = $f->member($second);
    $casePayload += ['actor_id' => 99999, 'created_by' => 99999, 'creator_employee_id' => 99999, 'status' => 'closed', 'case_number' => 'FORGED'];
    $caseUrl = route('admin.rma.cases.store', [], false);
    $opened = postJson($caseUrl, $casePayload)->assertOk();
    $caseId = (int) $opened->json('data.id');
    $orderId = (int) $opened->json('data.orders.0.id');
    $case = RepairRequest::findOrFail($caseId);
    expect($case->created_by)->toBe($f->data->actor->id)->and($case->creator_employee_id)->toBe($f->data->employee->id)
        ->and($case->case_number)->not->toBe('FORGED')->and($case->status->value)->toBe('open');
    $counts = rmaProductionCounts();
    $casePayload['members'] = array_reverse($casePayload['members']);
    postJson($caseUrl, $casePayload)->assertExactJson($opened->json());
    expect(rmaProductionCounts())->toBe($counts);
    getJson(route('admin.rma.cases.show', ['case' => $caseId], false))->assertOk()->assertJsonPath('data.id', $caseId)
        ->assertJsonMissingPath('data.owner_snapshot')->assertJsonMissingPath('data.reporter_contact_snapshot')->assertJsonMissingPath('data.opening_command_id');
    getJson(route('admin.rma.cases.history', ['case' => $caseId], false))->assertOk()->assertJsonCount(3, 'data')
        ->assertJsonMissingPath('data.0.command_id')->assertJsonMissingPath('data.0.actor_id')->assertJsonMissingPath('data.0.metadata');
    getJson(route('admin.rma.orders.show', ['order' => $orderId], false))->assertOk()->assertJsonPath('data.id', $orderId);
    getJson(route('admin.rma.orders.history', ['order' => $orderId], false))->assertOk()->assertExactJson(['data' => []]);
    $ruleUrl = route('admin.rma.warranty-rules.store', [], false);
    $rulePayload = ['idempotency_key' => 'production-rule', 'item_id' => $f->data->serial->item_id,
        'effective_from' => '2026-01-01T01:00:00.123456+01:00', 'duration_value' => 12, 'duration_unit' => 'month', 'rule_reference' => 'Approved'];
    $rule = postJson($ruleUrl, $rulePayload)->assertOk()->json('data');
    $counts = rmaProductionCounts();
    postJson($ruleUrl, $rulePayload)->assertExactJson(['data' => $rule]);
    expect(rmaProductionCounts())->toBe($counts);
    getJson(route('admin.rma.items.warranty-rule', ['item' => $f->data->serial->item_id], false).'?'.http_build_query(['at' => '2026-02-01T00:00:00.000000+00:00']))
        ->assertOk()->assertJsonPath('data.id', $rule['id'])->assertJsonPath('data.effective_from', '2026-01-01T00:00:00.123456+00:00')
        ->assertJsonMissingPath('data.approved_by')->assertJsonMissingPath('data.command_id');
    $handoverUrl = route('admin.rma.serials.handovers.store', ['serial' => $f->data->serial->id], false);
    $handoverPayload = ['idempotency_key' => 'production-proof', 'recipient_customer_id' => $f->data->owner->id,
        'handed_over_at' => '2026-01-31T11:30:00.123456+01:00', 'handover_reference' => 'Delivered', 'evidence_document_id' => $f->document()->id];
    $proof = postJson($handoverUrl, $handoverPayload)->assertOk()->json('data');
    $counts = rmaProductionCounts();
    postJson($handoverUrl, $handoverPayload)->assertExactJson(['data' => $proof]);
    expect(rmaProductionCounts())->toBe($counts);
    getJson(route('admin.rma.serials.handovers.index', ['serial' => $f->data->serial->id], false))->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.handed_over_at', '2026-01-31T10:30:00.123456+00:00')->assertJsonMissingPath('data.0.verified_by');
    $assessmentUrl = route('admin.rma.orders.warranty-assessments.store', ['order' => $orderId], false);
    $assessmentPayload = ['idempotency_key' => 'production-assess', 'classification' => 'warranty', 'justification' => 'Manual decision',
        'handover_evidence_id' => $proof['id'], 'product_warranty_rule_id' => $rule['id']];
    $assessment = postJson($assessmentUrl, $assessmentPayload)->assertOk()->json('data');
    $counts = rmaProductionCounts();
    postJson($assessmentUrl, $assessmentPayload)->assertExactJson(['data' => $assessment]);
    expect(rmaProductionCounts())->toBe($counts);
    $override = array_replace($assessmentPayload, ['idempotency_key' => 'production-override', 'classification' => 'non_warranty',
        'override_reason' => 'Documented decision', 'override_document_id' => $f->document()->id]);
    $f->data->actor->revokePermissionTo('repair-orders.warranty-override');
    $counts = rmaProductionCounts();
    postJson($assessmentUrl, $override)->assertForbidden();
    expect(rmaProductionCounts())->toBe($counts);
    $f->data->actor->givePermissionTo('repair-orders.warranty-override');
    postJson($assessmentUrl, $override)->assertOk();
    $history = getJson(route('admin.rma.orders.history', ['order' => $orderId], false))->assertOk()->assertJsonCount(2, 'data');
    expect(array_unique(array_column($history->json('data'), 'repair_order_id')))->toBe([$orderId]);
    getJson(route('admin.rma.orders.warranty-assessments.index', ['order' => $orderId], false))->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonMissingPath('data.0.assessed_by')->assertJsonMissingPath('data.0.rule_snapshot')->assertJsonMissingPath('data.0.command_id');
    $other = rmaProductionCase($f, 'other-case');
    $other['members'] = [$f->member($f->secondSerial())];
    $otherId = (int) postJson($caseUrl, $other)->assertOk()->json('data.id');
    $history = getJson(route('admin.rma.cases.history', ['case' => $otherId], false))->assertOk()->assertJsonCount(2, 'data');
    expect(array_unique(array_column($history->json('data'), 'repair_request_id')))->toBe([$otherId]);
    $f->data->actor->revokePermissionTo('documents.view');
    $counts = rmaProductionCounts();
    getJson(route('admin.rma.serials.handovers.index', ['serial' => $f->data->serial->id], false))->assertForbidden();
    $f->data->actor->revokePermissionTo('repair-requests.create');
    postJson($caseUrl, $casePayload)->assertForbidden();
    $f->data->actor->givePermissionTo('repair-requests.create');
    postJson($caseUrl, $casePayload)->assertExactJson($opened->json());
    postJson($caseUrl, array_replace($casePayload, ['reporter_name' => 'Changed']))->assertStatus(409);
    postJson($caseUrl, rmaProductionCase($f, 'already-claimed'))->assertStatus(409);
    expect(rmaProductionCounts())->toBe($counts);
});

it('retains authentication verified email current permissions employee guards and super admin domain guards on all production actions', function (): void {
    $f = new RmaServiceFixture;
    $opened = $f->open();
    $case = (int) $opened['id'];
    $order = (int) $opened['orders'][0]['id'];
    $targets = rmaProductionTargets($f, $case, $order);
    $counts = rmaProductionCounts();
    Auth::logout();
    foreach ($targets as [$verb, $url]) {
        ($verb === 'GET' ? getJson($url) : postJson($url))->assertUnauthorized();
    }
    get(route('admin.rma.cases.show', ['case' => $case], false))->assertUnauthorized()->assertJsonStructure(['message']);
    actingAs($f->data->actor);
    foreach ($targets as [$verb, $url, $permission]) {
        $f->data->actor->revokePermissionTo($permission);
        ($verb === 'GET' ? getJson($url) : postJson($url))->assertForbidden();
        $f->data->actor->givePermissionTo($permission);
    }
    $f->data->actor->forceFill(['email_verified_at' => null])->save();
    foreach ($targets as [$verb, $url]) {
        ($verb === 'GET' ? getJson($url) : postJson($url))->assertForbidden();
    }
    get(route('admin.rma.cases.show', ['case' => $case], false))->assertRedirect(route('verification.notice'));
    $f->data->actor->forceFill(['email_verified_at' => now()])->save();
    $f->data->employee->update(['is_active' => false]);
    foreach ($targets as [$verb, $url]) {
        ($verb === 'GET' ? getJson($url) : postJson($url))->assertForbidden();
    }
    $f->data->actor->syncPermissions([]);
    $f->data->actor->assignRole('super-admin');
    foreach ($targets as [$verb, $url]) {
        ($verb === 'GET' ? getJson($url) : postJson($url))->assertForbidden();
    }
    $f->data->employee->update(['is_active' => true]);
    getJson(route('admin.rma.cases.show', ['case' => $case], false))->assertOk();
    postJson(route('admin.rma.cases.store', [], false), rmaProductionCase($f, 'super-admin-claim'))->assertStatus(409);
    $other = User::factory()->create();
    $other->givePermissionTo(['repair-requests.view', 'repair-requests.create', 'repair-orders.view', 'repair-orders.warranty']);
    actingAs($other);
    foreach ($targets as [$verb, $url]) {
        ($verb === 'GET' ? getJson($url) : postJson($url))->assertForbidden();
    }
    expect(rmaProductionCounts())->toBe($counts);
});

it('keeps production binding validation methods browser and Inertia responses within the existing HTTP contract', function (): void {
    $f = new RmaServiceFixture;
    $opened = $f->open();
    $case = (int) $opened['id'];
    $order = (int) $opened['orders'][0]['id'];
    actingAs($f->data->actor);
    $counts = rmaProductionCounts();
    foreach (rmaProductionTargets($f, $case, $order) as [$verb, $url]) {
        if ($verb === 'POST') {
            postJson($url)->assertUnprocessable()->assertJsonStructure(['message', 'errors']);
        }
    }
    foreach (['cases.show' => 'case', 'cases.history' => 'case', 'orders.show' => 'order', 'orders.history' => 'order',
        'items.warranty-rule' => 'item', 'serials.handovers.index' => 'serial', 'orders.warranty-assessments.index' => 'order'] as $name => $parameter) {
        getJson(route('admin.rma.'.$name, [$parameter => 999999999], false))->assertNotFound()
            ->assertExactJson(['message' => __('rma.errors.not_found')]);
        foreach (['not-an-id', $case.'suffix', '1e0', '1.0', '-1'] as $invalid) {
            getJson(route('admin.rma.'.$name, [$parameter => $invalid], false))->assertNotFound();
        }
    }
    $caseUrl = route('admin.rma.cases.show', ['case' => $case], false);
    get($caseUrl)->assertOk()->assertJsonPath('data.id', $case)->assertHeader('Content-Type', 'application/json');
    $version = (string) app(HandleInertiaRequests::class)->version(Request::create('/'));
    get($caseUrl, ['X-Inertia' => 'true', 'X-Inertia-Version' => $version])->assertOk()->assertJsonPath('data.id', $case)
        ->assertHeaderMissing('X-Inertia');
    get($caseUrl, ['X-Inertia' => 'true', 'X-Inertia-Version' => 'stale-production-test-version'])
        ->assertStatus(409)->assertHeader('X-Inertia-Location');
    call('DELETE', $caseUrl, [], [], [], ['HTTP_ACCEPT' => 'application/json'])->assertStatus(405);
    getJson(route('admin.rma.cases.store', [], false))->assertStatus(405);
    foreach (["/admin/rma/cases/$case/close", "/admin/rma/orders/$order/release", '/admin/rma/intake', '/admin/rma/quotations'] as $unsupported) {
        postJson($unsupported)->assertNotFound();
    }
    expect(rmaProductionCounts())->toBe($counts);
    config(['app.debug' => true]);
    partialMock(RmaService::class, function ($mock): void {
        $mock->shouldReceive('getOrder')->once()->andThrow(new RuntimeException('SELECT private production-route detail'));
    });
    getJson(route('admin.rma.orders.show', ['order' => $order], false))->assertStatus(500)
        ->assertExactJson(['message' => __('rma.errors.internal')]);
    expect(rmaProductionCounts())->toBe($counts);
});

it('enforces effective CSRF checks on all four actual POST routes and accepts valid session proof', function (): void {
    $f = new RmaServiceFixture;
    $opened = $f->open();
    actingAs($f->data->actor);
    app()->bind(PreventRequestForgery::class, RmaProductionCsrf::class);
    $casePayload = rmaProductionCase($f, 'csrf-case');
    $casePayload['members'] = [$f->member($f->secondSerial())];
    $operations = [
        [route('admin.rma.cases.store', [], false), $casePayload],
        [route('admin.rma.warranty-rules.store', [], false), ['idempotency_key' => 'csrf-rule', 'item_id' => $f->data->serial->item_id,
            'effective_from' => '2026-01-01T00:00:00.000000+00:00', 'duration_value' => 12, 'duration_unit' => 'month', 'rule_reference' => 'Approved']],
        [route('admin.rma.serials.handovers.store', ['serial' => $f->data->serial->id], false), ['idempotency_key' => 'csrf-proof',
            'recipient_customer_id' => $f->data->owner->id, 'handed_over_at' => '2026-01-31T00:00:00.000000+00:00',
            'handover_reference' => 'Delivered', 'evidence_document_id' => $f->document()->id]],
        [route('admin.rma.orders.warranty-assessments.store', ['order' => $opened['orders'][0]['id']], false),
            ['idempotency_key' => 'csrf-assess', 'classification' => 'pending_assessment', 'justification' => 'Manual pending decision']],
    ];
    foreach ($operations as [$url, $payload]) {
        $counts = rmaProductionCounts();
        withSession(['_token' => str_repeat('c', 40)]);
        postJson($url, $payload)->assertStatus(419)->assertJsonMissingPath('trace');
        postJson($url, $payload, ['X-CSRF-TOKEN' => 'incorrect'])->assertStatus(419);
        expect(rmaProductionCounts())->toBe($counts);
        postJson($url, $payload, ['X-CSRF-TOKEN' => str_repeat('c', 40)])->assertOk();
    }
});

it('preserves production command bytes and ordinary normalization across RMA and non RMA requests', function (string $transport): void {
    $f = new RmaServiceFixture;
    actingAs($f->data->actor);
    // A non-RMA observation point only; production RMA routes are never redefined here.
    Route::middleware(['web', 'auth'])->post('/__rma-production-normalization-probe', function (Request $request) {
        return response()->json($request->only(['idempotency_key', 'ordinary', 'empty']));
    });
    /** @param array<string, mixed> $payload */
    $send = function (string $url, array $payload) use ($transport): TestResponse {
        return $transport === 'json' ? postJson($url, $payload) : call('POST', $url, $payload, [], [], [
            'CONTENT_TYPE' => $transport === 'form' ? 'application/x-www-form-urlencoded' : 'multipart/form-data',
            'HTTP_ACCEPT' => 'application/json',
        ]);
    };
    $nonRma = function () use ($send): void {
        $send('/__rma-production-normalization-probe', ['idempotency_key' => '  normal  ', 'ordinary' => '  value  ', 'empty' => ''])
            ->assertOk()->assertExactJson(['idempotency_key' => 'normal', 'ordinary' => 'value', 'empty' => null]);
    };
    $nonRma();
    $url = route('admin.rma.warranty-rules.store', [], false);
    $keys = ['ordinary', ' identity', 'identity', 'identity ', ' both ', "in\0side", "\0boundary\0", '   ', str_repeat('x', 128), str_repeat('é', 64)];
    foreach ($keys as $index => $key) {
        $payload = ['idempotency_key' => $key, 'item_id' => $f->data->serial->item_id,
            'effective_from' => sprintf('2026-01-%02dT00:00:00.000000+00:00', $index + 1),
            'duration_value' => 12, 'duration_unit' => 'month', 'rule_reference' => '  Approved  '];
        $response = $send($url, $payload)->assertOk();
        $rule = ProductWarrantyRule::findOrFail($response->json('data.id'));
        $command = RepairCommand::findOrFail($rule->command_id);
        expect($command->idempotency_key)->toBe($key)->and(bin2hex($command->idempotency_key))->toBe(bin2hex($key))
            ->and($rule->rule_reference)->toBe('Approved');
        $counts = rmaProductionCounts();
        $send($url, $payload)->assertExactJson($response->json());
        $send($url, array_replace($payload, ['duration_value' => 13]))->assertStatus(409);
        expect(rmaProductionCounts())->toBe($counts);
        $nonRma();
    }
    $counts = rmaProductionCounts();
    foreach ([null, '', str_repeat('x', 129), str_repeat('é', 65), ['invalid']] as $invalid) {
        $send($url, array_replace($payload, ['idempotency_key' => $invalid]))->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
    }
    unset($payload['idempotency_key']);
    $send($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
    $send($url, array_replace($payload, ['idempotency_key' => 'empty-reference', 'rule_reference' => '   ']))
        ->assertUnprocessable()->assertJsonValidationErrors('rule_reference');
    expect(rmaProductionCounts())->toBe($counts);
    $nonRma();
})->with(['JSON' => ['json'], 'urlencoded form' => ['form'], 'multipart form' => ['multipart']]);
