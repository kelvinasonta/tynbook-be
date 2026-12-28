<?php

namespace Modules\Customers\Copilot;

use Modules\Customers\Actions\CreateCustomerAction;
use Modules\Customers\Data\CustomerData;
use Modules\Customers\Models\Customer;
use Modules\Shared\Copilot\Contracts\CopilotSkill;
use Modules\Shared\Copilot\CopilotContext;
use Modules\Shared\Copilot\CopilotReply;
use Modules\Assistant\Services\AiGatewayService;
use Modules\Finance\Services\LedgerIntelligenceService;
use Modules\Shared\Services\Money;
use Modules\Shared\Support\SecurityHelpers;

class CustomersCopilotSkill implements CopilotSkill
{
    public function __construct(
        private readonly CreateCustomerAction $createCustomer,
        private readonly LedgerIntelligenceService $ledgerIntelligence,
        private readonly AiGatewayService $ai,
    ) {}

    public function key(): string
    {
        return 'customers';
    }

    public function requiredModule(): ?string
    {
        return 'customers';
    }

    public function label(): string
    {
        return 'Customers & Credit Risk';
    }

    public function intentDescription(): string
    {
        return 'Create new customer profiles ("add customer Acme Ltd"), look up customer details, or check a customer credit risk score and overdue balance.';
    }

    public function commands(): array
    {
        return ['new customer', 'add customer', 'credit risk', 'debtor risk'];
    }

    public function actionPrefixes(): array
    {
        return ['copilot:customers:'];
    }

    public function menuButtons(CopilotContext $ctx): array
    {
        return [];
    }

    public function promptExamples(CopilotContext $ctx): array
    {
        $examples = [];
        if ($ctx->hasPermission('customers.create')) {
            $examples[] = '"Add customer Zenith Logistics, billing@zenith.ng"';
        }
        if ($ctx->hasPermission('customers.view')) {
            $examples[] = '"Check credit risk for Dangote"';
        }

        return $examples;
    }

    public function keywordScore(string $prompt): int
    {
        $lower = strtolower(trim($prompt));
        $score = 0;

        if (preg_match('/\b(add|create|new|register|save)\s+(a\s+)?(customer|client)\b/i', $lower)) {
            $score += 75;
        }
        if (preg_match('/\b(credit\s*risk|risk\s*score|risk\s*summary|customer\s*balance|how\s*much\s*does)\b/i', $lower)) {
            $score += 60;
        }

        return min(100, $score);
    }

    public function handleCommand(string $command, CopilotContext $ctx): ?CopilotReply
    {
        if (in_array($command, ['new customer', 'add customer'], true)) {
            return $this->promptForCustomerDetails($ctx);
        }

        return $this->showTopCustomerRisks($ctx);
    }

    public function handleAction(string $actionId, CopilotContext $ctx): ?CopilotReply
    {
        if ($actionId === 'copilot:customers:cancel') {
            return new CopilotReply(
                text: 'Customer draft cancelled.',
                state: CopilotContext::STATE_IDLE,
                persistActiveSkill: false,
            );
        }

        if ($actionId === 'copilot:customers:confirm') {
            if (! $ctx->hasPermission('customers.create')) {
                return new CopilotReply(
                    text: 'You do not have permission to create customers in this workspace.',
                );
            }

            $draft = is_array($ctx->contextJson['customer_draft'] ?? null)
                ? $ctx->contextJson['customer_draft']
                : null;

            if (! $draft || empty($draft['name'])) {
                return new CopilotReply(
                    text: 'Your customer draft expired. Tell me the customer name and email to start again.',
                );
            }

            $customer = $this->createCustomer->execute(
                $ctx->business,
                $ctx->user,
                new CustomerData([
                    'name' => (string) $draft['name'],
                    'company_name' => $draft['company_name'] ?? null,
                    'email' => $draft['email'] ?? null,
                    'phone' => $draft['phone'] ?? null,
                    'payment_terms_days' => (int) ($draft['payment_terms_days'] ?? 14),
                    'customer_type' => 'business',
                ]),
            );

            $display = $customer->company_name ?: $customer->name;

            return new CopilotReply(
                text: "Customer *{$display}* has been created.",
                state: CopilotContext::STATE_IDLE,
                structuredPayload: [
                    'kind' => 'navigation',
                    'nav_links' => [[
                        'label' => "Open {$display}",
                        'url' => "/customers/{$customer->uuid}",
                        'description' => $customer->email ?: 'Customer profile ready for invoicing',
                    ]],
                    'follow_ups' => [
                        "Invoice {$display}",
                        'Show top overdue debtors',
                    ],
                ],
            );
        }

        return null;
    }

