<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Actions\IssueCreditNoteAction;
use Modules\Invoicing\Events\InvoicePaidEvent;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Services\InvoiceService;
use Modules\Payments\Models\Payment;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\RoleService;
use Tests\TestCase;

class CreditNotePaidTransitionTest extends TestCase
{
    use RefreshDatabase;

    public function test_paying_remaining_balance_after_partial_credit_note_marks_invoice_paid_and_dispatches_event(): void
    {
        Event::fake([InvoicePaidEvent::class]);

        $owner = User::factory()->create(['email_verified_at' => now()]);
        $business = Business::create([
            'owner_id' => $owner->id,
            'name' => 'Credit Note Corp',
            'slug' => 'credit-note-corp',
            'currency' => 'NGN',
            'vat_registered' => false,
            'default_vat_rate' => 0,
            'wht_agent' => false,
            'default_wht_rate' => 0,
            'plan' => 'business',
            'status' => 'active',
        ]);

        $roles = app(RoleService::class);
        $roles->ensureDefaultRoles($business);
        $business->users()->attach($owner->id, [
            'role' => 'owner',
            'role_id' => $roles->resolveRole($business, 'owner')?->id,
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Ada Buyer',
            'email' => 'ada@example.test',
            'phone' => '08030000001',
        ]);

        $invoiceService = app(InvoiceService::class);
        $invoice = $invoiceService->create($business, $customer, [
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(14)->toDateString(),
            'mark_sent' => true,
            'items' => [
                [
                    'description' => 'Consulting',
                    'quantity' => 1,
                    'unit_price_kobo' => 100_000,
                ],
            ],
        ], $owner);

        // Issue a partial credit note for 40,000 kobo (leaving 60,000 kobo)
        app(IssueCreditNoteAction::class)->execute($business, $invoice, $owner, [
            'reason' => 'Partial adjustment',
            'amount_kobo' => 40_000,
        ]);

        $invoice->refresh();
        $this->assertSame(60_000, $invoice->balance_kobo);
        $this->assertNotSame(Invoice::STATUS_PAID, $invoice->status);

        // Pay the remaining 60,000 kobo
        $invoiceService->recordPayment($invoice, [
            'amount_kobo' => 60_000,
            'method' => 'bank_transfer',
            'reference' => 'CN-PAY-001',
        ], Payment::STATUS_CONFIRMED);

        $invoice->refresh();
        $this->assertSame(Invoice::STATUS_PAID, $invoice->status);
        $this->assertSame(0, $invoice->balance_kobo);

        Event::assertDispatched(InvoicePaidEvent::class, function (InvoicePaidEvent $event) use ($invoice): bool {
            return $event->invoice->id === $invoice->id;
        });
    }
}
