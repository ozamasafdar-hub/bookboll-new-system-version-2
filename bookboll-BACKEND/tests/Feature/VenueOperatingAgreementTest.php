<?php
use App\Models\{User,Venue,VenueOperatingAgreement};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
uses(RefreshDatabase::class);
beforeEach(function(){
    $this->withoutMiddleware(\App\Http\Middleware\RequirePaymentRelease::class);
    Role::findOrCreate('super_admin','web');Role::findOrCreate('provider_admin','web');
    $this->archiveAdmin=User::factory()->create();$this->archiveAdmin->assignRole('super_admin');
    $this->archiveVenue=Venue::create(['name'=>'Archived agreement venue','status'=>'active']);
    $this->actingAs($this->archiveAdmin)->withHeader('from','admin-web');
});
it('keeps agreement history readable and immutable after operating business changes',function(){
    $a=VenueOperatingAgreement::create(['venue_id'=>$this->archiveVenue->id,'version'=>1,'deal_type'=>'fixed_rent','currency'=>'QAR','landlord_name'=>'Archived landlord','monthly_rent_minor'=>10000,'effective_from'=>'2026-01-01','change_type'=>'initial','created_by'=>$this->archiveAdmin->id,'idempotency_key'=>'archived-one']);
    $snapshot=$a->fresh()->getAttributes();$this->archiveVenue->forceFill(['operator_type'=>'provider'])->save();
    $this->getJson('/api/admin/venues/'.$this->archiveVenue->id.'/operating-agreements')->assertOk()->assertJsonPath('data.archived',true)->assertJsonPath('data.can_manage',false)->assertJsonPath('data.history.0.landlord_name','Archived landlord');
    $this->postJson('/api/admin/venues/'.$this->archiveVenue->id.'/operating-agreements',['monthly_rent'=>1])->assertStatus(405);
    expect($a->fresh()->getAttributes())->toBe($snapshot)->and(VenueOperatingAgreement::count())->toBe(1);
});
it('does not expose the platform agreement archive to a provider',function(){
    $provider=User::factory()->create();$provider->assignRole('provider_admin');
    $this->actingAs($provider)->getJson('/api/admin/venues/'.$this->archiveVenue->id.'/operating-agreements')->assertForbidden();
});
it('rejects direct legacy agreement mutations as retired',function(){
    $service=app(\App\Services\VenueAgreementService::class);$r=\Illuminate\Http\Request::create('/','POST');
    expect($service->store($r,$this->archiveVenue->id)->getStatusCode())->toBe(410)->and($service->storeContract($r,$this->archiveVenue->id)->getStatusCode())->toBe(410);
});
