<?php

use App\Models\Customer;
use App\Models\Document;
use App\Models\Employee;
use App\Models\Item;
use App\Models\User;
use App\Policies\DocumentPolicy;
use App\Repositories\Contracts\RmaQueryRepositoryInterface;
use App\Services\Admin\RmaService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Mockery\CompositeExpectation;
use Mockery\MockInterface;
use Tests\Support\RmaServiceFixture;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    RefreshDatabaseState::$migrated = false;
    Artisan::call('migrate:fresh', ['--seeder' => RolesAndPermissionsSeeder::class]);
    CarbonImmutable::setTestNow('2026-12-08 12:00:00 UTC');
});

afterEach(fn () => CarbonImmutable::setTestNow());

function rmaQueryUrl(string $kind, array $parameters = []): string
{
    return route('admin.rma.queries.'.$kind, [], false).'?'.http_build_query($parameters);
}

function rmaQueryUser(array $permissions): User
{
    $user = User::factory()->create();
    Employee::factory()->create(['user_id' => $user->id, 'is_active' => true, 'left_at' => null]);
    $user->givePermissionTo($permissions);

    return $user;
}

/** Hash all domain rows, not just counts: session/auth test setup is deliberately excluded. */
function rmaQueryState(): array
{
    $result = [];
    foreach (['repair_commands', 'repair_requests', 'repair_request_items', 'repair_orders', 'active_repair_claims',
        'product_warranty_rules', 'product_handover_evidences', 'warranty_assessments', 'repair_status_histories', 'activity_log',
        'stock_movements', 'stock_balances', 'stock_reservations', 'purchase_orders', 'purchase_requisitions', 'goods_receipts'] as $table) {
        $key = $table === 'active_repair_claims' ? 'item_instance_id' : 'id';
        $result[$table] = hash('sha256', json_encode(DB::table($table)->orderBy($key)->get()->all(), JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }

    return $result;
}

it('registers seven distinct read only query routes with the actual admin middleware and no mutation verbs', function (): void {
    foreach (['customers', 'items', 'serials', 'cases', 'orders', 'documents', 'corrections'] as $kind) {
        $route = Route::getRoutes()->getByName('admin.rma.queries.'.$kind);
        expect($route)->not->toBeNull();
        assert($route instanceof Illuminate\Routing\Route);
        expect($route->uri())->toBe('admin/rma/queries/'.$kind)->and($route->methods())->toBe(['GET', 'HEAD'])
            ->and($route->gatherMiddleware())->toContain('web', 'auth', 'verified');
        getJson(rmaQueryUrl($kind))->assertUnauthorized();
    }
    $user = rmaQueryUser(['repair-requests.create']);
    actingAs($user);
    postJson(rmaQueryUrl('customers'))->assertStatus(405);
    $user->forceFill(['email_verified_at' => null])->save();
    getJson(rmaQueryUrl('customers', ['context' => 'case_open']))->assertForbidden();
});

it('returns exact minimal DTOs for all seven queries and never writes domain inventory procurement or audit rows', function (): void {
    $f = new RmaServiceFixture;
    $d = $f->data;
    $opened = $f->open();
    $evidence = $f->handover();
    $document = $f->document();
    $state = rmaQueryState();
    $targets = [
        ['customers', ['context' => 'case_open', 'search' => $d->owner->code], ['id', 'code', 'name']],
        ['items', ['context' => 'rule_publish', 'search' => $d->serial->item->item_number], ['id', 'item_number', 'name']],
        ['serials', ['context' => 'case_open', 'customer_id' => $d->owner->id, 'search' => $d->serial->serial_number], ['id', 'serial_number', 'item_id', 'item_number', 'item_name']],
        ['cases', ['search' => $opened['number']], ['id', 'case_number']],
        ['orders', ['search' => $opened['orders'][0]['number']], ['id', 'work_order_number']],
        ['documents', ['context' => 'handover_record', 'serial_id' => $d->serial->id, 'search' => $document->title], ['id', 'title', 'original_filename', 'version']],
        ['corrections', ['serial_id' => $d->serial->id, 'search' => 'Verified'], ['id', 'handover_reference', 'handed_over_at']],
    ];
    foreach ($targets as [$kind, $parameters, $fields]) {
        $response = getJson(rmaQueryUrl($kind, $parameters))->assertOk();
        expect(array_keys($response->json()))->toBe(['data']);
        expect(array_keys($response->json('data')))->toBe(['data', 'current_page', 'per_page', 'total', 'last_page']);
        expect($response->json('data.total'))->toBeGreaterThan(0);
        expect(array_keys($response->json('data.data.0')))->toBe($fields);
        getJson(rmaQueryUrl($kind, array_replace($parameters, ['search' => ''])))->assertOk()->assertJsonPath('data.total', 0);
        getJson(rmaQueryUrl($kind, array_replace($parameters, ['search' => 'NO-SUCH-RECORD'])))->assertOk()->assertJsonPath('data.total', 0);
        getJson(rmaQueryUrl($kind, array_replace($parameters, ['page' => 1001])))->assertUnprocessable();
    }
    expect(rmaQueryState())->toBe($state);
});

it('enforces independent operation permissions for all selection contexts without master data administration grants', function (): void {
    $f = new RmaServiceFixture;
    $opened = $f->open();
    $proof = $f->handover();
    $serial = $f->data->serial->id;
    $targets = [
        ['customers', ['context' => 'case_open'], ['repair-requests.create']],
        ['customers', ['context' => 'handover_record'], ['repair-orders.warranty', 'documents.view']],
        ['items', ['context' => 'rule_publish'], ['repair-orders.warranty']],
        ['items', ['context' => 'rule_read'], ['repair-orders.view']],
        ['serials', ['context' => 'case_open', 'customer_id' => $f->data->owner->id], ['repair-requests.create']],
        ['serials', ['context' => 'handover_record'], ['repair-orders.warranty', 'documents.view']],
        ['serials', ['context' => 'handover_history'], ['repair-orders.view', 'documents.view']],
        ['serials', ['context' => 'handover_correct'], ['repair-orders.warranty', 'documents.view']],
        ['cases', [], ['repair-requests.view']], ['orders', [], ['repair-orders.view']],
        ['documents', ['context' => 'handover_record', 'serial_id' => $serial], ['repair-orders.warranty', 'documents.view']],
        ['documents', ['context' => 'handover_correct', 'serial_id' => $serial, 'evidence_id' => $proof['id']], ['repair-orders.warranty', 'documents.view']],
        ['documents', ['context' => 'assessment', 'order_id' => $opened['orders'][0]['id']], ['repair-orders.warranty', 'repair-requests.view', 'repair-orders.view', 'documents.view']],
        ['documents', ['context' => 'override', 'order_id' => $opened['orders'][0]['id']], ['repair-orders.warranty', 'repair-requests.view', 'repair-orders.view', 'repair-orders.warranty-override', 'documents.view']],
        ['corrections', ['serial_id' => $serial], ['repair-orders.warranty', 'documents.view']],
    ];
    foreach ($targets as [$kind, $parameters, $permissions]) {
        $user = rmaQueryUser($permissions);
        actingAs($user);
        getJson(rmaQueryUrl($kind, $parameters))->assertOk();
        foreach ($permissions as $permission) {
            $user->revokePermissionTo($permission);
            getJson(rmaQueryUrl($kind, $parameters))->assertForbidden();
            $user->givePermissionTo($permission);
        }
        foreach ([[], ['repair-orders.warranty-override'], ['documents.view']] as $insufficient) {
            $user->syncPermissions($insufficient);
            getJson(rmaQueryUrl($kind, $parameters))->assertForbidden();
        }
    }
    $creator = rmaQueryUser(['repair-requests.create']);
    actingAs($creator);
    getJson(rmaQueryUrl('customers', ['context' => 'case_open', 'search' => $f->data->owner->code]))->assertOk();
    getJson(route('admin.customers.index'))->assertForbidden();
    getJson(route('admin.items.index'))->assertForbidden();
    getJson(route('admin.employees.index'))->assertForbidden();
});

it('retains mandatory active Employee guards for super admin and revokes cached query access', function (): void {
    $user = User::factory()->create();
    $user->assignRole('super-admin');
    actingAs($user);
    getJson(rmaQueryUrl('cases'))->assertForbidden();
    $employee = Employee::factory()->create(['user_id' => $user->id, 'is_active' => false]);
    getJson(rmaQueryUrl('cases'))->assertForbidden();
    $employee->update(['is_active' => true, 'left_at' => now()->subDay()]);
    getJson(rmaQueryUrl('cases'))->assertForbidden();
    $employee->update(['left_at' => null]);
    getJson(rmaQueryUrl('cases'))->assertOk();
    $user->removeRole('super-admin');
    $user->givePermissionTo('repair-requests.view');
    getJson(rmaQueryUrl('cases'))->assertOk();
    $user->revokePermissionTo('repair-requests.view');
    getJson(rmaQueryUrl('cases'))->assertForbidden();
    // Permission denial precedes context existence, preventing unauthorized target probes.
    getJson(rmaQueryUrl('documents', ['context' => 'assessment', 'order_id' => 2147483647]))->assertForbidden();
});

it('bounds literal search and stable database pagination and rejects invalid or unrelated contexts', function (): void {
    actingAs(rmaQueryUser(['repair-requests.create']));
    for ($i = 0; $i < 13; $i++) {
        Customer::factory()->create(['code' => sprintf('Q%%%02d', $i), 'name' => 'Duplicate label', 'email' => 'private@example.test', 'billing_address' => 'private']);
    }
    Customer::factory()->create(['code' => 'Qxxx', 'name' => 'Other']);
    $base = ['context' => 'case_open', 'search' => 'Q%', 'per_page' => 10];
    $first = getJson(rmaQueryUrl('customers', $base))->assertOk()->assertJsonPath('data.total', 13)->assertJsonCount(10, 'data.data');
    $second = getJson(rmaQueryUrl('customers', $base + ['page' => 2]))->assertOk()->assertJsonCount(3, 'data.data');
    expect($first->json('data.data'))->toBe(getJson(rmaQueryUrl('customers', $base))->json('data.data'));
    expect(array_intersect(array_column($first->json('data.data'), 'id'), array_column($second->json('data.data'), 'id')))->toBe([]);
    expect(json_encode($first->json()))->not->toContain('private');
    foreach ([['per_page' => 10000], ['per_page' => 0], ['page' => -1], ['page' => 1001], ['search' => str_repeat('x', 129)], ['context' => 'override'], ['customer_id' => 1]] as $invalid) {
        getJson(rmaQueryUrl('customers', array_replace($base, $invalid)))->assertUnprocessable();
    }
    getJson(rmaQueryUrl('serials', ['context' => 'case_open']))->assertUnprocessable();
    getJson(rmaQueryUrl('serials', ['context' => 'handover_record', 'customer_id' => 1]))->assertUnprocessable();
});

it('scopes case serials by authoritative owner while handover contexts allow recipient changes and exact old serial strings', function (): void {
    $f = new RmaServiceFixture;
    $f->data->serial->update(['serial_number' => '01', 'created_at' => '2000-01-01']);
    $otherSerial = $f->secondSerial();
    $otherSerial->update(['serial_number' => '1']);
    $owner = $f->data->owner;
    $other = Customer::factory()->create();
    $case = ['context' => 'case_open', 'customer_id' => $owner->id, 'search' => '01'];
    getJson(rmaQueryUrl('serials', $case))->assertOk()->assertJsonPath('data.data.0.serial_number', '01');
    getJson(rmaQueryUrl('serials', array_replace($case, ['customer_id' => $other->id])))->assertOk()->assertJsonPath('data.total', 0);
    $different = getJson(rmaQueryUrl('serials', array_replace($case, ['search' => '1'])))->assertOk();
    expect(array_column($different->json('data.data'), 'serial_number'))->toContain('1');
    expect(in_array('01', array_column($different->json('data.data'), 'serial_number'), true))->toBeFalse();
    $proof = app(RmaService::class)->recordHandover('recipient-change', $f->data->serial->id, $other->id,
        CarbonImmutable::parse('2026-02-01 UTC'), 'Recipient change', $f->document()->id);
    getJson(rmaQueryUrl('serials', $case))->assertOk()->assertJsonPath('data.total', 0);
    getJson(rmaQueryUrl('serials', array_replace($case, ['customer_id' => $other->id])))->assertOk()->assertJsonPath('data.total', 1);
    getJson(rmaQueryUrl('serials', ['context' => 'handover_record', 'search' => '01']))->assertOk()->assertJsonPath('data.total', 1);
    // The result is not a reservation or a proof of mutation eligibility.
    expect(DB::table('active_repair_claims')->count())->toBe(0);
    expect(fn () => $f->open('wrong-owner'))->toThrow(DomainException::class);
    $payload = ['serial_id' => $otherSerial->id, 'serial_number' => '1', 'reported_fault' => 'fault'];
    app(RmaService::class)->openCase('first-claim', $owner->id, 'Reporter', [], [$payload]);
    getJson(rmaQueryUrl('serials', array_replace($case, ['search' => '1'])))->assertOk();
    expect(fn () => app(RmaService::class)->openCase('duplicate-claim', $owner->id, 'Reporter', [], [$payload]))->toThrow(DomainException::class);
    getJson(rmaQueryUrl('serials', array_replace($case, ['customer_id' => 2147483647])))->assertNotFound();
    $spaced = $f->secondSerial();
    $spaced->update(['serial_number' => ' 01 ']);
    getJson(rmaQueryUrl('serials', array_replace($case, ['search' => ' 01 '])))->assertOk()
        ->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.serial_number', ' 01 ');
});

it('filters document structural eligibility before counts and preserves record specific Document authorization and safe errors', function (): void {
    $f = new RmaServiceFixture;
    $good = $f->document();
    $good->update(['title' => 'Query proof', 'original_filename' => 'proof.pdf']);
    Document::factory()->create(['title' => 'Query bad checksum', 'checksum' => 'invalid']);
    Document::factory()->create(['title' => 'Query no path', 'path' => '']);
    $base = ['context' => 'handover_record', 'serial_id' => $f->data->serial->id, 'search' => 'Query'];
    $result = getJson(rmaQueryUrl('documents', $base))->assertOk()->assertJsonPath('data.total', 1);
    expect($result->json('data.data'))->toBe([['id' => $good->id, 'title' => 'Query proof', 'original_filename' => 'proof.pdf', 'version' => 1]]);
    $deny = new class extends DocumentPolicy
    {
        public function view(User $user, Document $document): bool
        {
            return false;
        }
    };
    Gate::policy(Document::class, $deny::class);
    getJson(rmaQueryUrl('documents', $base))->assertForbidden()->assertJsonMissingPath('data');
    $f->data->actor->revokePermissionTo('documents.view');
    getJson(rmaQueryUrl('documents', $base))->assertForbidden();
    getJson(rmaQueryUrl('documents', array_replace($base, ['serial_id' => 2147483647])))->assertForbidden();
    $f->data->actor->givePermissionTo('documents.view');
    getJson(rmaQueryUrl('documents', array_replace($base, ['serial_id' => 2147483647])))->assertNotFound();
});

it('selects only unsuperseded same serial correction references without granting full history', function (): void {
    $f = new RmaServiceFixture;
    $old = $f->handover('original');
    $new = $f->handover('correction', $old['id']);
    $f->data->actor->syncPermissions(['repair-orders.warranty', 'documents.view']);
    $base = ['serial_id' => $f->data->serial->id, 'search' => 'Verified'];
    $result = getJson(rmaQueryUrl('corrections', $base))->assertOk()->assertJsonPath('data.total', 1);
    expect($result->json('data.data.0.id'))->toBe($new['id']);
    expect(array_keys($result->json('data.data.0')))->toBe(['id', 'handover_reference', 'handed_over_at']);
    getJson(route('admin.rma.serials.handovers.index', ['serial' => $base['serial_id']]))->assertForbidden();
    $doc = ['context' => 'handover_correct', 'serial_id' => $base['serial_id'], 'evidence_id' => $old['id'], 'search' => 'x'];
    getJson(rmaQueryUrl('documents', $doc))->assertNotFound();
    getJson(rmaQueryUrl('documents', array_replace($doc, ['evidence_id' => $new['id']])))->assertOk();
    getJson(rmaQueryUrl('documents', array_replace($doc, ['serial_id' => $f->secondSerial()->id])))->assertNotFound();
});

it('keeps bounded query counts independent of result size and sanitizes unexpected query errors', function (): void {
    actingAs(rmaQueryUser(['repair-orders.warranty']));
    Item::factory()->count(25)->create(['name' => 'Query Item']);
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    getJson(rmaQueryUrl('items', ['context' => 'rule_publish', 'search' => 'Query', 'per_page' => 25]))->assertOk()->assertJsonCount(25, 'data.data');
    $itemQueries = array_values(array_filter($queries, fn ($sql) => str_contains(strtolower($sql), 'from "items"') || str_contains(strtolower($sql), 'from `items`')));
    expect($itemQueries)->toHaveCount(2);
    expect(strtolower($itemQueries[1]))->toContain('limit 25');
    $mock = Mockery::mock(RmaQueryRepositoryInterface::class, static function (MockInterface $mock): void {
        $expectation = $mock->shouldReceive('search');
        if (! $expectation instanceof CompositeExpectation) {
            throw new LogicException('Mockery did not create a concrete method expectation.');
        }
        $expectation->__call('once', []);
        $expectation->__call('andThrow', [new RuntimeException('SELECT private password trace')]);
    });
    app()->instance(RmaQueryRepositoryInterface::class, $mock);
    Route::getRoutes()->getByName('admin.rma.queries.items')->flushController();
    $response = getJson(rmaQueryUrl('items', ['context' => 'rule_publish', 'search' => 'Query']))->assertStatus(500);
    expect($response->json())->toBe(['message' => __('rma.errors.internal')]);
});
