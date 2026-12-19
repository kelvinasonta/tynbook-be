<?php

namespace Modules\Invoicing\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Auth\Models\User;
use Modules\Invoicing\Models\Invoice;
use Modules\Workspace\Models\Business;

class InvoiceVoidedEvent
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Business $business,
        public readonly Invoice $invoice,
        public readonly User $actor,
    ) {}
}
