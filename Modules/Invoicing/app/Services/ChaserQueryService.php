<?php

namespace Modules\Invoicing\Services;

use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\CustomerPaymentProfile;
use Modules\Invoicing\Models\Invoice;
use Modules\Notifications\Models\ChaserLog;
use Modules\Notifications\Models\ChaserRule;
use Modules\Notifications\Services\MessagingDispatchService;
use Modules\Notifications\Services\WhatsAppCredentialResolver;
use Modules\Workspace\Models\Business;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;

class ChaserQueryService
{
    /**
     * @return Collection<int, ChaserRule>
     */
    public function listRules(Business $business): Collection
    {
        return ChaserRule::where('business_id', $business->id)
            ->orderBy('trigger_days_offset')
            ->get();
    }

    public function paginateLogs(
        Business $business,
        ?string $status,
        ?string $channel,
        ?string $eventType,
        ?string $search = null,
        int $perPage = 50
    ): LengthAwarePaginator {
        $needle = trim((string) $search);

        return ChaserLog::where('business_id', $business->id)
            ->when($status && $status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($channel && $channel !== 'all', fn ($q) => $q->where('channel', $channel))
            ->when($eventType && $eventType !== 'all', fn ($q) => $q->where('event_type', $eventType))
            ->when($needle !== '', function ($q) use ($needle) {
                $like = '%'.addcslashes($needle, '%_\\').'%';
                $q->where(function ($sub) use ($like) {
                    $sub->where('recipient', 'like', $like)
                        ->orWhere('message_preview', 'like', $like)
                        ->orWhereHas('invoice', fn ($iq) => $iq->where('invoice_number', 'like', $like))
                        ->orWhereHas('customer', fn ($cq) => $cq
                            ->where('name', 'like', $like)
                            ->orWhere('company_name', 'like', $like));
                });
            })
            ->with([
                'invoice:id,invoice_number,net_payable_kobo,paid_kobo',
                'customer:id,name,company_name',
                'rule:id,name',
            ])
            ->latest('created_at')
            ->latest('id')
            ->paginate($perPage);
    }

    /**
     * @return Collection<int, ChaserLog>
     */
    public function listLogs(
        Business $business,
        ?string $status,
        ?string $channel,
        ?string $eventType
    ): Collection {
        return ChaserLog::where('business_id', $business->id)
            ->when($status && $status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($channel && $channel !== 'all', fn ($q) => $q->where('channel', $channel))
            ->when($eventType && $eventType !== 'all', fn ($q) => $q->where('event_type', $eventType))
            ->with([
                'invoice:id,invoice_number,net_payable_kobo,paid_kobo',
                'customer:id,name,company_name',
                'rule:id,name',
            ])
            ->latest('created_at')
            ->latest('id')
            ->limit(100)
            ->get();
    }

    public function paginateCustomerHistory(Business $business, Customer $customer, int $perPage): LengthAwarePaginator
    {
        return ChaserLog::where('business_id', $business->id)
            ->where(function ($q) use ($customer) {
                $q->where('customer_id', $customer->id)
                    ->orWhereHas('invoice', fn ($iq) => $iq->where('customer_id', $customer->id));
            })
            ->with([
                'invoice:id,invoice_number,net_payable_kobo,paid_kobo',
                'rule:id,name',
                'receipt:id,receipt_number',
            ])
            ->latest('sent_at')
            ->latest('id')
            ->paginate($perPage);
    }

    /**
     * @return array<string, mixed>
     */
    public function formatChannelSettings(Business $business): array
    {
        $resolver = app(WhatsAppCredentialResolver::class);
        $resolvedWa = $resolver->resolveWhatsApp($business);
        $resolvedTermii = $resolver->resolveTermii($business);
        $platformWa = $resolver->resolvePlatformWhatsApp($business->whatsapp_template_namespace ?: null);
        $platformTermii = $resolver->resolveTermii(null);

        return [
            'whatsapp_mode' => $business->whatsapp_mode ?: 'auto',
            'has_whatsapp_credentials' => $business->has_whatsapp_credentials,
            'has_whatsapp_app_secret' => $business->has_whatsapp_app_secret,
            'has_termii_credentials' => $business->has_termii_credentials,
            'effective_whatsapp_source' => $resolvedWa['source'],
            'effective_whatsapp_phone_number_id' => $resolvedWa['phone_number_id'] !== '' ? $resolvedWa['phone_number_id'] : null,
            'platform_whatsapp_available' => ($platformWa['source'] ?? 'unconfigured') !== 'unconfigured',
            'effective_termii_source' => $resolvedTermii['source'],
            'platform_termii_available' => ($platformTermii['source'] ?? 'unconfigured') !== 'unconfigured',
            'whatsapp_phone_number_id' => $business->whatsapp_phone_number_id,
            'whatsapp_api_version' => $business->whatsapp_api_version ?: 'v20.0',
            'whatsapp_template_namespace' => $business->whatsapp_template_namespace,
            'owner_daily_brief_enabled' => (bool) $business->owner_daily_brief_enabled,
            'owner_daily_brief_hour' => (int) ($business->owner_daily_brief_hour ?? 8),
            'owner_daily_brief_timezone' => $business->owner_daily_brief_timezone ?: 'Africa/Lagos',
            'termii_sender_id' => $business->termii_sender_id,
            'termii_channel' => $business->termii_channel ?: 'generic',
            'notification_preferences' => MessagingDispatchService::resolveBusinessPreferences($business),
        ];
    }

    public function paginatePromises(Business $business, ?string $state = null, int $perPage = 25): LengthAwarePaginator
    {
        $tz = $business->timezone ?: 'Africa/Lagos';
        $today = now($tz)->toDateString();

        $query = Invoice::where('business_id', $business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereNotNull('promised_pay_date')
            ->with(['customer:id,uuid,name,company_name,email,phone'])
            ->orderBy('promised_pay_date');

        if ($state === 'active') {
            $query->where('status', '!=', Invoice::STATUS_PAID)
                ->where('status', '!=', Invoice::STATUS_VOID)
                ->whereDate('promised_pay_date', '>=', $today);
        } elseif ($state === 'broken') {
            $query->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE])
                ->whereRaw('(net_payable_kobo - paid_kobo) > 0')
                ->whereDate('promised_pay_date', '<', $today);
        }

        return $query->paginate($perPage);
    }

    public function paginatePayerProfiles(Business $business, ?string $tier = null, int $perPage = 25): LengthAwarePaginator
    {
        return CustomerPaymentProfile::where('business_id', $business->id)
            ->when($tier !== null && $tier !== '' && $tier !== 'all', fn ($q) => $q->where('payer_tier', $tier))
            ->with(['customer:id,uuid,name,company_name,email,phone'])
            ->orderByDesc('broken_promises_count')
            ->orderByDesc('avg_days_to_pay')
            ->paginate($perPage);
    }
}
