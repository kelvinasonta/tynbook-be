<?php

namespace Modules\Shared\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Workspace\Models\PlatformSetting;
use Throwable;

class PlatformBrand
{
    public const CACHE_KEY = 'platform_brand_config_v2';

    public const ASSET_KEYS = ['logo', 'logo_dark', 'mark', 'favicon'];

    public const DEFAULT_LOGO_URL = '/images/tynbook-logo.png';

    public const DEFAULT_LOGO_DARK_URL = '/images/tynbook-logo-white.png';

    public const DEFAULT_MARK_URL = '/images/tynbook-mark.png';

    public const DEFAULT_FAVICON_URL = '/favicon.svg';

    /**
     * In-process cache to avoid repeated lookups inside the same request lifecycle.
     *
     * @var array<string, mixed>|null
     */
    private static ?array $memory = null;

    /**
     * @return array{
     *   site_name: string,
     *   site_tagline: string,
     *   support_email: string,
     *   security_email: string,
     *   company_legal_name: string,
     *   logo_url: string,
     *   logo_dark_url: string,
     *   mark_url: string,
     *   favicon_url: string,
     *   has_custom_logo: bool,
     *   has_custom_logo_dark: bool,
     *   has_custom_mark: bool,
     *   has_custom_favicon: bool
     * }
     */
    public static function get(): array
    {
        if (self::$memory !== null) {
            return self::$memory;
        }

        $fallbackName = self::envFallbackName();

        try {
            $cached = Cache::get(self::CACHE_KEY);
            if (is_array($cached) && ! empty($cached['site_name'])) {
                return self::$memory = self::normalize($cached, $fallbackName);
            }
        } catch (Throwable) {
            // Fall through to DB / env fallback.
        }

        $raw = [];
        try {
            if (Schema::hasTable('platform_settings')) {
                $row = PlatformSetting::where('key', 'branding')->first();
                if (is_array($row?->value)) {
                    $raw = $row->value;
                }
            }
        } catch (Throwable) {
            // Ignore when DB/migrations are not initialized yet (e.g. artisan package:discover).
        }

        $resolved = self::normalize($raw, $fallbackName);
        self::$memory = $resolved;

        try {
            Cache::put(self::CACHE_KEY, $resolved, now()->addMinutes(10));
        } catch (Throwable) {
            // Ignore cache driver unavailability during bootstrap/testing.
        }

        return $resolved;
    }

    public static function name(): string
    {
        return self::get()['site_name'];
    }

    public static function tagline(): string
    {
        return self::get()['site_tagline'];
    }

    public static function supportEmail(): string
    {
        return self::get()['support_email'];
    }

    public static function securityEmail(): string
    {
        return self::get()['security_email'];
    }

    public static function companyLegalName(): string
    {
        return self::get()['company_legal_name'];
    }

    public static function logoUrl(): string
    {
        return self::get()['logo_url'];
    }

    public static function logoDarkUrl(): string
    {
        return self::get()['logo_dark_url'];
    }

    public static function markUrl(): string
    {
        return self::get()['mark_url'];
    }

    public static function faviconUrl(): string
    {
        return self::get()['favicon_url'];
    }

    public static function slug(): string
    {
        return Str::slug(self::name()) ?: 'workspace';
    }

    public static function forgetCache(): void
    {
        self::$memory = null;

        try {
            Cache::forget(self::CACHE_KEY);
            Cache::forget('platform_brand_config_v1');
        } catch (Throwable) {
            // Ignore cache errors.
        }
    }

    private static function envFallbackName(): string
    {
        $appName = trim((string) config('app.name', ''));
        if ($appName === '' || strtolower($appName) === 'laravel') {
            return 'TynBook';
        }

        return $appName;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array{
     *   site_name: string,
     *   site_tagline: string,
     *   support_email: string,
     *   security_email: string,
     *   company_legal_name: string,
     *   logo_url: string,
     *   logo_dark_url: string,
     *   mark_url: string,
     *   favicon_url: string,
     *   has_custom_logo: bool,
     *   has_custom_logo_dark: bool,
     *   has_custom_mark: bool,
     *   has_custom_favicon: bool
     * }
     */
    private static function normalize(array $raw, string $fallbackName): array
    {
        $siteName = trim((string) ($raw['site_name'] ?? '')) ?: $fallbackName;
        $tagline = trim((string) ($raw['site_tagline'] ?? '')) ?: 'Nigerian Business OS, Invoicing & Collections';
        $supportEmail = trim((string) ($raw['support_email'] ?? '')) ?: 'hello@tynbook.ng';
        $securityEmail = trim((string) ($raw['security_email'] ?? '')) ?: 'security@tynbook.ng';
        $legalName = trim((string) ($raw['company_legal_name'] ?? '')) ?: "{$siteName} Technologies";

        $hasLogo = self::hasAsset($raw, 'logo');
        $hasLogoDark = self::hasAsset($raw, 'logo_dark');
        $hasMark = self::hasAsset($raw, 'mark');
        $hasFavicon = self::hasAsset($raw, 'favicon');

        $logoUrl = $hasLogo
            ? self::assetEndpoint('logo', $raw['logo_version'] ?? null)
            : self::safePublicAssetUrl($raw['logo_url'] ?? null, self::DEFAULT_LOGO_URL);

        $logoDarkUrl = $hasLogoDark
            ? self::assetEndpoint('logo_dark', $raw['logo_dark_version'] ?? null)
            : ($hasLogo
                ? $logoUrl
                : self::safePublicAssetUrl($raw['logo_dark_url'] ?? null, self::DEFAULT_LOGO_DARK_URL));

        $faviconUrl = $hasFavicon
            ? self::assetEndpoint('favicon', $raw['favicon_version'] ?? null)
            : self::safePublicAssetUrl($raw['favicon_url'] ?? null, self::DEFAULT_FAVICON_URL);

        $markUrl = $hasMark
            ? self::assetEndpoint('mark', $raw['mark_version'] ?? null)
            : ($hasFavicon
                ? $faviconUrl
                : self::safePublicAssetUrl($raw['mark_url'] ?? null, self::DEFAULT_MARK_URL));

        return [
            'site_name' => $siteName,
            'site_tagline' => $tagline,
            'support_email' => $supportEmail,
            'security_email' => $securityEmail,
            'company_legal_name' => $legalName,
            'logo_url' => $logoUrl,
            'logo_dark_url' => $logoDarkUrl,
            'mark_url' => $markUrl,
            'favicon_url' => $faviconUrl,
            'has_custom_logo' => $hasLogo,
            'has_custom_logo_dark' => $hasLogoDark,
            'has_custom_mark' => $hasMark,
            'has_custom_favicon' => $hasFavicon,
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private static function hasAsset(array $raw, string $asset): bool
    {
        $path = trim((string) ($raw["{$asset}_path"] ?? ''));
        if ($path !== '') {
            return true;
        }

        return (bool) ($raw["has_custom_{$asset}"] ?? false);
    }

    private static function assetEndpoint(string $asset, mixed $version): string
    {
        $base = "/api/public/brand/assets/{$asset}";
        $v = is_scalar($version) ? trim((string) $version) : '';

        return $v !== '' ? "{$base}?v=".rawurlencode($v) : $base;
    }

    private static function safePublicAssetUrl(mixed $value, string $fallback): string
    {
        $str = trim((string) ($value ?? ''));
        if ($str === '') {
            return $fallback;
        }
        if (str_starts_with($str, '/') && ! str_starts_with($str, '//')) {
            return $str;
        }
        if (preg_match('/^https?:\/\//i', $str) === 1) {
            return $str;
        }

        return $fallback;
    }
}
