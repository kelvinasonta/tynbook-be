<?php

namespace Modules\Invoicing\Actions;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\CatalogItem;
use Modules\Invoicing\Models\Invoice;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\Money;
use Modules\Shared\Support\PhoneNormalizer;
use Modules\Shared\Support\SecurityHelpers;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Services\RoleService;

class CreateCopilotDocumentAction
{
    public function __construct(
        private readonly CreateInvoiceAction $createInvoice,
        private readonly CreateQuoteAction $createQuote,
        private readonly SendQuoteAction $sendQuote,
        private readonly EmailInvoiceAction $emailInvoice,
        private readonly EntitlementService $entitlements,
        private readonly RoleService $roles,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Finalize a Copilot draft into an Invoice, Quotation, or Proforma under an atomic lock.
     *
     * @param  array<string, mixed>  $context
     * @return array{
     *   success: bool,
     *   document: ?Invoice,
     *   approval_required: bool,
     *   credit_held: bool,
     *   email_sent: bool,
     *   message: string,
     *   public_url: ?string,
     *   app_url: ?string
     * }
     */
    public function execute(
        string $sessionUuid,
        array $context,
        Business $business,
        User $actor,
        bool $confirmSend,
        ?string $ipAddress = null,
    ): array {
        $lock = Cache::lock("copilot:finalize:{$sessionUuid}", 15);
        if (! $lock->get()) {
            return $this->fail('Your previous confirmation is still processing. Please wait a moment.');
        }

        try {
            return $this->executeLocked($context, $business, $actor, $confirmSend, $ipAddress);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function executeLocked(
        array $context,
        Business $business,
        User $actor,
        bool $confirmSend,
        ?string $ipAddress,
    ): array {
        $draft = is_array($context['draft'] ?? null) ? $context['draft'] : [];

        if ($draft === [] || empty($draft['items']) || ! is_array($draft['items'])) {
            return $this->fail('Draft has no line items. Please describe the items and amounts first.');
        }

        $docType = (string) ($draft['document_type'] ?? Invoice::DOC_INVOICE);
        if (! in_array($docType, [Invoice::DOC_INVOICE, Invoice::DOC_QUOTATION, Invoice::DOC_PROFORMA], true)) {
            $docType = Invoice::DOC_INVOICE;
        }
        $isQuote = $docType !== Invoice::DOC_INVOICE;

        $effectivePerms = $this->roles->effectivePermissions($business, $actor);
        $neededCreate = $isQuote ? 'quotes.create' : 'invoices.create';
        if (! in_array($neededCreate, $effectivePerms, true)) {
            return $this->fail("You do not have the {$neededCreate} permission in {$business->name}.");
        }
        if ($confirmSend && ! $isQuote && ! in_array('invoices.send', $effectivePerms, true)) {
            $confirmSend = false;
        }
        if ($confirmSend && $isQuote && ! in_array('quotes.send', $effectivePerms, true)) {
            $confirmSend = false;
        }

        if (! $isQuote && ! $this->entitlements->canCreateInvoice($business)) {
            $planName = (string) ($this->entitlements->planFor($business)['name'] ?? 'Starter');

            return $this->fail("Monthly invoice limit reached on your {$planName} plan. Upgrade in Billing to issue more invoices.");
        }

        $customer = $this->resolveOrCreateCustomer($business, $actor, $draft, $context, $effectivePerms, $ipAddress);
        if (is_string($customer)) {
            return $this->fail($customer);
        }

        $items = $this->mapItemsForCreate($business->id, $draft['items']);
        if ($items === []) {
            return $this->fail('No valid billable line items were found in this draft.');
        }

        $payload = [
            'document_type' => $docType,
            'issue_date' => (string) ($draft['issue_date'] ?? now()->toDateString()),
            'due_date' => (string) ($draft['due_date'] ?? now()->addDays(14)->toDateString()),
            'vat_rate' => $draft['vat_rate'] ?? null,
            'wht_rate' => $draft['wht_rate'] ?? null,
            'wht_category' => $draft['wht_category'] ?? null,
            'discount_type' => $draft['discount_type'] ?? 'none',
            'discount_value' => $draft['discount_value'] ?? 0,
            'lpo_number' => $draft['lpo_number'] ?? null,
            'notes' => $draft['notes'] ?? null,
            'payment_instructions' => $draft['payment_instructions'] ?? null,
            'chaser_paused' => (bool) ($draft['chaser_paused'] ?? false),
            'scheduled_send_at' => $draft['scheduled_send_at'] ?? null,
            'items' => $items,
            'mark_sent' => ! $isQuote && $confirmSend,
        ];

        $frontendBase = SecurityHelpers::resolveTrustedFrontendUrl();

        if (! $isQuote) {
            $result = $this->createInvoice->execute($business, $customer, $actor, $payload, false, $ipAddress);
            if ($result instanceof JsonResponse) {
                $decoded = $result->getData(true);

                return $this->fail((string) ($decoded['message'] ?? 'Unable to create invoice.'));
            }

            /** @var Invoice $invoice */
            $invoice = $result['invoice'];
            $approvalRequired = ! empty($result['approval_required']);
            $creditHeld = $invoice->credit_approval_status === Invoice::CREDIT_PENDING;
            $emailSent = false;

            if ($confirmSend && ! $approvalRequired && ! $creditHeld && $invoice->status === Invoice::STATUS_SENT && filter_var((string) $customer->email, FILTER_VALIDATE_EMAIL)) {
                $emailOutcome = $this->emailInvoice->execute($business, $invoice, $actor, [
                    'email' => $customer->email,
                ], $ipAddress);
                if (is_array($emailOutcome)) {
                    $emailSent = true;
                }
            }

            $publicUrl = "{$frontendBase}/i/{$invoice->public_token}";
            $totalFormatted = Money::formatNaira((int) $invoice->net_payable_kobo);

            if ($approvalRequired) {
                $msg = "Invoice {$invoice->invoice_number} ({$totalFormatted}) created and submitted for approval — not sent to client yet.";
            } elseif ($creditHeld) {
                $msg = "Invoice {$invoice->invoice_number} ({$totalFormatted}) saved as draft pending owner credit-limit approval.";
            } elseif ($confirmSend) {
                $delivery = $emailSent ? " and emailed to {$customer->email}" : ' (ready to share)';
                $msg = "Invoice {$invoice->invoice_number} ({$totalFormatted}) for {$customer->name} is confirmed & sent{$delivery}.\nPayment Link: {$publicUrl}";
            } else {
                $msg = "Draft invoice {$invoice->invoice_number} ({$totalFormatted}) saved for {$customer->name}.\nReview link: {$publicUrl}";
            }

            return [
                'success' => true,
                'document' => $invoice,
                'approval_required' => $approvalRequired,
                'credit_held' => $creditHeld,
                'email_sent' => $emailSent,
                'message' => $msg,
                'public_url' => $publicUrl,
                'app_url' => "/org/{$business->uuid}/invoices/{$invoice->uuid}",
            ];
        }

        try {
            $quote = DB::transaction(fn () => $this->createQuote->execute($business, $customer, $actor, $payload, $ipAddress));
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }

        $emailSent = false;
        if ($confirmSend) {
            $sendOutcome = $this->sendQuote->execute(
                $business,
                $quote,
                $actor,
                filter_var((string) $customer->email, FILTER_VALIDATE_EMAIL) !== false,
                $customer->email,
                $ipAddress,
            );
            $quote = $sendOutcome['quote'];
            $emailSent = $sendOutcome['email_sent'];
        }

        $docLabel = $docType === Invoice::DOC_PROFORMA ? 'Proforma' : 'Quotation';
        $totalFormatted = Money::formatNaira((int) $quote->net_payable_kobo);
        $publicUrl = "{$frontendBase}/i/{$quote->public_token}";

        $msg = $confirmSend
            ? "{$docLabel} {$quote->invoice_number} ({$totalFormatted}) for {$customer->name} created & sent".($emailSent ? " to {$customer->email}" : '').".\nLink: {$publicUrl}"
            : "Draft {$docLabel} {$quote->invoice_number} ({$totalFormatted}) saved for {$customer->name}.";

        return [
            'success' => true,
            'document' => $quote,
            'approval_required' => false,
            'credit_held' => false,
            'email_sent' => $emailSent,
            'message' => $msg,
            'public_url' => $publicUrl,
            'app_url' => "/org/{$business->uuid}/quotes",
        ];
    }

    /**
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>  $context
     * @param  list<string>  $effectivePerms
     */
    private function resolveOrCreateCustomer(
        Business $business,
        User $actor,
        array $draft,
        array $context,
        array $effectivePerms,
        ?string $ipAddress,
    ): Customer|string {
        $customerUuid = trim((string) ($draft['customer_id'] ?? ''));
        if ($customerUuid !== '') {
            $existing = Customer::where('business_id', $business->id)
                ->where('uuid', $customerUuid)
                ->first();
            if ($existing) {
                return $existing;
            }
        }

        $newCust = is_array($context['new_customer'] ?? null) ? $context['new_customer'] : null;
        if ($newCust !== null && ! empty($newCust['name']) && ! empty($newCust['phone'])) {
            if (! in_array('customers.create', $effectivePerms, true)) {
                return 'You do not have permission to create new customers in this workspace.';
            }

            if (! $this->entitlements->canCreateCustomer($business)) {
                $planName = (string) ($this->entitlements->planFor($business)['name'] ?? 'Starter');

                return "Customer limit reached on your {$planName} plan. Please select an existing customer or upgrade your plan.";
            }

            $e164 = PhoneNormalizer::toE164((string) $newCust['phone']) ?: trim((string) $newCust['phone']);
            $email = isset($newCust['email']) && filter_var($newCust['email'], FILTER_VALIDATE_EMAIL)
                ? strtolower(trim((string) $newCust['email']))
                : null;

            $customer = Customer::create([
                'business_id' => $business->id,
                'customer_type' => 'business',
                'name' => mb_substr(trim((string) $newCust['name']), 0, 120),
                'phone' => $e164,
                'email' => $email,
                'payment_terms_days' => 14,
            ]);

            $this->audit->log($business, $actor, 'customer.created', $customer, [
                'source' => 'copilot',
                'name' => $customer->name,
            ], $ipAddress);

            return $customer;
        }

        return 'Please select an existing customer or provide contact details to add them first.';
    }

    /**
     * @param  list<array<string, mixed>>  $rawItems
     * @return list<array<string, mixed>>
     */
    private function mapItemsForCreate(int $businessId, array $rawItems): array
    {
        $catalogMap = [];
        $uuids = array_values(array_unique(array_filter(array_map(
            fn ($item) => isset($item['catalog_item_id']) && is_string($item['catalog_item_id']) ? $item['catalog_item_id'] : null,
            $rawItems
        ))));

        if ($uuids !== []) {
            $catalogMap = CatalogItem::where('business_id', $businessId)
                ->whereIn('uuid', $uuids)
                ->pluck('id', 'uuid')
                ->all();
        }

        $mapped = [];
        foreach ($rawItems as $item) {
            if (! is_array($item) || empty($item['description'])) {
                continue;
            }
            $catUuid = is_string($item['catalog_item_id'] ?? null) ? $item['catalog_item_id'] : null;
            $mapped[] = [
                'catalog_item_id' => $catUuid !== null ? ($catalogMap[$catUuid] ?? null) : null,
                'description' => (string) $item['description'],
                'quantity' => (float) ($item['quantity'] ?? 1),
                'unit_price_kobo' => (int) ($item['unit_price_kobo'] ?? 0),
                'tax_treatment' => (string) ($item['tax_treatment'] ?? Invoice::TAX_TAXABLE),
                'discount_kobo' => (int) ($item['discount_kobo'] ?? 0),
            ];
        }

        return $mapped;
    }

    /**
     * @return array{
     *   success: bool,
     *   document: null,
     *   approval_required: bool,
     *   credit_held: bool,
     *   email_sent: bool,
     *   message: string,
     *   public_url: null,
     *   app_url: null
     * }
     */
    private function fail(string $message): array
    {
        return [
            'success' => false,
            'document' => null,
            'approval_required' => false,
            'credit_held' => false,
            'email_sent' => false,
            'message' => $message,
            'public_url' => null,
            'app_url' => null,
        ];
    }
}
