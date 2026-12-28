<?php

namespace Modules\Assistant\Services;

use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use Modules\Auth\Models\User;
use Modules\Invoicing\Services\InvoiceAiDraftService;
use Modules\Notifications\Services\AudioTranscriptionService;
use Modules\Shared\Services\FeatureFlagService;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\ModuleManager;
use Modules\Workspace\Services\RoleService;
use Throwable;

class CopilotAttachmentService
{
    public function __construct(
        private readonly AudioTranscriptionService $transcriber,
        private readonly AiGatewayService $ai,
        private readonly InvoiceAiDraftService $invoiceAiDraft,
        private readonly RoleService $roles,
        private readonly FeatureFlagService $featureFlags,
        private readonly ModuleManager $moduleManager,
    ) {}

    public function transcribeAudio(string $bytes, string $mime): string
    {
        if ($bytes === '') {
            throw new InvalidArgumentException('Uploaded audio clip is empty.');
        }

        try {
            return $this->transcriber->transcribeBytes($bytes, $mime);
        } catch (Throwable $e) {
            throw new InvalidArgumentException($e->getMessage(), 0, $e);
        }
    }

    /**
     * Classify and extract structured prompt text from an uploaded receipt, invoice, or LPO document.
     *
     * @throws AuthorizationException
     */
    public function extractDocumentPrompt(
        Business $business,
        User $user,
        string $bytes,
        string $mime,
        ?string $hintText = null,
    ): string {
        $hint = (string) ($hintText ?? '');
        $explicitInvoiceHint = (bool) preg_match('/\b(invoice|quote|quotation|proforma|lpo|bill\s+client)\b/i', $hint);
        $explicitExpenseHint = (bool) preg_match('/\b(expense|receipt|spent|bought|paid\s+for|fuel|diesel|transport|petty\s+cash)\b/i', $hint);

        $permissions = $this->roles->effectivePermissions($business, $user);
        $canCreateExpense = $this->featureFlags->isEnabled('finance')
            && $this->moduleManager->isEnabled($business, 'finance')
            && in_array('expenses.create', $permissions, true);
        $canCreateInvoiceDoc = $this->featureFlags->isEnabled('invoicing')
            && (in_array('invoices.create', $permissions, true) || in_array('quotes.create', $permissions, true));

        if (! $canCreateExpense && ! $canCreateInvoiceDoc) {
            throw new AuthorizationException(
                'You do not have permission to extract or create billing/expense documents in this workspace.'
            );
        }

        if ($canCreateExpense && ! $explicitInvoiceHint) {
            if ($this->ai->hasExternalProvider()) {
                $classifySystem = 'Inspect this uploaded image or PDF. Determine if it is an expense/purchase receipt ("expense_receipt") or a customer sales order/LPO/invoice ("invoice"). '
                    .'Return ONLY JSON: {"kind":"expense_receipt|invoice","vendor":"string|null","description":"string|null","category":"string|null","amount_naira":0}';
                $res = $this->ai->generateJsonFromMedia(
                    $bytes,
                    $mime,
                    $classifySystem,
                    $hint !== '' ? $hint : 'Classify this document and extract receipt expense details if it is a receipt.',
                    30,
                    ['tier' => AiGatewayService::TIER_HIGH],
                );
                $data = is_array($res['data'] ?? null) ? $res['data'] : [];
                if (($data['kind'] ?? '') === 'expense_receipt' || $explicitExpenseHint) {
                    $amountNaira = (float) ($data['amount_naira'] ?? 0);
                    $vendor = trim((string) ($data['vendor'] ?? ''));
                    $desc = trim((string) ($data['description'] ?? ''));
                    $label = trim(implode(' - ', array_filter([$vendor, $desc]))) ?: 'Uploaded receipt';

                    return $amountNaira > 0
                        ? "Log expense {$amountNaira} for {$label}"
                        : "Log expense for {$label}";
                }
            } elseif ($explicitExpenseHint) {
                return $hint !== '' ? "Log expense {$hint}" : 'Log expense';
            }
        }

        if (! $canCreateInvoiceDoc) {
            throw new AuthorizationException(
                'You do not have permission to draft invoices or quotes from uploaded documents.'
            );
        }

        $extracted = $this->invoiceAiDraft->draftFromDocument(
            $business,
            $bytes,
            $mime,
            $hintText,
            null,
            $user->timezone,
        );
        $draft = $extracted['draft'] ?? [];
        $cust = $draft['matched_customer']['company_name']
            ?? $draft['matched_customer']['name']
            ?? $draft['suggested_customer_name']
            ?? '';
        $itemSummary = collect($draft['items'] ?? [])->map(function (array $it): string {
            $qty = (float) ($it['quantity'] ?? 1);
            $price = ((int) ($it['unit_price_kobo'] ?? 0)) / 100;

            return "{$qty} {$it['description']} at {$price}";
        })->implode(', ');

        return trim("Invoice {$cust} for {$itemSummary}".(! empty($draft['lpo_number']) ? " (LPO {$draft['lpo_number']})" : ''));
    }
}
