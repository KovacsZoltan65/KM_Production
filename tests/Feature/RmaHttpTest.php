<?php

use App\Http\Controllers\Admin\RmaCaseController;
use App\Http\Controllers\Admin\RmaOrderController;
use App\Http\Controllers\Admin\RmaWarrantyController;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\ProductHandoverEvidence;
use App\Models\ProductWarrantyRule;
use App\Models\RepairCommand;
use App\Models\RepairOrder;
use App\Models\RepairRequest;
use App\Models\User;
use App\Models\WarrantyAssessment;
use App\Services\Admin\RmaService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\RmaServiceFixture;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\call;
use function Pest\Laravel\getJson;
use function Pest\Laravel\partialMock;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    RefreshDatabaseState::$migrated = false;
    Artisan::call('migrate:fresh', ['--seeder' => RolesAndPermissionsSeeder::class]);
    // Test-owned routes only: real web session, binding and authentication middleware.
    Route::middleware(['web', 'auth'])->prefix('__rma-http-test')->group(function (): void {
        Route::post('cases', [RmaCaseController::class, 'store']);
        Route::get('cases/{case}', [RmaCaseController::class, 'show']);
        Route::get('cases/{case}/history', [RmaCaseController::class, 'history']);
        Route::get('orders/{order}', [RmaOrderController::class, 'show']);
        Route::get('orders/{order}/history', [RmaOrderController::class, 'history']);
        Route::post('rules', [RmaWarrantyController::class, 'publishRule']);
        Route::get('items/{item}/rule', [RmaWarrantyController::class, 'applicableRule']);
        Route::post('serials/{serial}/handovers', [RmaWarrantyController::class, 'recordHandover']);
        Route::get('serials/{serial}/handovers', [RmaWarrantyController::class, 'handoverHistory']);
        Route::post('orders/{order}/assessments', [RmaWarrantyController::class, 'assessWarranty']);
        Route::get('orders/{order}/assessments', [RmaWarrantyController::class, 'assessmentHistory']);
    });
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

/** @return array<string, mixed> */
function rmaHttpCase(RmaServiceFixture $f, string $key = 'http-open'): array
{
    return ['idempotency_key' => $key, 'owner_customer_id' => $f->data->owner->id, 'reporter_name' => 'HTTP reporter',
        'reporter_contact' => ['phone' => 'private-phone'], 'reporter_employee_id' => $f->data->employee->id, 'members' => [$f->member()]];
}

/** @return array<string, int> */
function rmaHttpCounts(): array
{
    $counts = [];
    foreach (['repair_commands', 'repair_requests', 'repair_request_items', 'repair_orders', 'active_repair_claims',
        'product_warranty_rules', 'product_handover_evidences', 'warranty_assessments', 'repair_status_histories', 'activity_log'] as $table) {
        $counts[$table] = DB::table($table)->count();
    }

    return $counts;
}

