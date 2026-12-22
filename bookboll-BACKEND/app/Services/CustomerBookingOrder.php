<?php

namespace App\Services;

use App\Models\{Booking, Business, CustomerDocument, Invoice, Payment};
use App\Support\{BookingPurpose, BusinessMembershipSync, CheckoutReference, CustomerServiceTerms, Money};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** A booker's receipt. Never expose staff history, wallet entries or other customers. */
final class CustomerBookingOrder
{
    public static function owned(int $customerId, mixed $brandOwner): Builder
    {
        if ($brandOwner === null) {
            return CheckoutReference::owned($customerId);
        }
        abort_unless(is_string($brandOwner) || is_int($brandOwner), 404);
        $ownerId = Str::isUuid((string) $brandOwner)
            ? DB::table('users')->where('uuid', $brandOwner)->value('id')
            : filter_var($brandOwner, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_unless($ownerId, 404);
        $businessId = BusinessMembershipSync::businessIdForOwner($ownerId);
        abort_unless($businessId && DB::table('businesses')->where('id', $businessId)
            ->where('status', Business::STATUS_ACTIVE)->exists(), 404);

        return CheckoutReference::owned($customerId, $businessId);
    }

    /** Group visits only after the caller combines all their roles, before paging. */
    public function activity(int $customerId, mixed $brandOwner): array
    {
        $owned = self::owned($customerId, $brandOwner)->whereNull('program_id');
        BookingPurpose::scopeSales($owned);
        $bookings = $owned->with([
            'venue:id,name,timezone_override,address,latitude,longitude,phone',
            'listing:id,name',
            'payments:id,booking_id,type,status,method,currency,amount',
        ])->orderBy('date')->orderBy('start_time')->orderBy('id')->get();

        // Match a saved invoice or receipt by its source and current owner, never its display code.
        $docs = [];
        if ($brandOwner === null && $bookings->isNotEmpty()) {
            $sources = [
                'invoice' => Invoice::whereIn('booking_id', $bookings->modelKeys())
                    ->where('user_id', $customerId)->whereNull('payment_id')->pluck('booking_id', 'id'),
                'payment' => $bookings->pluck('payments')->flatten()->pluck('booking_id', 'id'),
            ];
            foreach ($sources as $kind => $ids) {
                if ($ids->isEmpty()) continue;
                $saved = CustomerDocument::where('customer_id', $customerId)->where('kind', $kind)
                    ->whereIn('source_id', $ids->keys())->latest('id')->get();
                foreach ($saved as $doc) {
                    $docs[$ids[$doc->source_id]][] = [
                        'kind' => $kind, 'reference' => $doc->reference, 'url' => $doc->link(),
                    ];
                }
            }
        }

        return ['bookings' => $bookings->map(function (Booking $booking) use ($docs) {
            $unit = $this->unit($booking);
            return $unit + [
                'checkout_reference' => $booking->checkout_reference,
                'address' => $booking->venue?->address,
                'phone' => $booking->venue?->phone,
                'map_url' => $booking->venue?->google_maps_url,
                'customer_cancellation' => !empty($booking->creation_context['customer_cancellation']),
                'cancellation_terms' => CustomerServiceTerms::booking($booking),
                'documents' => $docs[$booking->id] ?? [],
            ];
        })];
    }

    public function receipt(int $customerId, int $bookingId, mixed $brandOwner): array
    {
        $owned = self::owned($customerId, $brandOwner)->whereNull('program_id');
        BookingPurpose::scopeSales($owned);
        [$reference, $bookings] = CheckoutReference::resolve($owned, $bookingId);
        $bookings->load([
            'venue:id,name,timezone_override',
            'listing:id,name',
            'payments:booking_id,type,status,method,currency,amount',
        ]);
        $units = $bookings->sortBy([['date'], ['start_time'], ['end_time'], ['id']])
            ->map($this->unit(...))->values();
        abort_if($units->pluck('currency')->unique()->count() > 1, 409, 'Check each booking in your account.');
        $states = $units->pluck('customer_status')->unique();

        return [
            'checkout_reference' => $reference,
            'booking_ids' => $units->pluck('id'),
            'bookings' => $units,
            'status' => $states->count() === 1 && in_array($states->first(), ['confirmed', 'pending', 'cancelled'], true)
                ? $states->first() : 'changed',
        ];
    }

    private function unit(Booking $booking): array
    {
        $paid = $booking->payments->where('status', \PaymentStatus::PAID);
        $currency = $booking->currency ?: $booking->commission_currency;
        $currencies = $paid->pluck('currency')->push($currency)->filter()->unique();
        abort_if($currencies->count() > 1, 409, 'Check each payment in your account.');
        $currency = $currencies->first();
        $due = Money::toMinor($booking->due_amount, $currency);
        $minor = fn (Payment $payment) => Money::toMinor($payment->amount, $currency);
        $received = $paid->sum($minor);
        // Some old orders have a settled booking flag and no receipts.
        if ($booking->payments->isEmpty() && ! $booking->refunded_at && ! $booking->refunded_amount
            && $booking->status !== \BookingStatus::CANCELLED && ! $booking->is_free) {
            $received = max(0, Money::toMinor($booking->total_price ?? 0, $currency) - $due);
        }
        $cancelled = $booking->cancelled_at || $booking->payment_status === \BookingPaymentStatus::CANCELLED;

        return $booking->only([
            'id', 'booking_id', 'listing_id', 'venue_id', 'date', 'start_time', 'end_time', 'players',
            'total_price', 'payment_method', 'payment_status', 'refunded_at', 'refunded_amount',
        ]) + [
            'game_size' => $booking->creation_context['game_size'] ?? null,
            'listing' => $booking->listing?->only(['id', 'name']),
            'venue' => $booking->venue?->only(['id', 'name']),
            'timezone' => $booking->financial_context['service_terms']['timezone']
                ?? $booking->creation_context['refundable_window']['timezone']
                ?? $booking->venue?->timezone_override ?? config('app.timezone'),
            'status' => $cancelled ? \BookingStatus::CANCELLED : $booking->status,
            'customer_status' => $cancelled ? \BookingStatus::CANCELLED : $booking->customer_status,
            'currency' => $currency,
            'due_amount' => $cancelled ? 0 : Money::toMajor($due, $currency),
            'paid_amount' => Money::toMajor($received, $currency),
            'session_pricing' => $booking->payment_breakdown['session_pricing'] ?? null,
            'booking_credit' => Money::toMajor($paid->where('method', 'account_credit')->sum($minor), $currency),
            'payments' => $booking->payments->map(fn (Payment $payment) =>
                $payment->only(['type', 'status', 'method', 'currency', 'amount'])),
        ];
    }
}
