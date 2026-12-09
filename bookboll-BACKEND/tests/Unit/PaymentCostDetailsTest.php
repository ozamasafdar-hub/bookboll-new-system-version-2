<?php
use App\Services\PaymentCostDetails;

function costDetailsFixture(string $payer='provider'): array {
    return ['status'=>'confirmed','payer'=>$payer,'currency'=>'QAR','amount_minor'=>622,
        'settlement_currency'=>'AUD','settlement_fee_minor'=>259,'settlement_amount_minor'=>4166,'charge_amount_minor'=>10000];
}

it('keeps original processing and dispute currency pairs separate for either payer',function($payer){
    $rows=PaymentCostDetails::components(costDetailsFixture($payer),[
        'dp_one'=>['currency'=>'AUD','amount_minor'=>2500,'original_amount_minor'=>6001,'payer'=>$payer]],[],1,'QAR',10000);
    expect($rows[0]['amount_minor'])->toBe(622)->and($rows[0]['settlement_amount_minor'])->toBe(259)
        ->and($rows[1]['amount_minor'])->toBe(6001)->and($rows[1]['settlement_amount_minor'])->toBe(2500)
        ->and(array_sum(array_column($rows,'amount_minor')))->toBe(6623)
        ->and(array_unique(array_column($rows,'payer')))->toBe([$payer]);
})->with(['provider','bookboll']);

it('separates an actual refund fee from FX without counting the fee twice',function(){
    $rows=PaymentCostDetails::components(costDetailsFixture(),[],[
        ['id'=>'txn_refund','currency'=>'AUD','kind'=>'refund','allocations'=>[4=>['payer'=>'provider','processor_fee_minor'=>125,'fx_minor'=>-200]]],
        ['id'=>'txn_return','currency'=>'AUD','kind'=>'refund','allocations'=>[4=>['payer'=>'provider','processor_fee_minor'=>-125,'fx_minor'=>175]]],
    ],4,'QAR',10000);
    expect(array_column($rows,'settlement_amount_minor'))->toBe([259,125,75,-125,-50])
        ->and(array_sum(array_column($rows,'settlement_amount_minor')))->toBe(284)
        ->and($rows[1]['amount_minor'])->toBeNull()->and($rows[2]['label'])->toBe('Exchange-rate loss')
        ->and($rows[4]['label'])->toBe('Exchange-rate gain');
});

it('shows a confirmed dispute fee return while preserving the saved net cost',function(){
    $rows=PaymentCostDetails::components(costDetailsFixture('bookboll'),[
        'dp_return'=>['currency'=>'AUD','payer'=>'bookboll','amount_minor'=>0,'original_amount_minor'=>0,
            'balance_transactions'=>[['fee'=>2500],['fee'=>-2500]]]],[],4,'QAR',10000,0,10000);
    expect(array_column($rows,'settlement_amount_minor'))->toBe([259,2500,-2500])
        ->and(array_sum(array_column($rows,'settlement_amount_minor')))->toBe(259)
        ->and($rows[2]['label'])->toBe('Dispute fee returned');
});

it('does not turn unverified costs or another receipts reversal into a charge',function(){
    $rows=PaymentCostDetails::components(['status'=>'pending','payer'=>'provider','settlement_currency'=>'AUD'],[],[
        ['id'=>'txn_other','currency'=>'AUD','kind'=>'refund','allocations'=>[9=>['payer'=>'provider','processor_fee_minor'=>125,'fx_minor'=>-200]]]
    ],4,'QAR',10000);
    expect($rows)->toHaveCount(1)->and($rows[0]['status'])->toBe('pending')->and($rows[0]['settlement_amount_minor'])->toBeNull();
});


it('distinguishes a verified zero refund fee from missing fee evidence',function(){
    foreach ([null,0] as $fee) {
        $allocation=['payer'=>'provider','fx_minor'=>0];
        if($fee!==null)$allocation['processor_fee_minor']=$fee;
        $rows=PaymentCostDetails::components(costDetailsFixture(),[],[['id'=>'refund-proof','currency'=>'AUD','kind'=>'refund','allocations'=>[4=>$allocation]]],4,'QAR',10000);
        expect($rows[1]['settlement_amount_minor'])->toBe($fee)->and($rows[1]['status'])->toBe($fee===null?'pending':'confirmed');
    }
});
