<?php

namespace App\Support;

use App\Models\Listing;
use App\Models\SpecialDay;
use App\Models\TimeBlock;
use Carbon\Carbon;

/**
 * Resolve exceptions on a calendar date. A window belongs to its opening date,
 * but slots after midnight are booked, locked and priced on the following date.
 * Only project the continuation in memory so editing/removing the original
 * window never overwrites tomorrow's normal hours or its own exception.
 */
final class SpecialHours
{
    public readonly ?SpecialDay $today;
    public readonly ?SpecialDay $carry;
    public readonly int $carryUntil;

    public static function forDate(Listing $listing, $date): self
    {
        $date = Carbon::parse($date);
        $days = SpecialDay::with('timeBlocks')->applicableTo($listing)
            ->whereBetween('date', [$date->copy()->subDay()->toDateString(), $date->copy()->addDay()->toDateString()])
            ->get()->groupBy(fn ($day) => $day->date->toDateString())->map(fn ($days) => $days->first());

        return new self($days->get($date->copy()->subDay()->toDateString()), $days->get($date->toDateString()),
            $days->get($date->copy()->addDay()->toDateString()));
    }

    public function __construct(public readonly ?SpecialDay $previous, ?SpecialDay $day, ?SpecialDay $next)
    {
        $this->today = self::limitOvernight($day, $next);
        $before = self::limitOvernight($previous, $day);
        $block = $before?->timeBlocks->first(fn ($b) => self::overnight($b));
        if (!$block || $before->type === 'holiday') {
            $this->carry = null;
            $this->carryUntil = 0;
            return;
        }
        $tail = clone $block;
        $tail->start_time = '00:00';
        $this->carry = (clone $before)->setRelation('timeBlocks', collect([$tail]));
        $this->carryUntil = timeToMinutes($tail->end_time);
    }

    public static function overnight(TimeBlock $block): bool
    {
        $end = timeToMinutes($block->end_time);
        return $end > 0 && $end < timeToMinutes($block->start_time);
    }

    // An explicit closure takes effect at midnight. If tomorrow has special
    // hours of its own, they take precedence from its first opening onwards.
    private static function limitOvernight(?SpecialDay $day, ?SpecialDay $next): ?SpecialDay
    {
        if (!$day || !$next || !$day->timeBlocks->contains(fn ($b) => self::overnight($b))) {
            return $day;
        }
        $limit = $next->type === 'holiday' ? 0 : ($next->timeBlocks->min(fn ($b) => timeToMinutes($b->start_time)) ?? 1440);
        return (clone $day)->setRelation('timeBlocks', $day->timeBlocks->map(function ($block) use ($limit) {
            if (self::overnight($block) && timeToMinutes($block->end_time) > $limit) {
                $block = clone $block;
                $block->end_time = sprintf('%02d:%02d:00', intdiv($limit, 60), $limit % 60);
                $block->strictClose = true;
            }
            return $block;
        }));
    }

    public function at(string $start): ?SpecialDay
    {
        return timeToMinutes($start) < $this->carryUntil ? $this->carry : $this->today;
    }
}
