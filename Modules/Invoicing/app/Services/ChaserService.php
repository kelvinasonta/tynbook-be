<?php

namespace Modules\Invoicing\Services;

use Modules\Invoicing\Models\CustomerPaymentProfile;
use Modules\Invoicing\Models\Invoice;
use Modules\Notifications\Jobs\SendChaserNotificationJob;
use Modules\Notifications\Models\ChaserLog;
use Modules\Notifications\Models\ChaserRule;
use Modules\Notifications\Services\MessagingDispatchService;
use Modules\Shared\Services\Money;
use Modules\Shared\Services\PlatformBrand;
use Modules\Shared\Support\SecurityHelpers;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Models\Business;
use Illuminate\Support\Collection;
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
        $today = now()->startOfDay();
        $daysOverdue = $invoice->due_date->lt($today)
            ? (int) $invoice->due_date->diffInDays($today)
            : 0;
        $currency = $invoice->currency ?: ($invoice->business->currency ?? 'NGN');

        $replacements = [
            '{{customer_name}}' => $invoice->customer->name,
            '{{company_name}}' => $invoice->customer->company_name ?: $invoice->customer->name,
            '{{business_name}}' => $invoice->business->name,
            '{{invoice_number}}' => $invoice->invoice_number,
            '{{amount_due}}' => Money::formatCurrency($invoice->balance_kobo, $currency),
            '{{due_date}}' => $invoice->due_date->format('d M Y'),
            '{{days_overdue}}' => (string) $daysOverdue,
            '{{bank_name}}' => (string) ($invoice->business->bank_name ?? ''),
            '{{account_number}}' => (string) ($invoice->business->account_number ?? ''),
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
            $orgTz = $rule->business?->timezone ?: 'Africa/Lagos';
            $today = now($orgTz)->startOfDay();
            $eventType = trim((string) ($rule->event_type ?? '')) !== ''
                ? (string) $rule->event_type
                : ($rule->trigger_days_offset > 0 ? 'overdue_notice' : 'payment_reminder');

            if ($rule->business && ! MessagingDispatchService::isChannelEnabledForOrg($rule->business, $rule->channel, $eventType)) {
                continue;
            }

            if (
                $rule->business
                && in_array($rule->channel, ['whatsapp', 'sms'], true)
                && ! ($this->entitlements ?? app(EntitlementService::class))->canUseWhatsappSmsChasers($rule->business)
            ) {
                continue;
            }

            $targetDueDate = $today->copy()->subDays($rule->trigger_days_offset)->toDateString();

            Invoice::query()
                ->where('business_id', $rule->business_id)
                ->where('document_type', Invoice::DOC_INVOICE)
                ->where('is_disputed', false)
                ->where('chaser_paused', false)
                ->where(function ($q) use ($today): void {
                    $q->whereNull('promised_pay_date')
                        ->orWhereDate('promised_pay_date', '<', $today->toDateString());
                })
                ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE])
                ->whereDate('due_date', '<=', $targetDueDate)
                ->with(['customer', 'business'])
                ->chunkById(200, function ($invoices) use ($rule, $orgTz, $eventType, $today, $frontendBaseUrl, &$dispatched): void {
                    if ($invoices->isEmpty()) {
                        return;
                    }

                    $invoiceIds = $invoices->pluck('id')->all();
                    $overdueIds = $invoices
                        ->filter(fn (Invoice $inv) => $inv->balance_kobo > 0 && $inv->due_date->lt($today) && $inv->status === Invoice::STATUS_SENT)
                        ->pluck('id')
                        ->all();

                    if ($overdueIds !== []) {
                        Invoice::whereIn('id', $overdueIds)->update(['status' => Invoice::STATUS_OVERDUE]);
                    }

                    $existingRuleInvoiceIds = ChaserLog::whereIn('invoice_id', $invoiceIds)
                        ->where('chaser_rule_id', $rule->id)
                        ->pluck('invoice_id')
                        ->flip();

                    // Also treat invoices already included in an earlier consolidated bundle for this rule as covered
                    ChaserLog::where('business_id', $rule->business_id)
                        ->where('chaser_rule_id', $rule->id)
                        ->where('is_consolidated_bundle', true)
                        ->whereNotNull('bundle_invoice_ids')
                        ->pluck('bundle_invoice_ids')
                        ->each(function ($ids) use (&$existingRuleInvoiceIds): void {
                            if (is_array($ids)) {
                                foreach ($ids as $bundledId) {
                                    $existingRuleInvoiceIds->put((int) $bundledId, true);
                                }
                            }
                        });

                    $existingKeys = ChaserLog::where('business_id', $rule->business_id)
                        ->whereNotNull('idempotency_key')
                        ->where('created_at', '>=', $today->copy()->subDays(1))
                        ->pluck('idempotency_key')
                        ->flip();

                    $customerIds = $invoices->pluck('customer_id')->unique()->filter()->values()->all();
                    $profiles = CustomerPaymentProfile::where('business_id', $rule->business_id)
                        ->whereIn('customer_id', $customerIds)
                        ->get()
                        ->keyBy('customer_id');

                    $eligibleByCustomer = collect();

                    foreach ($invoices as $invoice) {
                        if ($invoice->balance_kobo <= 0 || $existingRuleInvoiceIds->has($invoice->id)) {
                            continue;
                        }

                        $eligibleByCustomer->push($invoice);
                    }

                    foreach ($eligibleByCustomer->groupBy('customer_id') as $customerId => $customerInvoices) {
                        /** @var Invoice $firstInvoice */
                        $firstInvoice = $customerInvoices->first();
                        $customer = $firstInvoice->customer;
                        $profile = $profiles->get($customerId);

                        $channel = $this->resolveAdaptiveChannel($rule, $firstInvoice, $profile, $eventType);
                        if ($channel === null) {
                            continue;
                        }

                        $recipient = $this->resolveRecipientForChannel($customer, $channel);
                        if ($recipient === '') {
                            continue;
                        }

                        $delayUntil = $this->resolveAdaptiveSendAt($rule, $profile, $orgTz);

                        if ((bool) ($rule->bundle_overdue_statements ?? false) && $customerInvoices->count() >= 2) {
                            $bundleKey = sha1("{$rule->business_id}|bundle:{$customerId}|rule:{$rule->id}|{$channel}|".$today->toDateString());
                            if ($existingKeys->has($bundleKey)) {
                                continue;
                            }

                            $message = $this->renderConsolidatedBundleMessage($firstInvoice, $customerInvoices, $frontendBaseUrl);
                            $metadata = array_filter([
                                'rule_name' => $rule->name,
                                'trigger_days_offset' => $rule->trigger_days_offset,
                                'bundled_count' => $customerInvoices->count(),
                                'invoice_uuid' => $firstInvoice->uuid,
                            ], fn ($v) => $v !== null);

                            try {
                                $log = ChaserLog::create([
                                    'business_id' => $rule->business_id,
                                    'invoice_id' => $firstInvoice->id,
                                    'customer_id' => $customerId,
                                    'chaser_rule_id' => $rule->id,
                                    'channel' => $channel,
                                    'event_type' => $eventType,
                                    'idempotency_key' => $bundleKey,
                                    'recipient' => $recipient,
                                    'message_preview' => Str::limit($message, 1000, ''),
                                    'status' => ChaserLog::STATUS_QUEUED,
                                    'delivery_status' => 'queued',
                                    'is_consolidated_bundle' => true,
                                    'bundle_invoice_ids' => $customerInvoices->pluck('id')->values()->all(),
                                    'metadata' => $metadata,
                                    'attempts' => 0,
                                    'sent_at' => null,
                                ]);
                            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                                continue;
                            }

                            $pending = SendChaserNotificationJob::dispatch($log->id, $frontendBaseUrl);
                            if ($delayUntil !== null) {
                                $pending->delay($delayUntil);
                            }

                            $dispatched++;
                            continue;
                        }

                        foreach ($customerInvoices as $invoice) {
                            $idempotencyKey = sha1("{$rule->business_id}|{$invoice->id}|rule:{$rule->id}|{$channel}|".$today->toDateString());
                            if ($existingKeys->has($idempotencyKey)) {
                                continue;
                            }

                            $message = $this->renderTemplate($rule->template_body, $invoice, $frontendBaseUrl);

                            $metadata = array_filter([
                                'rule_name' => $rule->name,
                                'trigger_days_offset' => $rule->trigger_days_offset,
                                'invoice_uuid' => $invoice->uuid,
                                'template_name' => $channel === 'whatsapp' && $rule->whatsapp_template_name ? $rule->whatsapp_template_name : null,
                                'template_language' => $channel === 'whatsapp' && $rule->whatsapp_template_name
                                    ? ($rule->whatsapp_template_language ?: 'en')
                                    : null,
                            ], fn ($value) => $value !== null);

                            try {
                                $log = ChaserLog::create([
                                    'business_id' => $rule->business_id,
                                    'invoice_id' => $invoice->id,
                                    'customer_id' => $invoice->customer_id,
                                    'chaser_rule_id' => $rule->id,
                                    'channel' => $channel,
                                    'event_type' => $eventType,
                                    'idempotency_key' => $idempotencyKey,
                                    'recipient' => $recipient,
                                    'message_preview' => Str::limit($message, 1000, ''),
                                    'status' => ChaserLog::STATUS_QUEUED,
                                    'delivery_status' => 'queued',
                                    'metadata' => $metadata !== [] ? $metadata : null,
                                    'attempts' => 0,
                                    'sent_at' => null,
                                ]);
                            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                                continue;
                            }

                            $pending = SendChaserNotificationJob::dispatch($log->id, $frontendBaseUrl);
                            if ($delayUntil !== null) {
                                $pending->delay($delayUntil);
                            }

                            $dispatched++;
                        }
                    }
                });
        }

        return $dispatched;
    }

    /**
     * Dry-run preview of invoices eligible for active chaser rules right now (without dispatching).
     *
     * @return list<array<string, mixed>>
     */
    public function previewUpcomingChasers(Business $business, string $frontendBaseUrl = 'http://localhost:5173', int $limit = 50): array
    {
        $today = now()->startOfDay();
        $preview = [];

        $rules = ChaserRule::query()
            ->where('business_id', $business->id)
            ->where('is_active', true)
            ->orderBy('trigger_days_offset')
            ->get();

        foreach ($rules as $rule) {
            $orgTz = $rule->business?->timezone ?: 'Africa/Lagos';
            $today = now($orgTz)->startOfDay();
            $eventType = trim((string) ($rule->event_type ?? '')) !== ''
                ? (string) $rule->event_type
                : ($rule->trigger_days_offset > 0 ? 'overdue_notice' : 'payment_reminder');

            if (! MessagingDispatchService::isChannelEnabledForOrg($business, $rule->channel, $eventType)) {
                continue;
            }

            $targetDueDate = $today->copy()->subDays($rule->trigger_days_offset)->toDateString();

            $invoices = Invoice::query()
                ->where('business_id', $business->id)
                ->where('document_type', Invoice::DOC_INVOICE)
                ->where('is_disputed', false)
                ->where('chaser_paused', false)
                ->where(function ($q) use ($today): void {
                    $q->whereNull('promised_pay_date')
                        ->orWhereDate('promised_pay_date', '<', $today->toDateString());
                })
                ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE])
                ->whereDate('due_date', '<=', $targetDueDate)
                ->with(['customer', 'business'])
                ->limit($limit)
                ->get();

            if ($invoices->isEmpty()) {
                continue;
            }

            $existingRuleInvoiceIds = ChaserLog::whereIn('invoice_id', $invoices->pluck('id')->all())
                ->where('chaser_rule_id', $rule->id)
                ->pluck('invoice_id')
                ->flip();

            foreach ($invoices as $invoice) {
                if ($invoice->balance_kobo <= 0 || $existingRuleInvoiceIds->has($invoice->id)) {
                    continue;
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

                $recipient = trim($rule->channel === 'email'
                    ? (string) ($invoice->customer?->email ?? '')
                    : (string) ($invoice->customer?->whatsappDigits() ?: ($invoice->customer?->phone ?? '')));

                if ($recipient === '') {
                    continue;
                }

                $preview[] = [
                    'rule_id' => $rule->uuid ?? $rule->id,
                    'rule_name' => $rule->name,
                    'channel' => $rule->channel,
                    'event_type' => $eventType,
                    'invoice_id' => $invoice->uuid ?? $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'customer_name' => $invoice->customer?->name ?? 'Customer',
                    'recipient' => $recipient,
                    'balance_kobo' => $invoice->balance_kobo,
                    'due_date' => $invoice->due_date->toDateString(),
                    'message_preview' => Str::limit($this->renderTemplate($rule->template_body, $invoice, $frontendBaseUrl), 300),
                ];

                if (count($preview) >= $limit) {
                    return $preview;
                }
            }
        }

        return $preview;
    }

    private function resolveAdaptiveChannel(
        ChaserRule $rule,
        Invoice $invoice,
        ?CustomerPaymentProfile $profile,
        string $eventType,
    ): ?string {
        $candidate = (string) $rule->channel;
        $business = $rule->business;
        $customer = $invoice->customer;

        if (
            (bool) ($rule->use_adaptive_timing ?? false)
            && $profile?->best_channel
            && empty($rule->whatsapp_template_name)
        ) {
            $best = (string) $profile->best_channel;
            if (
                $this->resolveRecipientForChannel($customer, $best) !== ''
                && (! $business || MessagingDispatchService::isChannelEnabledForOrg($business, $best, $eventType))
                && MessagingDispatchService::isChannelAllowedForCustomer($customer, $best, $eventType)
            ) {
                if (
                    ! in_array($best, ['whatsapp', 'sms'], true)
                    || ! $business
                    || ($this->entitlements ?? app(EntitlementService::class))->canUseWhatsappSmsChasers($business)
                ) {
                    $candidate = $best;
                }
            }
        }

        if (
            is_array($invoice->chaser_channels)
            && $invoice->chaser_channels !== []
            && ! in_array($candidate, $invoice->chaser_channels, true)
        ) {
            return null;
        }

        if (! MessagingDispatchService::isChannelAllowedForCustomer($customer, $candidate, $eventType)) {
            return null;
        }

        return $candidate;
    }

    private function resolveRecipientForChannel(?\Modules\Customers\Models\Customer $customer, string $channel): string
    {
        if (! $customer) {
            return '';
        }

        return trim($channel === 'email'
            ? (string) ($customer->email ?? '')
            : (string) ($customer->whatsappDigits() ?: ($customer->phone ?? '')));
    }

    private function resolveAdaptiveSendAt(ChaserRule $rule, ?CustomerPaymentProfile $profile, string $orgTz): ?\Carbon\Carbon
    {
        if (! (bool) ($rule->use_adaptive_timing ?? false) || $profile?->best_send_hour === null) {
            return null;
        }

        $hour = max(8, min(19, (int) $profile->best_send_hour));
        $nowLocal = now($orgTz);
        $targetLocal = $nowLocal->copy()->setTime($hour, 0, 0);

        if ($targetLocal->gt($nowLocal)) {
            return $targetLocal->utc();
        }

        return null;
    }

    /**
     * Queue a single on-demand WhatsApp or Email nudge initiated from Copilot.
     *
     * @return array{queued: bool, channel?: 'whatsapp'|'email', customer_name?: string, message?: string}
     */
    public function queueManualNudge(Business $business, Invoice $invoice): array
    {
        $invoice->loadMissing('customer');
        $customer = $invoice->customer;

        $waRecipient = trim((string) ($customer?->whatsappDigits() ?: ($customer?->phone ?? '')));
        $emailRecipient = trim((string) ($customer?->email ?? ''));
        $targetChannel = $waRecipient !== '' ? 'whatsapp' : ($emailRecipient !== '' ? 'email' : null);
        $recipient = $targetChannel === 'whatsapp' ? $waRecipient : $emailRecipient;

        if ($targetChannel === null || $recipient === '') {
            return [
                'queued' => false,
                'message' => "Customer for {$invoice->invoice_number} has no phone number or email on file.",
            ];
        }

        $frontendBase = SecurityHelpers::resolveTrustedFrontendUrl();
        $template = 'Hello {{customer_name}}, friendly reminder from {{business_name}} that Invoice {{invoice_number}} ({{amount_due}}) was due on {{due_date}}. View & pay here: {{payment_link}}';
        $message = $this->renderTemplate($template, $invoice, $frontendBase);

        $log = ChaserLog::create([
            'business_id' => $business->id,
            'invoice_id' => $invoice->id,
            'customer_id' => $invoice->customer_id,
            'chaser_rule_id' => null,
            'channel' => $targetChannel,
            'event_type' => $invoice->days_overdue > 0 ? 'overdue_notice' : 'payment_reminder',
            'idempotency_key' => 'copilot-nudge-'.Str::uuid(),
            'recipient' => $recipient,
            'message_preview' => Str::limit($message, 1000, ''),
            'status' => ChaserLog::STATUS_QUEUED,
            'attempts' => 0,
        ]);

        SendChaserNotificationJob::dispatch($log->id, $frontendBase);

        return [
            'queued' => true,
            'channel' => $targetChannel,
            'customer_name' => $customer?->company_name ?: ($customer?->name ?? 'Client'),
        ];
    }

    /**
     * @param  Collection<int, Invoice>  $invoices
     */
    private function renderConsolidatedBundleMessage(Invoice $primary, Collection $invoices, string $frontendBaseUrl): string
    {
        $primary->loadMissing(['customer', 'business']);
        $customerName = $primary->customer?->company_name ?: ($primary->customer?->name ?? 'Valued Customer');
        $businessName = $primary->business?->name ?? PlatformBrand::name();

        $totalBalanceKobo = (int) $invoices->sum(fn (Invoice $inv) => (int) $inv->balance_kobo);
        $lines = [
            "Hello {$customerName}, consolidated payment summary from {$businessName} ({$invoices->count()} invoices):",
        ];

        foreach ($invoices->take(8) as $inv) {
            $due = $inv->due_date?->format('M j, Y') ?? '—';
            $lines[] = "• {$inv->invoice_number} (Due {$due}): ".Money::formatNaira((int) $inv->balance_kobo);
        }

        if ($invoices->count() > 8) {
            $lines[] = '...and '.($invoices->count() - 8).' more invoice(s).';
        }

        $paymentLink = rtrim($frontendBaseUrl, '/').'/i/'.$primary->public_token;
        $lines[] = 'Total Outstanding: '.Money::formatNaira($totalBalanceKobo);
        $lines[] = "Pay or upload transfer proof: {$paymentLink}";

        return implode("\n", $lines);
    }
}
