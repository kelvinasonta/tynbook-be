<?php

namespace App\Services\Admin;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Crypt;
use Modules\Auth\Models\User;
use Modules\Notifications\Models\GlobalNotificationTemplate;
use Modules\Payments\Models\Payment;
use Modules\Payments\Services\PaymentGatewayManager;
use Modules\Shared\Services\PlatformBrand;
use Modules\Shared\Support\SecurityHelpers;
use Modules\Subscription\Models\PlatformPlan;
use Modules\Subscription\Models\SubscriptionPayment;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Models\CmsPage;
use Modules\Workspace\Models\PlatformAnnouncement;
use Modules\Workspace\Models\PlatformSetting;
use Modules\Workspace\Models\SupportTicket;

class AdminPlatformService
{
    public function __construct(
        private readonly EntitlementService $entitlements,
        private readonly PaymentGatewayManager $gateways,
    ) {}

    /**
     * @return Collection<int, PlatformPlan>
     */
    public function listPlans(): Collection
    {
        if (! PlatformPlan::query()->exists()) {
            foreach ($this->entitlements->plans() as $planKey => $def) {
                PlatformPlan::firstOrCreate(
                    ['plan_key' => (string) $planKey],
                    [
                        'name' => (string) ($def['name'] ?? ucfirst((string) $planKey)),
                        'price_kobo' => (int) ($def['price_kobo'] ?? 0),
                        'monthly_invoices_limit' => $def['monthly_invoices_limit'] ?? null,
                        'team_members_limit' => $def['team_members_limit'] ?? null,
                        'modules' => array_keys(config('modules.modules', [])),
                        'features' => $def['features'] ?? [],
                        'is_active' => true,
                    ],
                );
            }
        }

        return PlatformPlan::orderBy('price_kobo')->get();
    }

    public function paginateUsers(string $search, ?string $isSuperAdmin, ?string $isSuspended, int $perPage): LengthAwarePaginator
    {
        return User::query()
            ->when($search !== '', function ($q) use ($search): void {
                $escaped = SecurityHelpers::escapeLike($search);
                $q->where(function ($sub) use ($escaped): void {
                    $sub->where('name', 'like', "%{$escaped}%")
                        ->orWhere('email', 'like', "%{$escaped}%");
                });
            })
            ->when($isSuperAdmin !== null && $isSuperAdmin !== '', fn ($q) => $q->where('is_super_admin', filter_var($isSuperAdmin, FILTER_VALIDATE_BOOLEAN)))
            ->when($isSuspended !== null && $isSuspended !== '', fn ($q) => $q->where('is_suspended', filter_var($isSuspended, FILTER_VALIDATE_BOOLEAN)))
            ->withCount(['businesses', 'ownedBusinesses'])
            ->with('businesses:id,name,slug,status')
            ->latest('id')
            ->paginate(min(100, max(1, $perPage)));
    }

