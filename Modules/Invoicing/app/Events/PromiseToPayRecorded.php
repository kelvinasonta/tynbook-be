<?php

namespace Modules\Invoicing\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Invoicing\Models\Invoice;
use Modules\Workspace\Models\Business;

class PromiseToPayRecorded
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Business $business,
        public readonly Invoice $invoice,
        public readonly string $promisedDate,
        public readonly ?string $note = null,
    ) {}
}
