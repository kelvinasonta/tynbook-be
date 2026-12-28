<?php

namespace Modules\Payments\Copilot;

use Modules\Payments\Actions\VerifyPaymentAction;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\Receipt;
use Modules\Shared\Copilot\Contracts\CopilotSkill;
use Modules\Shared\Copilot\CopilotContext;
use Modules\Shared\Copilot\CopilotReply;
use Modules\Shared\Services\Money;

class CollectionsCopilotSkill implements CopilotSkill
{
    public function __construct(
        private readonly VerifyPaymentAction $verifyPayment,
    ) {}

    public function key(): string
    {
        return 'collections';
    }

    public function requiredModule(): ?string
    {
        return 'payments';
    }

    public function label(): string
    {
        return 'Payments, Transfer Proofs & Receipts';
    }

    public function intentDescription(): string
    {
        return 'Review or verify pending bank transfer proofs, inspect recent payments, or list issued payment receipts.';
    }

    public function commands(): array
    {
        return ['proofs', 'verifications', 'receipts'];
    }

    public function actionPrefixes(): array
    {
        return ['copilot:collections:'];
    }

    public function menuButtons(CopilotContext $ctx): array
    {
        return [];
    }

    public function promptExamples(CopilotContext $ctx): array
    {
        $examples = [];
        if ($ctx->hasPermission('payments.approve') || $ctx->hasPermission('payments.view')) {
            $examples[] = '"Show pending transfer proofs"';
        }

        return $examples;
    }

    public function keywordScore(string $prompt): int
    {
        $lower = strtolower(trim($prompt));
        $score = 0;

        if (preg_match('/\b(transfer\s*proof|pending\s*proof|verify\s*payment|confirm\s*transfer|unverified\s*payment)\b/i', $lower)) {
            $score += 75;
        }
        if (preg_match('/\b(recent\s*receipts?|list\s*receipts?|show\s*receipts?)\b/i', $lower)) {
            $score += 65;
        }

        return min(100, $score);
    }

    public function handleCommand(string $command, CopilotContext $ctx): ?CopilotReply
    {
        if ($command === 'receipts') {
            return $this->listRecentReceipts($ctx);
        }

        return $this->listPendingProofs($ctx);
    }

    public function handleAction(string $actionId, CopilotContext $ctx): ?CopilotReply
    {
        if ($actionId === 'copilot:collections:cancel') {
            return new CopilotReply(
                text: 'Payment verification cancelled.',
                state: CopilotContext::STATE_IDLE,
                persistActiveSkill: false,
            );
        }

        if (preg_match('/^copilot:collections:review:(\d+)$/', $actionId, $m)) {
            return $this->promptVerifyConfirmation((int) $m[1], $ctx);
        }

        if (preg_match('/^copilot:collections:exec:(\d+):(approve|reject)$/', $actionId, $m)) {
            return $this->executeVerification((int) $m[1], $m[2] === 'approve', $ctx);
        }

        return null;
    }

    public function handleContinuation(string $text, CopilotContext $ctx): ?CopilotReply
    {
        return null;
    }

    public function handlePrompt(string $prompt, CopilotContext $ctx): ?CopilotReply
    {
        $lower = strtolower(trim($prompt));
        if (str_contains($lower, 'receipt')) {
            return $this->listRecentReceipts($ctx);
        }

        return $this->listPendingProofs($ctx);
    }

    private function listPendingProofs(CopilotContext $ctx): CopilotReply
    {
        if (! $ctx->hasPermission('payments.view') && ! $ctx->hasPermission('payments.approve')) {
            return new CopilotReply(text: 'You do not have permission to view payment verifications in this workspace.');
        }

        $pending = Payment::where('business_id', $ctx->business->id)
            ->where('status', 'pending_verification')
            ->with(['invoice:id,uuid,invoice_number', 'customer:id,name,company_name'])
            ->latest('id')
            ->limit(5)
            ->get();

        if ($pending->isEmpty()) {
            return new CopilotReply(
                text: "Inbox clear — no pending bank transfer proofs waiting in *{$ctx->business->name}*.",
                structuredPayload: [
                    'kind' => 'navigation',
                    'nav_links' => [[
                        'label' => 'Open Payments Ledger',
                        'url' => '/payments',
                        'description' => 'View all confirmed and pending inflows',
                    ]],
                ],
            );
        }

        $currency = $ctx->business->currency ?: 'NGN';
        $lines = ["*Pending Bank Transfer Proofs ({$pending->count()})*"];
        $buttons = [];

        foreach ($pending as $p) {
            $amt = Money::format((int) $p->amount_kobo, $currency);
            $invNum = $p->invoice?->invoice_number ?? "Invoice #{$p->invoice_id}";
            $payer = $p->payer_name ?: ($p->customer?->company_name ?: $p->customer?->name ?: 'Customer');
            $lines[] = "• *{$amt}* — {$invNum} ({$payer})";
            if ($ctx->hasPermission('payments.approve') && count($buttons) < 3) {
                $buttons[] = [
                    'id' => "copilot:collections:review:{$p->id}",
                    'title' => "Review {$invNum}",
                ];
            }
        }

        return new CopilotReply(
            text: implode("\n", $lines),
            buttons: $buttons,
            structuredPayload: [
                'kind' => 'navigation',
                'nav_links' => [[
                    'label' => 'Open Payment Reconciliation',
                    'url' => '/payments',
                    'description' => 'Inspect transfer proof images and approve',
                ]],
            ],
        );
    }

