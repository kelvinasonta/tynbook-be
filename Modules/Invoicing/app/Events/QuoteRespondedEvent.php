<?php

namespace Modules\Invoicing\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Auth\Models\User;
use Modules\Invoicing\Models\Invoice;
use Modules\Workspace\Models\Business;

class QuoteRespondedEvent
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Business $business,
        public readonly Invoice $quote,
        public readonly User $actor,
        public readonly string $decision,
        public readonly string $note,
    ) {}
}
