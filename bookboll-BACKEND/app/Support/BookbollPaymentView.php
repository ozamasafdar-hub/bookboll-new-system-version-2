<?php
namespace App\Support;

/** Company earnings over the same receipt allocations used by the provider view. */
final class BookbollPaymentView
{
    public static function decorate(array $entry): array
    {
        $parts = $entry['allocations'] ?? (isset($entry['bookings'])
            ? array_merge([], ...array_column($entry['bookings'], 'allocations')) : [$entry]);
        $totals = new PaymentReportTotals;
        $review = false; $pending = 0; $pendingCost = 0;
        foreach ($parts as $part) {
            $totals->add($part);
            $review = $review || $part['category'] === 'unclassified';
            if ($part['recipient_kind'] === 'bookboll' && $part['status'] === 'pending') {
                $pending += Money::toMinor($part['amount'], $entry['currency']);
            }
            if (($part['processing_cost']['payer'] ?? '') === 'bookboll'
                && ($part['processing_cost']['status'] ?? '') !== 'confirmed') $pendingCost++;
        }
        $summary = $totals->result()[0] ?? [];
        return $entry + ['bookboll_net_amount'=>$review ? null : ($summary['bookboll_net_received'] ?? $summary['bookboll_received'] ?? 0),
            'bookboll_pending_amount'=>$review ? null : Money::toMajor($pending, $entry['currency']),
            'bookboll_processing_pending'=>$pendingCost,
            'bookboll_wallet_net_estimate'=>$review?null:PaymentWalletEstimate::forRows($parts,'bookboll')];
    }
}
