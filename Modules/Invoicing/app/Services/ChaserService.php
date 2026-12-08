<?php

namespace Modules\Invoicing\Services;

use Modules\Shared\Services\Money;
use Modules\Subscription\Services\EntitlementService;

use Modules\Notifications\Services\MessagingDispatchService;

use Modules\Notifications\Jobs\SendChaserNotificationJob;
use Modules\Workspace\Models\Business;
use Modules\Notifications\Models\ChaserLog;
use Modules\Notifications\Models\ChaserRule;
use Modules\Invoicing\Models\Invoice;
use Illuminate\Support\Str;

class ChaserService
{
    public function __construct(
        private readonly ?EntitlementService $entitlements = null,
    ) {}

    public function seedDefaultRules(Business $business): void
    {
        if ($business->chaserRules()->exists()) {
            return;
        }

        $entitlements = $this->entitlements ?? app(EntitlementService::class);
        $defaultChannel = $entitlements->canUseWhatsappSmsChasers($business) ? 'whatsapp' : 'email';

        $defaults = [
            [
                'name' => '3 Days Before Due Date',
                'event_type' => 'payment_reminder',
                'trigger_days_offset' => -3,
                'channel' => $defaultChannel,
                'template_body' => 'Hello {{customer_name}}, friendly reminder from {{business_name}}: Invoice {{invoice_number}} ({{amount_due}}) is due on {{due_date}}. Pay easily or upload transfer proof here: {{payment_link}}',
            ],
            [
                'name' => 'On Due Date',
                'event_type' => 'payment_reminder',
                'trigger_days_offset' => 0,
                'channel' => $defaultChannel,
                'template_body' => 'Good day {{customer_name}}, Invoice {{invoice_number}} for {{amount_due}} is due today ({{due_date}}). Kindly settle via {{payment_link}} to keep your account current. Thank you! — {{business_name}}',
            ],
            [
                'name' => '3 Days Overdue',
                'event_type' => 'overdue_notice',
                'trigger_days_offset' => 3,
                'channel' => $defaultChannel,
                'template_body' => 'Hello {{customer_name}}, we noticed Invoice {{invoice_number}} ({{amount_due}}) due on {{due_date}} is now 3 days overdue. If you have already transferred, please upload your reference here: {{payment_link}} — {{business_name}}',
            ],
            [
                'name' => '7 Days Overdue Escalation',
                'event_type' => 'overdue_notice',
                'trigger_days_offset' => 7,
                'channel' => $defaultChannel,
                'template_body' => 'Urgent reminder from {{business_name}}: Invoice {{invoice_number}} ({{amount_due}}) is 7 days past due ({{due_date}}). Please confirm payment or reach out to our finance desk today: {{payment_link}}',
            ],
        ];

        foreach ($defaults as $rule) {
            $business->chaserRules()->create($rule);
        }
    }

    public function renderTemplate(string $template, Invoice $invoice, string $frontendBaseUrl): string
    {
        $invoice->loadMissing(['customer', 'business']);
        $paymentLink = rtrim($frontendBaseUrl, '/').'/i/'.$invoice->public_token;

        $replacements = [
            '{{customer_name}}' => $invoice->customer->name,
            '{{company_name}}' => $invoice->customer->company_name ?: $invoice->customer->name,
            '{{business_name}}' => $invoice->business->name,
            '{{invoice_number}}' => $invoice->invoice_number,
            '{{amount_due}}' => Money::formatNaira($invoice->balance_kobo),
            '{{due_date}}' => $invoice->due_date->format('d M Y'),
            '{{payment_link}}' => $paymentLink,
        ];

        return strtr($template, $replacements);
    }

    public function buildWhatsappUrl(Invoice $invoice, string $message): string
    {
        $invoice->loadMissing('customer');
        $digits = $invoice->customer->whatsappDigits();

        return 'https://wa.me/'.$digits.'?text='.rawurlencode($message);
    }

