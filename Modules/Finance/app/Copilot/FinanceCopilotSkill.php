<?php

namespace Modules\Finance\Copilot;

use Modules\Finance\Actions\CreateExpenseAction;
use Modules\Shared\Copilot\Contracts\CopilotSkill;
use Modules\Shared\Copilot\CopilotContext;
use Modules\Shared\Copilot\CopilotReply;
use Modules\Finance\Models\Expense;
use Modules\Assistant\Services\AiGatewayService;
use Modules\Shared\Services\Money;

class FinanceCopilotSkill implements CopilotSkill
{
    public function __construct(
        private readonly CreateExpenseAction $createExpense,
        private readonly AiGatewayService $ai,
    ) {}

    public function key(): string
    {
        return 'finance';
    }

    public function requiredModule(): ?string
    {
        return 'finance';
    }

    public function label(): string
    {
        return 'Expenses, Bills & Cashflow';
    }

    public function intentDescription(): string
    {
        return 'Record operating expenses ("log expense 15000 for internet"), summarize monthly expenses, or check unpaid vendor bills.';
    }

    public function commands(): array
    {
        return ['expenses', 'bills', 'log expense', 'record expense'];
    }

    public function actionPrefixes(): array
    {
        return ['copilot:finance:'];
    }

    public function menuButtons(CopilotContext $ctx): array
    {
        return [];
    }

    public function promptExamples(CopilotContext $ctx): array
    {
        if (! $ctx->isModuleEnabled('finance')) {
            return [];
        }

        $examples = [];
        if ($ctx->hasPermission('expenses.create')) {
            $examples[] = '"Log expense ₦25,000 for office diesel"';
        }

        return $examples;
    }

    public function keywordScore(string $prompt): int
    {
        $lower = strtolower(trim($prompt));
        $score = 0;

        if (preg_match('/\b(log|record|add|create)\s+(an?\s+)?expense\b/i', $lower)) {
            $score += 75;
        }
        if (preg_match('/\b(unpaid\s*bills?|vendor\s*bills?|my\s*expenses?|monthly\s*expenses?)\b/i', $lower)) {
            $score += 65;
        }

        return min(100, $score);
    }

    public function handleCommand(string $command, CopilotContext $ctx): ?CopilotReply
    {
        if (! $ctx->isModuleEnabled('finance')) {
            return null;
        }

        if (in_array($command, ['log expense', 'record expense'], true)) {
            return $this->promptForExpenseDetails($ctx);
        }

        if ($command === 'bills') {
            return $this->summarizeBills($ctx);
        }

        return $this->summarizeExpenses($ctx);
    }

    public function handleAction(string $actionId, CopilotContext $ctx): ?CopilotReply
    {
        if (! $ctx->isModuleEnabled('finance')) {
            return null;
        }

        if ($actionId === 'copilot:finance:cancel') {
            return new CopilotReply(
                text: 'Expense entry cancelled.',
                state: CopilotContext::STATE_IDLE,
                persistActiveSkill: false,
            );
        }

        if ($actionId === 'copilot:finance:confirm_expense') {
            if (! $ctx->isModuleEnabled('finance') || ! $ctx->hasPermission('expenses.create')) {
                return new CopilotReply(text: 'You do not have permission to record expenses in this workspace.');
            }

            $draft = is_array($ctx->contextJson['expense_draft'] ?? null)
                ? $ctx->contextJson['expense_draft']
                : null;

            if (! $draft || empty($draft['amount_kobo'])) {
                return new CopilotReply(text: 'Your expense draft expired. Tell me the amount and description to log it again.');
            }

            $result = $this->createExpense->execute(
                $ctx->business,
                $ctx->user,
                [
                    'description' => (string) $draft['description'],
                    'category' => (string) ($draft['category'] ?? 'Operating Expense'),
                    'amount_kobo' => (int) $draft['amount_kobo'],
                    'expense_date' => now()->toDateString(),
                    'payment_method' => 'bank_transfer',
                ],
                $ctx->ipAddress,
            );

            $amt = Money::format((int) $draft['amount_kobo'], $ctx->business->currency ?: 'NGN');
            $needsApproval = $result['approval_request'] !== null;

            return new CopilotReply(
                text: $needsApproval
                    ? "Expense of *{$amt}* for *{$draft['description']}* logged and routed for approval."
                    : "Expense of *{$amt}* for *{$draft['description']}* recorded.",
                state: CopilotContext::STATE_IDLE,
                structuredPayload: [
                    'kind' => 'navigation',
                    'nav_links' => [[
                        'label' => 'Open Expenses',
                        'url' => '/expenses',
                        'description' => 'View all recorded operating expenses',
                    ]],
                ],
            );
        }

        return null;
    }

    public function handleContinuation(string $text, CopilotContext $ctx): ?CopilotReply
    {
        if (! $ctx->isModuleEnabled('finance')) {
            return null;
        }

        if ($ctx->sessionIntent === 'create_expense') {
            return $this->buildExpenseConfirmation($text, $ctx);
        }

        return null;
    }

    public function handlePrompt(string $prompt, CopilotContext $ctx): ?CopilotReply
    {
        if (! $ctx->isModuleEnabled('finance')) {
            return null;
        }

        $lower = strtolower(trim($prompt));
        if (preg_match('/\b(log|record|add|create)\s+(an?\s+)?expense\b/i', $lower)) {
            return $this->buildExpenseConfirmation($prompt, $ctx);
        }
        if (str_contains($lower, 'bill')) {
            return $this->summarizeBills($ctx);
        }

        return $this->summarizeExpenses($ctx);
    }

