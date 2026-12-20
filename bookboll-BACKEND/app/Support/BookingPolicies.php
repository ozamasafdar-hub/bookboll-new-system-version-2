<?php

namespace App\Support;

use App\Models\Setting;
use App\Services\EventJoinPaymentService;
use Illuminate\Http\Request;

final class BookingPolicies
{
    public const PUBLIC_KEYS = [
        'booking_hold_minutes', 'deposit_payment_timeout_minutes', 'cancellation_hours',
        'noshow_policy', 'trial_cancel_policy', 'membership_checkout_notice',
        'event_hold_minutes', 'event_join_notice',
    ];
    public const GRACE = 'payment_timeout_grace_minutes';
    public const LEGACY_HOLD = 'default_bookings_slot_lock_time';

    public static function canManage(Request $request): bool
    {
        $user = $request->user();
        return $user && !$request->attributes->get('business_support_actor')
            && in_array(RoleGrantGuard::primaryTeamRole($user), ['super_admin', 'admin'], true)
            && AccessScope::isGlobal($user) && $user->hasCapability(Capabilities::PLATFORM_ADMIN);
    }

    public static function isRule(string $key): bool
    {
        return in_array(strtolower(trim($key)), [...self::PUBLIC_KEYS, self::GRACE, self::LEGACY_HOLD], true);
    }

    // Older installations may still have the original example notices in the settings table.
    public const ORIGINAL_NOTICES = [
        'noshow_policy' => 'Customer forfeits deposit. Provider receives nothing. Provider may ban the customer from the dashboard.',
        'trial_cancel_policy' => 'Customer must cancel before the trial period ends. First billing charge applies if not cancelled in time.',
    ];

    public static function published(): array
    {
        return self::fromValues(self::values());
    }

    public static function forStaff(): array
    {
        $values = self::values();
        return self::fromValues($values) + [self::GRACE => max(0, (int) ($values[self::GRACE] ?? 0))];
    }

    private static function values(): array
    {
        return Setting::where('encrypted', false)
            ->whereIn('key', [...self::PUBLIC_KEYS, self::LEGACY_HOLD, self::GRACE])
            ->pluck('value', 'key')->all();
    }

    public static function fromValues(array $values): array
    {
        // The legacy slot-lock key controlled reservations before the dashboard exposed this setting.
        $minutes = (int) ($values[self::LEGACY_HOLD] ?? $values['booking_hold_minutes'] ?? 10);
        $timeout = (int) ($values['deposit_payment_timeout_minutes'] ?? 10);
        $eventMinutes = (int) ($values['event_hold_minutes'] ?? 20);
        $policy = [
            'event_hold_minutes' => $eventMinutes > 0 ? $eventMinutes : 20,
            'event_credit_hours' => EventJoinPaymentService::CREDIT_HOURS,
            'membership_checkout_notice' => trim($values['membership_checkout_notice'] ?? ''),
            'event_join_notice' => trim($values['event_join_notice'] ?? ''),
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
