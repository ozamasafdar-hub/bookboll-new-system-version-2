<?php

use App\Models\Booking;
use App\Services\{CustomerBookingCancellation, HistoricalOwnedFeeReconciliation as Owned, HistoricalRetainedDepositReconciliation as Deposit};
use App\Support\HistoricalReceiptEvidence as Evidence;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('refuses to apply historical changes outside the precise preview workspace', function () {
    config(['preview.enabled'=>true,'preview.workspace'=>true]);
    $this->artisan('preview:review-historical-evidence',['--apply'=>str_repeat('a',64)])->assertFailed();
});

it('keeps the later preview decision separate from original cancellation deadlines', function () {
    $booking = (new Booking)->setRawAttributes(['date'=>'2026-12-30','start_time'=>'13:00:00',
        'creation_context'=>json_encode(['refundable_window'=>['hours'=>48,'timezone'=>'Asia/Qatar','source'=>'preview_recovery_2026_12_20']])], true);
    config(['preview.enabled'=>true,'preview.workspace'=>true]);
    $timing = CustomerBookingCancellation::timing($booking);
    expect($timing['preview_fallback'])->toBeTrue()->and($timing['cutoff'])->toBe('2026-12-28T13:00:00+03:00');
    expect(\App\Support\CustomerServiceTerms::booking($booking))->toContain('48-hour rule added later');
    config(['preview.workspace'=>false]);
    expect(CustomerBookingCancellation::timing($booking)['cutoff'])->toBeNull();
    $booking->creation_context=['refundable_window'=>['hours'=>0,'timezone'=>'Asia/Qatar']];
    expect(CustomerBookingCancellation::timing($booking))->not->toHaveKey('preview_fallback')
        ->and(CustomerBookingCancellation::timing($booking)['hours'])->toBe(0);
});

function recoveryBooking(string $operator='bookboll'): object
{
    return (object)['id'=>2723,'currency'=>'QAR','total_price'=>'200.00',
        'creation_context'=>json_encode(['actor_kind'=>'customer','channel'=>'marketplace']),
        'financial_context'=>json_encode(['operator'=>$operator,'ownership_basis'=>'preview_owner_confirmed_2026_11_10'])];
}

function recoveryPayment(string $type, string $amount, int $id=4): object
{
    return (object)['id'=>$id,'type'=>$type,'currency'=>'QAR','method'=>'online','amount'=>$amount,
        'booking_id'=>2723,'source_type'=>'booking','status'=>'paid','financial_context'=>null,'payment_id'=>'PAY-2723-FUL-066381'];
}

function recoverySplit(string $bucket, int $amount, string $basis, ?float $rate, int $payment=4): object
{
    return (object)['payment_id'=>$payment,'basis'=>$basis,'amount_minor'=>$amount,'bucket'=>$bucket,'fee_rate'=>$rate,'currency'=>'QAR'];
}

it('uses the approved split on each payment and rejects a mismatched rate or cent', function () {
    $b=recoveryBooking();
    $payments=collect([recoveryPayment('full','100.00')]);
    $rows=collect([recoverySplit('venue',8000,Owned::POLICY,20),recoverySplit('platform',2000,Owned::POLICY,20)]);
    $proof=fn()=>Evidence::booking($b,$payments,$rows->groupBy('payment_id'));
    expect($proof()['fee_minor'])->toBe(2000)->and($proof()['rate'])->toBe(20)
        ->and(Evidence::matchesEdit('Price updated from QAR 100.00 to QAR 200.00',$proof()['collected_minor'],20000))->toBeTrue()
        ->and(Evidence::matchesEdit('Price updated from QAR 100.00 to QAR 200.01',10000,20000))->toBeFalse();
    $rows[0]->fee_rate=25;
    expect($proof())->toBeNull();
    $rows[0]->fee_rate=20;
    $rows[1]->amount_minor++;
    expect($proof())->toBeNull();
});

it('validates retained deposits without extrapolating a percentage from the new price', function () {
    $p=recoveryPayment('deposit','25.00');
    $rows=collect([recoverySplit('platform',2500,'retained_deposit',null),recoverySplit('venue',7500,'booking_quote',null,5)]);
    $result=Evidence::booking(recoveryBooking(),collect([$p,recoveryPayment('remaining','75.00',5)]),$rows->groupBy('payment_id'));
    expect($result['fee_minor'])->toBe(2500)->and($result['rate'])->toBeNull();
    $p->financial_context=json_encode(['correction_basis'=>Deposit::POLICY]);
    $p->amount='149.00';
    expect(Evidence::booking(recoveryBooking('provider'),collect([$p]),collect())['fee_minor'])->toBe(14900);
    $p->amount='149.01';
    expect(Evidence::booking(recoveryBooking('provider'),collect([$p]),collect()))->toBeNull();
});

it('requires the matching membership charge and both allocation rows', function () {
    $order=(object)['amount_minor'=>10000,'payment_id'=>4,'currency'=>'QAR','member_id'=>7,'program_id'=>11,'business_id'=>17,'stripe_charge'=>'test-charge'];
    $p=recoveryPayment('full','100.00');
    $p->source_type='membership';
    $p->charge_id='test-charge';
    $p->financial_context=json_encode(['currency'=>'QAR','fee_rate'=>10,'total_minor'=>10000,'member_id'=>7,
        'program_id'=>11,'business_id'=>17,'fee_minor'=>1000,'net_fee_minor'=>1000]);
    $rows=collect([recoverySplit('platform',1000,'membership_sale',10),recoverySplit('venue',9000,'membership_sale',10)]);
    expect(Evidence::membership($order,$p,$rows)['rate'])->toBe(10);
    $p->charge_id='different';
    expect(Evidence::membership($order,$p,$rows))->toBeNull();
    $p->charge_id='test-charge';
    $rows[0]->currency='USD';
    expect(Evidence::membership($order,$p,$rows))->toBeNull();
});

it('archives only an empty cancelled placeholder backed by a fully returned historical credit', function () {
    $p=(object)['id'=>4,'user_id'=>7,'currency'=>'QAR','booking_id'=>null,'type'=>'full','amount'=>'0.00','status'=>'cancelled',
        'method'=>'online','source_type'=>'membership','charge_id'=>null,'payment_intent_id'=>null,'payment_refund_id'=>null,
        'payment_id'=>'MEM-11','financial_context'=>json_encode(['booking_credit_tender_id'=>5])];
    $rows=collect([recoverySplit('platform',0,'membership_sale',10),recoverySplit('venue',0,'membership_sale',10)]);
    $archive=['payments'=>[['id'=>5,'amount'=>'100.00','currency'=>'QAR','user_id'=>7,'method'=>'account_credit','status'=>'refunded','source_type'=>'membership']],
        'membership_collections'=>[['id'=>11,'amount_minor'=>10000,'currency'=>'QAR','payment_id'=>5,'terms'=>json_encode(
            ['credit'=>['payment_id'=>5,'cash_payment_id'=>4,'native_minor'=>10000]])]],
        'customer_booking_credit_uses'=>[['payment_id'=>5,'state'=>'returned']]];
    expect(Evidence::retired($p,$rows,$archive))->toBeTrue();
    $rows[0]->amount_minor=1;
    expect(Evidence::retired($p,$rows,$archive))->toBeFalse();
    $rows[0]->amount_minor=0;
    $archive['customer_booking_credit_uses'][0]['state']='spent';
    expect(Evidence::retired($p,$rows,$archive))->toBeFalse();
});