    private function promptForExpenseDetails(CopilotContext $ctx): CopilotReply
    {
        if (! $ctx->hasPermission('expenses.create')) {
            return new CopilotReply(text: 'You do not have permission to record expenses in this workspace.');
        }

        return new CopilotReply(
            text: 'Tell me the amount and what it was for (e.g., *₦25,000 for office diesel*).',
            state: CopilotContext::STATE_AWAITING_MISSING_FIELDS,
            intent: 'create_expense',
            persistActiveSkill: true,
        );
    }

    private function buildExpenseConfirmation(string $prompt, CopilotContext $ctx): CopilotReply
    {
        if (! $ctx->hasPermission('expenses.create')) {
            return new CopilotReply(text: 'You do not have permission to record expenses in this workspace.');
        }

        $parsed = $this->extractExpenseFields($prompt);
        if ($parsed['amount_kobo'] <= 0 || $parsed['description'] === '') {
            return $this->promptForExpenseDetails($ctx);
        }

        $amt = Money::format($parsed['amount_kobo'], $ctx->business->currency ?: 'NGN');

        return new CopilotReply(
            text: "Confirm new expense for *{$ctx->business->name}*:\n• Description: *{$parsed['description']}*\n• Category: {$parsed['category']}\n• Amount: *{$amt}*",
            state: CopilotContext::STATE_AWAITING_CONFIRMATION,
            intent: 'create_expense',
            context: ['expense_draft' => $parsed],
            buttons: [
                ['id' => 'copilot:finance:confirm_expense', 'title' => 'Confirm & Record'],
                ['id' => 'copilot:finance:cancel', 'title' => 'Cancel'],
            ],
            persistActiveSkill: true,
        );
    }

    private function summarizeExpenses(CopilotContext $ctx): CopilotReply
    {
        if (! $ctx->hasPermission('expenses.view')) {
            return new CopilotReply(text: 'You do not have permission to view expenses in this workspace.');
        }

        $monthStart = now()->startOfMonth()->toDateString();
        $totalKobo = (int) Expense::where('expense_date', '>=', $monthStart)->sum('amount_kobo');
        $count = Expense::where('expense_date', '>=', $monthStart)->count();
        $formatted = Money::format($totalKobo, $ctx->business->currency ?: 'NGN');

        return new CopilotReply(
            text: "*This Month's Operating Expenses*: *{$formatted}* across {$count} recorded expense(s).",
            structuredPayload: [
                'kind' => 'navigation',
                'nav_links' => [[
                    'label' => 'Open Expenses',
                    'url' => '/expenses',
                    'description' => 'Review and categorize expenses',
                ]],
            ],
        );
    }

    private function summarizeBills(CopilotContext $ctx): CopilotReply
    {
        if (! $ctx->hasPermission('bills.view')) {
            return new CopilotReply(text: 'You do not have permission to view vendor bills in this workspace.');
        }

        $agg = Expense::where('entry_type', 'bill')
            ->whereIn('status', [Expense::STATUS_DRAFT, Expense::STATUS_PENDING, Expense::STATUS_APPROVED])
            ->selectRaw('COUNT(*) as bills_count, COALESCE(SUM(amount_kobo), 0) as total_due_kobo')
            ->first();
        $billsCount = (int) ($agg->bills_count ?? 0);
        $totalDue = (int) ($agg->total_due_kobo ?? 0);
        $formatted = Money::format($totalDue, $ctx->business->currency ?: 'NGN');

        return new CopilotReply(
            text: "*Open Vendor Bills*: {$billsCount} bill(s) totaling *{$formatted}*.",
            structuredPayload: [
                'kind' => 'navigation',
                'nav_links' => [[
                    'label' => 'Open Vendor Bills',
                    'url' => '/bills',
                    'description' => 'Schedule or settle supplier payables',
                ]],
            ],
        );
    }

    /**
     * @return array{description: string, category: string, amount_kobo: int}
     */
    private function extractExpenseFields(string $prompt): array
    {
        if ($this->ai->hasExternalProvider()) {
            $system = 'Extract expense details from the message. Amount should be in Naira (numeric). Return ONLY JSON: '
                .'{"description":"string","category":"string","amount_naira":0}';
            $res = $this->ai->generateJson($system, $prompt, ['tier' => AiGatewayService::TIER_FREE]);
            $data = is_array($res['data'] ?? null) ? $res['data'] : [];
            $amountNaira = (float) ($data['amount_naira'] ?? 0);
            $desc = trim((string) ($data['description'] ?? ''));
            if ($amountNaira > 0 && $desc !== '') {
                return [
                    'description' => $desc,
                    'category' => trim((string) ($data['category'] ?? 'Operating Expense')) ?: 'Operating Expense',
                    'amount_kobo' => Money::toKobo($amountNaira),
                ];
            }
        }

        $amountKobo = 0;
        if (preg_match('/(?:₦|NGN)?\s*([\d,]+(?:\.\d{1,2})?)/i', $prompt, $m)) {
            $raw = (float) str_replace(',', '', $m[1]);
            if ($raw > 0) {
                $amountKobo = Money::toKobo($raw);
            }
            $desc = trim((string) str_replace($m[0], '', $prompt));
        } else {
            $desc = $prompt;
        }

        $desc = trim((string) preg_replace('/\b(log|record|add|create)\s+(an?\s+)?expense\s*(of|for)?\b/i', '', $desc), " ,:-\t\n\r");
        $desc = trim((string) preg_replace('/^(for|on)\s+/i', '', $desc));

        return [
            'description' => $desc,
            'category' => 'Operating Expense',
            'amount_kobo' => $amountKobo,
        ];
    }
}
