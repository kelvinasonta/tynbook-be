<?php

namespace Modules\Shared\Services;

use Modules\Shared\Services\Money;

use InvalidArgumentException;
use OverflowException;

final class Money
{
    private const LIMB_BITS = 30;

    private const LIMB_BASE = 1 << self::LIMB_BITS; // 1_073_741_824

    private const LIMB_MASK = self::LIMB_BASE - 1;

    public static function formatNaira(int $kobo): string
    {
        return self::formatCurrency($kobo, 'NGN');
    }

    public static function formatCurrency(int $minorUnits, ?string $currencyCode = 'NGN'): string
    {
        $code = strtoupper(trim((string) ($currencyCode ?: 'NGN')));
        $symbol = match ($code) {
            'NGN' => '₦',
            'USD' => '$',
            'GBP' => '£',
            'EUR' => '€',
            'KES' => 'KSh ',
            'GHS' => 'GH₵',
            'ZAR' => 'R',
            default => $code.' ',
        };

        [$negative, $whole, $frac] = self::splitKoboString($minorUnits);
        $grouped = strrev(implode(',', str_split(strrev($whole), 3)));

        return ($negative ? '-' : '').$symbol.$grouped.'.'.$frac;
    }

    public static function formatDecimal(int $kobo): string
    {
        [$negative, $whole, $frac] = self::splitKoboString($kobo);

        return ($negative ? '-' : '').$whole.'.'.$frac;
    }

    public static function percentOf(int $amountKobo, float|int|string $ratePercent): int
    {
        if ($amountKobo <= 0) {
            return 0;
        }

        ['digits' => $digits, 'scale' => $scale] = self::parseNonNegativeDecimal($ratePercent);
        if ($digits === '0') {
            return 0;
        }

        return self::scaleMultiplyShiftHalfUp($amountKobo, $digits, $scale + 2);
    }

    public static function multiplyDecimalHalfUp(int $amountKobo, float|int|string $multiplier): int
    {
        if ($amountKobo <= 0) {
            return 0;
        }

        ['digits' => $digits, 'scale' => $scale] = self::parseNonNegativeDecimal($multiplier);
        if ($digits === '0') {
            return 0;
        }

        return self::scaleMultiplyShiftHalfUp($amountKobo, $digits, $scale);
    }

    public static function multiplyDivideHalfUp(int $amount, int $numerator, int $denominator): int
    {
        if ($denominator <= 0) {
            throw new InvalidArgumentException('Denominator must be a positive integer.');
        }

        if ($amount <= 0 || $numerator <= 0) {
            return 0;
        }

        if ($amount <= intdiv(PHP_INT_MAX, $numerator)) {
            $product = $amount * $numerator;
            $quotient = intdiv($product, $denominator);
            $remainder = $product % $denominator;

            if ($remainder >= $denominator - $remainder) {
                $quotient++;
            }

            return $quotient;
        }

        return self::multiplyDivideHalfUpLimbs($amount, $numerator, $denominator);
    }

    public static function proRata(int $amountKobo, int $numerator, int $denominator): int
    {
        if ($amountKobo <= 0 || $numerator <= 0 || $denominator <= 0) {
            return 0;
        }

        if ($numerator >= $denominator) {
            return $amountKobo;
        }

        return min($amountKobo, self::multiplyDivideHalfUp($amountKobo, $numerator, $denominator));
    }

    /**
     * @return array{0: bool, 1: string, 2: string}
     */
    private static function splitKoboString(int $kobo): array
    {
        $raw = (string) $kobo;
        $negative = str_starts_with($raw, '-');
        $digits = $negative ? substr($raw, 1) : $raw;

        if (strlen($digits) <= 2) {
            return [$negative, '0', str_pad($digits, 2, '0', STR_PAD_LEFT)];
        }

        return [$negative, substr($digits, 0, -2), substr($digits, -2)];
    }

