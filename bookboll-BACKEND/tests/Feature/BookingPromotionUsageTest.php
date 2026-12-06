<?php

use App\Models\{Booking, Payment, Promocode, StripeSession, User, Venue};
use App\Support\BookingPromotionUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['business_wallet.enabled'=>false]);
    $this->user=User::factory()->create();
    $this->venue=Venue::create(['name'=>'Usage test','currency_override'=>'QAR']);
    $this->promo=Promocode::create(['code'=>'USAGE','description'=>'Usage lifecycle fixture','discount_type'=>'percentage','discount_value'=>10,'used_count'=>1,
        'used_by_users'=>[$this->user->id=>1],'status'=>'active']);
    $this->bookings=collect([1,2])->map(function ($n) {
        $b=Booking::create(['venue_id'=>$this->venue->id,'user_id'=>$this->user->id,'date'=>'2026-12-10',
            'start_time'=>($n+10).':00','end_time'=>($n+11).':00','subtotal'=>100,'total_price'=>90,'discount_amount'=>10,
            'status'=>'cancelled','payment_status'=>'pending','payment_method'=>'online_payment','promocode_id'=>$this->promo->id,
            'promotion_snapshot'=>['usage_reference'=>'CHK-USAGE','usage_state'=>'reserved']]);
        $b->forceFill(['checkout_reference'=>'CHK-USAGE'])->save();
        Payment::create(['payment_id'=>'QA-USAGE-'.$n,'booking_id'=>$b->id,'user_id'=>$this->user->id,'amount'=>90,'currency'=>'QAR','status'=>'cancelled','method'=>'online','type'=>'full']);
        return $b;
    });
    $this->session=StripeSession::create(['session_id'=>'cs_usage','booking_id'=>$this->bookings->first()->id,
        'booking_ids'=>$this->bookings->pluck('id')->all(),'processed'=>false,'source'=>'customer']);
});

it('does not release a code while Stripe outcome is unknown or the session can still be paid',function () {
    BookingPromotionUsage::recordStripeOutcome('cs_usage',(object)['status'=>'open','payment_status'=>'unpaid']);
    expect(BookingPromotionUsage::releaseCancelledCheckout($this->bookings->first()))->toBeFalse();
    expect($this->promo->fresh()->used_count)->toBe(1);
});

it('does not treat a missing Stripe payment status as proven unpaid expiry',function () {
    BookingPromotionUsage::recordStripeOutcome('cs_usage',(object)['status'=>'expired']);
    expect(BookingPromotionUsage::releaseCancelledCheckout($this->bookings->first()))->toBeFalse();
    expect($this->promo->fresh()->used_count)->toBe(1);
});

it('releases exactly one use for all slots after verified unpaid expiry',function () {
    BookingPromotionUsage::recordStripeOutcome('cs_usage',(object)['status'=>'expired','payment_status'=>'unpaid']);
    expect(BookingPromotionUsage::releaseCancelledCheckout($this->bookings->first()))->toBeTrue();
    expect(BookingPromotionUsage::releaseCancelledCheckout($this->bookings->last()))->toBeFalse();
    expect($this->promo->fresh()->used_count)->toBe(0);
});

it('keeps the use reserved until every slot is cancelled',function () {
    $this->bookings->last()->update(['status'=>'pending']);
    BookingPromotionUsage::recordStripeOutcome('cs_usage',(object)['status'=>'expired','payment_status'=>'unpaid']);
    expect(BookingPromotionUsage::releaseCancelledCheckout($this->bookings->first()))->toBeFalse();
});

it('does not restore a used code after a paid or refunded sale',function ($status) {
    $this->bookings->first()->payments()->update(['status'=>$status]);
    BookingPromotionUsage::recordStripeOutcome('cs_usage',(object)['status'=>'expired','payment_status'=>'unpaid']);
    expect(BookingPromotionUsage::releaseCancelledCheckout($this->bookings->first()))->toBeFalse();
    expect($this->promo->fresh()->used_count)->toBe(1);
})->with(['paid','refunded']);

it('does not infer usage ownership for historic receipts without a checkout reservation',function () {
    $this->bookings->first()->update(['promotion_snapshot'=>null]);
    BookingPromotionUsage::recordStripeOutcome('cs_usage',(object)['status'=>'expired','payment_status'=>'unpaid']);
    expect(BookingPromotionUsage::releaseCancelledCheckout($this->bookings->first()))->toBeFalse();
});

it('keeps timed-out bookings and promo uses reserved when external expiry is unconfirmed',function ($outcome) {
    config(['services.stripe.secret'=>'sk_test_usage_expiry_fixture']);
    foreach($this->bookings as $booking) $booking->forceFill(['status'=>'pending','created_at'=>now()->subHour()])->save();
    $previous=\Stripe\ApiRequestor::httpClient();
    $transport=Mockery::mock(\Stripe\HttpClient\ClientInterface::class);
    $transport->shouldReceive('request')->andReturnUsing(function($method,$url) use($outcome) {
        if(str_ends_with($url,'/expire')) {
            if($outcome==='timeout') throw new RuntimeException('Synthetic transport timeout');
            return [json_encode(['id'=>'cs_usage','object'=>'checkout.session','status'=>$outcome==='unknown'?'expired':'open']),200,[]];
        }
        return [json_encode(['id'=>'cs_usage','object'=>'checkout.session','status'=>'open','payment_status'=>'unpaid']),200,[]];
    });
    \Stripe\ApiRequestor::setHttpClient($transport);
    try { $this->artisan('bookings:auto-cancel-unpaid-deposit')->assertSuccessful(); }
    finally { \Stripe\ApiRequestor::setHttpClient($previous); }
    expect(Booking::whereIn('id',$this->bookings->pluck('id'))->where('status','pending')->count())->toBe(2)
        ->and($this->promo->fresh()->used_count)->toBe(1);
})->with(['timeout','open','unknown']);
