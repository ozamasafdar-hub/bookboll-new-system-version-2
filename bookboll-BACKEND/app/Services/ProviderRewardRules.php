<?php

namespace App\Services;

use App\Support\Money;
use Illuminate\Validation\ValidationException;

/** Provider-funded discounts. No wallet credit, cash conversion or country points. */
final class ProviderRewardRules
{
    public const DEFAULTS = [
        'bookings' => true, 'memberships' => false,
        'earn_points' => 1, 'spend_units' => 1,
        'redeem_points' => 100, 'discount_units' => 5,
        'max_percent' => 25, 'expiry_months' => 12,
    ];

    public static function validated(array $data): array
    {
        $rules = validator($data, [
            'bookings' => 'required|boolean',
            'memberships' => 'required|boolean',
            'earn_points' => 'required|integer|min:1|max:10000',
            'spend_units' => 'required|integer|min:1|max:10000',
            'redeem_points' => 'required|integer|min:1|max:1000000',
            'discount_units' => 'required|integer|min:1|max:10000',
            'max_percent' => 'required|integer|min:1|max:100',
            'expiry_months' => 'required|integer|min:0|max:60',
        ])->validate();
        foreach (self::DEFAULTS as $key => $default) {
            $rules[$key] = is_bool($default) ? (bool) $rules[$key] : (int) $rules[$key];
        }
        if (!$rules['bookings'] && !$rules['memberships']) {
            throw ValidationException::withMessages(['bookings' => 'Choose bookings, memberships or both.']);
        }
        return $rules;
    }

    /** Whole reward blocks only. The fee base precedes any payment tender. */
    public static function example(array $rules, string $currency, int $subtotal, int $points): array
    {
        $unit = Money::factor($currency);
        $block = $rules['discount_units'] * $unit;
        $limit = intdiv($subtotal * $rules['max_percent'], 100);
        $blocks = min(intdiv($points, $rules['redeem_points']), intdiv($limit, $block));
        $net = $subtotal - $blocks * $block;
        return [
            'discount_minor' => $blocks * $block,
            'fee_base_minor' => $net,
            'points_used' => $blocks * $rules['redeem_points'],
            'points_earned' => intdiv($net, $rules['spend_units'] * $unit) * $rules['earn_points'],
        ];
    }
}
