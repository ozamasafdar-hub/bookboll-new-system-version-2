<?php
use App\Models\{User, Venue, Business, ClassProgram, ProviderMember, ProviderMemberPayment};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
uses(RefreshDatabase::class);
beforeEach(function(){
    foreach(['super_admin','provider_admin','provider_viewer','staff'] as $r) Role::findOrCreate($r,'web');
    $this->owner=User::factory()->create(['status'=>'active']);$this->owner->assignRole('provider_admin');
    $this->business=Business::create(['name'=>'Manual QA','username'=>'manual-qa','owner_id'=>$this->owner->id,'plan'=>'free']);
    $this->venue=Venue::create(['name'=>'Manual QA venue','business_id'=>$this->business->id,'owner_user_id'=>$this->owner->id,'currency_override'=>'QAR','status'=>'active','maps_url'=>'https://maps.google.com/?q=0,0','min_advance_booking'=>0,'max_bookings_per_slot'=>1]);
    $this->program=ClassProgram::create(['name'=>'Gym access','venue_id'=>$this->venue->id,'mapped_owner_user_id'=>$this->owner->id,'owner_user_id'=>(string)$this->owner->id,'status'=>'inactive','is_draft'=>true,'currency'=>'QAR']);
    $this->data=['program_id'=>$this->program->id,'name'=>'QA Offline Member','starts_on'=>now()->subDay()->toDateString(),'ends_on'=>now()->addMonth()->toDateString(),'agreed_fee'=>250,'currency'=>'QAR'];
    $this->actingAs($this->owner)->withHeader('from','admin-web');
});
function manualMember($t,array $data=[]){return ProviderMember::create(array_merge($t->data,['status'=>'active','created_by'=>$t->owner->id],$data));}
it('keeps offline receipt ownership and fee history immutable after the program changes business',function (int $rate) {
    $this->program->forceFill(['offline_commission_rate'=>$rate])->save();
    $member=manualMember($this);$member=app(\App\Services\ProviderMemberLedger::class)->sync($member);
    $charge=$member->charges()->firstOrFail();
    $makeReceipt=fn()=>ProviderMemberPayment::create(['member_id'=>$member->id,'charge_id'=>$charge->id,'request_id'=>(string)Str::uuid(),'amount'=>100,'method'=>'cash','paid_on'=>now()->toDateString(),'recorded_by'=>$this->owner->id]);
    $fees=app(\App\Services\MembershipOfflineFees::class);$first=$makeReceipt();$fees->record($member,$first);
    \App\Support\MembershipContractOwner::capture($member);
    $newOwner=User::factory()->create(['status'=>'active']);$newOwner->assignRole('provider_admin');
    $newBusiness=Business::create(['owner_id'=>$newOwner->id,'name'=>'New operator','username'=>'new-'.Str::random(10),'status'=>'active']);
    $this->venue->forceFill(['business_id'=>$newBusiness->id,'owner_user_id'=>$newOwner->id])->save();
    $this->program->forceFill(['operator_type'=>'provider','operating_business_id'=>$newBusiness->id,'mapped_owner_user_id'=>$newOwner->id,'owner_user_id'=>(string)$newOwner->id,'offline_commission_rate'=>12])->save();
    $second=$makeReceipt();$fees->record($member->fresh(),$second);$fees->record($member->fresh(),$first->fresh());
    foreach([$first,$second] as $receipt) expect($receipt->fresh()->financial_context['business_id'])->toBe($this->business->id)->and($receipt->fresh()->platform_fee_minor)->toBe(0);
    expect(\App\Models\BusinessWalletDebt::where('type','membership_fee')->count())->toBe(0);
    $legacy=$makeReceipt();
    $report=app(\App\Services\OfflineMembershipReport::class);
    expect(collect($report->rows($this->owner))->pluck('member_receipt_id')->unique()->values()->all())->toBe([$first->id,$second->id]);
    expect($report->rows($newOwner))->toBe([]);
    $admin=User::factory()->create(['status'=>'active']);$admin->assignRole('super_admin');
    $review=collect($report->rows($admin))->firstWhere('member_receipt_id',$legacy->id);
    expect($review['category'])->toBe('unclassified')->and($review['recipient_kind'])->toBe('unknown');
})->with([0,4]);
it('allows a free provider without a gateway or customer account to add and manage an offline member',function(){
    $this->postJson('/api/admin/provider-members',$this->data)->assertOk()->assertJsonPath('data.member.name','QA Offline Member');
    $this->getJson('/api/admin/provider-members')->assertOk()->assertJsonPath('data.total',1);
    $this->assertDatabaseCount('payments',0);$this->assertDatabaseCount('class_subscriptions',0);$this->assertDatabaseCount('provider_wallets',0);
    $id=ProviderMember::first()->id;
    $this->putJson('/api/admin/provider-members/'.$id,array_merge($this->data,['guardian_name'=>'QA Parent','phone'=>'+97400000000']))->assertOk();
    $this->getJson('/api/admin/provider-members/'.$id)->assertOk()->assertJsonPath('data.member.guardian_name','QA Parent')->assertJsonCount(2,'data.activity');
});
it('keeps fixed calendar enrolments on one agreed period and enforces their dates on attendance', function () {
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-03-01','Asia/Qatar'));
    $this->venue->update(['timezone_override'=>'Asia/Qatar']);
    $this->program->update(['billing_interval'=>'session','monthly_price'=>125,'listing_details'=>['type'=>'drop_in','session_count'=>1,
        'access_window'=>'fixed','term_starts_on'=>'2027-03-10','term_ends_on'=>'2027-03-10','cancel_mode'=>'period_end']]);
    $url='/api/admin/provider-members';
    $data=array_replace($this->data,['starts_on'=>'2027-01-01','ends_on'=>'2027-09-01','agreed_fee'=>1,'billing_interval'=>'monthly']);
    $member=$this->postJson($url,$data)->assertOk()->assertJsonPath('data.member.effective_status','upcoming')
        ->assertJsonPath('data.member.starts_on','2027-03-10')->assertJsonPath('data.member.ends_on','2027-03-10')
        ->assertJsonPath('data.member.billing_interval','once')->assertJsonPath('data.member.total_due',125)->json('data.member');
    $this->getJson($url)->assertOk()->assertJsonPath('data.programs.0.access_window','fixed')->assertJsonPath('data.programs.0.term_ends_on','2027-03-10');
    $plan=\App\Models\ProviderMemberPlan::create(['program_id'=>$this->program->id,'name'=>'Other','interval'=>'monthly','currency'=>'QAR','amount'=>1,'active'=>true,'created_by'=>$this->owner->id]);
    $this->postJson($url,$data+['plan_id'=>$plan->id])->assertUnprocessable();
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-03-10 00:01:00','Asia/Qatar'));
    $record=$url.'/'.$member['id'];
    $attend=fn ($date)=>$this->postJson($record.'/attendance',['attended_on'=>$date,'session'=>'class','status'=>'present']);
    $attend('2027-03-09')->assertUnprocessable();
    $attend('2027-03-10')->assertOk();
    $attend('2027-03-10')->assertOk();
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-04-10','Asia/Qatar'));
    $attend('2027-03-11')->assertUnprocessable();
    $this->postJson($url,$data)->assertUnprocessable();
    $this->getJson($record)->assertOk()->assertJsonCount(1,'data.member.charges')->assertJsonPath('data.member.next_due_on',null)
        ->assertJsonPath('data.member.effective_status','expired');
});

