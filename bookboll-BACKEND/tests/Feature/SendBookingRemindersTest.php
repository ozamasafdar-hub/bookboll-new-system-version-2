<?php
use App\Models\{Booking,Listing,Preference,Promocode,User,Venue};
use App\Services\ComebackOfferService;
use App\Jobs\DeliverComebackOffer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Notification,Http};
uses(RefreshDatabase::class);
beforeEach(function () {
    $this->travelTo(now()->setDate(2026,11,13)->setTime(9,0));
    config(['preview.enabled'=>true]); Notification::fake(); Http::preventStrayRequests();
    $this->user=User::factory()->create(['phone'=>'+97455555555']);
    Preference::create(['user_id'=>$this->user->id,'notifications'=>['marketing_emails'=>true,'marketing_whatsapp'=>true]]);
    $this->venue=Venue::create(['name'=>'QA Pitch','status'=>'active','timezone_override'=>'Asia/Qatar','currency_override'=>'QAR']);
    $this->listing=Listing::create(['name'=>'QA Pitch listing','venue_id'=>$this->venue->id,'status'=>'active','base_price'=>100,'capacity'=>10,'slot_duration'=>60,'payment_options'=>[],'comeback_offer'=>['enabled'=>true,'discount_pct'=>10]]);
    $this->travelTo(now()->setTime(12,0));
});
function comebackBooking(array $extra=[]): Booking {
    $b=Booking::create(array_merge(['user_id'=>test()->user->id,'created_by'=>test()->user->id,'venue_id'=>test()->venue->id,'listing_id'=>test()->listing->id,'date'=>now()->toDateString(),'start_time'=>'10:00','end_time'=>'11:00','subtotal'=>100,'total_price'=>100,'status'=>'confirmed','origin'=>'bookboll_web','payment_method'=>'deposit_remaining_on_arrival','payment_status'=>'deposit_paid'],$extra));
    $b->forceFill(['creation_context'=>['channel'=>$extra['channel']??'marketplace']])->save(); return $b->fresh();
}
it('issues one listing/account bound offer after the session and never sends in preview',function(){
    $b=comebackBooking(); $this->artisan('send-booking-reminders')->assertExitCode(0); $this->artisan('send-booking-reminders')->assertExitCode(0);
    $p=Promocode::sole(); expect($p->discount_value)->toEqual(10)->and($p->ends_at->format('Y-m-d H:i'))->toBe('2026-11-20 11:00');
    expect($p->isValidForOrder(100,$this->user->id,'deposit_remaining_on_arrival',$this->venue->id,$this->listing->id))->toBeTrue();
    expect($p->isValidForOrder(100,User::factory()->create()->id,'online_payment',$this->venue->id))->toBeFalse();
    expect($p->isValidForOrder(100,$this->user->id,'online_payment',Venue::create(['name'=>'Other'])->id))->toBeFalse();
    expect(DB::table('booking_comeback_offers')->sole()->email_status)->toBe('preview');
    Notification::assertNothingSent(); Http::assertNothingSent();
});
it('waits until the last adjacent slot ends',function(){
    comebackBooking(); comebackBooking(['start_time'=>'11:00','end_time'=>'13:00']);
    $this->artisan('send-booking-reminders')->assertExitCode(0); expect(Promocode::count())->toBe(0);
    $this->travelTo(now()->setTime(13,1)); $this->artisan('send-booking-reminders'); expect(Promocode::count())->toBe(1);
});
it('does not send for staff skipped cancelled or old bookings',function($extra){
    comebackBooking($extra); $this->artisan('send-booking-reminders'); expect(Promocode::count())->toBe(0);
})->with([[['channel'=>'admin']],[['payment_method'=>'payment_skipped']],[['status'=>'cancelled']],[['date'=>'2026-10-01']]]);
it('does not turn a repeat visitor into a first visit',function(){
    comebackBooking(['date'=>'2026-10-01']); comebackBooking(); $this->artisan('send-booking-reminders'); expect(Promocode::count())->toBe(0);
});
it('does not enable a listing offer through old global settings or issue a retroactive offer',function(){
    $this->listing->update(['comeback_offer'=>['enabled'=>false]]);
    \App\Models\MarketSetting::updateOrCreate(['scope'=>'global','scope_id'=>0],['values'=>['comeback_enabled'=>true]]);
    comebackBooking(); $this->artisan('send-booking-reminders'); expect(Promocode::count())->toBe(0);
    $this->listing->update(['comeback_offer'=>['enabled'=>true,'discount_pct'=>10]]);
    $this->artisan('send-booking-reminders'); expect(Promocode::count())->toBe(0);
});
it('honors each channel consent and uses the configured rate',function(){
    $this->user->preferences->update(['notifications'=>['marketing_emails'=>false,'marketing_whatsapp'=>true]]);
    $this->listing->update(['comeback_offer'=>['enabled'=>true,'discount_pct'=>7]]);
    comebackBooking(); $this->artisan('send-booking-reminders'); expect(Promocode::sole()->discount_value)->toEqual(7);
    expect(DB::table('booking_comeback_offers')->sole()->email_status)->toBe('skipped')->and(DB::table('booking_comeback_offers')->sole()->whatsapp_status)->toBe('preview');
});
it('expires at precisely seven days after session end',function(){
    comebackBooking(); $this->artisan('send-booking-reminders'); $p=Promocode::sole(); $this->travelTo($p->ends_at);
    expect($p->isValidForOrder(100,$this->user->id,'online_payment',$this->venue->id))->toBeFalse();
});
it('delivers each opted in channel once using the actual venue link',function(){
    config(['preview.enabled'=>false,'services.whatsapp.listing_comeback_template'=>'qa_listing_comeback']);
    $wa=Mockery::mock(\App\Services\WhatsappService::class);
    $wa->shouldReceive('platformSender')->once()->andReturn(['phone_number_id'=>'test','token'=>'test']);
    $wa->shouldReceive('sendTemplate')->once()->withArgs(function($sender,$message){
        return $message['variables'][5]===rtrim(config('app.frontend_url'),'/').'/facilities/'.test()->venue->id;
    })->andReturn(['ok'=>true]);app()->instance(\App\Services\WhatsappService::class,$wa);
    $b=comebackBooking(); app(ComebackOfferService::class)->consider($b);
    $id=DB::table('booking_comeback_offers')->sole()->id;
    (new DeliverComebackOffer($id))->handle();(new DeliverComebackOffer($id))->handle();
    Notification::assertSentToTimes($this->user,\App\Notifications\BookingReminderNotification::class,1);
    expect(DB::table('booking_comeback_offers')->sole()->whatsapp_status)->toBe('sent');
    Http::assertNothingSent();
});

