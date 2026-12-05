<?php

/**
 * The scheduler only runs when the host's cron calls it, and on this shared
 * hosting cron cannot fire more often than every five minutes. schedule:run
 * therefore only ever sees minutes :00, :05, :10 ... :55, and a task whose
 * minute is not one of those is never due — it is skipped silently, for ever.
 * That is how images:variants (at :41) and the Stripe URL backfill (at :17)
 * went months without a single run.
 */

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;

/**
 * The minutes a cron expression names. A bare `*` names none: it fires on
 * whatever minute cron happens to call, so under a five-minute cron an
 * everyMinute() task simply becomes an every-five-minutes one, which is fine.
 */
function scheduledMinutes(string $expression): array
{
    $minute = explode(' ', trim($expression))[0];

    if ($minute === '*') {
        return [];
    }

    $minutes = [];
    foreach (explode(',', $minute) as $part) {
        if (preg_match('/^(\*|\d+-\d+)\/(\d+)$/', $part, $m)) {
            [$lo, $hi] = $m[1] === '*' ? [0, 59] : array_map('intval', explode('-', $m[1]));
            for ($i = $lo; $i <= $hi; $i += (int) $m[2]) {
                $minutes[] = $i;
            }
        } elseif (preg_match('/^(\d+)-(\d+)$/', $part, $m)) {
            array_push($minutes, ...range((int) $m[1], (int) $m[2]));
        } else {
            $minutes[] = (int) $part;
        }
    }

    return $minutes;
}

it('schedules every task on a minute a five-minute cron can reach', function () {
    app(Kernel::class)->bootstrap();

    $events = app(Schedule::class)->events();
    expect($events)->not->toBeEmpty();

    foreach ($events as $event) {
        $unreachable = array_values(array_filter(scheduledMinutes($event->expression), fn ($m) => $m % 5 !== 0));

        expect($unreachable)->toBe(
            [],
            "{$event->command} is scheduled at minute(s) " . implode(',', $unreachable)
            . " ({$event->expression}); a */5 cron never reaches them"
        );
    }
});

it('reads a cron minute field the way cron does', function () {
    expect(scheduledMinutes('*/5 * * * *'))->toBe(range(0, 55, 5))
        ->and(scheduledMinutes('17 * * * *'))->toBe([17])
        ->and(scheduledMinutes('20 0 * * *'))->toBe([20])
        ->and(scheduledMinutes('0,30 * * * *'))->toBe([0, 30])
        ->and(scheduledMinutes('* * * * *'))->toBe([]);
});
