<?php

namespace App\Support;

use App\Models\Booking;
use BookingPaymentMethod;
use BookingPaymentStatus;
use BookingStatus;
use PaymentStatus;

/**
 * How far a booking is from being paid — the one answer the calendar line,
 * the booking lists and the booking popup all colour themselves by.
 *
 * Decided here, on the server, rather than in each app: the mobile calendar
 * used to paint its line from `status`, so a booking whose deposit had come
 * in showed the "confirmed" blue while most of its money was still owed, and
 * the web dashboard worked it out a third way. Now every screen receives the
 * same `payment_state` and paints whatever it says. Changing the rule, or a
 * colour in config/payment_states.php, changes every screen at once, with no
 * app release.
 *
 * Money is read from the loaded `payments` relation when there is one, so a
 * list of bookings costs no extra queries; load it before calling this.
 */
final class BookingPaymentState
{
    public const CANCELLED = 'cancelled';

    public const NOT_REQUIRED = 'not_required';

    public const UNPAID = 'unpaid';

    public const DEPOSIT_PAID = 'deposit_paid';

    public const PAID = 'paid';

    /** Receipt rows that are the customer's own money, never the commission split. */
    private const CUSTOMER_TYPES = ['full', 'deposit', 'remaining'];

    /**
     * @return array{key: string, label: string, tone: string, color: string, due_amount: float, currency: ?string}
     */
    public static function for(Booking $booking): array
    {
        $key = self::keyFor($booking);
        $look = config("payment_states.states.{$key}", []);

        return [
            'key'        => $key,
            'label'      => $look['label'] ?? ucfirst(str_replace('_', ' ', $key)),
            'tone'       => $look['tone'] ?? 'muted',
            'color'      => $look['color'] ?? '#9CA3AF',
            'due_amount' => $key === self::CANCELLED || $key === self::NOT_REQUIRED
                ? 0.0
                : round((float) $booking->due_amount, 2),
            'currency'   => $booking->currency ?: null,
        ];
    }

    public static function keyFor(Booking $booking): string
    {
        if ($booking->status === BookingStatus::CANCELLED
            || $booking->payment_status === BookingPaymentStatus::CANCELLED) {
            return self::CANCELLED;
        }

        // Nothing was ever going to be collected: a free booking, or one whose
        // payment staff chose to skip. Not "paid" — no money changed hands —
        // and not "unpaid", because nobody is waiting for any.
        if ($booking->is_free
            || $booking->payment_status === BookingPaymentStatus::PAYMENT_SKIPPED
            || $booking->payment_method === BookingPaymentMethod::PAYMENT_SKIPPED) {
            return self::NOT_REQUIRED;
        }

        // due_amount already knows about fully_paid, full_payment_received and
        // the deposit breakdown; zero owed is paid, whatever the flags say.
        if ((float) $booking->due_amount <= 0) {
            return self::PAID;
        }

        return self::collected($booking) > 0 || $booking->hasPaidDeposit()
            ? self::DEPOSIT_PAID
            : self::UNPAID;
    }

    /** What the customer has actually paid, from the loaded relation when possible. */
    private static function collected(Booking $booking): float
    {
        $payments = $booking->relationLoaded('payments')
            ? $booking->payments
            : $booking->payments()->get();

        return (float) $payments
            ->whereIn('type', self::CUSTOMER_TYPES)
            ->where('status', PaymentStatus::PAID)
            ->sum('amount');
    }
}
