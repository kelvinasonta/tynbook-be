<?php

namespace Modules\Invoicing\Actions;

use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\Receipt;

class QueryPublicInvoiceAction
{
    public function findPublicInvoiceByToken(string $token): Invoice
    {
        return Invoice::where('public_token', $token)
            ->select([
                'id',
                'business_id',
                'customer_id',
                'template_id',
                'document_type',
                'invoice_number',
                'public_token',
                'issue_date',
                'due_date',
                'subtotal_kobo',
                'discount_type',
                'discount_value',
                'discount_kobo',
                'early_discount_enabled',
                'early_discount_rate',
                'early_discount_days',
                'early_discount_deadline',
                'early_discount_kobo',
                'early_discount_applied_at',
                'late_fee_enabled',
                'late_fee_type',
                'late_fee_value',
                'late_fee_fixed_kobo',
                'late_fee_grace_days',
                'late_fee_max_kobo',
                'late_fee_kobo',
                'late_fee_applied_at',
                'taxable_subtotal_kobo',
                'non_taxable_subtotal_kobo',
                'zero_rated_subtotal_kobo',
                'exempt_subtotal_kobo',
                'vat_rate',
                'vat_kobo',
                'wht_rate',
                'wht_category',
                'wht_kobo',
                'lpo_number',
                'total_kobo',
                'net_payable_kobo',
                'paid_kobo',
                'credit_note_total_kobo',
                'status',
                'notes',
                'payment_instructions',
                'einvoice_status',
                'einvoice_irn',
                'einvoice_submitted_at',
                'sent_at',
                'paid_at',
                'approval_status',
                'converted_invoice_id',
                'accepted_signature_name',
                'accepted_signature_title',
                'accepted_at',
                'counter_offer_notes',
                'counter_offer_status',
                'counter_offer_at',
            ])
            ->with([
                'business:id,uuid,name,slug,rc_number,tin,tax_office,email,phone,address,logo_path,brand_color,accent_color,tagline,website,bank_name,account_number,account_name,paystack_payment_link,preferred_payment_gateway,paystack_public_key,paystack_secret_key,bachs_secret_key,flutterwave_public_key,flutterwave_secret_key,vat_registered,einvoice_mode,updated_at',
                'customer:id,name,company_name,tin,address',
                'template',
                'items',
                'milestones',
                'creditNotes',
                'payments' => fn ($q) => $q
                    ->select(['id', 'invoice_id', 'amount_kobo', 'method', 'status', 'reference', 'paid_at'])
                    ->whereIn('status', [Payment::STATUS_CONFIRMED, Payment::STATUS_PENDING])
                    ->with('receipt:id,payment_id,receipt_number,public_token')
                    ->latest('paid_at'),
            ])
            ->firstOrFail();
    }

    public function findForTransferProof(string $token): Invoice
    {
        return Invoice::where('public_token', $token)->firstOrFail();
    }

    public function findForCheckout(string $token): Invoice
    {
        return Invoice::where('public_token', $token)
            ->with(['business', 'customer'])
            ->firstOrFail();
    }

    public function findConfirmedReceipt(string $token): Receipt
    {
        return Receipt::where('public_token', $token)
            ->whereHas('payment', fn ($q) => $q->where('status', Payment::STATUS_CONFIRMED))
            ->with([
                'business:id,uuid,name,slug,rc_number,tin,email,phone,address,logo_path,brand_color,accent_color,tagline,website,bank_name,account_number,account_name,updated_at',
                'customer:id,name,company_name,tin,address',
                'invoice:id,invoice_number,public_token,issue_date,due_date,net_payable_kobo,paid_kobo,status',
                'payment:id,amount_kobo,method,status,reference,payer_name,paid_at,verified_at',
                'template',
            ])
            ->firstOrFail();
    }

    public function findConfirmedReceiptForPdf(string $token): Receipt
    {
        return Receipt::where('public_token', $token)
            ->whereHas('payment', fn ($q) => $q->where('status', Payment::STATUS_CONFIRMED))
            ->with(['payment', 'template'])
            ->firstOrFail();
    }
}