it('limits offline instalments to their signed dates even when access starts later and lasts longer', function () {
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-31 10:00 UTC'));
    $this->venue->update(['timezone_override'=>'Asia/Qatar']);
    $terms=['type'=>'camp','access_window'=>'fixed','term_starts_on'=>'2027-03-07','term_ends_on'=>'2027-06-15','promotion'=>'package',
        'package_payments'=>'both','package_months'=>2,'package_monthly_price'=>45,'package_upfront_price'=>80,'package_cancel'=>'period_end'];
    $this->program->update(['billing_interval'=>'term','monthly_price'=>90,'listing_details'=>$terms]);
    $url='/api/admin/provider-members';
    $body=array_replace($this->data,['starts_on'=>'2027-01-01','ends_on'=>'2027-11-01','agreed_fee'=>1]);
    $this->getJson($url)->assertOk()->assertJsonPath('data.programs.0.available_payment_options',['monthly','upfront']);
    $this->postJson($url,$body)->assertUnprocessable();
    $m=$this->postJson($url,$body+['payment_option'=>'monthly'])->assertOk()->assertJsonPath('data.member.starts_on','2027-03-07')
        ->assertJsonPath('data.member.ends_on','2027-06-15')->assertJsonPath('data.member.effective_status','upcoming')
        ->assertJsonPath('data.member.total_due',45)->assertJsonPath('data.member.next_due_on','2027-02-28')
        ->assertJsonPath('data.member.package_terms.installment_dates',['2027-01-31','2027-02-28'])->json('data.member');
    $this->postJson($url,$body+['payment_option'=>'upfront'])->assertOk()->assertJsonPath('data.member.total_due',80)
        ->assertJsonPath('data.member.charges.0.due_on','2027-01-31')->assertJsonPath('data.member.next_due_on',null);
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-04-01','Asia/Qatar'));
    $this->getJson($url.'/'.$m['id'])->assertOk()->assertJsonPath('data.member.effective_status','active')->assertJsonCount(2,'data.member.charges')
        ->assertJsonPath('data.member.total_due',90)->assertJsonPath('data.member.next_due_on',null);
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-06-01','Asia/Qatar'));
    $this->getJson($url)->assertOk()->assertJsonPath('data.programs.0.available_payment_options',['upfront']);
    $this->postJson($url,$body+['payment_option'=>'monthly'])->assertConflict();
});

