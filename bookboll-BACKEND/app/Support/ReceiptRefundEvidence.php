<?php
namespace App\Support;

use App\Models\Payment;

/** Read-only customer refund evidence; dispute losses are not customer refunds. */
final class ReceiptRefundEvidence
{
    public static function forPayment(Payment $payment): ?array
    {
        $refund = $payment->paymentRefund;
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
