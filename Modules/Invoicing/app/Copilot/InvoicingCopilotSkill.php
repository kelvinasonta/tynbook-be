<?php

namespace Modules\Invoicing\Copilot;

use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Modules\Assistant\Services\AutonomousAssistantService;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Actions\ConvertQuoteAction;
use Modules\Invoicing\Actions\CreateCopilotDocumentAction;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Services\ChaserService;
use Modules\Invoicing\Services\InvoiceAiDraftService;
use Modules\Shared\Copilot\Contracts\CopilotSkill;
use Modules\Shared\Copilot\CopilotContext;
use Modules\Shared\Copilot\CopilotReply;
use Modules\Shared\Services\Money;
use Modules\Shared\Support\PhoneNormalizer;
use Modules\Shared\Support\SecurityHelpers;
use Modules\Subscription\Services\EntitlementService;

class InvoicingCopilotSkill implements CopilotSkill
{
    public function __construct(
        private readonly InvoiceAiDraftService $aiDraft,
        private readonly CreateCopilotDocumentAction $createDocument,
        private readonly ConvertQuoteAction $convertQuote,
        private readonly ChaserService $chasers,
        private readonly EntitlementService $entitlements,
        private readonly AutonomousAssistantService $phraser,
    ) {}

    public function key(): string
    {
        return 'invoicing';
    }

    public function requiredModule(): ?string
    {
        return 'invoicing';
    }

    public function label(): string
    {
        return 'Invoicing & Collections';
    }

    public function intentDescription(): string
    {
        return 'Create or draft invoices, quotes, and proformas, check pending/overdue/paid receivables, nudge clients for payment, or convert quotes to invoices.';
    }

    public function commands(): array
    {
        return [
            'pending',
            'unpaid',
            'overdue',
            'paid',
            'collected',
            'quotes',
            'quote',
            'proforma',
            'proformas',
        ];
    }

    public function actionPrefixes(): array
    {
        return [
            'copilot:confirm_send:',
            'copilot:save_draft:',
            'copilot:select_customer:',
            'copilot:nudge:',
            'copilot:convert:',
        ];
    }

    public function menuButtons(CopilotContext $ctx): array
    {
        $buttons = [];
        if ($ctx->hasPermission('invoices.view')) {
            $buttons[] = ['id' => 'copilot:menu:pending', 'title' => 'Pending Invoices'];
            $buttons[] = ['id' => 'copilot:menu:overdue', 'title' => 'Overdue Alerts'];
        }
        if ($ctx->hasPermission('quotes.view')) {
            $buttons[] = ['id' => 'copilot:menu:quotes', 'title' => 'Open Quotes'];
        }

        return $buttons;
    }

    public function promptExamples(CopilotContext $ctx): array
    {
        $examples = [];
        if ($ctx->hasPermission('invoices.create')) {
            $examples[] = '"Invoice Dangote Ltd for 20 bags of cement at ₦9,500, VAT 7.5%, due in 7 days"';
        }
        if ($ctx->hasPermission('quotes.create')) {
            $examples[] = '"Quote Acme Logistics ₦450k for fleet audit"';
        }

        return $examples;
    }

    public function keywordScore(string $prompt): int
    {
        $lower = strtolower(trim($prompt));

        // Conversational questions ("where can I...", "how do I...", "how much...", "did X pay...") belong to WorkspaceAssistant, not document creation
        if (preg_match('/^(where|how|what|why|who|when|which|can i|can you|did |does |please where|please how|show me|tell me|check |find |help me find|talk to|connect me)/i', $lower)) {
            return 0;
        }

        if (preg_match('/\b(who owes|top debtors|due this week|due soon|vat summary|wht summary)\b/i', $lower)
            || preg_match('/\b(list|show|view|recent|latest|my)\s+(recent\s+|latest\s+)?invoices\b/i', $lower)
            || preg_match('/\b(INV|QT|PF)-\d{4}-\d+\b/i', $prompt)) {
            return 0;
        }

        $score = 0;
        if (preg_match('/\b(invoice|quote|quotation|proforma|pro-forma|bill|charge)\b/', $lower)) {
            $score += 35;
        }

        foreach (['vat', 'wht', 'naira', 'kobo', 'due in', 'bags', 'cartons', 'hours', 'retainer', '₦'] as $kw) {
            if (str_contains($lower, $kw)) {
                $score += 20;
            }
        }

        // Price pattern like "at 9,500", "450k", "1.2m" paired with billing action
        if ($score > 0 && preg_match('/\b\d[\d,]*(\.\d+)?\s*(k|m|naira|ngn)?\b/i', $lower)) {
            $score += 20;
        }

        return min(100, $score);
    }

    public function handleCommand(string $command, CopilotContext $ctx): ?CopilotReply
    {
        return match ($command) {
            'pending', 'unpaid' => $this->handlePending($ctx),
            'overdue' => $this->handleOverdue($ctx),
            'paid', 'collected' => $this->handlePaid($ctx),
            'quotes', 'quote', 'proforma', 'proformas' => $this->handleQuotes($ctx),
            default => null,
        };
    }

    public function handleAction(string $actionId, CopilotContext $ctx): ?CopilotReply
    {
        if (str_starts_with($actionId, 'copilot:confirm_send:') || str_starts_with($actionId, 'copilot:save_draft:')) {
            return $this->handleConfirmOrSave($actionId, $ctx);
        }

        if (str_starts_with($actionId, 'copilot:select_customer:')) {
            return $this->handleSelectCustomerAction($actionId, $ctx);
        }

        if (str_starts_with($actionId, 'copilot:nudge:')) {
            $invUuid = substr($actionId, strlen('copilot:nudge:'));

            return $this->performNudge($ctx, $invUuid);
        }

        if (str_starts_with($actionId, 'copilot:convert:')) {
            $quoteUuid = substr($actionId, strlen('copilot:convert:'));

            return $this->performConvertQuote($ctx, $quoteUuid);
        }

        return null;
    }