it('maps multi serial case inputs preserves binary command identity and safely retrieves typed records', function (): void {
    $f = new RmaServiceFixture;
    $f->data->serial->update(['serial_number' => '01']);
    $second = $f->secondSerial();
    $second->update(['serial_number' => '1']);
    $payload = rmaHttpCase($f, "  HTTP\0é  ");
    $payload['members'][] = $f->member($second);
    $payload += ['actor_id' => 99999, 'creator_employee_id' => 99999, 'case_number' => 'FORGED', 'status' => 'closed', 'closed_at' => '2000-01-01'];
    $response = actingAs($f->data->actor)->postJson('/__rma-http-test/cases', $payload)->assertOk();
    $id = (int) $response->json('data.id');
    $order = (int) $response->json('data.orders.0.id');
    $case = RepairRequest::findOrFail($id);
    expect($case->created_by)->toBe($f->data->actor->id)->and($case->creator_employee_id)->toBe($f->data->employee->id)
        ->and($case->reporter_employee_id)->toBe($f->data->employee->id)->and($case->case_number)->not->toBe('FORGED')
        ->and($case->status->value)->toBe('open')->and(RepairCommand::firstOrFail()->idempotency_key)->toBe($payload['idempotency_key']);
    $counts = rmaHttpCounts();
    $payload['members'] = array_reverse($payload['members']);
    postJson('/__rma-http-test/cases', $payload)->assertExactJson($response->json());
    getJson("/__rma-http-test/cases/$id")->assertOk()->assertJsonPath('data.id', $id)
        ->assertJsonMissingPath('data.reporter_contact_snapshot')->assertJsonMissingPath('data.owner_snapshot')
        ->assertJsonMissingPath('data.opening_command_id')->assertJsonMissingPath('data.created_by');
    getJson("/__rma-http-test/cases/$id/history")->assertOk()->assertJsonCount(3, 'data')
        ->assertJsonMissingPath('data.0.command_id')->assertJsonMissingPath('data.0.metadata')->assertJsonMissingPath('data.0.actor_id');
    getJson("/__rma-http-test/orders/$order")->assertOk()->assertJsonPath('data.id', $order);
    getJson("/__rma-http-test/orders/$order/history")->assertOk()->assertExactJson(['data' => []]);
    expect(rmaHttpCounts())->toBe($counts);
    $changed = $payload;
    $changed['reporter_name'] = 'Changed';
    postJson('/__rma-http-test/cases', $changed)->assertStatus(409)->assertJsonMissingPath('exception');
    postJson('/__rma-http-test/cases', rmaHttpCase($f, 'claim-conflict'))->assertStatus(409);
    expect(rmaHttpCounts())->toBe($counts);
    foreach (["cases/$id/close", "orders/$order/release"] as $path) {
        postJson('/__rma-http-test/'.$path)->assertNotFound();
    }
    foreach (['cases', 'orders'] as $path) {
        getJson("/__rma-http-test/$path/999999999")->assertNotFound();
    }
    $single = rmaHttpCase($f, '   ');
    $single['members'] = [$f->member($f->secondSerial())];
    postJson('/__rma-http-test/cases', $single)->assertOk()->assertJsonCount(1, 'data.orders');
    expect(RepairCommand::orderByDesc('id')->firstOrFail()->idempotency_key)->toBe('   ');
});

