<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Admin\DeleteBrandAssetAction;
use App\Actions\Admin\UploadBrandAssetAction;
use App\Http\Controllers\Admin\Concerns\HandlesAdminRequests;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UploadBrandAssetRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Modules\Shared\Services\PlatformBrand;
use Modules\Workspace\Models\PlatformSetting;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminBrandAssetController extends Controller
{
    use HandlesAdminRequests;

    public function upload(
        UploadBrandAssetRequest $request,
        UploadBrandAssetAction $action,
        string $asset,
    ): JsonResponse {
        $this->assertSuperAdmin($request);

        $brand = $action->execute(
            $request->user(),
            strtolower($asset),
            $request->file('file'),
            $request->ip(),
        );

        return response()->json([
            'brand' => $brand,
        ]);
    }

    public function destroy(
        Request $request,
        DeleteBrandAssetAction $action,
        string $asset,
    ): JsonResponse {
        $this->assertSuperAdmin($request);

        $brand = $action->execute(
            $request->user(),
            strtolower($asset),
            $request->ip(),
        );

        return response()->json([
            'brand' => $brand,
        ]);
    }

    public function showPublic(string $asset): StreamedResponse
    {
        $assetKey = strtolower($asset);
        abort_unless(in_array($assetKey, PlatformBrand::ASSET_KEYS, true), 404);

        $branding = PlatformSetting::where('key', 'branding')->first()?->value;
        $path = is_array($branding) ? trim((string) ($branding["{$assetKey}_path"] ?? '')) : '';

        $disk = Storage::disk((string) config('filesystems.public_disk', 's3'));
        abort_if($path === '' || ! $disk->exists($path), 404);

        $headers = [
            'Cache-Control' => 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ];

        if (str_ends_with(strtolower($path), '.svg')) {
            $headers['Content-Type'] = 'image/svg+xml';
            $headers['Content-Security-Policy'] = 'sandbox';
        }

        return $disk->response($path, null, $headers);
    }
}
