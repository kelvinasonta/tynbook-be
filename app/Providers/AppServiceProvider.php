<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Modules\Shared\Services\RateLimitService;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $trustedProxies = trim((string) config('app.trusted_proxies', '*'));
        $proxies = ($trustedProxies === '' || $trustedProxies === '*')
            ? '*'
            : array_values(array_filter(array_map('trim', explode(',', $trustedProxies))));
        TrustProxies::at($proxies === [] ? '*' : $proxies);

        Password::defaults(function (): Password {
            $rule = Password::min(8)->letters()->numbers();

            return app()->isProduction() ? $rule->uncompromised() : $rule;
        });

        RateLimiter::for('password-reset', fn (Request $request): array => app(RateLimitService::class)->forIpAndEmail(
            $request,
            ipMax: 10,
            emailMax: 3,
            decayMinutes: 15,
            prefix: 'password_reset',
        ));

        RateLimiter::for('password-change', fn (Request $request): array => [
            Limit::perMinutes(15, 5)->by('password_change:user:' . ($request->user()?->id ?? 'guest')),
            Limit::perMinutes(15, 10)->by('password_change:ip:' . $request->ip()),
        ]);

        RateLimiter::for('auth-register', fn (Request $request): Limit => Limit::perMinutes(15, 5)
            ->by('auth_register:ip:' . $request->ip()));

        RateLimiter::for('auth-email-resend', fn (Request $request): array => app(RateLimitService::class)->forIpAndEmail(
            $request,
            ipMax: 10,
            emailMax: 3,
            decayMinutes: 15,
            prefix: 'email_resend',
        ));

        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if (app()->isProduction()) {
                return;
            }

            if (! in_array($event->command, ['migrate:fresh', 'db:wipe'], true)) {
                return;
            }

            $database = $event->input->hasOption('database') ? $event->input->getOption('database') : null;
            if ($database === 'tenant') {
                return;
            }

            app(TenantDatabaseManager::class)->dropAllTenantDatabases();
        });
    }
}
