<?php

namespace Modules\Invoicing\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Auth\Models\User;
use Modules\Invoicing\Actions\ApproveQuoteAction;
use Modules\Invoicing\Actions\ConvertQuoteAction;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Models\InvoiceItem;
use Modules\Notifications\Services\InAppNotificationService;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\Money;

class InteractiveQuoteService
{
    public function __construct(
        private readonly PublicInvoiceService $publicInvoices,
        private readonly ApproveQuoteAction $approveQuote,
        private readonly ConvertQuoteAction $convertQuote,
        private readonly InAppNotificationService $notifications,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Toggle optional add-on line items on a public quote and recalculate totals.
     *
     * @param  list<int>  $selectedItemIds
     * @return array<string, mixed>
     */
    public function updateSelectedOptions(string $token, array $selectedItemIds): array
    {
        DB::transaction(function () use ($token, $selectedItemIds): void {
            $quote = Invoice::with(['business', 'items'])
                ->where('public_token', $token)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertInteractiveQuoteEditable($quote);

            $selectedLookup = array_flip(array_map('intval', $selectedItemIds));
            $subtotalKobo = 0;
            $taxableKobo = 0;
            $zeroRatedKobo = 0;
            $exemptKobo = 0;

            foreach ($quote->items as $item) {
                $isSelected = $item->is_optional ? isset($selectedLookup[(int) $item->id]) : true;
                if ((bool) $item->is_selected !== $isSelected) {
                    $item->update(['is_selected' => $isSelected]);
                }
                if (! $isSelected) {
                    continue;
                }
                $lineTotal = (int) $item->line_total_kobo;
                $subtotalKobo += $lineTotal;
                if ($item->tax_treatment === Invoice::TAX_ZERO_RATED) {
                    $zeroRatedKobo += $lineTotal;
                } elseif ($item->tax_treatment === Invoice::TAX_EXEMPT) {
                    $exemptKobo += $lineTotal;
                } else {
                    $taxableKobo += $lineTotal;
                }
            }

            $discountKobo = min($subtotalKobo, (int) $quote->discount_kobo);
            if ($quote->discount_type === 'percent' && (float) $quote->discount_value > 0) {
                $discountKobo = min($subtotalKobo, Money::percentOf($subtotalKobo, (float) $quote->discount_value));
            }
            $netSubtotal = max(0, $subtotalKobo - $discountKobo);
            $taxableAfterDiscount = $subtotalKobo > 0
                ? Money::multiplyDivideHalfUp($netSubtotal, $taxableKobo, $subtotalKobo)
                : 0;
            $vatKobo = (float) $quote->vat_rate > 0
                ? Money::percentOf($taxableAfterDiscount, (float) $quote->vat_rate)
                : 0;
            $whtKobo = (float) $quote->wht_rate > 0
                ? Money::percentOf($netSubtotal, (float) $quote->wht_rate)
                : 0;

            $totalKobo = $netSubtotal + $vatKobo;
            $netPayableKobo = max(0, $totalKobo - $whtKobo);

            $quote->update([
                'subtotal_kobo' => $subtotalKobo,
                'discount_kobo' => $discountKobo,
                'taxable_subtotal_kobo' => $taxableAfterDiscount,
                'zero_rated_subtotal_kobo' => $zeroRatedKobo,
                'exempt_subtotal_kobo' => $exemptKobo,
                'vat_kobo' => $vatKobo,
                'wht_kobo' => $whtKobo,
                'total_kobo' => $totalKobo,
                'net_payable_kobo' => $netPayableKobo,
            ]);
        });

        return $this->publicInvoices->getPublicInvoicePayload($token);
    }

    /**
     * Client e-signs and accepts a quote (optionally auto-converting into an invoice).
     *
     * @param  array{signature_name: string, signature_title?: string|null, lpo_number?: string|null, auto_convert?: bool}  $data
     * @return array<string, mixed>
     */
    public function acceptWithSignature(string $token, array $data, ?string $ipAddress = null): array
    {
        $convertedInvoice = DB::transaction(function () use ($token, $data, $ipAddress): ?array {
            $quote = Invoice::with(['business.owner', 'customer', 'items'])
                ->where('public_token', $token)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertInteractiveQuoteEditable($quote);

            $business = $quote->business;
            /** @var User $actor */
            $actor = $business->owner ?: User::findOrFail($business->owner_id);

            $quote->update([
                'accepted_signature_name' => trim($data['signature_name']),
                'accepted_signature_title' => isset($data['signature_title']) && trim((string) $data['signature_title']) !== ''
                    ? trim((string) $data['signature_title'])
                    : null,
                'accepted_ip' => $ipAddress,
                'accepted_at' => now(),
                'lpo_number' => ! empty($data['lpo_number']) ? trim((string) $data['lpo_number']) : $quote->lpo_number,
            ]);

            $this->approveQuote->execute($business, $quote, $actor, [
                'lpo_number' => $quote->lpo_number,
            ], $ipAddress);

            $convertedInvoice = null;
            if (($data['auto_convert'] ?? true) && ! $quote->converted_invoice_id) {
                $res = $this->convertQuote->execute($business, $quote->fresh('items'), $actor, [
                    'mark_sent' => true,
                ], $ipAddress);

                if (is_array($res) && isset($res['invoice'])) {
                    /** @var Invoice $inv */
                    $inv = $res['invoice'];
                    $convertedInvoice = [
                        'uuid' => $inv->uuid,
                        'invoice_number' => $inv->invoice_number,
                        'public_token' => $inv->public_token,
                    ];
                }
            }

            return $convertedInvoice;
        });

        return [
            ...$this->publicInvoices->getPublicInvoicePayload($token),
            'converted_invoice' => $convertedInvoice,
        ];
    }

    /**
     * Client submits an adjustment / counter-offer request on a public quote.
     *
     * @return array<string, mixed>
     */
    public function submitCounterOffer(string $token, string $notes, ?string $ipAddress = null): array
    {
        [$business, $actor, $quote, $cleanNotes] = DB::transaction(function () use ($token, $notes): array {
            $quote = Invoice::with(['business.owner', 'customer'])
                ->where('public_token', $token)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertInteractiveQuoteEditable($quote);

            $cleanNotes = trim($notes);
            $quote->update([
                'counter_offer_notes' => $cleanNotes,
                'counter_offer_status' => 'pending',
                'counter_offer_at' => now(),
            ]);

            $business = $quote->business;
            /** @var User $actor */
            $actor = $business->owner ?: User::findOrFail($business->owner_id);

            return [$business, $actor, $quote, $cleanNotes];
        });

        $this->audit->log($business, $actor, 'quote.counter_offer_submitted', $quote, [
            'quote_number' => $quote->invoice_number,
            'notes' => $cleanNotes,
        ], $ipAddress);

        $this->notifications->pulse($business, 'quote.counter_offer', [
            'quote_id' => $quote->id,
            'quote_number' => $quote->invoice_number,
            'notes' => $cleanNotes,
        ]);

        return $this->publicInvoices->getPublicInvoicePayload($token);
    }

    private function assertInteractiveQuoteEditable(Invoice $quote): void
    {
        if ($quote->document_type === Invoice::DOC_INVOICE) {
            throw new InvalidArgumentException('Interactive quote actions are only available on quotations and proformas.');
        }

        if ($quote->status === Invoice::STATUS_VOID) {
            throw new InvalidArgumentException('This quote has been voided.');
        }

        if ($quote->approval_status === Invoice::APPROVAL_CONVERTED) {
            throw new InvalidArgumentException('This quote has already been converted to an invoice.');
        }
    }
}
