<?php
namespace App\Support;

use App\Models\Payment;
use App\Models\CustomerBookingCredit as Credit;
use App\Services\CustomerBookingCredit;
use Illuminate\Support\Collection;

/** Read-only customer refund evidence; dispute losses are not customer refunds. */
final class ReceiptRefundEvidence
{
    /** Use only the refund lot for this payer and receipt, never their other credit or a host's earnings. */
    public static function breakdown(Payment $payment): ?array
    {
        $evidence = self::forPayment($payment);
        if (!$evidence) return null;
        $total = Money::toMinor($evidence['amount'], $payment->currency);
        $evidence['total_minor'] = $total;
        if ($evidence['delivery_method'] === 'online') {
            return $evidence + ['card_minor'=>$total, 'remaining_minor'=>0];
        }
        if ($evidence['delivery_method'] !== 'bookboll_credit') return $evidence;
        if (!empty($payment->financial_context['partial_refund'])) {
            $lots = Credit::where('payment_id',$payment->id)->where('source_type','refund_credit')
                ->where('portion','>',0)->where('user_id',$payment->user_id)->with(['refund','uses','bankRefunds'])->get();
            if ($lots->sum('native_amount_minor') !== $total) return $evidence;
            $parts = [];
            foreach ($lots as $lot) {
                $lot->setRelation('payment',$payment);
                if (!$lot->linkedRefund()) return $evidence;
                $part = app(CustomerBookingCredit::class)->nativeBreakdown($lot);
                if (\App\Services\RefundDecisions::state($lot) !== 'credit_accepted') {
                    $part['decision_minor'] = $part['remaining_minor'];
                    $part['remaining_minor'] = 0;
                }
                foreach ($part as $key=>$value) if (str_ends_with($key,'_minor')) $parts[$key]=($parts[$key]??0)+$value;
            }
            return $evidence + $parts + ['on_hold'=>$lots->contains(fn($lot)=>(bool)$lot->blocked_at)];
        }
        $credit = Credit::where('payment_id', $payment->id)->where('source_type', 'refund_credit')
            ->where('refund_id', $payment->payment_refund_id)->where('user_id', $payment->user_id)
            ->with(['uses', 'bankRefunds'])->first();
        if (!$credit || ($credit->native_currency ?: $credit->currency) !== $payment->currency
            || ($credit->native_amount_minor ?? $credit->amount_minor) !== $total) return $evidence;
        $credit->setRelation('payment', $payment);
        $evidence += app(CustomerBookingCredit::class)->nativeBreakdown($credit);
        $evidence['remaining_minor'] = max(0, $evidence['remaining_minor']);
        if (!in_array(\App\Services\RefundDecisions::state($credit),[null,'credit_accepted'],true)) {
            $evidence['decision_minor']=$evidence['remaining_minor'];
            $evidence['remaining_minor']=0;
        }
        $evidence['on_hold'] = (bool) $credit->blocked_at;
        return $evidence;
    }

    /** Only aggregate authorized receipts in the selected payment or wallet movement. */
    public static function summary(Collection $receipts): ?array
    {
        $receipts = $receipts->unique('id')->where('method', 'online')
            ->whereIn('type', ['full','remaining','deposit','commission']);
        if ($receipts->pluck('currency')->unique()->count() !== 1) return null;
        $parts = $receipts->map(fn ($payment) => self::breakdown($payment))->filter();
        if ($parts->isEmpty()) return null;
        $currency = $receipts->first()->currency;
        $result = ['currency'=>$currency, 'factor'=>Money::factor($currency),
            'original_minor'=>$receipts->sum(fn ($p) => Money::toMinor($p->amount,$currency)),
            'total_minor'=>$parts->sum('total_minor'), 'on_hold'=>$parts->contains('on_hold',true)];
        if ($parts->contains(fn ($part) => !isset($part['remaining_minor'], $part['card_minor']))) return $result;
        foreach (['card_minor','remaining_minor','pending_card_minor','spent_minor','reserved_minor','restoring_minor','reversed_minor'] as $key) {
            $result[$key] = $parts->sum($key);
        }
        if ($held=$parts->sum('decision_minor')) $result['decision_minor']=$held;
        return $result;
    }

    public static function forPayment(Payment $payment): ?array
    {
        $refund = $payment->paymentRefund;
        if ($minor = $payment->financial_context['partial_refund']['loss_minor'] ?? 0) {
            return ['payment_id'=>$payment->id,'amount'=>Money::toMajor($minor,$payment->currency),
                'currency'=>$payment->currency,'delivery_method'=>'bookboll_credit'];
        }
        $minor = null;
        if ($refund?->status === 'succeeded') {
            $receipts = Payment::whereIn('id', $refund->payment_ids ?? [])->where('method','online')
                ->whereIn('type',['full','remaining','deposit','commission'])->get(['id','amount','currency']);
            // In-app refunds return selected receipts in full. Never infer a
            // booking's amount from a shared charge when that evidence differs.
            if ($receipts->contains('id',$payment->id) && $receipts->every(fn($p)=>$p->currency === $refund->currency)
                && (int)$receipts->sum(fn($p)=>Money::toMinor($p->amount,$p->currency)) === (int)$refund->amount_minor) {
                $minor = Money::toMinor($payment->amount,$payment->currency);
            }
        } elseif (!$refund) {
            $adjustment = $payment->processor_adjustment ?? [];
            if (($adjustment['state'] ?? '') === 'refunded' && empty($adjustment['dispute_id'])) {
                $minor = min(Money::toMinor($payment->amount,$payment->currency), max(0,(int)($adjustment['loss_minor'] ?? 0)));
            }
        }
        return $minor > 0 ? ['payment_id'=>$payment->id,'amount'=>Money::toMajor($minor,$payment->currency),'currency'=>$payment->currency,
            'delivery_method'=>$refund?->delivery_method??'online'] : null;
    }
}
