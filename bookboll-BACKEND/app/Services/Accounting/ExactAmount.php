<?php

namespace App\Services\Accounting;

use DomainException;

/** Rational minor-unit arithmetic, never a guessed decimal exchange rate. */
final class ExactAmount
{
    public static function decimal(string $amount, int $exponent): int
    {
        if ($exponent < 0 || $exponent > 3 || ! preg_match('/^([0-9]+)(?:\.([0-9]+))?$/D', $amount, $m)) {
            throw new DomainException('Invalid original-currency amount.');
        }
        $fraction = $m[2] ?? '';
        if (trim(substr($fraction, $exponent), '0') !== '') {
            throw new DomainException('Amount has fractional minor units.');
        }
        $minor = ltrim($m[1].str_pad(substr($fraction, 0, $exponent), $exponent, '0'), '0');
        $minor = $minor === '' ? '0' : $minor;
        if (strlen($minor) > strlen((string) PHP_INT_MAX) || (strlen($minor) === strlen((string) PHP_INT_MAX) && strcmp($minor, (string) PHP_INT_MAX) > 0)) {
            throw new DomainException('Amount exceeds integer storage.');
        }

        return (int) $minor;
    }

    public static function ratio(int $part, int $numerator, int $denominator): int
    {
        if ($part < 0 || $numerator < 0 || $denominator <= 0) {
            throw new DomainException('Invalid settlement ratio.');
        }
        // BCMath is already used by the payment runtime. Refuse approximate fallback.
        if (! function_exists('bcmul')) {
            throw new DomainException('Exact monetary arithmetic requires BCMath.');
        }
        $product = bcmul((string) $part, (string) $numerator, 0);
        $rounded = bcdiv(bcadd($product, (string) intdiv($denominator, 2), 0), (string) $denominator, 0);
        if (bccomp($rounded, (string) PHP_INT_MAX, 0) > 0) {
            throw new DomainException('Settlement amount exceeds integer storage.');
        }

        return (int) $rounded;
    }

    public static function portion(int $already, int $part, int $settlementGross, int $originalGross): int
    {
        if ($already < 0 || $part < 0 || $already > $originalGross || $part > $originalGross - $already) {
            throw new DomainException('Conversion exceeds original funding amount.');
        }

        return self::ratio($already + $part, $settlementGross, $originalGross) - self::ratio($already,$settlementGross,$originalGross);
    }
}
