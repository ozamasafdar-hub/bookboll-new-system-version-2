<?php
namespace App\Services\Accounting;

use Illuminate\Support\Facades\DB;

/** A redeemed refund keeps its original cash source even when its provider changes. */
final class CreditReserveRelease
{
    public function __construct(private Journal $journal) {}

    public function release(int $scope, array $movements, array $bank): array
    {
        $released=[];
        foreach (DB::table('accounting_events')->where('scope_id',$scope)->where('purpose','capture_and_processing')->get() as $capture) {
            $source=json_decode($capture->source,true);
            if (!in_array($source['movement']['id'],$movements,true)) continue;
            if (!DB::table('accounting_evidence')->where('scope_id',$scope)->where('source_id','banked:'.$source['movement']['id'])->exists()) continue;
            foreach ($source['receipts'] as $receipt) {
                $currency=$source['movement']['currency'];
                $owners=DB::table('accounting_lines as l')->join('accounting_events as e','e.id','=','l.event_id')
                    ->where('e.scope_id',$scope)->where('l.lot',$receipt['id'])->where('l.account','L_PROVIDER_PENDING')
                    ->where('l.location','credit:pending')->where('l.currency',$currency)->distinct()->pluck('l.owner');
                foreach ($owners as $owner) {
                    $creditPending=(int)DB::table('accounting_lines as l')->join('accounting_events as e','e.id','=','l.event_id')
                        ->where('e.scope_id',$scope)->where('l.lot',$receipt['id'])->where('l.account','L_PROVIDER_PENDING')
                        ->where('l.owner',$owner)->where('l.currency',$currency)->where('l.location','credit:pending')
                        ->selectRaw("COALESCE(SUM(CASE WHEN l.side='credit' THEN l.amount_minor ELSE -l.amount_minor END),0) AS amount")->value('amount');
                    $pending=max(0,min($creditPending,-$this->journal->balance($scope,'L_PROVIDER_PENDING',$owner,$currency,$receipt['id'])));
                    if (!$pending) continue;
                    $base=['currency'=>$currency,'owner'=>$owner,'lot'=>$receipt['id'],'amount_minor'=>$pending];
                    $released[]=$this->journal->post($scope,[
                        'movement_id'=>$bank['stripe_payout_id'],'purpose'=>'customer_credit_release','allocation_id'=>$receipt['id'].':'.$owner,
                        'actor'=>'system:settlement','reason'=>'Redeemed customer reserve cleared to its receiving provider',
                        'occurred_at'=>$bank['received_at'],'source'=>['source_receipt'=>$receipt['id'],'owner'=>$owner,'amount_minor'=>$pending]],[
                        ['account'=>'L_PROVIDER_PENDING','side'=>'debit','location'=>'credit:pending']+$base,
                        ['account'=>'L_PROVIDER_AVAILABLE','side'=>'credit','location'=>$bank['wise_location']]+$base,
                    ]);
                }
            }
        }
        return $released;
    }
}
