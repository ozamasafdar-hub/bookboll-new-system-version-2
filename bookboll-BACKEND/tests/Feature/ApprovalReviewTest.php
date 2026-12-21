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
    $this->postJson($path,['review_version'=>$version])->assertStatus(409)
        ->assertJsonPath('message', 'This submission changed after you opened it. Refresh and review the latest version.');
    expect(DB::table('approval_decisions')->count())->toBe(0);
    $fresh=ApprovalReview::version($this->submission->fresh());
    $this->postJson($path,['review_version'=>$fresh])->assertOk();
    $this->postJson($path,['review_version'=>$fresh])->assertStatus(409);
    expect(DB::table('approval_decisions')->count())->toBe(1)->and($this->submission->fresh()->approval_status)->toBe('approved');
});
it('keeps the first admin decision when a second admin acts on the same edit', function (string $type, string $first, string $second) {
    Role::findOrCreate('admin', 'web');
    $admins = User::factory()->count(2)->create(['status'=>User::ACTIVE]);
    foreach ($admins as $admin) {
        $admin->assignRole('admin');
    }

    $this->reviewVenue->update(['phone'=>'+97455222222']);
    $item = $type === 'listing' ? $this->submission : ClassProgram::create([
        'name'=>'Swim pass', 'venue_id'=>$this->reviewVenue->id, 'monthly_price'=>100,
        'currency'=>'QAR', 'show_on_marketplace'=>true, 'is_draft'=>false,
    ]);
    $original = $item->name;
    $item->update(['approval_status'=>'approved', 'pending_content'=>['name'=>'New title']]);
    $version = ApprovalReview::version($item->fresh());
    $path = "/api/admin/approvals/$type/{$item->id}/";
    $payload = static fn ($action, $note) => ['review_version'=>$version]
        + ($action === 'request-changes' ? ['admin_note'=>$note] : []);

    $this->actingAs($admins[0])->postJson($path.$first, $payload($first, 'First review'))->assertOk();
    $this->actingAs($admins[1])->postJson($path.$second, $payload($second, 'Second review'))
        ->assertStatus(409)->assertJsonPath('message', 'This version has already been reviewed.');

    $approved = $first === 'approve';
    $this->assertDatabaseCount('approval_decisions', 1);
    $this->assertDatabaseHas('approval_decisions', [
        'entity_type'=>$type, 'entity_id'=>$item->id, 'review_version'=>$version,
        'actor_id'=>$admins[0]->id, 'decision'=>$approved ? 'approved' : 'changes_requested',
        'reason'=>$approved ? null : 'First review',
    ]);
    $item->refresh();
    expect($item->name)->toBe($approved ? 'New title' : $original)
        ->and($item->approval_status)->toBe('approved')
        ->and($item->pending_content)->toBeNull();
})->with(['listing', 'program'])->with(['approve', 'request-changes'])->with(['approve', 'request-changes']);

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
it('allows the listing and membership to be decided directly without business or setup venue approvals',function () {
    $business=Business::create(['username'=>'venue-'.uniqid(),'name'=>'New operator','status'=>'pending']);
    $this->reviewVenue->forceFill(['business_id'=>$business->id,'approval_status'=>'pending','phone'=>'+97455222222'])->save();
    $program=ClassProgram::create(['name'=>'Club membership','venue_id'=>$this->reviewVenue->id,'monthly_price'=>100,
        'currency'=>'QAR','show_on_marketplace'=>true,'is_draft'=>false,'approval_status'=>'pending']);
    $items=collect($this->getJson('/api/admin/approvals/dashboard')->assertOk()->json('data.items'));
    expect($items->pluck('_type')->sort()->values()->all())->toBe(['listing','program']);
    foreach (['business'=>$business,'venue'=>$this->reviewVenue] as $kind=>$model) {
        foreach (['approve','request-changes'] as $action) {
            $this->postJson("/api/admin/approvals/$kind/{$model->id}/$action", [
                'review_version'=>ApprovalReview::version($model->fresh()),'admin_note'=>'Unnecessary',
            ])->assertStatus(409);
        }
    }
    foreach (['listing'=>$this->submission,'program'=>$program] as $kind=>$model) {
        $row=$items->firstWhere('_type',$kind);
        expect($row['prerequisites'])->toBe([])->and($row['readiness'])->toBe([]);
        $this->postJson("/api/admin/approvals/$kind/{$model->id}/approve",[
            'review_version'=>$row['review_version'],
        ])->assertOk();
        expect($model->fresh()->approval_status)->toBe('approved');
    }
    $this->assertDatabaseCount('approval_decisions',2);
});

