<?php
use App\Support\{PaymentWalletEstimate,ProcessingCostReport};
function estimateRows(int $id,int $aud): array {
    $common=['source_payment_id'=>$id,'row_kind'=>'allocation','currency'=>'QAR','operator'=>'provider','channel'=>'marketplace','source'=>'venue','method'=>'online','status'=>'paid'];
    $rows=[['id'=>$id.'fee','amount'=>10,'recipient_kind'=>'bookboll','category'=>'provider_booking_fee']+$common,
        ['id'=>$id.'share','amount'=>90,'recipient_kind'=>'provider','category'=>'provider_online']+$common];
    return ProcessingCostReport::apply($rows,[['id'=>$id,'amount'=>100,'currency'=>'QAR','processing_cost'=>[
        'status'=>'confirmed','payer'=>'provider','currency'=>'QAR','amount_minor'=>500,'settlement_currency'=>'AUD','settlement_payment_minor'=>$aud]]]);
}
it('sums grouped wallet estimates using each original receipt rate and fee only once',function(){
    $rows=array_merge(estimateRows(1,4000),estimateRows(2,5000));
    expect(PaymentWalletEstimate::forRows($rows,'provider'))->toBe(['currency'=>'AUD','amount'=>76.5])
        ->and(PaymentWalletEstimate::forRows($rows,'bookboll'))->toBe(['currency'=>'AUD','amount'=>9.0]);
});
it('shows negative processing cost estimates after a refund and never invents a missing rate',function(){
    $rows=estimateRows(1,4000);foreach($rows as &$row)$row['status']='refunded';unset($row);
    expect(PaymentWalletEstimate::forRows($rows,'provider'))->toBe(['currency'=>'AUD','amount'=>-2.0]);
    unset($rows[1]['wallet_exchange']);
    expect(PaymentWalletEstimate::forRows($rows,'provider'))->toBeNull();
});
