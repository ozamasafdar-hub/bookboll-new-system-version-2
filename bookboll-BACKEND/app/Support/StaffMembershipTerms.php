<?php

namespace App\Support;

use App\Models\ClassProgram;
use Illuminate\Support\Arr;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class StaffMembershipTerms
{
    public static function options(ClassProgram $program): array
    {
        $terms = $program->listing_details ?? [];
        $methods = [null];
        if (($terms['promotion'] ?? null) === 'package') {
            $methods = ($terms['package_payments'] ?? null) === 'both'
                ? ['monthly', 'upfront'] : [$terms['package_payments'] ?? null];
        }
        $options = [];
        $reason = 'Complete pricing in Membership listings before adding a member.';
        foreach ($methods as $method) {
            try {
                $options[] = self::quote($program, $method);
            } catch (HttpExceptionInterface $e) {
                if (!in_array($e->getStatusCode(), [409, 422], true)) throw $e;
                $reason = $e->getMessage();
            }
        }
        return ['enrolment_options' => $options, 'enrolment_issue' => $options ? null : $reason];
    }

    public static function quote(ClassProgram $program, ?string $method): array
    {
        abort_unless($program->currency && $program->billing_interval, 422, 'Set the listing price, currency and billing period before adding a member.');
        $quote = MembershipBillingQuote::for($program, null, false, $method);
        abort_if($quote['sales_closed'] ?? false, 422, 'Enrolment for this term has closed.');
        $offer = $program->listing_details['promotion'] ?? 'none';
        $terms = Arr::only($quote, ['currency','first_amount','regular_amount','offer_cycles','payment_option','package_months',
            'package_total','package_cancel','access_type','duration_count','duration_unit','session_count','access_window',
            'term_starts_on','term_ends_on','installment_dates','first_charge_on','pause_mode','cancel_mode','commitment_months','timezone']);
        $terms['interval'] = in_array($quote['interval'], ['weekly','monthly','yearly'], true) ? $quote['interval'] : 'once';
        $terms['online_trial'] = $offer === 'trial';
        $terms['fingerprint'] = hash('sha256', json_encode([$program->id, $terms], JSON_THROW_ON_ERROR));
        return $terms;
    }
}
