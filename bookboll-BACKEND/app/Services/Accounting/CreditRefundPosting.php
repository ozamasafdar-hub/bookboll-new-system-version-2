<?php

namespace App\Services\Accounting;

use DomainException;
use Illuminate\Support\Facades\DB;

/** Shadow-only ownership conversion. No external cash movement or new income. */
final class CreditRefundPosting
{
    public function __construct(private Journal $journal) {}

    public function post(int $scope, array $request): int
    {
        return $this->journal->locked($scope, function () use ($scope, $request) {
            $old=DB::table('accounting_events')->where('scope_id',$scope)->where('movement_id',$request['id'])->where('purpose','refund_credit_issued')->first();
            if ($old) {
                if (Journal::canonical(json_decode($old->source,true)['request'])!==Journal::canonical($request)) throw new DomainException('Credit refund evidence changed.');
                return (int)$old->id;
            }
            if (($request['customer_agreed']??false)!==true || !is_int($request['customer_id']??null) || $request['customer_id']<=0) throw new DomainException('Recorded customer agreement required.');
            $capture=DB::table('accounting_events')->where('scope_id',$scope)->where('id',$request['capture_event_id'])->where('purpose','capture_and_processing')->first();
            $source=$capture?json_decode($capture->source,true):[];
            $r=collect($source['receipts']??[])->firstWhere('id',$request['receipt_id']);
            if (!$r || !in_array($r['operator'],['provider','bookboll','event_host'],true)) throw new DomainException('Verified refundable receipt required.');
            $m=$source['movement'];
            $banked=DB::table('accounting_evidence')->where('scope_id',$scope)->where('source_id','banked:'.$m['id'])->exists();
            $guaranteed=($request['reserve_policy']??'')==='bookboll_guarantee_v2';
            $reserve=$guaranteed || ($request['reserve_policy']??'')==='receipt_reserve_v1';
            if (!$banked && !$reserve) throw new DomainException('Credit refund backing must be confirmed in Wise.');
            // This adapter accepts the complete saved receipt; partial items need their own reviewed allocation.
            $company=$r['operator']==='bookboll'?$r['gross_minor']:(!empty($request['retain_platform_fee']) && $r['operator']==='provider'?0:$r['company_minor']);
            $provider=$r['gross_minor']-$company;
            $host=$r['operator']==='event_host'?$provider:0;
            if ($host && $host>max(0,-$this->journal->balance($scope,'L_CUSTOMER_CREDIT','customer:'.$r['host_customer_id'],$m['currency'],$r['id']))) throw new DomainException('Host credit is already spent or reserved.');
            if ($host) $provider=0;
            if (($request['original_minor']??null)!==$r['original_gross_minor'] || ($request['company_minor']??null)!==$company) throw new DomainException('Exact original refund allocation required.');
            $owner='provider:'.($r['business_id']??'');
            $capacity=(new PayoutPosting($this->journal))->creditFunding($scope);
            $pendingProvider=$banked?0:min($provider,max(0,-$this->journal->balance($scope,'L_PROVIDER_PENDING',$owner,$m['currency'],$r['id'])));
            $pendingCompany=$banked?0:max(0,$company-($r['fee_payer']==='bookboll'?$r['processing_minor']:0));
            $advance=$guaranteed?($request['provider_advance_minor']??0):($request['processing_advance_minor']??0);
            if (!is_int($advance) || $advance<0 || ($advance && ($r['operator']!=='provider' || ($guaranteed?$advance>$provider:($r['fee_payer']!=='provider' || $advance>$r['processing_minor']))))) throw new DomainException('Only the original provider processing cost may be advanced, or its verified principal under a Bookboll guarantee.');
            if (!$guaranteed && ($provider-$pendingProvider-$advance>max(0,-$this->journal->balance($scope,'L_PROVIDER_AVAILABLE',$owner,$m['currency']))
                || $company-$pendingCompany+$advance>$capacity['company'] || $r['gross_minor']-$pendingProvider-$pendingCompany>$capacity['unreserved']+$host
                || $company>max(0,-$this->journal->balance($scope,'L_COMPANY_DEFERRED','company',$m['currency'])))) throw new DomainException('Cleared owner funds must cover the credit refund.');
            // Reuse the same entitlement guard as cash refunds, then transfer its liability.
            $auth=(new RefundPosting($this->journal))->authorize($scope,$request);
            $lines=DB::table('accounting_lines')->where('event_id',$auth)->get();
            if ($lines->where('account','D_PROVIDER')->sum('amount_minor')>$advance
                || $lines->contains(fn($l)=>in_array($l->account,$reserve?['D_CUSTOMER_CREDIT']:['D_CUSTOMER_CREDIT','L_PROVIDER_PENDING'],true))) throw new DomainException('Unfunded debt requires admin review before issuing credit.');
            $base=['currency'=>$m['currency'],'lot'=>$r['id'],'location'=>$banked?'credit:banked':'credit:pending','amount_minor'=>$r['gross_minor']];
            $id=$this->journal->post($scope,['movement_id'=>$request['id'],'purpose'=>'refund_credit_issued','allocation_id'=>$r['id'],
                'actor'=>$request['actor'],'reason'=>'Refund transferred to customer credit with agreement','occurred_at'=>$request['occurred_at'],
                'source'=>['request'=>$request,'authorization_id'=>$auth,'customer_owner'=>'customer:'.$request['customer_id']]],[
                    ['account'=>'L_REFUND','owner'=>'customer','side'=>'debit']+$base,
                    ['account'=>'L_CUSTOMER_CREDIT','owner'=>'customer:'.$request['customer_id'],'side'=>'credit']+$base,
                ]);
            $debt=(int)$lines->where('account','D_PROVIDER')->sum('amount_minor');
            if($debt) DB::table('accounting_debts')->insert(['scope_id'=>$scope,'debt_key'=>'credit-advance:'.$request['id'],
                'owner'=>$owner,'currency'=>$m['currency'],'amount_minor'=>$debt,'provisional'=>false,
                'due_at'=>\Carbon\CarbonImmutable::parse($request['occurred_at'])->utc(),'event_id'=>$id]);
            return $id;
        });
    }
}
