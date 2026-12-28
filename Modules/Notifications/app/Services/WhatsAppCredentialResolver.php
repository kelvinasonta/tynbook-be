<?php

namespace Modules\Notifications\Services;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Modules\Shared\Services\PlatformBrand;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\PlatformSetting;

class WhatsAppCredentialResolver
{
    private const CACHE_KEY_WHATSAPP = 'platform_setting:whatsapp_default:raw';
    private const CACHE_KEY_TERMII = 'platform_setting:termii_default:raw';

    /**
     * Resolve effective WhatsApp Cloud API credentials for a workspace.
     * Priority: Workspace BYO -> PlatformSetting ('whatsapp_default') -> .env (services.whatsapp.*).
     *
     * @return array{
     *   source: 'custom'|'platform_default'|'env'|'unconfigured',
     *   token: string,
     *   phone_number_id: string,
     *   waba_id: string,
     *   api_version: string,
     *   app_secret: string,
     *   verify_token: string,
     *   template_namespace: ?string
     * }
     */
    public function resolveWhatsApp(?Business $business = null): array
    {
        $mode = $business ? (string) ($business->whatsapp_mode ?: 'auto') : 'platform_default';
        $businessToken = trim((string) ($business?->whatsapp_token ?? ''));
        $businessPhoneId = trim((string) ($business?->whatsapp_phone_number_id ?? ''));
        $businessAppSecret = trim((string) ($business?->whatsapp_app_secret ?? ''));

        $useBusiness = $business !== null
            && $mode !== 'platform_default'
            && $businessToken !== ''
            && $businessPhoneId !== '';

        if ($useBusiness) {
            $rawVersion = trim((string) ($business->whatsapp_api_version ?: config('services.whatsapp.api_version', 'v20.0')));
            $version = preg_match('/^v\d+\.\d+$/', $rawVersion) ? $rawVersion : 'v20.0';
            $phoneId = preg_match('/^\d+$/', $businessPhoneId) ? $businessPhoneId : '';

            return [
                'source' => $phoneId !== '' ? 'custom' : 'unconfigured',
                'token' => $businessToken,
                'phone_number_id' => $phoneId,
                'waba_id' => '',
                'api_version' => $version,
                'app_secret' => $businessAppSecret !== '' ? $businessAppSecret : trim((string) config('services.whatsapp.app_secret', '')),
                'verify_token' => trim((string) config('services.whatsapp.verify_token', '')),
                'template_namespace' => $business->whatsapp_template_namespace ?: null,
            ];
        }

        // Prevent using platform credentials against an arbitrary custom phone_number_id if mode is strictly custom
        if ($mode === 'custom') {
            $rawVersion = trim((string) ($business?->whatsapp_api_version ?: config('services.whatsapp.api_version', 'v20.0')));
            $version = preg_match('/^v\d+\.\d+$/', $rawVersion) ? $rawVersion : 'v20.0';

            return [
                'source' => 'unconfigured',
                'token' => '',
                'phone_number_id' => preg_match('/^\d+$/', $businessPhoneId) ? $businessPhoneId : '',
                'waba_id' => '',
                'api_version' => $version,
                'app_secret' => $businessAppSecret,
                'verify_token' => '',
                'template_namespace' => $business?->whatsapp_template_namespace ?: null,
            ];
        }

        return $this->resolvePlatformWhatsApp($business?->whatsapp_template_namespace ?: null);
    }

    /**
     * Resolve Platform Default WhatsApp credentials (PlatformSetting -> .env).
     *
     * @return array{
     *   source: 'platform_default'|'env'|'unconfigured',
     *   token: string,
     *   phone_number_id: string,
     *   waba_id: string,
     *   api_version: string,
     *   app_secret: string,
     *   verify_token: string,
     *   template_namespace: ?string
     * }
     */
    public function resolvePlatformWhatsApp(?string $templateNamespace = null): array
    {
        $platform = $this->getDecryptedPlatformWhatsApp();
        $enabled = $platform['enabled'] ?? true;

        $platformToken = $enabled ? trim((string) ($platform['access_token'] ?? '')) : '';
        $platformPhoneId = $enabled ? trim((string) ($platform['phone_number_id'] ?? '')) : '';

        if ($platformToken !== '' && $platformPhoneId !== '' && preg_match('/^\d+$/', $platformPhoneId)) {
            $rawVersion = trim((string) ($platform['api_version'] ?? config('services.whatsapp.api_version', 'v20.0')));
            $version = preg_match('/^v\d+\.\d+$/', $rawVersion) ? $rawVersion : 'v20.0';

            return [
                'source' => 'platform_default',
                'token' => $platformToken,
                'phone_number_id' => $platformPhoneId,
                'waba_id' => trim((string) ($platform['waba_id'] ?? '')) ?: trim((string) config('services.whatsapp.waba_id', '')),
                'api_version' => $version,
                'app_secret' => trim((string) ($platform['app_secret'] ?? '')) ?: trim((string) config('services.whatsapp.app_secret', '')),
                'verify_token' => trim((string) ($platform['verify_token'] ?? '')) ?: trim((string) config('services.whatsapp.verify_token', '')),
                'template_namespace' => $templateNamespace ?: ($platform['template_namespace'] ?? null),
            ];
        }

        $envToken = trim((string) config('services.whatsapp.token', ''));
        $envPhoneId = trim((string) config('services.whatsapp.phone_number_id', ''));
        $rawVersion = trim((string) config('services.whatsapp.api_version', 'v20.0'));
        $version = preg_match('/^v\d+\.\d+$/', $rawVersion) ? $rawVersion : 'v20.0';

        $validPhoneId = preg_match('/^\d+$/', $envPhoneId) ? $envPhoneId : '';

        return [
            'source' => ($envToken !== '' && $validPhoneId !== '') ? 'env' : 'unconfigured',
            'token' => $envToken,
            'phone_number_id' => $validPhoneId,
            'waba_id' => trim((string) config('services.whatsapp.waba_id', '')),
            'api_version' => $version,
            'app_secret' => trim((string) ($platform['app_secret'] ?? '')) ?: trim((string) config('services.whatsapp.app_secret', '')),
            'verify_token' => trim((string) ($platform['verify_token'] ?? '')) ?: trim((string) config('services.whatsapp.verify_token', '')),
            'template_namespace' => $templateNamespace,
        ];
    }

