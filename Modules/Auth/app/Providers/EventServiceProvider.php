<?php

namespace Modules\Auth\Providers;

use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Modules\Auth\Events\EmailVerificationRequested;
use Modules\Auth\Events\ForgotPasswordEvent;
use Modules\Auth\Events\PasswordChangedEvent;
use Modules\Auth\Listeners\SendEmailVerificationListener;
use Modules\Auth\Listeners\SendPasswordChangedListener;
use Modules\Auth\Listeners\SendPasswordResetListener;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event handler mappings for the module.
     *
     * Laravel discovers listeners only in the application's own event service provider, not in this one.
     * List the module's listeners here, or add the module's Listeners directory to the application's
     * discovery paths with withEvents(discover: [...]) in bootstrap/app.php.
     *
     * @var array<string, array<int, string>>
     */
    protected $listen = [
        EmailVerificationRequested::class => [
            SendEmailVerificationListener::class,
        ],
        ForgotPasswordEvent::class => [
            SendPasswordResetListener::class,
        ],
        PasswordChangedEvent::class => [
            SendPasswordChangedListener::class,
        ],
    ];

    /**
     * Keep Laravel's email verification listener from being registered once more for this module.
     *
     * The application's event service provider already registers it; without this override,
     * each module would send the verification email again.
     */
    protected function configureEmailVerification(): void {}
}
