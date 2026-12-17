<?php

namespace Modules\Auth\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Mail;
use Modules\Auth\Events\ForgotPasswordEvent;
use Modules\Notifications\Mail\PasswordResetMail;

class SendPasswordResetListener implements ShouldQueue
{
    use InteractsWithQueue;

    public bool $afterCommit = true;

    public function handle(ForgotPasswordEvent $event): void
    {
        Mail::to($event->user->email)->queue(
            new PasswordResetMail($event->user, $event->displayCode, $event->resetUrl)
        );
    }
}
