<?php
namespace App\Support;

/** Split an event receipt once: platform earnings and a customer credit liability. */
final class EventPaymentAllocation
{
    public static function expand(array $row): array
    {
        if (($row['source_type']??'')!=='event_join') return [$row];
        $c=$row['financial_context']??[];
        $gross=Money::toMinor($row['amount'],$row['currency']);
        $fee=$c['platform_fee_minor']??null; $credit=$c['host_credit_minor']??null;
        if (!is_int($fee) || !is_int($credit) || $fee<0 || $credit<0 || $fee+$credit!==$gross) {
            return [array_merge($row,['category'=>'unclassified','recipient_kind'=>'unknown','review_reason'=>'Event payment allocation does not match its receipt.'])];
        }
        $parts=[['platform',$fee,'event_fee','bookboll','Bookboll event fee']];
        if ($credit) $parts[]=['host_credit',$credit,'event_host_credit','customer','Host booking credit'];
        return array_map(fn($part)=>array_merge($row,[
            'id'=>$row['id'].':'.$part[0],'source_payment_id'=>$row['id'],'source_receipt_ids'=>[$row['id']],
            'receipt_amount'=>$row['amount'],'amount'=>Money::toMajor($part[1],$row['currency']),
            'category'=>$part[2],'recipient_kind'=>$part[3],'recipient_label'=>$part[4],
            'fee_rate'=>$c['event_fee_rate']??null,'review_reason'=>null,'row_kind'=>'allocation',
        ]),$parts);
    }
}
