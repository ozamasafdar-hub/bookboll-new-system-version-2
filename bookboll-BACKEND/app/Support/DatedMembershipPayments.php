<?php

namespace App\Support;

use Carbon\CarbonImmutable;

final class DatedMembershipPayments
{
    public static function applies(array $terms): bool
    {
        return PrepaidMembershipAccess::fixed($terms) && in_array($terms['type'] ?? null, ['course','camp'], true)
            && ($terms['promotion'] ?? null) === 'package';
    }

    public static function installmentDates(int $timestamp, int $count, string $timezone): array
    {
        $anchor = CarbonImmutable::createFromTimestamp($timestamp, 'UTC');
        $dates = [];
        for ($period = 0; $period < $count; $period++) {
            $dates[] = $anchor->addMonthsNoOverflow($period)->timezone($timezone)->toDateString();
        }
        return $dates;
    }

    public static function choices(array $terms, string $timezone): array
    {
        if (!self::applies($terms)) return [];
        $method = $terms['package_payments'] ?? null;
        $count = (int) ($terms['package_months'] ?? 0);
        $window = PrepaidMembershipAccess::window($terms, $timezone);
        $options = [];
        $deadline = null;
        if (isset($window['sales_close_at']) && $count >= 2 && $count <= 24 && in_array($method, ['monthly','both'], true)) {
            $end = CarbonImmutable::parse($terms['term_ends_on'], $timezone)->addDay()->startOfDay()->utc();
            $month = $end->startOfMonth()->subMonthsNoOverflow($count - 1);
            // First UTC anchor whose last invoice would reach the next local day.
            // When there is no matching day (e.g. 31 April), the cutoff is the next month's first instant.
            $deadline = $end->day > $month->daysInMonth ? $month->addMonth() : $month->day($end->day)->setTimeFrom($end);
            $anchor = CarbonImmutable::now('UTC');
            // Several UTC anchor days can clamp to a short month's final day.
            // Keep accepting any anchor that still places the actual last invoice inside the term.
            if ($anchor->gte($deadline) && $anchor->addMonthsNoOverflow($count - 1)->lt($end)) {
                $deadline = $anchor->setTimeFrom($end);
            }
            $deadline = $deadline->min(CarbonImmutable::parse($window['sales_close_at']));
            if (now()->lt($deadline)) $options[] = 'monthly';
        }
        if (empty($window['sales_closed']) && in_array($method, ['upfront','both'], true)) $options[] = 'upfront';

        return ['available_payment_options'=>$options, 'monthly_available'=>in_array('monthly', $options, true),
            'sales_closed'=>!$options, 'monthly_sales_close_at'=>$deadline?->toIso8601String()];
    }
}
