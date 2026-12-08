<?php

namespace Modules\Notifications\Services;

use Modules\Auth\Models\User;
use Modules\Notifications\Events\BusinessActivityBroadcast;
use Modules\Notifications\Events\InAppNotificationCreated;
use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\InAppNotification;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Support\Facades\Log;
use Throwable;

class InAppNotificationService
{
    public function __construct(
        private readonly TenantDatabaseManager $tenancy,
    ) {}

    /**
     * Persist an in-app notification into the company's isolated tenant table and broadcast via Laravel Reverb.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function notify(
        Business $business,
        string $type,
        string $title,
        string $body,
        ?int $userId = null,
        ?int $actorId = null,
        string $severity = 'info',
        ?string $actionUrl = null,
        ?string $entityType = null,
        ?int $entityId = null,
        array $metadata = []
    ): InAppNotification {
        /** @var InAppNotification $notification */
        $notification = $this->tenancy->runForBusiness($business, function () use (
            $userId,
            $actorId,
            $type,
            $title,
            $body,
            $severity,
            $actionUrl,
            $entityType,
            $entityId,
            $metadata
        ): InAppNotification {
            return InAppNotification::create([
                'user_id' => $userId,
                'actor_id' => $actorId,
                'type' => $type,
                'title' => $title,
                'body' => $body,
                'severity' => $severity,
                'action_url' => $actionUrl,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'metadata' => $metadata !== [] ? $metadata : null,
            ]);
        });

        $userUuid = $userId !== null ? User::whereKey($userId)->value('uuid') : null;

        $this->safeBroadcast(new InAppNotificationCreated(
            $business->id,
            $userId,
            $notification->toArray(),
            $business->uuid,
            $userUuid ? (string) $userUuid : null,
        ));

        return $notification;
    }

    /**
     * Broadcast real-time domain pulse (live dashboard updates, payment updates, team activity) via Laravel Reverb.
     *
     * @param  array<string, mixed>  $payload
     */
    public function pulse(Business $business, string $eventType, array $payload = []): void
    {
        $this->safeBroadcast(new BusinessActivityBroadcast(
            $business->id,
            $eventType,
            $payload,
            $business->uuid,
        ));
    }

    private function safeBroadcast(object $event): void
    {
        try {
            $driver = (string) config('broadcasting.default', 'null');
            if ($driver !== '' && $driver !== 'null') {
                broadcast($event);
            }
        } catch (Throwable $e) {
            // Never fail core financial transactions if Reverb socket server is offline locally
            Log::warning('Reverb broadcast skipped: '.$e->getMessage());
        }
    }
}
