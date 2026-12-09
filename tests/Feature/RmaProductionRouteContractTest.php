<?php

use App\Http\Controllers\Admin\RmaCaseController;
use App\Http\Controllers\Admin\RmaController;
use App\Http\Controllers\Admin\RmaOrderController;
use App\Http\Controllers\Admin\RmaQueryController;
use App\Http\Controllers\Admin\RmaWarrantyController;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Process\Process;

/** @return array<string, array{string, string, class-string, string}> */
function rmaProductionRouteContract(): array
{
    return [
        'cases.store' => ['POST', 'cases', RmaCaseController::class, 'store'],
        'cases.show' => ['GET', 'cases/{case}', RmaCaseController::class, 'show'],
        'cases.history' => ['GET', 'cases/{case}/history', RmaCaseController::class, 'history'],
        'orders.show' => ['GET', 'orders/{order}', RmaOrderController::class, 'show'],
        'orders.history' => ['GET', 'orders/{order}/history', RmaOrderController::class, 'history'],
        'warranty-rules.store' => ['POST', 'warranty-rules', RmaWarrantyController::class, 'publishRule'],
        'items.warranty-rule' => ['GET', 'items/{item}/warranty-rule', RmaWarrantyController::class, 'applicableRule'],
        'serials.handovers.store' => ['POST', 'serials/{serial}/handovers', RmaWarrantyController::class, 'recordHandover'],
        'serials.handovers.index' => ['GET', 'serials/{serial}/handovers', RmaWarrantyController::class, 'handoverHistory'],
        'orders.warranty-assessments.store' => ['POST', 'orders/{order}/warranty-assessments', RmaWarrantyController::class, 'assessWarranty'],
        'orders.warranty-assessments.index' => ['GET', 'orders/{order}/warranty-assessments', RmaWarrantyController::class, 'assessmentHistory'],
    ];
}

it('registers exactly the eleven supported RMA actions within the authenticated verified web architecture', function (): void {
    $all = collect(Route::getRoutes()->getRoutes());
    $rma = $all->filter(fn ($route) => is_subclass_of($route->getAction('controller') ? explode('@', $route->getAction('controller'))[0] : '', RmaController::class))
        ->reject(fn ($route) => $route->getAction('controller') === RmaQueryController::class.'@index');
    expect($rma)->toHaveCount(11)->and($rma->filter(fn ($route) => in_array('GET', $route->methods(), true)))->toHaveCount(7)
        ->and($rma->filter(fn ($route) => in_array('POST', $route->methods(), true)))->toHaveCount(4);
    $names = $all->map(fn ($route) => $route->getName())->filter();
    expect($names->unique()->count())->toBe($names->count());
    $signatures = $all->flatMap(fn ($route) => array_map(fn ($method) => $method.' '.$route->uri(), $route->methods()));
    expect($signatures->unique()->count())->toBe($signatures->count());
    foreach (rmaProductionRouteContract() as $name => [$verb, $uri, $controller, $method]) {
        $route = Route::getRoutes()->getByName('admin.rma.'.$name);
        expect($route)->not->toBeNull();
        assert($route instanceof Illuminate\Routing\Route);
        expect($route->uri())->toBe('admin/rma/'.$uri)->and($route->methods())->toBe($verb === 'GET' ? ['GET', 'HEAD'] : ['POST'])
            ->and($route->getActionName())->toBe($controller.'@'.$method)
            ->and($route->gatherMiddleware())->toContain('web', 'auth', 'verified');
        expect(app('router')->gatherRouteMiddleware($route))->toContain(Authenticate::class, EnsureEmailIsVerified::class,
            PreventRequestForgery::class, SubstituteBindings::class);
        preg_match_all('/\{([^}]+)\}/', $uri, $matches);
        expect($route->parameterNames())->toBe($matches[1]);
        foreach ($matches[1] as $parameter) {
            expect($route->wheres[$parameter])->toBe('[0-9]+');
        }
    }
});

it('generates the registered RMA URLs with the existing frontend route helper without Ziggy or new exposure', function (): void {
    $cases = [];
    $expected = [];
    foreach (rmaProductionRouteContract() as $name => [, $uri]) {
        preg_match_all('/\{([^}]+)\}/', $uri, $matches);
        $parameters = array_fill_keys($matches[1], 17);
        $cases[] = ['name' => 'admin.rma.'.$name, 'params' => $parameters === [] ? (object) [] : $parameters];
        $expected[] = route('admin.rma.'.$name, $parameters, false);
    }
    $script = 'import {route} from "./resources/js/Utils/routes.js"; console.log(JSON.stringify(JSON.parse(process.argv[1]).map(c=>route(c.name,c.params))));';
    $process = new Process(['node', '--input-type=module', '-e', $script, json_encode($cases, JSON_THROW_ON_ERROR)], base_path());
    $process->mustRun();
    expect(json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR))->toBe($expected);
});

it('lists and caches the actual RMA routes without changing the existing local route cache', function (): void {
    $original = app()->getCachedRoutesPath();
    $originalHash = is_file($original) ? hash_file('sha256', $original) : null;
    $relative = 'storage/framework/testing/rma-routes-'.bin2hex(random_bytes(12)).'.php';
    $cache = base_path($relative);
    $environment = ['APP_ROUTES_CACHE' => $relative, 'XDEBUG_MODE' => 'off'];
    $run = function (array $arguments) use ($environment): string {
        $process = new Process([PHP_BINARY, 'artisan', ...$arguments], base_path(), $environment);
        $process->mustRun();

        return $process->getOutput();
    };
    try {
        $uncached = json_decode($run(['route:list', '--path=admin/rma', '--json']), true, 512, JSON_THROW_ON_ERROR);
        expect($uncached)->toHaveCount(19);
        $dataNames = collect($uncached)->pluck('name')->reject(fn ($name) => $name === 'admin.rma.index' || str_starts_with($name, 'admin.rma.queries.'))->values()->all();
        expect($dataNames)->toHaveCount(11)->toEqualCanonicalizing(array_map(fn ($name) => 'admin.rma.'.$name, array_keys(rmaProductionRouteContract())));
        $run(['route:cache']);
        expect(is_file($cache))->toBeTrue();
        $cached = json_decode($run(['route:list', '--path=admin/rma', '--json']), true, 512, JSON_THROW_ON_ERROR);
        expect($cached)->toBe($uncached);
        $run(['route:clear']);
        expect(is_file($cache))->toBeFalse();
    } finally {
        if (is_file($cache)) {
            unlink($cache);
        }
    }
    expect(is_file($original) ? hash_file('sha256', $original) : null)->toBe($originalHash);
});
