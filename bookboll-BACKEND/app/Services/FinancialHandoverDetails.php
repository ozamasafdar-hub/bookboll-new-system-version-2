<?php
namespace App\Services;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/** Only call for lot IDs from the already-authorized wallet's entries. Never widens payment reporting. */
final class FinancialHandoverDetails
{
    public function forLots(array $ids): array
    {
        if(!$ids)return [];
        return DB::table('financial_handover_lots as lot')->join('venue_financial_handovers as handover','handover.id','=','lot.handover_id')
            ->leftJoin('businesses as source','source.id','=','lot.source_business_id')->leftJoin('businesses as target','target.id','=','lot.target_business_id')
            ->whereIn('lot.id',$ids)->get(['lot.*','handover.reference','handover.candidate','source.name as source_name','target.name as target_name'])
            ->mapWithKeys(function($lot){
                $evidence=json_decode($lot->evidence,true);$original=$evidence['original_payment'];$candidate=json_decode($lot->candidate,true);
                $scope=collect($candidate['contracts'])->firstWhere('contract_id',$lot->contract_id);
                $from=$lot->source_name??'Bookboll';$to=$lot->target_name??'Bookboll';
                $cost=$original['processing_cost']??[];if(is_string($cost))$cost=json_decode($cost,true);
                return [$lot->id=>['reference'=>$lot->reference,'payment_reference'=>$original['payment_id']?:'PAY-'.str_pad((string)$lot->payment_id,6,'0',STR_PAD_LEFT),
                    'from_name'=>$from,'to_name'=>$to,'currency'=>$lot->currency,
                    'original_currency'=>$original['currency'],'original_minor'=>Money::toMinor($original['amount'],$original['currency']),'original_factor'=>Money::factor($original['currency']),
                    'transferred_minor'=>(int)$evidence['original_amounts']['target'],'current_entitlement_minor'=>(int)$lot->amount_minor,
                    'refunds'=>!empty($scope['obligations']['refunds']),'disputes'=>!empty($scope['obligations']['disputes']),
                    'future_collections'=>!empty($scope['obligations']['future_collections']),
                    'cost_payer'=>($cost['payer']??'')==='bookboll'?'Bookboll':($lot->source_business_id&&$lot->cost_responsibility==='assignee'?$to:$from)]];
            })->all();
    }
}
