<?php

namespace App\Support;

use Carbon\Carbon;

final class SlotOccupancy
{
    /** Count simultaneous uses of the listing inside a half-open booking interval. */
    public static function peak(iterable $rows, string $date, string $start, string $end): int
    {
        [$from, $until] = self::interval($date, $start, $end);
        $changes = [];
        foreach ($rows as $row) {
            $rowDate = $row->date ? substr((string) $row->date, 0, 10) : $date;
            [$first, $last] = self::interval($rowDate, $row->start_time, $row->end_time);
            $first = max($from, $first);
            $last = min($until, $last);
            if ($first < $last) {
                $changes[$first] = ($changes[$first] ?? 0) + 1;
                $changes[$last] = ($changes[$last] ?? 0) - 1;
            }
        }
        ksort($changes, SORT_NUMERIC);
        $used = $peak = 0;
        foreach ($changes as $change) {
            $used += $change;
            $peak = max($used, $peak);
        }
        return $peak;
    }

    private static function interval(string $date, string $start, string $end): array
    {
        $from = Carbon::parse($date.' '.$start);
        $until = Carbon::parse($date.' '.$end);
        if ($until->lte($from)) {
            $until->addDay();
        }
        return [$from->timestamp, $until->timestamp];
    }
}
