<?php

namespace Modules\Auth\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Auth\Actions\SendEmailVerificationAction;
use Modules\Auth\Events\EmailVerificationRequested;

class SendEmailVerificationListener implements ShouldQueue
{
    use InteractsWithQueue;

    public bool $afterCommit = true;

    public function __construct(
        private readonly SendEmailVerificationAction $sendAction,
    ) {}

    public function handle(EmailVerificationRequested $event): void
    {
        $this->sendAction->execute($event->user, $event->frontendUrl);
    }
}
