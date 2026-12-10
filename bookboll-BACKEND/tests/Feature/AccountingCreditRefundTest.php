<?php

use App\Services\Accounting\{Journal,CapturePosting,SettlementPosting,CreditRefundPosting,BookingCreditPosting,RefundPosting,PayoutPosting};
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:']); DB::purge('sqlite');
    (require database_path('migrations/2026_12_06_130000_create_accounting_shadow_journal.php'))->up();
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-07T12:00:00Z'));
    $this->journal=new Journal; $this->scope=$this->journal->scope('testing','bookboll','acct_credit_refund');
    $this->movement=['id'=>'txn_credit_refund','charge_id'=>'ch_credit_refund','currency'=>'AUD','location'=>'stripe:acct_credit_refund',
        'gross_minor'=>4000,'fee_minor'=>0,'net_minor'=>4000,'occurred_at'=>'2026-12-01T00:00:00Z'];
    $this->receipt=['id'=>'payment:1','operator'=>'bookboll','fee_payer'=>'bookboll','gross_minor'=>4000,'company_minor'=>4000,'processing_minor'=>0,'original_currency'=>'QAR','original_gross_minor'=>10000];
    $this->capture=(new CapturePosting($this->journal))->post($this->scope,$this->movement,[$this->receipt]);
    $settle=new SettlementPosting($this->journal);
    $settle->available($this->scope,$this->capture,['id'=>'txn_credit_refund','status'=>'available','currency'=>'AUD','available_on'=>'2026-12-02T00:00:00Z']);
    $departure=$settle->depart($this->scope,['id'=>'po_credit_refund','automatic'=>true,'status'=>'paid','reconciliation_status'=>'completed','currency'=>'AUD','amount_minor'=>4000,'balance_transaction_ids'=>['txn_credit_refund'],'created_at'=>'2026-12-02T09:00:00Z'],[$this->capture]);
    $settle->arrive($this->scope,$departure,['stripe_payout_id'=>'po_credit_refund','stripe_status'=>'paid','currency'=>'AUD','amount_minor'=>4000,'matched'=>true,'statement_id'=>'wise:refund','wise_location'=>'wise:1','received_at'=>'2026-12-03T00:00:00Z']);
    $this->request=['id'=>'refund-credit:1','capture_event_id'=>$this->capture,'receipt_id'=>'payment:1','original_minor'=>10000,'company_minor'=>4000,
        'customer_id'=>52,'customer_agreed'=>true,'actor'=>'user:52','reason'=>'Eligible customer cancellation','occurred_at'=>'2026-12-04T00:00:00Z'];
});
afterEach(fn()=>DB::disconnect('sqlite'));

it('issues a guaranteed refund with no company cash and no invented bank balance',function(){
    $scope=$this->journal->scope('testing','bookboll','acct_guaranteed');
    $movement=array_replace($this->movement,['id'=>'txn_guaranteed','charge_id'=>'ch_guaranteed','location'=>'stripe:acct_guaranteed','gross_minor'=>1000,'fee_minor'=>50,'net_minor'=>950]);
    $receipt=['id'=>'payment:guaranteed','operator'=>'provider','business_id'=>9,'fee_payer'=>'provider','gross_minor'=>1000,'company_minor'=>100,'processing_minor'=>50,'original_currency'=>'CAD','original_gross_minor'=>1000];
    $capture=(new CapturePosting($this->journal))->post($scope,$movement,[$receipt]);
    $request=array_replace($this->request,['id'=>'guaranteed-refund','capture_event_id'=>$capture,'receipt_id'=>$receipt['id'],'original_minor'=>1000,'company_minor'=>100,'reserve_policy'=>'bookboll_guarantee_v2','provider_advance_minor'=>50]);
    $service=new CreditRefundPosting($this->journal);$event=$service->post($scope,$request);
    expect($service->post($scope,$request))->toBe($event)
        ->and($this->journal->balance($scope,'A_WISE','treasury','AUD'))->toBe(0)
        ->and($this->journal->balance($scope,'D_PROVIDER','provider:9','AUD'))->toBe(50)
        ->and($this->journal->balance($scope,'L_CUSTOMER_CREDIT','customer:52','AUD'))->toBe(-1000);
    $spend=new BookingCreditPosting($this->journal);
    $use=['id'=>'guaranteed-spend','capture_event_id'=>$capture,'credit_refund_event_id'=>$event,'source_receipt_id'=>$receipt['id'],'currency'=>'AUD','amount_minor'=>1000,'tender_aud_minor'=>1100,'company_minor'=>110,'operator'=>'provider','business_id'=>17,'occurred_at'=>'2026-12-05T00:00:00Z'];
    $id=$spend->spend($scope,$use);
    expect($spend->spend($scope,$use))->toBe($id)
        ->and($this->journal->balance($scope,'A_WISE','treasury','AUD'))->toBe(0)
        ->and($this->journal->balance($scope,'L_PROVIDER_PENDING','provider:17','AUD'))->toBe(-990)
        ->and($this->journal->balance($scope,'L_PROVIDER_AVAILABLE','provider:17','AUD'))->toBe(0);
    $proof=['state'=>'returned','occurred_at'=>'2026-12-06T00:00:00Z'];
    $returned=$spend->returnCredit($scope,$use['id'],$proof);
    expect($spend->returnCredit($scope,$use['id'],$proof))->toBe($returned)
        ->and($this->journal->balance($scope,'L_CUSTOMER_CREDIT','customer:52','AUD'))->toBe(-1000)
        ->and($this->journal->balance($scope,'L_PROVIDER_PENDING','provider:17','AUD'))->toBe(0);
});

