<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class PurgeOrganizationAction
{
    public function __construct(
        private readonly TenantDatabaseManager $tenancy,
    ) {}

    /**
     * @return array{deleted_business_id: int, deleted_name: string}
     */
    public function execute(Business $business, User $user, string $confirmBusinessName, ?string $ip): array
    {
        if (trim($confirmBusinessName) !== $business->name) {
            abort(422, "Confirmation name must exactly match '{$business->name}'.");
        }

        $deletedId = $business->id;
        $deletedName = $business->name;
        $logoPath = $business->logo_path;

        Storage::disk((string) config('filesystems.private_disk', 's3'))->deleteDirectory("tenants/{$deletedId}");
        if (! empty($logoPath) && Storage::disk((string) config('filesystems.public_disk', 's3'))->exists($logoPath)) {
            Storage::disk((string) config('filesystems.public_disk', 's3'))->delete($logoPath);
        }

        $this->tenancy->dropTenantSchema($business);

        DB::transaction(function () use ($business, $user, $deletedId): void {
            $nextBusiness = $user->businesses()
                ->where('businesses.id', '!=', $deletedId)
                ->whereNotIn('businesses.status', ['suspended', 'archived', 'plan_locked'])
                ->wherePivot('status', '!=', 'suspended')
                ->first();

            if ((int) $user->active_business_id === $deletedId) {
                $user->forceFill(['active_business_id' => $nextBusiness?->id])->save();
            }

            DB::table('invoices')->where('business_id', $deletedId)->delete();
            DB::table('customers')->where('business_id', $deletedId)->delete();
            $business->forceDelete();
        });

        Log::info('Organization permanently deleted by owner.', [
            'business_id' => $deletedId,
            'business_name' => $deletedName,
            'actor_id' => $user->id,
            'actor_email' => $user->email,
            'ip' => $ip,
        ]);

        return [
            'deleted_business_id' => $deletedId,
            'deleted_name' => $deletedName,
        ];
    }
}
