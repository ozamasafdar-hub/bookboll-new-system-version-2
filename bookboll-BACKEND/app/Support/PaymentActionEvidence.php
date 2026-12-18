<?php

namespace App\Support;

use App\Models\Payment;
use App\Models\PaymentRefund;

/** Public audit facts only: no account emails, Stripe payloads or internal notes. */
final class PaymentActionEvidence
{
    public static function refund(PaymentRefund $refund): array
    {
        $decision = $refund->credit_context['decision']['state'] ?? null;
        if ($decision==='card_requested') $decision=\App\Services\RefundCardDelivery::summary($refund);
        $credited = $refund->delivery_method==='bookboll_credit' && in_array($decision,[null,'credit_accepted'],true);
        return [
            'id'=>$refund->stripe_refund_id, 'status'=>$refund->status,
            'decision_state'=>$decision,
            'delivery_method'=>$refund->delivery_method??'online',
            'credit_amount_minor'=>$credited?$refund->amount_minor:null,
            'credit_currency'=>$credited?$refund->currency:null,
            'amount'=>Money::toMajor($refund->amount_minor, $refund->currency), 'currency'=>$refund->currency,
            'requested_at'=>$refund->created_at?->toIso8601String(), 'updated_at'=>$refund->synced_at?->toIso8601String(),
            'receipt_url'=>StripeDocumentLink::sanitize($refund->receipt_url), 'reason'=>$refund->reason,
            'requested_for'=>$refund->requested_for,
            'policy_version'=>(int)($refund->policy_version ?? 1),
            'refund_fee_payer'=>$refund->feePayer(),
            'retains_bookboll_fee'=>$refund->retainsBookbollFee(),
            'requested_for_label'=>match ($refund->requested_for) { 'customer'=>'Customer', 'provider'=>'Provider', 'bookboll'=>'Bookboll', default=>'Not recorded' },
            'submitted_by'=>$refund->requester?->full_name ?: ($refund->requester?->name ?: 'Not recorded'),
        ];
    }

    public static function collection(Payment $payment): ?array
    {
        if (!$payment->marked_paid_by) return null;
        return ['payment_id'=>(string)$payment->id,
            'recorded_by'=>$payment->markedBy?->full_name ?: ($payment->markedBy?->name ?: 'Not recorded'),
            'recorded_at'=>$payment->paid_at?->toIso8601String(), 'method'=>$payment->method];
    }
}
