<?php

namespace Modules\Invoicing\Services;

use Modules\Shared\Services\Money;
use Modules\Invoicing\Services\PaymentTermsAdjustmentService;
use Modules\Customers\Services\CreditLimitService;
use Modules\Workspace\Services\WorkflowEngineService;

use Modules\Payments\Services\ReceiptService;

use Modules\Notifications\Services\InAppNotificationService;

use Modules\Shared\Services\AuditLogger;

use Modules\Auth\Exceptions\CreditLimitException;
use Modules\Invoicing\Events\InvoicePaidEvent;
use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\CatalogItem;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Auth\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class InvoiceService
{
    public function __construct(
        private readonly CreditLimitService $creditLimits,
        private readonly AuditLogger $audit,
        private readonly ReceiptService $receipts,
        private readonly PaymentTermsAdjustmentService $terms,
    ) {}

    public function create(Business $business, Customer $customer, array $data, ?User $actor = null): Invoice
    {
        return DB::transaction(function () use ($business, $customer, $data, $actor): Invoice {
            // Lock parent business & customer rows to serialize numbering and credit-limit checks
            $lockedBusiness = Business::where('id', $business->id)->lockForUpdate()->firstOrFail();
            $lockedCustomer = Customer::where('id', $customer->id)->lockForUpdate()->firstOrFail();

            $docType = (string) ($data['document_type'] ?? Invoice::DOC_INVOICE);
            if (! in_array($docType, [Invoice::DOC_INVOICE, Invoice::DOC_QUOTATION, Invoice::DOC_PROFORMA], true)) {
                $docType = Invoice::DOC_INVOICE;
            }

            $defaultVat = $lockedBusiness->vat_registered === false ? 0.0 : (float) $lockedBusiness->default_vat_rate;
            $vatRateInput = (array_key_exists('vat_rate', $data) && $data['vat_rate'] !== null)
                ? $data['vat_rate']
                : $defaultVat;
            $vatRate = (float) $vatRateInput;
            $defaultWht = $lockedBusiness->wht_agent === false ? 0.0 : (float) $lockedBusiness->default_wht_rate;
            $whtRateInput = (array_key_exists('wht_rate', $data) && $data['wht_rate'] !== null)
                ? $data['wht_rate']
                : $defaultWht;
            $whtRate = (float) $whtRateInput;
            $discountType = (string) ($data['discount_type'] ?? 'none');
            $discountValueInput = $data['discount_value'] ?? 0;
            $discountFixedKobo = (int) ($data['discount_kobo'] ?? 0);

            $totals = $this->calculateTotals(
                $data['items'],
                $vatRateInput,
                $whtRateInput,
                $discountType,
                $discountValueInput,
                $discountFixedKobo,
                $lockedBusiness->id
            );

            $isQuoteLike = $docType !== Invoice::DOC_INVOICE;
            $scheduledSendAt = ! $isQuoteLike && ! empty($data['scheduled_send_at'])
                ? \Carbon\Carbon::parse((string) $data['scheduled_send_at'])->utc()
                : null;
            $markSent = ! empty($data['mark_sent']) && $scheduledSendAt === null;

            $creditDecision = null;
            if (! $isQuoteLike) {
                $creditDecision = $this->creditLimits->resolveDecision(
                    $lockedBusiness,
                    $lockedCustomer,
                    $totals['net_payable_kobo'],
                    $actor,
                    $data
                );
            }

            $heldForApproval = (bool) ($creditDecision['hold_for_owner_approval'] ?? false);
            $overrideUsed = (bool) ($creditDecision['override_used'] ?? false);
            $exceeded = (bool) ($creditDecision['exceeded'] ?? false);
            $eval = $creditDecision['evaluation'] ?? null;

            $status = $isQuoteLike
                ? Invoice::STATUS_DRAFT
                : ($heldForApproval
                    ? Invoice::STATUS_DRAFT
                    : ($markSent ? Invoice::STATUS_SENT : Invoice::STATUS_DRAFT));

            $paymentTerms = ! $isQuoteLike
                ? $this->terms->resolveInvoiceTerms($lockedBusiness, $data)
                : [
                    'early_discount_enabled' => false,
                    'early_discount_rate' => 0.0,
                    'early_discount_days' => 0,
                    'early_discount_deadline' => null,
                    'late_fee_enabled' => false,
                    'late_fee_type' => 'percent',
                    'late_fee_value' => 0.0,
                    'late_fee_fixed_kobo' => 0,
                    'late_fee_grace_days' => 0,
                    'late_fee_max_kobo' => null,
                ];

            $invoice = Invoice::create([
                'business_id' => $lockedBusiness->id,
                'customer_id' => $lockedCustomer->id,
                'template_id' => $data['template_id'] ?? null,
                'document_type' => $docType,
                'invoice_number' => $this->nextDocumentNumber($lockedBusiness, $docType),
                'public_token' => Str::random(32),
                'issue_date' => $data['issue_date'],
                'due_date' => $data['due_date'],
                'subtotal_kobo' => $totals['subtotal_kobo'],
                'discount_type' => $totals['discount_type'],
                'discount_value' => $totals['discount_value'],
                'discount_kobo' => $totals['discount_kobo'],
                ...$paymentTerms,
                'taxable_subtotal_kobo' => $totals['taxable_subtotal_kobo'],
                'non_taxable_subtotal_kobo' => $totals['non_taxable_subtotal_kobo'],
                'zero_rated_subtotal_kobo' => $totals['zero_rated_subtotal_kobo'],
                'exempt_subtotal_kobo' => $totals['exempt_subtotal_kobo'],
                'vat_rate' => $vatRate,
                'vat_kobo' => $totals['vat_kobo'],
                'wht_rate' => $whtRate,
                'wht_category' => $data['wht_category'] ?? null,
                'wht_kobo' => $totals['wht_kobo'],
                'lpo_number' => $data['lpo_number'] ?? null,
                'internal_approval_ref' => $data['internal_approval_ref'] ?? null,
                'total_kobo' => $totals['total_kobo'],
                'net_payable_kobo' => $totals['net_payable_kobo'],
                'paid_kobo' => 0,
                'status' => $status,
                'approval_status' => $isQuoteLike
                    ? ($markSent ? Invoice::APPROVAL_SENT : Invoice::APPROVAL_PENDING)
                    : null,
                'credit_limit_exceeded' => $exceeded,
                'credit_exposure_at_creation_kobo' => $eval['outstanding_exposure_kobo'] ?? null,
                'credit_limit_at_creation_kobo' => $eval && $eval['has_limit'] ? $eval['credit_limit_kobo'] : null,
                'credit_override_used' => $overrideUsed,
                'credit_override_by' => $overrideUsed && $actor ? $actor->id : null,
                'credit_override_at' => $overrideUsed ? now() : null,
                'credit_override_reason' => $creditDecision['reason'] ?? null,
                'credit_approval_status' => $heldForApproval ? Invoice::CREDIT_PENDING : null,
                'sent_at' => $status === Invoice::STATUS_SENT ? now() : null,
                'scheduled_send_at' => $scheduledSendAt,
                'chaser_paused' => (bool) ($data['chaser_paused'] ?? false),
                'chaser_channels' => ! empty($data['send_channels']) && is_array($data['send_channels'])
                    ? array_values($data['send_channels'])
                    : null,
                'notes' => $data['notes'] ?? null,
                'payment_instructions' => $data['payment_instructions'] ?? null,
                'source_quote_id' => $data['source_quote_id'] ?? null,
            ]);

            foreach ($totals['items'] as $item) {
                $invoice->items()->create($item);
            }

            if ($exceeded && $creditDecision && $actor) {
                $this->recordCreditAudit($lockedBusiness, $actor, $invoice, $creditDecision, $data['ip_address'] ?? null);
            }

            return $invoice->load(['customer', 'template', 'items', 'payments']);
        });
    }

    public function convertQuoteToInvoice(Invoice $quote, User $actor, array $overrides = []): Invoice
    {
        return DB::transaction(function () use ($quote, $actor, $overrides): Invoice {
            $lockedQuote = Invoice::where('id', $quote->id)
                ->with(['items', 'customer', 'business'])
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($lockedQuote->document_type, [Invoice::DOC_QUOTATION, Invoice::DOC_PROFORMA], true)) {
                throw new InvalidArgumentException('Only quotations and proforma invoices can be converted to an invoice.');
            }

            if ($lockedQuote->converted_invoice_id !== null || $lockedQuote->approval_status === Invoice::APPROVAL_CONVERTED) {
                $existingNumber = $lockedQuote->convertedInvoice?->invoice_number ?? '#'.$lockedQuote->converted_invoice_id;
                throw new InvalidArgumentException("This document has already been converted to invoice {$existingNumber}.");
            }

            if ($lockedQuote->approval_status === Invoice::APPROVAL_REJECTED) {
                throw new InvalidArgumentException('Cannot convert a rejected quotation or proforma.');
            }

            if ($lockedQuote->status === Invoice::STATUS_VOID) {
                throw new InvalidArgumentException('Cannot convert a voided document.');
            }

            $lockedBusiness = Business::where('id', $lockedQuote->business_id)->lockForUpdate()->firstOrFail();
            $lockedCustomer = Customer::where('id', $lockedQuote->customer_id)->lockForUpdate()->firstOrFail();

            $creditDecision = $this->creditLimits->resolveDecision(
                $lockedBusiness,
                $lockedCustomer,
                (int) $lockedQuote->net_payable_kobo,
                $actor,
                $overrides
            );

            $heldForApproval = $creditDecision['hold_for_owner_approval'];
            $overrideUsed = $creditDecision['override_used'];
            $exceeded = $creditDecision['exceeded'];
            $eval = $creditDecision['evaluation'];

            $markSent = array_key_exists('mark_sent', $overrides) ? (bool) $overrides['mark_sent'] : true;
            $status = $heldForApproval
                ? Invoice::STATUS_DRAFT
                : ($markSent ? Invoice::STATUS_SENT : Invoice::STATUS_DRAFT);

            $issueDate = $overrides['issue_date'] ?? now()->toDateString();
            $dueDate = $overrides['due_date'] ?? now()->addDays(max(1, (int) ($lockedCustomer->payment_terms_days ?? 14)))->toDateString();
            $paymentTerms = $this->terms->resolveInvoiceTerms($lockedBusiness, $overrides + ['issue_date' => $issueDate]);

            $invoice = Invoice::create([
                'business_id' => $lockedBusiness->id,
                'customer_id' => $lockedCustomer->id,
                'template_id' => $overrides['template_id'] ?? null,
                'document_type' => Invoice::DOC_INVOICE,
                'invoice_number' => $this->nextDocumentNumber($lockedBusiness, Invoice::DOC_INVOICE),
                'public_token' => Str::random(32),
                'issue_date' => $issueDate,
                'due_date' => $dueDate,
                'subtotal_kobo' => $lockedQuote->subtotal_kobo,
                'discount_type' => $lockedQuote->discount_type ?? 'none',
                'discount_value' => $lockedQuote->discount_value ?? 0,
                'discount_kobo' => $lockedQuote->discount_kobo ?? 0,
                ...$paymentTerms,
                'taxable_subtotal_kobo' => $lockedQuote->taxable_subtotal_kobo,
                'non_taxable_subtotal_kobo' => $lockedQuote->non_taxable_subtotal_kobo ?? 0,
                'zero_rated_subtotal_kobo' => $lockedQuote->zero_rated_subtotal_kobo ?? 0,
                'exempt_subtotal_kobo' => $lockedQuote->exempt_subtotal_kobo ?? 0,
                'vat_rate' => $lockedQuote->vat_rate,
                'vat_kobo' => $lockedQuote->vat_kobo,
                'wht_rate' => $lockedQuote->wht_rate,
                'wht_category' => $lockedQuote->wht_category,
                'wht_kobo' => $lockedQuote->wht_kobo,
                'lpo_number' => $overrides['lpo_number'] ?? $lockedQuote->lpo_number,
                'internal_approval_ref' => $overrides['internal_approval_ref'] ?? $lockedQuote->internal_approval_ref,
                'total_kobo' => $lockedQuote->total_kobo,
                'net_payable_kobo' => $lockedQuote->net_payable_kobo,
                'paid_kobo' => 0,
                'status' => $status,
                'credit_limit_exceeded' => $exceeded,
                'credit_exposure_at_creation_kobo' => $eval['outstanding_exposure_kobo'],
                'credit_limit_at_creation_kobo' => $eval['has_limit'] ? $eval['credit_limit_kobo'] : null,
                'credit_override_used' => $overrideUsed,
                'credit_override_by' => $overrideUsed ? $actor->id : null,
                'credit_override_at' => $overrideUsed ? now() : null,
                'credit_override_reason' => $creditDecision['reason'],
                'credit_approval_status' => $heldForApproval ? Invoice::CREDIT_PENDING : null,
                'sent_at' => $status === Invoice::STATUS_SENT ? now() : null,
                'notes' => $lockedQuote->notes,
                'payment_instructions' => $lockedQuote->payment_instructions,
                'source_quote_id' => $lockedQuote->id,
            ]);

            foreach ($lockedQuote->items as $item) {
                $invoice->items()->create([
                    'catalog_item_id' => $item->catalog_item_id,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'unit_price_kobo' => $item->unit_price_kobo,
                    'tax_treatment' => $item->tax_treatment ?? Invoice::TAX_TAXABLE,
                    'hsn_sac_code' => $item->hsn_sac_code,
                    'discount_kobo' => $item->discount_kobo ?? 0,
                    'line_total_kobo' => $item->line_total_kobo,
                    'vat_kobo' => $item->vat_kobo ?? 0,
                ]);
            }

            $lockedQuote->update([
                'approval_status' => Invoice::APPROVAL_CONVERTED,
                'converted_invoice_id' => $invoice->id,
                'converted_at' => now(),
            ]);

            if ($exceeded) {
                $this->recordCreditAudit($lockedBusiness, $actor, $invoice, $creditDecision, $overrides['ip_address'] ?? null);
            }

            return $invoice->load(['customer', 'template', 'items', 'payments', 'sourceQuote']);
        });
    }

    /**
     * @param  array<string, mixed>  $creditDecision
     */
    private function recordCreditAudit(
        Business $business,
        User $actor,
        Invoice $invoice,
        array $creditDecision,
        ?string $ipAddress = null
    ): void {
        $eval = $creditDecision['evaluation'];
        $action = $creditDecision['hold_for_owner_approval']
            ? 'invoice.credit_approval_requested'
            : ($creditDecision['override_used']
                ? 'invoice.credit_limit_overridden'
                : 'invoice.credit_limit_warning');

        $this->audit->log($business, $actor, $action, $invoice, [
            'invoice_number' => $invoice->invoice_number,
            'customer_id' => $invoice->customer_id,
            'mode' => $eval['effective_mode'],
            'credit_limit_kobo' => $eval['credit_limit_kobo'],
            'outstanding_exposure_kobo' => $eval['outstanding_exposure_kobo'],
            'proposed_amount_kobo' => $eval['proposed_amount_kobo'],
            'projected_exposure_kobo' => $eval['projected_exposure_kobo'],
            'excess_kobo' => $eval['excess_kobo'],
            'reason' => $creditDecision['reason'],
        ], $ipAddress);
    }

    public function recordPayment(
        Invoice $invoice,
        array $data,
        string $status = Payment::STATUS_CONFIRMED,
        ?User $verifier = null
    ): Payment {
        return DB::transaction(function () use ($invoice, $data, $status, $verifier): Payment {
            $lockedInvoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($lockedInvoice->document_type !== Invoice::DOC_INVOICE) {
                throw new InvalidArgumentException('Convert this quotation/proforma to a formal invoice before recording payments.');
            }

            if ($lockedInvoice->credit_approval_status === Invoice::CREDIT_PENDING) {
                throw new InvalidArgumentException('Cannot record payment while this invoice is awaiting owner credit-limit approval.');
            }

            if ($lockedInvoice->status === Invoice::STATUS_VOID || $lockedInvoice->credit_approval_status === Invoice::CREDIT_REJECTED) {
                throw new InvalidArgumentException('Cannot record payment against a voided invoice.');
            }

            if ($lockedInvoice->status === Invoice::STATUS_PAID) {
                throw new InvalidArgumentException('This invoice has already been paid in full.');
            }

            $amountKobo = (int) ($data['amount_kobo'] ?? 0);
            if ($amountKobo <= 0) {
                throw new InvalidArgumentException('Payment amount must be greater than zero.');
            }

            $confirmedKobo = (int) $lockedInvoice->payments()
                ->where('status', Payment::STATUS_CONFIRMED)
                ->sum('amount_kobo');
            $remainingBalance = max(0, $lockedInvoice->effective_payable_kobo - $confirmedKobo);
            if ($amountKobo > $remainingBalance) {
                throw new InvalidArgumentException(
                    'Payment amount ('.Money::formatNaira($amountKobo).') exceeds remaining invoice balance ('.Money::formatNaira($remainingBalance).').'
                );
            }

            $rawRef = isset($data['reference']) ? trim((string) $data['reference']) : '';
            $reference = $rawRef !== '' ? $rawRef : null;

            $payment = Payment::create([
                'business_id' => $lockedInvoice->business_id,
                'invoice_id' => $lockedInvoice->id,
                'customer_id' => $lockedInvoice->customer_id,
                'amount_kobo' => $amountKobo,
                'method' => $data['method'] ?? 'bank_transfer',
                'status' => $status,
                'reference' => $reference,
                'proof_document_uuid' => $data['proof_document_uuid'] ?? null,
                'payer_name' => $data['payer_name'] ?? null,
                'notes' => $data['notes'] ?? null,
                'paid_at' => $data['paid_at'] ?? now(),
                'verified_by' => $status === Payment::STATUS_CONFIRMED ? $verifier?->id : null,
                'verified_at' => $status === Payment::STATUS_CONFIRMED ? now() : null,
            ]);

            $this->recalculateInvoiceStatus($lockedInvoice->fresh());

            if ($status === Payment::STATUS_CONFIRMED) {
                $this->receipts->issueForConfirmedPayment($payment->fresh());

                $freshInv = $lockedInvoice->fresh();
                if ($freshInv?->business) {
                    app(InAppNotificationService::class)->pulse($freshInv->business, 'payment.confirmed', [
                        'payment_id' => $payment->id,
                        'invoice_id' => $freshInv->id,
                        'invoice_number' => $freshInv->invoice_number,
                        'amount_kobo' => $payment->amount_kobo,
                    ]);
                    app(WorkflowEngineService::class)->trigger($freshInv->business, 'payment.confirmed', [
                        'entity_type' => 'payment',
                        'entity_id' => $payment->id,
                        'invoice_number' => $freshInv->invoice_number,
                        'reference' => $payment->reference ?? ('PAY-'.$payment->id),
                        'amount' => Money::formatNaira((int) $payment->amount_kobo),
                        'amount_kobo' => (int) $payment->amount_kobo,
                    ], $verifier);
                }
            }

            return $payment->fresh(['invoice', 'customer', 'receipt']);
        });
    }

    public function verifyPayment(Payment $payment, bool $approve, User $verifier): Payment
    {
        return DB::transaction(function () use ($payment, $approve, $verifier): Payment {
            $lockedPayment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($lockedPayment->status !== Payment::STATUS_PENDING) {
                throw new InvalidArgumentException('Payment has already been processed.');
            }

            $lockedInvoice = Invoice::whereKey($lockedPayment->invoice_id)->lockForUpdate()->firstOrFail();

            if ($approve) {
                if ($lockedInvoice->document_type !== Invoice::DOC_INVOICE) {
                    throw new InvalidArgumentException('Convert this quotation/proforma to a formal invoice before confirming payments.');
                }

                if ($lockedInvoice->credit_approval_status === Invoice::CREDIT_PENDING) {
                    throw new InvalidArgumentException('Cannot confirm payment while this invoice is awaiting owner credit-limit approval.');
                }

                if ($lockedInvoice->status === Invoice::STATUS_VOID || $lockedInvoice->credit_approval_status === Invoice::CREDIT_REJECTED) {
                    throw new InvalidArgumentException('Cannot confirm payment against a voided invoice.');
                }

                if ($lockedInvoice->status === Invoice::STATUS_PAID) {
                    throw new InvalidArgumentException('This invoice has already been paid in full.');
                }

                $confirmedKobo = (int) $lockedInvoice->payments()
                    ->where('status', Payment::STATUS_CONFIRMED)
                    ->sum('amount_kobo');
                $remainingBalance = max(0, $lockedInvoice->effective_payable_kobo - $confirmedKobo);
                if ((int) $lockedPayment->amount_kobo > $remainingBalance) {
                    throw new InvalidArgumentException(
                        'Payment amount ('.Money::formatNaira((int) $lockedPayment->amount_kobo).') exceeds remaining invoice balance ('.Money::formatNaira($remainingBalance).').'
                    );
                }
            }

            $lockedPayment->update([
                'status' => $approve ? Payment::STATUS_CONFIRMED : Payment::STATUS_REJECTED,
                'verified_by' => $verifier->id,
                'verified_at' => now(),
            ]);

            $this->recalculateInvoiceStatus($lockedInvoice->fresh());

            if ($approve) {
                $this->receipts->issueForConfirmedPayment($lockedPayment->fresh());

                $freshInv = $lockedInvoice->fresh();
                if ($freshInv?->business) {
                    app(InAppNotificationService::class)->pulse($freshInv->business, 'payment.confirmed', [
                        'payment_id' => $lockedPayment->id,
                        'invoice_id' => $freshInv->id,
                        'invoice_number' => $freshInv->invoice_number,
                        'amount_kobo' => $lockedPayment->amount_kobo,
                    ]);
                    app(WorkflowEngineService::class)->trigger($freshInv->business, 'payment.confirmed', [
                        'entity_type' => 'payment',
                        'entity_id' => $lockedPayment->id,
                        'invoice_number' => $freshInv->invoice_number,
                        'reference' => $lockedPayment->reference ?? ('PAY-'.$lockedPayment->id),
                        'amount' => Money::formatNaira((int) $lockedPayment->amount_kobo),
                        'amount_kobo' => (int) $lockedPayment->amount_kobo,
                    ], $verifier);
                }
            }

            return $lockedPayment->fresh(['invoice', 'customer', 'receipt']);
        });
    }

    public function recalculateInvoiceStatus(Invoice $invoice): Invoice
    {
        if ($invoice->status === Invoice::STATUS_VOID) {
            return $invoice;
        }

        $confirmedKobo = (int) $invoice->payments()
            ->where('status', Payment::STATUS_CONFIRMED)
            ->sum('amount_kobo');

        if ($confirmedKobo > 0) {
            $latestPaidRaw = $invoice->payments()
                ->where('status', Payment::STATUS_CONFIRMED)
                ->max('paid_at');
            $settlementAt = $latestPaidRaw ? Carbon::parse((string) $latestPaidRaw) : now();
            $this->terms->applyEarlyDiscountIfEligible($invoice, $confirmedKobo, $settlementAt);
            $invoice->refresh();
        }

        $effectivePayable = max(
            0,
            (int) $invoice->net_payable_kobo
            - (int) $invoice->early_discount_kobo
            + (int) $invoice->late_fee_kobo
            - (int) $invoice->credit_note_total_kobo
        );

        if ($confirmedKobo >= $effectivePayable && ($effectivePayable > 0 || (int) $invoice->credit_note_total_kobo > 0)) {
            $status = Invoice::STATUS_PAID;
            $paidAt = $invoice->paid_at ?? now();
        } elseif ($confirmedKobo > 0) {
            $status = Invoice::STATUS_PARTIAL;
            $paidAt = null;
        } elseif ($invoice->status === Invoice::STATUS_DRAFT) {
            $status = Invoice::STATUS_DRAFT;
            $paidAt = null;
        } elseif ($invoice->due_date && $invoice->due_date->lt(now()->startOfDay())) {
            $status = Invoice::STATUS_OVERDUE;
            $paidAt = null;
        } else {
            $status = Invoice::STATUS_SENT;
            $paidAt = null;
        }

        $wasPaid = $invoice->status === Invoice::STATUS_PAID;

        $invoice->update([
            'paid_kobo' => $confirmedKobo,
            'status' => $status,
            'paid_at' => $paidAt,
        ]);

        $fresh = $invoice->fresh();
        if (! $wasPaid && $status === Invoice::STATUS_PAID && $fresh) {
            InvoicePaidEvent::dispatch($fresh);
        }

        return $fresh;
    }

    /**
     * @param  array<int, array{catalog_item_id?: int|null, description: string, quantity: float|int|string, unit_price_kobo: int, discount_kobo?: int}>  $rawItems
     */
    private function calculateTotals(
        array $rawItems,
        float|int|string $vatRate,
        float|int|string $whtRate,
        string $discountType = 'none',
        float|int|string $discountValue = 0,
        int $discountFixedKobo = 0,
        ?int $businessId = null
    ): array {
        $subtotalKobo = 0;
        $taxableGrossKobo = 0;
        $zeroRatedGrossKobo = 0;
        $exemptGrossKobo = 0;
        $items = [];

        foreach ($rawItems as $raw) {
            $qtyRaw = $raw['quantity'];
            $qty = (float) $qtyRaw;
            $unitPrice = (int) $raw['unit_price_kobo'];
            $grossLine = Money::multiplyDecimalHalfUp(
                $unitPrice,
                is_int($qtyRaw) || is_float($qtyRaw) || is_string($qtyRaw) ? $qtyRaw : $qty
            );
            $lineDiscount = min($grossLine, max(0, (int) ($raw['discount_kobo'] ?? 0)));
            $lineTotal = max(0, $grossLine - $lineDiscount);

            $catalogItemId = null;
            $catalogItem = null;
            if (! empty($raw['catalog_item_id']) && $businessId !== null) {
                $catalogItem = CatalogItem::where('id', (int) $raw['catalog_item_id'])
                    ->where('business_id', $businessId)
                    ->first();
                if ($catalogItem) {
                    $catalogItemId = $catalogItem->id;
                }
            }

            $treatment = (string) ($raw['tax_treatment'] ?? $catalogItem?->tax_treatment ?? Invoice::TAX_TAXABLE);
            if (! in_array($treatment, [Invoice::TAX_TAXABLE, Invoice::TAX_ZERO_RATED, Invoice::TAX_EXEMPT], true)) {
                $treatment = Invoice::TAX_TAXABLE;
            }
            $hsnCode = isset($raw['hsn_sac_code']) && trim((string) $raw['hsn_sac_code']) !== ''
                ? trim((string) $raw['hsn_sac_code'])
                : $catalogItem?->hsn_sac_code;

            $isOptional = (bool) ($raw['is_optional'] ?? false);
            $isSelected = $isOptional ? (bool) ($raw['is_selected'] ?? true) : true;

            if ($isSelected) {
                $subtotalKobo += $lineTotal;
                if ($treatment === Invoice::TAX_ZERO_RATED) {
                    $zeroRatedGrossKobo += $lineTotal;
                } elseif ($treatment === Invoice::TAX_EXEMPT) {
                    $exemptGrossKobo += $lineTotal;
                } else {
                    $taxableGrossKobo += $lineTotal;
                }
            }

            $itemVatRate = $treatment === Invoice::TAX_TAXABLE && isset($raw['vat_rate']) && $raw['vat_rate'] !== ''
                ? max(0.0, min(100.0, (float) $raw['vat_rate']))
                : null;

            $items[] = [
                'catalog_item_id' => $catalogItemId,
                'description' => $raw['description'],
                'quantity' => $qty,
                'unit_price_kobo' => $unitPrice,
                'tax_treatment' => $treatment,
                'hsn_sac_code' => $hsnCode,
                'discount_kobo' => $lineDiscount,
                'line_total_kobo' => $lineTotal,
                'vat_kobo' => 0,
                'vat_rate' => $itemVatRate,
                'is_optional' => $isOptional,
                'is_selected' => $isSelected,
            ];
        }

        $discountKobo = 0;
        $cleanDiscountType = in_array($discountType, ['none', 'fixed', 'percent'], true) ? $discountType : 'none';
        $cleanDiscountValue = max(0.0, (float) $discountValue);

        if ($cleanDiscountType === 'percent' && $cleanDiscountValue > 0) {
            $cleanDiscountValue = min(100.0, $cleanDiscountValue);
            $percentInput = ($cleanDiscountValue === 100.0)
                ? 100
                : (is_string($discountValue) && (float) $discountValue <= 100.0 ? $discountValue : $cleanDiscountValue);
            $discountKobo = min($subtotalKobo, Money::percentOf($subtotalKobo, $percentInput));
        } elseif ($cleanDiscountType === 'fixed') {
            $rawFixed = $discountFixedKobo > 0
                ? $discountFixedKobo
                : Money::multiplyDecimalHalfUp(
                    100,
                    is_string($discountValue) || is_int($discountValue) || is_float($discountValue) ? $discountValue : $cleanDiscountValue
                );
            $discountKobo = min($subtotalKobo, max(0, $rawFixed));
            $cleanDiscountValue = round($discountKobo / 100, 2);
        } else {
            $cleanDiscountType = 'none';
            $cleanDiscountValue = 0.0;
        }

        // Allocate document discount proportionally across tax buckets in exact integer kobo
        $discountBuckets = [
            'taxable' => 0,
            'zero_rated' => 0,
            'exempt' => 0,
        ];
        $grossBuckets = array_filter([
            'taxable' => $taxableGrossKobo,
            'zero_rated' => $zeroRatedGrossKobo,
            'exempt' => $exemptGrossKobo,
        ], static fn (int $gross): bool => $gross > 0);

        if ($subtotalKobo > 0 && $discountKobo > 0 && $grossBuckets !== []) {
            $remainingDiscount = $discountKobo;
            $remainingGross = $subtotalKobo;
            $lastBucketKey = array_key_last($grossBuckets);

            foreach ($grossBuckets as $bucketKey => $bucketGross) {
                if ($bucketKey === $lastBucketKey) {
                    $alloc = min($bucketGross, max(0, $remainingDiscount));
                } else {
                    $alloc = min(
                        $bucketGross,
                        $remainingDiscount,
                        Money::multiplyDivideHalfUp($remainingDiscount, $bucketGross, $remainingGross)
                    );
                }

                $discountBuckets[$bucketKey] = $alloc;
                $remainingDiscount -= $alloc;
                $remainingGross -= $bucketGross;
            }
        }

        $discountOnTaxable = $discountBuckets['taxable'];
        $discountOnZeroRated = $discountBuckets['zero_rated'];
        $discountOnExempt = $discountBuckets['exempt'];

        $taxableSubtotalKobo = max(0, $taxableGrossKobo - $discountOnTaxable);
        $zeroRatedSubtotalKobo = max(0, $zeroRatedGrossKobo - $discountOnZeroRated);
        $exemptSubtotalKobo = max(0, $exemptGrossKobo - $discountOnExempt);
        $nonTaxableSubtotalKobo = $zeroRatedSubtotalKobo + $exemptSubtotalKobo;
        $discountedSubtotalKobo = $taxableSubtotalKobo + $nonTaxableSubtotalKobo;

        $hasPerItemVat = false;
        foreach ($items as $item) {
            if ($item['tax_treatment'] === Invoice::TAX_TAXABLE && $item['vat_rate'] !== null) {
                $hasPerItemVat = true;
                break;
            }
        }

        // VAT applies ONLY to taxable lines; WHT applies on invoice base excluding VAT
        $whtKobo = Money::percentOf($discountedSubtotalKobo, $whtRate);

        if ($hasPerItemVat && $taxableGrossKobo > 0) {
            $vatKobo = 0;
            foreach ($items as $idx => $item) {
                if ($item['tax_treatment'] === Invoice::TAX_TAXABLE && $item['line_total_kobo'] > 0) {
                    $lineDiscShare = $discountOnTaxable > 0
                        ? Money::multiplyDivideHalfUp($discountOnTaxable, $item['line_total_kobo'], $taxableGrossKobo)
                        : 0;
                    $netBase = max(0, $item['line_total_kobo'] - $lineDiscShare);
                    $effectiveItemRate = $item['vat_rate'] ?? $vatRate;
                    $lineVat = Money::percentOf($netBase, $effectiveItemRate);
                    $items[$idx]['vat_kobo'] = $lineVat;
                    $vatKobo += $lineVat;
                }
            }
        } else {
            $vatKobo = Money::percentOf($taxableSubtotalKobo, $vatRate);

            // Allocate line VAT proportionally across taxable lines so line VAT sums exactly to invoice VAT
            if ($vatKobo > 0 && $taxableGrossKobo > 0) {
                $taxableIndices = [];
                foreach ($items as $idx => $item) {
                    if ($item['tax_treatment'] === Invoice::TAX_TAXABLE && $item['line_total_kobo'] > 0) {
                        $taxableIndices[] = $idx;
                    }
                }
                $allocatedVat = 0;
                $lastPos = count($taxableIndices) - 1;
                foreach ($taxableIndices as $pos => $idx) {
                    if ($pos === $lastPos) {
                        $items[$idx]['vat_kobo'] = max(0, $vatKobo - $allocatedVat);
                    } else {
                        $share = min(
                            max(0, $vatKobo - $allocatedVat),
                            Money::multiplyDivideHalfUp($vatKobo, $items[$idx]['line_total_kobo'], $taxableGrossKobo)
                        );
                        $items[$idx]['vat_kobo'] = $share;
                        $allocatedVat += $share;
                    }
                }
            }
        }

        $totalKobo = $discountedSubtotalKobo + $vatKobo;
        $netPayableKobo = max(0, $totalKobo - $whtKobo);

        return [
            'items' => $items,
            'subtotal_kobo' => $subtotalKobo,
            'discount_type' => $cleanDiscountType,
            'discount_value' => $cleanDiscountValue,
            'discount_kobo' => $discountKobo,
            'taxable_subtotal_kobo' => $taxableSubtotalKobo,
            'non_taxable_subtotal_kobo' => $nonTaxableSubtotalKobo,
            'zero_rated_subtotal_kobo' => $zeroRatedSubtotalKobo,
            'exempt_subtotal_kobo' => $exemptSubtotalKobo,
            'vat_kobo' => $vatKobo,
            'wht_kobo' => $whtKobo,
            'total_kobo' => $totalKobo,
            'net_payable_kobo' => $netPayableKobo,
        ];
    }

    private function nextDocumentNumber(Business $business, string $documentType = Invoice::DOC_INVOICE): string
    {
        $prefix = match ($documentType) {
            Invoice::DOC_QUOTATION => 'QTN',
            Invoice::DOC_PROFORMA => 'PRF',
            default => strtoupper($business->invoice_prefix ?: 'INV'),
        };

        $year = now()->format('Y');
        $pattern = "{$prefix}-{$year}-%";

        $existingNumbers = Invoice::where('business_id', $business->id)
            ->where('invoice_number', 'like', $pattern)
            ->pluck('invoice_number');

        $maxSeq = 0;
        foreach ($existingNumbers as $num) {
            if (preg_match('/-(\d+)$/', (string) $num, $matches)) {
                $maxSeq = max($maxSeq, (int) $matches[1]);
            }
        }

        return sprintf('%s-%s-%04d', $prefix, $year, $maxSeq + 1);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function sendDraftInvoice(Invoice $invoice, User $actor, array $options = []): Invoice
    {
        return DB::transaction(function () use ($invoice, $actor, $options): Invoice {
            $locked = Invoice::where('id', $invoice->id)->lockForUpdate()->firstOrFail();

            if ($locked->document_type !== Invoice::DOC_INVOICE) {
                throw new InvalidArgumentException('Only formal invoices can be dispatched via invoice send.');
            }

            if ($locked->status === Invoice::STATUS_VOID || $locked->credit_approval_status === Invoice::CREDIT_REJECTED) {
                throw new InvalidArgumentException('Cannot send a voided or credit-rejected invoice.');
            }

            if ($locked->credit_approval_status === Invoice::CREDIT_PENDING) {
                throw new CreditLimitException(
                    'This invoice exceeds the customer credit limit and is awaiting owner approval.',
                    422,
                    'CREDIT_APPROVAL_PENDING',
                    $this->creditLimits->evaluate($locked->business, $locked->customer, (int) $locked->net_payable_kobo, $locked->id),
                    false,
                    true
                );
            }

            if ($locked->document_type === Invoice::DOC_INVOICE
                && $locked->status === Invoice::STATUS_DRAFT
                && ! $locked->credit_override_used
                && $locked->credit_approval_status !== Invoice::CREDIT_APPROVED) {
                $lockedBusiness = Business::where('id', $locked->business_id)->lockForUpdate()->firstOrFail();
                $lockedCustomer = Customer::where('id', $locked->customer_id)->lockForUpdate()->firstOrFail();

                $decision = $this->creditLimits->resolveDecision(
                    $lockedBusiness,
                    $lockedCustomer,
                    (int) $locked->net_payable_kobo,
                    $actor,
                    $options,
                    $locked->id
                );

                $eval = $decision['evaluation'];
                if ($decision['hold_for_owner_approval']) {
                    $locked->update([
                        'credit_limit_exceeded' => true,
                        'credit_exposure_at_creation_kobo' => $eval['outstanding_exposure_kobo'],
                        'credit_limit_at_creation_kobo' => $eval['has_limit'] ? $eval['credit_limit_kobo'] : null,
                        'credit_override_reason' => $decision['reason'],
                        'credit_approval_status' => Invoice::CREDIT_PENDING,
                    ]);
                    $this->recordCreditAudit($lockedBusiness, $actor, $locked, $decision, $options['ip_address'] ?? null);

                    return $locked->fresh(['customer', 'items', 'payments']);
                }

                if ($decision['exceeded']) {
                    $locked->update([
                        'credit_limit_exceeded' => true,
                        'credit_exposure_at_creation_kobo' => $eval['outstanding_exposure_kobo'],
                        'credit_limit_at_creation_kobo' => $eval['has_limit'] ? $eval['credit_limit_kobo'] : null,
                        'credit_override_used' => $decision['override_used'],
                        'credit_override_by' => $decision['override_used'] ? $actor->id : null,
                        'credit_override_at' => $decision['override_used'] ? now() : null,
                        'credit_override_reason' => $decision['reason'],
                    ]);
                    $this->recordCreditAudit($lockedBusiness, $actor, $locked, $decision, $options['ip_address'] ?? null);
                }
            }

            if ($locked->status === Invoice::STATUS_DRAFT) {
                $locked->update([
                    'status' => Invoice::STATUS_SENT,
                    'sent_at' => now(),
                    'scheduled_send_at' => null,
                ]);
                $this->recalculateInvoiceStatus($locked->fresh());
            }

            return $locked->fresh(['customer', 'template', 'items', 'payments', 'creditOverrider:id,name,email', 'creditApprover:id,name,email']);
        });
    }

    public function approveHeldCreditInvoice(
        Invoice $invoice,
        User $owner,
        ?string $note = null,
        bool $markSent = true,
        ?string $ipAddress = null
    ): Invoice {
        return DB::transaction(function () use ($invoice, $owner, $note, $markSent, $ipAddress): Invoice {
            $locked = Invoice::where('id', $invoice->id)->lockForUpdate()->firstOrFail();
            if ($locked->credit_approval_status !== Invoice::CREDIT_PENDING) {
                throw new InvalidArgumentException('This invoice is not pending credit-limit approval.');
            }

            $lockedBusiness = Business::where('id', $locked->business_id)->lockForUpdate()->firstOrFail();
            $lockedCustomer = Customer::where('id', $locked->customer_id)->lockForUpdate()->firstOrFail();
            $eval = $this->creditLimits->evaluate($lockedBusiness, $lockedCustomer, (int) $locked->net_payable_kobo, $locked->id);

            $reason = trim((string) ($note ?: $locked->credit_override_reason ?: 'Approved by organization owner'));
            $nextStatus = $markSent ? Invoice::STATUS_SENT : Invoice::STATUS_DRAFT;

            $locked->update([
                'credit_approval_status' => Invoice::CREDIT_APPROVED,
                'credit_approved_by' => $owner->id,
                'credit_approved_at' => now(),
                'credit_override_used' => true,
                'credit_override_by' => $owner->id,
                'credit_override_at' => now(),
                'credit_override_reason' => $reason,
                'credit_exposure_at_creation_kobo' => $eval['outstanding_exposure_kobo'],
                'credit_limit_at_creation_kobo' => $eval['has_limit'] ? $eval['credit_limit_kobo'] : null,
                'status' => $nextStatus,
                'sent_at' => $markSent ? now() : $locked->sent_at,
            ]);

            if ($markSent) {
                $this->recalculateInvoiceStatus($locked->fresh());
            }

            $this->audit->log($lockedBusiness, $owner, 'invoice.credit_limit_approved', $locked, [
                'invoice_number' => $locked->invoice_number,
                'customer_id' => $locked->customer_id,
                'credit_limit_kobo' => $eval['credit_limit_kobo'],
                'outstanding_exposure_kobo' => $eval['outstanding_exposure_kobo'],
                'proposed_amount_kobo' => $eval['proposed_amount_kobo'],
                'projected_exposure_kobo' => $eval['projected_exposure_kobo'],
                'reason' => $reason,
            ], $ipAddress);

            return $locked->fresh(['customer', 'template', 'items', 'payments', 'creditOverrider:id,name,email', 'creditApprover:id,name,email']);
        });
    }

    public function rejectHeldCreditInvoice(
        Invoice $invoice,
        User $owner,
        string $reason,
        ?string $ipAddress = null
    ): Invoice {
        return DB::transaction(function () use ($invoice, $owner, $reason, $ipAddress): Invoice {
            $locked = Invoice::where('id', $invoice->id)->lockForUpdate()->firstOrFail();
            if ($locked->credit_approval_status !== Invoice::CREDIT_PENDING) {
                throw new InvalidArgumentException('This invoice is not pending credit-limit approval.');
            }

            $lockedBusiness = Business::where('id', $locked->business_id)->lockForUpdate()->firstOrFail();

            $locked->update([
                'credit_approval_status' => Invoice::CREDIT_REJECTED,
                'credit_rejected_reason' => $reason,
                'status' => Invoice::STATUS_VOID,
            ]);

            $this->audit->log($lockedBusiness, $owner, 'invoice.credit_limit_rejected', $locked, [
                'invoice_number' => $locked->invoice_number,
                'customer_id' => $locked->customer_id,
                'reason' => $reason,
            ], $ipAddress);

            return $locked->fresh(['customer', 'template', 'items', 'payments', 'creditOverrider:id,name,email', 'creditApprover:id,name,email']);
        });
    }
}