it('publishes retrieves corrects and assesses through real services with UTC microseconds and authorized replay', function (): void {
    CarbonImmutable::setTestNow('2026-12-01 12:00:00 UTC');
    $f = new RmaServiceFixture;
    actingAs($f->data->actor)->postJson('/__rma-http-test/cases', rmaHttpCase($f))->assertOk();
    $order = RepairOrder::firstOrFail();
    $rulePayload = ['idempotency_key' => 'http-rule', 'item_id' => $f->data->serial->item_id,
        'effective_from' => '2026-01-01T01:00:00.123456+01:00', 'duration_value' => 12, 'duration_unit' => 'month', 'rule_reference' => 'Approved',
        'version' => 777, 'approved_by' => 777];
    $rule = postJson('/__rma-http-test/rules', $rulePayload)->assertOk()->json('data');
    postJson('/__rma-http-test/rules', $rulePayload)->assertOk()->assertJsonPath('data', $rule);
    $item = $f->data->serial->item_id;
    getJson("/__rma-http-test/items/$item/rule?".http_build_query(['at' => '2026-02-01T00:00:00.000000+00:00']))
        ->assertOk()->assertJsonPath('data.id', $rule['id'])->assertJsonPath('data.effective_from', '2026-01-01T00:00:00.123456+00:00')
        ->assertJsonMissingPath('data.command_id')->assertJsonMissingPath('data.approved_by');
    getJson("/__rma-http-test/items/$item/rule?".http_build_query(['at' => '2020-01-01T00:00:00.000000+00:00']))
        ->assertOk()->assertExactJson(['data' => null]);
    $serial = $f->data->serial->id;
    $proofPayload = ['idempotency_key' => 'http-proof', 'recipient_customer_id' => $f->data->owner->id,
        'handed_over_at' => '2026-01-31T11:30:00.123456+01:00', 'handover_reference' => 'Delivered', 'evidence_document_id' => $f->document()->id];
    $proof = postJson("/__rma-http-test/serials/$serial/handovers", $proofPayload)->assertOk()->json('data');
    postJson("/__rma-http-test/serials/$serial/handovers", $proofPayload)->assertOk()->assertJsonPath('data', $proof);
    $correctionPayload = array_replace($proofPayload, ['idempotency_key' => 'http-correct', 'handover_reference' => 'Corrected', 'supersedes_evidence_id' => $proof['id']]);
    $corrected = postJson("/__rma-http-test/serials/$serial/handovers", $correctionPayload)->assertOk()->json('data');
    postJson("/__rma-http-test/serials/$serial/handovers", $correctionPayload)->assertOk()->assertJsonPath('data', $corrected);
    getJson("/__rma-http-test/serials/$serial/handovers")->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.handed_over_at', '2026-01-31T10:30:00.123456+00:00')->assertJsonMissingPath('data.0.command_id');
    $assessmentPayload = ['idempotency_key' => 'http-assess', 'classification' => 'warranty', 'justification' => 'Manual decision',
        'handover_evidence_id' => $corrected['id'], 'product_warranty_rule_id' => $rule['id'], 'version' => 777, 'assessed_by' => 777];
    $assessment = postJson("/__rma-http-test/orders/$order->id/assessments", $assessmentPayload)->assertOk()->json('data');
    postJson("/__rma-http-test/orders/$order->id/assessments", $assessmentPayload)->assertOk()->assertJsonPath('data', $assessment);
    $overridePayload = array_replace($assessmentPayload, ['idempotency_key' => 'http-override', 'classification' => 'non_warranty',
        'override_reason' => 'Documented decision', 'override_document_id' => $f->document()->id]);
    $override = postJson("/__rma-http-test/orders/$order->id/assessments", $overridePayload)->assertOk()->json('data');
    $before = rmaHttpCounts();
    postJson("/__rma-http-test/orders/$order->id/assessments", $overridePayload)->assertOk()->assertJsonPath('data', $override);
    getJson("/__rma-http-test/orders/$order->id/assessments")->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonMissingPath('data.0.rule_snapshot')->assertJsonMissingPath('data.0.assessed_by')->assertJsonMissingPath('data.0.command_id');
    expect(ProductWarrantyRule::firstOrFail()->version)->toBe(1)->and(WarrantyAssessment::findOrFail($assessment['id'])->version)->toBe(1)
        ->and(WarrantyAssessment::findOrFail($override['id'])->assessed_by)->toBe($f->data->actor->id)
        ->and(ProductHandoverEvidence::findOrFail($proof['id'])->handover_reference)->toBe('Delivered')
        ->and(rmaHttpCounts())->toBe($before);
});

it('rejects malformed transport inputs without domain command history or audit writes', function (): void {
    $f = new RmaServiceFixture;
    actingAs($f->data->actor);
    $valid = rmaHttpCase($f);
    $before = rmaHttpCounts();
    $invalid = [[], array_replace($valid, ['idempotency_key' => null]), array_replace($valid, ['idempotency_key' => ['wrong']]),
        array_replace($valid, ['idempotency_key' => str_repeat('é', 65)]), array_replace($valid, ['owner_customer_id' => 999999]),
        array_replace($valid, ['members' => [$f->member(), $f->member()]]), array_replace($valid, ['members' => [['serial_id' => $f->data->serial->id]]]),
        array_replace($valid, ['members' => [array_merge($f->member(), ['actor_id' => 1])]])];
    foreach ($invalid as $payload) {
        postJson('/__rma-http-test/cases', $payload)->assertUnprocessable()->assertJsonStructure(['message', 'errors']);
    }
    $rule = ['idempotency_key' => 'bad-rule', 'item_id' => $f->data->serial->item_id, 'effective_from' => '2026-01-01T00:00:00.000000+00:00',
        'duration_value' => 12, 'duration_unit' => 'month', 'rule_reference' => 'Approved'];
    foreach ([['duration_unit' => 'fortnight'], ['duration_value' => 0], ['duration_value' => 4294967296], ['effective_from' => '2026-02-30T00:00:00.000000+00:00'], ['effective_from' => '2026-01-01 10:00:00']] as $change) {
        postJson('/__rma-http-test/rules', array_replace($rule, $change))->assertUnprocessable();
    }
    $serial = $f->data->serial->id;
    postJson("/__rma-http-test/serials/$serial/handovers", [])->assertUnprocessable();
    getJson('/__rma-http-test/items/'.$f->data->serial->item_id.'/rule?at=2026-01-01')->assertUnprocessable();
    expect(rmaHttpCounts())->toBe($before);
    $f->open();
    $order = RepairOrder::firstOrFail();
    $before = rmaHttpCounts();
    foreach ([['classification' => 'automatic'], ['override_reason' => 'No document'], ['override_document_id' => $f->document()->id]] as $change) {
        postJson("/__rma-http-test/orders/$order->id/assessments", array_replace([
            'idempotency_key' => 'bad-assessment', 'classification' => 'pending_assessment', 'justification' => 'Manual'], $change))->assertUnprocessable();
    }
    expect(rmaHttpCounts())->toBe($before);
});