it('enforces tenant boundaries on every manual operation and refuses another business programme',function(){
    $m=manualMember($this);$other=User::factory()->create(['status'=>'active']);$other->assignRole('provider_admin');Business::create(['owner_id'=>$other->id,'name'=>'Other','username'=>'other-manual']);$this->actingAs($other);
    $this->getJson('/api/admin/provider-members')->assertOk()->assertJsonPath('data.total',0)->assertJsonCount(0,'data.programs');
    $this->getJson('/api/admin/provider-members/'.$m->id)->assertNotFound();
    $this->postJson('/api/admin/provider-members',$this->data)->assertNotFound();
    $this->putJson('/api/admin/provider-members/'.$m->id,$this->data)->assertNotFound();
    $this->postJson('/api/admin/provider-members/'.$m->id.'/state',['status'=>'cancelled','reason'=>'QA'])->assertNotFound();
    $this->postJson('/api/admin/provider-members/'.$m->id.'/attendance',['attended_on'=>now()->toDateString(),'session'=>'6pm','status'=>'present'])->assertNotFound();
    $this->postJson('/api/admin/provider-members/'.$m->id.'/payments',['request_id'=>(string)Str::uuid(),'amount'=>10,'paid_on'=>now()->toDateString(),'method'=>'cash'])->assertNotFound();
    $this->postJson('/api/admin/provider-members/'.$m->id.'/payments/1/void',['reason'=>'QA'])->assertNotFound();
});
it('denies every writer to read-only staff',function(){
    $m=manualMember($this);$viewer=User::factory()->create(['provider_id'=>$this->owner->id]);$viewer->assignRole('provider_viewer');$this->actingAs($viewer);
    foreach([['POST','/api/admin/provider-members'],['PUT','/api/admin/provider-members/'.$m->id],['POST','/api/admin/provider-members/'.$m->id.'/state'],['POST','/api/admin/provider-members/'.$m->id.'/attendance'],['POST','/api/admin/provider-members/'.$m->id.'/payments'],['POST','/api/admin/provider-members/'.$m->id.'/payments/1/void']] as [$method,$url]) $this->json($method,$url,[])->assertForbidden();
});
it('records attendance per member date and session without duplicate checkins or financial writes',function(){
    $m=manualMember($this);$url='/api/admin/provider-members/'.$m->id.'/attendance';$d=['attended_on'=>now()->toDateString(),'session'=>'6pm','status'=>'present'];
    $this->postJson($url,$d)->assertOk();$this->postJson($url,$d)->assertOk();$this->assertDatabaseCount('provider_member_attendance',1);
    $this->postJson($url,array_merge($d,['session'=>'7pm','status'=>'absent']))->assertOk();$this->assertDatabaseCount('provider_member_attendance',2);
    $this->postJson($url,array_merge($d,['attended_on'=>now()->addDay()->toDateString()]))->assertUnprocessable();
    $this->postJson($url,array_merge($d,['attended_on'=>now()->subYear()->toDateString()]))->assertUnprocessable();
    $this->assertDatabaseCount('payments',0);$this->assertDatabaseCount('class_sessions',0);
});
it('supports cancellation pause reactivation expiry and renewal without contacting Stripe',function(){
    $m=manualMember($this);$url='/api/admin/provider-members/'.$m->id;
    foreach(['paused','cancelled'] as $s){$this->postJson($url.'/state',['status'=>$s,'reason'=>'Requested by member'])->assertOk();$this->postJson($url.'/attendance',['attended_on'=>now()->toDateString(),'session'=>'6pm','status'=>'present'])->assertUnprocessable();}
    $this->postJson($url.'/state',['status'=>'active','reason'=>'Rejoined'])->assertOk();
    $this->putJson($url,array_merge($this->data,['ends_on'=>now()->subDay()->toDateString()]))->assertOk();
    $this->getJson('/api/admin/provider-members?status=expired')->assertOk()->assertJsonPath('data.total',1);
    $this->putJson($url,array_merge($this->data,['ends_on'=>now()->addMonth()->toDateString()]))->assertOk();
    $this->getJson('/api/admin/provider-members?status=active')->assertOk()->assertJsonPath('data.total',1);
});
it('keeps offline receipts idempotent separate from platform money and voidable with a reason',function(){
    $m=manualMember($this);$url='/api/admin/provider-members/'.$m->id;
    $d=['request_id'=>(string)Str::uuid(),'amount'=>100,'paid_on'=>now()->toDateString(),'method'=>'bank_transfer'];
    $this->postJson($url.'/payments',$d)->assertOk();$this->postJson($url.'/payments',$d)->assertOk();
    $this->assertDatabaseCount('provider_member_payments',1);$this->assertDatabaseCount('payments',0);$this->assertDatabaseCount('wallet_transactions',0);
    $this->getJson($url)->assertOk()->assertJsonPath('data.member.balance',150);
    $this->postJson($url.'/payments',array_merge($d,['request_id'=>(string)Str::uuid(),'method'=>'stripe']))->assertUnprocessable();
    $payment=ProviderMemberPayment::first();$this->postJson($url.'/payments/'.$payment->id.'/void',[])->assertUnprocessable();
    $this->postJson($url.'/payments/'.$payment->id.'/void',['reason'=>'Duplicate paper receipt'])->assertOk();
    $this->getJson($url)->assertOk()->assertJsonPath('data.member.balance',250);
});
it('opens the exact offline receipt and downloads a scoped PDF after a retried partial collection',function(){
    $member=manualMember($this);
    $other=manualMember($this,['name'=>'Second member']);
    $path='/api/admin/provider-members/'.$member->id;
    $body=['request_id'=>(string)Str::uuid(),'amount'=>80,'paid_on'=>now()->toDateString(),'method'=>'cash'];
    $this->postJson($path.'/payments',$body)->assertOk();
    $this->postJson($path.'/payments',$body)->assertOk();
    $receipt=ProviderMemberPayment::sole();
    $this->getJson($path)->assertOk()->assertJsonCount(1,'data.payments')->assertJsonPath('data.payments.0.id',$receipt->id)
        ->assertJsonPath('data.payments.0.payment_id',null)->assertJsonPath('data.member.balance',170);
    $this->getJson('/api/admin/offline-membership-receipts?search=%23'.$receipt->id)->assertOk()
        ->assertJsonPath('data.data.0.member_id',$member->id);
    $pdf=$this->get($path.'/payments/'.$receipt->id.'/receipt')->assertOk()->assertHeader('content-type','application/pdf');
    expect($pdf->getContent())->toStartWith('%PDF-');
    $this->get('/api/admin/provider-members/'.$other->id.'/payments/'.$receipt->id.'/receipt')->assertNotFound();
    $stranger=User::factory()->create(['status'=>'active']);$stranger->assignRole('provider_admin');
    Business::create(['name'=>'Separate business','username'=>'other-'.Str::random(10),'owner_id'=>$stranger->id,'status'=>'active']);
    $this->actingAs($stranger)->getJson($path.'/payments/'.$receipt->id.'/receipt')->assertNotFound();
    $this->getJson('/api/admin/offline-membership-receipts')->assertOk()->assertJsonCount(0,'data.data');
});
it('requires a historic contract and audited confirmation to classify an orphan receipt once',function(){
    $member=manualMember($this);
    $contract=\App\Support\MembershipContractOwner::capture($member);
    $this->postJson('/api/admin/provider-members/'.$member->id.'/payments',[
        'request_id'=>(string)Str::uuid(),'amount'=>100,'paid_on'=>now()->toDateString(),'method'=>'bank_transfer'
    ])->assertOk();
    $receipt=ProviderMemberPayment::sole();
    $receipt->update(['financial_context'=>null]);
    $path='/api/admin/payments/member-receipts/'.$receipt->id.'/review';
    $this->getJson($path)->assertForbidden();
    $admin=User::factory()->create(['status'=>'active']);$admin->assignRole('super_admin');
    $this->actingAs($admin);
    $receipt->update(['created_at'=>now()->subDay()]);
    $this->getJson($path)->assertOk()->assertJsonPath('data.state','open');
    $receipt->update(['created_at'=>now()]);
    $proposal=$this->getJson($path)->assertOk()->assertJsonPath('data.state','action')
        ->assertJsonPath('data.business_id',$this->business->id)->assertJsonPath('data.net',100)->json('data');
    $body=['proof'=>$proposal['proof'],'reason'=>'Checked original signed agreement'];
    $this->postJson($path,['proof'=>$body['proof']])->assertUnprocessable();
    $this->postJson($path,['proof'=>str_repeat('a',64)]+$body)->assertConflict();
    $this->postJson($path,$body)->assertOk()->assertJsonPath('data.state','resolved');
    $this->postJson($path,$body)->assertConflict();
    expect($receipt->fresh()->financial_context['report_owner']['reviewed_by'])->toBe($admin->id);
    $this->assertDatabaseCount('payments',0);
    $this->assertDatabaseCount('business_wallet_debts',0);
    $this->getJson('/api/admin/payments/dashboard?report_version=2&group_by=stripe&presentation=receipts&search=MR-'.str_pad($receipt->id,6,'0',STR_PAD_LEFT))
        ->assertOk()->assertJsonPath('data.payments.total',1)->assertJsonPath('data.summary.0.collected_sales',100);
});

