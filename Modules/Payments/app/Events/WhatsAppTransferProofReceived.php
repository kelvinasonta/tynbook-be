<?php

namespace Modules\Payments\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Workspace\Models\Business;

class WhatsAppTransferProofReceived
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Business $business,
        public readonly Invoice $invoice,
        public readonly Payment $payment,
        public readonly ?string $documentUuid = null,
        public readonly bool $vaultQuotaExceeded = false,
    ) {}
}
