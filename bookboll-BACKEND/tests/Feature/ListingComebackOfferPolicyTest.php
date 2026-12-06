<?php

use App\Models\{Business, Listing, User, Venue};
use App\Support\ListingComebackOffer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    foreach (['super_admin', 'platform_staff', 'provider_admin'] as $role) Role::findOrCreate($role, 'web');
    $this->owner = User::factory()->create(); $this->owner->assignRole('provider_admin');
    $this->business = Business::create(['name'=>'Provider one','username'=>'provider-one','status'=>'active','owner_id'=>$this->owner->id]);
    $this->venue = Venue::create(['name'=>'Test venue','operator_type'=>'provider','business_id'=>$this->business->id,'owner_user_id'=>$this->owner->id,'currency_override'=>'QAR']);
    $this->venue->forceFill(['business_id'=>$this->business->id,'operator_type'=>'provider'])->save();
    $this->listing = Listing::create(['name'=>'Test listing','venue_id'=>$this->venue->id,'base_price'=>100,'capacity'=>10,'slot_duration'=>60,'payment_options'=>[]]);
});

it('lets superadmin authorize a provider funded offer and records the actual approver',function () {
    $admin=User::factory()->create(); $admin->assignRole('super_admin'); $this->actingAs($admin);
    $this->listing->update(['comeback_offer'=>['enabled'=>true,'discount_pct'=>15,'accepted_by'=>$this->owner->id]]);
    $offer=$this->listing->fresh()->comeback_offer;
    expect($offer['accepted_by'])->toBe($admin->id)->and($offer['funding']['business_id'])->toBe($this->business->id)
        ->and($offer['funding']['operator'])->toBe('provider')->and($offer['currency'])->toBe('QAR');
});

it('lets the provider authorize its own listing',function () {
    $this->actingAs($this->owner); $this->listing->update(['comeback_offer'=>['enabled'=>true,'discount_pct'=>10]]);
    expect(ListingComebackOffer::active($this->listing->fresh('venue')))->toBeTrue();
});

it('does not give ordinary platform staff authority to spend provider revenue',function () {
    $actor=User::factory()->create(); $actor->assignRole('platform_staff'); $this->actingAs($actor);
    $this->listing->update(['comeback_offer'=>['enabled'=>true,'discount_pct'=>10]]);
})->throws(\Symfony\Component\HttpKernel\Exception\HttpException::class);

it('does not let one provider authorize another business offer',function () {
    $actor=User::factory()->create(); $actor->assignRole('provider_admin'); $this->actingAs($actor);
    $this->listing->update(['comeback_offer'=>['enabled'=>true,'discount_pct'=>10]]);
})->throws(\Symfony\Component\HttpKernel\Exception\HttpException::class);

it('preserves authorization when ordinary editing sends the same saved terms',function () {
    $this->actingAs($this->owner); $this->listing->update(['comeback_offer'=>['enabled'=>true,'discount_pct'=>10]]);
    $before=$this->listing->fresh()->comeback_offer;
    $actor=User::factory()->create(); $actor->assignRole('platform_staff'); $this->actingAs($actor);
    $this->listing->update(['comeback_offer'=>['enabled'=>true,'discount_pct'=>10]]);
    expect($this->listing->fresh()->comeback_offer)->toBe($before);
});

it('requires fresh authority when unchanged numeric terms would fund a different owner',function () {
    $this->actingAs($this->owner); $this->listing->update(['comeback_offer'=>['enabled'=>true,'discount_pct'=>10]]);
    $this->venue->forceFill(['operator_type'=>'bookboll','business_id'=>null,'owner_user_id'=>null])->save();
    $this->listing->update(['comeback_offer'=>['enabled'=>true,'discount_pct'=>10]]);
})->throws(\Symfony\Component\HttpKernel\Exception\HttpException::class);
