<?php

namespace Modules\Invoicing\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Invoicing\Models\Invoice;
use Modules\Workspace\Models\Business;

class PromiseToPayBroken
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Business $business,
        public readonly Invoice $invoice,
    ) {}
}
