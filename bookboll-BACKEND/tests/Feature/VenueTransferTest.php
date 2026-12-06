<?php
use App\Models\{Business,User,Venue};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
uses(RefreshDatabase::class);
beforeEach(function(){
    $this->withoutMiddleware(\App\Http\Middleware\RequirePaymentRelease::class);
    Role::findOrCreate('super_admin','web');$this->legacyAdmin=User::factory()->create();$this->legacyAdmin->assignRole('super_admin');
    $this->legacyVenue=Venue::create(['name'=>'Legacy venue','status'=>'active']);$this->legacyVenue->forceFill(['operator_type'=>'bookboll'])->save();
    $this->destinationBusiness=Business::create(['name'=>'New business','username'=>'legacy-destination','status'=>'active']);
    $this->actingAs($this->legacyAdmin)->withHeader('from','admin-web');
});
it('rejects the old automatic cash confirmation and receipt reclassification contract',function(){
    $this->postJson('/api/admin/venues/'.$this->legacyVenue->id.'/transfer-preview',['business_id'=>$this->destinationBusiness->id,'effective_from'=>'2026-01-01','history_mode'=>'legacy_deposit_fee','arrival_policy'=>'confirm_cash'])->assertUnprocessable();
    expect($this->legacyVenue->fresh()->business_id)->toBeNull();
});
it('requires a new review if a destination owner changes',function(){
    $review=$this->postJson('/api/admin/venues/'.$this->legacyVenue->id.'/transfer-preview',['business_id'=>$this->destinationBusiness->id,'effective_at'=>now()->toIso8601String(),'program_ids'=>[],'arrival_collection'=>'original_business'])->assertOk();
    $this->destinationBusiness->update(['owner_id'=>User::factory()->create()->id]);
    $this->postJson('/api/admin/venues/'.$this->legacyVenue->id.'/transfers',['preview_token'=>$review->json('data.preview_token'),'idempotency_key'=>'stale-owner'])->assertStatus(409);
});
it('requires a new review if membership-based destination ownership changes',function(){
    $review=$this->postJson('/api/admin/venues/'.$this->legacyVenue->id.'/transfer-preview',['business_id'=>$this->destinationBusiness->id,'effective_at'=>now()->toIso8601String(),'program_ids'=>[],'arrival_collection'=>'original_business'])->assertOk();
    \App\Models\BusinessMembership::create(['business_id'=>$this->destinationBusiness->id,'user_id'=>User::factory()->create()->id,'role'=>'owner','status'=>'active','scope'=>'all']);
    $this->postJson('/api/admin/venues/'.$this->legacyVenue->id.'/transfers',['preview_token'=>$review->json('data.preview_token'),'idempotency_key'=>'stale-membership-owner'])->assertStatus(409);
});
it('does not permit direct use of the retired legacy reconciliation writer',function(){
    $service=app(\App\Services\VenueTransferService::class);$r=\Illuminate\Http\Request::create('/','POST');
    expect($service->preview($r,$this->legacyVenue->id)->getStatusCode())->toBe(410)->and($service->transfer($r,$this->legacyVenue->id)->getStatusCode())->toBe(410);
});
