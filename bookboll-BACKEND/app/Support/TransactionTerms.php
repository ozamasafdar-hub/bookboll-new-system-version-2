<?php

namespace App\Support;

use App\Models\{Business, ClassProgram, Venue};
use App\Services\EventJoinPaymentService;
use Carbon\CarbonImmutable;

/** Capture once, alongside the original amounts. No lookups from receipt or refund readers. */
final class TransactionTerms
{
    private static function capture(string $module, array $targets, string $zone, array $keys): array
    {
        $resolved = ServiceRuleOverrides::resolve($targets, $module === 'booking');
        $fields = array_flip($keys);
        $terms = [
            'schema' => 1, 'module' => $module, 'timezone' => $zone,
            'targets' => array_filter($targets),
            'values' => array_intersect_key($resolved['rules'], $fields),
            'sources' => array_intersect_key($resolved['sources'], $fields),
            'override_ids' => array_intersect_key($resolved['versions'], $fields),
        ];
        // Platform defaults have no revision row. Identical effective terms share a version.
        $terms['version'] = hash('sha256', json_encode($terms, JSON_THROW_ON_ERROR));
        $terms['recorded_at'] = now('UTC')->toIso8601String();
        return $terms;
    }

    public static function booking(?Venue $venue): array
    {
        return self::capture('booking',
            ServiceRuleOverrides::targets($venue, ServiceRuleOverrides::businessOf($venue)),
            $venue?->timezone_override ?: config('app.timezone'),
            ['booking_hold_minutes', 'deposit_payment_timeout_minutes', BookingPolicies::GRACE,
                'cancellation_hours', 'noshow_policy']);
    }

    public static function membership(ClassProgram $program, ?Business $business, ?string $zone): array
    {
        return self::capture('membership', ServiceRuleOverrides::targets($program->venue, $business),
            $zone ?: ($program->venue?->timezone_override ?: config('app.timezone')),
            ['trial_cancel_policy', 'membership_checkout_notice']);
    }

    public static function event(?Venue $venue, array $data): array
    {
        $targets = $venue ? ServiceRuleOverrides::targets($venue, ServiceRuleOverrides::businessOf($venue))
            : ServiceRuleOverrides::area($data['country_id'] ?? null, $data['city_id'] ?? null);
        $terms = self::capture('event', $targets, $venue?->timezone_override ?: config('app.timezone'),
            ['event_hold_minutes', 'event_join_notice', 'event_credit_hours']);
        return $terms + self::eventTimes($data['game_date'], $data['start_time'], $terms['timezone'],
            $terms['values']['event_credit_hours']);
    }

    public static function eventTimes(string $date, string $time, string $zone, int $hours = EventJoinPaymentService::CREDIT_HOURS): array
    {
        $start = CarbonImmutable::parse($date.' '.$time, $zone)->utc();
        return ['timezone' => $zone, 'starts_at' => $start->toIso8601String(),
            'credit_deadline' => $start->subHours($hours)->toIso8601String()];
    }
}