    private function promptVerifyConfirmation(int $paymentId, CopilotContext $ctx): CopilotReply
    {
        if (! $ctx->hasPermission('payments.approve')) {
            return new CopilotReply(text: 'You do not have permission to verify payments in this workspace.');
        }

        $payment = Payment::where('business_id', $ctx->business->id)
            ->with(['invoice:id,uuid,invoice_number', 'customer:id,name,company_name'])
            ->find($paymentId);

        if (! $payment || $payment->status !== 'pending_verification') {
            return new CopilotReply(text: 'This payment proof is no longer pending verification.');
        }

        $amt = Money::format((int) $payment->amount_kobo, $ctx->business->currency ?: 'NGN');
        $invNum = $payment->invoice?->invoice_number ?? "Invoice #{$payment->invoice_id}";
        $payer = $payment->payer_name ?: ($payment->customer?->company_name ?: $payment->customer?->name ?: 'Customer');

        return new CopilotReply(
            text: "Confirm verification for *{$amt}* on *{$invNum}*?\n• Payer: {$payer}\n• Ref: ".($payment->reference ?: 'N/A'),
            state: CopilotContext::STATE_AWAITING_CONFIRMATION,
            intent: 'verify_payment',
            buttons: [
                ['id' => "copilot:collections:exec:{$payment->id}:approve", 'title' => 'Confirm & Issue Receipt'],
                ['id' => "copilot:collections:exec:{$payment->id}:reject", 'title' => 'Reject Proof'],
                ['id' => 'copilot:collections:cancel', 'title' => 'Cancel'],
            ],
            persistActiveSkill: true,
        );
    }

    private function executeVerification(int $paymentId, bool $approve, CopilotContext $ctx): CopilotReply
    {
        if (! $ctx->hasPermission('payments.approve')) {
            return new CopilotReply(text: 'You do not have permission to verify payments in this workspace.');
        }

        $payment = Payment::where('business_id', $ctx->business->id)->find($paymentId);
        if (! $payment || $payment->status !== 'pending_verification') {
            return new CopilotReply(text: 'This payment proof has already been processed.');
        }

        $this->verifyPayment->execute(
            $ctx->business,
            $payment,
            $ctx->user,
            $approve,
            config('app.frontend_url', url('/')),
            $ctx->ipAddress,
        );

        return new CopilotReply(
            text: $approve
                ? 'Payment confirmed and official receipt issued.'
                : 'Bank transfer proof rejected.',
            state: CopilotContext::STATE_IDLE,
            structuredPayload: [
                'kind' => 'navigation',
                'nav_links' => [[
                    'label' => $approve ? 'View Receipts' : 'Open Payments',
                    'url' => $approve ? '/receipts' : '/payments',
                    'description' => $approve ? 'Download or share issued receipt' : 'View payment ledger',
                ]],
            ],
        );
    }

    private function listRecentReceipts(CopilotContext $ctx): CopilotReply
    {
        if (! $ctx->hasPermission('payments.view')) {
            return new CopilotReply(text: 'You do not have permission to view receipts in this workspace.');
        }

        $receipts = Receipt::where('business_id', $ctx->business->id)
            ->with('customer:id,name,company_name')
            ->latest('id')
            ->limit(5)
            ->get();

        if ($receipts->isEmpty()) {
            return new CopilotReply(text: "No payment receipts have been issued yet in *{$ctx->business->name}*.");
        }

        $currency = $ctx->business->currency ?: 'NGN';
        $lines = ["*Recent Payment Receipts*"];
        foreach ($receipts as $r) {
            $amt = Money::formatCurrency((int) $r->amount_kobo, $currency);
            $cust = $r->customer?->company_name ?: $r->customer?->name ?: 'Customer';
            $lines[] = "• `{$r->receipt_number}` — {$cust} ({$amt})";
        }

        return new CopilotReply(
            text: implode("\n", $lines),
            structuredPayload: [
                'kind' => 'navigation',
                'nav_links' => [[
                    'label' => 'Open Receipts',
                    'url' => '/receipts',
                    'description' => 'Download verified PDF receipts',
                ]],
            ],
        );
    }
}
