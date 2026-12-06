<?php

namespace App\Support;

use App\Models\Booking;
use App\Models\Business;
use App\Models\Venue;

/** Capture server-owned facts at booking creation; never rebuild old snapshots on read. */
final class PaymentFinancialContext
{
    public static function forSubscription(\App\Models\ClassSubscription $subscription): array
    {
        $program = $subscription->program;
        if (!$program) return [];
        // A renewal snapshots the contracting business, never a rate looked up
        // for display. The recorded allocation amount is already authoritative.
        $venue = $program->venue;
        $ownerId = $program->mapped_owner_user_id ?: (is_numeric($program->owner_user_id) ? $program->owner_user_id : null);
        $business = $venue?->business_id ? Business::find($venue->business_id)
            : ($ownerId ? Business::forOwnerId($ownerId) : null);
        return [
            'version' => 1, 'operator' => $venue?->operator_type ?: ($business ? 'provider' : 'unknown'),
            'business_id' => $business?->id, 'business_name' => $business?->name,
            'provider_recipient' => PaymentRecipient::forBusiness($business),
            'channel' => 'unknown', 'fee_rate' => null,
            'country_id' => $subscription->country_id, 'city_id' => $venue?->city_id,
            'venue_id' => $venue?->id, 'program_id' => $program->id,
            'recorded_at' => now()->toIso8601String(),
        ];
    }

    public static function forNewBooking(Booking $booking): array
    {
        $venue = $booking->relationLoaded('venue') ? $booking->getRelation('venue') : Venue::find($booking->venue_id);
        $business = $venue?->business_id ? Business::find($venue->business_id)
            : ($venue?->owner_user_id ? Business::forOwnerId($venue->owner_user_id) : null);
        $operator = $venue?->operator_type;
        // A business assignment is authoritative even before an owner is assigned.
        if (!$operator && ($business || $venue?->business_id)) $operator = 'provider';
        if (!in_array($operator, ['bookboll', 'provider'], true)) {
            $operator = $venue ? ($venue->owner_user_id ? 'provider' : 'bookboll') : 'unknown';
        }
        $context = [
            'version' => 1, 'operator' => $operator,
            'business_id' => $business?->id ?? $venue?->business_id,
            'business_name' => $business?->name,
            'provider_recipient' => $operator === 'provider' ? PaymentRecipient::forBusiness($business) : null,
            'channel' => PaymentReportRules::channel($booking->getAttributes()),
            'fee_rate' => PaymentReportRules::channel($booking->getAttributes()) === 'admin' ? 0 : $booking->commission_effective_pct,
            'fee_type' => $booking->commission_fee_type,
            'fee_source' => $booking->commission_rate_source,
            'fee_minor' => $booking->commission_fee_minor,
            'net_fee_minor' => $booking->commission_fee_minor === null ? null : max(0,
                (int) $booking->commission_fee_minor - Money::toMinor((float) ($booking->loyalty_discount ?? 0) + (float) ($booking->platform_promo_discount ?? 0), $booking->commission_currency)),
            'total_minor' => $booking->commission_currency ? Money::toMinor($booking->total_price, $booking->commission_currency) : null,
            'currency' => $booking->commission_currency,
            'payment_method' => $booking->payment_method,
            'merchant_share_minor' => $booking->merchant_share_minor,
            'country_id' => $venue?->country_id, 'city_id' => $venue?->city_id,
            'venue_id' => $booking->venue_id,
            'recorded_at' => now()->toIso8601String(),
        ];
        if ($booking->payment_method === 'deposit_remaining_on_arrival' && $booking->commission_fee_minor !== null) {
            $deposit = Money::toMinor($booking->payment_breakdown['deposit_amount'] ?? 0, $booking->commission_currency);
            if ($deposit > $context['net_fee_minor']) $context['deposit_minor'] = $deposit;
        }
        if (\App\Services\BusinessWalletLedger::enabled() && config('business_wallet.processing_fees', true)) {
            $context['processing_fee_policy'] = \App\Services\StripeProcessingFees::POLICY;
        }
        if (\App\Services\BusinessWalletLedger::enabled() && $operator === 'provider' && $context['business_id']
            && $booking->origin !== 'class_program') {
            $context['wallet_version'] = config('business_wallet.settlement_currency', true) ? 2 : 1;
            $context['wallet_started_at'] = now()->toIso8601String();
            if ($context['channel'] === 'admin' && AccessScope::isProviderScoped(auth()->user()) && !BusinessSupport::session()) {
                $listing = $booking->listing ?? (new \App\Models\Listing())->setRelation('venue', $venue);
                $rate = CommissionPolicy::resolve($listing, 'offline', $business);
                $expected = request()->validate(['expected_offline_fee_rate'=>'sometimes|numeric|between:0,100|decimal:0,2']);
                abort_if(isset($expected['expected_offline_fee_rate']) && (float)$expected['expected_offline_fee_rate'] !== $rate['rate'],409,'The offline booking fee changed. Refresh the booking form and review the fee.');
                // Validate every creation path, including recurring bookings and imports.
                if ($rate['rate'] > 0 && !request()->boolean('offline_fee_accepted')) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['offline_fee_accepted' =>
                        'Accept the offline booking fee before adding this booking. The fee is not reversed after cancellation or price changes. Use the schedule editor to block hours without a booking fee.']);
                }
                $currency = $booking->currency ?: Booking::currencyForVenue($booking->venue_id);
                $context['offline_fee_assessed'] = true;
                $context['offline_fee_rate'] = $rate['rate'];
                $context['offline_fee_source'] = $rate['source'];
                $context['offline_fee_minor'] = Money::split(Money::toMinor($booking->total_price, $currency), $rate['rate'])['fee'];
                $context['offline_fee_basis_minor'] = Money::toMinor($booking->total_price, $currency);
                $context['offline_fee_accepted_at'] = now()->toIso8601String();
                $context['offline_fee_accepted_by'] = auth()->id();
            }
        }
        self::assertDepositWallet($context);
        return $context;
    }

    /** A provider's deposit share requires a settlement wallet and a verifiable Stripe charge. */
    public static function assertDepositWallet(array $context): void
    {
        if (($context['operator'] ?? '') === 'bookboll' || !isset($context['deposit_minor'])) return;
        abort_unless(($context['wallet_version'] ?? null) === 2 && !empty($context['business_id'])
            && ($context['processing_fee_policy'] ?? null) === \App\Services\StripeProcessingFees::POLICY,
            422, 'Enable the provider settlement wallet before collecting a shared online deposit.');
    }
}
