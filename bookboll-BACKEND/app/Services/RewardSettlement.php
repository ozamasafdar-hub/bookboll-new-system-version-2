<?php

namespace App\Services;

use App\Models\{BookingOnlineCollection, MembershipCollection, Payment};
use App\Support\{BookingPaymentSync, Money};
use Illuminate\Support\Facades\DB;

/** Read-only original contributions. Never use the current programme or wallet
 * balance to determine what can be returned to a payment method. */
final class RewardSettlement
{
    public static function forPayment(Payment $payment): ?array
    {
        $currency = $payment->currency;
        if (!$currency || $payment->source_type === 'event_join') return null;
        $discount = $promo = $added = 0;
        if ($payment->booking_id && ($booking = \App\Models\Booking::find($payment->booking_id))) {
            if ($booking->total_price === null || !$booking->discount_amount) return null;
            $net = Money::toMinor($booking->total_price, $currency);
            $added = $booking->payment_breakdown['tax']['added_minor'] ?? 0;
            $totalDiscount = Money::toMinor($booking->discount_amount ?? 0, $currency);
            $discount = isset($booking->loyalty_policy['provider_rule_id']) ? $totalDiscount : 0;
            if (!$discount && $totalDiscount) {
                foreach (BookingOnlineCollection::where('booking_id',$booking->id)->whereNotNull('payment_id')->get() as $link) {
                    $discount += $link->context['reward_minor'] ?? 0;
                }
            }
            $promo = max(0, $totalDiscount - $discount);
            if (!$totalDiscount) return null;
            $receipts = $booking->payments()->whereIn('type', BookingPaymentSync::CUSTOMER_TYPES)->get();
        } elseif ($payment->source_type === 'membership') {
            $order = MembershipCollection::where('payment_id',$payment->id)
                ->orWhere('terms->credit->payment_id',$payment->id)->first();
            if (!$order) return null;
            $net = $order->amount_minor;
            $discount = (int)DB::table('provider_reward_sales')->where('kind','memberships')
                ->where('source_id',$order->id)->value('discount_minor');
            $added = $order->terms['tax']['added_minor'] ?? 0;
            $regular = $order->terms['sale_quote']['regular_amount'] ?? null;
            if (isset($order->terms['tax'])) $promo = (int)($order->terms['sale_quote']['promotion_snapshot']['discount_minor'] ?? 0);
            elseif ($regular && !$discount && !$order->member_id) $promo = max(0,Money::toMinor($regular,$currency)-$net);
            if (!$discount && !$promo) return null;
            $receipts = Payment::whereKey(array_filter([$order->payment_id,$order->terms['credit']['payment_id'] ?? null]))->get();
        } else return null;

        $card = $credit = $offline = $returned = 0;
        foreach ($receipts as $p) {
            if ($p->currency !== $currency || !in_array($p->status,['paid','refunded'],true)) continue;
            $amount = Money::toMinor($p->amount,$currency);
            if ($p->method === 'account_credit') $credit += $amount;
            elseif ($p->method === 'online') $card += $amount;
            else $offline += $amount;
            if ($p->status === 'refunded') $returned += $amount;
        }
        return compact('currency','net','promo','discount','card','credit','offline','returned')
            + [...($added ? ['added_tax'=>$added] : []), 'original'=>$net+$promo+$discount-$added, 'factor'=>Money::factor($currency)];
    }
}
