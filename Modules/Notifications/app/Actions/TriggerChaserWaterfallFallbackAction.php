<?php

namespace Modules\Notifications\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Services\ChaserService;
use Modules\Notifications\Jobs\SendChaserNotificationJob;
use Modules\Notifications\Models\ChaserLog;
use Modules\Notifications\Services\MessagingDispatchService;
use Modules\Notifications\Services\WhatsAppCredentialResolver;
use Modules\Shared\Support\SecurityHelpers;

class TriggerChaserWaterfallFallbackAction
{
    public function __construct(
        private readonly WhatsAppCredentialResolver $credentials,
        private readonly ChaserService $chasers,
    ) {}

    /**
     * Dispatch SMS/Email fallback for an undelivered/failed WhatsApp chaser log.
     *
     * @return int Number of fallback logs queued
     */
    public function execute(ChaserLog $parentLog, ?string $frontendBaseUrl = null): int
    {
        $frontendBaseUrl = $frontendBaseUrl ?: SecurityHelpers::resolveTrustedFrontendUrl();

        $queuedChildren = DB::transaction(function () use ($parentLog, $frontendBaseUrl): array {
            $lockedParent = ChaserLog::whereKey($parentLog->id)
                ->with(['invoice.customer', 'invoice.business', 'rule'])
                ->lockForUpdate()
                ->first();

            if (! $lockedParent || $lockedParent->channel !== 'whatsapp') {
                return [];
            }

            if (
                $lockedParent->fallback_parent_log_id !== null
                || $lockedParent->delivery_status === 'fallback_triggered'
                || $lockedParent->delivered_at !== null
                || $lockedParent->read_at !== null
            ) {
                return [];
            }

            if (ChaserLog::where('fallback_parent_log_id', $lockedParent->id)->exists()) {
                return [];
            }

            $rule = $lockedParent->rule;
            if ($rule && ! $rule->fallback_enabled) {
                return [];
            }

            $invoice = $lockedParent->invoice;
            $business = $invoice?->business;
            $customer = $invoice?->customer;
            if (! $invoice || ! $business || ! $customer) {
                return [];
            }

            if (
                $invoice->balance_kobo <= 0
                || $invoice->is_disputed
                || $invoice->chaser_paused
                || in_array($invoice->status, [Invoice::STATUS_PAID, Invoice::STATUS_VOID], true)
            ) {
                return [];
            }

            $channels = $this->resolveTargetChannels(
                fallbackChannel: (string) ($rule?->fallback_channel ?: 'sms'),
                business: $business,
                customer: $customer,
                eventType: (string) ($lockedParent->event_type ?: 'payment_reminder'),
            );

            if ($channels === []) {
                return [];
            }

            $lockedParent->update(['delivery_status' => 'fallback_triggered']);

            $preview = trim((string) $lockedParent->message_preview);
            if ($preview === '' && $rule) {
                $preview = $this->chasers->renderTemplate($rule->template_body, $invoice, $frontendBaseUrl);
            }

            $created = [];
            foreach ($channels as $ch => $recipient) {
                $idemKey = "fallback:{$lockedParent->id}:{$ch}";
                if (ChaserLog::where('idempotency_key', $idemKey)->exists()) {
                    continue;
                }

                $meta = is_array($lockedParent->metadata) ? $lockedParent->metadata : [];
                $meta['fallback_from_channel'] = 'whatsapp';
                $meta['fallback_parent_log_id'] = $lockedParent->id;

                $child = ChaserLog::create([
                    'business_id' => $lockedParent->business_id,
                    'invoice_id' => $lockedParent->invoice_id,
                    'customer_id' => $lockedParent->customer_id,
                    'chaser_rule_id' => $lockedParent->chaser_rule_id,
                    'fallback_parent_log_id' => $lockedParent->id,
                    'channel' => $ch,
                    'event_type' => $lockedParent->event_type ?: 'overdue_notice',
                    'idempotency_key' => $idemKey,
                    'recipient' => $recipient,
                    'message_preview' => Str::limit($preview, 1000, ''),
                    'status' => ChaserLog::STATUS_QUEUED,
                    'delivery_status' => 'queued',
                    'is_consolidated_bundle' => (bool) $lockedParent->is_consolidated_bundle,
                    'bundle_invoice_ids' => $lockedParent->bundle_invoice_ids,
                    'metadata' => $meta,
                    'attempts' => 0,
                ]);

                $created[] = $child->id;
            }

            return $created;
        });

        foreach ($queuedChildren as $childId) {
            SendChaserNotificationJob::dispatch($childId, $frontendBaseUrl);
        }

        return count($queuedChildren);
    }

    /**
     * @return array<string, string> Map of channel => recipient
     */
    private function resolveTargetChannels(
        string $fallbackChannel,
        \Modules\Workspace\Models\Business $business,
        \Modules\Customers\Models\Customer $customer,
        string $eventType,
    ): array {
        $targets = [];
        $smsRecipient = trim((string) ($customer->whatsappDigits() ?: ($customer->phone ?? '')));
        $emailRecipient = trim((string) ($customer->email ?? ''));
        $termiiReady = ($this->credentials->resolveTermii($business)['source'] ?? 'unconfigured') !== 'unconfigured';

        $canSms = $smsRecipient !== ''
            && $termiiReady
            && MessagingDispatchService::isChannelEnabledForOrg($business, 'sms', $eventType)
            && MessagingDispatchService::isChannelAllowedForCustomer($customer, 'sms', $eventType);

        $canEmail = filter_var($emailRecipient, FILTER_VALIDATE_EMAIL) !== false
            && MessagingDispatchService::isChannelEnabledForOrg($business, 'email', $eventType)
            && MessagingDispatchService::isChannelAllowedForCustomer($customer, 'email', $eventType);

        if ($fallbackChannel === 'both') {
            if ($canSms) {
                $targets['sms'] = $smsRecipient;
            }
            if ($canEmail) {
                $targets['email'] = $emailRecipient;
            }

            return $targets;
        }

        if ($fallbackChannel === 'sms') {
            if ($canSms) {
                $targets['sms'] = $smsRecipient;
            } elseif ($canEmail) {
                // Auto-graceful fallback to email when SMS/Termii isn't available
                $targets['email'] = $emailRecipient;
            }

            return $targets;
        }

        if ($fallbackChannel === 'email' && $canEmail) {
            $targets['email'] = $emailRecipient;
        }

        return $targets;
    }
}
