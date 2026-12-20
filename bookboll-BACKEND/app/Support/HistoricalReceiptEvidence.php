<?php

namespace App\Support;

use App\Services\HistoricalOwnedFeeReconciliation as Owned;
use App\Services\HistoricalRetainedDepositReconciliation as Deposit;
use Illuminate\Support\Collection;

/** Reconstruct internal attribution from actual receipts, independently of today's price. */
final class HistoricalReceiptEvidence
{
    public static function booking(object $b, Collection $payments, Collection $allocations): ?array
    {
        $context = self::json($b->financial_context);
        $creator = self::json($b->creation_context);
        if (($context['ownership_basis'] ?? '') !== 'preview_owner_confirmed_2026_11_10'
            || ($creator['actor_kind'] ?? '') !== 'customer' || ($creator['channel'] ?? '') !== 'marketplace'
            || $b->currency !== 'QAR' || !$payments->count() || $payments->count() > 2) return null;

        $total = $fee = 0;
        $ids = $types = [];
        foreach ($payments->sortBy('id') as $p) {
            if ($p->booking_id != $b->id || $p->source_type !== 'booking' || $p->status !== 'paid'
                || $p->currency !== $b->currency || !in_array($p->method, ['online','cash'], true)
                || !is_numeric($p->amount) || $p->amount < 0) return null;
            $amount = Money::toMinor($p->amount, $p->currency);
            $rows = $allocations->get($p->id, collect());
            $parts = $rows->keyBy('bucket');
            if ($rows->count() !== $parts->count() || $rows->contains(fn($r) => $r->payment_id != $p->id
                || $r->currency !== $p->currency || $r->amount_minor < 0)) return null;
            $types[] = $p->type;
            $total += $amount;
            $ids[] = (int)$p->id;
            if (($context['operator'] ?? null) === 'provider') {
                // These three deposits have a confirmed cash amount and no percentage.
                $approved = Deposit::RECEIPTS[$p->payment_id] ?? null;
                if ($payments->count() !== 1 || $p->method !== 'online' || $p->type !== 'deposit' || $rows->isNotEmpty()
                    || !$approved || $approved['booking_id'] !== (int)$b->id || $approved['amount_minor'] !== $amount
                    || (self::json($p->financial_context)['correction_basis'] ?? null) !== Deposit::POLICY) return null;
                $fee += $amount;
                continue;
            }
            if (($context['operator'] ?? null) !== 'bookboll' || $rows->sum('amount_minor') !== $amount) return null;
            if ($p->type === 'full') {
                if ($parts->count() !== 2 || !$parts->has(['venue','platform'])
                    || $rows->contains(fn($r) => $r->basis !== Owned::POLICY || (float)$r->fee_rate !== 20.0)
                    || (int)$parts['platform']->amount_minor !== Money::percentOf($amount, 20)) return null;
                $fee += (int)$parts['platform']->amount_minor;
            } elseif ($p->type === 'deposit') {
                if ($p->method !== 'online' || $parts->count() !== 1 || ($parts->get('platform')?->basis !== 'retained_deposit')) return null;
                $fee += $amount;
            } elseif ($p->type === 'remaining') {
                if ($parts->count() !== 1 || $parts->get('venue')?->basis !== 'booking_quote') return null;
            } else return null;
        }
        sort($types);
        $full = $types === ['full'] || $types === ['full','full'];
        if (!$full && $types !== ['deposit','remaining'] && !($types === ['deposit'] && $context['operator'] === 'provider')) return null;
        return ['basis'=>$full ? Owned::POLICY : 'retained_deposit', 'receipt_ids'=>$ids,
            'currency'=>$b->currency, 'collected_minor'=>$total, 'fee_minor'=>$fee, 'rate'=>$full ? 20 : null];
    }

    public static function matchesEdit(string $description, int $original, int $updated): bool
    {
        return preg_match('/Price updated from QAR (\d+(?:\.\d{1,2})?) to QAR (\d+(?:\.\d{1,2})?)(?![\d.])/i',$description,$m)
            && Money::toMinor($m[1],'QAR') === $original && Money::toMinor($m[2],'QAR') === $updated;
    }

