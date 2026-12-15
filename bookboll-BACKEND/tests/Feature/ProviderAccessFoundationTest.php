<?php
use App\Models\{User,Business,BusinessMembership,Venue,Listing,ClassProgram,Booking};
use App\Support\{Capabilities as C,AccessScope,RoleGrantGuard,PaymentRefundAccess};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
uses(RefreshDatabase::class);
beforeEach(function(){config(['preview.workspace'=>true]);Mail::fake();foreach(array_merge(C::providerRoles(),['super_admin']) as $r)Role::findOrCreate($r,'web');});
function providerActor(string $role,array $attrs=[]):User{$u=User::factory()->create(array_merge(['status'=>'active'],$attrs));$u->assignRole($role);return $u->fresh();}
function providerFixture():array{
 $owner=providerActor('provider_admin');$b=Business::create(['name'=>'Provider access QA','username'=>uniqid('pa-'),'owner_id'=>$owner->id,'legacy_owner_id'=>$owner->id,'status'=>'active']);
 BusinessMembership::create(['business_id'=>$b->id,'user_id'=>$owner->id,'role'=>'owner','scope'=>'all','status'=>'active','version'=>1]);
 $v=Venue::forceCreate(['name'=>'Inside','business_id'=>$b->id,'owner_user_id'=>$owner->id]);
 $v2=Venue::forceCreate(['name'=>'Second','business_id'=>$b->id,'owner_user_id'=>$owner->id]);
 return [$owner,$b,$v,$v2];
}
it('keeps provider defaults and hard ceilings consistent for all roles',function(){
 foreach(C::providerRoles() as $role){$u=providerActor($role,['custom_permissions'=>['grant'=>C::all()]]);
 foreach([C::REFUND_CREDIT,C::REFUND_STRIPE,C::VIEW_CUSTOMER_WALLETS,C::MANAGE_CREDIT_HOLDS,C::PLATFORM_ADMIN,C::MANAGE_GEOGRAPHY] as $cap)expect($u->hasCapability($cap))->toBeFalse();
 if($role!=='provider_admin')expect($u->hasCapability(C::MANAGE_PAYOUTS))->toBeFalse();
 if(in_array($role,['provider_viewer','guard']))foreach([C::MANAGE_BOOKINGS,C::ACCEPT_PAYMENTS,C::REFUND_CREDIT,C::EXPORT_PAYMENTS] as $cap)expect($u->hasCapability($cap))->toBeFalse();
 }
 foreach(['facility_admin','provider_supervisor','staff'] as $role){$u=providerActor($role);expect($u->hasCapability(C::ACCEPT_PAYMENTS))->toBeTrue()->and($u->hasCapability(C::VIEW_WALLET))->toBeFalse()->and($u->hasCapability(C::EXPORT_BOOKINGS))->toBeFalse();}
});
it('ignores legacy provider refund grants and respects payment export prerequisites',function(){
 [$owner,$b]=providerFixture();$staff=providerActor('staff',['owner_user_id'=>$owner->id]);
 expect(PaymentRefundAccess::canRefund($staff))->toBeFalse();
 $staff->update(['custom_permissions'=>['grant'=>[C::REFUND_CREDIT,C::EXPORT_PAYMENTS]]]);
 expect(PaymentRefundAccess::canRefund($staff->fresh()))->toBeFalse()
  ->and($staff->fresh()->hasCapability(C::EXPORT_PAYMENTS))->toBeTrue();
 $staff->update(['custom_permissions'=>['grant'=>[C::REFUND_CREDIT,C::EXPORT_PAYMENTS],'revoke'=>[C::VIEW_PAYMENTS]]]);
 foreach([C::REFUND_CREDIT,C::ACCEPT_PAYMENTS,C::EXPORT_PAYMENTS] as $cap)expect($staff->fresh()->hasCapability($cap))->toBeFalse();
});

it('does not turn an owner venue-creation pivot into a wallet or team restriction', function () {
 [$owner,$business,$venue,$otherVenue]=providerFixture();
 \Illuminate\Support\Facades\DB::table('user_venue')->insert(['user_id'=>$owner->id,'venue_id'=>$venue->id]);
 $staff=providerActor('staff',['owner_user_id'=>$owner->id]);
 expect(AccessScope::pinnedVenueIds($owner))->toBe([])
  ->and(AccessScope::allowedVenueIds($owner))->toEqualCanonicalizing([$venue->id,$otherVenue->id]);
 $this->actingAs($owner)->getJson('/api/admin/business-wallets')->assertOk();
 $this->putJson('/api/business/team/'.$staff->id,['custom_permissions'=>['grant'=>[C::REFUND_CREDIT]]])
  ->assertUnprocessable()->assertJsonValidationErrors('custom_permissions');
 $this->putJson('/api/business/team/'.$staff->id,['custom_permissions'=>['grant'=>[C::EXPORT_PAYMENTS]]])->assertOk();
 expect($staff->fresh()->hasCapability(C::EXPORT_PAYMENTS))->toBeTrue()
  ->and(PaymentRefundAccess::canRefund($staff->fresh()))->toBeFalse();
});

