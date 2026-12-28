<?php

namespace Modules\Invoicing\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Actions\EnsureCustomerPortalTokenAction;
use Modules\Invoicing\Models\CreditNote;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Shared\Support\SecurityHelpers;

class CustomerPortalService
{
    public function __construct(
        private readonly EnsureCustomerPortalTokenAction $ensureToken,
    ) {}

    /**
     * @return array{portal_token: string, portal_url: string, portal_path: string}
     */
    public function linkPayload(Customer $customer): array
    {
        $customer = $this->ensureToken->execute($customer);
        $frontendBase = SecurityHelpers::resolveTrustedFrontendUrl();

        return [
            'portal_token' => $customer->portal_token,
            'portal_url' => "{$frontendBase}/c/{$customer->portal_token}",
            'portal_path' => "/c/{$customer->portal_token}",
        ];
    }

    /**
     * Build public customer portal data for a token.
     *
     * @return array<string, mixed>
     *
     * @throws AuthorizationException
     */
    public function publicPortalPayload(string $token): array
    {
        $customer = Customer::with('business')
            ->where('portal_token', $token)
            ->firstOrFail();

        if (! $customer->portal_enabled) {
            throw new AuthorizationException('This client portal link is disabled.');
        }

        $business = $customer->business;
        if (! $business || in_array($business->status, ['suspended', 'archived'], true)) {
            throw new AuthorizationException('This organization is unavailable.');
        }

        $invoices = Invoice::with('milestones')
            ->where('business_id', $business->id)
            ->where('customer_id', $customer->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereNotIn('status', [Invoice::STATUS_DRAFT, Invoice::STATUS_VOID])
            ->latest('issue_date')
            ->limit(50)
            ->get();

        $totalBilled = (int) $invoices->sum('effective_payable_kobo');
        $totalPaid = (int) $invoices->sum('paid_kobo');
        $totalBalance = (int) $invoices->sum('balance_kobo');

        $payments = Payment::with(['invoice:id,uuid,invoice_number', 'receipt:id,payment_id,public_token,receipt_number'])
            ->where('business_id', $business->id)
            ->where('customer_id', $customer->id)
            ->where('status', Payment::STATUS_CONFIRMED)
            ->latest('paid_at')
            ->limit(25)
            ->get();

        $creditNotes = CreditNote::with('invoice:id,uuid,invoice_number')
            ->where('business_id', $business->id)
            ->where('customer_id', $customer->id)
            ->latest('issued_at')
            ->limit(25)
            ->get();

        return [
            'business' => [
                'name' => $business->name,
                'email' => $business->email,
                'phone' => $business->phone,
                'address' => $business->address,
                'logo_url' => $business->logo_url,
                'brand_color' => $business->brand_color ?: '#0B5D38',
            ],
            'customer' => [
                'name' => $customer->name,
                'company_name' => $customer->company_name,
                'email' => $customer->email,
                'phone' => $customer->phone,
            ],
            'summary' => [
                'total_billed_kobo' => $totalBilled,
                'total_paid_kobo' => $totalPaid,
                'balance_due_kobo' => $totalBalance,
                'open_invoices_count' => $invoices->where('balance_kobo', '>', 0)->count(),
            ],
            'invoices' => $invoices->map(fn (Invoice $inv) => [
                'uuid' => $inv->uuid,
                'invoice_number' => $inv->invoice_number,
                'public_token' => $inv->public_token,
                'issue_date' => $inv->issue_date?->toDateString(),
                'due_date' => $inv->due_date?->toDateString(),
                'status' => $inv->status,
                'total_kobo' => (int) $inv->effective_payable_kobo,
                'paid_kobo' => (int) $inv->paid_kobo,
                'balance_kobo' => (int) $inv->balance_kobo,
                'milestones' => $inv->milestones,
            ])->values()->all(),
            'payments' => $payments->map(fn (Payment $p) => [
                'uuid' => $p->uuid,
                'invoice_number' => $p->invoice?->invoice_number,
                'amount_kobo' => (int) $p->amount_kobo,
                'method' => $p->method,
                'reference' => $p->reference,
                'paid_at' => $p->paid_at?->toIso8601String(),
                'receipt_token' => $p->receipt?->public_token,
                'receipt_number' => $p->receipt?->receipt_number,
            ])->values()->all(),
            'credit_notes' => $creditNotes->map(fn (CreditNote $cn) => [
                'uuid' => $cn->uuid,
                'credit_note_number' => $cn->credit_note_number,
                'invoice_number' => $cn->invoice?->invoice_number,
                'reason' => $cn->reason,
                'total_kobo' => (int) $cn->total_kobo,
                'issued_at' => $cn->issued_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }
}
