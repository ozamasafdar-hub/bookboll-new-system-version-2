<?php
namespace App\Services;

use App\Models\{MembershipCollection, Payment, ProviderMember};
use App\Support\Money;

/** Keep the original receipt, projecting returned/held funds separately. */
class MembershipReceiptReconciliation
{
    public function sync(Payment $payment): void
    {
        if ($payment->source_type !== 'membership' || $payment->method !== 'online') return;
        $order = MembershipCollection::where('payment_id', $payment->id)->first();
        if (!$order || !$order->member_id) return;
        $member = ProviderMember::findOrFail($order->member_id);
        $total = Money::toMinor($payment->amount, $payment->currency);
        $refund = $payment->paymentRefund;
        $loss = $payment->status === 'refunded' || ($refund && !in_array($refund->status, ['failed','canceled'], true))
            ? $total : min($total, max(0, (int)($payment->processor_adjustment['loss_minor'] ?? 0)));
        $allocated=0; $previousLoss=0;
        foreach ($member->payments()->where(fn($q)=>$q->where('request_id',$order->reference)->orWhere('collection_reference',$order->reference))->where('method', 'stripe')->orderBy('id')->get() as $receipt) {
            $allocated+=Money::toMinor($receipt->amount,$payment->currency);
            $cumulativeLoss=$total ? (int)round($loss*$allocated/$total) : 0;
            $receipt->forceFill(['reversed_amount'=>Money::toMajor($cumulativeLoss-$previousLoss,$payment->currency)]);
            $previousLoss=$cumulativeLoss;
            // Replaying processor evidence must not rewrite the receipt or invalidate reports.
            if ($receipt->isDirty('reversed_amount')) $receipt->saveQuietly();
        }
    }

    /** Only affected access periods are blocked; another fully paid period remains usable. */
    public function accessHeld(ProviderMember $member, ?string $date = null): bool
    {
        $date ??= app(ProviderMemberLedger::class)->today($member);
        return $member->charges()->where('period_start', '<=', $date)
            ->where(fn ($q) => $q->whereNull('period_end')->orWhere('period_end', '>=', $date))
            ->with('payments')->get()->contains(function ($charge) {
                $receipts = $charge->payments->whereNull('voided_at');
                return $receipts->sum('reversed_amount') > 0
                    && round($receipts->sum(fn ($r) => (float)$r->amount - (float)$r->reversed_amount), 2) < (float)$charge->amount;
            });
    }
}
