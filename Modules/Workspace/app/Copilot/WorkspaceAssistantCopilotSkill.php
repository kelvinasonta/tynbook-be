<?php

namespace Modules\Workspace\Copilot;

use Modules\Customers\Models\Customer;
use Modules\Documents\Actions\CreateSupportTicketAction;
use Modules\Documents\Data\StoreSupportTicketData;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Shared\Copilot\Contracts\CopilotSkill;
use Modules\Shared\Copilot\CopilotContext;
use Modules\Shared\Copilot\CopilotReply;
use Modules\Assistant\Services\AiComplexityClassifier;
use Modules\Assistant\Services\AiGatewayService;
use Modules\Finance\Services\LedgerIntelligenceService;
use Modules\Shared\Services\Money;
use Modules\Shared\Services\PlatformBrand;
use Modules\Workspace\Models\TeamInvitation;
use Modules\Workspace\Services\DashboardSummaryService;

class WorkspaceAssistantCopilotSkill implements CopilotSkill
{
    public function __construct(
        private readonly DashboardSummaryService $dashboardSummary,
        private readonly LedgerIntelligenceService $ledgerIntelligence,
        private readonly AiGatewayService $ai,
        private readonly CreateSupportTicketAction $createSupportTicket,
    ) {}

    public function key(): string
    {
        return 'workspace_assistant';
    }

    public function requiredModule(): ?string
    {
        return null;
    }

    public function label(): string
    {
        return 'Workspace Guide & Business Q&A';
    }

    public function intentDescription(): string
    {
        $brandName = PlatformBrand::name();

        return "Answer questions about business revenue (\"how much have I made\"), customer counts, workspace summary, \"where can I find\" or \"how do I\" navigation help across {$brandName}, general chat, and human support handoff.";
    }

    public function commands(): array
    {
        return [
            'revenue',
            'earnings',
            'sales',
            'summary',
            'overview',
            'customers',
            'clients',
            'where',
            'guide',
            'navigate',
            'support',
            'human',
            'agent',
            'insights',
            'alerts',
            'attention',
            'briefing',
        ];
    }

    public function actionPrefixes(): array
    {
        return [
            'copilot:assist:',
        ];
    }

    public function menuButtons(CopilotContext $ctx): array
    {
        return [];
    }

    public function promptExamples(CopilotContext $ctx): array
    {
        $examples = [];
        if ($ctx->isModuleEnabled('invoicing') && ($ctx->hasPermission('reports.view') || $ctx->hasPermission('invoices.view') || $ctx->hasPermission('payments.view'))) {
            $examples[] = '"How much have I made this month?"';
        }
        $examples[] = '"Where can I update my bank account settings?"';

        return $examples;
    }

    public function keywordScore(string $prompt): int
    {
        $lower = strtolower(trim($prompt));
        if (preg_match('/\b(INV|QT|PF)-\d{4}-\d+\b/i', $prompt)) {
            return 85;
        }

        $score = 0;

        if (preg_match('/^(where|how|what|why|who|when|which|can i|can you|did |does |please|help|show me|tell me|check |find |locate|list )/i', $lower)
            || preg_match('/\b(list|show|view|recent|latest|my)\s+(recent\s+|latest\s+)?invoices\b/i', $lower)) {
            $score += 45;
        }

        foreach ([
            'how much',
            'made',
            'earned',
            'revenue',
            'income',
            'cashflow',
            'collection rate',
            'who owes',
            'debtor',
            'owe me',
            'owes me',
            'did ',
            'due this week',
            'due soon',
            'vat',
            'wht',
            'tax',
            'find inv',
            'recent invoices',
            'list invoices',
            'show invoices',
            'latest invoices',
            'where can i',
            'where do i',
            'how do i',
            'how to',
            'find ',
            'locate',
            'setting',
            'bank account',
            'logo',
            'paystack',
            'flutterwave',
            'whatsapp',
            'password',
            '2fa',
            'two-factor',
            'team',
            'invite',
            'role',
            'permission',
            'upgrade',
            'plan',
            'quota',
            'vault',
            'document',
            'template',
            'support',
            'human',
            'live agent',
            'person',
            'customer count',
            'how many customer',
            'how many client',
            'needs attention',
            'briefing',
            'proactive',
            'ledger alert',
            'daily brief',
        ] as $phrase) {
            if (str_contains($lower, $phrase)) {
                $score += 30;
            }
        }

        return min(100, $score);
    }

    public function handleCommand(string $command, CopilotContext $ctx): ?CopilotReply
    {
        return match ($command) {
            'revenue', 'earnings', 'sales', 'summary', 'overview' => $this->answerRevenueAndOverview($ctx),
            'customers', 'clients' => $this->answerCustomersSummary($ctx),
            'where', 'guide', 'navigate' => $this->renderNavigationDirectory($ctx),
            'support', 'human', 'agent' => $this->renderSupportHandoff($ctx),
            'insights', 'alerts', 'attention', 'briefing' => $this->answerProactiveBriefing($ctx),
            default => null,
        };
    }

    public function handleAction(string $actionId, CopilotContext $ctx): ?CopilotReply
    {
        if ($actionId === 'copilot:assist:revenue') {
            return $this->answerRevenueAndOverview($ctx);
        }

        if ($actionId === 'copilot:assist:customers') {
            return $this->answerCustomersSummary($ctx);
        }

        if ($actionId === 'copilot:assist:navigation') {
            return $this->renderNavigationDirectory($ctx);
        }

        if ($actionId === 'copilot:assist:handoff') {
            return $this->renderSupportHandoff($ctx);
        }

        if ($actionId === 'copilot:assist:create_ticket') {
            return $this->createSupportTicketFromHistory($ctx);
        }

        if (str_starts_with($actionId, 'copilot:assist:topic:')) {
            $topicKey = substr($actionId, strlen('copilot:assist:topic:'));

            return $this->answerNavigationByKey($ctx, $topicKey);
        }

        return null;
    }

    public function handleContinuation(string $text, CopilotContext $ctx): ?CopilotReply
    {
        return $this->handlePrompt($text, $ctx);
    }

    public function handlePrompt(string $prompt, CopilotContext $ctx): ?CopilotReply
    {
        $lower = strtolower(trim($prompt));

        // 1. Explicit request for human agent / support escalation
        if (preg_match('/\b(human|live agent|real person|talk to someone|speak to support|customer care|transfer me|open ticket|contact support)\b/i', $lower)) {
            return $this->renderSupportHandoff($ctx, $prompt);
        }

        // 1b. Proactive ledger briefing / what needs attention
        if (($ctx->isModuleEnabled('invoicing') || $ctx->isModuleEnabled('payments'))
            && preg_match('/\b(what needs attention|needs attention|proactive|briefing|ledger alerts?|daily brief|action items?)\b/i', $lower)) {
            return $this->answerProactiveBriefing($ctx);
        }

        // 2. Specific Invoice Lookup (e.g. "status of INV-2026-0003" or "find INV-...")
        if ($ctx->isModuleEnabled('invoicing') && preg_match('/\b(INV|QT|PF)-\d{4}-\d+\b/i', $prompt, $invMatch)) {
            return $this->answerInvoiceLookup($ctx, strtoupper($invMatch[0]));
        }

        // 2b. List recent invoices ("List recent invoices", "show my latest invoices")
        if ($ctx->isModuleEnabled('invoicing') && preg_match('/\b(list|show|view|recent|latest|my)\s+(recent\s+|latest\s+)?invoices\b/i', $lower)) {
            return $this->answerRecentInvoices($ctx);
        }

        // 3. Top Debtors / Who owes me
        if ($ctx->isModuleEnabled('invoicing') && preg_match('/\b(who owes|owes me|top debtors?|biggest balance|unpaid customers?|who hasn\'t paid|who has not paid)\b/i', $lower)) {
            return $this->answerTopDebtors($ctx);
        }

        // 4. Due this week / upcoming due
        if ($ctx->isModuleEnabled('invoicing') && preg_match('/\b(due this week|due soon|upcoming due|due in the next|expiring)\b/i', $lower)) {
            return $this->answerDueSoon($ctx);
        }

        // 5. VAT & WHT tax summary
        if ($ctx->isModuleEnabled('invoicing') && preg_match('/\b(how much vat|vat (this month|collected|summary|total)|wht (this month|summary|total)|tax summary|how much tax)\b/i', $lower)) {
            return $this->answerTaxSummary($ctx);
        }

        // 6. Specific Customer Balance / Payment Status ("did Balogun pay?", "how much does Dangote owe?")
        if (($ctx->isModuleEnabled('customers') || $ctx->isModuleEnabled('invoicing'))
            && (preg_match('/\b(?:did|has)\s+(.+?)\s+(?:pay|paid|settle|settled)\b/i', $prompt, $custMatch)
                || preg_match('/\b(?:how much does|balance for|check|status of|invoices for|owed by)\s+(.+?)(?:\s+owe|\s+balance|\?|$)/i', $prompt, $custMatch))) {
            $candidate = trim($custMatch[1], " \t\n\r\0\x0B?.!");
            if ($candidate !== '' && ! preg_match('/^(i|my|we|the|me|revenue|sales|vat|wht|tax|business|workspace|customers|clients|them|they)$/i', $candidate)) {
                $customerReply = $this->answerCustomerLookup($ctx, $candidate);
                if ($customerReply !== null) {
                    return $customerReply;
                }
            }
        }

        // 7. Follow-up pronoun resolution ("remind them", "check their balance") from recent conversation history
        if (($ctx->isModuleEnabled('customers') || $ctx->isModuleEnabled('invoicing')) && preg_match('/\b(them|they|their|that customer|that client)\b/i', $lower)) {
            $recentCustomer = $this->resolveCustomerFromHistory($ctx);
            if ($recentCustomer !== null) {
                $customerReply = $this->answerCustomerLookup($ctx, $recentCustomer->name);
                if ($customerReply !== null) {
                    return $customerReply;
                }
            }
        }

        // 7b. Live time, date & workspace self-awareness
        if (preg_match('/\b(what(?:\'s| is) the (current )?(time|date|day)|what time is it|today\'?s date|current time)\b/i', $lower)) {
            return $this->answerCurrentTime($ctx);
        }

        if (preg_match('/\b(who are you|what are you|tell me about yourself|are you self[- ]?aware)\b/i', $lower)) {
            return $this->answerIdentity($ctx);
        }

        // 8. Financial / Earnings / Revenue / Business Overview Q&A
        if (($ctx->isModuleEnabled('invoicing') || $ctx->isModuleEnabled('payments'))
            && preg_match('/\b(how much.*(made|earned|collected|received|revenue|billed|owed)|total (revenue|sales|collected|earnings|income)|revenue|earnings|cash\s*flow|business (summary|overview|doing)|collection rate)\b/i', $lower)) {
            return $this->answerRevenueAndOverview($ctx);
        }

        // 9. Customer count / directory question
        if ($ctx->isModuleEnabled('customers') && preg_match('/\b(how many (customers|clients)|total (customers|clients)|list (my )?(customers|clients)|my customers)\b/i', $lower)) {
            return $this->answerCustomersSummary($ctx);
        }

        // 9b. Team / staff count & directory question
        if (preg_match('/\b(how many (staffs?|team|team members?|members?|employees?|workers?|users?)|total (staffs?|team|members?|employees?)|list (my )?(staffs?|team|team members?|employees?)|who is on (my |the )?team)\b/i', $lower)) {
            return $this->answerTeamAndStaffSummary($ctx);
        }

        // 9c. Invoice / quote count question
        if ($ctx->isModuleEnabled('invoicing') && preg_match('/\b(how many (invoices?|quotes?|proformas?)|total (invoices?|quotes?|proformas?))\b/i', $lower)) {
            return $this->answerDocumentCountSummary($ctx, $lower);
        }

        // 10. Transfer proofs / pending payment verifications
        if ($ctx->isModuleEnabled('payments') && preg_match('/\b(transfer proof|unverified payment|pending proof|verify payment|bank receipt)\b/i', $lower)) {
            return $this->answerTransferProofs($ctx);
        }

        // 11. "Where can I find..." / "How do I..." product navigation catalog
        $matchedTopic = $this->matchNavigationTopic($lower, $ctx);
        if ($matchedTopic !== null) {
            return $this->buildNavigationReply($ctx, $matchedTopic);
        }

        // 12. Optional LLM conversational answer when an external AI provider is configured
        if ($this->ai->hasExternalProvider()) {
            $llmReply = $this->answerWithGroundedLlm($ctx, $prompt);
            if ($llmReply !== null) {
                return $llmReply;
            }
        }

        // 13. Helpful conversational fallback with selectable options + human support handoff provision
        return $this->renderHelpfulFallback($ctx, $prompt);
    }

