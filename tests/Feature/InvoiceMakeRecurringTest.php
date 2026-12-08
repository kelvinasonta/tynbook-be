<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Models\InvoiceItem;
use Modules\Invoicing\Models\RecurringInvoice;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\RoleService;
use Tests\TestCase;

class InvoiceMakeRecurringTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_convert_existing_invoice_into_recurring_schedule(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['plan' => 'business'])->save();
        $business = Business::create([
            'owner_id' => $user->id,
            'name' => 'Make Recurring Ltd',
            'email' => 'owner@makerec.ng',
            'phone' => '08055553333',
        ]);
        $business->forceFill(['plan' => 'business'])->save();

        app(RoleService::class)->ensureDefaultRoles($business);
        $ownerRole = app(RoleService::class)->resolveRole($business, 'owner');
        $business->users()->attach($user->id, [
            'role' => 'owner',
            'role_id' => $ownerRole?->id,
            'status' => 'active',
        ]);
        $user->forceFill(['active_business_id' => $business->id])->save();

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Acme Retainer Client',
            'email' => 'billing@acme.ng',
            'phone' => '08011112222',
            'customer_type' => 'business',
            'currency' => 'NGN',
        ]);

        $invoice = Invoice::forceCreate([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'document_type' => Invoice::DOC_INVOICE,
            'invoice_number' => 'INV-0042',
            'public_token' => 'tok_make_rec_0042',
            'issue_date' => '2026-12-01',
            'due_date' => '2026-12-15',
            'status' => Invoice::STATUS_SENT,
            'subtotal_kobo' => 15000000,
            'vat_rate' => 7.5,
            'vat_kobo' => 1125000,
            'total_kobo' => 16125000,
            'net_payable_kobo' => 16125000,
            'paid_kobo' => 0,
            'notes' => 'Monthly retainer',
        ]);

        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'description' => 'Monthly Managed Services',
            'quantity' => 1,
            'unit_price_kobo' => 15000000,
            'tax_treatment' => Invoice::TAX_TAXABLE,
            'discount_kobo' => 0,
            'line_total_kobo' => 15000000,
            'vat_kobo' => 1125000,
        ]);

        Sanctum::actingAs($user);

        $this->postJson("/api/invoices/{$invoice->id}/make-recurring", [
            'title' => 'Acme Monthly Retainer',
            'frequency' => RecurringInvoice::FREQ_MONTHLY,
            'start_date' => '2027-01-01',
            'auto_send_email' => true,
        ])
            ->assertCreated()
            ->assertJsonPath('recurring_invoice.title', 'Acme Monthly Retainer')
            ->assertJsonPath('recurring_invoice.frequency', RecurringInvoice::FREQ_MONTHLY)
            ->assertJsonPath('recurring_invoice.due_days', 14);

        $this->assertDatabaseHas('recurring_invoices', [
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'title' => 'Acme Monthly Retainer',
            'frequency' => RecurringInvoice::FREQ_MONTHLY,
            'status' => RecurringInvoice::STATUS_ACTIVE,
        ]);
    }
}
