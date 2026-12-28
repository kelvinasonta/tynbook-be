<?php

namespace App\Actions\Admin;

use App\Services\Seo\SeoMetaService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\PlatformBrand;
use Modules\Workspace\Models\PlatformSetting;

class DeleteBrandAssetAction
{
    public function __construct(
        private readonly SeoMetaService $seoMeta,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function execute(User $admin, string $assetKey, ?string $ipAddress = null): array
    {
        if (! in_array($assetKey, PlatformBrand::ASSET_KEYS, true)) {
            throw ValidationException::withMessages(['asset' => 'Invalid brand asset type.']);
        }

        $existingRow = PlatformSetting::where('key', 'branding')->first();
        $branding = is_array($existingRow?->value) ? $existingRow->value : [];

        $oldPath = trim((string) ($branding["{$assetKey}_path"] ?? ''));
        if ($oldPath !== '') {
            $disk = Storage::disk((string) config('filesystems.public_disk', 's3'));
            if ($disk->exists($oldPath)) {
                $disk->delete($oldPath);
            }
        }

        unset($branding["{$assetKey}_path"], $branding["{$assetKey}_version"]);

        if ($existingRow) {
            $existingRow->update([
                'value' => $branding,
                'updated_by' => $admin->id,
            ]);
        }

        PlatformBrand::forgetCache();
        $this->seoMeta->forgetCache();

        $this->audit->log(
            null,
            $admin,
            'admin.brand_asset_deleted',
            $existingRow,
            ['asset' => $assetKey],
            $ipAddress,
        );

        return PlatformBrand::get();
    }
}