it('issues for provider-site visits and allows redemption on either customer channel',function(){
    comebackBooking(['channel'=>'provider_site']); $this->artisan('send-booking-reminders');
    $promo=Promocode::sole();
    expect($promo->channels)->toBe(['marketplace','site']);
    expect(\App\Support\BookingPromotion::allowsSurface($promo,'marketplace'))->toBeTrue()
        ->and(\App\Support\BookingPromotion::allowsSurface($promo,'site'))->toBeTrue();
});

it('does not issue a second code when a legacy venue offer already covers the visit',function(){
    $b=comebackBooking();
    DB::table('booking_comeback_offers')->insert(['user_id'=>$this->user->id,'venue_id'=>$this->venue->id,'booking_id'=>$b->id,
        'status'=>'processed','session_ended_at'=>now()->subHour(),'email_status'=>'skipped','whatsapp_status'=>'skipped','created_at'=>now(),'updated_at'=>now()]);
    $this->artisan('send-booking-reminders'); expect(Promocode::count())->toBe(0);
});

it('requires fresh authorization after a business reassignment and invalidates old owner-funded codes',function(){
    comebackBooking(); $this->artisan('send-booking-reminders'); $promo=Promocode::sole();
    $owner=User::factory()->create();
    $business=\App\Models\Business::create(['name'=>'New operator','username'=>'new-operator','status'=>'active','owner_id'=>$owner->id]);
    $this->venue->forceFill(['operator_type'=>'provider','business_id'=>$business->id,'owner_user_id'=>$owner->id])->save();
    expect(\App\Support\ListingComebackOffer::active($this->listing->fresh('venue')))->toBeFalse();
    expect($promo->isValidForOrder(100,$this->user->id,'online_payment',$this->venue->id,$this->listing->id))->toBeFalse();
});
it('rechecks withdrawn consent before sending',function(){
    config(['preview.enabled'=>false]); $b=comebackBooking();app(ComebackOfferService::class)->consider($b);
    $this->user->preferences->update(['notifications'=>['marketing_emails'=>false,'marketing_whatsapp'=>false]]);
    (new DeliverComebackOffer(DB::table('booking_comeback_offers')->sole()->id))->handle();
    Notification::assertNothingSent();Http::assertNothingSent();
    expect(DB::table('booking_comeback_offers')->sole()->email_status)->toBe('skipped');
});
