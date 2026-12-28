<?php

namespace App\Actions\Admin;

use App\Services\Seo\SeoMetaService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\PlatformBrand;
use Modules\Workspace\Models\PlatformSetting;

class UploadBrandAssetAction
{
    private const ALLOWED_MIME_EXT = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
        'image/x-icon' => 'ico',
        'image/vnd.microsoft.icon' => 'ico',
        'image/svg+xml' => 'svg',
        'text/plain' => 'svg', // Some servers detect SVG starting with <svg> as text/plain
        'application/xml' => 'svg',
        'text/xml' => 'svg',
    ];

    public function __construct(
        private readonly SeoMetaService $seoMeta,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function execute(User $admin, string $assetKey, UploadedFile $file, ?string $ipAddress = null): array
    {
        if (! in_array($assetKey, PlatformBrand::ASSET_KEYS, true)) {
            throw ValidationException::withMessages(['asset' => 'Invalid brand asset type.']);
        }

        $clientExt = strtolower($file->getClientOriginalExtension());
        $detectedMime = strtolower((string) $file->getMimeType());
        $ext = self::ALLOWED_MIME_EXT[$detectedMime] ?? null;

        if ($ext === null) {
            throw ValidationException::withMessages([
                'file' => 'Unsupported file format. Please upload PNG, JPG, WebP, ICO, or SVG.',
            ]);
        }

        // Prevent text/xml or text/plain disguised non-SVG uploads
        if ($ext === 'svg' && $clientExt !== 'svg') {
            throw ValidationException::withMessages([
                'file' => 'Uploaded file MIME type does not match its file extension.',
            ]);
        }

        $rawBytes = file_get_contents($file->getRealPath());
        if ($rawBytes === false || $rawBytes === '') {
            throw ValidationException::withMessages(['file' => 'Uploaded file is empty.']);
        }

        if ($ext === 'svg') {
            $this->assertSafeSvg($rawBytes);
        }

        $disk = Storage::disk((string) config('filesystems.public_disk', 's3'));

        $existingRow = PlatformSetting::where('key', 'branding')->first();
        $branding = is_array($existingRow?->value) ? $existingRow->value : PlatformBrand::get();

        $oldPath = trim((string) ($branding["{$assetKey}_path"] ?? ''));
        $newPath = "platform-branding/{$assetKey}-".Str::random(12).".{$ext}";

        $disk->put($newPath, $rawBytes);

        if ($oldPath !== '' && $oldPath !== $newPath && $disk->exists($oldPath)) {
            $disk->delete($oldPath);
        }

        $version = (string) now()->timestamp;
        $branding["{$assetKey}_path"] = $newPath;
        $branding["{$assetKey}_version"] = $version;

        $setting = PlatformSetting::updateOrCreate(
            ['key' => 'branding'],
            [
                'value' => $branding,
                'updated_by' => $admin->id,
            ],
        );

        PlatformBrand::forgetCache();
        $this->seoMeta->forgetCache();

        $this->audit->log(
            null,
            $admin,
            'admin.brand_asset_uploaded',
            $setting,
            ['asset' => $assetKey, 'ext' => $ext],
            $ipAddress,
        );

        return PlatformBrand::get();
    }

    private function assertSafeSvg(string $svg): void
    {
        if (stripos($svg, '<svg') === false) {
            throw ValidationException::withMessages(['file' => 'Invalid SVG file.']);
        }

        $forbiddenPatterns = [
            '/<script\b/i',
            '/\bon[a-z]+\s*=/i',
            '/javascript\s*:/i',
            '/<foreignobject\b/i',
            '/<iframe\b/i',
            '/<object\b/i',
            '/<embed\b/i',
        ];

        foreach ($forbiddenPatterns as $pattern) {
            if (preg_match($pattern, $svg) === 1) {
                throw ValidationException::withMessages([
                    'file' => 'SVG contains disallowed executable markup and was rejected for security.',
                ]);
            }
        }
    }
}