    /**
     * Resolve effective Termii SMS credentials (Workspace BYO -> PlatformSetting -> .env).
     *
     * @return array{
     *   source: 'custom'|'platform_default'|'env'|'unconfigured',
     *   api_key: string,
     *   sender_id: string,
     *   channel: 'generic'|'dnd'|'whatsapp',
     *   base_url: string
     * }
     */
    public function resolveTermii(?Business $business = null): array
    {
        $baseUrl = rtrim((string) config('services.termii.base_url', 'https://api.ng.termii.com'), '/');
        $businessKey = trim((string) ($business?->termii_api_key ?? ''));

        $defaultSender = PlatformBrand::name();
        if ($business !== null && $businessKey !== '') {
            $senderId = trim((string) ($business->termii_sender_id ?: config('services.termii.sender_id') ?: $defaultSender)) ?: $defaultSender;
            $rawChannel = trim((string) ($business->termii_channel ?: config('services.termii.channel', 'generic')));
            $channel = in_array($rawChannel, ['generic', 'dnd', 'whatsapp'], true) ? $rawChannel : 'generic';

            return [
                'source' => 'custom',
                'api_key' => $businessKey,
                'sender_id' => $senderId,
                'channel' => $channel,
                'base_url' => $baseUrl,
            ];
        }

        $defaultSender = PlatformBrand::name();
        $platform = $this->getDecryptedPlatformTermii();
        $enabled = $platform['enabled'] ?? true;
        $platformKey = $enabled ? trim((string) ($platform['api_key'] ?? '')) : '';

        if ($platformKey !== '') {
            $senderId = trim((string) ($platform['sender_id'] ?? config('services.termii.sender_id') ?: $defaultSender)) ?: $defaultSender;
            $rawChannel = trim((string) ($platform['channel'] ?? config('services.termii.channel', 'generic')));
            $channel = in_array($rawChannel, ['generic', 'dnd', 'whatsapp'], true) ? $rawChannel : 'generic';

            return [
                'source' => 'platform_default',
                'api_key' => $platformKey,
                'sender_id' => $senderId,
                'channel' => $channel,
                'base_url' => $baseUrl,
            ];
        }

        $envKey = trim((string) config('services.termii.api_key', ''));
        $senderId = trim((string) (config('services.termii.sender_id') ?: $defaultSender)) ?: $defaultSender;
        $rawChannel = trim((string) config('services.termii.channel', 'generic'));
        $channel = in_array($rawChannel, ['generic', 'dnd', 'whatsapp'], true) ? $rawChannel : 'generic';

        return [
            'source' => $envKey !== '' ? 'env' : 'unconfigured',
            'api_key' => $envKey,
            'sender_id' => $senderId,
            'channel' => $channel,
            'base_url' => $baseUrl,
        ];
    }

    /**
     * Collect all secret strings for error message redaction.
     *
     * @return list<string>
     */
    public function collectSecrets(?Business $business = null): array
    {
        $wa = $this->resolveWhatsApp($business);
        $sms = $this->resolveTermii($business);

        return array_values(array_unique(array_filter([
            $business?->whatsapp_token,
            $business?->whatsapp_app_secret,
            $business?->termii_api_key,
            $wa['token'] ?? null,
            $wa['app_secret'] ?? null,
            $sms['api_key'] ?? null,
            config('services.whatsapp.token'),
            config('services.whatsapp.app_secret'),
            config('services.termii.api_key'),
        ], fn ($s) => is_string($s) && $s !== '')));
    }

    public function forgetCache(): void
    {
        Cache::forget(self::CACHE_KEY_WHATSAPP);
        Cache::forget(self::CACHE_KEY_TERMII);
    }

    /**
     * @return array<string, mixed>
     */
    public function getDecryptedPlatformWhatsApp(): array
    {
        $raw = $this->fetchSettingValue('whatsapp_default', self::CACHE_KEY_WHATSAPP);
        foreach (['access_token', 'app_secret', 'verify_token'] as $secretKey) {
            if (! empty($raw[$secretKey]) && is_string($raw[$secretKey])) {
                $raw[$secretKey] = $this->decryptMaybe($raw[$secretKey]);
            }
        }

        return $raw;
    }

    /**
     * @return array<string, mixed>
     */
    public function getDecryptedPlatformTermii(): array
    {
        $raw = $this->fetchSettingValue('termii_default', self::CACHE_KEY_TERMII);
        if (! empty($raw['api_key']) && is_string($raw['api_key'])) {
            $raw['api_key'] = $this->decryptMaybe($raw['api_key']);
        }

        return $raw;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchSettingValue(string $key, string $cacheKey): array
    {
        if (! Schema::hasTable('platform_settings')) {
            return [];
        }

        $value = Cache::remember($cacheKey, 60, function () use ($key): array {
            $row = PlatformSetting::where('key', $key)->first();

            return is_array($row?->value) ? $row->value : [];
        });

        return is_array($value) ? $value : [];
    }

    private function decryptMaybe(string $value): string
    {
        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return $value;
        }
    }
}