it('enforces guest employee permission document override and current replay authorization', function (): void {
    $f = new RmaServiceFixture;
    $payload = rmaHttpCase($f);
    $f->open();
    $order = RepairOrder::firstOrFail();
    $case = RepairRequest::firstOrFail();
    Auth::logout();
    postJson('/__rma-http-test/cases', $payload)->assertUnauthorized();
    getJson("/__rma-http-test/cases/$case->id")->assertUnauthorized();
    actingAs($f->data->actor)->postJson('/__rma-http-test/cases', $payload)->assertStatus(409);
    $payload['idempotency_key'] = 'open';
    $payload['reporter_name'] = 'External reporter';
    $payload['reporter_contact'] = ['phone' => 'fixture'];
    unset($payload['reporter_employee_id']);
    $before = rmaHttpCounts();
    postJson('/__rma-http-test/cases', $payload)->assertOk();
    $f->data->actor->load('permissions', 'roles');
    User::findOrFail($f->data->actor->id)->revokePermissionTo('repair-requests.create');
    postJson('/__rma-http-test/cases', $payload)->assertForbidden();
    $f->data->actor->givePermissionTo('repair-requests.create');
    $f->data->actor->revokePermissionTo('repair-requests.view');
    getJson("/__rma-http-test/cases/$case->id/history")->assertForbidden();
    getJson("/__rma-http-test/cases/$case->id")->assertForbidden();
    $f->data->actor->givePermissionTo('repair-requests.view');
    $f->data->actor->revokePermissionTo('repair-orders.view');
    getJson("/__rma-http-test/orders/$order->id")->assertForbidden();
    getJson("/__rma-http-test/orders/$order->id/history")->assertForbidden();
    $f->data->actor->givePermissionTo('repair-orders.view');
    $f->data->actor->revokePermissionTo('documents.view');
    getJson('/__rma-http-test/serials/'.$f->data->serial->id.'/handovers')->assertForbidden();
    $f->data->actor->givePermissionTo('documents.view');
    $f->data->actor->revokePermissionTo('repair-orders.warranty-override');
    postJson("/__rma-http-test/orders/$order->id/assessments", ['idempotency_key' => 'override-denied',
        'classification' => 'pending_assessment', 'justification' => 'Manual', 'override_reason' => 'Reason', 'override_document_id' => $f->document()->id])->assertForbidden();
    $f->data->employee->update(['is_active' => false]);
    postJson('/__rma-http-test/cases', $payload)->assertForbidden();
    getJson("/__rma-http-test/cases/$case->id")->assertForbidden();
    $f->data->employee->update(['is_active' => true]);
    $other = User::factory()->create();
    $other->givePermissionTo('repair-requests.create');
    actingAs($other)->postJson('/__rma-http-test/cases', $payload)->assertForbidden();
    Employee::factory()->create(['user_id' => $other->id, 'is_active' => true, 'left_at' => null]);
    postJson('/__rma-http-test/cases', $payload)->assertStatus(409);
    actingAs($f->data->actor);
    $f->data->actor->syncPermissions([]);
    $f->data->actor->assignRole('super-admin');
    getJson("/__rma-http-test/cases/$case->id")->assertOk();
    postJson('/__rma-http-test/cases', rmaHttpCase($f, 'admin-conflict'))->assertStatus(409);
    $f->data->employee->update(['is_active' => false]);
    getJson("/__rma-http-test/cases/$case->id")->assertForbidden();
    expect(rmaHttpCounts())->toBe($before);
});

