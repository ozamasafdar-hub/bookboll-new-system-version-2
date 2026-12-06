<?php

namespace App\Support;

use App\Models\{Booking, Promocode, StripeSession};
use Illuminate\Support\Facades\DB;

/** A checkout consumes one use, even when it contains several booked slots. */
final class BookingPromotionUsage
{
    public static function recordStripeOutcome(string $sessionId, mixed $session): void
    {
        if (($session->status ?? null) !== 'expired' || ($session->payment_status ?? null) !== 'unpaid') return;
        DB::transaction(function () use ($sessionId) {
            $row = StripeSession::where('session_id', $sessionId)->lockForUpdate()->first();
            if (!$row || $row->processed) return;
            $row->update(['settlement' => array_merge($row->settlement ?? [], [
                'checkout_outcome' => 'expired_unpaid', 'checkout_outcome_verified_at' => now()->toIso8601String(),
            ])]);
        });
    }

    /** Called in the cancellation transaction. Unknown external outcomes stay held. */
    public static function releaseCancelledCheckout(Booking $booking): bool
    {
        $reference = $booking->promotion_snapshot['usage_reference'] ?? null;
        if (!$booking->promocode_id || !$reference) return false; // No inferred historic usage grouping.
        $promo = Promocode::whereKey($booking->promocode_id)->lockForUpdate()->first();
        if (!$promo) return false;
        $group = Booking::where('checkout_reference', $reference)->where('promocode_id', $promo->id)->get();
        if ($group->isEmpty() || $group->contains(fn ($b) => $b->status !== 'cancelled'
            || ($b->promotion_snapshot['usage_reference'] ?? null) !== $reference
            || ($b->promotion_snapshot['usage_state'] ?? null) !== 'reserved')) return false;
        $ids = $group->pluck('id');
        if (\App\Models\Payment::whereIn('booking_id', $ids)->where(function ($q) {
            $q->whereNotIn('status', ['pending','unpaid','cancelled'])->orWhereNotNull('payment_intent_id');
        })->exists()) return false;
        $sessions = StripeSession::where(function ($q) use ($ids) {
            $q->whereIn('booking_id', $ids);
            foreach ($ids as $id) $q->orWhereJsonContains('booking_ids', $id);
        })->get();
        if ($sessions->contains(fn ($s) => $s->processed || ($s->settlement['checkout_outcome'] ?? null) !== 'expired_unpaid')) return false;
        $promo->decrementUsage($booking->user_id);
        foreach ($group as $item) $item->update(['promotion_snapshot' => array_merge($item->promotion_snapshot ?? [], [
            'usage_state'=>'released','usage_released_at'=>now()->toIso8601String(),'usage_released_by'=>auth()->id(),
        ])]);
        $booking->history()->create(['user_id'=>auth()->id() ?? $booking->user_id,'action'=>'promocode_usage_released',
            'description'=>(auth()->id() ? '' : 'Automatic expiry: ').'One code use released after every slot in the unpaid checkout was cancelled and external checkout expiry was verified.']);
        return true;
    }
}