it('excludes provider-only and draft submissions from marketplace moderation',function () {
    $this->submission->update(['show_on_marketplace'=>false]);
    $program=ClassProgram::create(['name'=>'Club membership','venue_id'=>$this->reviewVenue->id,'monthly_price'=>100,
        'currency'=>'QAR','show_on_marketplace'=>true,'is_draft'=>true,'approval_status'=>'pending']);
    $this->getJson('/api/admin/approvals/dashboard')->assertOk()->assertJsonCount(0,'data.items');
    $program->update(['is_draft'=>false,'show_on_marketplace'=>false]);
    $this->getJson('/api/admin/approvals/dashboard')->assertOk()->assertJsonCount(0,'data.items');
    foreach (['listing'=>$this->submission,'program'=>$program] as $kind=>$model) {
        $this->postJson("/api/admin/approvals/$kind/{$model->id}/approve",[
            'review_version'=>ApprovalReview::version($model->fresh()),
        ])->assertStatus(409);
    }
});

it('rejects both superseded bulk selections without approving their replacements', function () {
    $this->reviewVenue->update(['phone'=>'+97455222222']);
    $program = ClassProgram::create(['name'=>'Swim pass', 'venue_id'=>$this->reviewVenue->id,
        'monthly_price'=>100, 'currency'=>'QAR', 'show_on_marketplace'=>true, 'is_draft'=>false]);
    $old = $latest = [];
    foreach (['listing'=>$this->submission, 'program'=>$program] as $type=>$item) {
        $item->update(['approval_status'=>'approved', 'pending_content'=>['name'=>"First $type"]]);
        $selection = ['type'=>$type, 'id'=>(string) $item->id];
        $old[] = $selection + ['review_version'=>ApprovalReview::version($item->fresh())];
        $item->update(['pending_content'=>['name'=>"Latest $type"]]);
        $latest[] = $selection + ['review_version'=>ApprovalReview::version($item->fresh())];
    }
    $bulk = '/api/admin/approvals/bulk-approve';
    $this->postJson($bulk,['items'=>$old])->assertOk()->assertJsonPath('data.count',0)->assertJsonCount(2,'data.errors');
    expect(DB::table('approval_decisions')->count())->toBe(0)
        ->and($this->submission->fresh()->name)->toBe('Court A')
        ->and($program->fresh()->name)->toBe('Swim pass');
    $this->postJson($bulk,['items'=>$latest])->assertOk()->assertJsonPath('data.count',2);
    expect($this->submission->fresh()->name)->toBe('Latest listing')
        ->and($program->fresh()->name)->toBe('Latest program');
    $this->postJson($bulk,['items'=>$latest])->assertOk()->assertJsonPath('data.count',0);
    expect(DB::table('approval_decisions')->count())->toBe(2);
});

