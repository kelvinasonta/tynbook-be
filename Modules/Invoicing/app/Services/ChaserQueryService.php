<?php

namespace Modules\Invoicing\Services;

use Modules\Workspace\Models\Business;
use Modules\Notifications\Models\ChaserLog;
use Modules\Notifications\Models\ChaserRule;
use Modules\Customers\Models\Customer;
use Modules\Notifications\Services\MessagingDispatchService;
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
        return [
            'has_whatsapp_credentials' => $business->has_whatsapp_credentials,
            'has_termii_credentials' => $business->has_termii_credentials,
            'whatsapp_phone_number_id' => $business->whatsapp_phone_number_id,
            'whatsapp_api_version' => $business->whatsapp_api_version ?: 'v20.0',
            'whatsapp_template_namespace' => $business->whatsapp_template_namespace,
            'termii_sender_id' => $business->termii_sender_id,
            'termii_channel' => $business->termii_channel ?: 'generic',
            'notification_preferences' => MessagingDispatchService::resolveBusinessPreferences($business),
        ];
    }
}
