<?php

namespace Modules\Auth\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Mail;
use Modules\Auth\Events\PasswordChangedEvent;
use Modules\Notifications\Mail\PasswordChangedMail;

class SendPasswordChangedListener implements ShouldQueue
{
    use InteractsWithQueue;

    public bool $afterCommit = true;

    public function handle(PasswordChangedEvent $event): void
    {
        Mail::to($event->user->email)->queue(
            new PasswordChangedMail(
                $event->user,
                $event->changedAt,
                $event->ipAddress,
                $event->resetUrl,
            )
        );
    }
}
