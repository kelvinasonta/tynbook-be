<?php

namespace Modules\Invoicing\Services;

use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\PlatformBrand;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;
use Modules\Shared\Support\SecurityHelpers;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class EInvoiceService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Evaluate Nigerian NRS/FIRS Merchant Buyer Solution (MBS) schema readiness.
     *
     * @return array<string, mixed>
     */
    public function checkReadiness(Invoice $invoice): array
    {
        $invoice->loadMissing(['business', 'customer', 'items']);
        $business = $invoice->business;
        $customer = $invoice->customer;

        $checks = [
            [
                'key' => 'supplier_tin',
                'label' => 'Supplier TIN configured',
                'passed' => ! empty(trim((string) $business?->tin)),
                'required' => true,
            ],
            [
                'key' => 'supplier_rc_address',
                'label' => 'Supplier RC Number & registered address',
                'passed' => ! empty(trim((string) $business?->rc_number)) && ! empty(trim((string) $business?->address)),
                'required' => false,
            ],
            [
                'key' => 'buyer_tin',
                'label' => 'Customer TIN on file (recommended for B2B VAT/WHT credit)',
                'passed' => ! empty(trim((string) $customer?->tin)),
                'required' => false,
            ],
            [
                'key' => 'line_items',
                'label' => 'Valid line items with tax treatment classification',
                'passed' => $invoice->items->count() > 0,
                'required' => true,
            ],
            [
                'key' => 'hsn_sac_codes',
                'label' => 'HSN/SAC classification codes on line items',
                'passed' => $invoice->items->isNotEmpty()
                    && $invoice->items->every(fn ($it): bool => trim((string) $it->hsn_sac_code) !== ''),
                'required' => false,
            ],
            [
                'key' => 'mbs_credentials',
                'label' => 'Authorized NRS/FIRS Access Point Provider (APP) endpoint & credentials',
                'passed' => (bool) $business?->has_einvoice_credentials
                    && in_array($business?->einvoice_mode, ['sandbox', 'production'], true),
                'required' => false,
            ],
        ];

        $isNigerianWorkspace = $this->isNigerianWorkspace($business);
        $requiredMet = collect($checks)->where('required', true)->every('passed', true);

        return [
            'applicable' => $isNigerianWorkspace,
            'schema_ready' => $requiredMet,
            'live_clearance_configured' => (bool) $business?->has_einvoice_credentials
                && in_array($business?->einvoice_mode, ['sandbox', 'production'], true),
            'einvoice_status' => $invoice->einvoice_status ?? Invoice::EINVOICE_NOT_SUBMITTED,
            'einvoice_irn' => $invoice->einvoice_irn,
            'einvoice_csid' => $invoice->einvoice_csid,
            'disclaimer' => $isNigerianWorkspace
                ? 'Structured UBL/NRS-MBS readiness payload and '.PlatformBrand::name().' QR authenticity verification. Official government IRN/CSID clearance requires an authorized NRS/FIRS Access Point Provider connection.'
                : 'NRS/FIRS e-invoicing applies to NGN-denominated Nigerian tax workspaces. Non-Nigerian workspaces use standard VAT/invoice verification.',
            'checks' => $checks,
        ];
    }

    public function isNigerianWorkspace(?Business $business): bool
    {
        $currency = strtoupper(trim((string) ($business?->currency ?? 'NGN')));

        return $currency === '' || $currency === 'NGN';
    }

    /**
     * Build a structured UBL / Nigeria MBS-compatible JSON e-invoice payload.
     *
     * @return array<string, mixed>
     */
    public function buildPayload(Invoice $invoice, ?string $frontendBaseUrl = null): array
    {
        $invoice->loadMissing(['business', 'customer', 'items']);
        $business = $invoice->business;
        $customer = $invoice->customer;
        $baseUrl = SecurityHelpers::resolveTrustedFrontendUrl($frontendBaseUrl);
        $verificationUrl = ! empty($invoice->public_token)
            ? "{$baseUrl}/i/{$invoice->public_token}"
            : null;
        $officialClearance = $invoice->einvoice_status === Invoice::EINVOICE_CLEARED && ! empty($invoice->einvoice_irn);
        $einvoiceStatus = $invoice->einvoice_status ?? Invoice::EINVOICE_NOT_SUBMITTED;

        $currencyCode = strtoupper((string) ($invoice->currency ?: $business?->currency ?: 'NGN'));

        return [
            'profile' => 'NG-NRS-MBS-READINESS-1.0',
            'document_type' => strtoupper($invoice->document_type ?? Invoice::DOC_INVOICE),
            'invoice_number' => $invoice->invoice_number,
            'issue_date' => $invoice->issue_date?->format('Y-m-d'),
            'due_date' => $invoice->due_date?->format('Y-m-d'),
            'currency_code' => $currencyCode,
            'purchase_order_reference' => $invoice->lpo_number,
            'verification_url' => $verificationUrl,
            'official_clearance' => $officialClearance,
            'irn' => $invoice->einvoice_irn,
            'csid' => $invoice->einvoice_csid,
            'einvoice_status' => $einvoiceStatus,
            'qr_metadata' => [
                'verification_url' => $verificationUrl,
                'irn' => $invoice->einvoice_irn,
                'csid' => $invoice->einvoice_csid,
                'official_clearance' => $officialClearance,
            ],
            'accounting_supplier_party' => [
                'name' => $business?->name,
                'tin' => $business?->tin,
                'rc_number' => $business?->rc_number,
                'tax_office' => $business?->tax_office,
                'vat_registered' => (bool) ($business?->vat_registered ?? true),
                'address' => $business?->address,
                'email' => $business?->email,
                'phone' => $business?->phone,
            ],
            'accounting_customer_party' => [
                'name' => $customer?->company_name ?: $customer?->name,
                'contact_name' => $customer?->name,
                'tin' => $customer?->tin,
                'address' => $customer?->address,
            ],
            'tax_total' => [
                'subtotal_kobo' => (int) $invoice->subtotal_kobo,
                'discount_kobo' => (int) $invoice->discount_kobo,
                'taxable_amount_kobo' => (int) $invoice->taxable_subtotal_kobo,
                'non_taxable_amount_kobo' => (int) $invoice->non_taxable_subtotal_kobo,
                'zero_rated_amount_kobo' => (int) $invoice->zero_rated_subtotal_kobo,
                'exempt_amount_kobo' => (int) $invoice->exempt_subtotal_kobo,
                'vat_rate_percent' => (float) $invoice->vat_rate,
                'vat_amount_kobo' => (int) $invoice->vat_kobo,
                'wht_rate_percent' => (float) $invoice->wht_rate,
                'wht_category' => $invoice->wht_category,
                'wht_amount_kobo' => (int) $invoice->wht_kobo,
                'invoice_total_kobo' => (int) $invoice->total_kobo,
                'net_payable_kobo' => (int) $invoice->net_payable_kobo,
                'early_discount_kobo' => (int) ($invoice->early_discount_kobo ?? 0),
                'late_fee_kobo' => (int) ($invoice->late_fee_kobo ?? 0),
                'effective_payable_kobo' => (int) $invoice->effective_payable_kobo,
                'paid_kobo' => (int) ($invoice->paid_kobo ?? 0),
                'balance_kobo' => (int) $invoice->balance_kobo,
            ],
            'invoice_lines' => $invoice->items->map(function ($item, int $index) use ($invoice): array {
                $scheme = match ($item->tax_treatment) {
                    Invoice::TAX_ZERO_RATED => 'ZERO_RATED',
                    Invoice::TAX_EXEMPT => 'EXEMPT',
                    default => 'STANDARD_VAT',
                };

                return [
                    'line_number' => $index + 1,
                    'description' => $item->description,
                    'hsn_sac_code' => $item->hsn_sac_code,
                    'quantity' => (float) $item->quantity,
                    'unit_price_kobo' => (int) $item->unit_price_kobo,
                    'discount_kobo' => (int) ($item->discount_kobo ?? 0),
                    'line_extension_kobo' => (int) $item->line_total_kobo,
                    'tax_treatment' => $scheme,
                    'vat_rate_percent' => $scheme === 'STANDARD_VAT' ? (float) $invoice->vat_rate : 0.0,
                    'vat_kobo' => (int) ($item->vat_kobo ?? 0),
                ];
            })->values()->all(),
        ];
    }

    public function preparePayload(Invoice $invoice, User $actor, ?string $frontendBaseUrl = null, ?string $ipAddress = null): Invoice
    {
        $this->assertEligibleForEinvoice($invoice);

        $readiness = $this->checkReadiness($invoice);
        if (! $readiness['schema_ready']) {
            throw new RuntimeException('Cannot prepare e-invoice payload: supplier TIN and at least one line item are required.');
        }

        $payload = $this->buildPayload($invoice, $frontendBaseUrl);

        $invoice->update([
            'einvoice_payload' => $payload,
            'einvoice_status' => $invoice->einvoice_status === Invoice::EINVOICE_CLEARED
                ? Invoice::EINVOICE_CLEARED
                : Invoice::EINVOICE_READY,
            'einvoice_last_error' => null,
        ]);

        $this->audit->log($invoice->business, $actor, 'einvoice.payload_prepared', $invoice, [
            'invoice_number' => $invoice->invoice_number,
            'einvoice_status' => $invoice->einvoice_status,
        ], $ipAddress);

        return $invoice->fresh(['customer', 'items', 'payments.receipt']);
    }

    public function submitToConfiguredEndpoint(Invoice $invoice, User $actor, ?string $frontendBaseUrl = null, ?string $ipAddress = null): Invoice
    {
        $this->assertEligibleForEinvoice($invoice);
        $invoice->loadMissing(['business', 'customer', 'items']);
        /** @var Business $business */
        $business = $invoice->business;

        $readiness = $this->checkReadiness($invoice);
        if (! $readiness['schema_ready']) {
            throw new RuntimeException('Cannot submit e-invoice: supplier TIN and at least one line item are required.');
        }

        if (! in_array($business->einvoice_mode, ['sandbox', 'production'], true) || ! $business->has_einvoice_credentials) {
            throw new RuntimeException('Live NRS/FIRS Access Point Provider endpoint and API credentials are not configured for this organization. Prepared e-invoice payload remains in readiness mode without official government clearance.');
        }

        $endpoint = SecurityHelpers::assertSafeOutboundUrl((string) $business->einvoice_endpoint_url);
        $payload = $this->buildPayload($invoice, $frontendBaseUrl);
        $secrets = [(string) $business->einvoice_api_secret];

        try {
            $response = Http::withOptions(['allow_redirects' => false])
                ->withHeaders([
                    'Authorization' => 'Bearer '.$business->einvoice_api_secret,
                    'X-Client-Id' => (string) ($business->einvoice_client_id ?? ''),
                    'Accept' => 'application/json',
                ])->timeout(15)->post($endpoint, $payload);

            if ($response->failed()) {
                $msg = SecurityHelpers::redactSecrets(
                    (string) ($response->json('message') ?? 'Provider rejected e-invoice submission (HTTP '.$response->status().').'),
                    $secrets
                );
                $invoice->update([
                    'einvoice_payload' => $payload,
                    'einvoice_status' => Invoice::EINVOICE_FAILED,
                    'einvoice_last_error' => mb_substr($msg, 0, 500),
                ]);

                throw new RuntimeException($msg);
            }

            $irn = trim((string) ($response->json('irn') ?? ''));
            $csid = trim((string) ($response->json('csid') ?? ''));
            $resolvedIrn = $irn !== '' ? $irn : null;
            $resolvedCsid = $csid !== '' ? $csid : null;
            $nextStatus = $resolvedIrn !== null ? Invoice::EINVOICE_CLEARED : Invoice::EINVOICE_SUBMITTED;
            $officialClearance = $nextStatus === Invoice::EINVOICE_CLEARED;

            $payload['irn'] = $resolvedIrn;
            $payload['csid'] = $resolvedCsid;
            $payload['official_clearance'] = $officialClearance;
            $payload['einvoice_status'] = $nextStatus;
            $payload['qr_metadata'] = [
                'verification_url' => $payload['verification_url'] ?? null,
                'irn' => $resolvedIrn,
                'csid' => $resolvedCsid,
                'official_clearance' => $officialClearance,
            ];

            $invoice->update([
                'einvoice_payload' => $payload,
                'einvoice_status' => $nextStatus,
                'einvoice_irn' => $resolvedIrn,
                'einvoice_csid' => $resolvedCsid,
                'einvoice_submitted_at' => now(),
                'einvoice_last_error' => null,
            ]);

            $this->audit->log($business, $actor, 'einvoice.submitted', $invoice, [
                'invoice_number' => $invoice->invoice_number,
                'einvoice_status' => $invoice->einvoice_status,
                'einvoice_irn' => $invoice->einvoice_irn,
            ], $ipAddress);

            return $invoice->fresh(['customer', 'items', 'payments.receipt']);
        } catch (Throwable $e) {
            if ($e instanceof RuntimeException && $invoice->einvoice_status === Invoice::EINVOICE_FAILED) {
                throw $e;
            }
            $safeErr = SecurityHelpers::redactSecrets($e->getMessage(), $secrets);
            $invoice->update([
                'einvoice_payload' => $payload,
                'einvoice_status' => Invoice::EINVOICE_FAILED,
                'einvoice_last_error' => mb_substr($safeErr, 0, 500),
            ]);
            throw new RuntimeException($safeErr, 0, $e);
        }
    }

    private function assertEligibleForEinvoice(Invoice $invoice): void
    {
        if ($invoice->document_type !== Invoice::DOC_INVOICE) {
            throw new RuntimeException('E-invoicing is only supported for formal tax invoices, not quotations or proformas.');
        }

        if ($invoice->status === Invoice::STATUS_VOID || $invoice->credit_approval_status === Invoice::CREDIT_REJECTED) {
            throw new RuntimeException('Cannot prepare or submit e-invoice payloads for a voided invoice.');
        }

        if ($invoice->credit_approval_status === Invoice::CREDIT_PENDING) {
            throw new RuntimeException('Cannot prepare or submit e-invoice payloads while this invoice is awaiting owner credit-limit approval.');
        }
    }
}
