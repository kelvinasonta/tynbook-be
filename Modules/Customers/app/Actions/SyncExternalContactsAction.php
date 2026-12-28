<?php

namespace Modules\Customers\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Shared\Services\AuditLogger;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Models\Business;

class SyncExternalContactsAction
{
    public function __construct(
        private readonly EntitlementService $entitlements,
        private readonly AuditLogger $audit,
    ) {}

    public function findBusiness(?int $businessId): ?Business
    {
        return $businessId !== null ? Business::find($businessId) : null;
    }

    public function findUser(?int $userId): ?User
    {
        return $userId !== null ? User::find($userId) : null;
    }

    /**
     * @param  list<array<string, string|null>>  $contacts
     * @return array{0: int, 1: int}
     */
    public function execute(Business $business, User $actor, array $contacts, string $provider): array
    {
        $imported = 0;
        $skipped = 0;
        $limit = $this->entitlements->planFor($business)['customers_limit'] ?? null;

        DB::transaction(function () use ($business, $contacts, $limit, &$imported, &$skipped): void {
            $lockedBusiness = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
            $remainingSlots = $limit !== null
                ? max(0, (int) $limit - $lockedBusiness->customers()->count())
                : null;

            foreach ($contacts as $c) {
                $phone = (string) ($c['phone'] ?? '');
                $email = $c['email'] ? strtolower((string) $c['email']) : null;

                $exists = Customer::where('business_id', $business->id)
                    ->where(function ($q) use ($phone, $email): void {
                        $q->where('phone', $phone);
                        if ($email !== null && $email !== '') {
                            $q->orWhere('email', $email);
                        }
                    })
                    ->exists();

                if ($exists || ($remainingSlots !== null && $remainingSlots <= 0)) {
                    $skipped++;
                    continue;
                }

                $business->customers()->create([
                    'customer_type' => $c['company_name'] ? 'business' : 'individual',
                    'name' => mb_substr((string) $c['name'], 0, 255),
                    'company_name' => $c['company_name'] ? mb_substr((string) $c['company_name'], 0, 255) : null,
                    'phone' => mb_substr($phone, 0, 32),
                    'work_phone' => $c['work_phone'] ? mb_substr((string) $c['work_phone'], 0, 32) : null,
                    'email' => $email ? mb_substr($email, 0, 255) : null,
                    'currency' => $business->currency ?: 'NGN',
                    'department' => $c['department'] ? mb_substr((string) $c['department'], 0, 120) : null,
                    'designation' => $c['designation'] ? mb_substr((string) $c['designation'], 0, 120) : null,
                    'address' => $c['address'] ? mb_substr((string) $c['address'], 0, 500) : null,
                    'credit_limit_kobo' => 0,
                    'payment_terms_days' => 14,
                    'portal_enabled' => true,
                ]);

                $imported++;
                if ($remainingSlots !== null) {
                    $remainingSlots--;
                }
            }
        });

        if ($imported > 0) {
            $this->audit->log($business, $actor, 'customer.imported_oauth', null, [
                'provider' => $provider,
                'imported_count' => $imported,
                'skipped_count' => $skipped,
            ]);
        }

        return [$imported, $skipped];
    }
}
