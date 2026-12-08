<?php

use Modules\Shared\Http\Middleware\CheckPlatformMaintenance;
use Modules\Shared\Http\Middleware\EnsureModuleEnabled;
use Modules\Shared\Http\Middleware\EnsureSuperAdmin;
use Modules\Shared\Http\Middleware\ResolveUuidInputs;
use Modules\Shared\Http\Middleware\SecurityHeaders;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withBroadcasting(
        __DIR__ . '/../routes/channels.php',
        ['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum']],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');

        $middleware->alias([
            'super_admin' => EnsureSuperAdmin::class,
            'module' => EnsureModuleEnabled::class,
        ]);

        $middleware->appendToPriorityList(
            AuthenticatesRequests::class,
            CheckPlatformMaintenance::class,
        );

        $middleware->api(append: [
            CheckPlatformMaintenance::class,
            SecurityHeaders::class,
            ResolveUuidInputs::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn(Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (QueryException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => 'Something went wrong. Please try again.',
                    'code' => 'SERVER_ERROR',
                ], 500);
            }
        });
    })->create();
