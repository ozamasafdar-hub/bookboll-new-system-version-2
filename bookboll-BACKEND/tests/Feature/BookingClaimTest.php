<?php
use App\Models\{Booking,BookingClaim,User,Venue,Listing,Payment};
use App\Services\{BookingClaimService,WhatsappService};
use App\Mail\BookingClaimEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Auth,Mail};
use Spatie\Permission\Models\Role;
uses(RefreshDatabase::class);
beforeEach(function(){
    config(['preview.enabled'=>false,'preview.workspace'=>false]);
    foreach(['customer','super_admin','provider_admin','provider_viewer'] as $role) Role::findOrCreate($role,'web');
    $this->walkin=User::factory()->create(['name'=>'Walk-in customer','email'=>'walkin@bookboll.local']);
    $this->walkin->assignRole('customer');
    $this->venue=Venue::create(['name'=>'Claim QA','status'=>'active','currency_override'=>'QAR']);
    $this->listing=Listing::create(['name'=>'Claim court','venue_id'=>$this->venue->id,'status'=>'active','base_price'=>100,'capacity'=>4,'slot_duration'=>60,'payment_options'=>[]]);
    $this->booking=Booking::create(['user_id'=>$this->walkin->id,'venue_id'=>$this->venue->id,'listing_id'=>$this->listing->id,'date'=>'2027-02-01','start_time'=>'12:00','end_time'=>'13:00','duration'=>1,'status'=>'pending','subtotal'=>100,'total_price'=>100,'origin'=>'manual_admin']);
    $this->service=app(BookingClaimService::class);
    $this->contact=['channel'=>'email','contact'=>'claim@example.org'];
    [$this->invitation,$this->token]=$this->service->create($this->booking,$this->contact);
});
it('keeps walk-ins anonymous until an explicit claim and transfers booking and payment ownership atomically',function(){
    $payment=Payment::create(['payment_id'=>'claim-test-payment','booking_id'=>$this->booking->id,'user_id'=>$this->walkin->id,'amount'=>100,'status'=>'pending','type'=>'full','method'=>'cash']);
    $this->postJson('/api/customer/booking-claims/inspect',['token'=>$this->token])->assertOk()->assertJsonPath('data.date','2027-02-01');
    expect($this->booking->fresh()->user_id)->toBe($this->walkin->id);
    expect($this->invitation->token_hash)->not->toBe($this->token);
    $res=$this->postJson('/api/customer/booking-claims/claim',['token'=>$this->token,'name'=>'Claim customer'])->assertOk();
    $user=User::findOrFail($res->json('data.user.id'));
    expect($user->email)->toBe('claim@example.org')->and($user->email_verified_at)->not->toBeNull();
    expect($user->hasRole('customer'))->toBeTrue()->and($user->marketing_email)->toBeFalsy();
    expect($this->booking->fresh()->user_id)->toBe($user->id)->and($payment->fresh()->user_id)->toBe($user->id);
    expect((float)$this->booking->fresh()->total_price)->toBe(100.0)->and((float)$payment->fresh()->amount)->toBe(100.0);
    expect($this->walkin->fresh()->name)->toBe('Walk-in customer')->and($this->walkin->fresh()->email)->toBe('walkin@bookboll.local');
    $this->postJson('/api/customer/booking-claims/claim',['token'=>$this->token])->assertStatus(410);
});
it('signs existing customer-only accounts in by email without granting staff access',function(){
    $user=User::factory()->create(['email'=>$this->contact['contact']]);$user->assignRole('customer');
    $this->postJson('/api/customer/booking-claims/claim',['token'=>$this->token])->assertOk()->assertJsonPath('data.user.id',$user->id);
    expect($user->tokens()->count())->toBe(1);
    // Customer status/password changes revoke this established session type.
    expect($user->tokens()->first()->name)->toBe('bookboll-customer-login-api-token');
});
it('requires regular authentication for privileged accounts',function(){
    $user=User::factory()->create(['email'=>$this->contact['contact']]);$user->assignRole(['customer','super_admin']);
    $this->postJson('/api/customer/booking-claims/claim',['token'=>$this->token])->assertUnauthorized();
    expect($user->tokens()->count())->toBe(0)->and($this->invitation->fresh()->claimed_at)->toBeNull();
});
it('does not claim expired cancelled reassigned or blocked-account bookings',function(){
    $this->invitation->update(['expires_at'=>now()->subMinute()]);
    $this->postJson('/api/customer/booking-claims/claim',['token'=>$this->token])->assertStatus(410);
    $this->invitation->update(['expires_at'=>now()->addHour()]);
    $this->booking->update(['status'=>'cancelled']);
    $this->postJson('/api/customer/booking-claims/claim',['token'=>$this->token])->assertStatus(409);
    $user=User::factory()->create(['email'=>$this->contact['contact'],'status'=>'blocked']);$user->assignRole('customer');
    $this->booking->update(['status'=>'pending']);
    $this->postJson('/api/customer/booking-claims/claim',['token'=>$this->token])->assertForbidden();
    $this->booking->update(['user_id'=>$user->id]);
    $this->postJson('/api/customer/booking-claims/claim',['token'=>$this->token])->assertStatus(409);
});
it('requires account authentication for phone claims and rejects mismatching contacts',function(){
    $this->invitation->update(['channel'=>'phone','contact'=>'+97455551111']);
    expect(BookingClaim::where('token_hash',hash('sha256',$this->token))->count())->toBe(1);
    expect($this->invitation->fresh()->claimed_at)->toBeNull()->and($this->invitation->fresh()->expires_at->isFuture())->toBeTrue();
    $this->postJson('/api/customer/booking-claims/claim',['token'=>$this->token])->assertUnauthorized();
    $user=User::factory()->create(['phone'=>'+97455552222']);$user->assignRole('customer');
    $this->actingAs($user,'sanctum')->postJson('/api/customer/booking-claims/claim',['token'=>$this->token])->assertForbidden();
    $user->update(['phone'=>null]);
    $this->postJson('/api/customer/booking-claims/claim',['token'=>$this->token])->assertOk();
    expect($user->fresh()->phone)->toBe('+97455551111')->and($this->booking->fresh()->user_id)->toBe($user->id);
});
it('rejects claiming an email invitation while signed into a different account',function(){
    $user=User::factory()->create();$user->assignRole('customer');
    $this->actingAs($user,'sanctum')->postJson('/api/customer/booking-claims/claim',['token'=>$this->token])->assertForbidden();
    expect($this->invitation->fresh()->claimed_at)->toBeNull();
});
it('keeps messages disabled but allows existing customers to claim their own Railway preview invitation',function(){
    Mail::fake();config(['preview.enabled'=>true,'preview.workspace'=>true]);
    $result=$this->service->deliver($this->invitation,$this->token);
    expect($result['status'])->toBe('preview')->and($result['preview_url'])->toContain('/claim-booking#token=');
    Mail::assertNothingSent();
    $user=User::factory()->create(['email'=>$this->contact['contact']]);$user->assignRole('customer');
    $user->workspace_access=false;$user->save();
    $this->postJson('/api/customer/booking-claims/claim',['token'=>$this->token])->assertOk()->assertJsonPath('data.user.id',$user->id);
    expect($user->tokens()->count())->toBe(1)->and((bool)$user->fresh()->workspace_access)->toBeFalse();
});
it('sends an email claim link and reports failed WhatsApp delivery without losing the booking',function(){
    Mail::fake();
    expect($this->service->deliver($this->invitation,$this->token)['status'])->toBe('sent');
    Mail::assertSent(BookingClaimEmail::class,fn($mail)=>str_contains($mail->claimUrl,$this->token)&&$mail->hasTo($this->contact['contact']));
    $this->invitation->update(['channel'=>'phone','contact'=>'+97455551111']);
    $mock=Mockery::mock(WhatsappService::class);$mock->shouldReceive('platformSender')->once()->andReturn([]);
    $mock->shouldReceive('sendTemplate')->once()->withArgs(fn($sender,$body)=>$body['to']==='+97455551111'&&str_contains($body['variables'][0],$this->token))->andReturn(['ok'=>false]);
    app()->instance(WhatsappService::class,$mock);
    expect($this->service->deliver($this->invitation,$this->token)['status'])->toBe('failed');
    expect($this->booking->fresh()->user_id)->toBe($this->walkin->id);
});
it('validates walk-in contact and refuses to mix it with a selected customer',function(){
    foreach([['walk_in_channel'=>'phone','walk_in_contact'=>'123'],['walk_in_channel'=>'email','walk_in_contact'=>'bad'],['walk_in_channel'=>'email','walk_in_contact'=>'good@example.org','customer_id'=>123]] as $data)
        expect(fn()=>BookingClaimService::contact($data))->toThrow(\Illuminate\Validation\ValidationException::class);
    expect(BookingClaimService::contact(['walk_in_channel'=>'phone','walk_in_contact'=>'+974 5555 1111'])['contact'])->toBe('+97455551111');
});
it('limits resend to staff with booking access and invalidates the previous link',function(){
    config(['preview.enabled'=>true,'preview.workspace'=>true]);
    $admin=User::factory()->create();$admin->assignRole('super_admin');
    $res=$this->actingAs($admin)->postJson('/api/admin/bookings/'.$this->booking->id.'/claim-invitation')->assertOk();
    expect($res->json('data.claim_delivery.status'))->toBe('preview');
    $this->postJson('/api/customer/booking-claims/inspect',['token'=>$this->token])->assertStatus(410);
    $owner=User::factory()->create();$owner->assignRole('provider_admin');
    $this->actingAs($owner)->postJson('/api/admin/bookings/'.$this->booking->id.'/claim-invitation')->assertForbidden();
});