it('propagates origin ownership evidence and override conflicts atomically without exposing internal details', function (): void {
    $f = new RmaServiceFixture;
    actingAs($f->data->actor);
    $before = rmaHttpCounts();
    $f->data->origin->update(['status' => 'planned']);
    postJson('/__rma-http-test/cases', rmaHttpCase($f))->assertStatus(409);
    $f->data->origin->update(['status' => 'completed']);
    $payload = rmaHttpCase($f);
    $payload['owner_customer_id'] = Customer::factory()->create()->id;
    postJson('/__rma-http-test/cases', $payload)->assertStatus(409);
    expect(rmaHttpCounts())->toBe($before);
    $f->open();
    $order = RepairOrder::firstOrFail();
    $before = rmaHttpCounts();
    postJson("/__rma-http-test/orders/$order->id/assessments", ['idempotency_key' => 'missing-proof', 'classification' => 'warranty', 'justification' => 'Manual'])->assertStatus(409);
    $document = $f->document();
    $document->update(['checksum' => str_repeat('0', 64)]);
    postJson('/__rma-http-test/serials/'.$f->data->serial->id.'/handovers', ['idempotency_key' => 'bad-document',
        'recipient_customer_id' => $f->data->owner->id, 'handed_over_at' => '2026-01-31T00:00:00.000000+00:00',
        'handover_reference' => 'Proof', 'evidence_document_id' => $document->id])->assertStatus(409);
    postJson("/__rma-http-test/orders/$order->id/assessments", ['idempotency_key' => 'bad-override', 'classification' => 'pending_assessment',
        'justification' => 'Manual', 'override_reason' => 'Reason', 'override_document_id' => $document->id])->assertStatus(409);
    expect(rmaHttpCounts())->toBe($before)->and(DB::transactionLevel())->toBe(0);
});

it('reports unexpected failures as safe internal errors rather than validation or business conflicts', function (): void {
    $f = new RmaServiceFixture;
    $case = $f->open();
    actingAs($f->data->actor);
    config(['app.debug' => true]);
    partialMock(RmaService::class, function ($mock): void {
        $mock->shouldReceive('getCase')->times(3)->andThrowExceptions([
            new RuntimeException('SELECT secret FROM private_table; stack-secret'),
            new QueryException('testing', 'SELECT secret FROM private_table', [], new PDOException('private database detail')),
            new TokenMismatchException('CSRF token mismatch.'),
        ]);
    });
    getJson('/__rma-http-test/cases/999999999')->assertNotFound()->assertExactJson(['message' => __('rma.errors.not_found')]);
    $f->data->actor->revokePermissionTo('repair-requests.view');
    getJson('/__rma-http-test/cases/'.$case['id'])->assertForbidden()->assertExactJson(['message' => __('rma.errors.forbidden')]);
    $f->data->actor->givePermissionTo('repair-requests.view');
    $response = getJson('/__rma-http-test/cases/'.$case['id'])->assertStatus(500)
        ->assertExactJson(['message' => __('rma.errors.internal')]);
    expect($response->getContent())->not->toContain('SELECT', 'stack-secret', 'exception', 'trace');
    getJson('/__rma-http-test/cases/'.$case['id'])->assertStatus(500)->assertExactJson(['message' => __('rma.errors.internal')]);
    getJson('/__rma-http-test/cases/'.$case['id'])->assertStatus(419)->assertExactJson(['message' => 'CSRF token mismatch.']);
});

