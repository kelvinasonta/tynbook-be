<?php

namespace App\Actions\Admin;

use App\Data\Admin\UpdatePlatformSettingsData;
use App\Services\Seo\SeoMetaService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Validator;
use Modules\Auth\Models\User;
use Modules\Notifications\Models\WhatsAppPhoneRoute;
use Modules\Notifications\Services\WhatsAppCredentialResolver;
use Modules\Payments\Services\PaymentGatewayManager;
use Modules\Shared\Services\PlatformBrand;
use Modules\Workspace\Models\PlatformSetting;

class UpdatePlatformSettingsAction
{
    public function __construct(
        private readonly PaymentGatewayManager $gateways,
        private readonly WhatsAppCredentialResolver $whatsAppCredentials,
    ) {}

    public function execute(User $admin, UpdatePlatformSettingsData $data): void
    {
        if ($data->activePaymentProvider !== null) {
            $this->gateways->setActiveProvider($data->activePaymentProvider);
        }

        if ($data->key !== null) {
            $this->persistPlatformSetting($data->key, $data->value, $admin->id);
        }

        if ($data->settings !== null) {
            foreach ($data->settings as $key => $val) {
                $cleanKey = trim((string) $key);
                if ($cleanKey === '' || strlen($cleanKey) > 80) {
                    continue;
                }
                $this->persistPlatformSetting($cleanKey, $val, $admin->id);
            }
        }
    }

