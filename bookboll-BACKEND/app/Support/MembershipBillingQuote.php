<?php

namespace App\Support;

use App\Models\ClassProgram;
use App\Models\ProviderMemberPlan;
use Carbon\CarbonImmutable;

final class MembershipBillingQuote
{
    public static function offerMinor(int $regular, string $currency, array $terms): int
    {
        if (isset($terms['offer_percent'])) {
            // Membership dues and receipts store two major-unit decimals, including dinar currencies.
            $quantum = 10 ** max(0, Money::exponent($currency) - 2);
            return $regular - $quantum * Money::percentOf((int) round($regular / $quantum), (float) $terms['offer_percent']);
        }
        return Money::toMinor($terms['offer_price'] ?? 0, $currency);
    }

    public static function for(ClassProgram $program, ?ProviderMemberPlan $plan, bool $startTrial, ?string $paymentOption = null): array
    {
        $terms = $program->listing_details ?? [];
        $interval = $plan?->interval ?: ($program->billing_interval ?: 'once');
        $listingAccess = PrepaidMembershipAccess::type($terms, $program->billing_interval);
        $fixed = PrepaidMembershipAccess::fixed($terms);
        $dated = DatedMembershipPayments::applies($terms);
        $zone = $program->venue?->timezone_override ?: config('app.timezone');
        $choices = DatedMembershipPayments::choices($terms, $zone);
        if ($fixed) {
            abort_if($plan, 422, 'This membership is sold for its listed dates and price.');
            abort_unless($listingAccess && ($terms['billing_mode'] ?? 'manual') !== 'automatic' && (in_array($terms['promotion'] ?? 'none', ['none','offer'], true) || $dated),
                422, 'This fixed-date membership needs a supported payment schedule.');
        }
        // Named plans have their own price and interval and do not buy the listing's prepaid pass.
        if ($plan && $listingAccess) unset($terms['duration_unit'], $terms['duration_count'], $terms['session_count']);
        $recurring = in_array($interval, ['weekly', 'monthly', 'yearly'], true);
        $automatic = $recurring && ($terms['billing_mode'] ?? '') === 'automatic';
        $promotion = $plan ? 'none' : ($terms['promotion'] ?? 'none');
        $currency = strtoupper($plan?->currency ?: $program->currency);
        $package = [];
        if ($promotion === 'package') {
            $allowed = match ($terms['package_payments'] ?? null) {
                'both' => ['monthly','upfront'], 'monthly' => ['monthly'], 'upfront' => ['upfront'], default => [],
            };
            if ($dated && $paymentOption && !in_array($paymentOption, $choices['available_payment_options'], true)) {
                abort(409, 'This payment option has closed. Review the available payment options for the programme.');
            }
            $paymentOption ??= $choices['available_payment_options'][0] ?? $allowed[0] ?? null;
            abort_unless($paymentOption && in_array($paymentOption, $allowed, true), 422, 'Choose an available package payment option.');
            $months = (int) ($terms['package_months'] ?? ($dated && $paymentOption === 'upfront' ? 1 : 0));
            abort_unless(($months >= 2 || ($dated && $paymentOption === 'upfront')) && $months <= 24 && in_array($terms['package_cancel'] ?? null, ['term_end','period_end'], true), 422, 'Set a valid package term and cancellation policy.');
            $automatic = $paymentOption === 'monthly';
            $interval = $automatic ? 'monthly' : ($dated ? 'term' : 'once');
            $package = ['payment_option' => $paymentOption, 'package_months' => $months, 'package_cancel' => $terms['package_cancel']];
        } else {
            abort_if($paymentOption !== null, 422, 'This membership has no package payment options.');
        }
        $regular = Money::toMinor($plan?->amount ?? $program->monthly_price, $currency);
        if ($package) $regular = Money::toMinor($terms[$automatic ? 'package_monthly_price' : 'package_upfront_price'] ?? 0, $currency);
        $first = $promotion === 'offer' ? self::offerMinor($regular, $currency, $terms) : $regular;
        abort_unless($regular > 0 && $first > 0 && $first <= $regular, 422, 'Set a valid membership price before starting checkout.');
        $today = CarbonImmutable::today($zone);
        if ($package) {
            $package['package_total'] = Money::toMajor($regular * ($automatic ? $months : 1), $currency);
            // Stripe monthly anchors are UTC timestamps. Upfront access uses the venue's calendar.
            $package['package_ends_on'] = $automatic
                ? CarbonImmutable::now('UTC')->addMonthsNoOverflow($months)->timezone($zone)->toDateString()
                : $today->addMonthsNoOverflow($months)->toDateString();
            if ($dated) {
                $package += $choices;
                $package['package_ends_on'] = CarbonImmutable::parse($terms['term_ends_on'], $zone)->addDay()->toDateString();
                if ($automatic) $package['installment_dates'] = $choices['monthly_available'] ? DatedMembershipPayments::installmentDates(now()->timestamp, $months, $zone) : [];
            }
        }
        $trialPolicy = $terms['trial_policy'] ?? 'expires';
        $trialEnd = null;
        $trial = [];
        if ($startTrial) {
            abort_unless($promotion === 'trial', 422, 'This plan has no free trial.');
            abort_unless(in_array($trialPolicy, ['expires','auto_charge'], true), 422, 'Choose what happens when the trial ends.');
            $trialEnd = !empty($terms['trial_months']) ? $today->addMonthsNoOverflow((int) $terms['trial_months']) : $today->addDays((int) ($terms['trial_days'] ?? 0));
            abort_unless($trialEnd->greaterThan($today), 422, 'The trial needs an end date.');
            abort_if($trialPolicy === 'auto_charge' && !$automatic, 422, 'Automatic trial conversion requires recurring billing.');
            // Stripe accepts an explicit Checkout trial cutoff only when it is at least 48 hours away.
            // A short card trial uses whole 24-hour periods from confirmation instead.
            $relative = $trialPolicy === 'auto_charge' && $trialEnd->timestamp <= now()->addHours(48)->addMinutes(5)->timestamp;
            $trial = ['trial_consent_version'=>1, 'trial_timing'=>$relative ? 'from_confirmation' : 'fixed', 'trial_starts_on'=>$today->toDateString(),
                'trial_ends_at'=>$relative ? null : $trialEnd->toIso8601String(),
                'trial_last_free_on'=>$relative ? null : $trialEnd->subDay()->toDateString(),
                'trial_cancel_mode'=>'immediate', 'requires_card_authorization'=>$trialPolicy === 'auto_charge'];
        }
        $firstPaid = $trialEnd ?? $today;
        $commitment = $package || ($startTrial && $trialPolicy === 'expires') ? 0 : ($automatic ? (int) ($terms['commitment_months'] ?? 0) : 0);
        $cycles = $automatic && $promotion === 'offer' ? (int) ($terms['offer_cycles'] ?? 1) : null;
        abort_if($commitment > 0 && $interval !== 'monthly', 422, 'A minimum term in months needs a monthly plan.');
        abort_if(!$package && $automatic && (!empty($terms['duration_unit']) || !empty($terms['session_count']) || ($terms['pause_mode'] ?? 'disabled') === 'allowed'), 422,
            'Automatic renewals require rolling access without a session cap or pauses.');
        abort_if($cycles !== null && ($cycles < 1 || ($interval === 'weekly' && $cycles > 1)), 422, 'Choose a supported introductory offer duration.');
        $discounted = min($cycles ?? 0, $commitment);
        $commitmentEnd = $commitment ? $firstPaid->addMonthsNoOverflow($commitment)->toDateString() : null;
        if ($startTrial && $commitment) {
            $commitmentEnd = $relative ? null : $firstPaid->utc()->addMonthsNoOverflow($commitment)->timezone($zone)->toDateString();
        }
        $access = !$plan && $listingAccess ? ['access_type'=>$listingAccess, 'access_last_on_if_paid_today'=>PrepaidMembershipAccess::endOn(
            $today->toDateString(), $terms['duration_unit'] ?? null, $terms['duration_count'] ?? null, $zone)] : [];
        $access += PrepaidMembershipAccess::window($terms, $zone);
        if ($fixed) {
            $access['access_last_on_if_paid_today'] = $terms['term_ends_on'] ?? null;
            $access['schedule'] = $terms['schedule'] ?? [];
        }
        $fixedWithoutPauses = in_array($access['access_type'] ?? null, ['time_pass','session_pack','drop_in'], true);
        if ($promotion === 'offer' && isset($terms['offer_percent'])) $access['offer_percent'] = (float) $terms['offer_percent'];
        $quote = $trial + $package + $access + [
            'program' => $program->uuid, 'plan_id' => $plan?->id, 'automatic' => $automatic, 'interval' => $interval,
            'currency' => $currency, 'timezone' => $zone, 'regular_amount' => Money::toMajor($regular, $currency), 'first_amount' => Money::toMajor($first, $currency),
            'offer_cycles' => $cycles, 'trial_policy' => $trialPolicy, 'start_trial' => $startTrial,
            'trial_months' => $startTrial && !empty($terms['trial_months']) ? (int) $terms['trial_months'] : null,
            'trial_days' => $trialEnd ? (int) $today->diffInDays($trialEnd) : 0, 'trial_end' => $trialEnd?->toDateString(),
            'amount_due_today' => $startTrial ? 0 : Money::toMajor($first, $currency),
            'first_charge_on' => $startTrial && $trialPolicy === 'expires' ? null : $firstPaid->toDateString(),
            'commitment_months' => $commitment, 'commitment_ends_on' => $commitmentEnd,
            'minimum_total' => $commitment ? Money::toMajor($discounted * $first + ($commitment - $discounted) * $regular, $currency) : null,
            'cancel_mode' => $automatic || $dated ? 'period_end' : ($terms['cancel_mode'] ?? 'immediate'), 'pause_mode' => $automatic || $fixedWithoutPauses || $dated ? 'disabled' : ($terms['pause_mode'] ?? 'disabled'),
            'duration_unit' => $terms['duration_unit'] ?? null, 'duration_count' => $terms['duration_count'] ?? null,
            'session_count' => $terms['session_count'] ?? null,
        ];
        if ($quote['sales_closed'] ?? false) {
            $quote['amount_due_today'] = 0;
            $quote['first_charge_on'] = null;
        }
        $quote['fingerprint'] = hash('sha256', json_encode(['v1', $zone, $quote], JSON_THROW_ON_ERROR));
        return $quote;
    }

    public static function verify(array $quote, ?string $fingerprint, bool $accepted): void
    {
        abort_unless($accepted && $fingerprint && hash_equals($quote['fingerprint'], $fingerprint), 409, 'Review and accept the current membership terms before checkout.');
    }
}
