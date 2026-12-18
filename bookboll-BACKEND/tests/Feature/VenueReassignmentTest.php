<?php
use App\Models\{Booking,Business,ClassProgram,FinancialContract,ProviderMember,User,Venue,VenueBusinessTransfer};
use App\Support\{AccessScope,MembershipContractOwner,MembershipListingPolicy};
use App\Services\VenueReassignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
uses(RefreshDatabase::class);
beforeEach(function(){
    $this->withoutMiddleware(\App\Http\Middleware\RequirePaymentRelease::class);
    foreach(['super_admin','provider_admin'] as $role)Role::findOrCreate($role,'web');
    $this->admin=User::factory()->create();$this->admin->assignRole('super_admin');
    $this->oldOwner=User::factory()->create();$this->oldOwner->assignRole('provider_admin');
    $this->newOwner=User::factory()->create();$this->newOwner->assignRole('provider_admin');
    $this->source=Business::create(['username'=>'venue-'.uniqid(),'name'=>'Original operator','owner_id'=>$this->oldOwner->id,'status'=>'active']);
    $this->destination=Business::create(['username'=>'venue-'.uniqid(),'name'=>'New operator','owner_id'=>$this->newOwner->id,'status'=>'active']);
    $this->venue=Venue::create(['name'=>'Handover court','status'=>'active','currency_override'=>'QAR','timezone_override'=>'Asia/Qatar','owner_user_id'=>$this->oldOwner->id]);
    $this->venue->forceFill(['business_id'=>$this->source->id,'operator_type'=>'provider'])->save();
    $this->actingAs($this->admin)->withHeader('from','admin-web');
});
function reassignmentReview($case,$business,array $extra=[]){return $case->postJson('/api/admin/venues/'.$case->venue->id.'/transfer-preview',array_replace(['business_id'=>$business,'effective_at'=>now()->toIso8601String(),'program_ids'=>[],'arrival_collection'=>'original_business'],$extra));}
function reassignmentCommit($case,$review){return $case->postJson('/api/admin/venues/'.$case->venue->id.'/transfers',['preview_token'=>$review->json('data.preview_token'),'idempotency_key'=>'test-'.\Illuminate\Support\Str::uuid()]);}
function reassignmentBooking($case,array $attrs=[]){return Booking::withoutEvents(fn()=>Booking::create(array_replace(['user_id'=>$case->oldOwner->id,'venue_id'=>$case->venue->id,'subtotal'=>100,'total_price'=>100,'date'=>now()->addWeek()->toDateString(),'start_time'=>'10:00','end_time'=>'11:00','status'=>'confirmed','currency'=>'QAR','financial_context'=>['business_id'=>$case->source->id,'operator'=>'provider','fee_rate'=>10]],$attrs)));}
it('moves future operations but preserves historical money and original receipt responsibility',function(){
    $b=reassignmentBooking($this);
    $snapshot=$b->fresh()->getAttributes();
    $review=reassignmentReview($this,$this->destination->id)->assertOk();
    reassignmentCommit($this,$review)->assertOk()->assertJsonPath('data.transfer.status','active');
    expect((int)$this->venue->fresh()->business_id)->toBe($this->destination->id)->and($b->fresh()->getAttributes())->toBe($snapshot);
    $contract=FinancialContract::where('subject_type','booking')->where('subject_id',$b->id)->firstOrFail();
    $owner=MembershipContractOwner::effective($contract);
    expect((int)$owner['business_id'])->toBe($this->source->id)->and((int)$owner['responsible_business_id'])->toBe($this->destination->id);
    expect(AccessScope::canReadBooking($this->oldOwner,$b))->toBeTrue()->and(AccessScope::canAccessBooking($this->oldOwner,$b))->toBeFalse();
    expect(\App\Support\BookingFulfillment::allowed($this->newOwner,$b))->toBeTrue();
    expect(DB::table('business_wallet_entries')->count())->toBe(0);
});
it('does not apply a future transfer before its effective time',function(){
    $review=reassignmentReview($this,null,['effective_at'=>now()->addDay()->toIso8601String()])->assertOk();
    reassignmentCommit($this,$review)->assertOk()->assertJsonPath('data.transfer.status','scheduled');
    expect((int)$this->venue->fresh()->business_id)->toBe($this->source->id);
    $this->travel(2)->days();app(VenueReassignmentService::class)->activate(VenueBusinessTransfer::firstOrFail());
    expect($this->venue->fresh()->operator_type)->toBe('bookboll')->and($this->venue->fresh()->business_id)->toBeNull();
});
it('rejects stale reviews and unresolved checkout sessions',function(){
    $review=reassignmentReview($this,$this->destination->id)->assertOk();
    reassignmentBooking($this,['status'=>'pending']);
    reassignmentCommit($this,$review)->assertStatus(409);
    expect((int)$this->venue->fresh()->business_id)->toBe($this->source->id);
    $blocked=reassignmentReview($this,$this->destination->id)->assertOk();
    expect($blocked->json('data.impact.blockers'))->not->toBeEmpty();
});
it('keeps an independently operated membership with its prior business',function(){
    $p=ClassProgram::create(['name'=>'Independent class','venue_id'=>$this->venue->id,'mapped_owner_user_id'=>$this->oldOwner->id,'owner_user_id'=>(string)$this->oldOwner->id,'currency'=>'QAR','monthly_price'=>100]);
    reassignmentCommit($this,reassignmentReview($this,null)->assertOk())->assertOk();
    expect((int)MembershipListingPolicy::business($p->fresh())->id)->toBe($this->source->id);
});
it('keeps existing membership collections with the original agreed owner',function(){
    $p=ClassProgram::create(['name'=>'Moved class','venue_id'=>$this->venue->id,'mapped_owner_user_id'=>$this->oldOwner->id,'owner_user_id'=>(string)$this->oldOwner->id,'currency'=>'QAR','monthly_price'=>100]);
    $m=ProviderMember::create(['program_id'=>$p->id,'name'=>'Member','starts_on'=>now()->subDay()->toDateString(),'currency'=>'QAR','created_by'=>$this->admin->id,'status'=>'active','agreed_fee'=>100]);
    reassignmentCommit($this,reassignmentReview($this,null,['program_ids'=>[$p->id]])->assertOk())->assertOk();
    expect(MembershipListingPolicy::business($p->fresh()))->toBeNull();
    $owner=MembershipContractOwner::snapshot($m->fresh());
    expect((int)$owner['business_id'])->toBe($this->source->id)->and($owner['responsible_operator'])->toBe('bookboll');
});
it('restricts changes to superadmins and active destinations',function(){
    $this->actingAs($this->oldOwner);reassignmentReview($this,$this->destination->id)->assertForbidden();
    $this->actingAs($this->admin);$this->destination->update(['status'=>'pending']);
    $review=reassignmentReview($this,$this->destination->id)->assertOk();
    expect($review->json('data.impact.blockers'))->not->toBeEmpty();reassignmentCommit($this,$review)->assertStatus(409);
});
it('keeps new operators limited to fulfillment while the original owner retains arrival collection',function(){
    $b=reassignmentBooking($this);
    $legacy=\App\Models\Payment::withoutEvents(fn()=>\App\Models\Payment::forceCreate([
        'booking_id'=>$b->id,'user_id'=>$b->user_id,'payment_id'=>'QA-LEGACY-TRANSFER','method'=>'online',
        'type'=>'full','amount'=>100,'currency'=>'QAR','status'=>'paid','financial_context'=>null,
    ]));
    reassignmentCommit($this,reassignmentReview($this,$this->destination->id)->assertOk())->assertOk();
    $reports=app(\App\Services\PaymentReportService::class);
    expect($reports->authorizedQuery($this->oldOwner)->whereKey($legacy)->exists())->toBeTrue()
        ->and($reports->authorizedQuery($this->newOwner)->whereKey($legacy)->exists())->toBeFalse();
    $this->actingAs($this->newOwner)->getJson('/api/admin/bookings/'.$b->id.'/crm')->assertOk()
        ->assertJsonPath('data.booking.fulfillment_only',true)->assertJsonMissingPath('data.booking.total_price')->assertJsonPath('data.payments',[]);
    expect(AccessScope::canCollectBooking($this->oldOwner,$b))->toBeTrue()->and(AccessScope::canCollectBooking($this->newOwner,$b))->toBeFalse();
    $this->actingAs($this->oldOwner)->getJson('/api/admin/bookings/'.$b->id.'/crm')->assertOk()->assertJsonPath('data.booking.history_readonly',true)->assertJsonPath('data.booking.can_collect_remaining',true);
    $this->putJson('/api/admin/bookings/'.$b->id.'/dashboard',['notes'=>'must not change'])->assertForbidden();
});
it('keeps transferred member amounts with the financial owner and attendance with the operator',function(){
    $p=ClassProgram::create(['name'=>'Continuing class','venue_id'=>$this->venue->id,'mapped_owner_user_id'=>$this->oldOwner->id,'owner_user_id'=>(string)$this->oldOwner->id,'currency'=>'QAR','monthly_price'=>100]);
    $m=ProviderMember::create(['program_id'=>$p->id,'name'=>'Continuing member','starts_on'=>now()->subDay()->toDateString(),'currency'=>'QAR','created_by'=>$this->admin->id,'status'=>'active','agreed_fee'=>100,'billing_interval'=>'once']);
    reassignmentCommit($this,reassignmentReview($this,$this->destination->id,['program_ids'=>[$p->id]])->assertOk())->assertOk();
    $this->actingAs($this->newOwner)->getJson('/api/admin/provider-members/'.$m->id)->assertOk()->assertJsonPath('data.member.fulfillment_only',true)->assertJsonMissingPath('data.member.agreed_fee')->assertJsonPath('data.payments',[]);
    $this->actingAs($this->oldOwner)->getJson('/api/admin/provider-members/'.$m->id)->assertOk()->assertJsonPath('data.member.history_readonly',true)->assertJsonPath('data.member.can_collect',true);
    expect(\App\Support\MembershipFinancialAccess::canOperate($this->newOwner,$m))->toBeTrue()->and(\App\Support\MembershipFinancialAccess::canCollect($this->newOwner,$m))->toBeFalse();
});
it('can cancel a scheduled change without touching ownership',function(){
    $review=reassignmentReview($this,null,['effective_at'=>now()->addDay()->toIso8601String()])->assertOk();
    reassignmentCommit($this,$review)->assertOk();$id=$review->json('data.transfer.id');
    $this->postJson('/api/admin/venues/'.$this->venue->id.'/transfers/'.$id.'/cancel')->assertOk()->assertJsonPath('data.transfer.status','cancelled');
    $this->travel(2)->days();app(VenueReassignmentService::class)->activate(VenueBusinessTransfer::find($id));
    expect((int)$this->venue->fresh()->business_id)->toBe($this->source->id);
});
it('collects a retained arrival payment for the original owner without changing its amount or recipient',function(){
    $b=reassignmentBooking($this);
    $p=\App\Models\Payment::withoutEvents(fn()=>\App\Models\Payment::forceCreate(['booking_id'=>$b->id,'user_id'=>$this->oldOwner->id,'payment_id'=>'QA-ARRIVAL','amount'=>100,'currency'=>'QAR','type'=>'remaining','method'=>'cash','status'=>'pending','date'=>now()->toDateString(),'financial_context'=>['operator'=>'provider','business_id'=>$this->source->id]]));
    reassignmentCommit($this,reassignmentReview($this,$this->destination->id)->assertOk())->assertOk();
    $this->actingAs($this->newOwner)->putJson('/api/admin/bookings/'.$b->id.'/payments/'.$p->id.'/collect',['method'=>'cash'])->assertForbidden();
    $this->actingAs($this->oldOwner)->putJson('/api/admin/bookings/'.$b->id.'/payments/'.$p->id.'/collect',['method'=>'cash','discount'=>1])->assertUnprocessable();
    $this->putJson('/api/admin/bookings/'.$b->id.'/payments/'.$p->id.'/collect',['method'=>'cash'])->assertOk();
    expect($p->fresh()->status)->toBe('paid')->and((float)$p->fresh()->amount)->toBe(100.0)->and((int)$p->fresh()->financial_context['business_id'])->toBe($this->source->id);
});
it('rehearses preview venue transfers with every fixture rolled back',function(){
    $before=DB::table('venue_business_transfers')->count();
    config(['preview.enabled'=>true,'preview.workspace'=>true,'database.connections.mysql.database'=>'bookboll_preview']);
    $code=\Illuminate\Support\Facades\Artisan::call('preview:verify-venue-transfers');
    $this->assertSame(0,$code,\Illuminate\Support\Facades\Artisan::output());
    expect(DB::table('venue_business_transfers')->count())->toBe($before);
});
it('lists future fulfillment without leaking payment summaries or exposing past service records',function(){
    $future=reassignmentBooking($this);
    $past=reassignmentBooking($this,['date'=>now()->subWeek()->toDateString()]);
    reassignmentCommit($this,reassignmentReview($this,$this->destination->id)->assertOk())->assertOk();
    $this->actingAs($this->newOwner)->getJson('/api/admin/bookings/dashboard')->assertOk()
        ->assertJsonCount(1,'data.bookings')->assertJsonPath('data.bookings.0.id',(string)$future->id)
        ->assertJsonMissingPath('data.bookings.0.recorded_payment_summary')->assertJsonMissingPath('data.bookings.0.total_price');
    $this->getJson('/api/admin/bookings/'.$past->id.'/crm')->assertForbidden();
    $this->getJson('/api/admin/bookings/dashboard?analytics_only=1')->assertOk()->assertJsonPath('data.activity.matched',1)->assertJsonPath('data.activity.sales',[]);
    $this->getJson('/api/admin/bookings/calendar-dashboard?from='.$past->date.'&to='.$future->date)->assertOk()->assertJsonCount(1,'data.bookings');
});
it('separates historical offline receipt indexes and downloads after collection rights change',function(){
    $p=ClassProgram::create(['name'=>'Receipt privacy','venue_id'=>$this->venue->id,'mapped_owner_user_id'=>$this->oldOwner->id,'owner_user_id'=>(string)$this->oldOwner->id,'currency'=>'QAR','monthly_price'=>100]);
    $m=ProviderMember::create(['program_id'=>$p->id,'name'=>'Receipt member','starts_on'=>now()->subDay()->toDateString(),'currency'=>'QAR','created_by'=>$this->admin->id,'status'=>'active','agreed_fee'=>100,'billing_interval'=>'once']);
    $old=\App\Models\ProviderMemberPayment::create(['member_id'=>$m->id,'method'=>'cash','amount'=>100,'paid_on'=>now()->toDateString(),'request_id'=>'old-'.uniqid(),'recorded_by'=>$this->oldOwner->id,'financial_context'=>['business_id'=>$this->source->id]]);
    reassignmentCommit($this,reassignmentReview($this,$this->destination->id,['program_ids'=>[$p->id]])->assertOk())->assertOk();
    $c=FinancialContract::where('subject_type','member')->where('subject_id',$m->id)->firstOrFail();
    $c->assignments()->create(['version'=>3,'business_id'=>$this->destination->id,'operator'=>'provider','effective_at'=>now(),'terms'=>['scope'=>'financial_handover'],'created_at'=>now()]);
    $new=\App\Models\ProviderMemberPayment::create(['member_id'=>$m->id,'method'=>'cash','amount'=>100,'paid_on'=>now()->toDateString(),'request_id'=>'new-'.uniqid(),'recorded_by'=>$this->newOwner->id,'financial_context'=>['business_id'=>$this->destination->id]]);
    DB::table('provider_member_activity')->insert(['member_id'=>$m->id,'actor_id'=>$this->newOwner->id,'action'=>'Payment recorded','details'=>json_encode(['amount'=>123,'reference'=>'private-new-owner']),'created_at'=>now()]);
    foreach([[$this->oldOwner,$old,$new],[$this->newOwner,$new,$old]] as [$actor,$own,$other]){
        $this->actingAs($actor)->getJson('/api/admin/offline-membership-receipts')->assertOk()->assertJsonPath('data.total',1)->assertJsonPath('data.data.0.id',$own->id);
        $this->getJson('/api/admin/provider-members/'.$m->id.'/payments/'.$other->id.'/receipt')->assertForbidden();
        $this->getJson('/api/admin/provider-members/'.$m->id)->assertOk()->assertJsonPath('data.activity',[]);
    }
    foreach(['paid','due','overdue'] as $status) $this->actingAs($this->oldOwner)->getJson('/api/admin/provider-members?payment_status='.$status)->assertOk()->assertJsonPath('data.total',0);
});
