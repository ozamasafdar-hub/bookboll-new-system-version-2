<?php

namespace App\Support;

/** Frozen per-spot terms. Host credit is a liability, never platform revenue. */
final class EventPaymentPolicy
{
    public const VERSION = 2;

    public static function quote(string $mode, float|int|string $price, string $currency, float|int|string $basePrice = 0, bool $allowFree = false, float|int|string|null $deposit = null, float $rate = 10): array
    {
        if (!in_array($mode, ['full_online', 'deposit'], true)) {
            throw new \RuntimeException('Choose how guests pay for their spot.');
        }
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new \RuntimeException('The event needs a valid currency before taking payment.');
        }
        $spot = Money::toMinor($price, $currency);
        $minimum = (int) ceil(max(0, Money::toMinor($basePrice, $currency)) / 10);
        if ($spot < $minimum) {
            throw new \RuntimeException('The minimum spot price is '.$currency.' '.number_format(Money::toMajor($minimum, $currency), Money::exponent($currency)).'.');
        }
        if ($spot <= 0 && !$allowFree) throw new \RuntimeException('Enter a price greater than zero for each spot.');
        if (!is_finite($rate) || $rate < 0 || $rate > 100) throw new \RuntimeException('The event fee needs a valid percentage.');
        $split = Money::split($spot, $rate);
        $online = $mode === 'full_online' ? $spot : ($deposit === null ? $split['fee'] : Money::toMinor($deposit, $currency));
        if ($online < $split['fee'] || $online > $spot) {
            throw new \RuntimeException('The deposit must cover Bookboll’s fee and cannot exceed the spot price.');
        }
        if ($spot > 0 && ($online <= 0 || StripeMinimumCharge::isBelowFloor(Money::toMajor($online, $currency), $currency))) {
            throw new \RuntimeException('Increase the spot price so the online payment is at least '.$currency.' '.number_format(StripeMinimumCharge::floorFor($currency) ?? 0.01, Money::exponent($currency)).'.');
        }
        return [
            'policyVersion' => 'event_join_v2', 'paymentMode' => $mode, 'currency' => $currency,
            'eventFeeRate' => $rate, 'spotPrice' => Money::toMajor($spot, $currency),
            'onlineDue' => Money::toMajor($online, $currency),
            'arrivalDue' => Money::toMajor($spot - $online, $currency),
            'platformFee' => Money::toMajor($split['fee'], $currency),
            'hostCredit' => Money::toMajor($online - $split['fee'], $currency),
            'minimumSpotPrice' => Money::toMajor($minimum, $currency),
            'spot_minor' => $spot, 'online_minor' => $online, 'platform_fee_minor' => $split['fee'],
            'host_credit_minor' => $online - $split['fee'],
            'arrival_due_minor' => $spot - $online, 'processing_fee_payer' => 'bookboll',
            'joiner_cancellation_refundable' => false, 'host_cancellation_refundable' => true,
            'host_credit_release' => 'after_event', 'host_credit_withdrawable' => false,
        ];
    }
}