it('scopes legacy booking and payment exports to assigned listings', function () {
 [$owner,$business,$venue,$otherVenue]=providerFixture();
 $customer=User::factory()->create();$bookings=[];$payments=[];$listings=[];
 foreach ([$venue,$venue,$otherVenue] as $index=>$v) {
  $listing=Listing::forceCreate(['name'=>'Export listing '.$index,'venue_id'=>$v->id,'base_price'=>10,'slot_duration'=>60,'capacity'=>1,'payment_options'=>[]]);
  $booking=Booking::create(['venue_id'=>$v->id,'listing_id'=>$listing->id,'user_id'=>$customer->id,'subtotal'=>10,'total_price'=>10]);
  $payment=\App\Models\Payment::create(['payment_id'=>'EXPORT-'.$index,'booking_id'=>$booking->id,'user_id'=>$customer->id,'amount'=>10,'currency'=>'QAR','method'=>'cash','status'=>'paid','type'=>'full']);
  $listings[]=$listing;$bookings[]=$booking;$payments[]=$payment;
 }
 $staff=providerActor('staff',['owner_user_id'=>$owner->id,'assigned_location_ids'=>[$venue->id],'assigned_listing_ids'=>[$listings[0]->id], 'custom_permissions'=>['grant'=>[C::EXPORT_BOOKINGS,C::EXPORT_PAYMENTS]]]);
 $this->actingAs($staff);$request=\Illuminate\Http\Request::create('/','GET',['export_all'=>1]);
 expect(app(\App\Services\BookingService::class)->getBookingsForExport($request)->pluck('id')->all())->toBe([$bookings[0]->id]);
 expect(app(\App\Services\PaymentService::class)->getPaymentsForExport($request)->pluck('id')->all())->toBe([$payments[0]->id]);
 Role::findOrCreate('customer','web');$customer->assignRole('customer');
 foreach ([0,1] as $i) \App\Models\Payment::create(['payment_id'=>'EXPORT-DUE-'.$i,'booking_id'=>$bookings[$i]->id,'user_id'=>$customer->id,'amount'=>5,'currency'=>'QAR','method'=>'cash','status'=>'pending','type'=>'remaining']);
 \App\Models\Payment::create(['payment_id'=>'EXPORT-REFUNDED','booking_id'=>$bookings[0]->id,'user_id'=>$customer->id,'amount'=>100,'currency'=>'QAR','method'=>'cash','status'=>'refunded','type'=>'full']);
 $row=app(\App\Services\CustomerService::class)->getCustomersForExport($request)->firstWhere('id',$customer->id);
 expect($row)->not->toBeNull()->and($row->bookings_count)->toBe(1)
  ->and((float)$row->total_spent)->toBe(10.0)->and((float)$row->total_due_amount)->toBe(5.0);
});
it('blocks viewer writes exports and platform pages on direct routes',function(){
 [$owner]=providerFixture();$u=providerActor('provider_viewer',['owner_user_id'=>$owner->id,'custom_permissions'=>['grant'=>C::all()]]);$this->actingAs($u);
 foreach(['/api/admin/bookings/dashboard','/api/admin/payments/confirm','/api/admin/provider-members','/api/business/team'] as $p)$this->postJson($p,[])->assertForbidden();
 foreach(['/api/admin/bookings/export','/api/admin/payments/dashboard?export=1','/api/admin/customer-wallets','/api/admin/bookboll-balance','/api/admin/payments/1/processing-cost?download=1'] as $p)$this->getJson($p)->assertForbidden();
});
it('keeps empty scope inside the business and checks legacy booking ids before writes',function(){
 [$owner,$b,$v,$v2]=providerFixture();[$other,$otherBusiness,$foreign]=providerFixture();
 $staff=providerActor('staff',['owner_user_id'=>$owner->id]);expect(AccessScope::allowedVenueIds($staff))->toEqualCanonicalizing([$v->id,$v2->id]);
 $booking=Booking::create(['venue_id'=>$foreign->id,'user_id'=>User::factory()->create()->id,'total_price'=>100,'subtotal'=>100]);
 $this->actingAs($staff)->getJson('/api/admin/bookings/'.$booking->id)->assertForbidden();
 $this->postJson('/api/admin/bookings/confirm',['booking_id'=>$booking->id])->assertForbidden();
 $this->postJson('/api/admin/payments/mark-booking-paid',['booking_id'=>$booking->id])->assertForbidden();
});
it('persists listing and program restrictions and prevents wider delegation',function(){
 [$owner,$b,$v,$v2]=providerFixture();$l=Listing::forceCreate(['base_price'=>100,'slot_duration'=>1,'capacity'=>1,'payment_options'=>[],'name'=>'Inside listing','venue_id'=>$v->id]);$l2=Listing::forceCreate(['base_price'=>100,'slot_duration'=>1,'capacity'=>1,'payment_options'=>[],'name'=>'Other listing','venue_id'=>$v2->id]);
 $p=ClassProgram::forceCreate(['name'=>'Inside program','venue_id'=>$v->id,'owner_user_id'=>$owner->id]);$p2=ClassProgram::forceCreate(['name'=>'Other program','venue_id'=>$v2->id,'owner_user_id'=>$owner->id]);
 $m=providerActor('facility_admin',['owner_user_id'=>$owner->id,'assigned_location_ids'=>[$v->id],'assigned_listing_ids'=>[$l->id],'assigned_program_ids'=>[$p->id]]);
 $staff=providerActor('staff',['owner_user_id'=>$owner->id]);
 $this->actingAs($owner)->putJson('/api/business/team/'.$staff->id,['assigned_location_ids'=>[$v->id],'assigned_listing_ids'=>[$l->id],'assigned_program_ids'=>[$p->id]])->assertOk();
 expect($staff->fresh()->assigned_listing_ids)->toBe([$l->id])->and($staff->fresh()->assigned_program_ids)->toBe([$p->id]);
 expect(AccessScope::scopedProgramIds($m,[$v->id]))->toBe([$p->id]);
 $this->actingAs($m)->putJson('/api/business/team/'.$staff->id,['assigned_listing_ids'=>[]])->assertUnprocessable();
 $this->putJson('/api/business/team/'.$staff->id,['assigned_program_ids'=>[$p2->id]])->assertUnprocessable();
 $this->putJson('/api/business/team/'.$m->id,['assigned_listing_ids'=>[]])->assertUnprocessable();
 expect(RoleGrantGuard::mayGrant($m,'facility_admin'))->toBeFalse()->and(RoleGrantGuard::mayGrant($m,'provider_admin'))->toBeFalse();
 $staff->update(['assigned_location_ids'=>[],'assigned_listing_ids'=>[],'assigned_program_ids'=>[]]);
 $this->putJson('/api/business/team/'.$staff->id,['status'=>'inactive'])->assertForbidden();
});

