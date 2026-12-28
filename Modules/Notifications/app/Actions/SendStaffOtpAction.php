<?php

namespace Modules\Notifications\Actions;

use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use Modules\Auth\Models\User;
use Modules\Notifications\Models\WhatsAppVerificationOtp;
use Modules\Notifications\Services\MetaCloudApiClient;
use Modules\Notifications\Services\NotificationResult;
use Modules\Shared\Services\PlatformBrand;
use Modules\Shared\Support\PhoneNormalizer;
use Modules\Workspace\Models\Business;

class SendStaffOtpAction
{
    public const TTL_SECONDS = 600;

    public function __construct(
        private readonly MetaCloudApiClient $metaClient,
    ) {}

    /**
     * @return array{
     *   phone: string,
     *   expires_in: int,
     *   result: NotificationResult
     * }
     */
    public function handle(User $user, ?Business $business, string $rawPhone): array
    {
        $e164 = PhoneNormalizer::toE164($rawPhone);
        if ($e164 === '') {
            throw new InvalidArgumentException('Enter a valid phone number with country code (e.g. +2348031234567).');
        }

        $takenByOther = User::where('whatsapp_phone', $e164)
            ->where('id', '!=', $user->id)
            ->whereNotNull('whatsapp_verified_at')
            ->exists();

        $brandName = PlatformBrand::name();

        if ($takenByOther) {
            throw new InvalidArgumentException("This WhatsApp number is already linked to another {$brandName} account.");
        }

        WhatsAppVerificationOtp::where('user_id', $user->id)
            ->whereNull('verified_at')
            ->delete();

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        WhatsAppVerificationOtp::create([
            'user_id' => $user->id,
            'phone' => $e164,
            'code_hash' => Hash::make($code),
            'attempts' => 0,
            'expires_at' => now()->addSeconds(self::TTL_SECONDS),
            'created_at' => now(),
        ]);

        $message = "Your {$brandName} WhatsApp Copilot code is {$code}. Enter this 6-digit code in Account Settings within 10 minutes (or reply LINK {$code} here).";

        $result = $this->metaClient->sendText(
            business: $business,
            toPhone: $e164,
            body: $message,
            dispatchType: 'otp',
            relatedType: User::class,
            relatedId: $user->id,
        );

        return [
            'phone' => $e164,
            'expires_in' => self::TTL_SECONDS,
            'result' => $result,
        ];
    }
}
