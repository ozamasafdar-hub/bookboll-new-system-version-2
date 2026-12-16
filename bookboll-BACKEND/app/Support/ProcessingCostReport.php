<?php

namespace App\Support;

/** Attach a cost once, without changing the conserving customer receipt allocations. */
final class ProcessingCostReport
{
    public static function apply(array $rows, array $payments): array
    {
        foreach ($rows as &$row) {
            unset($row['processing_cost'], $row['missing_gateway_cost']);
        }
        unset($row);
        foreach ($payments as $p) {
            $context=$p['financial_context']??[];
            if (is_string($context)) $context=json_decode($context,true)?:[];
            if (($p['method']??'')==='account_credit' && ($context['credit_aud_minor']??0)>0 && ($context['total_minor']??0)>0) {
                foreach ($rows as &$row) if ((string)($row['source_payment_id']??$row['id'])===(string)$p['id']) {
                    $row['wallet_exchange']=['currency'=>'AUD','numerator'=>(int)$context['credit_aud_minor'],'denominator'=>(int)$context['total_minor']];
                }
                unset($row);
            }
            $cost = $p['processing_cost'] ?? null;
            if (is_string($cost)) {
                $cost = json_decode($cost, true);
            }
            if (!is_array($cost) || !in_array($cost['payer'] ?? null, ['provider','bookboll'], true)) {
                continue;
            }
            $disputeCosts = $p['dispute_costs'] ?? [];
            if (is_string($disputeCosts)) $disputeCosts = json_decode($disputeCosts, true) ?: [];
            $cost['dispute_amount_minor'] = (int) collect($disputeCosts)->sum('original_amount_minor');
            if (($cost['status'] ?? '') === 'confirmed' && isset($cost['amount_minor']) && ctype_digit((string)$cost['amount_minor'])) {
                $cost['amount_minor'] += $cost['dispute_amount_minor'];
            }
            $eligible = array_keys(array_filter($rows, fn ($r) => (string) ($r['source_payment_id'] ?? $r['id']) === (string) $p['id']
                && $r['row_kind'] !== 'receipt' && ! in_array($r['category'], ['unclassified', 'cancelled_uncollected'], true)));
            if (!$eligible) {
                // Older receipts store the two allocations as separate payment records.
                $eligible = array_keys(array_filter($rows, fn ($r) => count($r['source_receipt_ids'] ?? []) === 1
                    && (int)$r['source_receipt_ids'][0] === (int)$p['id'] && $r['method'] === 'online'
                    && $r['row_kind'] !== 'receipt' && !in_array($r['category'], ['unclassified', 'cancelled_uncollected'], true)));
            }
            // The estimate uses this receipt's recorded settlement conversion,
            // never today's rate. Keep it on each allocation before grouping.
            $gross=Money::toMinor($p['amount']??0,$p['currency']??'AUD');
            if (($cost['status']??'')==='confirmed' && ($cost['settlement_currency']??'')==='AUD'
                && ($cost['settlement_payment_minor']??0)>0 && $gross>0) {
                foreach ($eligible as $key) $rows[$key]['wallet_exchange']=[
                    'currency'=>'AUD','numerator'=>(int)$cost['settlement_payment_minor'],'denominator'=>$gross];
            }
            $preferred = array_values(array_filter($eligible, fn ($i) => $rows[$i]['recipient_kind'] === $cost['payer']));
            $i = $preferred[0] ?? $eligible[0] ?? null;
            if ($i === null) {
                continue;
            }
            // Only the recorded checkout-currency amount can enter receipt analytics.
            $cost['status'] ??= 'pending';
            if ($cost['status'] === 'confirmed' && (($cost['currency'] ?? null) !== $rows[$i]['currency']
                || !isset($cost['amount_minor']) || !ctype_digit((string) $cost['amount_minor']))) {
                $cost['status'] = 'pending';
                unset($cost['amount_minor']);
            }
            // Reversals can leave a zero-valued paid allocation before the
            // refunded allocation. Classify the receipt, not that arbitrary row.
            $valued = array_filter($eligible, fn ($key) => (float)$rows[$key]['amount'] > 0);
            $cost['refunded_payment'] = count($valued) > 0
                && !array_filter($valued, fn ($key) => $rows[$key]['status'] !== 'refunded');
            $rows[$i]['processing_cost'] = array_intersect_key($cost, array_flip(['status', 'payer', 'currency', 'amount_minor', 'balance_transaction_id', 'refunded_payment', 'dispute_amount_minor']));
        }

        // A missing historic cost is different from a confirmed zero. One
        // receipt can have several fee/share rows, including a reversed part.
        $unconfirmed = [];
        $confirmed = [];
        foreach ($rows as $i => $row) {
            if (($row['method'] ?? '') !== 'online' || $row['row_kind'] === 'receipt'
                || !in_array($row['status'], ['paid','refunded','disputed','chargeback'], true)
                || in_array($row['category'], ['unclassified','cancelled_uncollected'], true)
                || !empty($row['financial_context']['wallet_charge'])) continue;
            $sources = $row['source_receipt_ids'] ?? [];
            $key = $sources ? implode(',', $sources) : ($row['source_payment_id'] ?? $row['id']);
            if (isset($row['processing_cost'])) {
                $confirmed[$key] = true;
            } elseif (!isset($unconfirmed[$key]) || $row['recipient_kind'] === 'provider') {
                $unconfirmed[$key] = $i;
            }
        }
        foreach (array_diff_key($unconfirmed, $confirmed) as $i) {
            $rows[$i]['missing_gateway_cost'] = ($rows[$i]['operator'] ?? null) === 'provider'
                && ($rows[$i]['payment_type'] ?? '') !== 'deposit' && $rows[$i]['category'] !== 'event_fee' ? 'provider' : 'bookboll';
        }
        return $rows;
    }
}
