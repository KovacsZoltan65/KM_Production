<?php

use App\Console\Commands\AssertSafeTestingEnvironment;
use App\Console\Commands\DatabaseRoundTrip;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\PreserveRmaCommandInput;
use App\Http\Middleware\SetLocaleFromSession;
use App\Http\Responses\RmaExceptions;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withCommands([
        AssertSafeTestingEnvironment::class,
        DatabaseRoundTrip::class,
    ])
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            SetLocaleFromSession::class,
            HandleInertiaRequests::class,
        ]);

        $middleware->replace(TrimStrings::class, PreserveRmaCommandInput::class);

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || RmaExceptions::handles($request),
        );
        $exceptions->render(function (DomainException $exception, Request $request) {
            if (RmaExceptions::handles($request)) {
                return response()->json(['message' => __('rma.errors.conflict')], 409);
            }
        });
    })->create();
