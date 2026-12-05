<?php

namespace App\Support;

/** Keep original receipts and fee allocations; expose reversed portions separately. */
final class ProcessorReversalRows
{
    public static function expand(array $row): array
    {
        $a = $row['processor_adjustment'] ?? null;
        if (! is_array($a) || empty($a['loss_minor']) || $row['status'] !== 'paid' || $row['row_kind'] === 'receipt') {
            return [$row];
        }
        $owned=($row['operator']??'')==='bookboll';
        if (!isset($a['state']) || (!$owned && !isset($a['fee_loss_minor'], $a['provider_loss_minor']))) {
            $row['category'] = 'unclassified';
            $row['review_reason'] = 'The processor recorded a reversal without a verified fee and provider split.';
            return [$row];
        }
        $loss = (int) ($owned ? $a['loss_minor'] : ($row['recipient_kind'] === 'bookboll' ? $a['fee_loss_minor'] : $a['provider_loss_minor']));
        $amount = Money::toMinor($row['amount'], $row['currency']);
        $loss = min($amount, max(0, $loss));
        if (! $loss) {
            return [$row];
        }
        $reversed = array_merge($row, ['id' => $row['id'].':reversed', 'source_payment_id' => $row['source_payment_id'] ?? $row['id'],
            'amount' => Money::toMajor($loss, $row['currency']), 'status' => $a['state'], 'processor_reversal' => true]);
        $row['amount'] = Money::toMajor($amount - $loss, $row['currency']);
        if ($owned && $amount > 0 && !empty($row['owned_allocations'])) {
            // These are internal reporting buckets, both owned by Bookboll.
            // Preserve their saved proportions without inventing a provider share.
            $cursor=0;
            foreach ($row['owned_allocations'] as $i=>$allocation) {
                $part=intdiv(($cursor+(int)$allocation['amount_minor'])*$loss,$amount)-intdiv($cursor*$loss,$amount);
                $cursor+=(int)$allocation['amount_minor'];
                $reversed['owned_allocations'][$i]['amount_minor']=$part;
                $row['owned_allocations'][$i]['amount_minor']-=$part;
            }
        }

        return [$row, $reversed];
    }
}
