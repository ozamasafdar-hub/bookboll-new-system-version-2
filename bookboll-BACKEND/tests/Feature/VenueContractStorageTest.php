<?php
use App\Models\{User,Venue,VenueContractDocument};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
uses(RefreshDatabase::class);
beforeEach(function(){Storage::fake('local');$this->withoutMiddleware(\App\Http\Middleware\RequirePaymentRelease::class);});
it('retires new contract uploads without deleting archived files',function(){
    Role::findOrCreate('super_admin','web');$a=User::factory()->create();$a->assignRole('super_admin');
    $v=Venue::create(['name'=>'Archive venue','status'=>'active']);
    $doc=VenueContractDocument::create(['venue_id'=>$v->id,'disk'=>'local','path'=>'contracts/venues/'.$v->id.'/retained.pdf','original_name'=>'Archived contract.pdf','linked_at'=>now()->subYear()]);
    Storage::disk('local')->put($doc->path,'%PDF-1.7');
    $this->actingAs($a)->postJson('/api/admin/venues/'.$v->id.'/contracts',[])->assertNotFound();
    Storage::disk('local')->assertExists($doc->path);expect($doc->fresh())->not->toBeNull();
});
it('never prunes a contract cited by an archived agreement',function(){
    $doc=VenueContractDocument::create(['venue_id'=>Venue::create(['name'=>'Archive venue','status'=>'active'])->id,'disk'=>'local','path'=>'contracts/linked.pdf','original_name'=>'Linked.pdf','linked_at'=>now()->subYear()]);
    $doc->forceFill(['created_at'=>now()->subYear()])->save();Storage::disk('local')->put($doc->path,'%PDF-1.7');
    $this->artisan('contracts:prune-temporary')->assertExitCode(0);
    expect($doc->fresh())->not->toBeNull();Storage::disk('local')->assertExists($doc->path);
});
it('can still prune abandoned pre-retirement temporary uploads',function(){
    $doc=VenueContractDocument::create(['venue_id'=>Venue::create(['name'=>'Archive venue','status'=>'active'])->id,'disk'=>'local','path'=>'contracts/temporary.pdf','original_name'=>'Temporary.pdf']);
    $doc->forceFill(['created_at'=>now()->subDays(5)])->save();Storage::disk('local')->put($doc->path,'%PDF-1.7');
    $this->artisan('contracts:prune-temporary')->assertExitCode(0);
    expect($doc->fresh())->toBeNull();Storage::disk('local')->assertMissing($doc->path);
});