it('carries pending receipt backing through credit spending, cancellation and eventual bank release',function(){
    $scope=$this->journal->scope('testing','bookboll','acct_pending_reserve');
    $movement=array_replace($this->movement,['id'=>'txn_pending_reserve','charge_id'=>'ch_pending_reserve','location'=>'stripe:acct_pending_reserve']);
    $receipt=array_replace($this->receipt,['operator'=>'provider','business_id'=>9,'company_minor'=>400,'fee_payer'=>'provider']);
    $capture=(new CapturePosting($this->journal))->post($scope,$movement,[$receipt]);
    $request=array_replace($this->request,['capture_event_id'=>$capture,'company_minor'=>400,'reserve_policy'=>'receipt_reserve_v1']);
    $refund=(new CreditRefundPosting($this->journal))->post($scope,$request);
    $use=['id'=>'pending-use:1','capture_event_id'=>$capture,'credit_refund_event_id'=>$refund,'source_receipt_id'=>'payment:1',
        'currency'=>'AUD','amount_minor'=>4000,'company_minor'=>400,'operator'=>'provider','business_id'=>17,'occurred_at'=>'2026-12-05T00:00:00Z'];
    $spend=new BookingCreditPosting($this->journal);$id=$spend->spend($scope,$use);
    expect($spend->spend($scope,$use))->toBe($id)
        ->and($this->journal->balance($scope,'L_PROVIDER_PENDING','provider:9','AUD'))->toBe(0)
        ->and($this->journal->balance($scope,'L_PROVIDER_PENDING','provider:17','AUD'))->toBe(-3600)
        ->and($this->journal->balance($scope,'L_PROVIDER_AVAILABLE','provider:17','AUD'))->toBe(0)
        ->and($this->journal->balance($scope,'A_WISE','treasury','AUD'))->toBe(0);
    $proof=['state'=>'returned','occurred_at'=>'2026-12-05T01:00:00Z'];
    $returned=$spend->returnCredit($scope,$use['id'],$proof);
    expect($spend->returnCredit($scope,$use['id'],$proof))->toBe($returned)
        ->and($this->journal->balance($scope,'L_CUSTOMER_CREDIT','customer:52','AUD'))->toBe(-4000);
    $spend->spend($scope,array_replace($use,['id'=>'pending-use:2']));
    $settle=new SettlementPosting($this->journal);
    $settle->available($scope,$capture,['id'=>$movement['id'],'status'=>'available','currency'=>'AUD','available_on'=>'2026-12-06T00:00:00Z']);
    $departure=$settle->depart($scope,['id'=>'po_pending_reserve','automatic'=>true,'status'=>'paid','reconciliation_status'=>'completed','currency'=>'AUD','amount_minor'=>4000,'balance_transaction_ids'=>[$movement['id']],'created_at'=>'2026-12-06T01:00:00Z'],[$capture]);
    $bank=['stripe_payout_id'=>'po_pending_reserve','stripe_status'=>'paid','currency'=>'AUD','amount_minor'=>4000,'matched'=>true,'statement_id'=>'wise:pending-reserve','wise_location'=>'wise:1','received_at'=>'2026-12-06T02:00:00Z'];
    $settle->arrive($scope,$departure,$bank);$settle->arrive($scope,$departure,$bank);
    expect($this->journal->balance($scope,'L_PROVIDER_PENDING','provider:17','AUD'))->toBe(0)
        ->and($this->journal->balance($scope,'L_PROVIDER_AVAILABLE','provider:17','AUD'))->toBe(-3600)
        ->and($this->journal->balance($scope,'A_WISE','treasury','AUD'))->toBe(4000);
});