    /**
     * @return array<string, mixed>
     */
    public function transactions(string $type, string $status, ?string $businessId, string $search, int $limit): array
    {
        $limit = min(100, max(1, $limit));

        $subscriptionPayments = collect();
        if ($type === 'all' || $type === 'subscription') {
            $subscriptionPayments = SubscriptionPayment::query()
                ->when($businessId !== null && $businessId !== '', fn ($q) => $q->where('business_id', (int) $businessId))
                ->when($status !== '' && $status !== 'all', fn ($q) => $q->where('status', $status))
                ->when($search !== '', function ($q) use ($search): void {
                    $escaped = SecurityHelpers::escapeLike($search);
                    $q->where('reference', 'like', "%{$escaped}%");
                })
                ->with(['business:id,name,slug', 'user:id,name,email'])
                ->latest('id')
                ->limit($limit)
                ->get();
        }

        $invoicePayments = collect();
        if ($type === 'all' || $type === 'invoice_payment') {
            $invoicePayments = Payment::query()
                ->when($businessId !== null && $businessId !== '', fn ($q) => $q->where('business_id', (int) $businessId))
                ->when($status !== '' && $status !== 'all', fn ($q) => $q->where('status', $status))
                ->when($search !== '', function ($q) use ($search): void {
                    $escaped = SecurityHelpers::escapeLike($search);
                    $q->where(function ($sub) use ($escaped): void {
                        $sub->where('reference', 'like', "%{$escaped}%")
                            ->orWhere('payer_name', 'like', "%{$escaped}%");
                    });
                })
                ->with(['business:id,name,slug', 'invoice:id,invoice_number', 'customer:id,name,company_name'])
                ->latest('id')
                ->limit($limit)
                ->get();
        }

        $unified = collect()
            ->concat($subscriptionPayments->map(fn (SubscriptionPayment $sp): array => [
                'type' => 'subscription',
                'id' => $sp->id,
                'business_id' => $sp->business_id,
                'business' => $sp->business,
                'reference' => $sp->reference,
                'amount_kobo' => $sp->amount_kobo,
                'status' => $sp->status,
                'channel' => $sp->provider,
                'description' => "Plan: {$sp->plan} ({$sp->billing_period})",
                'timestamp' => ($sp->paid_at ?? $sp->created_at)?->toIso8601String(),
                'raw' => $sp,
            ]))
            ->concat($invoicePayments->map(fn (Payment $p): array => [
                'type' => 'invoice_payment',
                'id' => $p->id,
                'business_id' => $p->business_id,
                'business' => $p->business,
                'reference' => $p->reference,
                'amount_kobo' => $p->amount_kobo,
                'status' => $p->status,
                'channel' => $p->method,
                'description' => $p->invoice ? "Invoice {$p->invoice->invoice_number}" : 'Invoice payment',
                'timestamp' => ($p->paid_at ?? $p->created_at)?->toIso8601String(),
                'raw' => $p,
            ]))
            ->sortByDesc('timestamp')
            ->take($limit)
            ->values();

        $subAgg = SubscriptionPayment::query()
            ->selectRaw(
                'COUNT(*) as total_count, COALESCE(SUM(CASE WHEN status = ? THEN amount_kobo ELSE 0 END), 0) as confirmed_kobo',
                [SubscriptionPayment::STATUS_CONFIRMED]
            )
            ->first();

        $payAgg = Payment::query()
            ->selectRaw(
                'COUNT(*) as total_count, COALESCE(SUM(CASE WHEN status = ? THEN amount_kobo ELSE 0 END), 0) as confirmed_kobo',
                [Payment::STATUS_CONFIRMED]
            )
            ->first();

        $subConfirmedKobo = (int) ($subAgg->confirmed_kobo ?? 0);
        $invConfirmedKobo = (int) ($payAgg->confirmed_kobo ?? 0);

        return [
            'summary' => [
                'subscription_confirmed_kobo' => $subConfirmedKobo,
                'invoice_payments_confirmed_kobo' => $invConfirmedKobo,
                'total_confirmed_volume_kobo' => $subConfirmedKobo + $invConfirmedKobo,
                'subscription_payments_count' => (int) ($subAgg->total_count ?? 0),
                'invoice_payments_count' => (int) ($payAgg->total_count ?? 0),
            ],
            'subscription_payments' => $subscriptionPayments->values(),
            'invoice_payments' => $invoicePayments->values(),
            'unified_transactions' => $unified,
        ];
    }

    /**
     * @return Collection<int, CmsPage>
     */
    public function listCmsPages(): Collection
    {
        return CmsPage::orderBy('id')->limit(500)->get();
    }

    /**
     * @return Collection<int, PlatformAnnouncement>
     */
    public function listAnnouncements(): Collection
    {
        return PlatformAnnouncement::latest('id')->limit(500)->get();
    }

    /**
     * @return Collection<int, GlobalNotificationTemplate>
     */
    public function listTemplates(): Collection
    {
        return GlobalNotificationTemplate::orderBy('id')->limit(500)->get();
    }