    public static function membership(object $order, object $payment, Collection $rows): ?array
    {
        $ctx = self::json($payment->financial_context);
        $rate = $ctx['fee_rate'] ?? null;
        $total = (int)$order->amount_minor;
        if (!is_numeric($rate) || $rate < 0 || $rate > 100 || $total <= 0 || $payment->id != $order->payment_id
            || $payment->source_type !== 'membership' || $payment->method !== 'online'
            || !in_array($payment->status, ['paid','refunded'], true)
            || !$order->stripe_charge || $order->stripe_charge !== $payment->charge_id
            || $order->currency !== $payment->currency || $order->currency !== ($ctx['currency'] ?? '')
            || !$order->member_id || ($ctx['member_id'] ?? null) != $order->member_id
            || ($ctx['program_id'] ?? null) != $order->program_id || $order->business_id != ($ctx['business_id'] ?? null)
            || Money::toMinor($payment->amount, $payment->currency) !== $total || ($ctx['total_minor'] ?? null) != $total
            || $rows->count() !== 2 || $rows->keyBy('bucket')->has(['venue','platform']) === false
            || $rows->contains(fn($r) => $r->payment_id != $payment->id || $r->currency !== $payment->currency
                || $r->basis !== 'membership_sale' || $r->amount_minor < 0 || !is_numeric($r->fee_rate) || (float)$r->fee_rate !== (float)$rate)
            || $rows->sum('amount_minor') !== $total) return null;
        $fee = Money::percentOf($total, (float)$rate);
        if ((int)$rows->firstWhere('bucket','platform')->amount_minor !== $fee
            || !isset($ctx['fee_minor'], $ctx['net_fee_minor']) || $ctx['fee_minor'] != $fee || $ctx['net_fee_minor'] != $fee) return null;
        return ['rate'=>0+$rate, 'source'=>'receipt', 'payment_id'=>(int)$payment->id];
    }

    /** Match both sides of a fully returned test purchase in the authenticated cleanup backup. */
    public static function retired(object $p, Collection $rows, array $archive): bool
    {
        $context = self::json($p->financial_context);
        $credit = $context['booking_credit_tender_id'] ?? null;
        if (!$credit || $p->method !== 'online' || $p->source_type !== 'membership' || $p->type !== 'full'
            || $p->status !== 'cancelled' || $p->currency !== 'QAR' || !is_numeric($p->amount) || (float)$p->amount !== 0.0
            || $p->charge_id || $p->payment_intent_id || $p->payment_refund_id || $p->booking_id
            || $rows->count() !== 2 || !$rows->keyBy('bucket')->has(['platform','venue'])
            || $rows->contains(fn($r) => $r->payment_id != $p->id || $r->basis !== 'membership_sale'
                || $r->currency !== $p->currency || !is_numeric($r->amount_minor) || $r->amount_minor != 0)) return false;

        $tender = collect($archive['payments'])->firstWhere('id',$credit);
        $orders = collect($archive['membership_collections'])->where('payment_id',$credit);
        $uses = collect($archive['customer_booking_credit_uses'])->where('payment_id',$credit);
        if (!$tender || $orders->count() !== 1 || $uses->isEmpty() || $uses->contains(fn($u) => $u['state'] !== 'returned')) return false;
        $order = $orders->first();
        $link = self::json($order['terms'])['credit'] ?? [];
        return $tender['status'] === 'refunded' && $tender['source_type'] === 'membership' && $tender['method'] === 'account_credit'
            && $tender['user_id'] == $p->user_id && $tender['currency'] === $p->currency
            && $order['currency'] === $p->currency && (!isset($context['membership_reference']) || $order['reference'] === $context['membership_reference'])
            && $p->payment_id === 'MEM-'.$order['id'] && ($link['cash_payment_id'] ?? 0) == $p->id
            && ($link['payment_id'] ?? 0) == $credit && $order['amount_minor'] > 0
            && ($link['native_minor'] ?? 0) == $order['amount_minor']
            && Money::toMinor($tender['amount'],$p->currency) === (int)$order['amount_minor'];
    }

    public static function json(?string $value): array
    {
        return json_decode($value ?? '[]', true, 512, JSON_THROW_ON_ERROR) ?? [];
    }
}