it('creates a dashboard walk-in booking and exposes pending contact without renaming the shared customer',function(){
    Mail::fake();
    $admin=User::factory()->create();$admin->assignRole('super_admin');
    $body=['listing_id'=>$this->listing->id,'location_id'=>$this->venue->id,'booking_date'=>'2027-02-02','start_time'=>'14:00','end_time'=>'15:00','total'=>100,'payment_method'=>'cash','walk_in_channel'=>'email','walk_in_contact'=>'guest@example.org'];
    $response=$this->actingAs($admin)->postJson('/api/admin/bookings/dashboard',$body)->assertCreated();
    $id=$response->json('data.booking.id');
    expect($response->json('data.booking.customer_name'))->toBe('Walk-in customer')
        ->and($response->json('data.claim_delivery'))->toBeNull(); // Delivery is deferred until the surrounding transaction commits.
    $claim=BookingClaim::where('booking_id',$id)->firstOrFail();
    expect($claim->contact)->toBe('guest@example.org')->and($claim->expires_at->isFuture())->toBeTrue()->and($claim->delivery_status)->toBe('sent');
    Mail::assertSent(BookingClaimEmail::class);
    $this->getJson('/api/admin/bookings/'.$id.'/crm')->assertOk()->assertJsonPath('data.booking.claim_invitation.contact','guest@example.org');
});
