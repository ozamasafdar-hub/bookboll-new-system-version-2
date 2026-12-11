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
 foreach([C::REFUND_STRIPE,C::VIEW_CUSTOMER_WALLETS,C::MANAGE_CREDIT_HOLDS,C::PLATFORM_ADMIN,C::MANAGE_GEOGRAPHY] as $cap)expect($u->hasCapability($cap))->toBeFalse();
 if($role!=='provider_admin')expect($u->hasCapability(C::MANAGE_PAYOUTS))->toBeFalse();
 if(in_array($role,['provider_viewer','guard']))foreach([C::MANAGE_BOOKINGS,C::ACCEPT_PAYMENTS,C::REFUND_CREDIT,C::EXPORT_PAYMENTS] as $cap)expect($u->hasCapability($cap))->toBeFalse();
 }
 foreach(['facility_admin','provider_supervisor','staff'] as $role){$u=providerActor($role);expect($u->hasCapability(C::ACCEPT_PAYMENTS))->toBeTrue()->and($u->hasCapability(C::VIEW_WALLET))->toBeFalse()->and($u->hasCapability(C::EXPORT_BOOKINGS))->toBeFalse();}
});
it('requires an explicit credit refund grant for operational staff and respects revoked prerequisites',function(){
 [$owner,$b]=providerFixture();$staff=providerActor('staff',['owner_user_id'=>$owner->id]);
 expect(PaymentRefundAccess::canRefund($staff))->toBeFalse();
 $staff->update(['custom_permissions'=>['grant'=>[C::REFUND_CREDIT,C::EXPORT_PAYMENTS]]]);expect(PaymentRefundAccess::canRefund($staff->fresh()))->toBeTrue();
 $staff->update(['custom_permissions'=>['grant'=>[C::REFUND_CREDIT,C::EXPORT_PAYMENTS],'revoke'=>[C::VIEW_PAYMENTS]]]);
 foreach([C::REFUND_CREDIT,C::ACCEPT_PAYMENTS,C::EXPORT_PAYMENTS] as $cap)expect($staff->fresh()->hasCapability($cap))->toBeFalse();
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