it('reports offline collections once and links assessed system fees back to their receipt',function(){
    $m=manualMember($this);
    $path='/api/admin/provider-members/'.$m->id.'/payments';
    $this->program->update(['offline_commission_rate'=>4]);
    $body=['request_id'=>(string)Str::uuid(),'amount'=>100,'paid_on'=>now()->toDateString(),'method'=>'bank_transfer'];
    $this->postJson($path,$body)->assertOk();
    $this->postJson($path,$body)->assertOk();
    $receipt=ProviderMemberPayment::sole();
    // Replay a receipt assessed before offline charges were discontinued.
    $receipt->update(['platform_fee_minor'=>400,'platform_fee_rate'=>4,'financial_context'=>array_merge($receipt->financial_context,['fee_minor'=>400,'fee_rate'=>4])]);
    \App\Models\BusinessWalletDebt::create(['business_id'=>$this->business->id,'event_key'=>'member-offline:'.$receipt->id,'type'=>'membership_fee','currency'=>$receipt->currency ?: 'QAR','amount_minor'=>400]);
    $report='/api/admin/payments/dashboard?report_version=2&group_by=stripe&search=MR-'.str_pad($receipt->id,6,'0',STR_PAD_LEFT);
    $provider=$this->getJson($report.'&presentation=payments&method=wire_transfer')->assertOk()->json('data');
    expect($provider['payments']['total'])->toBe(1)->and($provider['payments']['data'][0]['amount'])->toEqual(100)
        ->and($provider['payments']['data'][0]['net_amount'])->toEqual(96)->and($provider['summary'][0]['total_sales'])->toEqual(100);
    $admin=User::factory()->create(['status'=>'active']);$admin->assignRole('super_admin');
    $this->actingAs($admin)->getJson($report.'&presentation=receipts&amount_min=100')->assertOk()
        ->assertJsonPath('data.payments.total',1)->assertJsonPath('data.payments.data.0.amount',100)
        ->assertJsonPath('data.payments.data.0.member_receipt_id',$receipt->id)->assertJsonPath('data.summary.0.platform_fees',4)
        ->assertJsonPath('data.summary.0.bookboll_received',0)
        ->assertJsonPath('data.summary.0.current_sales_net',100)->assertJsonPath('data.summary.0.sales_net_revenue',96);
    $fees=$report.'&presentation=fees&allocation_type=offline_membership_fee';
    $this->getJson($fees)->assertOk()->assertJsonPath('data.payments.total',1)->assertJsonPath('data.payments.data.0.amount',4)
        ->assertJsonPath('data.payments.data.0.fee_posting','awaiting_conversion');
    $this->getJson($fees.'&fee_rate=4&status=awaiting_conversion&method=wallet_system_fee&amount_min=4&amount_max=4')
        ->assertOk()->assertJsonPath('data.payments.total',1)->assertJsonPath('data.payments.data.0.fee_method','wallet_system_fee');
    foreach (['fee_rate=10','status=paid','method=wire_transfer','amount_min=100'] as $filter) {
        $this->getJson($fees.'&'.$filter)->assertOk()->assertJsonPath('data.payments.total',0);
    }
    $ledger=app(\App\Services\BusinessWalletLedger::class);
    $debt=\App\Models\BusinessWalletDebt::where('event_key','member-offline:'.$receipt->id)->sole();
    $wallet=$ledger->wallet($this->business->id,'AUD');
    $entry=$ledger->entry($wallet,'debt:'.$debt->id,'offline_fee',-164,now(),['metadata'=>['member_payment_id'=>$receipt->id]]);
    $debt->update(['wallet_entry_id'=>$entry->id,'converted_at'=>now()]);
    $this->getJson($fees)->assertOk()->assertJsonPath('data.payments.total',1)->assertJsonPath('data.payments.data.0.fee_posting','posted')
        ->assertJsonPath('data.payments.data.0.currency','QAR')->assertJsonPath('data.payments.data.0.amount',4)
        ->assertJsonPath('data.summary.0.bookboll_received',4);
    $this->assertDatabaseCount('payments',0);
    $this->actingAs($this->owner)->postJson($path.'/'.$receipt->id.'/void',['reason'=>'Correcting the collection'])->assertOk();
    $this->actingAs($admin)->getJson($fees)->assertOk()->assertJsonPath('data.payments.data.0.status','voided')
        ->assertJsonPath('data.summary.0.platform_fees',0);
    $stranger=User::factory()->create(['status'=>'active']);$stranger->assignRole('provider_admin');
    Business::create(['name'=>'Separate business','username'=>'other-'.Str::random(10),'owner_id'=>$stranger->id,'status'=>'active']);
    $this->actingAs($stranger)->getJson($report.'&presentation=payments')->assertOk()->assertJsonPath('data.payments.total',0);
});
it('rejects date inversions currency changes after receipts and programme moves',function(){
    $m=manualMember($this);$url='/api/admin/provider-members/'.$m->id;
    $this->putJson($url,array_merge($this->data,['ends_on'=>now()->subMonth()->toDateString()]))->assertUnprocessable();
    $this->postJson($url.'/payments',['request_id'=>(string)Str::uuid(),'amount'=>25,'paid_on'=>now()->toDateString(),'method'=>'cash'])->assertOk();
    $this->putJson($url,array_merge($this->data,['currency'=>'USD']))->assertUnprocessable();
    $another=$this->program->replicate();$another->uuid=(string)Str::uuid();$another->save();
    $this->putJson($url,array_merge($this->data,['program_id'=>$another->id]))->assertUnprocessable();
});
it('saves different membership formats and exposes only approved public listing information',function(){
    $admin=User::factory()->create(['status'=>'active']);$admin->assignRole('super_admin');$this->actingAs($admin);
    $d=['name'=>'Ten badminton lessons','location_id'=>$this->venue->id,'monthly_price'=>100,'contact_phone'=>'+97400000000','category'=>'coaching','billing_interval'=>'package','listing_details'=>['type'=>'pack','inclusions'=>'Ten lessons with a coach','age_group'=>'Adults','level'=>'Beginner','session_count'=>10,'duration'=>'10 sessions','cancellation_policy'=>'Contact the provider'],'show_on_marketplace'=>false,'show_on_provider_site'=>false];
    $r=$this->postJson('/api/admin/subscriptions/programs',$d)->assertOk()->assertJsonPath('data.program.listing_details.type','pack');
    $p=ClassProgram::find($r->json('data.program.id'));
    $p->update(['show_on_marketplace'=>true]);
    \App\Models\MembershipListingSubscription::create(['program_id'=>$p->id,'business_id'=>$this->business->id,'payer_id'=>$this->owner->id,'amount'=>20,'currency'=>'USD','status'=>'active','paid_until'=>now()->addMonth()]);
    $this->getJson('/api/marketplace/programs/'.$p->uuid)->assertOk()->assertJsonPath('data.program.listing_details.session_count',10)
        ->assertJsonPath('data.program.listing_details.inclusions','Ten lessons with a coach')->assertJsonMissingPath('data.program.listing_details.duration');
});
it('lets scoped provider staff manage members and limits viewers to reads',function(){
    $staff=User::factory()->create(['status'=>'active']);$staff->assignRole('staff');
    \App\Models\BusinessMembership::create(['business_id'=>$this->business->id,'user_id'=>$staff->id,'role'=>'staff','scope'=>'all','status'=>'active','version'=>1]);
    $this->actingAs($staff->fresh());
    $this->postJson('/api/admin/provider-members',$this->data)->assertOk();
    $this->getJson('/api/admin/provider-members')->assertOk()->assertJsonPath('data.total',1);
    $viewer=User::factory()->create(['status'=>'active']);$viewer->assignRole('provider_viewer');
    \App\Models\BusinessMembership::create(['business_id'=>$this->business->id,'user_id'=>$viewer->id,'role'=>'provider_viewer','scope'=>'all','status'=>'active','version'=>1]);
    $this->actingAs($viewer->fresh());$this->getJson('/api/admin/provider-members')->assertOk()->assertJsonPath('data.total',1);
    $this->postJson('/api/admin/provider-members',$this->data)->assertForbidden();
});
it('stages membership information changes and publishes them only on approval',function(){
    $this->business->update(['status'=>'active']);
    $this->venue->forceFill(['approval_status'=>'approved','phone'=>'+97440000000'])->save();
    $this->program->update(['status'=>'active','is_draft'=>false,'approval_status'=>'approved','contact_phone'=>'+97400000000','listing_details'=>['type'=>'pack','inclusions'=>'Ten lessons']]);
    $d=['name'=>$this->program->name,'location_id'=>$this->venue->id,'monthly_price'=>100,'contact_phone'=>'+97400000000','listing_details'=>['type'=>'pack','inclusions'=>'Twelve lessons']];
    $this->putJson('/api/admin/subscriptions/programs/'.$this->program->id,$d)->assertOk()->assertJsonPath('data.stage_mode','content');
    expect($this->program->fresh()->listing_details['inclusions'])->toBe('Ten lessons');
    $admin=User::factory()->create(['status'=>'active']);$admin->assignRole('super_admin');$this->actingAs($admin);
    $approval=$this->postJson('/api/admin/approvals/program/'.$this->program->id.'/approve',['review_version'=>\App\Support\ApprovalReview::version($this->program->fresh())]);
    $this->assertSame(200,$approval->status(),$approval->getContent());
    expect($this->program->fresh()->listing_details['inclusions'])->toBe('Twelve lessons');
});