    private function persistPlatformSetting(string $key, mixed $rawValue, int $adminId): void
    {
        $value = is_array($rawValue) ? $rawValue : ['value' => $rawValue];

        if ($key === 'whatsapp_default') {
            $value = $this->prepareWhatsAppDefaultSetting($value);
        } elseif ($key === 'termii_default') {
            $value = $this->prepareTermiiDefaultSetting($value);
        } elseif ($key === 'branding') {
            $value = $this->prepareBrandingSetting($value);
        }

        PlatformSetting::updateOrCreate(
            ['key' => $key],
            [
                'value' => $value,
                'updated_by' => $adminId,
            ],
        );

        if (in_array($key, ['whatsapp_default', 'termii_default'], true)) {
            $this->whatsAppCredentials->forgetCache();
        }
        if (in_array($key, ['branding', 'general'], true)) {
            PlatformBrand::forgetCache();
            app(SeoMetaService::class)->forgetCache();
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function prepareWhatsAppDefaultSetting(array $input): array
    {
        $data = Validator::make($input, [
            'enabled' => ['nullable', 'boolean'],
            'phone_number_id' => ['nullable', 'string', 'max:64', 'regex:/^\d*$/'],
            'waba_id' => ['nullable', 'string', 'max:64'],
            'api_version' => ['nullable', 'string', 'max:16', 'regex:/^v\d+\.\d+$/'],
            'template_namespace' => ['nullable', 'string', 'max:120'],
            'access_token' => ['nullable', 'string', 'max:2000'],
            'app_secret' => ['nullable', 'string', 'max:500'],
            'verify_token' => ['nullable', 'string', 'max:500'],
            'clear_access_token' => ['nullable', 'boolean'],
            'clear_app_secret' => ['nullable', 'boolean'],
            'clear_verify_token' => ['nullable', 'boolean'],
        ])->validate();

        $existing = PlatformSetting::where('key', 'whatsapp_default')->first()?->value;
        $existing = is_array($existing) ? $existing : [];

        $merged = [
            'enabled' => array_key_exists('enabled', $data) && $data['enabled'] !== null
                ? (bool) $data['enabled']
                : (bool) ($existing['enabled'] ?? true),
            'phone_number_id' => array_key_exists('phone_number_id', $data)
                ? trim((string) ($data['phone_number_id'] ?? ''))
                : trim((string) ($existing['phone_number_id'] ?? '')),
            'waba_id' => array_key_exists('waba_id', $data)
                ? trim((string) ($data['waba_id'] ?? ''))
                : trim((string) ($existing['waba_id'] ?? '')),
            'api_version' => array_key_exists('api_version', $data) && trim((string) $data['api_version']) !== ''
                ? trim((string) $data['api_version'])
                : trim((string) ($existing['api_version'] ?? 'v20.0')),
            'template_namespace' => array_key_exists('template_namespace', $data)
                ? (trim((string) ($data['template_namespace'] ?? '')) ?: null)
                : ($existing['template_namespace'] ?? null),
        ];

        foreach (['access_token', 'app_secret', 'verify_token'] as $secretKey) {
            if (! empty($data["clear_{$secretKey}"])) {
                $merged[$secretKey] = null;
                continue;
            }

            $incoming = array_key_exists($secretKey, $data) ? trim((string) ($data[$secretKey] ?? '')) : '';
            if ($incoming !== '') {
                $merged[$secretKey] = Crypt::encryptString($incoming);
            } elseif (! empty($existing[$secretKey])) {
                $merged[$secretKey] = $existing[$secretKey];
            } else {
                $merged[$secretKey] = null;
            }
        }

        $phoneNumberId = $merged['phone_number_id'];
        if ($phoneNumberId !== '') {
            WhatsAppPhoneRoute::where('is_platform_default', true)
                ->where('phone_number_id', '!=', $phoneNumberId)
                ->update(['is_active' => false]);

            WhatsAppPhoneRoute::updateOrCreate(
                ['phone_number_id' => $phoneNumberId],
                [
                    'business_id' => null,
                    'is_platform_default' => true,
                    'is_active' => (bool) $merged['enabled'],
                ],
            );
        }

        return $merged;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function prepareTermiiDefaultSetting(array $input): array
    {
        $data = Validator::make($input, [
            'enabled' => ['nullable', 'boolean'],
            'sender_id' => ['nullable', 'string', 'max:64'],
            'channel' => ['nullable', 'in:generic,dnd,whatsapp'],
            'api_key' => ['nullable', 'string', 'max:1000'],
            'clear_api_key' => ['nullable', 'boolean'],
        ])->validate();

        $existing = PlatformSetting::where('key', 'termii_default')->first()?->value;
        $existing = is_array($existing) ? $existing : [];

        $defaultSender = PlatformBrand::name();
        $merged = [
            'enabled' => array_key_exists('enabled', $data) && $data['enabled'] !== null
                ? (bool) $data['enabled']
                : (bool) ($existing['enabled'] ?? true),
            'sender_id' => array_key_exists('sender_id', $data)
                ? (trim((string) ($data['sender_id'] ?? '')) ?: $defaultSender)
                : (trim((string) ($existing['sender_id'] ?? '')) ?: $defaultSender),
            'channel' => array_key_exists('channel', $data) && $data['channel'] !== null
                ? (string) $data['channel']
                : (string) ($existing['channel'] ?? 'generic'),
        ];

        if (! empty($data['clear_api_key'])) {
            $merged['api_key'] = null;
        } else {
            $incoming = array_key_exists('api_key', $data) ? trim((string) ($data['api_key'] ?? '')) : '';
            if ($incoming !== '') {
                $merged['api_key'] = Crypt::encryptString($incoming);
            } elseif (! empty($existing['api_key'])) {
                $merged['api_key'] = $existing['api_key'];
            } else {
                $merged['api_key'] = null;
            }
        }

        return $merged;
    }

    /**
     * Validate and normalize platform branding metadata stored under 'branding'.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, string>
     */
    private function prepareBrandingSetting(array $input): array
    {
        $data = Validator::make($input, [
            'site_name' => ['nullable', 'string', 'max:60'],
            'site_tagline' => ['nullable', 'string', 'max:160'],
            'support_email' => ['nullable', 'email', 'max:120'],
            'security_email' => ['nullable', 'email', 'max:120'],
            'company_legal_name' => ['nullable', 'string', 'max:120'],
        ])->validate();

        $existing = PlatformSetting::where('key', 'branding')->first()?->value;
        $existing = is_array($existing) ? $existing : [];
        $defaults = PlatformBrand::get();

        $merged = [
            'site_name' => trim((string) ($data['site_name'] ?? '')) ?: $defaults['site_name'],
            'site_tagline' => trim((string) ($data['site_tagline'] ?? '')) ?: $defaults['site_tagline'],
            'support_email' => trim((string) ($data['support_email'] ?? '')) ?: $defaults['support_email'],
            'security_email' => trim((string) ($data['security_email'] ?? '')) ?: $defaults['security_email'],
            'company_legal_name' => trim((string) ($data['company_legal_name'] ?? '')) ?: $defaults['company_legal_name'],
        ];

        // Preserve any uploaded brand assets stored alongside branding metadata
        foreach (PlatformBrand::ASSET_KEYS as $assetKey) {
            if (! empty($existing["{$assetKey}_path"])) {
                $merged["{$assetKey}_path"] = (string) $existing["{$assetKey}_path"];
            }
            if (! empty($existing["{$assetKey}_version"])) {
                $merged["{$assetKey}_version"] = (string) $existing["{$assetKey}_version"];
            }
        }

        return $merged;
    }
}
