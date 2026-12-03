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
            $interval === 'term' && !empty($terms['duration_count']) && !empty($terms['duration_unit'])
                && in_array($terms['type'] ?? null, ['course','camp'], true) => $terms['type'].'_pass',
            $interval === 'session' && !empty($terms['session_count']) => match ($terms['type'] ?? null) {
                'pack' => 'session_pack', 'drop_in' => 'drop_in', default => null,
            },
            default => null,
        };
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
        return Arr::only($quote, ['access_type','session_count','duration_count','duration_unit','timezone','cancel_mode','pause_mode']);
    }
}
