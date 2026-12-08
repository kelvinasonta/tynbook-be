<?php

namespace Modules\Customers\Services;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Support\SecurityHelpers;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class ExternalContactSyncService
{
    private const ALLOWED_PROVIDERS = ['google', 'microsoft'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return array{google: bool, microsoft: bool}
     */
    public function availableProviders(): array
    {
        return [
            'google' => $this->isConfigured('google'),
            'microsoft' => $this->isConfigured('microsoft'),
        ];
    }

    public function isAllowedProvider(string $provider): bool
    {
        return in_array(strtolower(trim($provider)), self::ALLOWED_PROVIDERS, true);
    }

    public function isConfigured(string $provider): bool
    {
        $provider = strtolower(trim($provider));

        return filled(config("services.{$provider}.client_id"))
            && filled(config("services.{$provider}.client_secret"));
    }

    public function missingConfigMessage(string $provider): string
    {
        if (strtolower(trim($provider)) === 'microsoft') {
            return 'Direct Microsoft 365 contact sync is temporarily unavailable. You can still import your contacts by uploading an exported Excel or CSV file.';
        }

        return 'Direct Google Workspace contact sync is temporarily unavailable. You can still import your contacts by uploading an exported CSV or Excel file.';
    }

    public function buildAuthorizationUrl(Business $business, User $user, string $provider, ?string $frontendUrl = null): string
    {
        $provider = strtolower(trim($provider));
        $state = Str::random(48);
        $trustedFrontend = SecurityHelpers::resolveTrustedFrontendUrl($frontendUrl);

        Cache::put("contact_import_state:{$state}", [
            'provider' => $provider,
            'business_id' => $business->id,
            'user_id' => $user->id,
            'frontend_url' => $trustedFrontend,
        ], now()->addMinutes(10));

        if ($provider === 'google') {
            $query = http_build_query([
                'client_id' => config('services.google.client_id'),
                'redirect_uri' => config('services.google.contacts_redirect'),
                'response_type' => 'code',
                'scope' => 'https://www.googleapis.com/auth/contacts.readonly',
                'access_type' => 'online',
                'prompt' => 'consent',
                'state' => $state,
            ]);

            return "https://accounts.google.com/o/oauth2/v2/auth?{$query}";
        }

        $tenant = (string) config('services.microsoft.tenant', 'common');
        $query = http_build_query([
            'client_id' => config('services.microsoft.client_id'),
            'redirect_uri' => config('services.microsoft.redirect'),
            'response_type' => 'code',
            'response_mode' => 'query',
            'scope' => 'offline_access User.Read Contacts.Read',
            'state' => $state,
        ]);

        return "https://login.microsoftonline.com/{$tenant}/oauth2/v2.0/authorize?{$query}";
    }

    /**
     * @return array{redirect_url: string}
     */
    public function handleCallback(string $provider, string $state, string $code, ?string $oauthError = null): array
    {
        $provider = strtolower(trim($provider));
        $statePayload = $state !== '' ? Cache::pull("contact_import_state:{$state}") : null;
        $frontendUrl = is_array($statePayload) && ! empty($statePayload['frontend_url'])
            ? (string) $statePayload['frontend_url']
            : SecurityHelpers::resolveTrustedFrontendUrl(null);

        if (! $this->isAllowedProvider($provider)) {
            return ['redirect_url' => $this->buildFrontendRedirect($frontendUrl, ['import_error' => 'Unsupported contact sync provider.'])];
        }

        if ($oauthError !== null && $oauthError !== '') {
            return ['redirect_url' => $this->buildFrontendRedirect($frontendUrl, ['import_error' => 'Account connection was cancelled.'])];
        }

        if (! is_array($statePayload) || ($statePayload['provider'] ?? null) !== $provider || $code === '') {
            return ['redirect_url' => $this->buildFrontendRedirect($frontendUrl, ['import_error' => 'Your connection session expired. Please try again.'])];
        }

        if (! $this->isConfigured($provider)) {
            return ['redirect_url' => $this->buildFrontendRedirect($frontendUrl, ['import_error' => $this->missingConfigMessage($provider)])];
        }

        $business = Business::find($statePayload['business_id'] ?? null);
        $user = User::find($statePayload['user_id'] ?? null);
        if (! $business || ! $user) {
            return ['redirect_url' => $this->buildFrontendRedirect($frontendUrl, ['import_error' => 'Workspace session could not be resolved.'])];
        }

        $accessToken = $this->exchangeCode($provider, $code);
        if ($accessToken === null) {
            return ['redirect_url' => $this->buildFrontendRedirect($frontendUrl, ['import_error' => 'Unable to authorize with '.ucfirst($provider).'. Please try again.'])];
        }

        $contacts = $provider === 'google'
            ? $this->fetchGoogleContacts($accessToken)
            : $this->fetchMicrosoftContacts($accessToken);

        if ($contacts === null) {
            return ['redirect_url' => $this->buildFrontendRedirect($frontendUrl, ['import_error' => 'Unable to fetch contacts from '.ucfirst($provider).'.'])];
        }

        [$imported, $skipped] = $this->persistContacts($business, $user, $contacts, $provider);

        return [
            'redirect_url' => $this->buildFrontendRedirect($frontendUrl, [
                'import_provider' => $provider,
                'imported' => (string) $imported,
                'skipped' => (string) $skipped,
            ]),
        ];
    }

    private function exchangeCode(string $provider, string $code): ?string
    {
        if ($provider === 'google') {
            $resp = Http::asForm()->timeout(15)->post('https://oauth2.googleapis.com/token', [
                'code' => $code,
                'client_id' => config('services.google.client_id'),
                'client_secret' => config('services.google.client_secret'),
                'redirect_uri' => config('services.google.contacts_redirect'),
                'grant_type' => 'authorization_code',
            ]);

            return $resp->successful() ? ($resp->json('access_token') ?: null) : null;
        }

        $tenant = (string) config('services.microsoft.tenant', 'common');
        $resp = Http::asForm()->timeout(15)->post("https://login.microsoftonline.com/{$tenant}/oauth2/v2.0/token", [
            'code' => $code,
            'client_id' => config('services.microsoft.client_id'),
            'client_secret' => config('services.microsoft.client_secret'),
            'redirect_uri' => config('services.microsoft.redirect'),
            'grant_type' => 'authorization_code',
            'scope' => 'offline_access User.Read Contacts.Read',
        ]);

        return $resp->successful() ? ($resp->json('access_token') ?: null) : null;
    }

    /**
     * @return list<array<string, string|null>>|null
     */
    private function fetchGoogleContacts(string $accessToken): ?array
    {
        $resp = Http::withToken($accessToken)
            ->timeout(20)
            ->get('https://people.googleapis.com/v1/people/me/connections', [
                'personFields' => 'names,emailAddresses,phoneNumbers,organizations,addresses',
                'pageSize' => 1000,
            ]);

        if (! $resp->successful()) {
            return null;
        }

        $connections = $resp->json('connections', []);
        if (! is_array($connections)) {
            return [];
        }

        $out = [];
        foreach ($connections as $person) {
            $name = trim((string) ($person['names'][0]['displayName'] ?? ''));
            $phone = trim((string) ($person['phoneNumbers'][0]['value'] ?? ''));
            if ($name === '' || $phone === '') {
                continue;
            }

            $out[] = [
                'name' => $name,
                'company_name' => trim((string) ($person['organizations'][0]['name'] ?? '')) ?: null,
                'designation' => trim((string) ($person['organizations'][0]['title'] ?? '')) ?: null,
                'department' => trim((string) ($person['organizations'][0]['department'] ?? '')) ?: null,
                'phone' => $phone,
                'work_phone' => trim((string) ($person['phoneNumbers'][1]['value'] ?? '')) ?: null,
                'email' => trim((string) ($person['emailAddresses'][0]['value'] ?? '')) ?: null,
                'address' => trim((string) ($person['addresses'][0]['formattedValue'] ?? '')) ?: null,
            ];
        }

        return $out;
    }

    /**
     * @return list<array<string, string|null>>|null
     */
    private function fetchMicrosoftContacts(string $accessToken): ?array
    {
        $resp = Http::withToken($accessToken)
            ->timeout(20)
            ->get('https://graph.microsoft.com/v1.0/me/contacts', [
                '$top' => 999,
                '$select' => 'displayName,givenName,surname,companyName,jobTitle,department,emailAddresses,mobilePhone,businessPhones,businessAddress',
            ]);

        if (! $resp->successful()) {
            return null;
        }

        $items = $resp->json('value', []);
        if (! is_array($items)) {
            return [];
        }

        $out = [];
        foreach ($items as $contact) {
            $combined = trim(((string) ($contact['givenName'] ?? '')).' '.((string) ($contact['surname'] ?? '')));
            $name = trim((string) ($contact['displayName'] ?? '')) ?: $combined;
            $mobile = trim((string) ($contact['mobilePhone'] ?? ''));
            $bizPhone = trim((string) ($contact['businessPhones'][0] ?? ''));
            $phone = $mobile !== '' ? $mobile : $bizPhone;
            $workPhone = $mobile !== '' && $bizPhone !== '' ? $bizPhone : null;

            if ($name === '' || $phone === '') {
                continue;
            }

            $addr = $contact['businessAddress'] ?? [];
            $addressStr = is_array($addr)
                ? trim(implode(', ', array_filter([
                    $addr['street'] ?? '',
                    $addr['city'] ?? '',
                    $addr['state'] ?? '',
                    $addr['countryOrRegion'] ?? '',
                ])))
                : '';

            $out[] = [
                'name' => $name,
                'company_name' => trim((string) ($contact['companyName'] ?? '')) ?: null,
                'designation' => trim((string) ($contact['jobTitle'] ?? '')) ?: null,
                'department' => trim((string) ($contact['department'] ?? '')) ?: null,
                'phone' => $phone,
                'work_phone' => $workPhone,
                'email' => trim((string) ($contact['emailAddresses'][0]['address'] ?? '')) ?: null,
                'address' => $addressStr !== '' ? $addressStr : null,
            ];
        }

        return $out;
    }

    /**
     * @param  list<array<string, string|null>>  $contacts
     * @return array{0: int, 1: int}
     */
    private function persistContacts(Business $business, User $actor, array $contacts, string $provider): array
    {
        $imported = 0;
        $skipped = 0;

        DB::transaction(function () use ($business, $contacts, &$imported, &$skipped): void {
            foreach ($contacts as $c) {
                $phone = (string) ($c['phone'] ?? '');
                $email = $c['email'] ? strtolower((string) $c['email']) : null;

                $exists = Customer::where('business_id', $business->id)
                    ->where(function ($q) use ($phone, $email): void {
                        $q->where('phone', $phone);
                        if ($email !== null && $email !== '') {
                            $q->orWhereRaw('LOWER(email) = ?', [$email]);
                        }
                    })
                    ->exists();

                if ($exists) {
                    $skipped++;
                    continue;
                }

                $business->customers()->create([
                    'customer_type' => $c['company_name'] ? 'business' : 'individual',
                    'name' => mb_substr((string) $c['name'], 0, 255),
                    'company_name' => $c['company_name'] ? mb_substr((string) $c['company_name'], 0, 255) : null,
                    'phone' => mb_substr($phone, 0, 32),
                    'work_phone' => $c['work_phone'] ? mb_substr((string) $c['work_phone'], 0, 32) : null,
                    'email' => $email ? mb_substr($email, 0, 255) : null,
                    'currency' => $business->currency ?: 'NGN',
                    'department' => $c['department'] ? mb_substr((string) $c['department'], 0, 120) : null,
                    'designation' => $c['designation'] ? mb_substr((string) $c['designation'], 0, 120) : null,
                    'address' => $c['address'] ? mb_substr((string) $c['address'], 0, 500) : null,
                    'credit_limit_kobo' => 0,
                    'payment_terms_days' => 14,
                    'portal_enabled' => true,
                ]);

                $imported++;
            }
        });

        if ($imported > 0) {
            $this->audit->log($business, $actor, 'customer.imported_oauth', null, [
                'provider' => $provider,
                'imported_count' => $imported,
                'skipped_count' => $skipped,
            ]);
        }

        return [$imported, $skipped];
    }

    /**
     * @param  array<string, string>  $params
     */
    private function buildFrontendRedirect(string $frontendUrl, array $params): string
    {
        return rtrim($frontendUrl, '/').'/customers?'.http_build_query($params);
    }
}