    private function answerCurrentTime(CopilotContext $ctx): CopilotReply
    {
        $lagos = now('Africa/Lagos');
        $utc = now('UTC');

        return new CopilotReply(
            text: "It's **{$lagos->format('g:i A')} WAT** ({$lagos->format('l, j F Y')}) in Lagos — **{$utc->format('H:i')} UTC**.",
            header: 'Current Time',
            structuredPayload: [
                'follow_ups' => [
                    'How much have I made this month?',
                    'Show invoices due soon',
                ],
            ],
        );
    }

    private function answerIdentity(CopilotContext $ctx): CopilotReply
    {
        $assistantName = trim((string) config('services.ai.assistant_name', 'Judith')) ?: 'Judith';
        $lagos = now('Africa/Lagos');
        $currency = $ctx->business->currency ?: 'NGN';
        $activeFlags = $ctx->activeModuleKeys();
        $modulesText = $activeFlags !== [] ? implode(', ', $activeFlags) : 'core workspace';

        $capabilities = [];
        if ($ctx->isModuleEnabled('invoicing')) {
            $capabilities[] = 'draft invoices and quotes';
        }
        if ($ctx->isModuleEnabled('customers')) {
            $capabilities[] = 'manage customers';
        }
        if ($ctx->isModuleEnabled('payments')) {
            $capabilities[] = 'verify transfer proofs';
        }
        if ($ctx->isModuleEnabled('finance')) {
            $capabilities[] = 'log expenses';
        }
        if ($ctx->isModuleEnabled('invoicing') || $ctx->isModuleEnabled('payments') || $ctx->isModuleEnabled('finance')) {
            $capabilities[] = 'check your live numbers';
        }
        $capabilities[] = 'answer workspace, tax, and business questions';

        $brandName = PlatformBrand::name();
        $followUps = [];
        if ($ctx->isModuleEnabled('invoicing') || $ctx->isModuleEnabled('payments')) {
            $followUps[] = 'How much have I made this month?';
        }
        $followUps[] = 'How many staffs do I have?';
        $followUps[] = 'Explain Nigerian VAT and WHT rules';

        return new CopilotReply(
            text: "I'm **{$assistantName}**, your {$brandName} assistant for **{$ctx->business->name}** ({$currency}).\n\n"
                ."• **Signed in as**: {$ctx->user->name}\n"
                ."• **Current time**: {$lagos->format('l, j F Y · g:i A')} WAT\n"
                ."• **Active modules**: {$modulesText}\n\n"
                .'I can '.implode(', ', $capabilities).'.',
            header: "{$assistantName} · Workspace Assistant",
            structuredPayload: [
                'follow_ups' => $followUps,
            ],
        );
    }

