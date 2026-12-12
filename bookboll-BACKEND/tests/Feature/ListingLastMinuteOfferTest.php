<?php

use App\Models\{Business, Listing, PricingGroup, Schedule, User, Venue};
use App\Services\{CustomerBookingQuoteService, ListingService};
use App\Support\ListingLastMinuteOffer;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-12 12:00:00', 'Asia/Qatar'));
    foreach (['super_admin','platform_staff','provider_admin'] as $role) Role::findOrCreate($role,'web');
    $this->actor = User::factory()->create(['status'=>User::ACTIVE]);
    $this->actor->assignRole('super_admin');
    $this->actingAs($this->actor);
    $this->venue = Venue::create(['name'=>'Offer court','status'=>'active','operator_type'=>'bookboll',
        'currency_override'=>'QAR','timezone_override'=>'Asia/Qatar','max_bookings_per_slot'=>1]);
    $this->listing = Listing::create(['name'=>'Last-minute QA','venue_id'=>$this->venue->id,'base_price'=>100,
        'capacity'=>4,'slot_duration'=>60,'max_bookings_per_slot'=>1,'listing_type'=>'per_space','payment_options'=>[],
        'last_minute_offer'=>['enabled'=>true,'discount_pct'=>20,'window_minutes'=>120]]);
});
afterEach(fn()=>Carbon::setTestNow());

it('applies only to future starts inside the inclusive window in venue time', function ($time, $expected) {
    expect(ListingLastMinuteOffer::quote($this->listing, '2026-12-12', $time, 100)['price'])->toBe($expected);
})->with([['11:59',100.0],['12:00',100.0],['12:01',80.0],['14:00',80.0],['14:01',100.0]]);

it('handles a window crossing midnight', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-12 23:30:00', 'Asia/Qatar'));
    expect(ListingLastMinuteOffer::quote($this->listing, '2026-12-13', '00:30', 100)['price'])->toBe(80.0);
});

it('uses the venue timezone independently from the server clock timezone', function () {
    $this->venue->update(['timezone_override'=>'Asia/Tokyo']);
    $this->listing->unsetRelation('venue');
    expect($this->listing->venue->timezone_override)->toBe('Asia/Tokyo');
    expect(\Carbon\CarbonImmutable::now('Asia/Tokyo')->format('H:i'))->toBe('18:00');
    expect(ListingLastMinuteOffer::quote($this->listing, '2026-12-12', '19:00', 100)['price'])->toBe(80.0);
});

it('uses current dynamic prices then extension discounts consistently in blocks and slots', function () {
    PricingGroup::create(['listing_id'=>$this->listing->id,'name'=>'Peak','start_time'=>'12:00','end_time'=>'16:00','price_per_hour'=>150,'days'=>['saturday'],'sort_order'=>0]);
    $this->listing->update(['extension_pricing'=>'percent','extension_value'=>50]);
    $q = app(CustomerBookingQuoteService::class);
    $slots = $q->quoteSlots($this->listing, [
        ['date'=>'2026-12-12','start_time'=>'13:00','end_time'=>'14:00'],
        ['date'=>'2026-12-12','start_time'=>'14:00','end_time'=>'15:00'],
    ]);
    $block = $q->quoteBlock($this->listing, '2026-12-12', '13:00', '15:00');
    expect($slots['combined_subtotal'])->toBe(180.0)->and($block['subtotal'])->toBe(180.0)
        ->and($slots['slots'][0]['full_total'])->toBe(150.0)->and($slots['slots'][0]['last_minute_discount'])->toBe(30.0);
});

it('keeps availability and checkout prices equal and exposes offer metadata', function () {
    foreach (['venue_id'=>$this->venue->id,'listing_id'=>$this->listing->id] as $key=>$id) {
        Schedule::create([$key=>$id,'day'=>'saturday','is_open'=>true,'start_time'=>'13:00','end_time'=>'18:00']);
    }
    $request = new Illuminate\Http\Request(['listing_id'=>$this->listing->id,'date'=>'2026-12-12']);
    $request->headers->set('from','frontend-web');
    $body = app(ListingService::class)->fetchTimeSlots($request)->getData(true);
    $slot = collect($body['data']['timeSlots'])->firstWhere('start_time','13:00');
    expect((float)$slot['price'])->toBe(80.0)->and((float)$slot['original_price'])->toBe(100.0)
        ->and((float)$slot['last_minute_discount_pct'])->toBe(20.0);
});

it('does not apply disabled or previous-owner terms', function () {
    $this->listing->update(['last_minute_offer'=>['enabled'=>false,'discount_pct'=>20,'window_minutes'=>120]]);
    expect(ListingLastMinuteOffer::quote($this->listing,'2026-12-12','13:00',100)['price'])->toBe(100.0);
    $this->listing->update(['last_minute_offer'=>['enabled'=>true,'discount_pct'=>20,'window_minutes'=>120]]);
    $this->venue->forceFill(['operator_type'=>'provider','owner_user_id'=>$this->actor->id])->save();
    $this->listing->unsetRelation('venue');
    expect(ListingLastMinuteOffer::quote($this->listing,'2026-12-12','13:00',100)['price'])->toBe(100.0);
});

it('rejects invalid or incomplete enabled terms', function ($terms) {
    $this->listing->update(['last_minute_offer'=>['enabled'=>true,...$terms]]);
})->with([
    [['discount_pct'=>101,'window_minutes'=>120]], [['discount_pct'=>0,'window_minutes'=>120]],
    [['discount_pct'=>10,'window_minutes'=>0]], [['discount_pct'=>10,'window_minutes'=>1.5]],
    [['discount_pct'=>10,'window_minutes'=>10081]], [['window_minutes'=>120]],
])->throws(Illuminate\Validation\ValidationException::class);

it('rejects funding changes by platform staff', function () {
    $staff=User::factory()->create(['status'=>User::ACTIVE]);$staff->assignRole('platform_staff');$this->actingAs($staff);
    $this->listing->update(['last_minute_offer'=>['enabled'=>true,'discount_pct'=>30,'window_minutes'=>60]]);
})->throws(Symfony\Component\HttpKernel\Exception\HttpException::class);

it('lets a provider authorize its own offer but not another business', function () {
    $owner=User::factory()->create(['status'=>User::ACTIVE]);$owner->assignRole('provider_admin');
    $business=Business::create(['name'=>'Offer provider','username'=>'offer-provider','status'=>'active','owner_id'=>$owner->id]);
    $this->venue->forceFill(['operator_type'=>'provider','business_id'=>$business->id,'owner_user_id'=>$owner->id])->save();
    $this->actingAs($owner);
    $this->listing->update(['last_minute_offer'=>['enabled'=>true,'discount_pct'=>25,'window_minutes'=>90]]);
    expect($this->listing->fresh()->last_minute_offer['accepted_by'])->toBe($owner->id);
    $other=User::factory()->create(['status'=>User::ACTIVE]);$other->assignRole('provider_admin');$this->actingAs($other);
    $this->listing->update(['last_minute_offer'=>['enabled'=>false]]);
})->throws(Symfony\Component\HttpKernel\Exception\HttpException::class);

it('preserves the saved authorization on unrelated edits', function () {
    $before=$this->listing->last_minute_offer;
    $staff=User::factory()->create(['status'=>User::ACTIVE]);$staff->assignRole('platform_staff');$this->actingAs($staff);
    $this->listing->update(['last_minute_offer'=>['enabled'=>true,'discount_pct'=>20,'window_minutes'=>120]]);
    expect($this->listing->fresh()->last_minute_offer)->toBe($before);
});