it('moves refund ownership once without changing cash, then spends and restores the same AUD',function(){
    $service=new CreditRefundPosting($this->journal);$event=$service->post($this->scope,$this->request);
    expect($service->post($this->scope,$this->request))->toBe($event)
        ->and($this->journal->balance($this->scope,'A_WISE','treasury','AUD'))->toBe(4000)
        ->and($this->journal->balance($this->scope,'L_CUSTOMER_CREDIT','customer:52','AUD'))->toBe(-4000)
        ->and((new PayoutPosting($this->journal))->creditFunding($this->scope)['company'])->toBe(0);
    $spend=new BookingCreditPosting($this->journal);
    $use=['id'=>'use:1','capture_event_id'=>$this->capture,'credit_refund_event_id'=>$event,'source_receipt_id'=>'payment:1',
        'currency'=>'AUD','amount_minor'=>4000,'company_minor'=>400,'operator'=>'provider','business_id'=>17,'occurred_at'=>'2026-12-05T00:00:00Z'];
    $spend->spend($this->scope,$use);
    expect($this->journal->balance($this->scope,'L_PROVIDER_AVAILABLE','provider:17','AUD'))->toBe(-3600)
        ->and($this->journal->balance($this->scope,'A_WISE','treasury','AUD'))->toBe(4000);
    $spend->returnCredit($this->scope,'use:1',['state'=>'returned','occurred_at'=>'2026-12-06T00:00:00Z']);
    expect($this->journal->balance($this->scope,'L_CUSTOMER_CREDIT','customer:52','AUD'))->toBe(-4000)
        ->and($this->journal->balance($this->scope,'L_PROVIDER_AVAILABLE','provider:17','AUD'))->toBe(0);
    expect(fn()=>(new RefundPosting($this->journal))->settle($this->scope,$this->request['id'],[]))->toThrow(DomainException::class,'also be settled');
    expect(fn()=>(new RefundPosting($this->journal))->authorize($this->scope,array_replace($this->request,['id'=>'second-refund'])))->toThrow(DomainException::class,'Overlapping');
});

it('blocks consent omissions and payout-reserved funds without posting a refund',function(){
    $service=new CreditRefundPosting($this->journal);
    expect(fn()=>$service->post($this->scope,array_replace($this->request,['customer_agreed'=>false])))->toThrow(DomainException::class,'agreement');
    $this->journal->post($this->scope,['movement_id'=>'reserve','purpose'=>'payout_reserved','allocation_id'=>'company','actor'=>'test','reason'=>'Reserve bank funds','occurred_at'=>'2026-12-03T01:00:00Z','source'=>[]],[
        ['account'=>'A_WISE','owner'=>'treasury','currency'=>'AUD','location'=>'wise:1','side'=>'credit','amount_minor'=>4000],
        ['account'=>'A_WISE_RESERVE','owner'=>'treasury','currency'=>'AUD','location'=>'wise:1','side'=>'debit','amount_minor'=>4000],
    ]);
    expect(fn()=>$service->post($this->scope,$this->request))->toThrow(DomainException::class,'Cleared owner funds');
    expect(DB::table('accounting_events')->where('purpose','refund_authorized')->count())->toBe(0);
});

