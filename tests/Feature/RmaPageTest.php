<?php

use App\Http\Controllers\Admin\RmaPageController;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class);

/** @return array<string, int> */
function rmaPageCounts(): array
{
    $result = [];
    foreach (['repair_commands', 'repair_requests', 'repair_request_items', 'repair_orders', 'active_repair_claims',
        'product_warranty_rules', 'product_handover_evidences', 'warranty_assessments', 'repair_status_histories', 'activity_log'] as $table) {
        $result[$table] = DB::table($table)->count();
    }

    return $result;
}

it('protects the real page with authentication verified email and independent RMA permissions', function (): void {
    $url = route('admin.rma.index', [], false);
    get($url)->assertRedirect(route('login'));
    $user = User::factory()->unverified()->create();
    $user->givePermissionTo('repair-requests.view');
    actingAs($user)->get($url)->assertRedirect(route('verification.notice'));
    $user->forceFill(['email_verified_at' => now()])->save();
    get($url)->assertOk();
    $user->syncPermissions(['dashboard.view', 'repair-orders.warranty-override']);
    get($url)->assertForbidden();
});

it('matches page entry and capability props to all sixteen independent permission combinations without domain writes', function (): void {
    $permissions = ['repair-requests.view', 'repair-requests.create', 'repair-orders.view', 'repair-orders.warranty'];
    $names = ['viewCases', 'openCase', 'viewOrders', 'warranty'];
    $counts = rmaPageCounts();
    for ($mask = 0; $mask < 16; $mask++) {
        $user = User::factory()->create();
        $expected = [];
        foreach ($permissions as $index => $permission) {
            $expected[$names[$index]] = (bool) ($mask & (1 << $index));
            if ($expected[$names[$index]]) {
                $user->givePermissionTo($permission);
            }
        }
        $user->givePermissionTo('repair-orders.warranty-override');
        $response = actingAs($user)->get(route('admin.rma.index', [], false));
        if ($mask === 0) {
            $response->assertForbidden();
        } else {
            $response->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Admin/Rma/Index')->where('capabilities', $expected)
                ->missing('cases')->missing('orders')->missing('commands')->missing('histories')->missing('evidences'));
        }
    }
    expect(rmaPageCounts())->toBe($counts);
});

it('allows the static entry for super admin but retains Employee guards on business operations', function (): void {
    $user = User::factory()->create();
    $user->assignRole('super-admin');
    actingAs($user);
    $counts = rmaPageCounts();
    get(route('admin.rma.index', [], false))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Admin/Rma/Index')->where('capabilities', ['viewCases' => true, 'openCase' => true, 'viewOrders' => true, 'warranty' => true]));
    postJson(route('admin.rma.cases.store', [], false))->assertForbidden();
    $employee = Employee::factory()->create(['user_id' => $user->id, 'is_active' => false]);
    get(route('admin.rma.index', [], false))->assertOk();
    postJson(route('admin.rma.warranty-rules.store', [], false))->assertForbidden();
    $employee->update(['is_active' => true, 'left_at' => now()->subDay()]);
    postJson(route('admin.rma.cases.store', [], false))->assertForbidden();
    expect(rmaPageCounts())->toBe($counts);
});

it('registers a separate resolvable read only Inertia page without querying RMA records', function (): void {
    $route = Route::getRoutes()->getByName('admin.rma.index');
    expect($route)->not->toBeNull();
    assert($route instanceof Illuminate\Routing\Route);
    expect($route->uri())->toBe('admin/rma')->and($route->methods())->toBe(['GET', 'HEAD'])
        ->and($route->getActionName())->toBe(RmaPageController::class)
        ->and($route->gatherMiddleware())->toContain('web', 'auth', 'verified');
    expect(is_file(resource_path('js/Pages/Admin/Rma/Index.vue')))->toBeTrue();
    $user = User::factory()->create();
    $user->givePermissionTo('repair-requests.view');
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    actingAs($user)->get(route('admin.rma.index', [], false))->assertOk();
    expect(implode(' ', $queries))->not->toMatch('/repair_commands|repair_requests|repair_orders|active_repair_claims|warranty_assessments|product_handover_evidences|repair_status_histories|activity_log/i');
});
