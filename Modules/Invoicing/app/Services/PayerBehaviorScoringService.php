<?php

namespace Modules\Invoicing\Services;

use Carbon\Carbon;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\CustomerPaymentProfile;
use Modules\Invoicing\Models\Invoice;
use Modules\Notifications\Models\ChaserLog;
use Modules\Notifications\Services\MessagingDispatchService;
use Modules\Payments\Models\Payment;
use Modules\Workspace\Models\Business;

class PayerBehaviorScoringService
{
    public function recalculateForCustomer(Business $business, Customer $customer): CustomerPaymentProfile
    {
        $tz = $business->timezone ?: 'Africa/Lagos';

        $paidInvoices = Invoice::where('business_id', $business->id)
            ->where('customer_id', $customer->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->where('status', Invoice::STATUS_PAID)
            ->whereNotNull('paid_at')
            ->get(['id', 'due_date', 'paid_at']);

        $daysPastDueList = [];
        $sendHourSamples = [];

        foreach ($paidInvoices as $inv) {
            $paidLocal = $inv->paid_at->copy()->timezone($tz);
            $hour = (int) $paidLocal->hour;
            if ($hour >= 8 && $hour <= 19) {
                $sendHourSamples[] = $hour;
            }

            if ($inv->due_date) {
                $dueLocal = $inv->due_date->copy()->startOfDay();
                $days = max(0, (int) $dueLocal->diffInDays($paidLocal->copy()->startOfDay(), false));
                $daysPastDueList[] = $days;
            }
        }

        $paidCount = $paidInvoices->count();
        $avgDays = null;
        $medianDays = null;

        if ($daysPastDueList !== []) {
            sort($daysPastDueList);
            $avgDays = round(array_sum($daysPastDueList) / count($daysPastDueList), 2);
            $count = count($daysPastDueList);
            $mid = intdiv($count, 2);
            $medianDays = $count % 2 === 1
                ? (float) $daysPastDueList[$mid]
                : round(($daysPastDueList[$mid - 1] + $daysPastDueList[$mid]) / 2, 2);
        }

        $brokenPromises = (int) Invoice::where('business_id', $business->id)
            ->where('customer_id', $customer->id)
            ->whereNotNull('promise_broken_notified_at')
            ->count();

        // Channel effectiveness scoring from chaser_logs & read events
        $logs = ChaserLog::where('business_id', $business->id)
            ->where(function ($q) use ($customer): void {
                $q->where('customer_id', $customer->id)
                    ->orWhereHas('invoice', fn ($iq) => $iq->where('customer_id', $customer->id));
            })
            ->get(['channel', 'status', 'delivery_status', 'sent_at', 'delivered_at', 'read_at', 'invoice_id']);

        $paidMap = $paidInvoices->keyBy('id');
        $channelStats = [
            'whatsapp' => ['sent' => 0, 'delivered' => 0, 'read' => 0, 'failed' => 0, 'converted' => 0, 'score' => 0],
            'email' => ['sent' => 0, 'delivered' => 0, 'read' => 0, 'failed' => 0, 'converted' => 0, 'score' => 0],
            'sms' => ['sent' => 0, 'delivered' => 0, 'read' => 0, 'failed' => 0, 'converted' => 0, 'score' => 0],
        ];

        foreach ($logs as $log) {
            $ch = (string) $log->channel;
            if (! isset($channelStats[$ch])) {
                continue;
            }
            if (in_array($log->status, [ChaserLog::STATUS_SENT], true)) {
                $channelStats[$ch]['sent']++;
                $channelStats[$ch]['score'] += 1;
            }
            if ($log->delivered_at !== null || in_array($log->delivery_status, ['delivered', 'read'], true)) {
                $channelStats[$ch]['delivered']++;
                $channelStats[$ch]['score'] += 1;
            }
            if ($log->read_at !== null || $log->delivery_status === 'read') {
                $channelStats[$ch]['read']++;
                $channelStats[$ch]['score'] += 2;
                $readHour = (int) ($log->read_at?->copy()->timezone($tz)->hour ?? 0);
                if ($readHour >= 8 && $readHour <= 19) {
                    $sendHourSamples[] = $readHour;
                }
            }
            if ($log->status === ChaserLog::STATUS_FAILED || $log->delivery_status === 'failed') {
                $channelStats[$ch]['failed']++;
                $channelStats[$ch]['score'] -= 2;
            }

            if ($log->sent_at && $log->invoice_id && $paidMap->has($log->invoice_id)) {
                $invPaidAt = $paidMap->get($log->invoice_id)?->paid_at;
                if ($invPaidAt && $invPaidAt->gte($log->sent_at) && $invPaidAt->lte($log->sent_at->copy()->addHours(48))) {
                    $channelStats[$ch]['converted']++;
                    $channelStats[$ch]['score'] += 4;
                }
            }
        }

        // Also include confirmed payment hours when paid_invoices_count has recent payments
        $paymentHours = Payment::where('business_id', $business->id)
            ->where('customer_id', $customer->id)
            ->where('status', Payment::STATUS_CONFIRMED)
            ->whereNotNull('paid_at')
            ->latest('paid_at')
            ->limit(25)
            ->pluck('paid_at');
        foreach ($paymentHours as $pAt) {
            $h = (int) Carbon::parse((string) $pAt)->timezone($tz)->hour;
            if ($h >= 8 && $h <= 19) {
                $sendHourSamples[] = $h;
            }
        }

        $bestChannel = $this->resolveBestChannel($customer, $channelStats);
        $bestSendHour = $this->resolveModalHour($sendHourSamples);
        $tier = $this->classifyTier($paidCount, $avgDays, $brokenPromises);

        return CustomerPaymentProfile::updateOrCreate(
            [
                'business_id' => $business->id,
                'customer_id' => $customer->id,
            ],
            [
                'paid_invoices_count' => $paidCount,
                'avg_days_to_pay' => $avgDays,
                'median_days_to_pay' => $medianDays,
                'broken_promises_count' => $brokenPromises,
                'payer_tier' => $tier,
                'best_channel' => $bestChannel,
                'best_send_hour' => $bestSendHour,
                'channel_response_stats' => $channelStats,
                'last_recalculated_at' => now(),
            ]
        );
    }

    public function recalculateForBusiness(Business $business): int
    {
        $updated = 0;

        Customer::where('business_id', $business->id)
            ->chunkById(100, function ($customers) use ($business, &$updated): void {
                foreach ($customers as $customer) {
                    $this->recalculateForCustomer($business, $customer);
                    $updated++;
                }
            });

        return $updated;
    }

    private function classifyTier(int $paidCount, ?float $avgDays, int $brokenPromises): string
    {
        if ($brokenPromises >= 2 || ($avgDays !== null && $avgDays > 30)) {
            return CustomerPaymentProfile::TIER_HIGH_RISK;
        }

        if ($avgDays !== null && $avgDays > 14) {
            return CustomerPaymentProfile::TIER_SLOW;
        }

        if ($paidCount >= 1 && $avgDays !== null && $avgDays <= 3 && $brokenPromises === 0) {
            return CustomerPaymentProfile::TIER_PROMPT;
        }

        return CustomerPaymentProfile::TIER_STEADY;
    }

    /**
     * @param  array<string, array<string, int>>  $channelStats
     */
    private function resolveBestChannel(Customer $customer, array $channelStats): ?string
    {
        $best = null;
        $bestScore = 0;

        foreach (['whatsapp', 'email', 'sms'] as $ch) {
            $contact = $ch === 'email'
                ? trim((string) ($customer->email ?? ''))
                : trim((string) ($customer->whatsappDigits() ?: ($customer->phone ?? '')));

            if ($contact === '' || ! MessagingDispatchService::isChannelAllowedForCustomer($customer, $ch, 'payment_reminder')) {
                continue;
            }

            $score = (int) ($channelStats[$ch]['score'] ?? 0);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $ch;
            }
        }

        return $best;
    }

    /**
     * @param  list<int>  $hours
     */
    private function resolveModalHour(array $hours): ?int
    {
        if ($hours === []) {
            return null;
        }

        $counts = array_count_values($hours);
        arsort($counts);
        $topHour = array_key_first($counts);

        return $topHour !== null ? max(8, min(19, (int) $topHour)) : null;
    }
}
