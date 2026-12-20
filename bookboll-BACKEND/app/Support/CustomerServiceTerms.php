<?php

namespace App\Support;

use App\Models\{Booking, GameJoinRequest, HostedGame, MembershipCollection, ProviderMember, Venue};
use App\Services\{CustomerBookingCancellation, EventJoinPaymentService};
use Carbon\CarbonImmutable;

final class CustomerServiceTerms
{
    private static function deadline(string $instant, string $zone): string
    {
        return CarbonImmutable::parse($instant)->setTimezone($zone)->format('j M Y, H:i').' ('.$zone.')';
    }

    public static function booking(Booking $booking, bool $payingOnline = false): ?string
    {
        $timing = CustomerBookingCancellation::timing($booking);
        $deposit = $booking->payment_method === 'deposit_remaining_on_arrival' || ($booking->relationLoaded('payments') && $booking->hasPaidDeposit());
        if (!$timing['cutoff']) {
            if ($deposit) return 'Your deposit is non-refundable if you cancel.';
            return $booking->payment_method === 'online_payment' ? 'Contact Bookboll to verify your original refund terms.' : null;
        }
        $deadline = self::deadline($timing['cutoff'], $timing['timezone']);
        if (!$payingOnline && !$deposit && $booking->payment_method === 'cash_on_arrival') {
            return 'For any payment made directly at the venue, contact the venue about repayment.';
        }
        return (!empty($timing['preview_fallback']) ? 'Preview · 48-hour rule added later. ' : '')
            .($deposit ? 'Your deposit is non-refundable if you cancel. ' : '')
            .'Cancel by '.$deadline.' for a refund of eligible online '.($deposit ? 'balance payments.' : 'payments.')
            .' No refund after that.';
    }

    // Reuse the exact slots that will create bookings, including multi-day orders.
    public static function checkout(Venue $venue, array $slots, string $method): array
    {
        $rules = ServiceRuleOverrides::venue($venue);
        $zone = $venue->timezone_override ?: config('app.timezone');
        $deadlines = [];
        if ($method === 'online_payment') {
            foreach ($slots as $slot) {
                $date = BookingDate::iso($slot['date']);
                $timing = CustomerBookingCancellation::slotTiming($date, $slot['start_time'], $rules['cancellation_hours'], $zone);
                if (!$timing['cutoff']) continue;
                $deadlines[] = [
                    'slot' => CarbonImmutable::parse($date.' '.$slot['start_time'], $zone)->format('j M Y, H:i'),
                    'deadline' => self::deadline($timing['cutoff'], $zone),
                    'eligible' => $timing['early'],
                ];
            }
        }
        return [
            'rules' => array_intersect_key($rules, array_flip([
                'booking_hold_minutes', 'deposit_payment_timeout_minutes', 'cancellation_hours', 'noshow_policy',
            ])),
            'deadlines' => $deadlines,
        ];
    }

    public static function eventMode(GameJoinRequest $request): ?string
    {
        return $request->payment?->type === 'deposit' ? 'deposit' :
            ($request->payment?->financial_context['event_payment_mode'] ?? $request->payment_snapshot['paymentMode'] ?? $request->game?->payment_mode);
    }

    public static function event(HostedGame $game, ?string $mode, ?GameJoinRequest $request = null): ?string
    {
        if (!EventJoinPaymentService::uses($game)) return null;
        if ($mode === 'deposit') return 'If you leave, your deposit is non-refundable.';
        if ($mode !== 'full_online' || !$game->game_date || !$game->start_time) return null;
        $service = app(EventJoinPaymentService::class);
        $deadline = self::deadline($service->creditDeadline($game, $request)->toIso8601String(), $service->startsAt($game, $request)->timezoneName);
        return 'Leave by '.$deadline.' for a full refund. No refund for leaving later or missing the event.';
    }

    public static function membership(?ProviderMember $member, ?MembershipCollection $order = null): string
    {
        if ($member?->automatic_contract_id && $order?->id !== $member->automatic_contract_id) {
            $order = MembershipCollection::find($member->automatic_contract_id);
        }
        $terms = ($member?->package_terms ?? []) + ($member?->access_terms ?? [])
            + ($order?->terms['sale_quote'] ?? []) + ($order?->terms ?? []);
        $rule = match (true) {
            $order?->status === 'trial' || ($order?->billing_state['status'] ?? null) === 'trialing'
                => 'Cancel before the trial ends to avoid a charge. Access ends immediately.',
            ($terms['payment_option'] ?? null) === 'upfront' => 'One payment covers the full term. No automatic renewal.',
            ($terms['package_cancel'] ?? null) === 'term_end' => 'All agreed instalments remain due through the end of the term.',
            ($terms['payment_option'] ?? null) === 'monthly' => 'Cancel before the next instalment. Access ends after the paid month or at the end of the term, whichever comes first.',
            !empty($terms['commitment_ends_on']) => 'Your minimum term ends on '.$terms['commitment_ends_on'].'. Cancellation takes effect after the minimum term.',
            isset($terms['access_type']) && ($terms['cancel_mode'] ?? '') === 'period_end' => 'This pass does not renew.',
            ($terms['cancel_mode'] ?? null) === 'period_end' => 'Cancellation takes effect at the end of the paid period.',
            ($terms['cancel_mode'] ?? null) === 'immediate' => 'Cancellation ends access immediately.',
            default => '',
        };
        return trim($rule.' Membership refunds are handled separately by Bookboll.');
    }
}
