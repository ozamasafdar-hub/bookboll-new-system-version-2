<?php

namespace App\Console\Commands;

use App\Models\Booking;
use App\Support\BookingPaymentSync;
use BookingPaymentStatus;
use BookingStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Confirm bookings whose money already landed but which were left pending.
 *
 * autoConfirmBookingIfPaid() bailed whenever the amount paid was below the
 * booking total — which is ALWAYS true of a deposit. So every deposit booking
 * stayed "Pending" while its payment read "Deposit paid", and the provider had
 * no way to tell a secured slot from an unpaid one. The rule is fixed for new
 * payments; this repairs the rows already in that state.
 *
 * Reports by default. Deliberately sends NO email: these are historical
 * bookings, and a wave of "Your booking has been confirmed!" messages weeks
 * after the fact would confuse customers more than the wrong status did.
 */
class ConfirmPaidBookings extends Command
{
    protected $signature = 'bookings:confirm-paid
        {--booking=* : Only these booking ids}
        {--limit=0 : Most bookings to repair in one run (0 = all)}
        {--apply : Actually write; without it the command only reports}';

    protected $description = 'Confirm pending bookings whose deposit or full payment has already been collected';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $limit = max(0, (int) $this->option('limit'));
        $ids   = array_values(array_filter(array_map('intval', (array) $this->option('booking'))));

        $this->line($apply ? '<fg=yellow>APPLY MODE</>' : '<fg=green>Report only</> — add --apply to write.');

        $candidates = Booking::query()
            ->where('status', BookingStatus::PENDING)
            // A deliberate state, not an oversight: never touch these.
            ->whereNotIn('payment_status', [BookingPaymentStatus::CANCELLED, BookingPaymentStatus::PAYMENT_SKIPPED])
            ->whereNull('refunded_at')
            ->when($ids, fn ($q) => $q->whereIn('id', $ids))
            ->when($limit, fn ($q) => $q->limit($limit))
            ->orderBy('id')
            ->get();

        $rows = [];
        $fixable = [];

        foreach ($candidates as $booking) {
            $collected = BookingPaymentSync::collected($booking);
            $total     = (float) $booking->total_price;

            // The same two tests the live rule now applies.
            $fullyPaid = $total > 0 && $collected >= $total;
            $deposit   = $collected > 0 && $collected < $total && $booking->hasPaidDeposit();

            if (! $fullyPaid && ! $deposit) {
                continue;
            }

            $fixable[] = [$booking, $fullyPaid];
            $rows[] = [
                $booking->booking_id ?: $booking->id,
                $booking->payment_status,
                number_format($collected, 2) . ' / ' . number_format($total, 2),
                $fullyPaid ? 'fully paid' : 'deposit paid',
                $fullyPaid ? BookingPaymentStatus::FULLY_PAID : BookingPaymentStatus::DEPOSIT_PAID,
            ];
        }

        if ($rows) {
            $this->table(['Booking', 'Payment status', 'Collected / total', 'Why', 'Will become'], array_slice($rows, 0, 40));
            if (count($rows) > 40) {
                $this->line('… and ' . (count($rows) - 40) . ' more.');
            }
        }

        $this->info(sprintf('%d of %d pending booking(s) have money behind them.', count($fixable), $candidates->count()));

        if (! $fixable) {
            return self::SUCCESS;
        }

        if (! $apply) {
            $this->line('Re-run with <options=bold>--apply</> to confirm them. No email is sent either way.');

            return self::SUCCESS;
        }

        $done = 0;
        foreach ($fixable as [$booking, $fullyPaid]) {
            DB::transaction(function () use ($booking, $fullyPaid, &$done) {
                $booking->payment_status        = $fullyPaid ? BookingPaymentStatus::FULLY_PAID : BookingPaymentStatus::DEPOSIT_PAID;
                $booking->full_payment_received = $fullyPaid;
                $booking->status                = BookingStatus::CONFIRMED;
                $booking->save();

                $booking->history()->create([
                    'user_id'     => $booking->user_id,
                    'action'      => 'booking_confirmed',
                    'description' => $fullyPaid
                        ? 'Booking confirmed by backfill: payment had already been collected in full.'
                        : 'Booking confirmed by backfill: deposit had already been paid. Remaining balance is due on arrival.',
                ]);

                $done++;
            });
        }

        $this->info("Confirmed {$done} booking(s). No customer email was sent.");

        return self::SUCCESS;
    }
}
