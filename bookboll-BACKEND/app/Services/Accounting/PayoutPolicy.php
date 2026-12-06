<?php

namespace App\Services\Accounting;

use Carbon\CarbonImmutable;
use DomainException;

/** Pure decision function. Caller must lock/recheck cash and reservations at dispatch. */
final class PayoutPolicy
{
    public function reasons(array $request, array $facts, CarbonImmutable $now): array
    {
        $reasons = [];
        if (! in_array($request['kind'] ?? '', ['provider', 'company'], true)) {
            throw new DomainException('Unknown payout owner.');
        }
        foreach (['amount_minor', 'fee_minor'] as $key) {
            if (! is_int($request[$key] ?? null)) {
                throw new DomainException('Payout amounts require integer minor units.');
            }
        }
        $amount = $request['amount_minor'];
        if ($amount <= 0 || $request['fee_minor'] < 0 || $request['fee_minor'] >= $amount) {
            $reasons[] = 'invalid_amount';
        }
        if (($request['currency'] ?? '') !== 'AUD') {
            $reasons[] = 'currency_policy_required';
        }
        if (($facts['suspended'] ?? true)) {
            $reasons[] = 'payouts_suspended';
        }
        if (! ($facts['approved'] ?? false) || ! hash_equals((string) ($facts['approved_fingerprint'] ?? ''), self::fingerprint($request))) {
            $reasons[] = 'approval_required';
        }
        if (($facts['unknown_external_outcome'] ?? true)) {
            $reasons[] = 'external_outcome_unknown';
        }
        foreach (['verified_at' => config('accounting.verification_max_age_seconds'), 'reconciled_at' => config('accounting.reconciliation_max_age_seconds')] as $key => $age) {
            try {
                $at = isset($facts[$key]) ? CarbonImmutable::parse($facts[$key])->utc() : null;
                if (! $at || $at->gt($now) || $at->lt($now->subSeconds($age))) {
                    $reasons[] = $key.'_stale';
                }
            } catch (\Throwable) {
                $reasons[] = $key.'_stale';
            }
        }
        if (($facts['unexplained_difference_minor'] ?? null) !== 0) {
            $reasons[] = 'pool_difference';
        }
        foreach (['owner_capacity_minor', 'cash_capacity_minor'] as $key) {
            if (! is_int($facts[$key] ?? null) || $amount > $facts[$key]) {
                $reasons[] = $key.'_insufficient';
            }
        }
        if ($request['kind'] === 'provider') {
            if ($amount - $request['fee_minor'] < config('accounting.provider_minimum_minor')) {
                $reasons[] = 'below_rollover_minimum';
            }
            if (($request['initiation'] ?? '') !== 'month_end') {
                $reasons[] = 'provider_requires_month_end';
            }
        } elseif (($request['initiation'] ?? '') !== 'manual') {
            $reasons[] = 'company_requires_manual_request';
        }
        $exception = ($facts['limit_exception_fingerprint'] ?? '') === self::fingerprint($request)
            && ! empty($facts['limit_exception_actor']) && ! empty($facts['limit_exception_reason']);
        if (! $exception) {
            if ($request['kind'] === 'provider') {
                $prior = $facts['provider_cycle_debit_minor'] ?? null;
                if (! is_int($prior) || $prior < 0 || $amount > config('accounting.provider_cycle_limit_minor') - $prior) {
                    $reasons[] = 'provider_cycle_limit';
                }
            } elseif ($amount > config('accounting.company_request_limit_minor')) {
                $reasons[] = 'company_request_limit';
            }
            $prior = $facts['pool_rolling_day_debit_minor'] ?? null;
            if (! is_int($prior) || $prior < 0 || $amount > config('accounting.pool_rolling_day_limit_minor') - $prior) {
                $reasons[] = 'pool_rolling_day_limit';
            }
        }

        return array_values(array_unique($reasons));
    }

    public static function fingerprint(array $request): string
    {
        foreach (['id', 'kind', 'owner', 'currency', 'recipient_snapshot', 'quote_id', 'cycle', 'initiation'] as $key) {
            if (! isset($request[$key])) {
                throw new DomainException('Incomplete payout approval snapshot.');
            }
        }

        return hash('sha256', Journal::canonical($request));
    }

    public function closedMonth(CarbonImmutable $now, string $timezone): array
    {
        $end = $now->setTimezone($timezone)->startOfMonth();

        return ['cycle' => $end->subMonth()->format('Y-m'), 'eligible_before' => $end->utc()->toIso8601String()];
    }
}
