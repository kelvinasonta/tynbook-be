<?php

namespace Modules\Notifications\Listeners;

use Illuminate\Mail\Events\MessageSent;
use Modules\Notifications\Models\EmailLog;

class MarkEmailLogSentListener
{
    public function handle(MessageSent $event): void
    {
        $header = $event->message->getHeaders()->get('X-Tynbook-Email-Log-Id');
        if (! $header) {
            return;
        }

        $logId = (int) $header->getBodyAsString();
        if ($logId <= 0) {
            return;
        }

        EmailLog::whereKey($logId)
            ->where('status', 'queued')
            ->update([
                'status' => 'sent',
                'sent_at' => now(),
            ]);
    }
}