it('enrols at the listing price, rejects a stale offer and records offline instalments once', function () {
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-10 12:00:00','Asia/Qatar'));
    $this->program->update(['currency'=>'QAR','monthly_price'=>100,'billing_interval'=>'monthly','listing_details'=>[
        'promotion'=>'offer','offer_price'=>60,'offer_cycles'=>2,'billing_mode'=>'automatic','commitment_months'=>3,
    ]]);
    $url = '/api/admin/provider-members';
    $quote = fn () => $this->getJson($url)->assertOk()->json('data.programs.0.enrolment_options.0');
    $offer = $quote();
    expect($offer['first_amount'])->toEqual(60);
    $body = ['program_id'=>$this->program->id,'name'=>'Counter enrolment','starts_on'=>'2027-01-10','terms_source'=>'listing',
        'terms_fingerprint'=>$offer['fingerprint'],'enrolment_reference'=>(string) Str::uuid(),'agreed_fee'=>1,'currency'=>'USD','billing_interval'=>'once'];
    $this->program->update(['monthly_price'=>120]);
    $this->postJson($url,$body)->assertConflict();
    $body['terms_fingerprint']=$quote()['fingerprint'];
    $member=$this->postJson($url,$body)->assertOk()->assertJsonPath('data.member.currency','QAR')
        ->assertJsonPath('data.member.billing_interval','monthly')->assertJsonPath('data.member.total_due',60)
        ->assertJsonPath('data.member.received',0)->assertJsonPath('data.member.automatic_contract_id',null)->json('data.member.id');
    $this->postJson($url,$body)->assertOk()->assertJsonPath('data.member.id',$member);
    $this->assertDatabaseCount('provider_members',1);
    $this->assertDatabaseCount('provider_member_payments',0);
    $this->assertDatabaseCount('membership_collections',0);
    $this->program->update(['monthly_price'=>200]);
    $this->getJson("$url/$member")->assertOk()->assertJsonPath('data.member.enrolment_channel','dashboard');
    $this->postJson("$url/$member/state",['status'=>'cancelled','reason'=>'End after the commitment'])->assertOk();
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-02-10 12:00:00','Asia/Qatar'));
    $this->getJson("$url/$member")->assertOk()->assertJsonPath('data.member.next_amount',120);
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-04-10 12:00:00','Asia/Qatar'));
    $this->getJson("$url/$member")->assertOk()->assertJsonCount(3,'data.member.charges')->assertJsonPath('data.member.total_due',240)
        ->assertJsonPath('data.member.next_due_on',null)->assertJsonPath('data.member.effective_status','expired');
});