    /**
     * Run automated chasers for a single business (or all businesses when $business is null).
     *
     * @return int Number of chaser reminders dispatched/logged.
     */
    public function runAutomatedChasers(?Business $business = null, string $frontendBaseUrl = 'http://localhost:5173'): int
    {
        $today = now()->startOfDay();
        $dispatched = 0;

        $rulesQuery = ChaserRule::query()->where('is_active', true)->with('business');
        if ($business) {
            $rulesQuery->where('business_id', $business->id);
        }

        $rules = $rulesQuery->get();

        foreach ($rules as $rule) {
            $eventType = trim((string) ($rule->event_type ?? '')) !== ''
                ? (string) $rule->event_type
                : ($rule->trigger_days_offset > 0 ? 'overdue_notice' : 'payment_reminder');

            if ($rule->business && ! MessagingDispatchService::isChannelEnabledForOrg($rule->business, $rule->channel, $eventType)) {
                continue;
            }

            $targetDueDate = $today->copy()->subDays($rule->trigger_days_offset)->toDateString();

            $invoices = Invoice::query()
                ->where('business_id', $rule->business_id)
                ->where('document_type', Invoice::DOC_INVOICE)
                ->where('is_disputed', false)
                ->where('chaser_paused', false)
                ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE])
                ->whereDate('due_date', '<=', $targetDueDate)
                ->with(['customer', 'business'])
                ->get();

            if ($invoices->isEmpty()) {
                continue;
            }

            $invoiceIds = $invoices->pluck('id')->all();
            $existingRuleInvoiceIds = ChaserLog::whereIn('invoice_id', $invoiceIds)
                ->where('chaser_rule_id', $rule->id)
                ->pluck('invoice_id')
                ->flip();

            $existingKeys = ChaserLog::where('business_id', $rule->business_id)
                ->whereIn('invoice_id', $invoiceIds)
                ->whereNotNull('idempotency_key')
                ->pluck('idempotency_key')
                ->flip();

            foreach ($invoices as $invoice) {
                if ($invoice->balance_kobo <= 0) {
                    continue;
                }

                // Mark overdue if past due date
                if ($invoice->due_date->lt($today) && $invoice->status === Invoice::STATUS_SENT) {
                    $invoice->update(['status' => Invoice::STATUS_OVERDUE]);
                }

                if (
                    is_array($invoice->chaser_channels)
                    && $invoice->chaser_channels !== []
                    && ! in_array($rule->channel, $invoice->chaser_channels, true)
                ) {
                    continue;
                }

                if (! MessagingDispatchService::isChannelAllowedForCustomer($invoice->customer, $rule->channel, $eventType)) {
                    continue;
                }

                // Deduplicate: never send the same rule twice for the same invoice
                if ($existingRuleInvoiceIds->has($invoice->id)) {
                    continue;
                }

                $idempotencyKey = sha1("{$rule->business_id}|{$invoice->id}|rule:{$rule->id}|{$rule->channel}|".$today->toDateString());
                if ($existingKeys->has($idempotencyKey)) {
                    continue;
                }

                $message = $this->renderTemplate($rule->template_body, $invoice, $frontendBaseUrl);

                $metadata = array_filter([
                    'rule_name' => $rule->name,
                    'trigger_days_offset' => $rule->trigger_days_offset,
                    'template_name' => $rule->whatsapp_template_name ?: null,
                    'template_language' => $rule->whatsapp_template_name
                        ? ($rule->whatsapp_template_language ?: 'en')
                        : null,
                ], fn ($value) => $value !== null);

                $recipient = $rule->channel === 'email'
                    ? (string) ($invoice->customer?->email ?? '')
                    : (string) ($invoice->customer?->whatsappDigits() ?: ($invoice->customer?->phone ?? ''));

                try {
                    $log = ChaserLog::create([
                        'business_id' => $rule->business_id,
                        'invoice_id' => $invoice->id,
                        'customer_id' => $invoice->customer_id,
                        'chaser_rule_id' => $rule->id,
                        'channel' => $rule->channel,
                        'event_type' => $eventType,
                        'idempotency_key' => $idempotencyKey,
                        'recipient' => $recipient,
                        'message_preview' => Str::limit($message, 1000, ''),
                        'status' => ChaserLog::STATUS_QUEUED,
                        'metadata' => $metadata !== [] ? $metadata : null,
                        'attempts' => 0,
                        'sent_at' => now(),
                    ]);
                } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                    continue;
                }

                SendChaserNotificationJob::dispatch($log->id, $frontendBaseUrl);

                $dispatched++;
            }
        }

        return $dispatched;
    }
}