    public function handleContinuation(string $text, CopilotContext $ctx): ?CopilotReply
    {
        if ($ctx->sessionState === CopilotContext::STATE_AWAITING_CUSTOMER_SELECTION) {
            return $this->handleTypedCustomerSelection($ctx, $text);
        }

        if ($ctx->sessionState === CopilotContext::STATE_AWAITING_MISSING_FIELDS) {
            return $this->handleMissingFieldsReply($ctx, $text);
        }

        if ($ctx->sessionState === CopilotContext::STATE_AWAITING_CONFIRMATION) {
            return $this->handleConfirmationEdit($ctx, $text);
        }

        return null;
    }

    private function handleConfirmationEdit(CopilotContext $ctx, string $text): ?CopilotReply
    {
        $lower = strtolower(trim($text));
        if (! preg_match('/\b(change|set|make|update|remove|add|due|vat|wht|qty|quantity|price|amount|note|notes)\b/i', $lower)) {
            return null;
        }

        $context = $ctx->contextJson;
        $draft = is_array($context['draft'] ?? null) ? $context['draft'] : [];
        $items = is_array($draft['items'] ?? null) ? $draft['items'] : [];
        $edited = false;

        if (preg_match('/\b(remove|no|zero|0%?)\s+vat\b/i', $lower) || preg_match('/\bvat\s*(?:to|=|:)?\s*0%?\b/i', $lower)) {
            $draft['vat_rate'] = 0.0;
            $edited = true;
        } elseif (preg_match('/\bvat\s*(?:to|=|:)?\s*(\d+(?:\.\d+)?)%?\b/i', $lower, $m)) {
            $draft['vat_rate'] = (float) $m[1];
            $edited = true;
        }

        if (preg_match('/\bdue\s+(?:in\s+)?(\d+)\s+days?\b/i', $lower, $m)) {
            $draft['due_date'] = now()->addDays((int) $m[1])->toDateString();
            $edited = true;
        }

        if ($items !== []) {
            if (preg_match('/\b(?:qty|quantity)\s*(?:to|=|:)?\s*(\d+(?:\.\d+)?)\b/i', $lower, $m)) {
                $items[0]['quantity'] = (float) $m[1];
                $edited = true;
            }

            if (preg_match('/\b(?:price|amount|rate)\s*(?:to|=|:)?\s*(?:₦|ngn)?\s*([\d,]+(?:\.\d+)?)\s*(k|m)?\b/i', $lower, $m)) {
                $num = (float) str_replace(',', '', $m[1]);
                $suffix = strtolower($m[2] ?? '');
                if ($suffix === 'k') {
                    $num *= 1000;
                } elseif ($suffix === 'm') {
                    $num *= 1000000;
                }
                if ($num > 0) {
                    $items[0]['unit_price_kobo'] = (int) round($num * 100);
                    $edited = true;
                }
            }
            $draft['items'] = $items;
        }

        if (preg_match('/\bnote\s*:\s*(.+)$/i', $text, $m)) {
            $draft['notes'] = trim($m[1]);
            $edited = true;
        }

        if (! $edited) {
            return null;
        }

        $context['draft'] = $draft;

        return $this->evaluateDraftCompletenessAndReply($ctx, $context);
    }

    public function handlePrompt(string $prompt, CopilotContext $ctx): ?CopilotReply
    {
        $inferredType = $this->inferDocumentTypeFromPrompt($prompt);
        $isQuoteIntent = $inferredType !== Invoice::DOC_INVOICE;
        $neededCreate = $isQuoteIntent ? 'quotes.create' : 'invoices.create';

        if (! $ctx->hasPermission($neededCreate)) {
            return new CopilotReply("You don't have `{$neededCreate}` permission in {$ctx->business->name}.");
        }

        if (! $isQuoteIntent && ! $this->entitlements->canCreateInvoice($ctx->business)) {
            $planName = (string) ($this->entitlements->planFor($ctx->business)['name'] ?? 'Starter');

            return new CopilotReply("Monthly invoice limit reached on your {$planName} plan. Upgrade in Billing to create more invoices.");
        }

        $aiResult = $this->aiDraft->draftFromPrompt($ctx->business, $prompt, $inferredType, $ctx->user->timezone);
        $draft = is_array($aiResult['draft'] ?? null) ? $aiResult['draft'] : [];
        $docType = (string) ($draft['document_type'] ?? $inferredType);

        if ($docType !== Invoice::DOC_INVOICE && ! $ctx->hasPermission('quotes.create')) {
            return new CopilotReply("You don't have `quotes.create` permission.");
        }

        $ambiguousMatches = $this->findAmbiguousCustomerMatches($ctx->business->id, $draft, $prompt);
        $context = [
            'source_prompt' => $prompt,
            'source_type' => $ctx->sourceType,
            'draft' => $draft,
            'warnings' => $aiResult['warnings'] ?? [],
        ];

        if ($ambiguousMatches->count() >= 2) {
            $context['candidate_customers'] = $ambiguousMatches->values()->map(fn (Customer $c, int $idx) => [
                'index' => (string) ($idx + 1),
                'uuid' => $c->uuid,
                'name' => $c->name,
                'company_name' => $c->company_name,
                'email' => $c->email,
            ])->all();

            return $this->promptCustomerSelection($ctx, $context);
        }

        return $this->evaluateDraftCompletenessAndReply($ctx, $context);
    }