it('preserves RMA command bytes without changing other input or subsequent non RMA normalization', function (string $transport): void {
    $f = new RmaServiceFixture;
    actingAs($f->data->actor);
    Route::middleware(['web', 'auth'])->post('/__normalization-test', function (Request $request) {
        return response()->json($request->only(['idempotency_key', 'ordinary', 'empty', 'nested']));
    });
    /** @param array<string, mixed> $payload */
    $send = function (string $url, array $payload) use ($transport): TestResponse {
        return $transport === 'json' ? postJson($url, $payload)
            : call('POST', $url, $payload, [], [], [
                'CONTENT_TYPE' => $transport === 'form' ? 'application/x-www-form-urlencoded' : 'multipart/form-data',
                'HTTP_ACCEPT' => 'application/json',
            ]);
    };
    $nonRma = function () use ($send): void {
        $send('/__normalization-test', ['idempotency_key' => "  ordinary\0  ", 'ordinary' => '  value  ',
            'empty' => '', 'nested' => ['idempotency_key' => '  nested  ', 'empty' => '   ']])
            ->assertOk()->assertExactJson(['idempotency_key' => 'ordinary', 'ordinary' => 'value', 'empty' => null,
                'nested' => ['idempotency_key' => 'nested', 'empty' => null]]);
    };
    // Non-RMA then RMA, and RMA then non-RMA, in the same application lifecycle.
    $nonRma();
    $keys = ['ordinary', ' leading', 'trailing ', ' both ', "in\0side", "\0leading", "trailing\0",
        'identity', ' identity ', '   ', str_repeat('x', 128), str_repeat('é', 64)];
    foreach ($keys as $index => $key) {
        $payload = ['idempotency_key' => $key, 'item_id' => $f->data->serial->item_id,
            'effective_from' => sprintf('2026-01-%02dT00:00:00.000000+00:00', $index + 1),
            'duration_value' => 12, 'duration_unit' => 'month', 'rule_reference' => '  Approved  '];
        $before = rmaHttpCounts();
        $response = $send('/__rma-http-test/rules', $payload)->assertOk();
        $rule = ProductWarrantyRule::findOrFail($response->json('data.id'));
        $command = RepairCommand::findOrFail($rule->command_id);
        expect($command->idempotency_key)->toBe($key)->and(bin2hex($command->idempotency_key))->toBe(bin2hex($key))
            ->and($rule->rule_reference)->toBe('Approved');
        $after = rmaHttpCounts();
        expect($after['repair_commands'])->toBe($before['repair_commands'] + 1)
            ->and($after['product_warranty_rules'])->toBe($before['product_warranty_rules'] + 1)
            ->and($after['activity_log'])->toBe($before['activity_log'] + 1)
            ->and($after['repair_status_histories'])->toBe($before['repair_status_histories']);
        $send('/__rma-http-test/rules', $payload)->assertOk()->assertExactJson($response->json());
        $send('/__rma-http-test/rules', array_replace($payload, ['duration_value' => 13]))->assertStatus(409);
        expect(rmaHttpCounts())->toBe($after);
        $nonRma();
    }
    $before = rmaHttpCounts();
    foreach ([null, '', str_repeat('x', 129), str_repeat('é', 65), ['invalid']] as $invalid) {
        $send('/__rma-http-test/rules', array_replace($payload, ['idempotency_key' => $invalid]))
            ->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
    }
    unset($payload['idempotency_key']);
    $send('/__rma-http-test/rules', $payload)->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
    $send('/__rma-http-test/rules', array_replace($payload, ['idempotency_key' => 'empty-reference', 'rule_reference' => '   ']))
        ->assertUnprocessable()->assertJsonValidationErrors('rule_reference');
    expect(rmaHttpCounts())->toBe($before);
    $payload = rmaHttpCase($f, ' normalized-case ');
    $payload['reporter_name'] = '  Reporter  ';
    $payload['reporter_contact'] = ['phone' => '  phone  ', 'empty' => '', 'spaces' => '   '];
    $payload['members'][0]['reported_fault'] = '  Fault  ';
    $send('/__rma-http-test/cases', $payload)->assertUnprocessable()
        ->assertJsonValidationErrors(['reporter_contact.empty', 'reporter_contact.spaces']);
    expect(rmaHttpCounts())->toBe($before);
    $payload['reporter_contact'] = ['phone' => '  phone  '];
    $payload['reporter_employee_id'] = '';
    $response = $send('/__rma-http-test/cases', $payload)->assertOk();
    $case = RepairRequest::findOrFail($response->json('data.id'));
    expect($case->reporter_name)->toBe('Reporter')->and($case->reporter_contact_snapshot)
        ->toBe(['phone' => 'phone'])->and($case->reporter_employee_id)->toBeNull()
        ->and(DB::table('repair_request_items')->where('repair_request_id', $case->id)->value('reported_fault'))->toBe('Fault');
    $after = rmaHttpCounts();
    $send('/__rma-http-test/cases', $payload)->assertOk()->assertExactJson($response->json());
    expect(rmaHttpCounts())->toBe($after);
    $nonRma();
})->with(['JSON' => ['json'], 'urlencoded form' => ['form'], 'multipart form' => ['multipart']]);
