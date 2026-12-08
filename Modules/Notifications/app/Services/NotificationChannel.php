<?php

namespace Modules\Notifications\Services;

use Modules\Invoicing\Models\Invoice;

interface NotificationChannel
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function send(Invoice $invoice, string $recipient, string $message, string $paymentLink, array $options = []): NotificationResult;
}
