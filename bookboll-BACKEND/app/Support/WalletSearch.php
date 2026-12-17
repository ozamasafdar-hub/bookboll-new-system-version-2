<?php

namespace App\Support;

final class WalletSearch
{
    public static function paymentId(string $term): ?int
    {
        return preg_match('/^(?:payment\s*#?\s*|#\s*|pay-)?0*([1-9][0-9]{0,17})$/iu', trim($term), $match)
            ? (int) $match[1] : null;
    }

    public static function creditId(string $term): ?int
    {
        return preg_match('/^credit\s*#?\s*0*([1-9][0-9]{0,17})$/iu', trim($term), $match)
            ? (int) $match[1] : null;
    }

    public static function like(string $term): string
    {
        return '%'.addcslashes($term, '\\%_').'%';
    }
}