    private function handleConfirmOrSave(string $actionId, CopilotContext $ctx): CopilotReply
    {
        $confirmSend = str_starts_with($actionId, 'copilot:confirm_send:');
        $targetSid = substr($actionId, strlen($confirmSend ? 'copilot:confirm_send:' : 'copilot:save_draft:'));

        if ($targetSid !== $ctx->sessionUuid || $ctx->sessionState !== CopilotContext::STATE_AWAITING_CONFIRMATION) {
            return new CopilotReply('That draft confirmation has expired or was already completed. Send a new prompt to draft again.');
        }

        $outcome = $this->createDocument->execute(
            $ctx->sessionUuid,
            $ctx->contextJson,
            $ctx->business,
            $ctx->user,
            $confirmSend,
            $ctx->ipAddress,
        );

        $nextState = $outcome['success'] ? CopilotContext::STATE_IDLE : CopilotContext::STATE_AWAITING_CONFIRMATION;
        $nextContext = $outcome['success'] ? [] : $ctx->contextJson;
        $buttons = (! $outcome['success'] && $ctx->sessionState === CopilotContext::STATE_AWAITING_CONFIRMATION)
            ? [['id' => "copilot:cancel:{$ctx->sessionUuid}", 'title' => 'Cancel Draft']]
            : [];

        return new CopilotReply(
            text: $outcome['message'],
            state: $nextState,
            intent: $outcome['success'] ? null : $ctx->sessionIntent,
            context: $nextContext,
            buttons: $buttons,
            structuredPayload: array_filter([
                'document_uuid' => $outcome['document']?->uuid,
                'document_number' => $outcome['document']?->invoice_number,
                'document_type' => $outcome['document']?->document_type,
                'status' => $outcome['document']?->status,
                'approval_required' => $outcome['approval_required'],
                'public_url' => $outcome['public_url'],
                'app_url' => $outcome['app_url'],
            ], fn ($v) => $v !== null),
            persistActiveSkill: ! $outcome['success'],
        );
    }

    private function handleSelectCustomerAction(string $actionId, CopilotContext $ctx): CopilotReply
    {
        $rest = substr($actionId, strlen('copilot:select_customer:'));
        [$targetSid, $customerChoice] = array_pad(explode(':', $rest, 2), 2, '');

        if (
            $targetSid !== $ctx->sessionUuid
            || ! in_array($ctx->sessionState, [
                CopilotContext::STATE_AWAITING_CUSTOMER_SELECTION,
                CopilotContext::STATE_AWAITING_MISSING_FIELDS,
            ], true)
        ) {
            return new CopilotReply('That customer selection prompt has expired. Please send your request again.');
        }

        if ($customerChoice === 'new') {
            return $this->promptNewCustomerContact($ctx, $ctx->contextJson);
        }

        $customer = Customer::where('business_id', $ctx->business->id)
            ->where('uuid', $customerChoice)
            ->first();

        if (! $customer) {
            return new CopilotReply(
                text: 'Selected customer could not be found. Pick a customer from the list or type "cancel".',
                state: CopilotContext::STATE_AWAITING_CUSTOMER_SELECTION,
                intent: $ctx->sessionIntent,
                context: $ctx->contextJson,
                persistActiveSkill: true,
            );
        }

        $context = $ctx->contextJson;
        $context['draft']['customer_id'] = $customer->uuid;
        $context['draft']['matched_customer'] = [
            'id' => $customer->uuid,
            'uuid' => $customer->uuid,
            'name' => $customer->name,
            'company_name' => $customer->company_name,
        ];

        return $this->evaluateDraftCompletenessAndReply($ctx, $context);
    }

    private function handlePending(CopilotContext $ctx): CopilotReply
    {
        if (! $ctx->hasPermission('invoices.view')) {
            return new CopilotReply("You don't have `invoices.view` permission in {$ctx->business->name}.");
        }

        $open = Invoice::where('business_id', $ctx->business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE])
            ->whereRaw('(net_payable_kobo - paid_kobo) > 0')
            ->with('customer:id,name,company_name')
            ->orderBy('due_date')
            ->limit(5)
            ->get();

        if ($open->isEmpty()) {
            return new CopilotReply("No pending unpaid invoices in {$ctx->business->name}. Everything is settled!");
        }

