<?php

namespace Modules\Shared\Support;

class PhoneNormalizer
{
    /**
     * Normalize Nigerian or international phone numbers to canonical E.164 (+234...).
     */
    public static function toE164(?string $phone): string
    {
        $raw = trim((string) $phone);
        if ($raw === '') {
            return '';
        }

        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if ($digits === '') {
            return '';
        }

        if (str_starts_with($digits, '0') && strlen($digits) === 11) {
            return '+234'.substr($digits, 1);
        }

        if (strlen($digits) === 10) {
            return '+234'.$digits;
        }

        if (strlen($digits) < 7 || strlen($digits) > 15) {
            return '';
        }

        return '+'.$digits;
    }

    /**
     * Strip leading '+' for Meta Graph API & Termii SMS recipients.
     */
    public static function toWhatsAppDigits(?string $phone): string
    {
        $e164 = self::toE164($phone);

        return $e164 !== '' ? ltrim($e164, '+') : '';
    }
}