    public function handleContinuation(string $text, CopilotContext $ctx): ?CopilotReply
    {
        if ($ctx->sessionIntent === 'create_customer') {
            return $this->buildCustomerConfirmation($text, $ctx);
        }

        return null;
    }

    public function handlePrompt(string $prompt, CopilotContext $ctx): ?CopilotReply
    {
        $lower = strtolower(trim($prompt));

        if (preg_match('/\b(add|create|new|register|save)\s+(a\s+)?(customer|client)\b/i', $lower)) {
            return $this->buildCustomerConfirmation($prompt, $ctx);
        }

        return $this->lookupCustomerRisk($prompt, $ctx);
    }

    private function promptForCustomerDetails(CopilotContext $ctx): CopilotReply
    {
        if (! $ctx->hasPermission('customers.create')) {
            return new CopilotReply(text: 'You do not have permission to create customers in this workspace.');
        }

        return new CopilotReply(
            text: "Tell me the customer's details in one line (e.g., *Apex Supplies Ltd, billing@apex.ng, +2348031234567*).",
            state: CopilotContext::STATE_AWAITING_MISSING_FIELDS,
            intent: 'create_customer',
            persistActiveSkill: true,
        );
    }

    private function buildCustomerConfirmation(string $prompt, CopilotContext $ctx): CopilotReply
    {
        if (! $ctx->hasPermission('customers.create')) {
            return new CopilotReply(text: 'You do not have permission to create customers in this workspace.');
        }

        $parsed = $this->extractCustomerFields($prompt);
        if ($parsed['name'] === '') {
            return $this->promptForCustomerDetails($ctx);
        }

        $summaryLines = [
            "Confirm new customer for *{$ctx->business->name}*:",
            "• Name: *{$parsed['name']}*",
            $parsed['email'] ? "• Email: {$parsed['email']}" : '• Email: Not provided',
            $parsed['phone'] ? "• Phone: {$parsed['phone']}" : '• Phone: Not provided',
            "• Terms: Net {$parsed['payment_terms_days']} days",
        ];

        return new CopilotReply(
            text: implode("\n", $summaryLines),
            state: CopilotContext::STATE_AWAITING_CONFIRMATION,
            intent: 'create_customer',
            context: ['customer_draft' => $parsed],
            buttons: [
                ['id' => 'copilot:customers:confirm', 'title' => 'Confirm & Create'],
                ['id' => 'copilot:customers:cancel', 'title' => 'Cancel'],
            ],
            persistActiveSkill: true,
        );
    }

    private function lookupCustomerRisk(string $prompt, CopilotContext $ctx): CopilotReply
    {
        if (! $ctx->hasPermission('customers.view') && ! $ctx->hasPermission('invoices.view')) {
            return new CopilotReply(text: 'You do not have permission to view customer records in this workspace.');
        }

        $cleaned = trim((string) preg_replace('/\b(check|show|get|what is|credit|risk|score|summary|balance|for|of|customer|client|does|owe|me)\b/i', ' ', $prompt));
        $cleaned = trim(preg_replace('/\s+/', ' ', $cleaned) ?? '');

        if ($cleaned === '') {
            return $this->showTopCustomerRisks($ctx);
        }

        $pattern = '%'.mb_strtolower(SecurityHelpers::escapeLike($cleaned, '!')).'%';
        $customer = Customer::where('business_id', $ctx->business->id)
            ->where(function ($q) use ($pattern): void {
                $q->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(COALESCE(company_name, '')) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(COALESCE(email, '')) LIKE ? ESCAPE '!'", [$pattern]);
            })
            ->first();

        if (! $customer) {
            return new CopilotReply(
                text: "I couldn't find a customer matching \"{$cleaned}\" in *{$ctx->business->name}*.",
                structuredPayload: [
                    'kind' => 'navigation',
                    'nav_links' => [[
                        'label' => 'Browse Customers',
                        'url' => '/customers',
                        'description' => 'View all customer profiles',
                    ]],
                    'follow_ups' => ["Add customer {$cleaned}"],
                ],
            );
        }

        $risk = $this->ledgerIntelligence->getCustomerRiskSummary($ctx->business, $customer->id);
        $display = $customer->company_name ?: $customer->name;
        $outstanding = Money::format((int) ($risk['outstanding_kobo'] ?? 0), $ctx->business->currency ?: 'NGN');
        $overdue = Money::format((int) ($risk['overdue_kobo'] ?? 0), $ctx->business->currency ?: 'NGN');
        $tier = strtoupper((string) ($risk['risk_tier'] ?? 'low'));

        return new CopilotReply(
            text: "*{$display}* — Risk: *{$tier}*\n• Outstanding: {$outstanding}\n• Overdue: {$overdue} ({$risk['overdue_invoices_count']} overdue invoice(s))",
            structuredPayload: [
                'kind' => 'navigation',
                'nav_links' => [[
                    'label' => "Open {$display}",
                    'url' => "/customers/{$customer->uuid}",
                    'description' => "Credit risk: {$tier}",
                ]],
                'follow_ups' => [
                    "Invoice {$display}",
                    'Show overdue invoices',
                ],
            ],
        );
    }