    /**
     * @return array{digits: string, scale: int}
     */
    private static function parseNonNegativeDecimal(float|int|string $value): array
    {
        if (is_int($value)) {
            if ($value <= 0) {
                return ['digits' => '0', 'scale' => 0];
            }

            return ['digits' => (string) $value, 'scale' => 0];
        }

        if (is_float($value)) {
            if (! is_finite($value) || $value <= 0.0) {
                return ['digits' => '0', 'scale' => 0];
            }
            $raw = (string) $value;
        } else {
            $raw = trim($value);
            if ($raw === '') {
                throw new InvalidArgumentException('Decimal input cannot be empty.');
            }
        }

        if (! preg_match('/^([+-]?)(?:(\d+)(?:\.(\d*))?|\.(\d+))(?:[eE]([+-]?\d+))?$/', $raw, $m)) {
            throw new InvalidArgumentException("Invalid decimal value: {$raw}");
        }

        if ($m[1] === '-') {
            return ['digits' => '0', 'scale' => 0];
        }

        $intPart = $m[2] !== '' ? $m[2] : '0';
        $fracPart = ($m[3] ?? '') !== '' ? $m[3] : ($m[4] ?? '');
        $exp = isset($m[5]) && $m[5] !== '' ? (int) $m[5] : 0;

        $digits = $intPart.$fracPart;
        $scale = strlen($fracPart) - $exp;

        if ($scale < 0) {
            $digits .= str_repeat('0', -$scale);
            $scale = 0;
        }

        while ($scale > 0 && strlen($digits) > 0 && $digits[strlen($digits) - 1] === '0') {
            $digits = substr($digits, 0, -1);
            $scale--;
        }

        $digits = ltrim($digits, '0');
        if ($digits === '') {
            return ['digits' => '0', 'scale' => 0];
        }

        return ['digits' => $digits, 'scale' => $scale];
    }

    private static function scaleMultiplyShiftHalfUp(int $amount, string $digits, int $rightShift): int
    {
        if ($rightShift === 0) {
            if (strlen($digits) <= 18) {
                $num = (int) $digits;
                if ($amount <= intdiv(PHP_INT_MAX, $num)) {
                    return $amount * $num;
                }
            }
            $product = self::multiplyBase10Strings((string) $amount, $digits);

            return self::stringToIntChecked($product);
        }

        if ($rightShift <= 18 && strlen($digits) <= 18) {
            $denominator = 10 ** $rightShift;

            return self::multiplyDivideHalfUp($amount, (int) $digits, $denominator);
        }

        $product = self::multiplyBase10Strings((string) $amount, $digits);
        if (strlen($product) <= $rightShift) {
            $product = str_pad($product, $rightShift + 1, '0', STR_PAD_LEFT);
        }

        $splitAt = strlen($product) - $rightShift;
        $intPart = substr($product, 0, $splitAt);
        $firstDropped = $product[$splitAt];
        $result = self::stringToIntChecked($intPart);

        if ($firstDropped >= '5') {
            if ($result === PHP_INT_MAX) {
                throw new OverflowException('Result exceeds maximum supported 64-bit integer.');
            }
            $result++;
        }

        return $result;
    }