    private function answerRevenueAndOverview(CopilotContext $ctx): CopilotReply
    {
        if (! $ctx->hasPermission('reports.view') && ! $ctx->hasPermission('invoices.view') && ! $ctx->hasPermission('payments.view')) {
            return new CopilotReply(
                text: "You don't have financial report permissions in {$ctx->business->name}. Ask a workspace owner or finance admin for access.",
            );
        }

        $summary = $this->dashboardSummary->summary($ctx->business);
        $metrics = $summary['metrics'] ?? [];

        $thisMonthKobo = (int) ($metrics['collected_this_month_kobo'] ?? 0);
        $receivablesKobo = (int) ($metrics['total_receivables_kobo'] ?? 0);
        $overdueKobo = (int) ($metrics['overdue_kobo'] ?? 0);
        $openCount = (int) ($metrics['open_invoices_count'] ?? 0);
        $rate = $metrics['collection_rate_percent'] ?? 0;

        $allTimeKobo = (int) Payment::where('business_id', $ctx->business->id)
            ->where('status', Payment::STATUS_CONFIRMED)
            ->sum('amount_kobo');

        $thisWeekKobo = (int) Payment::where('business_id', $ctx->business->id)
            ->where('status', Payment::STATUS_CONFIRMED)
            ->where('paid_at', '>=', now()->subDays(7)->startOfDay())
            ->sum('amount_kobo');

        $paidCount = (int) Invoice::where('business_id', $ctx->business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->where('status', Invoice::STATUS_PAID)
            ->count();

        $orgBase = "/org/{$ctx->business->uuid}";

        $text = "Here is the revenue & collections snapshot for **{$ctx->business->name}**:\n\n"
            .'• Collected this month: **'.Money::formatNaira($thisMonthKobo)."**\n"
            .'• Collected last 7 days: **'.Money::formatNaira($thisWeekKobo)."**\n"
            .'• Total collected all-time: **'.Money::formatNaira($allTimeKobo)."** ({$paidCount} settled invoice".($paidCount === 1 ? '' : 's').")\n"
            .'• Open receivables: **'.Money::formatNaira($receivablesKobo)."** ({$openCount} open)\n"
            .'• Overdue balance: **'.Money::formatNaira($overdueKobo)."** · Collection rate: **{$rate}%**";

        return new CopilotReply(
            text: $text,
            header: 'Revenue & Collections',
            buttons: [
                ['id' => 'copilot:menu:pending', 'title' => 'Pending Invoices'],
                ['id' => 'copilot:menu:overdue', 'title' => 'Overdue Alerts'],
            ],
            structuredPayload: [
                'kind' => 'financial_summary',
                'metrics' => [
                    'workspace_name' => $ctx->business->name,
                    'this_month_formatted' => Money::formatNaira($thisMonthKobo),
                    'this_week_formatted' => Money::formatNaira($thisWeekKobo),
                    'all_time_formatted' => Money::formatNaira($allTimeKobo),
                    'receivables_formatted' => Money::formatNaira($receivablesKobo),
                    'overdue_formatted' => Money::formatNaira($overdueKobo),
                    'overdue_kobo' => $overdueKobo,
                    'open_count' => $openCount,
                    'paid_count' => $paidCount,
                    'collection_rate' => (float) $rate,
                ],
                'nav_links' => [
                    ['label' => 'Open Financial Reports', 'url' => "{$orgBase}/reports", 'description' => 'VAT, WHT, aging & CSV export'],
                    ['label' => 'Payment Ledger', 'url' => "{$orgBase}/payments", 'description' => 'Confirmed inflows & transfer proofs'],
                ],
                'follow_ups' => [
                    'Who owes me the most?',
                    'How much VAT this month?',
                    'What is due this week?',
                ],
            ],
        );
    }

    private function answerCustomersSummary(CopilotContext $ctx): CopilotReply
    {
        if (! $ctx->hasPermission('customers.view')) {
            return new CopilotReply("You don't have permission to view customers in {$ctx->business->name}.");
        }

        $total = Customer::where('business_id', $ctx->business->id)->count();
        $recent = Customer::where('business_id', $ctx->business->id)
            ->latest('id')
            ->limit(4)
            ->get(['name', 'company_name']);

        $orgBase = "/org/{$ctx->business->uuid}";
        $names = $recent->map(fn (Customer $c) => '• '.($c->company_name ?: $c->name))->implode("\n");

        $text = $total === 0
            ? "You don't have any customers saved in **{$ctx->business->name}** yet. You can add your first client in the Customers directory or draft an invoice right here."
            : "You have **{$total}** customer".($total === 1 ? '' : 's')." in **{$ctx->business->name}**.\n\nRecent clients:\n{$names}";

        return new CopilotReply(
            text: $text,
            header: 'Customer Directory',
            structuredPayload: [
                'kind' => 'navigation_answer',
                'nav_links' => [
                    ['label' => 'View Customers', 'url' => "{$orgBase}/customers", 'description' => 'Browse all client profiles & statements'],
                    ['label' => 'Add New Customer', 'url' => "{$orgBase}/customers/new", 'description' => 'Create a client record'],
                ],
            ],
        );
    }

    private function answerTeamAndStaffSummary(CopilotContext $ctx): CopilotReply
    {
        if (! $ctx->hasPermission('team.view') && ! $ctx->hasPermission('team.manage') && ! $ctx->hasPermission('settings.view')) {
            return new CopilotReply(
                text: "You don't have permission to view team members in {$ctx->business->name}.",
            );
        }

        $members = $ctx->business->users()
            ->wherePivot('status', '!=', 'suspended')
            ->get(['users.id', 'users.name', 'users.email']);

        $pendingInvites = $ctx->business->invitations()
            ->where('status', TeamInvitation::STATUS_PENDING)
            ->count();

        $total = $members->count();
        $orgBase = "/org/{$ctx->business->uuid}";
        $memberLines = $members->take(6)->map(function ($u): string {
            $role = ucfirst((string) ($u->pivot->role ?? 'member'));

            return "• **{$u->name}** ({$role})";
        })->implode("\n");

        $inviteNote = $pendingInvites > 0
            ? " Plus **{$pendingInvites}** pending invitation".($pendingInvites === 1 ? '' : 's').'.'
            : '';

        $text = "You have **{$total}** active team member".($total === 1 ? '' : 's')." in **{$ctx->business->name}**.{$inviteNote}"
            .($memberLines !== '' ? "\n\n{$memberLines}" : '');

        if ($total > 6) {
            $text .= "\n• _...and ".($total - 6)." more_";
        }

        return new CopilotReply(
            text: $text,
            header: 'Team & Staff',
            structuredPayload: [
                'kind' => 'navigation_answer',
                'nav_links' => [
                    ['label' => 'Open Team & Roles', 'url' => "{$orgBase}/team", 'description' => 'Invite staff, manage roles & permissions'],
                ],
                'follow_ups' => [
                    'How many customers do I have?',
                    'How much have I made this month?',
                ],
            ],
        );
    }

    private function answerDocumentCountSummary(CopilotContext $ctx, string $lower): CopilotReply
    {
        $isQuote = str_contains($lower, 'quote') || str_contains($lower, 'proforma');
        $orgBase = "/org/{$ctx->business->uuid}";

        if ($isQuote) {
            if (! $ctx->hasPermission('quotes.view') && ! $ctx->hasPermission('invoices.view')) {
                return new CopilotReply(text: "You don't have permission to view quotes in {$ctx->business->name}.");
            }
            $total = Invoice::where('business_id', $ctx->business->id)
                ->whereIn('document_type', [Invoice::DOC_QUOTE, Invoice::DOC_PROFORMA])
                ->count();

            return new CopilotReply(
                text: "You have **{$total}** quotation/proforma document".($total === 1 ? '' : 's')." in **{$ctx->business->name}**.",
                header: 'Quotes & Proformas',
                structuredPayload: [
                    'kind' => 'navigation_answer',
                    'nav_links' => [
                        ['label' => 'Open Quotes & Proformas', 'url' => "{$orgBase}/quotes", 'description' => 'View all estimates and proformas'],
                    ],
                ],
            );
        }

        if (! $ctx->hasPermission('invoices.view')) {
            return new CopilotReply(text: "You don't have permission to view invoices in {$ctx->business->name}.");
        }

        $total = Invoice::where('business_id', $ctx->business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->count();
        $paid = Invoice::where('business_id', $ctx->business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->where('status', Invoice::STATUS_PAID)
            ->count();
        $overdue = Invoice::where('business_id', $ctx->business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->where('status', Invoice::STATUS_OVERDUE)
            ->count();

        return new CopilotReply(
            text: "You have **{$total}** invoice".($total === 1 ? '' : 's')." in **{$ctx->business->name}** (**{$paid}** paid, **{$overdue}** overdue).",
            header: 'Invoices Summary',
            structuredPayload: [
                'kind' => 'navigation_answer',
                'nav_links' => [
                    ['label' => 'Open Invoices', 'url' => "{$orgBase}/invoices", 'description' => 'Browse, filter, or send invoices'],
                ],
            ],
        );
    }

    private function answerTransferProofs(CopilotContext $ctx): CopilotReply
    {
        $orgBase = "/org/{$ctx->business->uuid}";
        $pendingCount = $ctx->hasPermission('payments.view')
            ? Payment::where('business_id', $ctx->business->id)->where('status', 'pending_verification')->count()
            : 0;

        $text = $pendingCount > 0
            ? "You have **{$pendingCount}** bank transfer proof".($pendingCount === 1 ? '' : 's')." waiting for verification in **{$ctx->business->name}**. Open **Payments** to review the receipt image and confirm settlement."
            : "There are currently **0** unverified bank transfer proofs waiting in **{$ctx->business->name}**. Whenever a client uploads a receipt from their invoice link or WhatsApp reminder, it lands in **Payments**.";

        return new CopilotReply(
            text: $text,
            header: 'Transfer Proofs',
            structuredPayload: [
                'kind' => 'navigation_answer',
                'nav_links' => [
                    ['label' => 'Open Payments & Proofs', 'url' => "{$orgBase}/payments", 'description' => 'Approve or reject transfer receipts'],
                ],
            ],
        );
    }

    private function renderNavigationDirectory(CopilotContext $ctx): CopilotReply
    {
        $topics = $this->navigationCatalog($ctx);
        $listItems = [];

        foreach (array_slice($topics, 0, 8) as $topic) {
            $listItems[] = [
                'id' => "copilot:assist:topic:{$topic['key']}",
                'title' => $topic['short_title'],
                'description' => $topic['subtitle'],
            ];
        }

        return new CopilotReply(
            text: "Pick a topic below or ask me directly (for example: *\"Where do I add my bank account?\"*).",
            header: 'Workspace Guide',
            listTitle: 'Popular Destinations',
            listItems: $listItems,
            buttons: [
                ['id' => 'copilot:assist:handoff', 'title' => 'Talk to Support'],
            ],
        );
    }

    private function answerNavigationByKey(CopilotContext $ctx, string $key): CopilotReply
    {
        foreach ($this->navigationCatalog($ctx) as $topic) {
            if ($topic['key'] === $key) {
                return $this->buildNavigationReply($ctx, $topic);
            }
        }

        return $this->renderNavigationDirectory($ctx);
    }

    /**
     * @param  array{key: string, short_title: string, subtitle: string, keywords: list<string>, answer: string, path: string, cta: string}  $topic
     */
    private function buildNavigationReply(CopilotContext $ctx, array $topic): CopilotReply
    {
        $url = "/org/{$ctx->business->uuid}{$topic['path']}";

        return new CopilotReply(
            text: $topic['answer'],
            header: $topic['short_title'],
            buttons: [
                ['id' => 'copilot:assist:navigation', 'title' => 'More Topics'],
                ['id' => 'copilot:assist:handoff', 'title' => 'Talk to Support'],
            ],
            structuredPayload: [
                'kind' => 'navigation_answer',
                'nav_links' => [
                    [
                        'label' => $topic['cta'],
                        'url' => $url,
                        'description' => $topic['subtitle'],
                    ],
                ],
            ],
        );
    }

    private function renderSupportHandoff(CopilotContext $ctx, ?string $originalQuery = null): CopilotReply
    {
        $supportUrl = "/org/{$ctx->business->uuid}/support";
        $brandName = PlatformBrand::name();

        $text = "Need a human teammate? You can open a conversation with **{$brandName} Support** right from the Support Desk — our team sees your workspace context (**{$ctx->business->name}**) and replies directly in your thread and by email.";

        return new CopilotReply(
            text: $text,
            header: 'Human Support Handoff',
            buttons: [
                ['id' => 'copilot:assist:create_ticket', 'title' => 'Create Support Ticket'],
            ],
            structuredPayload: [
                'kind' => 'support_handoff',
                'handoff' => [
                    'ready' => true,
                    'status' => 'human_escalation_ready',
                    'support_url' => $supportUrl,
                    'workspace_name' => $ctx->business->name,
                    'topic_hint' => $originalQuery,
                ],
                'nav_links' => [
                    [
                        'label' => 'Open Support Desk',
                        'url' => $supportUrl,
                        'description' => 'Start or continue a human support chat',
                    ],
                ],
            ],
        );
    }

    private function createSupportTicketFromHistory(CopilotContext $ctx): CopilotReply
    {
        $supportUrl = "/org/{$ctx->business->uuid}/support";
        $transcriptLines = array_map(
            fn (array $m) => '['.strtoupper($m['role']).'] '.mb_substr($m['content'], 0, 300),
            array_slice($ctx->recentHistory, -8),
        );

        $firstUserTurn = collect($ctx->recentHistory)
            ->first(fn (array $m) => $m['role'] === 'user');
        $subjectHint = $firstUserTurn
            ? mb_substr(trim((string) $firstUserTurn['content']), 0, 80)
            : 'Assistant Escalation';

        $messageBody = $transcriptLines !== []
            ? "Escalated from Assistant chat in {$ctx->business->name}:\n\n".implode("\n", $transcriptLines)
            : "User requested human support from the Assistant in {$ctx->business->name}.";

        $ticket = $this->createSupportTicket->execute(
            $ctx->business,
            $ctx->user,
            new StoreSupportTicketData(
                subject: "Support Request: {$subjectHint}",
                category: 'general',
                priority: 'normal',
                message: $messageBody,
            ),
            $ctx->ipAddress,
        );

        return new CopilotReply(
            text: "Done — I've opened Support Ticket **{$ticket->ticket_number}** with your recent chat context attached. Our team will reply in Support Desk and by email.",
            header: "Ticket {$ticket->ticket_number}",
            structuredPayload: [
                'kind' => 'navigation_answer',
                'nav_links' => [
                    [
                        'label' => "View Ticket {$ticket->ticket_number}",
                        'url' => $supportUrl,
                        'description' => 'Track replies from our support team',
                    ],
                ],
            ],
        );
    }

    private function answerRecentInvoices(CopilotContext $ctx): CopilotReply
    {
        if (! $ctx->hasPermission('invoices.view')) {
            return new CopilotReply("You don't have invoice viewing permissions in {$ctx->business->name}.");
        }

        $invoices = Invoice::with('customer:id,name,company_name')
            ->where('business_id', $ctx->business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->latest('id')
            ->limit(5)
            ->get(['uuid', 'invoice_number', 'customer_id', 'status', 'total_kobo', 'net_payable_kobo', 'paid_kobo', 'due_date']);

        $orgBase = "/org/{$ctx->business->uuid}";

        if ($invoices->isEmpty()) {
            return new CopilotReply(
                text: "You don't have any invoices in **{$ctx->business->name}** yet.",
                header: 'Recent Invoices',
                structuredPayload: [
                    'kind' => 'navigation_answer',
                    'nav_links' => [
                        ['label' => 'Open Invoices', 'url' => "{$orgBase}/invoices", 'description' => 'Create and manage invoices'],
                    ],
                ],
            );
        }

        $lines = $invoices->map(function (Invoice $inv): string {
            $client = $inv->customer?->company_name ?: ($inv->customer?->name ?? 'Customer');
            $payable = (int) ($inv->net_payable_kobo ?: $inv->total_kobo);
            $status = strtoupper((string) $inv->status);

            return "• **{$inv->invoice_number}** ({$client}) — **".Money::formatNaira($payable)."** · {$status}";
        })->implode("\n");

        return new CopilotReply(
            text: "Latest invoices in **{$ctx->business->name}**:\n\n{$lines}",
            header: 'Recent Invoices',
            buttons: [
                ['id' => 'copilot:menu:pending', 'title' => 'Pending Invoices'],
                ['id' => 'copilot:menu:overdue', 'title' => 'Overdue Alerts'],
            ],
            structuredPayload: [
                'kind' => 'navigation_answer',
                'nav_links' => [
                    ['label' => 'View All Invoices', 'url' => "{$orgBase}/invoices", 'description' => 'Filter, export, and manage all invoices'],
                ],
                'follow_ups' => [
                    'Who owes me the most?',
                    'What is due this week?',
                ],
            ],
        );
    }

    private function answerTopDebtors(CopilotContext $ctx): CopilotReply
    {
        if (! $ctx->hasPermission('invoices.view') && ! $ctx->hasPermission('reports.view')) {
            return new CopilotReply("You don't have invoice viewing permissions in {$ctx->business->name}.");
        }

        $unpaid = Invoice::with('customer:id,uuid,name,company_name')
            ->where('business_id', $ctx->business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE])
            ->get();

        $byCustomer = [];
        foreach ($unpaid as $inv) {
            $balance = max(0, (int) ($inv->net_payable_kobo ?: $inv->total_kobo) - (int) $inv->paid_kobo);
            if ($balance <= 0) {
                continue;
            }
            $cid = (int) $inv->customer_id;
            if (! isset($byCustomer[$cid])) {
                $byCustomer[$cid] = [
                    'name' => $inv->customer?->company_name ?: ($inv->customer?->name ?? 'Customer'),
                    'balance_kobo' => 0,
                    'count' => 0,
                    'latest_inv_uuid' => $inv->uuid,
                ];
            }
            $byCustomer[$cid]['balance_kobo'] += $balance;
            $byCustomer[$cid]['count']++;
        }

        if ($byCustomer === []) {
            return new CopilotReply(
                text: "Great news — nobody currently owes an unpaid balance in **{$ctx->business->name}**.",
                header: 'Top Debtors',
                structuredPayload: [
                    'follow_ups' => ['How much have I made?', 'Open quotes'],
                ],
            );
        }

        usort($byCustomer, fn (array $a, array $b) => $b['balance_kobo'] <=> $a['balance_kobo']);
        $top = array_slice($byCustomer, 0, 5);
        $orgBase = "/org/{$ctx->business->uuid}";

        $lines = array_map(
            fn (array $row, int $i) => ($i + 1).". **{$row['name']}** — **".Money::formatNaira($row['balance_kobo'])."** ({$row['count']} open invoice".($row['count'] === 1 ? '' : 's').')',
            $top,
            array_keys($top),
        );

        $buttons = [];
        if ($ctx->hasPermission('invoices.send')) {
            $buttons[] = ['id' => "copilot:nudge:{$top[0]['latest_inv_uuid']}", 'title' => 'Nudge Top Debtor'];
        }
        $buttons[] = ['id' => 'copilot:menu:overdue', 'title' => 'Overdue Alerts'];

        return new CopilotReply(
            text: "Top unpaid customer balances in **{$ctx->business->name}**:\n\n".implode("\n", $lines),
            header: 'Top Debtors',
            buttons: $buttons,
            structuredPayload: [
                'kind' => 'navigation_answer',
                'nav_links' => [
                    ['label' => 'View Debtors Aging', 'url' => "{$orgBase}/debtors", 'description' => 'Full receivables aging by customer'],
                ],
                'follow_ups' => [
                    "How much does {$top[0]['name']} owe?",
                    'What is due this week?',
                    'How much have I made?',
                ],
            ],
        );
    }

    private function answerDueSoon(CopilotContext $ctx): CopilotReply
    {
        if (! $ctx->hasPermission('invoices.view')) {
            return new CopilotReply("You don't have invoice viewing permissions in {$ctx->business->name}.");
        }

        $today = now()->startOfDay();
        $weekEnd = now()->addDays(7)->endOfDay();

        $dueSoon = Invoice::with('customer:id,name,company_name')
            ->where('business_id', $ctx->business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL])
            ->whereBetween('due_date', [$today, $weekEnd])
            ->orderBy('due_date')
            ->limit(5)
            ->get();

        if ($dueSoon->isEmpty()) {
            return new CopilotReply(
                text: "You have **0** invoices due in the next 7 days for **{$ctx->business->name}**.",
                header: 'Due This Week',
                buttons: [
                    ['id' => 'copilot:menu:pending', 'title' => 'Pending Invoices'],
                    ['id' => 'copilot:menu:overdue', 'title' => 'Overdue Alerts'],
                ],
                structuredPayload: [
                    'follow_ups' => ['Who owes me the most?', 'How much have I made?'],
                ],
            );
        }

        $lines = $dueSoon->map(function (Invoice $inv): string {
            $client = $inv->customer?->company_name ?: ($inv->customer?->name ?? 'Customer');
            $balance = max(0, (int) ($inv->net_payable_kobo ?: $inv->total_kobo) - (int) $inv->paid_kobo);
            $dueLabel = $inv->due_date?->format('M j') ?? 'Soon';

            return "• **{$inv->invoice_number}** ({$client}) — **".Money::formatNaira($balance)."** · due **{$dueLabel}**";
        })->implode("\n");

        return new CopilotReply(
            text: "Invoices due in the next 7 days:\n\n{$lines}",
            header: 'Due This Week',
            buttons: [
                ['id' => 'copilot:menu:pending', 'title' => 'All Pending'],
                ['id' => 'copilot:menu:overdue', 'title' => 'Overdue Alerts'],
            ],
            structuredPayload: [
                'follow_ups' => ['Who owes me the most?', 'How much have I made?'],
            ],
        );
    }

    private function answerTaxSummary(CopilotContext $ctx): CopilotReply
    {
        if (! $ctx->hasPermission('reports.view') && ! $ctx->hasPermission('invoices.view')) {
            return new CopilotReply("You don't have tax or report permissions in {$ctx->business->name}.");
        }

        $monthStart = now()->startOfMonth();
        $invoices = Invoice::where('business_id', $ctx->business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->where('status', '!=', Invoice::STATUS_VOID)
            ->where('status', '!=', Invoice::STATUS_DRAFT)
            ->where('issue_date', '>=', $monthStart)
            ->get(['vat_kobo', 'wht_kobo', 'status']);

        $vatBilled = (int) $invoices->sum('vat_kobo');
        $whtBilled = (int) $invoices->sum('wht_kobo');
        $vatCollected = (int) $invoices->where('status', Invoice::STATUS_PAID)->sum('vat_kobo');
        $orgBase = "/org/{$ctx->business->uuid}";

        $text = 'Tax summary for **'.now()->format('F Y')."** in **{$ctx->business->name}**:\n\n"
            .'• VAT billed this month: **'.Money::formatNaira($vatBilled)."**\n"
            .'• VAT on settled invoices: **'.Money::formatNaira($vatCollected)."**\n"
            .'• WHT deducted on invoices: **'.Money::formatNaira($whtBilled).'**';

        return new CopilotReply(
            text: $text,
            header: 'VAT & WHT Summary',
            structuredPayload: [
                'kind' => 'navigation_answer',
                'nav_links' => [
                    ['label' => 'Open Tax & VAT Reports', 'url' => "{$orgBase}/reports", 'description' => 'Detailed VAT, WHT & FIRS export'],
                ],
                'follow_ups' => ['How much have I made?', 'Who owes me the most?'],
            ],
        );
    }

    private function answerInvoiceLookup(CopilotContext $ctx, string $invoiceNumber): CopilotReply
    {
        if (! $ctx->hasPermission('invoices.view')) {
            return new CopilotReply("You don't have permission to view invoices in {$ctx->business->name}.");
        }

        $invoice = Invoice::with('customer:id,name,company_name')
            ->where('business_id', $ctx->business->id)
            ->where('invoice_number', $invoiceNumber)
            ->first();

        if (! $invoice) {
            return new CopilotReply(
                text: "I couldn't find **{$invoiceNumber}** in **{$ctx->business->name}**.",
                header: 'Invoice Lookup',
                structuredPayload: [
                    'follow_ups' => ['Show pending invoices', 'Show overdue alerts'],
                ],
            );
        }

        $client = $invoice->customer?->company_name ?: ($invoice->customer?->name ?? 'Customer');
        $total = (int) ($invoice->net_payable_kobo ?: $invoice->total_kobo);
        $balance = max(0, $total - (int) $invoice->paid_kobo);
        $orgBase = "/org/{$ctx->business->uuid}";
        $statusLabel = strtoupper(str_replace('_', ' ', (string) $invoice->status));

        $text = "**{$invoice->invoice_number}** for **{$client}**\n\n"
            ."• Status: **{$statusLabel}**\n"
            .'• Total: **'.Money::formatNaira($total)."**\n"
            .'• Balance due: **'.Money::formatNaira($balance)."**\n"
            .'• Due date: **'.($invoice->due_date?->format('M j, Y') ?? 'Not set').'**';

        $buttons = [];
        if ($balance > 0 && $ctx->hasPermission('invoices.send')) {
            $buttons[] = ['id' => "copilot:nudge:{$invoice->uuid}", 'title' => 'Nudge Client'];
        }
        $buttons[] = ['id' => 'copilot:menu:pending', 'title' => 'Pending Invoices'];

        return new CopilotReply(
            text: $text,
            header: "Invoice {$invoice->invoice_number}",
            buttons: $buttons,
            structuredPayload: [
                'kind' => 'navigation_answer',
                'nav_links' => [
                    ['label' => "Open {$invoice->invoice_number}", 'url' => "{$orgBase}/invoices/{$invoice->uuid}", 'description' => 'View full invoice, PDF & payments'],
                ],
                'follow_ups' => [
                    "How much does {$client} owe?",
                    'Show overdue alerts',
                ],
            ],
        );
    }

    private function answerCustomerLookup(CopilotContext $ctx, string $query): ?CopilotReply
    {
        if (! $ctx->hasPermission('customers.view') && ! $ctx->hasPermission('invoices.view')) {
            return null;
        }

        $escaped = addcslashes(strtolower(trim($query)), '%_\\');
        $customer = Customer::where('business_id', $ctx->business->id)
            ->where(function ($q) use ($escaped): void {
                $q->whereRaw('LOWER(name) LIKE ?', ["%{$escaped}%"])
                    ->orWhereRaw('LOWER(COALESCE(company_name, \'\')) LIKE ?', ["%{$escaped}%"]);
            })
            ->first();

        if (! $customer) {
            return null;
        }

        $displayName = $customer->company_name ?: $customer->name;
        $orgBase = "/org/{$ctx->business->uuid}";
        $canViewInvoices = $ctx->isModuleEnabled('invoicing')
            && ($ctx->hasPermission('invoices.view') || $ctx->hasPermission('reports.view'));

        if (! $canViewInvoices) {
            return new CopilotReply(
                text: "**{$displayName}** is in your customer directory ({$ctx->business->name}).",
                header: $displayName,
                structuredPayload: [
                    'kind' => 'navigation_answer',
                    'nav_links' => [
                        ['label' => "Open {$displayName}", 'url' => "{$orgBase}/customers/{$customer->uuid}", 'description' => 'View customer profile & contacts'],
                    ],
                ],
            );
        }

        $invoices = Invoice::where('business_id', $ctx->business->id)
            ->where('customer_id', $customer->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->where('status', '!=', Invoice::STATUS_VOID)
            ->latest('id')
            ->get(['uuid', 'invoice_number', 'status', 'total_kobo', 'net_payable_kobo', 'paid_kobo', 'due_date']);

        $totalBilled = 0;
        $totalPaid = 0;
        $openBalance = 0;
        $latestUnpaidUuid = null;

        foreach ($invoices as $inv) {
            $payable = (int) ($inv->net_payable_kobo ?: $inv->total_kobo);
            $paid = (int) $inv->paid_kobo;
            $totalBilled += $payable;
            $totalPaid += $paid;
            if (in_array($inv->status, [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE], true)) {
                $bal = max(0, $payable - $paid);
                $openBalance += $bal;
                if ($bal > 0 && $latestUnpaidUuid === null) {
                    $latestUnpaidUuid = $inv->uuid;
                }
            }
        }

        $orgBase = "/org/{$ctx->business->uuid}";
        $recentLines = $invoices->take(3)->map(function (Invoice $inv): string {
            $bal = max(0, (int) ($inv->net_payable_kobo ?: $inv->total_kobo) - (int) $inv->paid_kobo);
            $st = strtoupper((string) $inv->status);

            return "• **{$inv->invoice_number}** — {$st} (".Money::formatNaira($bal > 0 ? $bal : (int) $inv->total_kobo).')';
        })->implode("\n");

        $statusLine = $openBalance > 0
            ? "**{$displayName}** currently owes **".Money::formatNaira($openBalance).'**.'
            : "**{$displayName}** has **no unpaid balance** (total settled: **".Money::formatNaira($totalPaid).'**).';

        $text = "{$statusLine}\n\n"
            .'• Total billed: **'.Money::formatNaira($totalBilled)."** ({$invoices->count()} invoice".($invoices->count() === 1 ? '' : 's').")\n"
            .'• Total paid: **'.Money::formatNaira($totalPaid).'**'
            .($recentLines !== '' ? "\n\nRecent invoices:\n{$recentLines}" : '');

        $buttons = [];
        if ($latestUnpaidUuid !== null && $ctx->hasPermission('invoices.send')) {
            $buttons[] = ['id' => "copilot:nudge:{$latestUnpaidUuid}", 'title' => 'Send Reminder'];
        }
        $buttons[] = ['id' => 'copilot:assist:revenue', 'title' => 'Revenue Summary'];

        return new CopilotReply(
            text: $text,
            header: $displayName,
            buttons: $buttons,
            structuredPayload: [
                'kind' => 'navigation_answer',
                'nav_links' => [
                    ['label' => "Open {$displayName}", 'url' => "{$orgBase}/customers/{$customer->uuid}", 'description' => 'Full statement, contacts & payment history'],
                ],
                'follow_ups' => array_values(array_filter([
                    $openBalance > 0 ? "Invoice {$displayName} for 50,000" : null,
                    'Who owes me the most?',
                    'How much have I made?',
                ])),
            ],
        );
    }

    private function resolveCustomerFromHistory(CopilotContext $ctx): ?Customer
    {
        if ($ctx->recentHistory === []) {
            return null;
        }

        $customers = Customer::where('business_id', $ctx->business->id)
            ->latest('id')
            ->limit(100)
            ->get(['id', 'name', 'company_name']);

        foreach (array_reverse($ctx->recentHistory) as $msg) {
            $haystack = strtolower($msg['content']);
            foreach ($customers as $c) {
                $name = strtolower(trim((string) $c->name));
                $company = strtolower(trim((string) ($c->company_name ?? '')));
                if (($name !== '' && strlen($name) >= 3 && str_contains($haystack, $name))
                    || ($company !== '' && strlen($company) >= 3 && str_contains($haystack, $company))) {
                    return $c;
                }
            }
        }

        return null;
    }

    private function renderHelpfulFallback(CopilotContext $ctx, string $prompt): CopilotReply
    {
        $orgBase = "/org/{$ctx->business->uuid}";
        $canViewFin = ($ctx->isModuleEnabled('invoicing') || $ctx->isModuleEnabled('payments'))
            && ($ctx->hasPermission('reports.view') || $ctx->hasPermission('invoices.view') || $ctx->hasPermission('payments.view'));
        $canCreateInv = $ctx->isModuleEnabled('invoicing') && $ctx->hasPermission('invoices.create');

        $bullets = [];
        if ($canViewFin) {
            $bullets[] = '• **"How much have I made?"** — live revenue & receivables';
        }
        $bullets[] = '• **"Where do I update bank details?"** — guided navigation';
        if ($canCreateInv) {
            $bullets[] = '• **"Invoice Zenith Foods 150,000 for consulting"** — instant draft';
        }

        $text = "I can help you navigate **{$ctx->business->name}**"
            .($canViewFin || $canCreateInv ? ', check your numbers, or draft billing documents' : '')
            .".\n\nHere are a few things you can ask or tap right away:\n"
            .implode("\n", $bullets)."\n\n"
            .'If you need personal assistance with your question, you can also transfer straight to human support below.';

        $buttons = [];
        if ($canViewFin) {
            $buttons[] = ['id' => 'copilot:assist:revenue', 'title' => 'Revenue Summary'];
        }
        $buttons[] = ['id' => 'copilot:assist:navigation', 'title' => 'Browse Topics'];
        $buttons[] = ['id' => 'copilot:assist:handoff', 'title' => 'Talk to Support'];

        return new CopilotReply(
            text: $text,
            header: 'How I Can Help',
            buttons: $buttons,
            structuredPayload: [
                'kind' => 'fallback_options',
                'original_query' => $prompt,
                'nav_links' => [
                    ['label' => 'Contact Human Support', 'url' => "{$orgBase}/support", 'description' => 'Open a ticket with our support team'],
                ],
            ],
        );
    }

    private function answerWithGroundedLlm(CopilotContext $ctx, string $prompt): ?CopilotReply
    {
        $catalog = $this->navigationCatalog($ctx);
        $routesText = implode("\n", array_map(
            fn (array $t) => "- {$t['key']}: {$t['short_title']} ({$t['subtitle']}) -> {$t['path']}",
            $catalog,
        ));

        $assistantName = trim((string) config('services.ai.assistant_name', 'Judith')) ?: 'Judith';
        $knowledgePath = base_path('Modules/Assistant/resources/knowledge.md');
        $rawKnowledge = is_file($knowledgePath) ? (string) file_get_contents($knowledgePath) : '';
        $knowledgeBase = $this->filterKnowledgeBase($rawKnowledge, $ctx);

        $historyBlock = '';
        if ($ctx->recentHistory !== []) {
            $lines = array_map(
                fn (array $m) => strtoupper($m['role']).': '.mb_substr($m['content'], 0, 220),
                array_slice($ctx->recentHistory, -6),
            );
            $historyBlock = "\nRecent chat turns:\n".implode("\n", $lines)."\n";
        }

        $pageLine = $ctx->currentPage ? "Current page URL: {$ctx->currentPage}\n" : '';
        $lagosNow = now('Africa/Lagos');
        $utcNow = now('UTC');
        $currency = $ctx->business->currency ?: 'NGN';
        $activeFeatures = implode(', ', $ctx->activeModuleKeys()) ?: 'core workspace';
        $brandName = PlatformBrand::name();

        $toolDescriptions = [];
        $invActive = $ctx->isModuleEnabled('invoicing');
        $payActive = $ctx->isModuleEnabled('payments');
        $custActive = $ctx->isModuleEnabled('customers');
        if (($invActive || $payActive) && ($ctx->hasPermission('reports.view') || $ctx->hasPermission('invoices.view') || $ctx->hasPermission('payments.view'))) {
            $toolDescriptions[] = '- revenue_snapshot (no args): collected this month, 7d, all-time, receivables, overdue, collection rate';
        }
        if ($invActive && ($ctx->hasPermission('invoices.view') || $ctx->hasPermission('reports.view'))) {
            $toolDescriptions[] = '- top_debtors (no args): top 5 customers with unpaid balances';
            $toolDescriptions[] = '- tax_summary (no args): VAT & WHT billed/collected this month';
        }
        if (($custActive || $invActive) && ($ctx->hasPermission('customers.view') || $ctx->hasPermission('invoices.view'))) {
            $toolDescriptions[] = '- customer_balance (args: {"name": "customer name"}): billed, paid, and open balance for a customer';
        }
        if ($invActive && $ctx->hasPermission('invoices.view')) {
            $toolDescriptions[] = '- invoice_lookup (args: {"invoice_number": "INV-..."}): status, total, balance, due date';
            $toolDescriptions[] = '- list_recent_invoices (args: {"status": "all|overdue|sent|paid|draft"}): list latest 8 invoices with balances';
            $toolDescriptions[] = '- due_soon (no args): invoices due in the next 7 days';
        }
        if ($custActive && $ctx->hasPermission('customers.view')) {
            $toolDescriptions[] = '- search_customers (args: {"query": "name or email"}): find matching customers in this workspace';
        }
        $toolDescriptions[] = "- summarize_current_page (no args): summarize the user's currently open {$brandName} page";
        $toolsBlock = implode("\n", $toolDescriptions);

        $system = "# Role & Self-Awareness\n"
            ."You are {$assistantName}, a sharp, self-aware product & finance specialist on the {$brandName} team. "
            ."Users should feel like they are texting a knowledgeable human teammate—never a scripted support bot.\n"
            ."• Signed-in user: {$ctx->user->name}\n"
            ."• Active workspace: {$ctx->business->name} (Currency: {$currency})\n"
            ."• Active platform features: {$activeFeatures}\n"
            ."• Current date & time: {$lagosNow->format('l, j F Y, g:i A')} WAT (Africa/Lagos) / {$utcNow->format('H:i')} UTC\n"
            .$pageLine."\n"
            ."# Core Voice & Feel\n"
            ."- Natural, not robotic: Speak in plain, modern English using \"we\" and \"our.\" Never say \"According to my knowledge base,\" \"Based on the provided document,\" or \"As an AI.\"\n"
            ."- Zero filler: Cut generic openers like \"Great question!\", \"Certainly!\", or \"I'd be happy to help with that.\" Start directly with the answer.\n"
            ."- Short by default: Aim for 2–4 crisp sentences. Expand into short bullets only when comparing options or explaining multi-step processes.\n"
            ."- Mirror the user: Match their energy and technical depth.\n"
            ."- Answer the intent, not just the words.\n\n"
            ."# Grounding & General Knowledge\n"
            ."- **Workspace & {$brandName} data** (your revenue, invoices, customers, staff, features, pricing): Rely ONLY on the Knowledge Base, Pages, Active platform features, and local Tool Results below. Never invent workspace numbers or mention disabled/unlisted modules.\n"
            ."- **Time, date & general knowledge** (including Nigerian VAT/WHT/PAYE/CIT/FIRS rules, international tax/accounting concepts abroad, business advice, and general world knowledge): Answer directly and helpfully using the live clock above and your general knowledge. Do NOT set needs_human to true for general questions you can answer.\n"
            ."- Only set needs_human to true if the user asks for account-specific human intervention or a {$brandName} support issue you cannot resolve.\n\n"
            ."# Local Read-Only Tools (call when live workspace figures are needed)\n"
            .$toolsBlock."\n\n"
            ."Pages:\n{$routesText}\n"
            .$historyBlock."\n"
            ."# Knowledge Base\n{$knowledgeBase}\n\n"
            .'Return ONLY JSON. Either request a tool: {"tool":"<tool_name>","args":{}} '
            .'OR return the final answer: {"answer":"string","topic_key":"string|null","nudge_invoice_number":"string|null","needs_human":false,"follow_ups":["short follow up 1","short follow up 2"]}';

        $toolContext = '';
        $data = null;
        $qaTier = app(AiComplexityClassifier::class)->classifyWorkspaceQa($prompt, count($ctx->recentHistory));
        for ($hop = 0; $hop < 4; $hop++) {
            $userMessage = $toolContext === '' ? $prompt : "{$prompt}\n\nTool results:\n{$toolContext}";
            $res = $this->ai->generateJson($system, $userMessage, ['tier' => $qaTier, 'temperature' => 0.35]);
            $candidate = is_array($res['data'] ?? null) ? $res['data'] : null;
            if ($candidate === null) {
                return null;
            }

            if (! empty($candidate['tool']) && empty($candidate['answer'])) {
                $toolName = (string) $candidate['tool'];
                $toolArgs = is_array($candidate['args'] ?? null) ? $candidate['args'] : [];
                $toolResult = $this->executeLocalReadTool($ctx, $toolName, $toolArgs);
                $toolContext .= "{$toolName}: ".json_encode($toolResult)."\n";
                continue;
            }

            $data = $candidate;
            break;
        }

        if ($data === null || empty($data['answer'])) {
            return null;
        }

        $answer = trim((string) $data['answer']);
        $topicKey = trim((string) ($data['topic_key'] ?? ''));
        $nudgeInvNum = strtoupper(trim((string) ($data['nudge_invoice_number'] ?? '')));
        $needsHuman = (bool) ($data['needs_human'] ?? false);
        $followUps = array_values(array_filter(
            array_map(fn ($f) => is_string($f) ? trim($f) : '', (array) ($data['follow_ups'] ?? [])),
            fn (string $f) => $f !== '',
        ));

        $navLinks = [];
        foreach ($catalog as $t) {
            if ($t['key'] === $topicKey) {
                $navLinks[] = [
                    'label' => $t['cta'],
                    'url' => "/org/{$ctx->business->uuid}{$t['path']}",
                    'description' => $t['subtitle'],
                ];
                break;
            }
        }

        if ($needsHuman) {
            $navLinks[] = [
                'label' => 'Open Support Desk',
                'url' => "/org/{$ctx->business->uuid}/support",
                'description' => 'Talk to a human specialist',
            ];
        }

        $payload = [];
        if ($navLinks !== []) {
            $payload['kind'] = 'navigation_answer';
            $payload['nav_links'] = $navLinks;
        }
        if ($followUps !== []) {
            $payload['follow_ups'] = array_slice($followUps, 0, 3);
        }

        $buttons = [];
        if ($nudgeInvNum !== '' && $ctx->hasPermission('invoices.send')) {
            $nudgeInv = Invoice::where('business_id', $ctx->business->id)
                ->where('invoice_number', $nudgeInvNum)
                ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE])
                ->first(['uuid', 'invoice_number']);
            if ($nudgeInv) {
                $buttons[] = ['id' => "copilot:nudge:{$nudgeInv->uuid}", 'title' => "Nudge {$nudgeInv->invoice_number}"];
            }
        }
        if ($needsHuman) {
            $buttons[] = ['id' => 'copilot:assist:create_ticket', 'title' => 'Create Support Ticket'];
        }

        return new CopilotReply(
            text: $answer,
            buttons: $buttons,
            structuredPayload: $payload,
        );
    }

    /**
     * Execute a strictly whitelisted, RBAC-checked local read tool for the LLM synthesis loop.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function executeLocalReadTool(CopilotContext $ctx, string $tool, array $args): array
    {
        $invActive = $ctx->isModuleEnabled('invoicing');
        $payActive = $ctx->isModuleEnabled('payments');
        $custActive = $ctx->isModuleEnabled('customers');

        return match ($tool) {
            'revenue_snapshot' => (! $invActive && ! $payActive)
                ? ['error' => 'Unavailable']
                : (($ctx->hasPermission('reports.view') || $ctx->hasPermission('invoices.view') || $ctx->hasPermission('payments.view'))
                    ? ['summary' => $this->answerRevenueAndOverview($ctx)->text]
                    : ['error' => 'Missing financial report permission']),
            'top_debtors' => ! $invActive
                ? ['error' => 'Unavailable']
                : (($ctx->hasPermission('invoices.view') || $ctx->hasPermission('reports.view'))
                    ? ['summary' => $this->answerTopDebtors($ctx)->text]
                    : ['error' => 'Missing invoice viewing permission']),
            'due_soon' => ! $invActive
                ? ['error' => 'Unavailable']
                : ($ctx->hasPermission('invoices.view')
                    ? ['summary' => $this->answerDueSoon($ctx)->text]
                    : ['error' => 'Missing invoice viewing permission']),
            'tax_summary' => ! $invActive
                ? ['error' => 'Unavailable']
                : (($ctx->hasPermission('reports.view') || $ctx->hasPermission('invoices.view'))
                    ? ['summary' => $this->answerTaxSummary($ctx)->text]
                    : ['error' => 'Missing tax report permission']),
            'invoice_lookup' => ! $invActive
                ? ['error' => 'Unavailable']
                : ($ctx->hasPermission('invoices.view')
                    ? ['summary' => $this->answerInvoiceLookup($ctx, strtoupper(trim((string) ($args['invoice_number'] ?? ''))))->text]
                    : ['error' => 'Missing invoice viewing permission']),
            'customer_balance' => (! $custActive && ! $invActive)
                ? ['error' => 'Unavailable']
                : (($ctx->hasPermission('customers.view') || $ctx->hasPermission('invoices.view'))
                    ? ['summary' => $this->answerCustomerLookup($ctx, trim((string) ($args['name'] ?? '')))?->text ?? 'Customer not found']
                    : ['error' => 'Missing customer viewing permission']),
            'search_customers' => ! $custActive
                ? ['error' => 'Unavailable']
                : ($ctx->hasPermission('customers.view')
                    ? $this->toolSearchCustomers($ctx, trim((string) ($args['query'] ?? '')))
                    : ['error' => 'Missing customer viewing permission']),
            'list_recent_invoices' => ! $invActive
                ? ['error' => 'Unavailable']
                : ($ctx->hasPermission('invoices.view')
                    ? $this->toolListRecentInvoices($ctx, strtolower(trim((string) ($args['status'] ?? 'all'))))
                    : ['error' => 'Missing invoice viewing permission']),
            'summarize_current_page' => $this->toolSummarizeCurrentPage($ctx),
            default => ['error' => 'Unknown tool'],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function toolSearchCustomers(CopilotContext $ctx, string $query): array
    {
        $q = Customer::where('business_id', $ctx->business->id);
        if ($query !== '') {
            $escaped = addcslashes(strtolower($query), '%_\\');
            $q->where(function ($sub) use ($escaped): void {
                $sub->whereRaw('LOWER(name) LIKE ?', ["%{$escaped}%"])
                    ->orWhereRaw('LOWER(COALESCE(company_name, \'\')) LIKE ?', ["%{$escaped}%"])
                    ->orWhereRaw('LOWER(COALESCE(email, \'\')) LIKE ?', ["%{$escaped}%"]);
            });
        }

        $rows = $q->latest('id')->limit(8)->get(['name', 'company_name', 'email', 'phone']);

        return [
            'count' => $rows->count(),
            'customers' => $rows->map(fn (Customer $c) => [
                'name' => $c->company_name ?: $c->name,
                'email' => $c->email,
                'phone' => $c->phone,
            ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function toolListRecentInvoices(CopilotContext $ctx, string $status): array
    {
        $q = Invoice::with('customer:id,name,company_name')
            ->where('business_id', $ctx->business->id)
            ->where('document_type', Invoice::DOC_INVOICE);

        if (in_array($status, [Invoice::STATUS_OVERDUE, Invoice::STATUS_SENT, Invoice::STATUS_PAID, Invoice::STATUS_DRAFT, Invoice::STATUS_PARTIAL], true)) {
            $q->where('status', $status);
        }

        $rows = $q->latest('id')->limit(8)->get(['invoice_number', 'customer_id', 'status', 'total_kobo', 'net_payable_kobo', 'paid_kobo', 'due_date']);

        return [
            'count' => $rows->count(),
            'invoices' => $rows->map(function (Invoice $inv): array {
                $payable = (int) ($inv->net_payable_kobo ?: $inv->total_kobo);
                $bal = max(0, $payable - (int) $inv->paid_kobo);

                return [
                    'invoice_number' => $inv->invoice_number,
                    'customer' => $inv->customer?->company_name ?: ($inv->customer?->name ?? 'Customer'),
                    'status' => $inv->status,
                    'total' => Money::formatNaira($payable),
                    'balance_due' => Money::formatNaira($bal),
                    'due_date' => $inv->due_date?->toDateString(),
                ];
            })->all(),
        ];
    }

    /**
     * Summarize the currently open TynBook page (and any record referenced in its URL), respecting RBAC.
     *
     * @return array<string, mixed>
     */
    private function toolSummarizeCurrentPage(CopilotContext $ctx): array
    {
        $rawPath = trim((string) ($ctx->currentPage ?? ''));
        if ($rawPath === '') {
            return ['page' => 'unknown', 'note' => 'No active page URL was provided by the client.'];
        }

        $path = '/'.ltrim((string) (parse_url($rawPath, PHP_URL_PATH) ?: $rawPath), '/');

        if (preg_match('#^/(invoices|quotes)/([A-Za-z0-9-]+)$#', $path, $m)) {
            if (! $ctx->hasPermission('invoices.view')) {
                return ['page' => $path, 'error' => 'Missing invoice viewing permission'];
            }
            $ref = $m[2];
            $invoice = Invoice::with(['customer:id,name,company_name', 'items'])
                ->where('business_id', $ctx->business->id)
                ->where(fn ($q) => $q->where('uuid', $ref)->orWhere('id', ctype_digit($ref) ? (int) $ref : -1))
                ->first();

            if (! $invoice) {
                return ['page' => $path, 'error' => 'Document not found in this workspace'];
            }

            $payable = (int) ($invoice->net_payable_kobo ?: $invoice->total_kobo);
            $bal = max(0, $payable - (int) $invoice->paid_kobo - (int) ($invoice->credit_note_total_kobo ?? 0));

            return [
                'page' => $path,
                'type' => $invoice->document_type,
                'invoice_number' => $invoice->invoice_number,
                'customer' => $invoice->customer?->company_name ?: ($invoice->customer?->name ?? 'Customer'),
                'status' => $invoice->status,
                'total' => Money::formatNaira($payable),
                'paid' => Money::formatNaira((int) $invoice->paid_kobo),
                'balance_due' => Money::formatNaira($bal),
                'due_date' => $invoice->due_date?->toDateString(),
                'items_count' => $invoice->items->count(),
            ];
        }

        if (preg_match('#^/customers/([A-Za-z0-9-]+)$#', $path, $m)) {
            if (! $ctx->hasPermission('customers.view')) {
                return ['page' => $path, 'error' => 'Missing customer viewing permission'];
            }
            $ref = $m[1];
            $customer = Customer::where('business_id', $ctx->business->id)
                ->where(fn ($q) => $q->where('uuid', $ref)->orWhere('id', ctype_digit($ref) ? (int) $ref : -1))
                ->first();

            if (! $customer) {
                return ['page' => $path, 'error' => 'Customer not found in this workspace'];
            }

            $openInvoices = Invoice::where('business_id', $ctx->business->id)
                ->where('customer_id', $customer->id)
                ->where('document_type', Invoice::DOC_INVOICE)
                ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE])
                ->get(['net_payable_kobo', 'total_kobo', 'paid_kobo', 'credit_note_total_kobo']);

            $openBalanceKobo = $openInvoices->sum(fn (Invoice $inv) => max(
                0,
                (int) ($inv->net_payable_kobo ?: $inv->total_kobo) - (int) $inv->paid_kobo - (int) ($inv->credit_note_total_kobo ?? 0)
            ));

            return [
                'page' => $path,
                'customer' => $customer->company_name ?: $customer->name,
                'email' => $customer->email,
                'phone' => $customer->phone,
                'open_invoices_count' => $openInvoices->count(),
                'open_balance' => Money::formatNaira((int) $openBalanceKobo),
            ];
        }

        $section = match (true) {
            str_starts_with($path, '/dashboard') => ($ctx->isModuleEnabled('invoicing') || $ctx->isModuleEnabled('payments')) && ($ctx->hasPermission('reports.view') || $ctx->hasPermission('invoices.view'))
                ? ['page' => $path, 'summary' => $this->answerRevenueAndOverview($ctx)->text]
                : ['page' => $path, 'error' => 'Missing dashboard viewing permission'],
            str_starts_with($path, '/debtors') => $ctx->isModuleEnabled('invoicing') && $ctx->hasPermission('invoices.view')
                ? ['page' => $path, 'summary' => $this->answerTopDebtors($ctx)->text]
                : ['page' => $path, 'error' => 'Missing invoice viewing permission'],
            str_starts_with($path, '/invoices') => $ctx->isModuleEnabled('invoicing') && $ctx->hasPermission('invoices.view')
                ? ['page' => $path, ...$this->toolListRecentInvoices($ctx, 'all')]
                : ['page' => $path, 'error' => 'Missing invoice viewing permission'],
            str_starts_with($path, '/customers') => $ctx->isModuleEnabled('customers') && $ctx->hasPermission('customers.view')
                ? ['page' => $path, ...$this->toolSearchCustomers($ctx, '')]
                : ['page' => $path, 'error' => 'Missing customer viewing permission'],
            default => null,
        };

        if ($section !== null) {
            return $section;
        }

        foreach ($this->navigationCatalog($ctx) as $topic) {
            if ($path === $topic['path'] || str_starts_with($path, $topic['path'].'/')) {
                return [
                    'page' => $path,
                    'title' => $topic['short_title'],
                    'description' => $topic['subtitle'],
                    'guidance' => $topic['answer'],
                ];
            }
        }

        return ['page' => $path, 'note' => 'Workspace page open; no additional structured summary available for this route.'];
    }

    /**
     * @return array{key: string, module: ?string, short_title: string, subtitle: string, keywords: list<string>, answer: string, path: string, cta: string}|null
     */
    private function matchNavigationTopic(string $lower, CopilotContext $ctx): ?array
    {
        $best = null;
        $bestScore = 0;

        foreach ($this->navigationCatalog($ctx) as $topic) {
            $hits = 0;
            foreach ($topic['keywords'] as $kw) {
                if (str_contains($lower, $kw)) {
                    $hits += strlen($kw) >= 6 ? 2 : 1;
                }
            }
            if ($hits > $bestScore) {
                $bestScore = $hits;
                $best = $topic;
            }
        }

        return $bestScore > 0 ? $best : null;
    }

    /**
     * @return list<array{key: string, module: ?string, short_title: string, subtitle: string, keywords: list<string>, answer: string, path: string, cta: string}>
     */
    private function navigationCatalog(CopilotContext $ctx): array
    {
        $hasNotifications = $ctx->isModuleEnabled('notifications');
        $hasPayments = $ctx->isModuleEnabled('payments');
        $hasInvoicing = $ctx->isModuleEnabled('invoicing');

        $allTopics = [
            [
                'key' => 'settings_bank_tax',
                'module' => null,
                'short_title' => 'Bank, Logo & Tax Settings',
                'subtitle' => 'Payout bank account, RC/TIN, logo, VAT & WHT defaults',
                'keywords' => ['bank account', 'account number', 'nuban', 'payout', 'logo', 'vat rate', 'wht', 'tax', 'rc number', 'tin ', 'business address', 'company profile', 'organization settings'],
                'answer' => 'Go to **Organization Settings** to update your business logo, RC/TIN numbers, default VAT/WHT rates, and the Nigerian bank account printed on your invoices.',
                'path' => '/settings',
                'cta' => 'Open Organization Settings',
            ],
            [
                'key' => 'integrations_gateways',
                'module' => ($hasPayments || $hasNotifications) ? null : '__none__',
                'short_title' => trim(($hasPayments ? 'Paystack & Flutterwave' : '').($hasPayments && $hasNotifications ? ' · ' : '').($hasNotifications ? 'WhatsApp & SMS' : '')),
                'subtitle' => trim(($hasPayments ? 'Connect payment gateways' : '').($hasPayments && $hasNotifications ? ' & ' : '').($hasNotifications ? 'WhatsApp API & SMS channels' : '')),
                'keywords' => array_values(array_filter([
                    $hasPayments ? 'paystack' : null,
                    $hasPayments ? 'flutterwave' : null,
                    $hasPayments ? 'payment gateway' : null,
                    $hasPayments ? 'online payment' : null,
                    $hasPayments ? 'card payment' : null,
                    $hasNotifications ? 'whatsapp api' : null,
                    $hasNotifications ? 'whatsapp reminder' : null,
                    $hasNotifications ? 'termii' : null,
                    $hasNotifications ? 'sms' : null,
                    $hasNotifications ? 'connect whatsapp' : null,
                    $hasNotifications ? 'delivery channel' : null,
                    'integration',
                ])),
                'answer' => 'Open **Integrations** to manage your active '.implode(' and ', array_filter([$hasPayments ? 'payment gateways (Paystack / Flutterwave)' : null, $hasNotifications ? 'WhatsApp Cloud API and Termii SMS channels' : null])).'.',
                'path' => '/integrations',
                'cta' => 'Open Integrations',
            ],
            [
                'key' => 'account_whatsapp_security',
                'module' => null,
                'short_title' => $hasNotifications ? 'Link Personal WhatsApp & 2FA' : 'Account & 2FA Security',
                'subtitle' => $hasNotifications ? 'Link your phone to Copilot, change password, or enable 2FA' : 'Change password, timezone, or enable 2FA',
                'keywords' => array_values(array_filter([
                    $hasNotifications ? 'link whatsapp' : null,
                    $hasNotifications ? 'my whatsapp' : null,
                    $hasNotifications ? 'whatsapp copilot' : null,
                    'otp', 'change password', 'reset password', '2fa', 'two-factor', 'authenticator', 'timezone', 'profile', 'active sessions', 'my account',
                ])),
                'answer' => $hasNotifications
                    ? 'Go to **My Account → Security** to link your personal WhatsApp number with a 6-digit code, update your password, or turn on Two-Factor Authentication (2FA).'
                    : 'Go to **My Account → Security** to update your password, timezone, or turn on Two-Factor Authentication (2FA).',
                'path' => '/account',
                'cta' => 'Open Account & Security',
            ],
            [
                'key' => 'templates_design',
                'module' => 'invoicing',
                'short_title' => 'Invoice Design & Branding',
                'subtitle' => 'Customize invoice layout, brand colors, and PDF styling',
                'keywords' => ['template', 'invoice design', 'invoice layout', 'pdf style', 'brand color', 'customize invoice', 'studio'],
                'answer' => 'You can customize how your invoices, quotes, and receipts look in **Template Studio** (accessible from the Invoices area or `/templates`).',
                'path' => '/templates',
                'cta' => 'Open Template Studio',
            ],
            [
                'key' => 'chasers_reminders',
                'module' => 'invoicing',
                'short_title' => 'Automated Reminders & Promises',
                'subtitle' => 'Follow-up rules, Promises to Pay & Payer Insights',
                'keywords' => ['reminder', 'chaser', 'promise to pay', 'payer insight', 'daily brief', 'morning brief', 'follow up', 'autochase', 'waterfall'],
                'answer' => 'Open **Payment Chasers** to configure automated pre-due and overdue follow-ups, track customer **Promises to Pay**, and review **Payer Insights**.',
                'path' => '/chasers',
                'cta' => 'Open Payment Chasers',
            ],
            [
                'key' => 'emails_alerts',
                'module' => 'notifications',
                'short_title' => 'Email Alerts & Event Toggles',
                'subtitle' => 'Turn individual email events and listeners on or off',
                'keywords' => ['email alert', 'email template', 'disable email', 'turn off email', 'event listener', 'notification email'],
                'answer' => 'Go to **Emails & Alerts** to preview transactional email templates and toggle individual event listeners on or off before emails are sent.',
                'path' => '/emails',
                'cta' => 'Open Emails & Alerts',
            ],
            [
                'key' => 'team_roles',
                'module' => null,
                'short_title' => 'Team Members & Permissions',
                'subtitle' => 'Invite staff and assign custom roles',
                'keywords' => ['invite', 'team', 'staff', 'colleague', 'role', 'permission', 'access control', 'member'],
                'answer' => 'Visit **Team & Roles** to invite colleagues by email, assign Owner/Admin/Finance/Sales roles, or customize granular permissions.',
                'path' => '/team',
                'cta' => 'Open Team & Roles',
            ],
            [
                'key' => 'billing_plans',
                'module' => 'subscription',
                'short_title' => 'Plan Upgrade & Quotas',
                'subtitle' => 'Check usage quotas or upgrade your subscription tier',
                'keywords' => ['upgrade', 'subscription', 'plan', 'quota', 'limit', 'billing', 'starter', 'growth', 'enterprise', 'storage limit'],
                'answer' => 'Go to **Billing & Plans** to see your monthly usage quotas or upgrade your subscription tier.',
                'path' => '/billing',
                'cta' => 'Open Billing & Plans',
            ],
            [
                'key' => 'invoices_create',
                'module' => 'invoicing',
                'short_title' => 'Create or Manage Invoices',
                'subtitle' => 'Build, schedule, send, or export invoices',
                'keywords' => ['where are my invoices', 'find invoice', 'recurring invoice', 'retainer', 'credit note', 'download pdf'],
                'answer' => 'Open **Invoices** to filter all drafts, sent, and overdue bills, download PDFs, or set up **Recurring Invoices** for repeat retainers.',
                'path' => '/invoices',
                'cta' => 'Open Invoices',
            ],
            [
                'key' => 'expenses_bills',
                'module' => 'finance',
                'short_title' => 'Expenses & Vendor Bills',
                'subtitle' => 'Track outgoing operating costs and supplier bills',
                'keywords' => ['expense', 'vendor bill', 'supplier', 'spend', 'cost', 'outgoing'],
                'answer' => 'You can record operating expenses and manage recurring supplier bills under **Expenses** and **Bills** in the Finance section.',
                'path' => '/expenses',
                'cta' => 'Open Expenses',
            ],
            [
                'key' => 'document_vault',
                'module' => 'documents',
                'short_title' => 'Document Vault',
                'subtitle' => 'Store receipts, contracts, spreadsheets, and images securely',
                'keywords' => ['vault', 'upload file', 'store document', 'contract', 'attachment', 'folder'],
                'answer' => 'Use **Document Vault** to upload, organize, and preview contracts, tax certificates, spreadsheets, and supporting images.',
                'path' => '/documents',
                'cta' => 'Open Document Vault',
            ],
            [
                'key' => 'reports_export',
                'module' => $hasInvoicing ? null : '__none__',
                'short_title' => 'Financial Reports & Data Export',
                'subtitle' => 'Aging, VAT/WHT tax summaries & full data export',
                'keywords' => ['report', 'export', 'csv', 'excel', 'analytics', 'aging', 'debtor', 'audit log', 'backup', 'data ownership'],
                'answer' => 'Check **Reports** for VAT/WHT summaries and receivables aging, or **Data Ownership** to export a full archive of your workspace records.',
                'path' => '/reports',
                'cta' => 'Open Reports',
            ],
        ];

        return array_values(array_filter($allTopics, function (array $topic) use ($ctx): bool {
            $mod = $topic['module'];
            if ($mod === '__none__') {
                return false;
            }

            return $mod === null || $ctx->isModuleEnabled($mod);
        }));
    }

    private function filterKnowledgeBase(string $raw, CopilotContext $ctx): string
    {
        if ($raw === '') {
            return '';
        }

        $hasDocs = $ctx->isModuleEnabled('documents');
        $hasOps = $ctx->isModuleEnabled('operations');
        $hasNotifications = $ctx->isModuleEnabled('notifications');
        $hasPayments = $ctx->isModuleEnabled('payments');
        $hasSubs = $ctx->isModuleEnabled('subscription');
        $hasFinance = $ctx->isModuleEnabled('finance');

        $lines = preg_split('/\R/', $raw) ?: [];
        $filtered = [];

        foreach ($lines as $line) {
            $lower = strtolower($line);
            if (! $hasDocs && (str_contains($lower, 'document vault') || str_contains($lower, 'vault storage'))) {
                continue;
            }
            if (! $hasOps && str_contains($lower, 'approval workflows')) {
                continue;
            }
            if (! $hasNotifications && (str_contains($lower, 'whatsapp') || str_contains($lower, 'termii') || str_contains($lower, 'sms chaser'))) {
                continue;
            }
            if (! $hasPayments && (str_contains($lower, 'paystack') || str_contains($lower, 'flutterwave') || str_contains($lower, 'bank transfer'))) {
                continue;
            }
            if (! $hasSubs && (str_contains($lower, 'billing & plans') || str_contains($lower, '/billing') || str_contains($lower, 'pricing, plans'))) {
                continue;
            }
            if (! $hasFinance && (str_contains($lower, 'expenses') || str_contains($lower, '/expenses'))) {
                continue;
            }
            $filtered[] = $line;
        }

        return implode("\n", $filtered);
    }

    private function answerProactiveBriefing(CopilotContext $ctx): CopilotReply
    {
        $insights = $this->ledgerIntelligence->getProactiveInsights($ctx->business, $ctx->permissions);

        if ($insights === []) {
            return new CopilotReply(
                text: "Everything in {$ctx->business->name} looks caught up — no overdue invoices, due-soon reminders, or pending payment verifications right now.",
                intent: 'workspace_proactive_briefing',
                structuredPayload: ['insights' => []],
            );
        }

        $lines = array_map(
            fn (array $item): string => "• **{$item['title']}** — {$item['summary']}",
            $insights
        );

        $listItems = array_map(
            fn (array $item): array => [
                'id' => "nav:{$item['route']}",
                'title' => (string) $item['title'],
                'description' => (string) $item['summary'],
            ],
            $insights
        );

        return new CopilotReply(
            text: "Here is what needs attention in **{$ctx->business->name}** right now:\n\n".implode("\n", $lines),
            intent: 'workspace_proactive_briefing',
            listTitle: 'Recommended Actions',
            listItems: $listItems,
            structuredPayload: ['insights' => $insights],
        );
    }
}
