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
    $this->reviewer = User::factory()->create(); $this->reviewer->assignRole('super_admin');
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
