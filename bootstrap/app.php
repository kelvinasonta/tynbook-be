<?php

use Modules\Shared\Http\Middleware\CheckPlatformMaintenance;
use Modules\Shared\Http\Middleware\EnsureEmailVerified;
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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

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
        // Actual trusted proxy list is applied in AppServiceProvider::boot() from config('app.trusted_proxies')
        // so it remains compatible with `php artisan config:cache`.
        $middleware->trustProxies(at: '*');

        $middleware->alias([
            'super_admin' => EnsureSuperAdmin::class,
            'module' => EnsureModuleEnabled::class,
            'verified_api' => EnsureEmailVerified::class,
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

        $exceptions->reportable(function (Throwable $e): void {
            $webhookUrl = trim((string) config('app.error_alert_webhook_url', ''));
            if ($webhookUrl === '' || app()->runningUnitTests()) {
                return;
            }
            if ($e instanceof HttpExceptionInterface && $e->getStatusCode() < 500) {
                return;
            }

            // Deduplicate identical errors for 5 minutes so alert channels aren't flooded
            $fingerprint = 'err_alert:'.md5($e::class.'|'.$e->getFile().'|'.$e->getLine());
            if (! Cache::add($fingerprint, 1, 300)) {
                return;
            }

            try {
                Http::timeout(3)->post($webhookUrl, [
                    'text' => sprintf(
                        '[%s] %s: %s (%s:%d)',
                        strtoupper((string) config('app.env', 'production')),
                        $e::class,
                        mb_substr($e->getMessage(), 0, 240),
                        basename($e->getFile()),
                        $e->getLine(),
                    ),
                ]);
            } catch (Throwable) {
                // Never let alerting break exception handling
            }
        });

        $exceptions->render(function (QueryException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => 'Something went wrong. Please try again.',
                    'code' => 'SERVER_ERROR',
                ], 500);
            }
        });
    })->create();
