<?php

namespace App\Support;

/** Customer-payment view over the saved allocations. Never changes the ledger. */
final class ProviderPaymentView
{
    public static function entries(array $rows, ?array $allRows = null): array
    {
        $rows = array_values(array_filter($rows, fn ($r) => $r['row_kind'] !== 'receipt'));
        $grouper = new PaymentReportGroups($rows);
        $groups = []; $charges = [];
        foreach ($rows as $row) {
            $row = $grouper->decorate($row);
            if (!empty($row['wallet_charge'])) { $charges[] = $row; continue; }
            $receipts = $row['source_receipt_ids'] ?? [];
            $source = count($receipts) === 1 ? $receipts[0] : ($row['source_payment_id'] ?? $row['id']);
            $key = $grouper->key($row) ?? $row['currency'].'|payment:'.$source;
            $groups[$key][] = $row;
        }
        // Associate a same-day booking charge only when there is one payment to
        // attach it to. Later adjustments retain their own date and cannot move
        // between reporting periods or be assigned to an arbitrary instalment.
        foreach ($charges as $charge) {
            $candidates = array_keys(array_filter($groups, fn ($group) => collect($group)->contains(fn ($r) =>
                !empty($charge['booking_id']) && $r['booking_id'] === $charge['booking_id']
                && ($charge['type'] !== 'retained_refund_fee' || $r['method'] === 'online')
                && ($charge['type'] !== 'offline_fee' || $r['method'] !== 'online')
                && $r['currency'] === $charge['currency'] && $r['payment_date'] === $charge['payment_date'])));
            $key = count($candidates) === 1 ? $candidates[0] : $charge['currency'].'|charge:'.$charge['id'];
            $groups[$key][] = $charge;
        }
        $groups = array_filter($groups, fn ($group) => collect($group)->contains(fn ($r) => $r['recipient_kind'] === 'provider' || $r['category'] === 'unclassified')
            || collect($group)->every(fn ($r) => !empty($r['wallet_charge'])));
        $entries = array_map(fn ($children) => self::entry($children), array_values($groups));
        if ($allRows !== null) {
            $counts = [];
            foreach (self::entries($allRows) as $full) foreach ($full['allocations'] as $r) $counts[$r['id']] = count($full['allocations']);
            foreach ($entries as &$entry) $entry['partial'] = collect($entry['allocations'])->contains(fn ($r) => ($counts[$r['id']] ?? 0) > count($entry['allocations']));
            unset($entry);
        }
        return $entries;
    }

    private static function entry(array $rows): array
    {
        $first = collect($rows)->first(fn ($r) => empty($r['wallet_charge'])) ?? $rows[0];
        $currency = $first['currency'];
        $gross = 0; $collected = 0; $refunded = 0; $fees = 0; $cost = 0; $pendingCost = 0;
        $bookings = []; $totals = new PaymentReportTotals;
        $adjustment = collect($rows)->every(fn ($r) => !empty($r['wallet_charge']));
        $needsReview = collect($rows)->contains(fn ($r) => $r['category'] === 'unclassified');
        foreach ($rows as $r) {
            $totals->add($r);
            $amount = Money::toMinor($r['amount'], $currency);
            if (empty($r['wallet_charge'])) {
                $gross += $amount;
                if ($r['status'] === 'paid') $collected += $amount;
                if ($r['status'] === 'refunded') $refunded += $amount;
            }
            if ($r['recipient_kind'] === 'bookboll' && $r['status'] === 'paid') $fees += $amount;
            $processing = $r['processing_cost'] ?? null;
            if ($processing && $processing['payer'] === 'provider') {
                if ($processing['status'] === 'confirmed') $cost += (int)$processing['amount_minor'];
                else $pendingCost++;
            }
            if (!empty($r['booking_id'])) {
                $bookings[$r['booking_id']] ??= ['id'=>$r['booking_id'], 'reference'=>$r['booking_ref'],
                    'venue_name'=>$r['venue_name'], 'listing_name'=>$r['listing_name'], 'allocations'=>[]];
                $bookings[$r['booking_id']]['allocations'][] = $r;
            }
        }
        $summary = $totals->result()[0] ?? [];
        $net = $summary['provider_received'] ?? 0;
        $pending = $summary['provider_pending'] ?? 0;
        $statuses = array_values(array_unique(array_column(array_filter($rows, fn ($r) => empty($r['wallet_charge']) || $adjustment), 'status')));
        $status = count($statuses) === 1 ? $statuses[0] : 'mixed';
        if (count($statuses) === 2 && in_array('paid', $statuses, true)) {
            if (in_array('pending', $statuses, true)) $status = 'partially_paid';
            if (in_array('refunded', $statuses, true)) $status = 'partially_refunded';
        }
        $paymentRows = array_values(array_filter($rows, fn ($r) => empty($r['wallet_charge']) || $adjustment));
        $unique = fn ($key, $fallback) => count(array_unique(array_column($paymentRows, $key))) === 1 ? ($first[$key] ?? $fallback) : $fallback;
        $source = $first['source_payment_id'] ?? $first['id'];
        $receiptIds = $first['source_receipt_ids'] ?? [];
        $source = count($receiptIds) === 1 ? $receiptIds[0] : $source;
        return array_merge($first, [
            'id'=>'provider:'.hash('sha256', implode('|', array_column($rows, 'id'))),
            'source_payment_id'=>(string)$source, 'row_kind'=>'provider_payment', 'provider_payment'=>true,
            'title'=>$adjustment ? 'Booking fee adjustment' : ($first['method'] === 'online'
                ? ($first['type'] === 'deposit' ? 'Online deposit' : 'Online payment')
                : ($first['type'] === 'remaining' ? 'Payment on arrival' : 'Direct payment')),
            'amount'=>Money::toMajor($gross, $currency), 'collected_amount'=>Money::toMajor($collected, $currency),
            'uncollected_amount'=>Money::toMajor($gross - $collected - $refunded, $currency),
            'refunded_amount'=>Money::toMajor($refunded, $currency), 'fee_amount'=>Money::toMajor($fees, $currency),
            'processing_amount'=>Money::toMajor($cost, $currency), 'processing_pending'=>$pendingCost,
            'net_amount'=>$needsReview ? null : $net, 'pending_amount'=>$needsReview ? null : $pending,
            'is_adjustment'=>$adjustment, 'needs_review'=>$needsReview, 'status'=>$status,
            'payment_date'=>max(array_column($rows, 'payment_date')),
            'sort_id'=>max(array_map(fn ($r) => (int)($r['source_payment_id'] ?? $r['id']), $rows)),
            'sales_origin'=>$unique('sales_origin','mixed'), 'method'=>$unique('method', 'mixed'), 'channel'=>$unique('channel', 'mixed'),
            'customer_name'=>$unique('customer_name', 'Multiple customers'),
            'venue_name'=>$unique('venue_name', 'Multiple venues'),
            'booking_count'=>count($bookings), 'bookings'=>array_values($bookings), 'anchor'=>$first,
            'allocations'=>$rows,
        ]);
    }
}