it('limits team picker records to the business and delegated scope',function(){
 [$owner,$b,$v,$v2]=providerFixture();[$other,$foreignBusiness,$foreignVenue]=providerFixture();
 $listing=fn($venue,$name)=>Listing::forceCreate(['base_price'=>100,'slot_duration'=>1,'capacity'=>1,'payment_options'=>[],'name'=>$name,'venue_id'=>$venue->id]);
 $l=$listing($v,'Included');$l2=$listing($v,'Excluded pin');$lf=$listing($foreignVenue,'Foreign');
 $p=ClassProgram::forceCreate(['name'=>'Included program','venue_id'=>$v->id,'owner_user_id'=>$owner->id]);
 $p2=ClassProgram::forceCreate(['name'=>'Excluded program','venue_id'=>$v->id,'owner_user_id'=>$owner->id]);
 $pf=ClassProgram::forceCreate(['name'=>'Foreign program','owner_user_id'=>$other->id]);
 $m=providerActor('facility_admin',['owner_user_id'=>$owner->id,'assigned_location_ids'=>[$v->id],'assigned_listing_ids'=>[$l->id],'assigned_program_ids'=>[$p->id]]);
 $this->actingAs($m)->getJson('/api/business/team')->assertOk()->assertJsonCount(1,'data.listings')->assertJsonPath('data.listings.0.id',$l->id)->assertJsonPath('data.listings.0.location_id',$v->id)->assertJsonCount(1,'data.programs')->assertJsonPath('data.programs.0.id',$p->id);
 $admin=providerActor('super_admin');$options=\App\Support\BusinessTeamAccess::options($admin,$b);
 expect($options['listings']->pluck('id')->all())->toEqualCanonicalizing([$l->id,$l2->id]);
 expect($options['programs']->pluck('id')->all())->toEqualCanonicalizing([$p->id,$p2->id]);
});