    private static function multiplyDivideHalfUpLimbs(int $amount, int $numerator, int $denominator): int
    {
        $a = [
            $amount & self::LIMB_MASK,
            ($amount >> self::LIMB_BITS) & self::LIMB_MASK,
            $amount >> (2 * self::LIMB_BITS),
        ];
        $b = [
            $numerator & self::LIMB_MASK,
            ($numerator >> self::LIMB_BITS) & self::LIMB_MASK,
            $numerator >> (2 * self::LIMB_BITS),
        ];

        $p = [0, 0, 0, 0, 0, 0];
        for ($i = 0; $i < 3; $i++) {
            $carry = 0;
            for ($j = 0; $j < 3; $j++) {
                $sum = $p[$i + $j] + ($a[$i] * $b[$j]) + $carry;
                $p[$i + $j] = $sum & self::LIMB_MASK;
                $carry = $sum >> self::LIMB_BITS;
            }
            $p[$i + 3] += $carry;
        }

        $d0 = $denominator & self::LIMB_MASK;
        $d1 = ($denominator >> self::LIMB_BITS) & self::LIMB_MASK;
        $d2 = $denominator >> (2 * self::LIMB_BITS);

        $r0 = 0;
        $r1 = 0;
        $r2 = 0;

        $q0 = 0;
        $q1 = 0;
        $q2 = 0;

        $topLimb = 5;
        while ($topLimb > 0 && $p[$topLimb] === 0) {
            $topLimb--;
        }

        for ($limbIdx = $topLimb; $limbIdx >= 0; $limbIdx--) {
            $limbVal = $p[$limbIdx];
            for ($bitPos = self::LIMB_BITS - 1; $bitPos >= 0; $bitPos--) {
                $bit = ($limbVal >> $bitPos) & 1;

                // Shift quotient left by 1
                if ($q2 > 3) {
                    // If setting bit after shift could exceed 63 bits, check before adding
                    $qOverflowCheck = ($q2 << 1) | ($q1 >> (self::LIMB_BITS - 1));
                    if ($qOverflowCheck > 7) {
                        throw new OverflowException('Quotient exceeds maximum supported 64-bit integer.');
                    }
                }
                $q2 = ($q2 << 1) | ($q1 >> (self::LIMB_BITS - 1));
                $q1 = (($q1 << 1) & self::LIMB_MASK) | ($q0 >> (self::LIMB_BITS - 1));
                $q0 = ($q0 << 1) & self::LIMB_MASK;

                // Shift remainder left by 1 + incoming bit
                $r2 = ($r2 << 1) | ($r1 >> (self::LIMB_BITS - 1));
                $r1 = (($r1 << 1) & self::LIMB_MASK) | ($r0 >> (self::LIMB_BITS - 1));
                $r0 = (($r0 << 1) & self::LIMB_MASK) | $bit;

                $ge = $r2 > $d2 || ($r2 === $d2 && ($r1 > $d1 || ($r1 === $d1 && $r0 >= $d0)));
                if ($ge) {
                    $r0 -= $d0;
                    if ($r0 < 0) {
                        $r0 += self::LIMB_BASE;
                        $r1--;
                    }
                    $r1 -= $d1;
                    if ($r1 < 0) {
                        $r1 += self::LIMB_BASE;
                        $r2--;
                    }
                    $r2 -= $d2;

                    $q0 |= 1;
                }
            }
        }

        // Half-up check: 2 * remainder >= denominator
        $r2 = ($r2 << 1) | ($r1 >> (self::LIMB_BITS - 1));
        $r1 = (($r1 << 1) & self::LIMB_MASK) | ($r0 >> (self::LIMB_BITS - 1));
        $r0 = ($r0 << 1) & self::LIMB_MASK;

        $roundUp = $r2 > $d2 || ($r2 === $d2 && ($r1 > $d1 || ($r1 === $d1 && $r0 >= $d0)));
        if ($roundUp) {
            $q0++;
            if ($q0 >= self::LIMB_BASE) {
                $q0 = 0;
                $q1++;
                if ($q1 >= self::LIMB_BASE) {
                    $q1 = 0;
                    $q2++;
                }
            }
        }

        if ($q2 > 7) {
            throw new OverflowException('Result exceeds maximum supported 64-bit integer.');
        }

        return $q0 + ($q1 << self::LIMB_BITS) + ($q2 << (2 * self::LIMB_BITS));
    }

    private static function multiplyBase10Strings(string $a, string $b): string
    {
        $lenA = strlen($a);
        $lenB = strlen($b);
        $res = array_fill(0, $lenA + $lenB, 0);

        for ($i = $lenA - 1; $i >= 0; $i--) {
            $da = (int) $a[$i];
            $carry = 0;
            for ($j = $lenB - 1; $j >= 0; $j--) {
                $sum = $res[$i + $j + 1] + ($da * (int) $b[$j]) + $carry;
                $res[$i + $j + 1] = $sum % 10;
                $carry = intdiv($sum, 10);
            }
            $res[$i] += $carry;
        }

        $str = ltrim(implode('', $res), '0');

        return $str === '' ? '0' : $str;
    }

    private static function stringToIntChecked(string $digits): int
    {
        $maxStr = (string) PHP_INT_MAX;
        $clean = ltrim($digits, '0');
        if ($clean === '') {
            return 0;
        }

        if (strlen($clean) > strlen($maxStr) || (strlen($clean) === strlen($maxStr) && strcmp($clean, $maxStr) > 0)) {
            throw new OverflowException('Result exceeds maximum supported 64-bit integer.');
        }

        return (int) $clean;
    }
}
