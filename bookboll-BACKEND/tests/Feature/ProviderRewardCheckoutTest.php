<?php

use App\Models\{Business, Listing, User, Venue};
use App\Services\{BookingService, ProviderRewards, ProviderRewardRules};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Role::findOrCreate('provider_admin', 'web');
    $owner = User::factory()->create(['status'=>'active']);
    $owner->assignRole('provider_admin');
    $business = Business::create(['name'=>'Club', 'username'=>uniqid('club'), 'owner_id'=>$owner->id, 'status'=>'active']);
    $this->venue = Venue::forceCreate(['name'=>'Test', 'business_id'=>$business->id, 'owner_user_id'=>$owner->id,
        'status'=>'active', 'operator_type'=>'provider', 'currency_override'=>'QAR']);
    $this->listing = Listing::create(['name'=>'Court', 'venue_id'=>$this->venue->id, 'status'=>'active',
        'base_price'=>100, 'capacity'=>10, 'slot_duration'=>60, 'commission_rate'=>10,
        'max_bookings_per_slot'=>1, 'payment_options'=>['online_payment_enabled'=>true]])->fresh('venue');
    $this->buyer = User::factory()->create(['uuid'=>(string) Str::uuid()]);
    $this->rewards = app(ProviderRewards::class);
    $this->rules = ['currency'=>'QAR', 'rules'=>ProviderRewardRules::DEFAULTS, 'revision'=>0, 'published'=>true];
    $this->actingAs($owner)->putJson('/api/admin/provider-rewards', $this->rules)->assertOk();
    $this->offer = fn () => $this->rewards->quote($this->buyer, $this->listing, 'QAR', 10000, true);
    $this->sale = function (int $day, bool $use = false) {
        $offer = ($this->offer)();
        $booking = app(BookingService::class)->createSingleBooking($this->buyer, [
            'venue_id'=>$this->venue->id, 'listing_id'=>$this->listing->id, 'payment_method'=>'online_payment',
            'quantity'=>1, 'add_ons'=>[],
        ], now()->addDays($day)->format('Y-m-d'), '10:00', '11:00', 100.0,
            $use ? $offer['discount_minor']/100 : 0, 0.0, null, null, null, $this->listing, new Request(), 0);
        $this->rewards->record($offer, [$booking->id=>(int)round($booking->total_price*100)], $use);
        return $booking->fresh();
    };
});

it('issues once on payment, holds points during checkout and charges commission on the net sale', function () {
    $sale = ($this->sale)(2);
    expect(($this->offer)()['available'])->toBe(0);
    $sale->payments()->update(['status'=>'paid']);
    $sale->update(['payment_status'=>'fully_paid']);
    expect(($this->offer)()['available'])->toBe(100)
        ->and(($this->offer)()['available'])->toBe(100)
        ->and($this->rewards->available($this->buyer, $this->venue->business_id, 'CAD'))->toBe([])
        ->and($this->rewards->available($this->buyer, 99999, 'QAR'))->toBe([])
        ->and($this->rewards->available(User::factory()->create(), $this->venue->business_id, 'QAR'))->toBe([]);
    $next = ($this->sale)(3, true);
    expect((float)$next->total_price)->toBe(95.0)
        ->and((int)$next->commission_fee_minor)->toBe(950)
        ->and((int)$next->merchant_share_minor)->toBe(8550)
        ->and(($this->offer)()['available'])->toBe(0);
    $next->payments()->update(['status'=>'paid']);
    $next->update(['payment_status'=>'fully_paid']);
    expect(($this->offer)()['available'])->toBe(95);
    $next->payments()->update(['status'=>'refunded']);
    expect(($this->offer)()['available'])->toBe(100);
    $this->travel(13)->months();
    expect(($this->offer)()['available'])->toBe(0);
});

it('releases cancelled holds, invalidates stale quotes and retains existing points while paused', function () {
    $sale = ($this->sale)(2);
    $sale->payments()->update(['status'=>'paid']);
    $sale->update(['payment_status'=>'fully_paid']);
    $proof = ($this->offer)()['proof'];
    $next = ($this->sale)(3, true);
    expect(($this->offer)()['proof'])->not->toBe($proof);
    $next->update(['status'=>'cancelled']);
    expect(($this->offer)()['available'])->toBe(100);
    $this->putJson('/api/admin/provider-rewards', array_replace($this->rules, ['revision'=>1,'published'=>false]))->assertOk();
    expect(($this->offer)())->toBeNull()
        ->and(array_sum($this->rewards->available($this->buyer, $this->venue->business_id, 'QAR')))->toBe(100);
});
