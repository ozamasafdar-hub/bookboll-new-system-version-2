<?php

namespace App\Support;

use App\Models\ClassProgram;
use App\Models\ProviderMemberPlan;
use Carbon\CarbonImmutable;

final class MembershipBillingQuote
{
    public static function for(ClassProgram $program, ?ProviderMemberPlan $plan, bool $startTrial): array
    {
        $terms = $program->listing_details ?? [];
        $interval = $plan?->interval ?: ($program->billing_interval ?: 'once');
        $recurring = in_array($interval, ['weekly', 'monthly', 'yearly'], true);
        $automatic = $recurring && ($terms['billing_mode'] ?? '') === 'automatic';
        $promotion = $plan ? 'none' : ($terms['promotion'] ?? 'none');
        $currency = strtoupper($plan?->currency ?: $program->currency);
        $regular = Money::toMinor($plan?->amount ?? $program->monthly_price, $currency);
        $first = $promotion === 'offer' ? Money::toMinor($terms['offer_price'] ?? 0, $currency) : $regular;
        abort_unless($regular > 0 && $first > 0 && $first <= $regular, 422, 'Set a valid membership price before starting checkout.');
        $zone = $program->venue?->timezone_override ?: config('app.timezone');
        $today = CarbonImmutable::today($zone);
        $trialPolicy = $terms['trial_policy'] ?? 'expires';
        $trialEnd = null;
        if ($startTrial) {
            abort_unless($promotion === 'trial', 422, 'This plan has no free trial.');
            $trialEnd = !empty($terms['trial_months']) ? $today->addMonthsNoOverflow((int) $terms['trial_months']) : $today->addDays((int) ($terms['trial_days'] ?? 0));
            abort_unless($trialEnd->greaterThan($today), 422, 'The trial needs an end date.');
            abort_if($trialPolicy === 'auto_charge' && !$automatic, 422, 'Automatic trial conversion requires recurring billing.');
        }
        $firstPaid = $trialEnd ?? $today;
        $commitment = $automatic ? (int) ($terms['commitment_months'] ?? 0) : 0;
        $cycles = $automatic && $promotion === 'offer' ? (int) ($terms['offer_cycles'] ?? 1) : null;
        abort_if($commitment > 0 && $interval !== 'monthly', 422, 'A minimum term in months needs a monthly plan.');
        abort_if($automatic && (!empty($terms['duration_unit']) || !empty($terms['session_count']) || ($terms['pause_mode'] ?? 'disabled') === 'allowed'), 422,
            'Automatic renewals require rolling access without a session cap or pauses.');
        abort_if($cycles !== null && ($cycles < 1 || ($interval === 'weekly' && $cycles > 1)), 422, 'Choose a supported introductory offer duration.');
        $discounted = min($cycles ?? 0, $commitment);
        $quote = [
            'program' => $program->uuid, 'plan_id' => $plan?->id, 'automatic' => $automatic, 'interval' => $interval,
            'currency' => $currency, 'timezone' => $zone, 'regular_amount' => Money::toMajor($regular, $currency), 'first_amount' => Money::toMajor($first, $currency),
            'offer_cycles' => $cycles, 'trial_policy' => $trialPolicy, 'start_trial' => $startTrial,
            'trial_months' => $startTrial && !empty($terms['trial_months']) ? (int) $terms['trial_months'] : null,
            'trial_days' => $trialEnd ? (int) $today->diffInDays($trialEnd) : 0, 'trial_end' => $trialEnd?->toDateString(),
            'amount_due_today' => $startTrial ? 0 : Money::toMajor($first, $currency),
            'first_charge_on' => $startTrial && $trialPolicy === 'expires' ? null : $firstPaid->toDateString(),
            'commitment_months' => $commitment, 'commitment_ends_on' => $commitment ? $firstPaid->addMonthsNoOverflow($commitment)->toDateString() : null,
            'minimum_total' => $commitment ? Money::toMajor($discounted * $first + ($commitment - $discounted) * $regular, $currency) : null,
            'cancel_mode' => $automatic ? 'period_end' : ($terms['cancel_mode'] ?? 'immediate'), 'pause_mode' => $automatic ? 'disabled' : ($terms['pause_mode'] ?? 'disabled'),
            'duration_unit' => $terms['duration_unit'] ?? null, 'duration_count' => $terms['duration_count'] ?? null,
            'session_count' => $terms['session_count'] ?? null,
        ];
        $quote['fingerprint'] = hash('sha256', json_encode(['v1', $zone, $quote], JSON_THROW_ON_ERROR));
        return $quote;
    }

    public static function verify(array $quote, ?string $fingerprint, bool $accepted): void
    {
        abort_unless($accepted && $fingerprint && hash_equals($quote['fingerprint'], $fingerprint), 409, 'Review and accept the current membership terms before checkout.');
    }
}
