<?php

namespace Modules\Notifications\Actions;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Invoicing\Models\Invoice;
use Modules\Notifications\Services\MetaCloudApiClient;
use Modules\Payments\Actions\SubmitTransferProofAction;
use Modules\Payments\Events\WhatsAppTransferProofReceived;
use Modules\Payments\Models\Payment;
use Modules\Documents\Models\CompanyDocument;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Models\Business;

class HandleCustomerTransferProofAction
{
    public const MAX_PROOF_BYTES = 5_242_880; // 5 MB

    public const ALLOWED_PROOF_MIMES = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'application/pdf',
    ];

    public function __construct(
        private readonly MetaCloudApiClient $metaClient,
        private readonly SubmitTransferProofAction $submitProof,
        private readonly TenantDatabaseManager $tenancy,
        private readonly EntitlementService $entitlements,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Download WhatsApp transfer proof image/PDF, store in Document Vault (quota-checked),
     * create pending bank_transfer Payment, and notify finance desk.
     *
     * @return array{payment: Payment, document_uuid: ?string, vault_quota_exceeded: bool}
     */
    public function execute(
        Business $business,
        Invoice $invoice,
        string $mediaId,
        string $wamid = '',
        ?string $caption = null,
    ): array {
        $invoice->loadMissing('customer');

        if ($invoice->document_type !== Invoice::DOC_INVOICE) {
            throw new InvalidArgumentException('This document cannot accept bank transfer proofs directly.');
        }

        if ($invoice->balance_kobo <= 0 || in_array($invoice->status, [Invoice::STATUS_PAID, Invoice::STATUS_VOID], true)) {
            throw new InvalidArgumentException("Invoice {$invoice->invoice_number} is already paid or voided.");
        }

        if ($invoice->credit_approval_status === Invoice::CREDIT_PENDING) {
            throw new InvalidArgumentException('This invoice is awaiting credit approval and cannot accept transfer proofs yet.');
        }

        $media = $this->metaClient->downloadMedia(
            business: $business,
            mediaId: $mediaId,
            allowedMimeTypes: self::ALLOWED_PROOF_MIMES,
            maxBytes: self::MAX_PROOF_BYTES,
        );

        $ext = match ($media['mime_type']) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            'application/pdf' => 'pdf',
            default => 'jpg',
        };

        $documentUuid = null;
        $vaultQuotaExceeded = false;

        $this->tenancy->ensureProvisioned($business);
        $this->tenancy->runForBusiness($business, function () use (
            $business,
            $invoice,
            $media,
            $ext,
            &$documentUuid,
            &$vaultQuotaExceeded
        ): void {
            $usedBytes = (int) CompanyDocument::query()->sum('size_bytes');
            if (! $this->entitlements->canUploadDocument($business, $usedBytes, $media['file_size'])) {
                $vaultQuotaExceeded = true;

                return;
            }

            $disk = Storage::disk((string) config('filesystems.private_disk', 's3'));
            $filename = "wa-proof-{$invoice->invoice_number}-".Str::random(8).".{$ext}";
            $storagePath = "tenants/{$business->id}/documents/{$filename}";
            $disk->put($storagePath, $media['bytes']);

            $doc = CompanyDocument::create([
                'title' => mb_substr("Transfer Proof {$invoice->invoice_number}", 0, 180),
                'folder' => 'transfer-proofs',
                'original_name' => $filename,
                'mime_type' => $media['mime_type'],
                'size_bytes' => $media['file_size'],
                'storage_path' => $storagePath,
                'entity_type' => 'invoice',
                'entity_id' => $invoice->id,
                'uploaded_by' => $business->owner_id,
            ]);

            $documentUuid = (string) ($doc->uuid ?? $doc->id);
        });

        $cleanRefSuffix = strtoupper(substr(preg_replace('/\W+/', '', $wamid) ?: Str::random(8), -8));
        $customerName = $invoice->customer?->company_name ?: ($invoice->customer?->name ?? 'WhatsApp Customer');
        $notes = $vaultQuotaExceeded
            ? 'Submitted via WhatsApp reminder (Document Vault storage full; image not archived).'
            : ($caption !== null && trim($caption) !== ''
                ? mb_substr('WhatsApp proof note: '.trim($caption), 0, 450)
                : 'Receipt submitted via WhatsApp reminder.');

        $payment = $this->submitProof->execute($invoice, [
            'amount_kobo' => (int) $invoice->balance_kobo,
            'payer_name' => $customerName,
            'reference' => "WA-{$cleanRefSuffix}",
            'proof_document_uuid' => $documentUuid,
            'notes' => $notes,
        ]);

        if ($business->owner) {
            $this->audit->log($business, $business->owner, 'payment.whatsapp_proof_received', $payment, [
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'document_uuid' => $documentUuid,
                'vault_quota_exceeded' => $vaultQuotaExceeded,
            ]);
        }

        WhatsAppTransferProofReceived::dispatch(
            $business,
            $invoice->fresh('customer'),
            $payment,
            $documentUuid,
            $vaultQuotaExceeded,
        );

        return [
            'payment' => $payment,
            'document_uuid' => $documentUuid,
            'vault_quota_exceeded' => $vaultQuotaExceeded,
        ];
    }
}