it('offers a paid offline enrolment for a trial listing and keeps incomplete listings out of checkout', function () {
    $url = '/api/admin/provider-members';
    $this->getJson($url)->assertOk()->assertJsonCount(0,'data.programs.0.enrolment_options');
    $this->program->update(['monthly_price'=>90,'billing_interval'=>'weekly','listing_details'=>[
        'promotion'=>'trial','trial_days'=>7,'trial_policy'=>'auto_charge','billing_mode'=>'automatic',
    ]]);
    $offer=$this->getJson($url)->assertOk()->assertJsonPath('data.programs.0.enrolment_options.0.online_trial',true)->json('data.programs.0.enrolment_options.0');
    $this->postJson($url,['program_id'=>$this->program->id,'name'=>'Weekly member','starts_on'=>now()->toDateString(),
        'terms_source'=>'listing','terms_fingerprint'=>$offer['fingerprint'],'enrolment_reference'=>(string) Str::uuid()])
        ->assertOk()->assertJsonPath('data.member.total_due',90)->assertJsonPath('data.member.trial_policy',null);
    $this->assertDatabaseCount('membership_collections',0);
});

it('enrols a staff member on the selected term schedule and records only the fee on the money collected', function () {
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-02-01 12:00:00','Asia/Qatar'));
    $this->program->update(['monthly_price'=>100,'billing_interval'=>'term','listing_details'=>[
        'type'=>'camp','promotion'=>'package','package_months'=>3,'package_payments'=>'both',
        'package_monthly_price'=>80,'package_upfront_price'=>210,'package_cancel'=>'term_end',
        'access_window'=>'fixed','term_starts_on'=>'2027-02-15','term_ends_on'=>'2027-05-15',
    ]]);
    $url='/api/admin/provider-members';
    $options=collect($this->getJson($url)->assertOk()->json('data.programs.0.enrolment_options'))->keyBy('payment_option');
    foreach (['monthly'=>80, 'upfront'=>210] as $method=>$first) {
        $body=['program_id'=>$this->program->id,'name'=>'Camp member '.$method,'starts_on'=>'2027-02-01','terms_source'=>'listing',
            'enrolment_reference'=>(string) Str::uuid(),'payment_option'=>$method,'terms_fingerprint'=>$options[$method]['fingerprint']];
        $member=$this->postJson($url,$body)->assertOk()->assertJsonPath('data.member.starts_on','2027-02-15')
            ->assertJsonPath('data.member.ends_on','2027-05-15')->assertJsonPath('data.member.balance',$first)
            ->assertJsonPath('data.member.next_due_on',$method==='monthly'?'2027-03-01':null)->json('data.member');
        $receipt=['request_id'=>(string) Str::uuid(),'charge_id'=>$member['charges'][0]['id'],'method'=>'cash',
            'amount'=>50,'paid_on'=>'2027-02-01','expected_offline_fee_rate'=>4];
        $record=$url.'/'.$member['id'];
        $this->postJson($record.'/payments',$receipt)->assertOk();
        $this->postJson($record.'/payments',$receipt)->assertOk();
        $this->getJson($record)->assertOk()->assertJsonCount(1,'data.payments')->assertJsonPath('data.payments.0.platform_fee',0)
            ->assertJsonPath('data.member.balance',$first-50);
    }
});

