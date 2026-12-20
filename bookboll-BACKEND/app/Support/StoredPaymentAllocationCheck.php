<?php
namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Independent, read-only arithmetic check of persisted internal allocations. */
final class StoredPaymentAllocationCheck
{
    public static function inspect(?\Closure $onInvalid = null): array
    {
        $checked = 0;
        $invalid = 0;
        $groups = DB::table('payment_allocations')->select('payment_id')
            ->selectRaw('SUM(amount_minor) AS allocated_minor, MIN(currency) AS min_currency, MAX(currency) AS max_currency, COUNT(*) AS allocation_count, COUNT(DISTINCT bucket) AS bucket_count')
            ->selectRaw("SUM(CASE WHEN bucket NOT IN ('platform','venue') OR amount_minor < 0 THEN 1 ELSE 0 END) AS invalid_rows")
            ->selectRaw("SUM(CASE WHEN bucket = 'platform' THEN amount_minor ELSE 0 END) AS platform_minor")
            ->groupBy('payment_id');
        DB::query()->fromSub($groups, 'a')->leftJoin('payments as p','p.id','=','a.payment_id')
            ->leftJoin('bookings as b','b.id','=','p.booking_id')
            ->select('a.*','p.id as receipt_id','p.amount','p.currency','p.source_type','p.method')
            ->addSelect('p.charge_id as processor_charge', 'p.booking_id', 'p.financial_context', 'p.payment_id as reference', 'p.status', 'p.user_id', 'p.payment_intent_id')
            ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(b.creation_context, '$.channel')) AS creator_channel")
            ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(p.financial_context, '$.channel')) AS payment_channel")
            ->orderBy('a.payment_id')->chunk(1000, function ($rows) use (&$checked, &$invalid, $onInvalid) {
                foreach ($rows as $row) {
                    $checked++;
                    $manual = $row->creator_channel === 'admin' || $row->payment_channel === 'admin';
                    $onlineMembership = $row->source_type === 'membership' && $row->method === 'online';
                    $membershipIssue = $onlineMembership ? self::membershipIssue($row) : null;
                    $feeValid = match (true) {
                        $onlineMembership => $membershipIssue === null,
                        $row->payment_channel === 'dashboard' && $row->method === 'online' => self::dashboardCollection($row),
                        default => !$manual || (int)$row->platform_minor === 0,
                    };
                    $conserved = $row->receipt_id && $row->currency && $row->amount >= 0
                        && (int) $row->invalid_rows === 0 && (int) $row->allocation_count === (int) $row->bucket_count
                        && $row->min_currency === $row->currency && $row->max_currency === $row->currency
                        && (int) $row->allocated_minor === Money::toMinor($row->amount, $row->currency);
                    if (!$conserved || !$feeValid) {
                        $invalid++;
                        if ($onInvalid) $onInvalid(match (true) {
                            !$conserved => 'amount_currency_or_bucket',
                            $onlineMembership => $membershipIssue,
                            $row->payment_channel === 'dashboard' && $row->method === 'online' => 'collection_receipt',
                            default => 'manual_platform_share',
                        }, (int)$row->payment_id);
                    }
                }
            });
        return ['checked_receipts'=>$checked,'invalid_receipts'=>$invalid];
    }

    /** A staff-created booking can have a separately charged dashboard payment link. */
    private static function dashboardCollection(object $row): bool
    {
        $context = json_decode($row->financial_context, true, 512, JSON_THROW_ON_ERROR);
        if ($row->method !== 'online' || $row->source_type !== 'booking' || !$row->processor_charge
            || ($context['collection_fee'] ?? false) !== true || empty($context['collection_id'])) return false;
        $collection = DB::table('booking_online_collections')->where('id', $context['collection_id'])
            ->where('payment_id', $row->receipt_id)->where('booking_id', $row->booking_id)->where('status','paid')->first();
        return $collection && $row->reference === 'COLLECT-'.$collection->uuid
            && $collection->currency === $row->currency && ($context['currency'] ?? null) === $row->currency
            && (int)$collection->amount_minor === (int)$row->allocated_minor
            && (int)$collection->fee_minor === (int)$row->platform_minor
            && ($context['net_fee_minor'] ?? null) === (int)$collection->fee_minor
            && Money::percentOf($collection->amount_minor, $collection->fee_rate) === (int)$collection->fee_minor;
    }

    /** Verify all linked Stripe and credit receipts by period, including split tender. */
    private static function membershipIssue(object $row): ?string
    {
        $context = json_decode($row->financial_context ?? '[]', true);
        $creditId = $context['booking_credit_tender_id'] ?? null;
        $creditOnly = (int)$row->allocated_minor === 0;
        if ($creditOnly && (!$creditId || $row->status !== 'cancelled' || $row->processor_charge
            || $row->payment_intent_id || (int)$row->platform_minor !== 0)) return 'membership_credit_only';
        $orders = DB::table('membership_collections')->where('payment_id', $creditOnly ? $creditId : $row->receipt_id)->get();
        if ($orders->isEmpty()) {
            if ($creditOnly && !DB::table('payments')->where('id', $creditId)->where('method', 'account_credit')
                ->where('source_type', 'membership')->where('user_id', $row->user_id)->where('currency', $row->currency)->exists()) {
                return 'membership_credit_payment_unmatched';
            }
            return 'membership_order_missing';
        }
        if ($orders->count() > 1) return 'membership_order_ambiguous';
        $order = $orders->first();
        if (!$order->member_id || (!$creditOnly && !$order->stripe_charge) || $order->stripe_charge !== $row->processor_charge
            || $order->currency !== $row->currency) return 'membership_order_reference';
        // Earlier single-period receipts predate the nullable terms snapshot.
        $terms = $order->terms === null ? [] : json_decode($order->terms, true);
        if (!is_array($terms)) return 'membership_order_terms';
        $credit = (int)($terms['credit']['native_minor'] ?? 0);
        $gross = (int)$order->amount_minor;
        if ($gross <= 0 || $credit < 0 || $gross - $credit !== (int)$row->allocated_minor) return 'membership_order_total';
        $tender = null;
        if ($credit || $creditId) {
            if (!$credit || !$creditId || ($terms['credit']['payment_id'] ?? null) !== $creditId
                || ($terms['credit']['cash_payment_id'] ?? null) !== $row->receipt_id) return 'membership_credit_link';
            $tender = DB::table('payments')->where('id', $creditId)->where('method','account_credit')
                ->where('source_type','membership')->where('user_id',$row->user_id)->where('currency',$row->currency)->first();
            if (!$tender || Money::toMinor($tender->amount, $row->currency) !== $credit
                || !in_array($tender->status, ['paid','refunded'], true)) return 'membership_credit_amount';
        }

        $periods = $terms['allocations'] ?? [['charge_id'=>$order->charge_id,'amount_minor'=>$gross]];
        $expected = [];
        $through = $previousCredit = 0;
        foreach ($periods as $period) {
            $amount = (int)$period['amount_minor'];
            $id = $period['charge_id'];
            if (!$id || $amount <= 0 || isset($expected[$id])) return 'membership_period_key';
            $through += $amount;
            $currentCredit = intdiv($credit * $through, $gross);
            $part = $currentCredit - $previousCredit;
            $expected[$id] = array_filter(['stripe'=>$amount - $part, 'account_credit'=>$part]);
            $previousCredit = $currentCredit;
        }
        if ($through !== $gross) return 'membership_period_total';
        $receipts = DB::table('provider_member_payments')
            ->where(fn ($q) => $q->where('request_id', $order->reference)->orWhere('collection_reference', $order->reference))->get();
        $fee = 0;
        foreach ($receipts as $receipt) {
            $id = $receipt->charge_id;
            $method = $receipt->method;
            if ($receipt->member_id != $order->member_id || !isset($expected[$id][$method])
                || ($receipt->collection_reference && $receipt->collection_reference !== $order->reference)
                || Money::toMinor($receipt->amount, $row->currency) !== $expected[$id][$method]) return 'membership_period_receipt';
            if ($method === 'stripe') {
                if ($receipt->reference !== $order->stripe_charge || $receipt->platform_fee_minor === null || $receipt->platform_fee_minor < 0) return 'membership_card_receipt';
                $fee += (int)$receipt->platform_fee_minor;
            }
            if ($method === 'account_credit' && (!$tender || $receipt->reference !== $tender->payment_id)) return 'membership_credit_receipt';
            unset($expected[$id][$method]);
        }
        if (array_filter($expected)) return 'membership_missing_receipt';
        return $fee === (int)$row->platform_minor ? null : 'membership_fee';
    }
}
