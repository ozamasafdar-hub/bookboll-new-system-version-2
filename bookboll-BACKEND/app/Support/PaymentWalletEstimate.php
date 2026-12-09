<?php
namespace App\Support;

/** Display estimate only. Wallet ledger amounts remain authoritative. */
final class PaymentWalletEstimate
{
    public static function forRows(array $rows, string $recipient): ?array
    {
        $sum=0; $found=false;
        foreach ($rows as $row) {
            if (($row['category']??'')==='unclassified') return null;
            $totals=new PaymentReportTotals; $totals->add($row);
            $summary=$totals->result()[0]??[];
            $major=$recipient==='provider'?($summary['provider_received']??0)
                :($summary['bookboll_net_received']??$summary['bookboll_received']??0);
            $minor=Money::toMinor($major,$row['currency']);
            $rate=$row['wallet_exchange']??null;
            if (!$rate) { if ($minor) return null; continue; }
            $found=true;
            $sum+=$minor*$rate['numerator']/$rate['denominator'];
        }
        return $found?['currency'=>'AUD','amount'=>Money::toMajor((int)round($sum),'AUD')]:null;
    }
}