it('balances native-credit FX gains and losses against company funds without new cash',function(int $target){
    $event=(new CreditRefundPosting($this->journal))->post($this->scope,$this->request);
    $this->journal->post($this->scope,['movement_id'=>'company-funding','purpose'=>'funding','allocation_id'=>'company','actor'=>'test','reason'=>'Verified company funding fixture','occurred_at'=>'2026-12-04T01:00:00Z','source'=>[]],[
        ['account'=>'A_WISE','owner'=>'treasury','currency'=>'AUD','location'=>'wise:1','side'=>'debit','amount_minor'=>1000],
        ['account'=>'L_COMPANY_DEFERRED','owner'=>'company','currency'=>'AUD','location'=>'wise:1','side'=>'credit','amount_minor'=>1000],
    ]);
    $company=intdiv($target,10);$spend=new BookingCreditPosting($this->journal);
    $use=['id'=>'native-use','capture_event_id'=>$this->capture,'credit_refund_event_id'=>$event,'source_receipt_id'=>'payment:1',
        'currency'=>'AUD','amount_minor'=>2000,'tender_aud_minor'=>$target,'company_minor'=>$company,'operator'=>'provider','business_id'=>17,'occurred_at'=>'2026-12-05T00:00:00Z'];
    $id=$spend->spend($this->scope,$use);expect($spend->spend($this->scope,$use))->toBe($id);
    expect($this->journal->balance($this->scope,'A_WISE','treasury','AUD'))->toBe(5000)
        ->and($this->journal->balance($this->scope,'L_CUSTOMER_CREDIT','customer:52','AUD'))->toBe(-2000)
        ->and($this->journal->balance($this->scope,'L_PROVIDER_AVAILABLE','provider:17','AUD'))->toBe(-($target-$company))
        ->and($this->journal->balance($this->scope,'L_COMPANY_DEFERRED','company','AUD'))->toBe(-(1000+$company-($target-2000)));
    $proof=['state'=>'returned','occurred_at'=>'2026-12-06T00:00:00Z'];$returned=$spend->returnCredit($this->scope,'native-use',$proof);
    expect($spend->returnCredit($this->scope,'native-use',$proof))->toBe($returned);
    expect($this->journal->balance($this->scope,'L_CUSTOMER_CREDIT','customer:52','AUD'))->toBe(-4000)
        ->and($this->journal->balance($this->scope,'L_COMPANY_DEFERRED','company','AUD'))->toBe(-1000)
        ->and($this->journal->balance($this->scope,'L_PROVIDER_AVAILABLE','provider:17','AUD'))->toBe(0);
})->with([1900,2100]);


it('backs a processing advance with company cash and records a recoverable debt only once',function(){
    $movement=array_replace($this->movement,['id'=>'txn_advance','charge_id'=>'ch_advance','gross_minor'=>1000,'fee_minor'=>50,'net_minor'=>950]);
    $receipt=['id'=>'payment:advance','operator'=>'provider','business_id'=>9,'fee_payer'=>'provider','gross_minor'=>1000,'company_minor'=>100,'processing_minor'=>50,'original_currency'=>'QAR','original_gross_minor'=>2500];
    $capture=(new CapturePosting($this->journal))->post($this->scope,$movement,[$receipt]);
    $request=array_replace($this->request,['id'=>'refund:advance','capture_event_id'=>$capture,'receipt_id'=>$receipt['id'],'original_minor'=>2500,'company_minor'=>100,'reserve_policy'=>'receipt_reserve_v1']);
    $service=new CreditRefundPosting($this->journal);
    expect(fn()=>$service->post($this->scope,$request))->toThrow(DomainException::class,'Cleared owner funds');
    expect(fn()=>$service->post($this->scope,$request+['processing_advance_minor'=>51]))->toThrow(DomainException::class,'original provider processing');
    $request['processing_advance_minor']=50;
    $id=$service->post($this->scope,$request);
    expect($service->post($this->scope,$request))->toBe($id)
        ->and($this->journal->balance($this->scope,'D_PROVIDER','provider:9','AUD'))->toBe(50)
        ->and($this->journal->balance($this->scope,'L_CUSTOMER_CREDIT','customer:52','AUD'))->toBe(-1000)
        ->and(DB::table('accounting_debts')->where('debt_key','credit-advance:refund:advance')->count())->toBe(1);
});

it('keeps the original platform fee when a provider issues guaranteed credit',function(){
    $scope=$this->journal->scope('testing','bookboll','acct_retained');
    $movement=array_replace($this->movement,['id'=>'txn_retained','location'=>'stripe:acct_retained','charge_id'=>'ch_retained','gross_minor'=>1000,'fee_minor'=>50,'net_minor'=>950]);
    $receipt=['id'=>'payment:retained','operator'=>'provider','business_id'=>9,'fee_payer'=>'provider','gross_minor'=>1000,'company_minor'=>100,'processing_minor'=>50,'original_currency'=>'CAD','original_gross_minor'=>1000];
    $capture=(new CapturePosting($this->journal))->post($scope,$movement,[$receipt]);
    $request=array_replace($this->request,['id'=>'retained-refund','capture_event_id'=>$capture,'receipt_id'=>$receipt['id'],'original_minor'=>1000,'company_minor'=>0,'retain_platform_fee'=>true,'reserve_policy'=>'bookboll_guarantee_v2','provider_advance_minor'=>150]);
    $service=new CreditRefundPosting($this->journal);$event=$service->post($scope,$request);
    expect($service->post($scope,$request))->toBe($event)
        ->and($this->journal->balance($scope,'D_PROVIDER','provider:9','AUD'))->toBe(150)
        ->and($this->journal->balance($scope,'L_CUSTOMER_CREDIT','customer:52','AUD'))->toBe(-1000);
});