    private function showTopCustomerRisks(CopilotContext $ctx): CopilotReply
    {
        if (! $ctx->hasPermission('customers.view') && ! $ctx->hasPermission('invoices.view')) {
            return new CopilotReply(text: 'You do not have permission to view debtor records in this workspace.');
        }

        $snapshot = $this->ledgerIntelligence->getReceivablesSnapshot($ctx->business);
        $top = array_slice($snapshot['top_debtors'] ?? [], 0, 5);

        if ($top === []) {
            return new CopilotReply(text: "Great news — no customers have overdue balances in *{$ctx->business->name}* right now.");
        }

        $lines = ["*Top Overdue Debtors — {$ctx->business->name}*"];
        foreach ($top as $row) {
            $amt = Money::format((int) ($row['overdue_kobo'] ?? 0), $ctx->business->currency ?: 'NGN');
            $lines[] = "• {$row['customer_name']}: {$amt}";
        }

        return new CopilotReply(
            text: implode("\n", $lines),
            structuredPayload: [
                'kind' => 'navigation',
                'nav_links' => [[
                    'label' => 'Open Debtor Ledger',
                    'url' => '/debtors',
                    'description' => 'Full aging breakdown and statements',
                ]],
            ],
        );
    }

    /**
     * @return array{name: string, company_name: ?string, email: ?string, phone: ?string, payment_terms_days: int}
     */
    private function extractCustomerFields(string $prompt): array
    {
        if ($this->ai->hasExternalProvider()) {
            $system = 'Extract customer details from the user message. Return ONLY JSON: '
                .'{"name":"string","company_name":"string|null","email":"string|null","phone":"string|null","payment_terms_days":14}';
            $res = $this->ai->generateJson($system, $prompt, ['tier' => AiGatewayService::TIER_FREE]);
            $data = is_array($res['data'] ?? null) ? $res['data'] : [];
            $name = trim((string) ($data['name'] ?? ''));
            if ($name !== '') {
                return [
                    'name' => $name,
                    'company_name' => ! empty($data['company_name']) ? trim((string) $data['company_name']) : $name,
                    'email' => ! empty($data['email']) ? trim((string) $data['email']) : null,
                    'phone' => ! empty($data['phone']) ? trim((string) $data['phone']) : null,
                    'payment_terms_days' => max(0, min(365, (int) ($data['payment_terms_days'] ?? 14))),
                ];
            }
        }

        $email = null;
        if (preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $prompt, $m)) {
            $email = $m[0];
        }

        $phone = null;
        if (preg_match('/\+?\d[\d\s-]{7,15}\d/', $prompt, $m)) {
            $phone = preg_replace('/\s+/', '', $m[0]) ?: $m[0];
        }

        $clean = preg_replace('/\b(add|create|new|register|save)\s+(a\s+)?(customer|client)\b/i', '', $prompt) ?? $prompt;
        if ($email) {
            $clean = str_replace($email, '', $clean);
        }
        if ($phone) {
            $clean = str_replace($phone, '', $clean);
        }
        $name = trim($clean, " ,:-\t\n\r");

        return [
            'name' => $name,
            'company_name' => $name !== '' ? $name : null,
            'email' => $email,
            'phone' => $phone,
            'payment_terms_days' => 14,
        ];
    }
}
