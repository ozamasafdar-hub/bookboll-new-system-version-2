<?php

namespace App\Support;

use App\Models\Setting;

final class BookingPolicies
{
    public const PUBLIC_KEYS = [
        'booking_hold_minutes', 'deposit_payment_timeout_minutes', 'cancellation_hours',
        'noshow_policy', 'trial_cancel_policy',
    ];

    // Older installations may still have the original example notices in the settings table.
    public const ORIGINAL_NOTICES = [
        'noshow_policy' => 'Customer forfeits deposit. Provider receives nothing. Provider may ban the customer from the dashboard.',
        'trial_cancel_policy' => 'Customer must cancel before the trial period ends. First billing charge applies if not cancelled in time.',
    ];

    public static function published(): array
    {
        $values = Setting::where('encrypted', false)
            ->whereIn('key', [...self::PUBLIC_KEYS, 'default_bookings_slot_lock_time'])
            ->pluck('value', 'key')->all();

        return self::fromValues($values);
    }

    public static function fromValues(array $values): array
    {
        // The legacy slot-lock key controlled reservations before the dashboard exposed this setting.
        $minutes = (int) ($values['default_bookings_slot_lock_time'] ?? $values['booking_hold_minutes'] ?? 10);
        $timeout = (int) ($values['deposit_payment_timeout_minutes'] ?? 10);
        $policy = [
            'booking_hold_minutes' => $minutes > 0 ? $minutes : 10,
            'deposit_payment_timeout_minutes' => $timeout === 0 ? 10 : $timeout,
            'cancellation_hours' => max(0, (int) ($values['cancellation_hours'] ?? 48)),
        ];
        foreach (self::ORIGINAL_NOTICES as $key => $original) {
            $notice = trim($values[$key] ?? '');
            $policy[$key] = $notice === $original ? '' : $notice;
        }
        return $policy;
    }
}
