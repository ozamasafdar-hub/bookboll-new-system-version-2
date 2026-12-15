<?php

namespace App\Services;

use App\Models\{Business, BusinessWalletDebt, CustomerBookingCredit as Credit};
use App\Support\Money;
use Illuminate\Support\Collection;

/** Separate customer principal movements from company fees and advances. */
final class BookbollCreditStatement
{
    public function __construct(private CustomerBookingCredit $credits) {}

    public function append(Collection $rows, bool $pool): Collection
    {
        $lots=Credit::with(['payment.paymentRefund','payment.booking','game','request','uses.payment.booking','bankRefunds'])->get();
        $byPayment=$lots->keyBy('payment_id');
        $byUse=[];
        $byCredit=$lots->keyBy('id');
        $extra=collect();
        foreach ($lots as $credit) {
            $host=$credit->source_type==='event_earnings';
            $label=$host?'Host earnings credited':'Refund credited to customer';
            if (!$pool) {
                foreach ($credit->uses as $use) $byUse[$use->id]=[$credit,$use];
                continue;
            }
            $state=$credit->blocked_at?'On hold':($credit->available_at->isFuture()?'Pending release':
                ($this->credits->banked($credit)?'Cleared':'Awaiting settlement'));
            $extra->push($this->movement($credit,null,'issued',$label,$credit->amount_minor,$credit->created_at,$state));
            $spent=0;
            foreach ($credit->uses as $use) {
                // A released reservation was never a sale.
                if (!in_array($use->state,['spent','refund_pending','returned'],true)
                    || ($use->state==='returned' && !$use->settlement_minor)) continue;
                $part=$use->amount_minor;
                $kind=$use->booking_id?'booking':($use->payment?->source_type==='event_join'?'event':'membership');
                $extra->push($this->movement($credit,$use,'spent','Credit used for '.$kind,-$part,
                    $use->payment?->paid_at ?: $use->created_at,$use->state==='refund_pending'?'Return pending':'Completed'));
                if ($use->state==='returned') {
                    $extra->push($this->movement($credit,$use,'returned','Credit restored to customer',$part,
                        $use->updated_at,'Completed'));
                } else $spent+=$part;
            }
            // A spent loss is accounted for separately as a recovery hold.
            $card=(int)$credit->bankRefunds->whereNotIn('status',['failed','canceled'])->sum('backing_minor');
            $loss=min(max(0,$credit->amount_minor-$spent-$card),$this->credits->backingLoss($credit));
            if ($loss) $extra->push($this->movement($credit,null,'issued',$host?'Host earnings reversed':'Customer credit reversed',
                -$loss,$credit->revoked_at ?: $credit->updated_at,'Reversed'));
        }

        $advances=BusinessWalletDebt::where('type','credit_refund_advance')->get()->keyBy('id');
        $rows=$rows->map(function ($row) use ($byUse,$byPayment,$byCredit,$advances) {
            $m=$row['metadata']??[];
            [$credit,$use]=$byUse[$m['credit_use_id']??0]??[null,null];
            $type=$row['type'];
            $debt=$advances->get($m['system_fee_debt_id']??0);
            if ($type==='customer_credit_bank_refund') {
                $credit=$byCredit->get($m['credit_id']??0);
                $row['description']=$row['amount_minor']>0?'Card refund adjustment':'Refund to original card';
                $row['credit_kind']='bank';
            } elseif ($type==='credit_refund_advance' || $debt) {
                if ($debt) {
                    [$credit,$use]=$byUse[$debt->conversion['credit_use_id']??0]??[null,null];
                    $credit??=$byPayment->get($debt->conversion['payment_id']??0);
                } else $credit??=$byPayment->get($row['payment_id']);
                $row['description']=$debt?($row['amount_minor']>0?'Provider repaid Bookboll':'Provider repayment reversed'):'Bookboll covered a provider shortfall';
                $row['credit_kind']='advance';
                $row['business_id']=$m['business_id']??null;
            } elseif ($use && in_array($type,['booking_credit_income','booking_credit_return','booking_credit_fx','booking_credit_fx_return'],true)) {
                $return=str_ends_with($type,'return');
                $row['credit_kind']=$return?'returned':'spent';
                if (str_contains($type,'_fx')) $row['description']=$return?'Exchange difference reversed':'Credit exchange difference';
                else {
                    $fee=($use->payment?->financial_context['operator']??'')==='provider';
                    $row['description']=$fee?($return?'Bookboll commission reversed':'Bookboll commission on credit sale')
                        :($return?'Bookboll sale reversed':'Bookboll sale paid with credit');
                }
            } else return $row;
            return $credit ? $row+$this->links($credit,$use) : $row;
        })->concat($extra);
        $names=Business::whereIn('id',$rows->whereNotNull('credit_kind')->pluck('business_id')->filter()->unique())->pluck('name','id');
        return $rows->map(function ($row) use ($names) {
            if (!isset($row['credit_kind'])) return $row;
            $row['provider_name']=$names->get($row['business_id']??0);
            $row['checkout_search']=implode(' ',[$row['provider_name'],$row['credit_id']??'', $row['source_payment_id']??'', $row['credit_payment_id']??'']);
            return $row;
        });
    }

    private function links($credit,$use): array
    {
        $sale=$use?->payment ?? $credit->payment;
        $ctx=$sale?->financial_context??[];
        return [
            'credit_id'=>$credit->id,'customer_id'=>$credit->user_id,'source_payment_id'=>$credit->payment_id,
            'credit_payment_id'=>$use?->payment_id,'credit_source'=>$credit->source_type,
            'business_id'=>($ctx['operator']??'')==='provider'?($ctx['business_id']??null):null,
            'booking_id'=>$sale?->booking_id,'booking_ref'=>$sale?->booking?->booking_id,'member_id'=>$ctx['member_id']??null,
            'provider_share_minor'=>$use && ($ctx['operator']??'')==='provider' ? $use->settlement_minor-$use->settlement_fee_minor : null,
            'sale_fee_minor'=>$use?->settlement_fee_minor,'sale_minor'=>$use?->settlement_minor,
        ];
    }

    private function movement($credit,$use,string $kind,string $label,int $amount,$date,string $state): array
    {
        $sale=$use?->payment ?? $credit->payment;
        $currency=$credit->native_currency ?: $credit->currency;
        $original=$use?->native_amount_minor ?? ($use?$use->amount_minor:($credit->native_amount_minor??$credit->amount_minor));
        return $this->links($credit,$use)+[
            'key'=>'credit:'.$credit->id.':'.($use?->id??0).':'.($kind==='returned'?'2':'1').':'.$kind.':'.($amount<0?'out':'in'),
            'type'=>'credit_backing','credit_kind'=>$kind,'description'=>$label,
            'payment_id'=>$sale?->id,'payment_ref'=>$sale?->payment_id,'channel'=>$sale?->financial_context['channel']??null,
            'amount_minor'=>$amount,'currency'=>'AUD','created_at'=>$date,'state'=>$state,'under_process_minor'=>0,
            'statement_conversion'=>['currency'=>$currency,'factor'=>Money::factor($currency),'originalMinor'=>$original,'audMinor'=>$use?->amount_minor??$credit->amount_minor],
            'original_earnings_minor'=>$amount<0 && !$use ? null : ($amount<0?-$original:$original),
        ];
    }
}
