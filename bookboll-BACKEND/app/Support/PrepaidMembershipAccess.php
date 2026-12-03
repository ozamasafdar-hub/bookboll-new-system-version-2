<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;

final class PrepaidMembershipAccess
{
    public static function type(array $terms, ?string $interval): ?string
    {
        return match (true) {
            ($terms['type'] ?? null) === 'time_pass' && $interval === 'term' => 'time_pass',
            $interval === 'term' && (self::fixed($terms) || (!empty($terms['duration_count']) && !empty($terms['duration_unit'])))
                && in_array($terms['type'] ?? null, ['course','camp'], true) => $terms['type'].'_pass',
            $interval === 'session' && !empty($terms['session_count']) => match ($terms['type'] ?? null) {
                'pack' => 'session_pack', 'drop_in' => 'drop_in', default => null,
            },
            default => null,
        };
    }

    public static function fixed(array $terms): bool
    {
        return ($terms['access_window'] ?? null) === 'fixed';
    }

    /** The last day includes its full local calendar day, including daylight-saving changes. */
    public static function window(array $terms, string $timezone): array
    {
        $dates = Arr::only($terms, ['access_window','dated_sessions']);
        if (!self::fixed($terms)) return $dates;
        $dates += Arr::only($terms, ['term_starts_on','term_ends_on']);
        if (empty($dates['term_ends_on']) || empty($dates['term_starts_on'])) return $dates + ['sales_closed'=>true];
        // New Checkout sessions must remain open for at least 30 minutes.
        $cutoff = CarbonImmutable::parse($dates['term_ends_on'], $timezone)->addDay()->startOfDay()->subMinutes(31);
        return $dates + ['sales_close_at'=>$cutoff->toIso8601String(), 'sales_closed'=>now()->gte($cutoff)];
    }

    public static function endOn(string $start, ?string $unit, ?int $count, string $timezone): ?string
    {
        if (!$count) return null;
        $day = CarbonImmutable::parse($start, $timezone);
        $exclusive = match ($unit) {
            'days' => $day->addDays($count), 'weeks' => $day->addWeeks($count),
            'months' => $day->addMonthsNoOverflow($count), default => null,
        };
        return $exclusive?->subDay()->toDateString();
    }

    public static function snapshot(array $quote): ?array
    {
        if (empty($quote['access_type'])) return null;
        return Arr::only($quote, ['access_type','access_window','term_starts_on','term_ends_on','schedule','dated_sessions','session_count','duration_count','duration_unit','timezone','cancel_mode','pause_mode']);
    }
}
