<?php

namespace App\Support;

/** Attach a cost once, without changing the conserving customer receipt allocations. */
final class ProcessingCostReport
{
    public static function apply(array $rows, array $payments): array
    {
        foreach ($rows as &$row) {
            unset($row['processing_cost']);
        }
        unset($row);
        foreach ($payments as $p) {
            $cost = $p['processing_cost'] ?? null;
            if (is_string($cost)) {
                $cost = json_decode($cost, true);
            }
            if (! $cost) {
                continue;
            }
            $eligible = array_keys(array_filter($rows, fn ($r) => (string) ($r['source_payment_id'] ?? $r['id']) === (string) $p['id']
                && $r['row_kind'] !== 'receipt' && ! in_array($r['category'], ['unclassified', 'cancelled_uncollected'], true)));
            if (!$eligible) {
                // Older receipts store the two allocations as separate payment records.
                $eligible = array_keys(array_filter($rows, fn ($r) => count($r['source_receipt_ids'] ?? []) === 1
                    && (int)$r['source_receipt_ids'][0] === (int)$p['id'] && $r['method'] === 'online'
                    && $r['row_kind'] !== 'receipt' && !in_array($r['category'], ['unclassified', 'cancelled_uncollected'], true)));
            }
            $preferred = array_values(array_filter($eligible, fn ($i) => $rows[$i]['recipient_kind'] === $cost['payer']));
            $i = $preferred[0] ?? $eligible[0] ?? null;
            if ($i === null) {
                continue;
            }
            $rows[$i]['processing_cost'] = array_intersect_key($cost, array_flip(['status', 'payer', 'currency', 'amount_minor', 'balance_transaction_id']));
        }

        return $rows;
    }
}