it('reports current register enrolments and scoped published event registrations',function(){
    $member = manualMember($this);
    manualMember($this);
    $member->attendance()->create(['attended_on'=>now()->toDateString(),'session'=>'Class','status'=>'present','recorded_by'=>$this->owner->id]);
    $member->attendance()->create(['attended_on'=>now()->toDateString(),'session'=>'Second class','status'=>'absent','recorded_by'=>$this->owner->id]);

    $host = User::factory()->create();
    $event = ['host_customer_id'=>$host->uuid,'title'=>'Open training','game_date'=>now()->toDateString(),
        'status'=>'open','max_players'=>10,'price_per_person'=>0,'location_id'=>$this->venue->id];
    $published = \App\Models\HostedGame::create($event+['published_at'=>now()]);
    \App\Models\HostedGame::create($event);
    \App\Models\HostedGame::create(array_replace($event,['location_id'=>null,'published_at'=>now()]));
    foreach (['accepted','pending','waitlisted','rejected'] as $status) {
        \App\Models\GameJoinRequest::create(['game_id'=>$published->id,'joiner_customer_id'=>User::factory()->create()->uuid,'status'=>$status]);
    }
    $report = $this->getJson('/api/admin/dashboard/analytics/programs')->assertOk()->json('data');
    expect($report['enrolments'])->toHaveCount(1)
        ->and($report['enrolments'][0]['members'])->toBe(2)
        ->and($report['enrolments'][0]['status'])->toBe('active')
        ->and($report['enrolments'][0]['visits'])->toBe(1)
        ->and($report['events'])->toHaveCount(1);
    foreach (['accepted','pending','waitlisted'] as $key) expect((int)$report['events'][0][$key])->toBe(1);
    $this->getJson('/api/admin/dashboard/analytics/programs?section=events')->assertOk()
        ->assertJsonCount(0,'data.enrolments')->assertJsonCount(1,'data.events');
    $this->getJson('/api/admin/dashboard/analytics/programs?section=programs')->assertOk()
        ->assertJsonCount(1,'data.enrolments')->assertJsonCount(0,'data.events');
    $this->getJson('/api/admin/dashboard/analytics/programs?section=unknown')->assertUnprocessable();
    expect(json_encode($report))->not->toContain($member->name);
    $admin = User::factory()->create(['status'=>'active']);
    $admin->assignRole('super_admin');
    $admin->venues()->attach($this->venue->id);
    $global = $this->actingAs($admin)->getJson('/api/admin/dashboard/analytics/programs?section=events')
        ->assertOk()->json('data.events');
    expect($global)->toHaveCount(2)
        ->and(collect($global)->firstWhere('id',$published->id)['accepted'])->toEqual(1);

});
