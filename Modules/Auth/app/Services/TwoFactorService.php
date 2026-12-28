<?php

namespace Modules\Auth\Services;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Auth\Actions\ManageTwoFactorAction;
use Modules\Auth\Events\TwoFactorChangedEvent;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\RateLimitService;

class TwoFactorService
{
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    private const TOTP_PERIOD = 30;
    private const TOTP_DIGITS = 6;
    private const MAX_CHALLENGE_ATTEMPTS = 5;

    public function __construct(
        private readonly RateLimitService $rateLimiter,
        private readonly AuditLogger $auditLogger,
        private readonly ManageTwoFactorAction $manageTwoFactor,
    ) {}

    /**
     * Provision a new TOTP secret and one-time recovery codes for the user (unconfirmed until verified).
     *
     * @return array{secret: string, otpauth_uri: string, recovery_codes: list<string>}
     */
    public function provision(User $user): array
    {
        $secret = $this->generateBase32Secret();
        [$plainCodes, $hashedCodes] = $this->generateRecoveryCodes();

        $this->manageTwoFactor->storeProvision($user, $secret, $hashedCodes);

        $issuer = rawurlencode((string) config('app.name', 'TynBook'));
        $label = rawurlencode((string) $user->email);

        return [
            'secret' => $secret,
            'otpauth_uri' => "otpauth://totp/{$issuer}:{$label}?secret={$secret}&issuer={$issuer}&digits=" . self::TOTP_DIGITS . '&period=' . self::TOTP_PERIOD,
            'recovery_codes' => $plainCodes,
        ];
    }

    public function confirm(User $user, string $code, ?string $ipAddress = null): void
    {
        $secret = (string) ($user->two_factor_secret ?? '');
        if ($secret === '' || ! $this->verifyTotp($secret, $code)) {
            throw ValidationException::withMessages([
                'code' => ['Invalid authenticator code. Please try again.'],
            ]);
        }

        $this->manageTwoFactor->markConfirmed($user);
        $this->auditLogger->log(null, $user, 'auth.2fa.enabled', $user, [], $ipAddress);
        TwoFactorChangedEvent::dispatch($user, 'enabled', $ipAddress);
    }

    /**
     * @return list<string>
     */
    public function regenerateRecoveryCodes(User $user, ?string $ipAddress = null): array
    {
        [$plainCodes, $hashedCodes] = $this->generateRecoveryCodes();
        $this->manageTwoFactor->updateRecoveryCodes($user, $hashedCodes);
        $this->auditLogger->log(null, $user, 'auth.2fa.recovery_codes_regenerated', $user, [], $ipAddress);

        return $plainCodes;
    }

    public function disable(User $user, ?string $ipAddress = null): void
    {
        $this->manageTwoFactor->clear($user);
        $this->auditLogger->log(null, $user, 'auth.2fa.disabled', $user, [], $ipAddress);
        TwoFactorChangedEvent::dispatch($user, 'disabled', $ipAddress);
    }

    public function verifyChallenge(User $user, string $codeOrRecovery, ?string $ipAddress = null): bool
    {
        $rateKey = $this->rateLimiter->key('2fa_challenge', (string) $user->id, $ipAddress ?? 'unknown');
        if ($this->rateLimiter->tooManyAttempts($rateKey, self::MAX_CHALLENGE_ATTEMPTS)) {
            throw ValidationException::withMessages([
                'code' => ['Too many invalid two-factor attempts. Please sign in again.'],
            ]);
        }

        $trimmed = trim($codeOrRecovery);
        $secret = (string) ($user->two_factor_secret ?? '');

        if ($secret !== '' && preg_match('/^\d{6}$/', $trimmed) === 1 && $this->verifyTotp($secret, $trimmed)) {
            $this->rateLimiter->clear($rateKey);

            return true;
        }

        // Fallback to single-use recovery code check
        $normalizedRecovery = strtoupper(str_replace('-', '', $trimmed));
        $storedHashes = is_array($user->two_factor_recovery_codes) ? $user->two_factor_recovery_codes : [];
        $candidateHash = hash('sha256', $normalizedRecovery);

        foreach ($storedHashes as $index => $hash) {
            if (is_string($hash) && hash_equals($hash, $candidateHash)) {
                unset($storedHashes[$index]);
                $this->manageTwoFactor->updateRecoveryCodes($user, array_values($storedHashes));
                $this->rateLimiter->clear($rateKey);
                $this->auditLogger->log(null, $user, 'auth.2fa.recovery_code_used', $user, [], $ipAddress);

                return true;
            }
        }

        $this->rateLimiter->hit($rateKey, 300);

        return false;
    }

    /**
     * @return array{0: list<string>, 1: list<string>}
     */
    private function generateRecoveryCodes(int $count = 8): array
    {
        $plain = [];
        $hashed = [];

        for ($i = 0; $i < $count; $i++) {
            $raw = strtoupper(Str::random(8));
            $plain[] = substr($raw, 0, 4) . '-' . substr($raw, 4, 4);
            $hashed[] = hash('sha256', $raw);
        }

        return [$plain, $hashed];
    }

    private function generateBase32Secret(int $bytes = 20): string
    {
        $random = random_bytes($bytes);
        $bits = '';
        for ($i = 0; $i < strlen($random); $i++) {
            $bits .= str_pad(decbin(ord($random[$i])), 8, '0', STR_PAD_LEFT);
        }

        $secret = '';
        foreach (str_split($bits, 5) as $chunk) {
            $secret .= self::BASE32_ALPHABET[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
        }

        return $secret;
    }

    private function verifyTotp(string $base32Secret, string $code, int $window = 1): bool
    {
        if (preg_match('/^\d{6}$/', trim($code)) !== 1) {
            return false;
        }

        $binaryKey = $this->base32Decode($base32Secret);
        if ($binaryKey === '') {
            return false;
        }

        $currentSlice = (int) floor(time() / self::TOTP_PERIOD);
        for ($offset = -$window; $offset <= $window; $offset++) {
            $expected = $this->hotp($binaryKey, $currentSlice + $offset);
            if (hash_equals($expected, trim($code))) {
                return true;
            }
        }

        return false;
    }

    private function hotp(string $binaryKey, int $counter): string
    {
        $binCounter = pack('N*', 0) . pack('N*', $counter);
        $hash = hash_hmac('sha1', $binCounter, $binaryKey, true);
        $offset = ord(substr($hash, -1)) & 0x0F;
        $truncated = (
            ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF)
        );

        return str_pad((string) ($truncated % (10 ** self::TOTP_DIGITS)), self::TOTP_DIGITS, '0', STR_PAD_LEFT);
    }

    private function base32Decode(string $secret): string
    {
        $clean = strtoupper(preg_replace('/[^A-Z2-7]/', '', $secret) ?? '');
        $bits = '';
        for ($i = 0; $i < strlen($clean); $i++) {
            $pos = strpos(self::BASE32_ALPHABET, $clean[$i]);
            if ($pos === false) {
                return '';
            }
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr((int) bindec($byte));
            }
        }

        return $out;
    }
}