it('activates existing unreviewed providers without touching visibility, restrictions or listing decisions',function () {
    $create=fn($attrs=[])=>Business::create($attrs+['username'=>'legacy-'.uniqid(),'name'=>'Operator','status'=>'pending']);
    $owner=User::factory()->create(['business_status'=>'suspended']);
    $active=$create(['brand_enabled'=>false]);
    $other=$create(['brand_enabled'=>true]);
    $suspended=$create(['status'=>'suspended']);
    $restricted=$create(['owner_id'=>$owner->id]);
    $changes=$create();
    DB::table('approval_decisions')->insert(['entity_type'=>'business','entity_id'=>(string)$changes->id,
        'review_version'=>str_repeat('a',64),'decision'=>'changes_requested','reviewed'=>'{}','created_at'=>now()]);
    $migration=require database_path('migrations/2026_12_21_000003_activate_unreviewed_providers.php');
    $migration->activateUnreviewed();
    $migration->activateUnreviewed();
    expect($active->fresh()->status)->toBe('active')->and($active->fresh()->brand_enabled)->toBeFalse()
        ->and($other->fresh()->status)->toBe('active')->and($other->fresh()->brand_enabled)->toBeTrue()
        ->and($suspended->fresh()->status)->toBe('suspended')
        ->and($restricted->fresh()->status)->toBe('pending')->and($changes->fresh()->status)->toBe('pending')
        ->and($this->submission->fresh()->approval_status)->toBe('pending');
    foreach ([$restricted,$changes] as $operator) {
        $this->reviewVenue->forceFill(['business_id'=>$operator->id])->save();
        expect(ApprovalReview::readiness($this->submission->fresh()))->not->toBeEmpty();
    }
    $this->assertDatabaseCount('approval_decisions',1);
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
        ->and(ApprovalReview::prerequisites($this->submission->fresh()))->toBe([]);
    foreach ($protected as $venue) {
        expect($venue->fresh()->approval_status)->toBe($venue->approval_status);
    }
    $this->assertDatabaseCount('approval_decisions', 1);
});
it('retains explicit venue moderation without business approval', function () {
    $business=Business::create(['username'=>'parent-'.uniqid(),'name'=>'New operator','status'=>'pending']);
    $this->reviewVenue->forceFill(['business_id'=>$business->id,'approval_status'=>'pending','submitted_at'=>now()])->save();
    expect(ApprovalReview::prerequisites($this->submission->fresh()))->toBe([
        ['type'=>'venue','id'=>(string)$this->reviewVenue->id],
    ]);
    expect(ApprovalReview::readiness($this->submission->fresh()))->toBe(['The submitted venue changes need review.']);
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
it('keeps provider identity and integration secrets out of the listing queue', function () {
    $owner=User::factory()->create(['name'=>'Review owner']);
    $business=Business::create(['username'=>'review-details-'.uniqid(),'name'=>'Detailed business','status'=>'pending',
        'owner_id'=>$owner->id,'created_by'=>$this->reviewer->id,'phone'=>'+97412345678','brand_name'=>'Court club',
        'smtp_config'=>['password'=>'private-smtp-secret'],'whatsapp_config'=>['token'=>'private-wa-secret']]);
    $this->reviewVenue->forceFill(['business_id'=>$business->id])->save();
    $rows=$this->getJson('/api/admin/approvals/dashboard')->assertOk()->json('data.items');
    expect(collect($rows)->contains('_type','business'))->toBeFalse()
        ->and(json_encode($rows))->not->toContain('private-smtp-secret','private-wa-secret','Review owner');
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

it('applies explicit cover removals only on approval and preserves omitted fields', function () {
    $this->reviewVenue->update(['phone'=>'+97455222222']);
    $program = ClassProgram::create(['name'=>'Club membership', 'venue_id'=>$this->reviewVenue->id,
        'monthly_price'=>100, 'currency'=>'QAR', 'show_on_marketplace'=>true, 'is_draft'=>false]);
    $cover = 'https://example.test/cover.jpg';
    foreach (['listing'=>$this->submission, 'program'=>$program] as $type=>$item) {
        $gallery = $type === 'program' ? 'images' : 'photos';
        $item->forceFill(['approval_status'=>'approved', 'photo_url'=>$cover, $gallery=>[$cover],
            'description'=>'Original', 'pending_content'=>['photo_url'=>null, $gallery=>[]]])->save();
        $pending = $item->fresh();
        expect($pending->photo_url)->toBe($cover)->and($pending->{$gallery})->toBe([$cover]);
        $this->postJson("/api/admin/approvals/$type/{$item->id}/approve",
            ['review_version'=>ApprovalReview::version($pending)])->assertOk();
        $live = $item->fresh();
        expect($live->approval_status)->toBe('approved')->and($live->pending_content)->toBeNull()
            ->and($live->photo_url)->toBeNull()->and($live->{$gallery})->toBe([])
            ->and($live->description)->toBe('Original');
    }
});
