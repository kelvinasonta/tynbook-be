<?php

namespace Modules\Notifications\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use Modules\Auth\Models\User;
use Modules\Notifications\Models\WhatsAppVerificationOtp;
use Modules\Shared\Services\PlatformBrand;
use Modules\Shared\Support\PhoneNormalizer;
use Modules\Workspace\Models\Business;

class VerifyStaffOtpAction
{
    public const MAX_ATTEMPTS = 5;

    public function handle(User $user, ?Business $business, string $rawPhone, string $code): User
    {
        $e164 = PhoneNormalizer::toE164($rawPhone);
        if ($e164 === '') {
            throw new InvalidArgumentException('Invalid WhatsApp phone number.');
        }

        $otp = WhatsAppVerificationOtp::where('user_id', $user->id)
            ->where('phone', $e164)
            ->whereNull('verified_at')
            ->latest('id')
            ->first();

        if (! $otp) {
            throw new InvalidArgumentException('No active verification code found. Request a new OTP first.');
        }

        if ($otp->expires_at->isPast()) {
            throw new InvalidArgumentException('This verification code has expired. Request a new OTP.');
        }

        if ($otp->attempts >= self::MAX_ATTEMPTS) {
            throw new InvalidArgumentException('Too many incorrect verification attempts. Request a new OTP.');
        }

        if (! Hash::check(trim($code), $otp->code_hash)) {
            $otp->increment('attempts');
            throw new InvalidArgumentException('Invalid 6-digit verification code.');
        }

        return DB::transaction(function () use ($user, $business, $otp, $e164): User {
            $takenByOther = User::where('whatsapp_phone', $e164)
                ->where('id', '!=', $user->id)
                ->whereNotNull('whatsapp_verified_at')
                ->exists();

            if ($takenByOther) {
                throw new InvalidArgumentException('This WhatsApp number is already linked to another '.PlatformBrand::name().' account.');
            }

            $otp->update(['verified_at' => now()]);

            $user->update([
                'whatsapp_phone' => $e164,
                'whatsapp_verified_at' => now(),
                'whatsapp_active_business_id' => $business?->id ?? $user->active_business_id,
            ]);

            return $user->fresh();
        });
    }

    /**
     * Verify OTP directly from an inbound WhatsApp message ("LINK 482910").
     */
    public function verifyFromInboundPhone(string $rawPhone, string $code): ?User
    {
        $e164 = PhoneNormalizer::toE164($rawPhone);
        if ($e164 === '') {
            return null;
        }

        $otp = WhatsAppVerificationOtp::with('user')
            ->where('phone', $e164)
            ->whereNull('verified_at')
            ->where('expires_at', '>', now())
            ->where('attempts', '<', self::MAX_ATTEMPTS)
            ->latest('id')
            ->first();

        if (! $otp || ! $otp->user || $otp->user->is_suspended) {
            return null;
        }

        if (! Hash::check(trim($code), $otp->code_hash)) {
            $otp->increment('attempts');

            return null;
        }

        return $this->handle($otp->user, $otp->user->activeBusiness(), $e164, $code);
    }
}
