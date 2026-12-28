<?php

namespace Modules\Subscription\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Subscription\Events\SubscriptionDowngradedEvent;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Models\Business;

class EnforceSubscriptionExpirationsCommand extends Command
{
    protected $signature = 'tynbook:enforce-subscription-expirations';

    protected $description = 'Apply scheduled downgrades and expire lapsed paid subscriptions whose grace or billing period has ended';

    public function handle(EntitlementService $entitlements): int
    {
        $now = now();
        $graceDays = max(1, (int) config('billing.grace_period_days', 7));
        $graceEntered = 0;
        $processed = 0;

        // 1. Move unrenewed active paid subscriptions past plan_renews_at into the 7-day grace period
        $lapsedActive = Business::with('owner')
            ->where('plan', '!=', 'starter')
            ->where('subscription_status', 'active')
            ->whereNotNull('plan_renews_at')
            ->where('plan_renews_at', '<=', $now)
            ->get();

        foreach ($lapsedActive as $business) {
            $renewsAt = $business->owner?->plan_renews_at ?? $business->plan_renews_at ?? $now;
            $graceEndsAt = $renewsAt->copy()->addDays($graceDays);

            if ($graceEndsAt->gt($now)) {
                $attributes = [
                    'subscription_status' => 'grace_period',
                    'grace_ends_at' => $graceEndsAt,
                ];

                if ($business->owner) {
                    $entitlements->applyOwnerSubscriptionState($business->owner, $attributes, $business);
                } else {
                    $business->update($attributes);
                }

                $graceEntered++;

                continue;
            }

            // If already past the 7-day grace window, downgrade immediately below
            $business->update(['subscription_status' => 'grace_period', 'grace_ends_at' => $graceEndsAt]);
        }

        // 2. Downgrade cancelled plans at period end and grace-period plans whose 7-day grace expired
        $expired = Business::with('owner')
            ->where('plan', '!=', 'starter')
            ->where(function ($q) use ($now): void {
                $q->where(function ($sub) use ($now): void {
                    $sub->where('subscription_status', 'cancelled')
                        ->whereNotNull('plan_renews_at')
                        ->where('plan_renews_at', '<=', $now);
                })->orWhere(function ($sub) use ($now): void {
                    $sub->whereIn('subscription_status', ['grace_period', 'past_due'])
                        ->whereNotNull('grace_ends_at')
                        ->where('grace_ends_at', '<=', $now);
                });
            })
            ->get();

        foreach ($expired as $business) {
            $downgraded = DB::transaction(function () use ($business, $entitlements, $now): ?array {
                /** @var Business|null $locked */
                $locked = Business::with('owner')->whereKey($business->id)->lockForUpdate()->first();
                if (! $locked || $locked->plan === 'starter') {
                    return null;
                }
                if ($locked->subscription_status === 'active'
                    && $locked->plan_renews_at !== null
                    && $locked->plan_renews_at->gt($now)) {
                    return null;
                }

                $previousPlan = $entitlements->normalizePlanId((string) $locked->plan);
                $targetPlan = $entitlements->normalizePlanId((string) ($locked->pending_downgrade_plan ?: 'starter'));

                $attributes = [
                    'plan' => $targetPlan,
                    'subscription_status' => 'active',
                    'pending_downgrade_plan' => null,
                    'grace_ends_at' => null,
                    'cancelled_at' => null,
                    'plan_renews_at' => $targetPlan === 'starter' ? null : $locked->plan_renews_at,
                    'paystack_subscription_code' => $targetPlan === 'starter' ? null : $locked->paystack_subscription_code,
                    'paystack_email_token' => $targetPlan === 'starter' ? null : $locked->paystack_email_token,
                ];

                if ($locked->owner) {
                    $entitlements->applyOwnerSubscriptionState($locked->owner, $attributes, $locked);
                    $entitlements->syncOwnerWorkspaces($locked->owner, $targetPlan);
                } else {
                    $locked->update($attributes);
                }

                return [$locked->fresh() ?? $locked, $previousPlan, $targetPlan];
            });

            if ($downgraded !== null) {
                [$freshBiz, $previousPlan, $targetPlan] = $downgraded;
                SubscriptionDowngradedEvent::dispatch($freshBiz, $previousPlan, $targetPlan);
                $processed++;
            }
        }

        $this->info("Moved {$graceEntered} subscription(s) into grace period and processed {$processed} expiration(s).");

        return self::SUCCESS;
    }
}
