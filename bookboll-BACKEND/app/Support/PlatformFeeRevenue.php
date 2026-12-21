<?php

namespace App\Support;

use App\Models\User;

/** Earned fees in AUD, before processing costs. Never move funds or use today's exchange rate. */
final class PlatformFeeRevenue
{
    private int $total = 0;
    private int $missing = 0;
    private bool $hasAmount = false;

    public static function allowed(User $actor): bool
    {
        return !BusinessSupport::session()
            && ($actor->hasAnyRole(['super_admin', 'platform_staff'])
                || ($actor->hasRole('admin') && AccessScope::isGlobal($actor)))
            && $actor->hasCapability(Capabilities::VIEW_ANALYTICS)
            && $actor->hasCapability(Capabilities::VIEW_PAYMENTS)
            && $actor->hasCapability(Capabilities::ACCEPT_PAYMENTS);
    }

    /** Read the original fee settlement before the report discards private receipt metadata. */
    public static function settledMinor(array $row, \stdClass $payment): ?int
    {
        $currency = $row['currency'];
        if ($currency === 'AUD') return null;
        $minor = Money::toMinor($row['amount'], $currency);
        if ($minor <= 0) return null;
        $context = $payment->financial_context ?? [];
        if (!empty($context['wallet_charge'])) {
            return self::postedMinor($context['wallet_conversion'] ?? null, $currency, $minor);
        }

        $cost = $payment->processing_cost ?? [];
        if (isset($cost['currency']) && $cost['currency'] !== $currency) return null;
        // A single checkout can apportion rounding cents across bookings. Prefer
        // its exact recorded commission when this row represents the whole fee.
        $fee = $cost['settlement_bookboll_fee_minor'] ?? null;
        $gross = $cost['settlement_payment_minor'] ?? 0;
        $native = $context['net_fee_minor'] ?? $context['platform_fee_minor'] ?? null;
        if ($native === null && in_array($payment->type, ['commission', 'deposit'], true)) {
            $native = Money::toMinor($payment->amount, $currency);
        }
        if (($cost['status'] ?? '') === 'confirmed' && ($cost['settlement_currency'] ?? '') === 'AUD'
            && $gross > 0 && is_int($fee) && $fee >= 0 && $fee <= $gross && (int)$native === $minor
            && $row['category'] !== 'owned_platform_fee' && empty($row['processor_reversal'])) {
            return $fee;
        }

        // Owned-venue splits, credits, legacy receipts and remaining portions
        // use the same per-payment minor-unit ratio as the wallet estimate.
        $rate = $row['wallet_exchange'] ?? null;
        if (($rate['currency'] ?? '') !== 'AUD' || ($rate['numerator'] ?? 0) <= 0
            || ($rate['denominator'] ?? 0) < $minor) return null;
        return (int) round($minor * $rate['numerator'] / $rate['denominator']);
    }

    public static function postedMinor(?array $conversion, string $currency, int $minor): ?int
    {
        if (($conversion['currency'] ?? '') !== 'AUD' || ($conversion['original_currency'] ?? '') !== $currency
            || ($conversion['original_amount_minor'] ?? null) !== $minor || !is_int($conversion['amount_minor'] ?? null)
            || $conversion['amount_minor'] < 0) return null;
        return $conversion['amount_minor'];
    }

    /** Called only for fee allocations selected by the register's scope and date filters. */
    public function add(array $row, ?int $settledMinor): void
    {
        if (!in_array($row['fee_status'], BookbollFeeType::EARNED_STATUSES, true)) return;
        $minor = Money::toMinor($row['amount'], $row['currency']);
        if ($minor <= 0) return;
        $amount = $row['currency'] === 'AUD' ? $minor : $settledMinor;
        if ($amount === null) {
            $this->missing++;
            return;
        }
        $this->hasAmount = true;
        $this->total += $amount;
    }

    public function result(): array
    {
        return [
            'amount_minor' => $this->missing && !$this->hasAmount ? null : $this->total,
            'missing_count' => $this->missing,
        ];
    }
}