        $totalKobo = (int) Invoice::where('business_id', $ctx->business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE])
            ->selectRaw('COALESCE(SUM(net_payable_kobo - paid_kobo), 0) as total_due')
            ->value('total_due');

        $lines = ["*Pending Invoices ({$ctx->business->name})* — Total Due: ".Money::formatNaira($totalKobo)."\n"];
        $listItems = [];
        $cards = [];

        foreach ($open as $inv) {
            $cust = $inv->customer?->company_name ?: ($inv->customer?->name ?? 'Customer');
            $due = Money::formatNaira((int) $inv->balance_kobo);
            $dueDate = $inv->due_date?->format('M j') ?? '—';
            $lines[] = "• *{$inv->invoice_number}* · {$cust} — {$due} (Due {$dueDate})";
            $listItems[] = [
                'id' => "copilot:nudge:{$inv->uuid}",
                'title' => Str::limit("Nudge {$inv->invoice_number}", 24, ''),
                'description' => Str::limit("{$cust} · {$due}", 72, ''),
            ];
            $cards[] = [
                'uuid' => $inv->uuid,
                'invoice_number' => $inv->invoice_number,
                'customer' => $cust,
                'amount_kobo' => (int) $inv->balance_kobo,
                'amount_formatted' => $due,
                'due_date' => $inv->due_date?->toDateString(),
                'status' => $inv->status,
                'action_id' => "copilot:nudge:{$inv->uuid}",
                'action_label' => 'Nudge Client',
            ];
        }

        $buttons = count($open) === 1 || $ctx->channel === CopilotContext::CHANNEL_WEB
            ? [['id' => "copilot:nudge:{$open->first()->uuid}", 'title' => 'Nudge Top Client']]
            : [];

        return new CopilotReply(
            text: implode("\n", $lines),
            header: 'Pending Receivables',
            buttons: $buttons,
            listTitle: 'Send Reminder',
            listItems: count($listItems) > 1 ? $listItems : [],
            structuredPayload: [
                'kind' => 'invoice_list',
                'total_due_formatted' => Money::formatNaira($totalKobo),
                'items' => $cards,
            ],
        );
    }

    private function handleOverdue(CopilotContext $ctx): CopilotReply
    {
        if (! $ctx->hasPermission('invoices.view')) {
            return new CopilotReply("You don't have `invoices.view` permission in {$ctx->business->name}.");
        }

        $today = now()->toDateString();
        $overdue = Invoice::where('business_id', $ctx->business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereRaw('(net_payable_kobo - paid_kobo) > 0')
            ->where(function ($q) use ($today): void {
                $q->where('status', Invoice::STATUS_OVERDUE)
                    ->orWhere(function ($sub) use ($today): void {
                        $sub->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL])
                            ->whereDate('due_date', '<', $today);
                    });
            })
            ->with('customer:id,name,company_name')
            ->orderBy('due_date')
            ->limit(5)
            ->get();

        if ($overdue->isEmpty()) {
            return new CopilotReply("Great news — zero overdue invoices in {$ctx->business->name} right now!");
        }

        $lines = ["*Overdue Invoices ({$ctx->business->name})*\n"];
        $listItems = [];
        $cards = [];

        foreach ($overdue as $inv) {
            $cust = $inv->customer?->company_name ?: ($inv->customer?->name ?? 'Customer');
            $due = Money::formatNaira((int) $inv->balance_kobo);
            $daysOver = $inv->due_date ? max(1, (int) $inv->due_date->diffInDays(now())) : 0;
            $lines[] = "• *{$inv->invoice_number}* · {$cust} — {$due} ({$daysOver}d overdue)";
            $listItems[] = [
                'id' => "copilot:nudge:{$inv->uuid}",
                'title' => Str::limit("Nudge {$inv->invoice_number}", 24, ''),
                'description' => Str::limit("{$cust} · {$due} ({$daysOver}d overdue)", 72, ''),
            ];
            $cards[] = [
                'uuid' => $inv->uuid,
                'invoice_number' => $inv->invoice_number,
                'customer' => $cust,
                'amount_formatted' => $due,
                'days_overdue' => $daysOver,
                'action_id' => "copilot:nudge:{$inv->uuid}",
                'action_label' => 'Nudge Client',
            ];
        }

        return new CopilotReply(
            text: implode("\n", $lines),
            header: 'Overdue Collections',
            buttons: $overdue->count() === 1 ? [['id' => "copilot:nudge:{$overdue->first()->uuid}", 'title' => 'Nudge Client']] : [],
            listTitle: 'Nudge Client',
            listItems: $overdue->count() > 1 ? $listItems : [],
            structuredPayload: ['kind' => 'overdue_list', 'items' => $cards],
        );
    }

    private function handlePaid(CopilotContext $ctx): CopilotReply
    {
        if (! $ctx->hasPermission('invoices.view')) {
            return new CopilotReply("You don't have `invoices.view` permission in {$ctx->business->name}.");
        }

        $since = now()->subDays(7)->startOfDay();
        $paid = Invoice::where('business_id', $ctx->business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->where('status', Invoice::STATUS_PAID)
            ->where('paid_at', '>=', $since)
            ->with('customer:id,name,company_name')
            ->latest('paid_at')
            ->limit(5)
            ->get();

        $totalWeekKobo = (int) Invoice::where('business_id', $ctx->business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->where('status', Invoice::STATUS_PAID)
            ->where('paid_at', '>=', $since)
            ->sum('paid_kobo');

        if ($paid->isEmpty()) {
            return new CopilotReply("No invoices marked paid in the last 7 days for {$ctx->business->name}.");
        }

        $lines = ["*Paid This Week ({$ctx->business->name})* — Total Collected: ".Money::formatNaira($totalWeekKobo)."\n"];
        foreach ($paid as $inv) {
            $cust = $inv->customer?->company_name ?: ($inv->customer?->name ?? 'Customer');
            $amt = Money::formatNaira((int) $inv->paid_kobo);
            $when = $inv->paid_at?->format('M j') ?? '—';
            $lines[] = "• *{$inv->invoice_number}* · {$cust} — {$amt} ({$when})";
        }

        return new CopilotReply(text: implode("\n", $lines), header: 'Recent Collections');
    }

    private function handleQuotes(CopilotContext $ctx): CopilotReply
    {
        if (! $ctx->hasPermission('quotes.view')) {
            return new CopilotReply("You don't have `quotes.view` permission in {$ctx->business->name}.");
        }

        $quotes = Invoice::where('business_id', $ctx->business->id)
            ->whereIn('document_type', [Invoice::DOC_QUOTATION, Invoice::DOC_PROFORMA])
            ->whereNull('converted_invoice_id')
            ->where('status', '!=', Invoice::STATUS_VOID)
            ->where('approval_status', '!=', Invoice::APPROVAL_REJECTED)
            ->with('customer:id,name,company_name')
            ->latest('id')
            ->limit(5)
            ->get();

        if ($quotes->isEmpty()) {
            return new CopilotReply("No open quotes or proformas awaiting conversion in {$ctx->business->name}.");
        }

        $lines = ["*Open Quotes & Proformas ({$ctx->business->name})*\n"];
        $listItems = [];
        $cards = [];

        foreach ($quotes as $q) {
            $cust = $q->customer?->company_name ?: ($q->customer?->name ?? 'Customer');
            $amt = Money::formatNaira((int) $q->net_payable_kobo);
            $lines[] = "• *{$q->invoice_number}* ({$q->document_type}) · {$cust} — {$amt}";
            $listItems[] = [
                'id' => "copilot:convert:{$q->uuid}",
                'title' => Str::limit("Convert {$q->invoice_number}", 24, ''),
                'description' => Str::limit("{$cust} · {$amt}", 72, ''),
            ];
            $cards[] = [
                'uuid' => $q->uuid,
                'invoice_number' => $q->invoice_number,
                'customer' => $cust,
                'amount_formatted' => $amt,
                'document_type' => $q->document_type,
                'action_id' => "copilot:convert:{$q->uuid}",
                'action_label' => 'Convert to Invoice',
            ];
        }

        return new CopilotReply(
            text: implode("\n", $lines),
            header: 'Open Quotes & Proformas',
            buttons: $quotes->count() === 1 ? [['id' => "copilot:convert:{$quotes->first()->uuid}", 'title' => 'Convert to Invoice']] : [],
            listTitle: 'Convert to Invoice',
            listItems: $quotes->count() > 1 ? $listItems : [],
            structuredPayload: ['kind' => 'quote_list', 'items' => $cards],
        );
    }

    private function performNudge(CopilotContext $ctx, string $invoiceUuid): CopilotReply
    {
        if (! $ctx->hasPermission('templates.send') && ! $ctx->hasPermission('invoices.send')) {
            return new CopilotReply("You don't have permission to send payment reminders.");
        }

        $invoice = Invoice::where('business_id', $ctx->business->id)
            ->where('uuid', $invoiceUuid)
            ->with('customer')
            ->first();

        if (! $invoice) {
            return new CopilotReply('Invoice not found in this workspace.');
        }

        if ($invoice->balance_kobo <= 0 || $invoice->status === Invoice::STATUS_PAID || $invoice->status === Invoice::STATUS_VOID) {
            return new CopilotReply("Invoice {$invoice->invoice_number} has no open balance to nudge.");
        }

        $outcome = $this->chasers->queueManualNudge($ctx->business, $invoice);
        if (! ($outcome['queued'] ?? false)) {
            return new CopilotReply((string) ($outcome['message'] ?? "Unable to queue reminder for {$invoice->invoice_number}."));
        }

        $chLabel = strtoupper((string) ($outcome['channel'] ?? 'whatsapp'));
        $custName = (string) ($outcome['customer_name'] ?? 'Client');

        return new CopilotReply("Reminder queued via {$chLabel} for *{$invoice->invoice_number}* ({$custName}).");
    }

    private function performConvertQuote(CopilotContext $ctx, string $quoteUuid): CopilotReply
    {
        if (! $ctx->hasPermission('quotes.send')) {
            return new CopilotReply("You don't have `quotes.send` permission to convert quotes.");
        }

        $quote = Invoice::where('business_id', $ctx->business->id)
            ->where('uuid', $quoteUuid)
            ->with('customer')
            ->first();

        if (! $quote) {
            return new CopilotReply('Quote/proforma not found.');
        }

        $result = $this->convertQuote->execute($ctx->business, $quote, $ctx->user, ['mark_sent' => true], $ctx->ipAddress);
        if ($result instanceof JsonResponse) {
            $decoded = $result->getData(true);

            return new CopilotReply((string) ($decoded['message'] ?? 'Unable to convert quote to invoice.'));
        }

        /** @var Invoice $invoice */
        $invoice = $result['invoice'];
        $frontendBase = SecurityHelpers::resolveTrustedFrontendUrl();
        $link = "{$frontendBase}/i/{$invoice->public_token}";
        $amt = Money::formatNaira((int) $invoice->net_payable_kobo);

        return new CopilotReply(
            text: "Converted {$quote->invoice_number} to Invoice *{$invoice->invoice_number}* ({$amt}).\nPayment Link: {$link}",
            structuredPayload: [
                'document_uuid' => $invoice->uuid,
                'document_number' => $invoice->invoice_number,
                'public_url' => $link,
                'app_url' => "/org/{$ctx->business->uuid}/invoices/{$invoice->uuid}",
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function evaluateDraftCompletenessAndReply(CopilotContext $ctx, array $context): CopilotReply
    {
        $draft = is_array($context['draft'] ?? null) ? $context['draft'] : [];
        $hasCustomer = ! empty($draft['customer_id']) || (! empty($context['new_customer']['name']) && ! empty($context['new_customer']['phone']));

        if (! $hasCustomer) {
            return $this->promptNewCustomerContact($ctx, $context);
        }

        $items = is_array($draft['items'] ?? null) ? $draft['items'] : [];
        $hasValidItem = collect($items)->contains(fn ($it) => is_array($it) && ! empty($it['description']) && (int) ($it['unit_price_kobo'] ?? 0) > 0);

        if (! $hasValidItem) {
            $context['missing_field'] = 'items';
            $customerDisplay = (string) ($draft['matched_customer']['company_name']
                ?? $draft['matched_customer']['name']
                ?? $context['new_customer']['name']
                ?? $draft['suggested_customer_name']
                ?? 'this client');

            $fallbackPrompt = $items === []
                ? 'What items/services and amounts should I include? (e.g. `10 consulting hours at 25000`)'
                : 'Some items are missing a unit price. Please reply with the price per item (e.g. `9500 per bag`).';

            $itemPrompt = $this->phraser->phraseStep(
                $ctx,
                $items === []
                    ? "Ask the user what items, quantities, and unit prices to put on the invoice for {$customerDisplay}."
                    : "Ask the user for the missing unit price for the invoice items for {$customerDisplay}.",
                [
                    'customer' => $customerDisplay,
                    'existing_items_count' => count($items),
                    'example' => '10 consulting hours at 25000',
                ],
                $fallbackPrompt,
            );

            return new CopilotReply(
                text: $itemPrompt,
                state: CopilotContext::STATE_AWAITING_MISSING_FIELDS,
                intent: 'missing_items',
                context: $context,
                buttons: [['id' => "copilot:cancel:{$ctx->sessionUuid}", 'title' => 'Cancel']],
                persistActiveSkill: true,
            );
        }

        return $this->renderConfirmationPreview($ctx, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function promptNewCustomerContact(CopilotContext $ctx, array $context): CopilotReply
    {
        $suggested = trim((string) ($context['draft']['suggested_customer_name'] ?? ''));

        if (! $ctx->hasPermission('customers.create')) {
            return new CopilotReply(
                ($suggested !== '' ? "Customer \"{$suggested}\" was not found" : 'Customer not matched')
                    .' and you do not have `customers.create` permission. Please retry using an existing customer name.',
            );
        }

        if (! $this->entitlements->canCreateCustomer($ctx->business)) {
            $planName = (string) ($this->entitlements->planFor($ctx->business)['name'] ?? 'Starter');

            return new CopilotReply("Your {$planName} plan has reached its monthly customer limit. Upgrade or pick an existing customer.");
        }

        $context['missing_field'] = 'customer_contact';
        if ($suggested === '') {
            $recentCustomers = Customer::where('business_id', $ctx->business->id)
                ->latest('id')
                ->limit(5)
                ->get(['uuid', 'name', 'company_name', 'email']);

            $listItems = $recentCustomers->map(fn (Customer $c) => [
                'id' => "copilot:select_customer:{$ctx->sessionUuid}:{$c->uuid}",
                'title' => Str::limit($c->company_name ?: $c->name, 24, ''),
                'description' => Str::limit((string) ($c->email ?? 'Select customer'), 72, ''),
            ])->all();

            $promptText = $this->phraser->phraseStep(
                $ctx,
                'Ask who this invoice is for: they can pick a recent customer, type an existing name, or send a new customer name and phone number.',
                [
                    'business' => $ctx->business->name,
                    'has_recent_customers' => $listItems !== [],
                    'example' => 'Acme Ltd +2348031234567',
                ],
                "Sure — who is this invoice for? Pick a customer below, type an existing name, or send a new client's name and phone (e.g. `Acme Ltd +2348031234567`).",
            );

            return new CopilotReply(
                text: $promptText,
                state: CopilotContext::STATE_AWAITING_MISSING_FIELDS,
                intent: 'missing_customer_contact',
                context: $context,
                header: 'Step 1 · Choose Customer',
                buttons: [['id' => "copilot:cancel:{$ctx->sessionUuid}", 'title' => 'Cancel']],
                listTitle: $listItems !== [] ? 'Recent Customers' : null,
                listItems: $listItems,
                persistActiveSkill: true,
            );
        }

        $notFoundText = $this->phraser->phraseStep(
            $ctx,
            "Tell the user you didn't find '{$suggested}' in {$ctx->business->name} yet, and ask for their phone number (and optional email) to add them — or an existing customer name.",
            [
                'customer_name' => $suggested,
                'business' => $ctx->business->name,
                'example' => '+2348031234567 billing@client.ng',
            ],
            "I didn't find \"{$suggested}\" in {$ctx->business->name}. Reply with their phone number (and optional email) to add them — e.g. `+2348031234567 billing@client.ng` — or type an existing customer name.",
        );

        return new CopilotReply(
            text: $notFoundText,
            state: CopilotContext::STATE_AWAITING_MISSING_FIELDS,
            intent: 'missing_customer_contact',
            context: $context,
            buttons: [['id' => "copilot:cancel:{$ctx->sessionUuid}", 'title' => 'Cancel']],
            persistActiveSkill: true,
        );
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function promptCustomerSelection(CopilotContext $ctx, array $context): CopilotReply
    {
        $candidates = $context['candidate_customers'] ?? [];
        $lines = ["Multiple customers matched your request in *{$ctx->business->name}*. Which one should I use?\n"];
        $listItems = [];

        foreach ($candidates as $cand) {
            $title = $cand['company_name'] ?: $cand['name'];
            $lines[] = "{$cand['index']}. {$title}".(! empty($cand['email']) ? " ({$cand['email']})" : '');
            $listItems[] = [
                'id' => "copilot:select_customer:{$ctx->sessionUuid}:{$cand['uuid']}",
                'title' => Str::limit($title, 24, ''),
                'description' => Str::limit((string) ($cand['email'] ?? 'Select customer'), 72, ''),
            ];
        }

        $listItems[] = [
            'id' => "copilot:select_customer:{$ctx->sessionUuid}:new",
            'title' => 'Create New Customer',
            'description' => 'Add a new customer profile',
        ];

        return new CopilotReply(
            text: implode("\n", $lines),
            state: CopilotContext::STATE_AWAITING_CUSTOMER_SELECTION,
            intent: 'select_customer',
            context: $context,
            header: 'Pick Customer',
            listTitle: 'Choose Customer',
            listItems: array_slice($listItems, 0, 10),
            persistActiveSkill: true,
        );
    }

    private function handleTypedCustomerSelection(CopilotContext $ctx, string $text): CopilotReply
    {
        $context = $ctx->contextJson;
        $candidates = $context['candidate_customers'] ?? [];
        $clean = strtolower(trim($text));

        if ($clean === 'new' || str_contains($clean, 'create new')) {
            return $this->promptNewCustomerContact($ctx, $context);
        }

        foreach ($candidates as $cand) {
            $nameLower = strtolower((string) ($cand['name'] ?? ''));
            $companyLower = strtolower((string) ($cand['company_name'] ?? ''));
            if (
                $clean === (string) ($cand['index'] ?? '')
                || ($nameLower !== '' && str_contains($nameLower, $clean))
                || ($companyLower !== '' && str_contains($companyLower, $clean))
            ) {
                $context['draft']['customer_id'] = $cand['uuid'];
                $context['draft']['matched_customer'] = $cand;

                return $this->evaluateDraftCompletenessAndReply($ctx, $context);
            }
        }

        return new CopilotReply(
            text: 'Please choose a customer from the list above, reply with their number (1, 2...), or type `cancel`.',
            state: CopilotContext::STATE_AWAITING_CUSTOMER_SELECTION,
            intent: $ctx->sessionIntent,
            context: $context,
            persistActiveSkill: true,
        );
    }

    private function handleMissingFieldsReply(CopilotContext $ctx, string $text): CopilotReply
    {
        $context = $ctx->contextJson;
        $missing = (string) ($context['missing_field'] ?? '');

        if ($missing === 'customer_contact') {
            preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $text, $emailMatch);
            $email = $emailMatch[0] ?? null;

            $phoneCandidate = trim(str_replace($email ?? '', '', $text));
            $e164 = PhoneNormalizer::toE164($phoneCandidate);

            if ($e164 === '') {
                $found = Customer::where('business_id', $ctx->business->id)
                    ->where(function ($q) use ($text): void {
                        $escaped = SecurityHelpers::escapeLike(trim($text));
                        $q->where('name', 'like', "%{$escaped}%")
                            ->orWhere('company_name', 'like', "%{$escaped}%");
                    })
                    ->first();

                if ($found) {
                    $context['draft']['customer_id'] = $found->uuid;
                    $context['draft']['matched_customer'] = [
                        'id' => $found->uuid,
                        'uuid' => $found->uuid,
                        'name' => $found->name,
                        'company_name' => $found->company_name,
                    ];

                    return $this->evaluateDraftCompletenessAndReply($ctx, $context);
                }

                // Flexible slot-filling: extract a customer name or items from natural phrasing (e.g. "lets make it for Adam Munzert")
                $parsed = $this->aiDraft->draftFromPrompt(
                    $ctx->business,
                    $text,
                    $context['draft']['document_type'] ?? null,
                    $ctx->user->timezone,
                );
                $parsedDraft = is_array($parsed['draft'] ?? null) ? $parsed['draft'] : [];
                if (! empty($parsedDraft['items']) && empty($context['draft']['items'])) {
                    $context['draft']['items'] = $parsedDraft['items'];
                }
                if (! empty($parsedDraft['customer_id'])) {
                    $context['draft']['customer_id'] = $parsedDraft['customer_id'];
                    $context['draft']['matched_customer'] = $parsedDraft['matched_customer'] ?? null;

                    return $this->evaluateDraftCompletenessAndReply($ctx, $context);
                }

                $extractedName = trim((string) ($parsedDraft['suggested_customer_name'] ?? ''));
                if ($extractedName === '' && preg_match('/\b(?:for|to|client|customer|bill|invoice)\s+([A-Z][a-zA-Z0-9&\.\'\- ]{1,60})$/i', trim($text), $nm)) {
                    $extractedName = trim($nm[1]);
                }

                if ($extractedName !== '' && ! preg_match('/\b(ask|question|make an invoice|help|create)\b/i', $extractedName)) {
                    $context['draft']['suggested_customer_name'] = $extractedName;
                    $context['source_prompt'] = trim(((string) ($context['source_prompt'] ?? '')).' '.$text);

                    return $this->promptNewCustomerContact($ctx, $context);
                }

                if (trim((string) ($context['draft']['suggested_customer_name'] ?? '')) === '') {
                    return $this->promptNewCustomerContact($ctx, $context);
                }

                return new CopilotReply(
                    text: $this->phraser->phraseStep(
                        $ctx,
                        "Ask for a valid phone number with country code (e.g. +2348031234567) and optional email for {$context['draft']['suggested_customer_name']}, or remind them they can say cancel.",
                        ['customer_name' => $context['draft']['suggested_customer_name'], 'user_message' => $text],
                        'Please send a valid phone number with country code (e.g. `+2348031234567`) and optional email, or reply `cancel`.',
                    ),
                    state: CopilotContext::STATE_AWAITING_MISSING_FIELDS,
                    intent: 'missing_customer_contact',
                    context: $context,
                    buttons: [['id' => "copilot:cancel:{$ctx->sessionUuid}", 'title' => 'Cancel']],
                    persistActiveSkill: true,
                );
            }

            $suggested = trim((string) ($context['draft']['suggested_customer_name'] ?? ''));
            if ($suggested === '') {
                $nameOnly = trim(preg_replace('/(\+?\d[\d\s\-()]{6,}|[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,})/i', '', $text) ?? '');
                $suggested = $nameOnly !== '' ? $nameOnly : 'New Client';
            }
            $context['new_customer'] = [
                'name' => $suggested !== '' ? $suggested : 'New Client',
                'phone' => $e164,
                'email' => $email,
            ];

            return $this->evaluateDraftCompletenessAndReply($ctx, $context);
        }

        $combinedPrompt = trim(((string) ($context['source_prompt'] ?? '')).' '.$text);
        $aiResult = $this->aiDraft->draftFromPrompt(
            $ctx->business,
            $combinedPrompt,
            $context['draft']['document_type'] ?? null,
            $ctx->user->timezone,
        );

        $newDraft = is_array($aiResult['draft'] ?? null) ? $aiResult['draft'] : [];
        if (empty($newDraft['customer_id']) && ! empty($context['draft']['customer_id'])) {
            $newDraft['customer_id'] = $context['draft']['customer_id'];
            $newDraft['matched_customer'] = $context['draft']['matched_customer'] ?? null;
        }

        $context['source_prompt'] = $combinedPrompt;
        $context['draft'] = $newDraft;

        return $this->evaluateDraftCompletenessAndReply($ctx, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function renderConfirmationPreview(CopilotContext $ctx, array $context): CopilotReply
    {
        $draft = $context['draft'];
        $docType = (string) ($draft['document_type'] ?? Invoice::DOC_INVOICE);
        $docLabel = match ($docType) {
            Invoice::DOC_PROFORMA => 'Proforma Invoice',
            Invoice::DOC_QUOTATION => 'Quotation',
            default => 'Invoice',
        };

        $customerName = $draft['matched_customer']['company_name']
            ?? $draft['matched_customer']['name']
            ?? $context['new_customer']['name']
            ?? $draft['suggested_customer_name']
            ?? 'Customer';

        $vatRate = (float) ($draft['vat_rate'] ?? 0);
        $whtRate = (float) ($draft['wht_rate'] ?? 0);
        $subtotalKobo = 0;
        $taxableKobo = 0;
        $itemLines = [];
        $structuredLines = [];

        foreach ($draft['items'] as $item) {
            $qty = (float) ($item['quantity'] ?? 1);
            $unit = (int) ($item['unit_price_kobo'] ?? 0);
            $disc = (int) ($item['discount_kobo'] ?? 0);
            $lineNet = max(0, Money::multiplyDecimalHalfUp($unit, $qty) - $disc);
            $subtotalKobo += $lineNet;
            if (($item['tax_treatment'] ?? 'taxable') === 'taxable') {
                $taxableKobo += $lineNet;
            }
            $itemLines[] = "• {$item['description']} ({$qty} × ".Money::formatNaira($unit).') = '.Money::formatNaira($lineNet);
            $structuredLines[] = [
                'description' => (string) $item['description'],
                'quantity' => $qty,
                'unit_formatted' => Money::formatNaira($unit),
                'total_formatted' => Money::formatNaira($lineNet),
            ];
        }

        $vatKobo = $vatRate > 0 ? Money::percentOf($taxableKobo, $vatRate) : 0;
        $whtKobo = $whtRate > 0 ? Money::percentOf($subtotalKobo, $whtRate) : 0;
        $netPayableKobo = max(0, $subtotalKobo + $vatKobo - $whtKobo);

        $dueText = Carbon::parse((string) $draft['due_date'])->format('M j, Y');
        $summary = "*Draft {$docLabel} Preview ({$ctx->business->name})*\n"
            ."Customer: *{$customerName}*\n"
            ."Due Date: {$dueText}\n\n"
            .implode("\n", $itemLines)."\n\n"
            .'Subtotal: '.Money::formatNaira($subtotalKobo)."\n"
            .($vatKobo > 0 ? "VAT ({$vatRate}%): ".Money::formatNaira($vatKobo)."\n" : '')
            .($whtKobo > 0 ? "WHT ({$whtRate}%): -".Money::formatNaira($whtKobo)."\n" : '')
            .'*Net Payable: '.Money::formatNaira($netPayableKobo).'*';

        return new CopilotReply(
            text: $summary,
            state: CopilotContext::STATE_AWAITING_CONFIRMATION,
            intent: "create_{$docType}",
            context: $context,
            header: "Confirm {$docLabel}",
            footer: 'Reply or tap a button within 15 minutes',
            buttons: [
                ['id' => "copilot:confirm_send:{$ctx->sessionUuid}", 'title' => 'Confirm & Send'],
                ['id' => "copilot:save_draft:{$ctx->sessionUuid}", 'title' => 'Save as Draft'],
                ['id' => "copilot:cancel:{$ctx->sessionUuid}", 'title' => 'Cancel'],
            ],
            structuredPayload: [
                'kind' => 'draft_preview',
                'document_type' => $docType,
                'doc_label' => $docLabel,
                'customer_name' => $customerName,
                'due_date' => $draft['due_date'],
                'due_date_formatted' => $dueText,
                'vat_rate' => $vatRate,
                'wht_rate' => $whtRate,
                'subtotal_kobo' => $subtotalKobo,
                'vat_kobo' => $vatKobo,
                'wht_kobo' => $whtKobo,
                'net_payable_kobo' => $netPayableKobo,
                'subtotal_formatted' => Money::formatNaira($subtotalKobo),
                'vat_formatted' => Money::formatNaira($vatKobo),
                'wht_formatted' => Money::formatNaira($whtKobo),
                'net_payable_formatted' => Money::formatNaira($netPayableKobo),
                'line_items' => $structuredLines,
                'items' => $draft['items'],
            ],
            persistActiveSkill: true,
        );
    }

    /**
     * @param  array<string, mixed>  $draft
     * @return \Illuminate\Database\Eloquent\Collection<int, Customer>
     */
    private function findAmbiguousCustomerMatches(int $businessId, array $draft, string $prompt)
    {
        $suggested = trim((string) ($draft['suggested_customer_name'] ?? ''));
        $matchedName = trim((string) ($draft['matched_customer']['company_name'] ?? $draft['matched_customer']['name'] ?? ''));

        if (! empty($draft['customer_id']) && $matchedName !== '' && stripos($prompt, $matchedName) !== false) {
            return Customer::where('id', 0)->get();
        }

        $searchTerm = $suggested;
        if ($searchTerm === '' && $matchedName !== '') {
            $firstWord = trim((string) strtok($matchedName, ' '));
            if (strlen($firstWord) >= 3 && stripos($prompt, $firstWord) !== false) {
                $searchTerm = $firstWord;
            }
        }

        if ($searchTerm === '' || strlen($searchTerm) < 2) {
            return Customer::where('id', 0)->get();
        }

        $escaped = SecurityHelpers::escapeLike($searchTerm);

        return Customer::where('business_id', $businessId)
            ->where(function ($q) use ($escaped): void {
                $q->where('name', 'like', "%{$escaped}%")
                    ->orWhere('company_name', 'like', "%{$escaped}%");
            })
            ->orderBy('name')
            ->limit(9)
            ->get();
    }

    private function inferDocumentTypeFromPrompt(string $prompt): string
    {
        $lower = strtolower($prompt);
        if (str_contains($lower, 'proforma') || str_contains($lower, 'pro-forma') || str_contains($lower, 'pro forma')) {
            return Invoice::DOC_PROFORMA;
        }
        if (preg_match('/\b(quote|quotation|estimate)\b/', $lower)) {
            return Invoice::DOC_QUOTATION;
        }

        return Invoice::DOC_INVOICE;
    }
}
