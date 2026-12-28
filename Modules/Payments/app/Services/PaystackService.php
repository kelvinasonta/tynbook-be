<?php

namespace Modules\Payments\Services;

use Modules\Subscription\Services\EntitlementService;

use Modules\Workspace\Models\Business;
use Modules\Subscription\Models\SubscriptionPayment;
use Modules\Shared\Support\SecurityHelpers;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class PaystackService
{
    public function isConfigured(?string $secretKey = null): bool
    {
        return trim((string) ($secretKey ?? config('services.paystack.secret_key'))) !== '';
    }

    public function planCodeFor(string $planId): ?string
    {
        $code = match ($planId) {
            'growth' => config('services.paystack.growth_plan_code') ?: config('services.paystack.business_plan_code'),
            'business' => config('services.paystack.business_plan_code') ?: config('services.paystack.growth_plan_code'),
            'enterprise' => config('services.paystack.enterprise_plan_code'),
            default => null,
        };

        $trimmed = trim((string) $code);

        return $trimmed !== '' ? $trimmed : null;
    }

    public function planIdForCode(?string $planCode): ?string
    {
        $trimmed = trim((string) $planCode);
        if ($trimmed === '') {
            return null;
        }

        if ($trimmed === $this->planCodeFor('business') || $trimmed === $this->planCodeFor('growth')) {
            return 'business';
        }

        if ($trimmed === $this->planCodeFor('enterprise')) {
            return 'enterprise';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function initializeTransaction(array $payload, ?string $secretKey = null): array
    {
        $secret = trim((string) ($secretKey ?? config('services.paystack.secret_key')));
        if ($secret === '') {
            throw new RuntimeException('Paystack secret key is not configured.');
        }

        if (
            ! isset($payload['plan'])
            && (($payload['metadata']['purpose'] ?? null) === 'saas_subscription')
            && ! empty($payload['metadata']['plan'])
        ) {
            $planCode = $this->planCodeFor((string) $payload['metadata']['plan']);
            if ($planCode !== null) {
                $payload['plan'] = $planCode;
            }
        }

        $baseUrl = rtrim((string) config('services.paystack.base_url', 'https://api.paystack.co'), '/');
        $secrets = [$secret, (string) config('services.paystack.secret_key')];

        try {
            $response = Http::withToken($secret)
                ->acceptJson()
                ->timeout(15)
                ->post("{$baseUrl}/transaction/initialize", $payload);
        } catch (\Throwable $e) {
            throw new RuntimeException(
                SecurityHelpers::redactSecrets($e->getMessage(), $secrets),
                0,
                $e
            );
        }

        if ($response->failed() || ! $response->json('status')) {
            $message = SecurityHelpers::redactSecrets(
                (string) ($response->json('message') ?? 'Failed to initialize Paystack checkout.'),
                $secrets
            );
            throw new RuntimeException($message);
        }

        return (array) $response->json('data', []);
    }

    /**
     * @return array<string, mixed>
     */
    public function verifyTransaction(string $reference, ?string $secretKey = null): array
    {
        $secret = trim((string) ($secretKey ?? config('services.paystack.secret_key')));
        if ($secret === '') {
            throw new RuntimeException('Paystack secret key is not configured.');
        }

        $baseUrl = rtrim((string) config('services.paystack.base_url', 'https://api.paystack.co'), '/');
        $secrets = [$secret, (string) config('services.paystack.secret_key')];

        try {
            $response = Http::withToken($secret)
                ->acceptJson()
                ->timeout(15)
                ->get("{$baseUrl}/transaction/verify/".rawurlencode($reference));
        } catch (\Throwable $e) {
            throw new RuntimeException(
                SecurityHelpers::redactSecrets($e->getMessage(), $secrets),
                0,
                $e
            );
        }

        if ($response->failed() || ! $response->json('status')) {
            $message = SecurityHelpers::redactSecrets(
                (string) ($response->json('message') ?? 'Unable to verify Paystack transaction.'),
                $secrets
            );
            throw new RuntimeException($message);
        }

        return (array) $response->json('data', []);
    }

    /**
     * Activate a confirmed subscription payment and reset grace/cancellation/failure state atomically.
     *
     * @param  array<string, mixed>  $paystackData
     */
    public function activateSubscriptionPayment(SubscriptionPayment $payment, array $paystackData = []): Business
    {
        return DB::transaction(function () use ($payment, $paystackData) {
            /** @var SubscriptionPayment $locked */
            $locked = SubscriptionPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            /** @var Business $business */
            $business = Business::whereKey($locked->business_id)->lockForUpdate()->firstOrFail();

            if ($locked->status === SubscriptionPayment::STATUS_CONFIRMED) {
                return $business;
            }

            $invoiceCode = $locked->invoice_code
                ?: ($paystackData['invoice_code'] ?? $paystackData['invoice']['invoice_code'] ?? null);

            $locked->update([
                'status' => SubscriptionPayment::STATUS_CONFIRMED,
                'failure_reason' => null,
                'invoice_code' => $invoiceCode,
                'paid_at' => now(),
                'metadata' => array_merge($locked->metadata ?? [], ['paystack_verify' => $paystackData]),
            ]);

            $customerCode = $paystackData['customer']['customer_code'] ?? null;
            $subscriptionCode = $paystackData['subscription_code']
                ?? $paystackData['subscription']['subscription_code']
                ?? $paystackData['plan_object']['subscription_code']
                ?? null;
            $emailToken = $paystackData['email_token']
                ?? $paystackData['subscription']['email_token']
                ?? $paystackData['plan_object']['email_token']
                ?? null;

            $nextPaymentRaw = $paystackData['next_payment_date']
                ?? $paystackData['subscription']['next_payment_date']
                ?? null;
            $existingRenewsAt = $business->owner?->plan_renews_at ?? $business->plan_renews_at;
            $baseDate = ($locked->billing_period === 'annual'
                && $business->plan === $locked->plan
                && $existingRenewsAt !== null
                && $existingRenewsAt->gt(now()))
                ? $existingRenewsAt->copy()
                : now();
            $fallbackRenewal = $locked->billing_period === 'annual' ? $baseDate->addYear() : now()->addMonth();
            $renewsAt = $this->parsePaystackDate($nextPaymentRaw) ?? $fallbackRenewal;

            $stateAttributes = [
                'plan' => $locked->plan,
                'subscription_status' => 'active',
                'plan_started_at' => $business->plan_started_at ?? now(),
                'plan_renews_at' => $renewsAt,
                'grace_ends_at' => null,
                'cancelled_at' => null,
                'pending_downgrade_plan' => null,
                'failed_payment_attempts' => 0,
                'paystack_customer_code' => $customerCode ?: ($business->owner?->paystack_customer_code ?? $business->paystack_customer_code),
                'paystack_subscription_code' => $subscriptionCode ?: ($business->owner?->paystack_subscription_code ?? $business->paystack_subscription_code),
                'paystack_email_token' => $emailToken ?: ($business->owner?->paystack_email_token ?? $business->paystack_email_token),
            ];

            if ($business->owner) {
                app(EntitlementService::class)->applyOwnerSubscriptionState($business->owner, $stateAttributes, $business);
            } else {
                $business->update($stateAttributes);
            }

            return $business->fresh();
        });
    }

    /**
     * Record a failed renewal invoice/charge and move the workspace into grace period (or downgrade if expired).
     */
    public function recordFailedRenewal(
        Business $business,
        string $reason,
        ?string $reference = null,
        ?string $invoiceCode = null
    ): Business {
        return DB::transaction(function () use ($business, $reason, $reference, $invoiceCode) {
            /** @var Business $lockedBusiness */
            $lockedBusiness = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();

            $existing = null;
            if ($reference !== null && trim($reference) !== '') {
                $existing = SubscriptionPayment::where('business_id', $lockedBusiness->id)
                    ->where('reference', trim($reference))
                    ->lockForUpdate()
                    ->first();
            } elseif ($invoiceCode !== null && trim($invoiceCode) !== '') {
                $existing = SubscriptionPayment::where('business_id', $lockedBusiness->id)
                    ->where('invoice_code', trim($invoiceCode))
                    ->lockForUpdate()
                    ->first();
            }

            if ($existing && $existing->status === SubscriptionPayment::STATUS_FAILED) {
                return $lockedBusiness;
            }

            if ($existing && $existing->status === SubscriptionPayment::STATUS_CONFIRMED) {
                return $lockedBusiness;
            }

            $planId = $lockedBusiness->plan ?: 'starter';
            $planConfig = app(EntitlementService::class)->getPlan($planId) ?? EntitlementService::PLANS['starter'];
            $cleanReason = Str::limit(trim($reason) !== '' ? $reason : 'Subscription renewal payment failed.', 250, '');

            if ($existing) {
                $existing->update([
                    'status' => SubscriptionPayment::STATUS_FAILED,
                    'failure_reason' => $cleanReason,
                    'invoice_code' => $invoiceCode ?: $existing->invoice_code,
                ]);
            } else {
                SubscriptionPayment::create([
                    'business_id' => $lockedBusiness->id,
                    'user_id' => $lockedBusiness->owner_id,
                    'plan' => $planId,
                    'billing_period' => 'monthly',
                    'amount_kobo' => (int) ($planConfig['price_kobo'] ?? 0),
                    'reference' => ($reference !== null && trim($reference) !== '')
                        ? trim($reference)
                        : ('FAIL-'.$lockedBusiness->id.'-'.strtoupper(Str::random(10))),
                    'invoice_code' => $invoiceCode,
                    'provider' => 'paystack',
                    'status' => SubscriptionPayment::STATUS_FAILED,
                    'failure_reason' => $cleanReason,
                    'metadata' => ['event' => 'renewal_failed'],
                ]);
            }

            $attempts = ((int) $lockedBusiness->failed_payment_attempts) + 1;
            $graceDays = max(1, (int) config('billing.grace_period_days', 7));
            $graceEndsAt = $lockedBusiness->grace_ends_at ?? now()->addDays($graceDays);

            $graceExpired = now()->gt($graceEndsAt);
            if ($graceExpired || ($attempts >= 3 && $lockedBusiness->grace_ends_at !== null && now()->gt($lockedBusiness->grace_ends_at))) {
                $stateAttributes = [
                    'plan' => 'starter',
                    'subscription_status' => 'active',
                    'grace_ends_at' => null,
                    'pending_downgrade_plan' => null,
                    'failed_payment_attempts' => $attempts,
                    'paystack_subscription_code' => null,
                    'paystack_email_token' => null,
                ];
            } else {
                $stateAttributes = [
                    'subscription_status' => 'grace_period',
                    'grace_ends_at' => $graceEndsAt,
                    'failed_payment_attempts' => $attempts,
                ];
            }

            if ($lockedBusiness->owner) {
                app(EntitlementService::class)->applyOwnerSubscriptionState($lockedBusiness->owner, $stateAttributes, $lockedBusiness);
            } else {
                $lockedBusiness->update($stateAttributes);
            }

            return $lockedBusiness->fresh();
        });
    }

    /**
     * Disable the remote Paystack recurring subscription if live credentials and tokens are present.
     */
    public function disableRemoteSubscription(Business $business, ?string $secretKey = null): bool
    {
        $secret = trim((string) ($secretKey ?? config('services.paystack.secret_key')));
        $subscriptionCode = trim((string) $business->paystack_subscription_code);
        $emailToken = trim((string) $business->paystack_email_token);

        if ($secret === '' || $subscriptionCode === '' || $emailToken === '') {
            Log::info('Skipping remote Paystack subscription disable (sandbox or missing subscription tokens).', [
                'business_id' => $business->id,
                'has_secret' => $secret !== '',
                'has_subscription_code' => $subscriptionCode !== '',
                'has_email_token' => $emailToken !== '',
            ]);

            return false;
        }

        $baseUrl = rtrim((string) config('services.paystack.base_url', 'https://api.paystack.co'), '/');
        $secrets = [$secret, (string) config('services.paystack.secret_key'), $emailToken];

        try {
            $response = Http::withToken($secret)
                ->acceptJson()
                ->timeout(15)
                ->post("{$baseUrl}/subscription/disable", [
                    'code' => $subscriptionCode,
                    'token' => $emailToken,
                ]);

            if ($response->successful() && $response->json('status')) {
                return true;
            }

            Log::warning('Paystack remote subscription disable returned non-success status.', [
                'business_id' => $business->id,
                'status' => $response->status(),
                'message' => SecurityHelpers::redactSecrets((string) $response->json('message', ''), $secrets),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Paystack remote subscription disable failed.', [
                'business_id' => $business->id,
                'error' => SecurityHelpers::redactSecrets($e->getMessage(), $secrets),
            ]);
        }

        return false;
    }

    /**
     * Cancel a business subscription immediately or at the end of the current billing period.
     */
    public function cancelSubscription(Business $business, ?string $targetPlan = null, bool $immediate = false): Business
    {
        return DB::transaction(function () use ($business, $targetPlan, $immediate) {
            /** @var Business $locked */
            $locked = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();

            $hasRemote = $this->isConfigured()
                && ! empty($locked->paystack_subscription_code)
                && ! empty($locked->paystack_email_token);

            $remoteDisabled = ! $hasRemote || $this->disableRemoteSubscription($locked);
            if (! $remoteDisabled) {
                throw new RuntimeException('Unable to cancel remote Paystack subscription. Please retry before modifying local billing state.');
            }

            $resolvedTarget = $targetPlan ?: 'starter';
            $entitlements = app(\Modules\Subscription\Services\EntitlementService::class);
            $effectiveCurrent = $entitlements->resolveEffectivePlanId($locked);

            if ($immediate || $effectiveCurrent === 'starter') {
                $stateAttributes = [
                    'plan' => $resolvedTarget,
                    'subscription_status' => 'active',
                    'cancelled_at' => now(),
                    'grace_ends_at' => null,
                    'pending_downgrade_plan' => null,
                    'plan_renews_at' => $resolvedTarget === 'starter' ? null : ($locked->owner?->plan_renews_at ?? $locked->plan_renews_at),
                    'paystack_subscription_code' => null,
                    'paystack_email_token' => null,
                ];
            } else {
                $renewsAt = $locked->owner?->plan_renews_at ?? $locked->plan_renews_at ?? now()->addMonth();
                $stateAttributes = [
                    'subscription_status' => 'cancelled',
                    'cancelled_at' => now(),
                    'pending_downgrade_plan' => $resolvedTarget,
                    'plan_renews_at' => $renewsAt,
                ];
            }

            if ($locked->owner) {
                $entitlements->applyOwnerSubscriptionState($locked->owner, $stateAttributes, $locked);
            } else {
                $locked->update($stateAttributes);
            }

            return $locked->fresh();
        });
    }

    private function parsePaystackDate(mixed $raw): ?Carbon
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            return Carbon::parse($raw);
        } catch (\Throwable) {
            return null;
        }
    }
}
