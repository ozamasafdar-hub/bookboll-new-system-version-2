<?php
use App\Models\{Business,ClassProgram,Listing,User,Venue};
use App\Support\ApprovalReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);
beforeEach(function () {
    // This isolated schema exercises content review, with no external payments.
    $this->withoutMiddleware(\App\Http\Middleware\RequirePaymentRelease::class);
    Role::findOrCreate('super_admin', 'web');
    $this->reviewer = User::factory()->create(['status'=>User::ACTIVE]); $this->reviewer->assignRole('super_admin');
    $this->actingAs($this->reviewer)->withHeader('from','admin-web');
    $this->reviewVenue = Venue::create(['name'=>'Review court','status'=>'active','approval_status'=>'approved']);
    $this->submission = Listing::create(['venue_id'=>$this->reviewVenue->id,'name'=>'Court A','base_price'=>100,'capacity'=>1,'slot_duration'=>60,'payment_options'=>[],'status'=>'active','approval_status'=>'pending','eligibility_status'=>'eligible']);
    $this->submission = $this->submission->fresh();
});
it('rejects stale decisions and records the reviewed version once',function () {
    $version=ApprovalReview::version($this->submission);
    $this->submission->update(['name'=>'Changed after review']);
    $path='/api/admin/approvals/listing/'.$this->submission->id.'/approve';
    $this->postJson($path,['review_version'=>$version])->assertStatus(409);
    expect(DB::table('approval_decisions')->count())->toBe(0);
    $fresh=ApprovalReview::version($this->submission->fresh());
    $this->postJson($path,['review_version'=>$fresh])->assertOk();
    $this->postJson($path,['review_version'=>$fresh])->assertStatus(409);
    expect(DB::table('approval_decisions')->count())->toBe(1)->and($this->submission->fresh()->approval_status)->toBe('approved');
});
it('requests changes without approving or disabling provider fulfillment',function () {
    $this->postJson('/api/admin/approvals/listing/'.$this->submission->id.'/request-changes',['review_version'=>ApprovalReview::version($this->submission),'admin_note'=>'Please improve the cover photo.'])->assertOk();
    expect($this->submission->fresh()->approval_status)->toBe('changes_requested')->and($this->submission->fresh()->eligibility_status)->toBe('eligible');
    expect(DB::table('approval_decisions')->value('reason'))->toBe('Please improve the cover photo.');
});
it('keeps approved content live when an edit is returned',function () {
    $this->submission->update(['approval_status'=>'approved','pending_content'=>['name'=>'Proposed new name']]);
    $this->postJson('/api/admin/approvals/listing/'.$this->submission->id.'/request-changes',['review_version'=>ApprovalReview::version($this->submission),'admin_note'=>'Revise the title.'])->assertOk();
    expect($this->submission->fresh()->name)->toBe('Court A')->and($this->submission->fresh()->approval_status)->toBe('approved');
    expect(json_decode(DB::table('approval_decisions')->value('reviewed'),true)['pending_content']['name'])->toBe('Proposed new name');
});
it('requires business and venue readiness before new publication',function () {
    $business=Business::create(['username'=>'venue-'.uniqid(),'name'=>'Pending operator','status'=>'pending']);
    $this->reviewVenue->forceFill(['business_id'=>$business->id])->save();
    $this->postJson('/api/admin/approvals/listing/'.$this->submission->id.'/approve',['review_version'=>ApprovalReview::version($this->submission->fresh())])->assertUnprocessable();
    expect($this->submission->fresh()->approval_status)->toBe('pending');
});
it('lets a pending business be approved before returning to its listing review', function () {
    $business=Business::create(['username'=>'operator-'.uniqid(),'name'=>'Pending operator','status'=>'pending']);
    $this->reviewVenue->forceFill(['business_id'=>$business->id])->save();
    $listing=$this->submission->fresh();
    $stale=ApprovalReview::version($listing);
    expect(ApprovalReview::readiness($business))->toBe([])
        ->and(ApprovalReview::prerequisites($listing))->toBe([['type'=>'business','id'=>(string)$business->id]])
        ->and(ApprovalReview::readiness($listing)[0])->toContain('Approve “Pending operator”');
    $queue=$this->getJson('/api/admin/approvals/dashboard')->assertOk()->json('data.items');
    $row=collect($queue)->first(fn($i)=>$i['_type']==='listing' && (int)$i['id']===$listing->id);
    expect($row['business_name'])->toBe('Pending operator')->and($row['prerequisites'][0]['id'])->toBe((string)$business->id);

    $this->postJson('/api/admin/approvals/business/'.$business->id.'/approve',['review_version'=>ApprovalReview::version($business->fresh())])->assertOk();
    expect($business->fresh()->status)->toBe('active')->and($listing->fresh()->approval_status)->toBe('pending');
    $this->postJson('/api/admin/approvals/listing/'.$listing->id.'/approve',['review_version'=>$stale])->assertStatus(409);
    $listing=$listing->fresh();
    expect(ApprovalReview::readiness($listing))->toBe([])->and(ApprovalReview::prerequisites($listing))->toBe([]);
    $this->postJson('/api/admin/approvals/listing/'.$listing->id.'/approve',['review_version'=>ApprovalReview::version($listing)])->assertOk();
    expect($listing->fresh()->approval_status)->toBe('approved');
});
it('corrects only accidental setup reviews without approving a business or a listing', function () {
    $owner = User::factory()->create(['status' => User::ACTIVE]);
    $business = Business::create([
        'username' => 'setup-'.uniqid(), 'name' => 'New business', 'owner_id' => $owner->id, 'status' => 'pending',
    ]);
    $setup = [
        'name' => 'New venue', 'business_id' => $business->id, 'owner_user_id' => $owner->id,
        'created_by' => $owner->id, 'status' => 'active', 'approval_status' => 'pending',
        'eligibility_status' => 'eligible', 'created_at' => '2026-12-21 15:00:00',
    ];
    Venue::withoutEvents(fn () => $this->reviewVenue->forceFill($setup)->save());
    $suspended = Business::create(['username' => 'paused-'.uniqid(), 'name' => 'Suspended operator', 'status' => 'suspended']);
    $protected = collect([
        ['submitted_at' => now()], ['submitted_by_name' => 'Owner'], ['admin_note' => 'Resubmit'],
        ['previous_snapshot' => ['name' => 'Earlier version']], ['eligibility_status' => 'paused'],
        ['eligibility_status' => 'ineligible'], ['status' => 'inactive'], ['approval_status' => 'rejected'],
        ['operator_type' => 'bookboll'], ['created_by' => $this->reviewer->id],
        ['created_at' => '2026-12-20 00:00:00'], ['business_id' => $suspended->id], [],
    ])->map(fn ($attributes) => Venue::withoutEvents(fn () => Venue::forceCreate($attributes + $setup)));
    DB::table('approval_decisions')->insert([
        'entity_type' => 'venue', 'entity_id' => (string) $protected->last()->id, 'review_version' => str_repeat('a', 64),
        'decision' => 'changes_requested', 'reviewed' => '{}', 'created_at' => now(),
    ]);
    $migration = require database_path('migrations/2026_12_21_000001_normalize_setup_venue_approvals.php');
    $migration->up();
    $migration->up();
    expect($this->reviewVenue->fresh()->approval_status)->toBe('approved')
        ->and($business->fresh()->status)->toBe('pending')
        ->and($this->submission->fresh()->approval_status)->toBe('pending')
        ->and(ApprovalReview::prerequisites($this->submission->fresh()))->toBe([['type' => 'business', 'id' => (string) $business->id]]);
    foreach ($protected as $venue) {
        expect($venue->fresh()->approval_status)->toBe($venue->approval_status);
    }
    $this->assertDatabaseCount('approval_decisions', 1);
});
it('keeps explicitly submitted venue reviews separate after business approval', function () {
    $business=Business::create(['username'=>'parent-'.uniqid(),'name'=>'New operator','status'=>'pending']);
    $this->reviewVenue->forceFill(['business_id'=>$business->id,'approval_status'=>'pending','submitted_at'=>now()])->save();
    expect(ApprovalReview::prerequisites($this->submission->fresh()))->toBe([
        ['type'=>'business','id'=>(string)$business->id],['type'=>'venue','id'=>(string)$this->reviewVenue->id],
    ]);
    $this->postJson('/api/admin/approvals/business/'.$business->id.'/approve',['review_version'=>ApprovalReview::version($business->fresh())])->assertOk();
    expect(ApprovalReview::readiness($this->submission->fresh()))->toBe(['The venue must be approved.']);
    $venue=$this->reviewVenue->fresh();
    $this->postJson('/api/admin/approvals/venue/'.$venue->id.'/approve',['review_version'=>ApprovalReview::version($venue)])->assertOk();
    expect(ApprovalReview::readiness($this->submission->fresh()))->toBe([]);
});
it('does not treat suspended businesses as pending approvals', function () {
    $business=Business::create(['username'=>'suspended-'.uniqid(),'name'=>'Suspended operator','status'=>'suspended']);
    $this->reviewVenue->forceFill(['business_id'=>$business->id])->save();
    $listing=$this->submission->fresh();
    expect(ApprovalReview::readiness($listing)[0])->toContain('is suspended')
        ->and(ApprovalReview::prerequisites($listing))->toBe([]);
    $this->postJson('/api/admin/approvals/listing/'.$listing->id.'/approve',['review_version'=>ApprovalReview::version($listing)])->assertUnprocessable();
    $this->postJson('/api/admin/approvals/business/'.$business->id.'/approve',['review_version'=>ApprovalReview::version($business->fresh())])->assertStatus(409);
    expect($business->fresh()->status)->toBe('suspended');
});
it('retires agreement creation while retaining archive reads',function () {
    $this->reviewVenue->forceFill(['operator_type'=>'bookboll'])->save();
    $this->postJson('/api/admin/venues/'.$this->reviewVenue->id.'/operating-agreements',[])->assertStatus(405);
    $this->getJson('/api/admin/venues/'.$this->reviewVenue->id.'/operating-agreements')->assertOk()->assertJsonPath('data.archived',true)->assertJsonPath('data.can_manage',false);
});
it('does not assign an explicitly company-operated membership to its previous owner',function () {
    $owner=User::factory()->create(); Business::create(['username'=>'venue-'.uniqid(),'name'=>'Old business','owner_id'=>$owner->id,'status'=>'active']);
    $this->reviewVenue->forceFill(['operator_type'=>'bookboll'])->save();
    $program=ClassProgram::create(['name'=>'Transferred membership','venue_id'=>$this->reviewVenue->id,'owner_user_id'=>(string)$owner->id,'mapped_owner_user_id'=>$owner->id,'monthly_price'=>100,'currency'=>'QAR']);
    expect(App\Support\MembershipListingPolicy::business($program))->toBeNull();
});
it('provides business review context without exposing integration or bank secrets', function () {
    $owner=User::factory()->create(['name'=>'Review owner']);
    $business=Business::create(['username'=>'review-details-'.uniqid(),'name'=>'Detailed business','status'=>'pending',
        'owner_id'=>$owner->id,'created_by'=>$this->reviewer->id,'phone'=>'+97412345678','brand_name'=>'Court club',
        'smtp_config'=>['password'=>'private-smtp-secret'],'whatsapp_config'=>['token'=>'private-wa-secret']]);
    $this->reviewVenue->forceFill(['business_id'=>$business->id])->save();
    $rows=$this->getJson('/api/admin/approvals/dashboard')->assertOk()->json('data.items');
    $row=collect($rows)->first(fn($i)=>$i['_type']==='business'&&(int)$i['id']===$business->id);
    expect($row['owner']['id'])->toBe($owner->id)->and($row['created_by_account']['id'])->toBe($this->reviewer->id)
        ->and($row['brand_name'])->toBe('Court club')->and($row['venues'][0]['listing_count'])->toBe(1)
        ->and($row)->not->toHaveKeys(['smtp_config','whatsapp_config','wallet_bank_profile'])
        ->and($row['owner'])->not->toHaveKey('password');
});
it('includes venue submission metadata and its previous snapshot for a real comparison', function () {
    $this->reviewVenue->forceFill(['approval_status'=>'pending','submitted_by_name'=>'Venue submitter',
        'submitted_at'=>'2026-12-12 08:30:00','previous_snapshot'=>['name'=>'Earlier court'],'photos'=>['https://example.com/court.jpg']])->save();
    $rows=$this->getJson('/api/admin/approvals/dashboard')->assertOk()->json('data.items');
    $row=collect($rows)->first(fn($i)=>$i['_type']==='venue'&&(int)$i['id']===$this->reviewVenue->id);
    expect($row['submitted_by_name'])->toBe('Venue submitter')->and($row['submitted_at'])->toContain('2026-12-12T08:30:00')
        ->and($row['previous_snapshot']['name'])->toBe('Earlier court')->and($row['photos'])->toHaveCount(1);
});
it('includes the reviewer in decision history and rejects blank change requests', function () {
    $url='/api/admin/approvals/listing/'.$this->submission->id.'/request-changes';
    $this->postJson($url,['review_version'=>ApprovalReview::version($this->submission),'admin_note'=>'   '])->assertUnprocessable();
    $this->postJson($url,['review_version'=>ApprovalReview::version($this->submission),'admin_note'=>'Add a cover photo.'])->assertOk();
    $this->getJson('/api/admin/approvals/dashboard')->assertOk()->assertJsonPath('data.history.0.reviewer_name',$this->reviewer->name);
});
