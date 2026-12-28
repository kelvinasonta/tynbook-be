<?php

namespace Modules\Invoicing\Listeners;

use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Modules\Invoicing\Events\InvoicePaidEvent;
use Modules\Invoicing\Events\PromiseToPayBroken;
use Modules\Invoicing\Services\PayerBehaviorScoringService;

class UpdateCustomerPayerProfileListener implements ShouldQueueAfterCommit
{
    public function __construct(
        private readonly PayerBehaviorScoringService $scoring,
    ) {}

    public function handleInvoicePaid(InvoicePaidEvent $event): void
    {
        $invoice = $event->invoice->loadMissing(['business', 'customer']);
        if (! $invoice->business || ! $invoice->customer) {
            return;
        }

        $this->scoring->recalculateForCustomer($invoice->business, $invoice->customer);
    }

    public function handlePromiseBroken(PromiseToPayBroken $event): void
    {
        $invoice = $event->invoice->loadMissing('customer');
        if (! $invoice->customer) {
            return;
        }

        $this->scoring->recalculateForCustomer($event->business, $invoice->customer);
    }
}