    /**
     * @return array<string, mixed>
     */
    public function settingsPayload(): array
    {
        $items = PlatformSetting::orderBy('key')->get()->map(function (PlatformSetting $s) {
            return [
                'id' => $s->id,
                'key' => $s->key,
                'value' => $this->maskSettingValue($s->key, $s->value),
                'updated_by' => $s->updated_by,
                'created_at' => $s->created_at,
                'updated_at' => $s->updated_at,
            ];
        });

        $brand = PlatformBrand::get();
        $defaultMaintenanceMessage = $brand['site_name'].' Business OS is undergoing scheduled maintenance. Please try again shortly.';
        $map = $items->mapWithKeys(fn (array $s) => [$s['key'] => $s['value']])->all();
        $maintenance = $map['maintenance_mode'] ?? ['enabled' => false, 'message' => $defaultMaintenanceMessage];

        return [
            'settings' => $map,
            'items' => $items->values(),
            'brand' => $brand,
            'active_payment_provider' => $this->gateways->activeProviderKey(),
            'payment_providers' => $this->gateways->availableProviders(),
            'maintenance_mode' => [
                'enabled' => (bool) ($maintenance['enabled'] ?? false),
                'message' => (string) ($maintenance['message'] ?? $defaultMaintenanceMessage),
            ],
        ];
    }

    public function paginateTickets(string $status, string $priority, ?string $businessId, string $search, int $perPage): LengthAwarePaginator
    {
        return SupportTicket::query()
            ->when($status !== '' && $status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($priority !== '' && $priority !== 'all', fn ($q) => $q->where('priority', $priority))
            ->when($businessId !== null && $businessId !== '', fn ($q) => $q->where('business_id', (int) $businessId))
            ->when($search !== '', function ($q) use ($search): void {
                $escaped = SecurityHelpers::escapeLike($search);
                $q->where(function ($sub) use ($escaped): void {
                    $sub->where('ticket_number', 'like', "%{$escaped}%")
                        ->orWhere('subject', 'like', "%{$escaped}%")
                        ->orWhere('category', 'like', "%{$escaped}%");
                });
            })
            ->with(['business:id,name,slug', 'user:id,name,email', 'assignee:id,name,email'])
            ->withCount('replies')
            ->latest('last_reply_at')
            ->latest('id')
            ->paginate(min(100, max(1, $perPage)));
    }

    public function loadTicketDetail(SupportTicket $ticket): SupportTicket
    {
        return $ticket->load([
            'business:id,name,slug',
            'user:id,name,email',
            'assignee:id,name,email',
            'replies' => fn ($q) => $q->with('user:id,name,email')->orderBy('id'),
        ]);
    }

    private function maskSettingValue(string $key, mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if ($key === 'whatsapp_default') {
            return $this->maskSecretKeys($value, ['access_token', 'app_secret', 'verify_token']);
        }

        if ($key === 'termii_default') {
            return $this->maskSecretKeys($value, ['api_key']);
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $secretKeys
     * @return array<string, mixed>
     */
    private function maskSecretKeys(array $payload, array $secretKeys): array
    {
        foreach ($secretKeys as $secretKey) {
            $raw = $payload[$secretKey] ?? null;
            unset($payload[$secretKey]);

            $plaintext = '';
            if (is_string($raw) && $raw !== '') {
                try {
                    $plaintext = Crypt::decryptString($raw);
                } catch (DecryptException) {
                    $plaintext = $raw;
                }
            }

            $payload["has_{$secretKey}"] = $plaintext !== '';
            $payload["{$secretKey}_masked"] = $this->maskToken($plaintext);
        }

        return $payload;
    }

    private function maskToken(string $plaintext): ?string
    {
        if ($plaintext === '') {
            return null;
        }

        $len = strlen($plaintext);
        if ($len <= 8) {
            return str_repeat('*', $len);
        }

        return substr($plaintext, 0, 3).'...'.substr($plaintext, -4);
    }
}
