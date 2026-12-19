<?php

namespace Modules\Payments\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Payments\Models\Payment;
use Modules\Workspace\Models\Business;

class PaymentRejectedEvent
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Business $business,
        public readonly Payment $payment,
        public readonly ?string $frontendUrl = null,
    ) {}
}
