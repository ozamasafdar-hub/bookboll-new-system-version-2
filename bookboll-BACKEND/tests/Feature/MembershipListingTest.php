<?php
use App\Models\{User,Venue,ClassProgram,Business,BusinessSubscription,MarketSetting,MembershipListingSubscription,MembershipListingInvoice};
use App\Support\{MembershipListingPolicy as Policy,MarketSettings};
use App\Services\MembershipListingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
uses(RefreshDatabase::class);
beforeEach(function () {
    foreach (['super_admin','provider_admin','provider_viewer'] as $role) Role::findOrCreate($role, 'web');
    $this->admin = User::factory()->create(); $this->admin->assignRole('super_admin');
    $this->owner = User::factory()->create(); $this->owner->assignRole('provider_admin');
    $this->business = Business::create(['name'=>'QA Academy','username'=>'qa-academy','owner_id'=>$this->owner->id,'plan'=>'free','status'=>'active']);
    $this->venue = Venue::create(['name'=>'QA Academy venue','currency_override'=>'QAR','owner_user_id'=>$this->owner->id,'business_id'=>$this->business->id,'status'=>'active','approval_status'=>'approved','phone'=>'+97455551234','maps_url'=>'https://maps.google.com/?q=0,0','min_advance_booking'=>0,'max_bookings_per_slot'=>1]);
    $this->program = ClassProgram::create(['name'=>'QA Football','monthly_price'=>100,'currency'=>'QAR','venue_id'=>$this->venue->id,'owner_user_id'=>(string)$this->owner->id,'mapped_owner_user_id'=>$this->owner->id,'status'=>'active','is_draft'=>false,'approval_status'=>'approved','show_on_marketplace'=>true,'show_on_provider_site'=>true,'contact_phone'=>'+97455551234']);
    $this->actingAs($this->admin)->withHeader('from','admin-web');
});
it('keeps the approved membership live on both sites until the latest provider revision is approved', function () {
    $edit = '/api/admin/subscriptions/programs/'.$this->program->id;
    $review = '/api/admin/approvals/program/'.$this->program->id;
    $public = '/api/marketplace/programs/'.$this->program->uuid;
    $current = [
        'location_id' => $this->venue->id, 'name' => 'Swim club', 'description' => 'Sunday practice',
        'monthly_price' => 100, 'images' => ['https://example.org/pool.jpg'],
        'listing_details' => ['schedule' => [['weekday' => 7, 'start_time' => '09:00', 'end_time' => '10:00']]],
    ];
    $this->putJson($edit, $current)->assertOk();
    $check = function ($expected) use ($public) {
        foreach (['', '?brand_owner='.$this->owner->id] as $channel) {
            $this->getJson($public.$channel)->assertOk()
                ->assertJsonPath('data.program.name', $expected['name'])
                ->assertJsonPath('data.program.description', $expected['description'])
                ->assertJsonPath('data.program.monthly_price', $expected['monthly_price'])
                ->assertJsonPath('data.program.images', $expected['images'])
                ->assertJsonPath('data.program.listing_details.schedule', $expected['listing_details']['schedule'])
                ->assertJsonMissingPath('data.program.pending_content');
        }
    };
    $check($current);
    $proposal = [
        'name' => 'Tuesday swim', 'description' => 'Evening class', 'monthly_price' => 120,
        'images' => ['https://example.org/lanes.jpg'],
        'listing_details' => ['schedule' => [['weekday' => 2, 'start_time' => '18:00', 'end_time' => '19:00']]],
    ];
    $this->actingAs($this->owner)->putJson($edit, $proposal + ['location_id' => $this->venue->id])
        ->assertOk()->assertJsonPath('data.stage_mode', 'content')
        ->assertJsonPath('data.program.approval_status', 'approved')
        ->assertJsonPath('data.program.pending_content.name', $proposal['name']);
    $firstVersion = \App\Support\ApprovalReview::version($this->program->fresh());
    $check($current);
    $proposal['monthly_price'] = 125;
    $this->putJson($edit, ['monthly_price' => 125])->assertOk()
        ->assertJsonPath('data.program.pending_content.name', $proposal['name'])
        ->assertJsonPath('data.program.pending_content.photo_url', $proposal['images'][0])
        ->assertJsonPath('data.program.pending_content.monthly_price', 125);
    $latest = $this->program->fresh()->submitted_at;
    $this->travel(2)->seconds();
    $this->putJson($edit, ['monthly_price' => 125])->assertOk();
    expect($this->program->fresh()->submitted_at->equalTo($latest))->toBeTrue();
    $feed = $this->actingAs($this->admin)->getJson('/api/admin/notifications/feed')->assertOk()->json('data.items');
    expect(collect($feed)->where('to', '/approvals?type=program&review='.$this->program->id))->toHaveCount(1);
    $this->postJson($review.'/approve', ['review_version' => $firstVersion])->assertStatus(409);
    $check($current);
    $this->postJson($review.'/approve', ['review_version' => \App\Support\ApprovalReview::version($this->program->fresh())])->assertOk();
    $check($proposal);
    expect($this->program->fresh()->pending_content)->toBeNull();
    $this->actingAs($this->owner)->putJson($edit, ['description' => 'Replacement description'])->assertOk();
    $this->actingAs($this->admin)->postJson($review.'/request-changes', [
        'review_version' => \App\Support\ApprovalReview::version($this->program->fresh()),
        'admin_note' => 'Use the full class description.',
    ])->assertOk();
    $check($proposal);
});

it('protects an approved membership and its pending changes from a provider draft save', function () {
    $edit = '/api/admin/subscriptions/programs/'.$this->program->id;
    $this->actingAs($this->owner)->putJson($edit, [
        'name' => 'New course', 'location_id' => $this->venue->id, 'monthly_price' => 125,
    ])->assertOk();
    $this->putJson($edit, ['name' => 'Unsaved', 'location_id' => $this->venue->id, 'is_draft' => true])->assertUnprocessable();
    $program = $this->program->fresh();
    expect($program->pending_content['name'])->toBe('New course')
        ->and($program->name)->toBe('QA Football')
        ->and(Policy::visible($program))->toBeTrue()
        ->and(Policy::visible($program, (string) $this->owner->id))->toBeTrue();
});

it('publishes the computed percentage price and fixed access on both storefronts', function () {
    $url='/api/admin/subscriptions/programs';
    $this->postJson($url,['name'=>'Unpriced discount draft','is_draft'=>true,'listing_details'=>['type'=>null,'promotion'=>'offer','offer_percent'=>null]])->assertOk();
    $this->postJson($url,['name'=>'Percentage draft','is_draft'=>true,'listing_details'=>['promotion'=>'offer','offer_percent'=>15]])->assertOk();
    $body=['name'=>'Summer pass','location_id'=>$this->venue->id,'monthly_price'=>120,'billing_interval'=>'term'];
    $terms=['type'=>'time_pass','promotion'=>'offer','offer_percent'=>12.5,'offer_price'=>1,'duration_count'=>2,'duration_unit'=>'weeks','cancel_mode'=>'period_end'];
    foreach ([['duration_unit'=>null],['session_count'=>5],['offer_percent'=>100],['offer_percent'=>1.111]] as $bad) {
        $this->postJson($url,$body+['listing_details'=>array_replace($terms,$bad)])->assertUnprocessable();
    }
    $saved=$this->postJson($url,$body+['listing_details'=>$terms])->assertOk()->json('data.program');
    expect($saved['listing_details']['offer_price'])->toEqual(105);
    $body['monthly_price']=80;
    $this->putJson($url.'/'.$saved['id'],$body+['listing_details'=>$terms])->assertOk();
    $public='/api/marketplace/programs/'.$saved['uuid'];
    foreach (['','?brand_owner='.$this->owner->id] as $channel) {
        $this->getJson($public.$channel)->assertOk()->assertJsonPath('data.program.access_type','time_pass')
            ->assertJsonPath('data.program.duration_count',2)->assertJsonPath('data.program.offer_percent',12.5)->assertJsonPath('data.program.offer_price',70);
    }
    $this->getJson('/api/marketplace/programs?brand_owner='.$this->owner->id)->assertOk()->assertJsonFragment(['price'=>70,'offer_price'=>70,'offer_percent'=>12.5,'type'=>'time_pass']);
    expect(\App\Support\MembershipBillingQuote::offerMinor(1010,'KWD',['offer_percent'=>50]))->toBe(500)
        ->and(\App\Support\MembershipBillingQuote::offerMinor(101,'JPY',['offer_percent'=>50]))->toBe(50);
});

it('publishes a discounted package with the same cover and payable options on both storefronts', function () {
    $terms = [
        'promotion' => 'package', 'billing_mode' => 'automatic', 'package_months' => 3,
        'package_payments' => 'both', 'package_monthly_price' => 80, 'package_upfront_price' => 225,
        'package_cancel' => 'period_end', 'coach_enabled' => true,
        'coach_photo_url' => 'https://example.org/coach.jpg', 'coach_message' => 'See you at the pool.',
    ];
    $draft = [
        'name' => 'Winter swimming', 'location_id' => $this->venue->id, 'monthly_price' => 100,
        'category' => 'fitness', 'sport_category' => 'Swim training', 'coach_name' => 'Dana',
        'images' => ['https://example.org/pool.jpg', 'https://example.org/lane.jpg'],
    ];
    $post = fn (array $settings) => $this->postJson('/api/admin/subscriptions/programs', $draft + ['listing_details' => $settings]);
    foreach ([
        ['package_months' => 1], ['package_payments' => null], ['package_upfront_price' => 300],
        ['package_monthly_price' => null], ['package_cancel' => 'immediate'], ['package_upfront_price' => 224.999],
        ['billing_mode' => 'manual'], ['commitment_months' => 4],
    ] as $invalid) {
        $post(array_replace($terms, $invalid))->assertUnprocessable();
    }
    $saved = $post($terms)->assertOk()->json('data.program');
    $public = '/api/marketplace/programs/'.$saved['uuid'];
    foreach (['', '?brand_owner='.$this->owner->id] as $channel) {
        $this->getJson($public.$channel)->assertOk()->assertJsonPath('data.photos', $draft['images'])
            ->assertJsonPath('data.program.listing_details.coach_message', 'See you at the pool.')
            ->assertJsonPath('data.program.listing_details.package_upfront_price', 225);
    }
    $this->getJson('/api/marketplace/programs?brand_owner='.$this->owner->id)->assertOk()->assertJsonFragment([
        'price' => 80, 'standard_monthly_price' => 100, 'package_payments' => 'both', 'package_months' => 3,
    ]);
    $terms['coach_enabled'] = false;
    $terms['package_payments'] = 'upfront';
    $this->putJson('/api/admin/subscriptions/programs/'.$saved['id'], $draft + ['listing_details' => $terms])->assertOk();
    $this->getJson($public)->assertOk()->assertJsonPath('data.program.coach_name', '')
        ->assertJsonMissingPath('data.program.listing_details.coach_photo_url')->assertJsonMissingPath('data.program.listing_details.coach_message');
    $this->getJson('/api/marketplace/programs?brand_owner='.$this->owner->id)->assertOk()->assertJsonFragment([
        'price' => 225, 'package_payments' => 'upfront',
    ]);
});

it('adds a suggested activity to the public catalogue only when the listing change is approved', function () {
    $url = '/api/admin/subscriptions/programs/'.$this->program->id;
    $type = ['domain' => 'program', 'name' => 'Pilates circuit', 'category' => 'fitness'];
    $data = ['name' => 'Winter circuit', 'sport_category' => $type['name'], 'category' => $type['category'],
        'monthly_price' => 100, 'location_id' => $this->venue->id];
    $this->actingAs($this->owner);
    $this->postJson('/api/admin/custom-types', $type)->assertOk();
    $this->putJson($url, $data)->assertOk()->assertJsonPath('data.stage_mode', 'content');
    $this->assertDatabaseHas('custom_types', $type + ['status' => 'pending']);
    $this->actingAs($this->admin);
    $this->postJson('/api/admin/approvals/program/'.$this->program->id.'/approve', ['review_version'=>\App\Support\ApprovalReview::version($this->program->fresh())])->assertOk();
    $this->assertDatabaseHas('custom_types', $type + ['status' => 'approved']);
});

it('keeps multiple coaches through draft, approval and both public membership details', function () {
    $url = '/api/admin/subscriptions/programs';
    $body = ['name' => 'Team coached classes', 'location_id' => $this->venue->id, 'monthly_price' => 100];
    $profiles = [
        ['name' => 'Dana', 'message' => 'Welcome to class.', 'photo_url' => 'https://example.org/dana.jpg'],
        ['name' => '', 'message' => 'Bring your swim cap.', 'photo_url' => ''],
        ['name' => '', 'message' => '', 'photo_url' => 'https://example.org/assistant.jpg'],
    ];
    $terms = ['coach_enabled' => true, 'coaches' => $profiles];
    $this->actingAs($this->owner);
    $draft = $this->postJson($url, $body + ['is_draft' => true, 'listing_details' => $terms])
        ->assertOk()->assertJsonPath('data.program.listing_details.coaches', $profiles)->json('data.program');
    $public = '/api/marketplace/programs/'.$draft['uuid'];
    $this->getJson($public)->assertNotFound();
    $this->putJson($url.'/'.$draft['id'], $body + ['listing_details' => $terms])->assertOk()->assertJsonPath('data.stage_mode', 'full');
    $approve = '/api/admin/approvals/program/'.$draft['id'].'/approve';
    $this->actingAs($this->admin)->postJson($approve, ['review_version'=>\App\Support\ApprovalReview::version(ClassProgram::findOrFail($draft['id']))])->assertOk();
    foreach (['', '?brand_owner='.$this->owner->id] as $channel) {
        $this->getJson($public.$channel)->assertOk()->assertJsonPath('data.program.coach_name', 'Dana')
            ->assertJsonPath('data.program.listing_details.coach_message', 'Welcome to class.')
            ->assertJsonPath('data.program.listing_details.coaches', $profiles);
    }
    $this->actingAs($this->owner)->putJson($url.'/'.$draft['id'], $body + [
        'coach_name' => 'Dani', 'listing_details' => ['coach_enabled' => true],
    ])->assertOk()->assertJsonPath('data.stage_mode', 'content');
    $this->getJson($public)->assertOk()->assertJsonPath('data.program.listing_details.coaches.0.name', 'Dana');
    $this->actingAs($this->admin)->postJson($approve, ['review_version'=>\App\Support\ApprovalReview::version(ClassProgram::findOrFail($draft['id']))])->assertOk();
    $profiles[0]['name'] = 'Dani';
    $this->getJson($public)->assertOk()->assertJsonPath('data.program.listing_details.coaches', $profiles);
    $this->putJson($url.'/'.$draft['id'], $body + ['listing_details' => ['coach_enabled' => false, 'coaches' => $profiles]])->assertOk();
    $this->getJson($public)->assertOk()->assertJsonPath('data.program.coach_name', '')
        ->assertJsonPath('data.program.listing_details.coaches', [])->assertJsonMissingPath('data.program.listing_details.coach_photo_url');
});

it('requires a displayable coach profile on publish and validates submitted fields', function () {
    $url = '/api/admin/subscriptions/programs';
    $body = ['name' => 'Coach validation', 'monthly_price' => 100, 'location_id' => $this->venue->id];
    foreach ([[], [['message' => '   ']], [['photo_url' => 'not-a-url']], [['message' => str_repeat('a',1001)]],
        [['name' => ['invalid']]], [['name' => 'Dana', 'unknown' => 'field']]] as $profiles) {
        $this->postJson($url, $body + ['listing_details' => ['coach_enabled' => true, 'coaches' => $profiles]])->assertUnprocessable();
    }
    $this->postJson($url, $body + ['is_draft' => true, 'listing_details' => ['coach_enabled' => true, 'coaches' => [[]]]])
        ->assertOk()->assertJsonPath('data.program.listing_details.coaches', []);
});

function listingSub($test, array $extra=[]): MembershipListingSubscription {
 return MembershipListingSubscription::create(array_merge(['program_id'=>$test->program->id,'business_id'=>$test->business->id,'payer_id'=>$test->owner->id,'amount'=>20,'currency'=>'USD','status'=>'active','stripe_subscription_id'=>'sub_listing_qa'], $extra));
}
function listingInvoice(string $status='paid'): object {
 return \Stripe\StripeObject::constructFrom(['id'=>'in_listing_qa','status'=>$status,'currency'=>'usd','amount_due'=>2000,'amount_paid'=>$status==='paid'?2000:0,'payment_intent'=>'pi_listing_qa','created'=>now()->timestamp,'status_transitions'=>['paid_at'=>now()->timestamp],'lines'=>['data'=>[['period'=>['start'=>now()->timestamp,'end'=>now()->addMonth()->timestamp]]]],'hosted_invoice_url'=>'https://invoice.stripe.com/test']);
}
it('publishes approved free listings without a subscription or gateway',function(){
 expect(Policy::visible($this->program->fresh()))->toBeTrue();
 $s=listingSub($this,['paid_until'=>now()->subDay(),'status'=>'past_due']);
 expect(Policy::visible($this->program->fresh()))->toBeTrue();
 $this->program->update(['approval_status'=>'pending']);expect(Policy::visible($this->program->fresh()))->toBeFalse();
});

it('keeps website listings visible on free premium and expired premium without paid entitlements',function(){
 foreach(['free','premium'] as $plan){$this->business->update(['plan'=>$plan]);expect(Policy::visible($this->program->fresh(),(string)$this->owner->id))->toBeTrue();}
 $this->program->update(['show_on_provider_site'=>false]);expect(Policy::visible($this->program->fresh(),(string)$this->owner->id))->toBeFalse();
 expect(Policy::visible($this->program->fresh(),'999999'))->toBeFalse();
});

it('scopes the directory and edits to the existing business',function(){
 $other=User::factory()->create(); $other->assignRole('provider_admin');
 Business::create(['owner_id'=>$other->id,'name'=>'Other','username'=>'other-academy']);
 $this->actingAs($other);
 $this->getJson('/api/admin/membership-listings')->assertOk()->assertJsonCount(0,'data.programs');
 $this->putJson('/api/admin/subscriptions/programs/'.$this->program->id,['name'=>'Tampered'])->assertForbidden();
 $this->postJson('/api/admin/subscriptions/programs',['name'=>'Tampered','location_id'=>$this->venue->id,'contact_phone'=>'+97455551234'])->assertForbidden();
 $this->deleteJson('/api/admin/subscriptions/programs/'.$this->program->id)->assertNotFound();
});
it('requires a sale price to publish, defaults new listings to the business site and preserves an explicit opt-out', function () {
 $url='/api/admin/subscriptions/programs';
 $data=['name'=>'Priced class','location_id'=>$this->venue->id,'currency'=>'QAR'];
 $this->postJson($url,$data+['monthly_price'=>0])->assertUnprocessable();
 $this->postJson($url,$data+['monthly_price'=>0,'is_draft'=>true])->assertOk();
 $this->postJson($url,$data+['monthly_price'=>120])->assertOk()->assertJsonPath('data.program.show_on_provider_site',true);
 $this->postJson($url,$data+['monthly_price'=>120,'show_on_provider_site'=>false])->assertOk()->assertJsonPath('data.program.show_on_provider_site',false);
 $this->postJson($url,$data+['monthly_price'=>120,'listing_details'=>['promotion'=>'offer','offer_price'=>130]])->assertUnprocessable();
});
it('creates priced membership listings on both surfaces without customers wallets or reserved sessions',function(){
 $data=['name'=>'New academy','monthly_price'=>100,'currency'=>'QAR','location_id'=>$this->venue->id,'contact_phone'=>'+97455550000','schedule_description'=>'Tuesday evenings','show_on_provider_site'=>false,'status'=>'active'];
 $this->postJson('/api/admin/subscriptions/programs',$data)->assertOk()->assertJsonPath('data.program.contact_phone',$this->venue->phone);
 $this->assertDatabaseCount('class_subscriptions',0); $this->assertDatabaseCount('class_sessions',0); $this->assertDatabaseCount('membership_listing_subscriptions',0);
 $this->postJson('/api/admin/subscriptions/programs',array_replace($data,['show_on_provider_site'=>true]))->assertOk();
 $this->venue->update(['phone'=>null]);
 $this->postJson('/api/admin/subscriptions/programs',array_replace($data,['contact_phone'=>'-------','currency'=>'USD']))->assertOk()->assertJsonPath('data.program.currency','QAR')->assertJsonPath('data.program.contact_phone','');
});
it('publishes a schedule to customers and class registers and keeps its attendance history on edits', function () {
 $day = ['weekday'=>7,'start_time'=>'16:00','end_time'=>'17:00'];
 $data = ['name'=>'Sunday swim','location_id'=>$this->venue->id,'monthly_price'=>150,'billing_interval'=>'monthly',
    'listing_details'=>['audience_group'=>'kids_mixed','schedule'=>[$day],'billing_mode'=>'automatic','commitment_months'=>3,'cancel_mode'=>'period_end']];
 $url='/api/admin/subscriptions/programs';
 $saved=$this->postJson($url,$data)->assertOk()->json('data.program');
 $listing=$url.'/'.$saved['id'];
 $this->getJson('/api/marketplace/programs/'.$saved['uuid'])->assertOk()->assertJsonPath('data.program.audience_group','kids_mixed')->assertJsonPath('data.program.listing_details.schedule.0.weekday',7);
 $this->getJson('/api/marketplace/programs?brand_owner='.$this->owner->id)->assertOk()->assertJsonFragment(['audience_group'=>'kids_mixed']);
 $this->putJson($listing,$data)->assertOk();
 $class=\App\Models\ProviderMemberClass::where('program_id',$saved['id'])->sole();
 expect($class->weekdays)->toBe([0])->and((bool)$class->from_listing)->toBeTrue();
 $this->actingAs($this->owner);
 $data['listing_details']['schedule'][0]['weekday']=4; $data['monthly_price']=125;
 $this->putJson($listing,$data)->assertOk()->assertJsonPath('data.stage_mode','content');
 expect($class->fresh()->active)->toBeTrue();
 $this->getJson('/api/marketplace/programs/'.$saved['uuid'])->assertOk()->assertJsonPath('data.program.monthly_price',150)->assertJsonPath('data.program.listing_details.schedule.0.weekday',7);
 $this->actingAs($this->admin);
 $this->putJson($listing,$data)->assertOk();
 expect($class->fresh()->active)->toBeFalse()->and($class->fresh()->ends_on)->not->toBeNull();
 $active=\App\Models\ProviderMemberClass::where('program_id',$saved['id'])->where('active',true)->sole();
 expect($active->weekdays)->toBe([4]);
});

it('publishes a fixed cohort with bounded weekly and dated classes on both sites and the register', function () {
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-01 09:00:00 UTC'));
    $country=\Nnjeim\World\Models\Country::create(['name'=>'Qatar','iso2'=>'QA','iso3'=>'QAT','phone_code'=>'974','region'=>'Asia','subregion'=>'Asia','status'=>1]);
    $this->venue->update(['country_id'=>$country->id]);
    $day=['date'=>'2027-01-07','start_time'=>'11:00','end_time'=>'12:00'];
    $weekly=['weekday'=>4,'start_time'=>'10:00','end_time'=>'11:00'];
    $data=['name'=>'January camp','location_id'=>$this->venue->id,'monthly_price'=>100,'billing_interval'=>'term'];
    $terms=['type'=>'camp','access_window'=>'fixed','term_starts_on'=>'2027-01-06','term_ends_on'=>'2027-01-15','schedule'=>[$weekly],'dated_sessions'=>[$day]];
    $url='/api/admin/subscriptions/programs';
    $post=fn($fields)=>$this->postJson($url,$data+['listing_details'=>array_replace($terms,$fields)]);
    foreach ([['term_starts_on'=>null],['term_ends_on'=>'2027-01-01'],['billing_mode'=>'automatic'],['promotion'=>'trial','trial_days'=>2],['type'=>'ongoing'],
        ['dated_sessions'=>[array_replace($day,['date'=>'2027-01-16'])]],['dated_sessions'=>[array_replace($day,['start_time'=>'10:30'])]],
        ['dated_sessions'=>[$day,$day]], ['dated_sessions'=>[array_replace($day,['end_time'=>'09:00'])]]] as $bad) $post($bad)->assertUnprocessable();
    $saved=$post([])->assertOk()->json('data.program');
    $detail='/api/marketplace/programs/'.$saved['uuid'];
    foreach (['','?brand_owner='.$this->owner->id] as $channel) {
        $this->getJson($detail.$channel)->assertOk()->assertJsonPath('data.program.access_type','camp_pass')
            ->assertJsonPath('data.program.sales_closed',false)->assertJsonPath('data.program.term_starts_on','2027-01-06')
            ->assertJsonPath('data.program.dated_sessions.0.date','2027-01-07');
        $this->getJson('/api/marketplace/programs'.($channel ?: '?country_iso=QA'))->assertOk()->assertJsonFragment(['term_ends_on'=>'2027-01-15']);
    }
    $calendar='/api/admin/membership-calendar?from=2027-01-01&to=2027-01-31&program_id='.$saved['id'];
    $rows=$this->getJson($calendar)->assertOk()->assertJsonCount(3,'data.sessions')->json('data.sessions');
    expect(array_column($rows,'held_on'))->toBe(['2027-01-07','2027-01-07','2027-01-14']);
    $this->putJson($url.'/'.$saved['id'],$data+['listing_details'=>$terms])->assertOk();
    expect(\App\Models\ProviderMemberClass::where('program_id',$saved['id'])->count())->toBe(2);
    $new=$terms; $new['term_ends_on']='2027-01-23'; $new['dated_sessions']=[];
    $this->putJson($url.'/'.$saved['id'],$data+['listing_details'=>$new])->assertOk();
    $updated=$this->getJson($calendar)->assertOk()->assertJsonCount(3,'data.sessions')->json('data.sessions');
    expect(array_column($updated,'held_on'))->toBe(['2027-01-07','2027-01-14','2027-01-21'])
        ->and($updated[0]['id'])->toBe($rows[0]['id']);
});

it('rejects conflicting class times and terms that cannot be billed as offered', function () {
 $data=['name'=>'Gym','location_id'=>$this->venue->id,'monthly_price'=>100,'billing_interval'=>'weekly'];
 $post=fn($terms)=>$this->postJson('/api/admin/subscriptions/programs',$data+['listing_details'=>$terms]);
 $post(['schedule'=>[['weekday'=>2,'start_time'=>'09:00','end_time'=>'10:00'],['weekday'=>2,'start_time'=>'09:30','end_time'=>'11:00']]])->assertUnprocessable();
 $post(['billing_mode'=>'manual','promotion'=>'trial','trial_days'=>7,'trial_policy'=>'auto_charge'])->assertUnprocessable();
 $post(['billing_mode'=>'automatic','commitment_months'=>3])->assertUnprocessable();
 $post(['billing_mode'=>'automatic','promotion'=>'offer','offer_price'=>80,'offer_cycles'=>3])->assertUnprocessable();
 $post(['billing_mode'=>'automatic','promotion'=>'trial','trial_months'=>1,'trial_policy'=>'auto_charge'])->assertOk();
 $this->venue->update(['currency_override'=>null]);
 $this->postJson('/api/admin/subscriptions/programs',$data+['currency'=>'USD'])->assertUnprocessable();
});

it('publishes a dated programme with independent upfront and monthly prices and closes choices as invoices cease to fit', function () {
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-31 10:00:00 UTC'));
    $this->venue->update(['timezone_override'=>'Asia/Qatar']);
    $terms=['type'=>'course','access_window'=>'fixed','term_starts_on'=>'2027-02-01','term_ends_on'=>'2027-03-31',
        'promotion'=>'package','package_payments'=>'both','package_months'=>3,'package_monthly_price'=>40,'package_upfront_price'=>120,'package_cancel'=>'term_end','billing_mode'=>'manual'];
    $data=['name'=>'Academy dates','monthly_price'=>120,'location_id'=>$this->venue->id,'billing_interval'=>'term'];
    $store='/api/admin/subscriptions/programs';
    foreach ([['package_months'=>1],['package_payments'=>'upfront','package_upfront_price'=>0],['billing_mode'=>'automatic'],['type'=>'time_pass']] as $bad) {
        $this->postJson($store,$data+['listing_details'=>array_replace($terms,$bad)])->assertUnprocessable();
    }
    $saved=$this->postJson($store,$data+['listing_details'=>$terms])->assertOk()->json('data.program');
    $public='/api/marketplace/programs/'.$saved['uuid'];
    foreach (['','brand_owner='.$this->owner->id] as $brand) {
        $this->getJson($public.'?'.$brand)->assertOk()->assertJsonPath('data.program.price',40)->assertJsonPath('data.program.package_upfront_price',120)
            ->assertJsonPath('data.program.available_payment_options',['monthly','upfront'])->assertJsonPath('data.program.monthly_available',true);
        $this->getJson($public.'/billing-quote?payment_option=monthly&'.$brand)->assertOk()->assertJsonPath('data.first_amount',40)
            ->assertJsonPath('data.interval','monthly')->assertJsonPath('data.automatic',true)->assertJsonPath('data.package_total',120)
            ->assertJsonPath('data.installment_dates',['2027-01-31','2027-02-28','2027-03-31'])->assertJsonPath('data.term_ends_on','2027-03-31');
        $this->getJson($public.'/billing-quote?payment_option=upfront&'.$brand)->assertOk()->assertJsonPath('data.first_amount',120)
            ->assertJsonPath('data.interval','term')->assertJsonPath('data.automatic',false)->assertJsonMissingPath('data.installment_dates');
    }
    $this->travelTo(\Illuminate\Support\Carbon::parse('2027-02-07','Asia/Qatar'));
    $this->getJson($public)->assertOk()->assertJsonPath('data.program.available_payment_options',['upfront'])->assertJsonPath('data.program.price',120);
    $this->getJson($public.'/billing-quote')->assertOk()->assertJsonPath('data.payment_option','upfront');
    $this->getJson($public.'/billing-quote?payment_option=monthly')->assertConflict();
    $terms['package_payments']='monthly';
    $this->putJson($store.'/'.$saved['id'],$data+['listing_details'=>$terms])->assertOk();
    $this->getJson($public)->assertOk()->assertJsonPath('data.program.available_payment_options',[])->assertJsonPath('data.program.sales_closed',true);
    $this->getJson($public.'/billing-quote')->assertOk()->assertJsonPath('data.sales_closed',true);
    $this->postJson($public.'/purchase',['request_id'=>(string)\Illuminate\Support\Str::uuid(),'accepted_terms'=>true,'payment_option'=>'monthly'])->assertConflict();
});

it('retires legacy customer enrolment subscriber operations and checkin APIs',function(){
 $this->postJson('/api/customer/programs/'.$this->program->uuid.'/enroll',[])->assertStatus(410);
 $this->postJson('/api/admin/subscriptions/dashboard',[])->assertStatus(410);
 $this->getJson('/api/admin/subscriptions/dashboard/1')->assertStatus(410);
 $this->getJson('/api/admin/checkin/lookup')->assertStatus(410);
});
it('serves approved free public listings and keeps drafts hidden',function(){
 $this->getJson('/api/marketplace/programs/'.$this->program->uuid)->assertOk()->assertJsonMissingPath('data.program.contact_phone');
 $this->program->update(['is_draft'=>true]);$this->getJson('/api/marketplace/programs/'.$this->program->uuid)->assertNotFound();
});

it('retains historical invoice idempotency without paywalling free listings',function(){
 $sub=listingSub($this); $service=app(MembershipListingService::class);
 $service->recordInvoice($sub,listingInvoice()); $service->recordInvoice($sub,listingInvoice()); $service->recordInvoice($sub,listingInvoice('open'));
 expect(MembershipListingInvoice::count())->toBe(1)->and(MembershipListingInvoice::first()->amount_paid)->toBe('20.00')->and(Policy::visible($this->program->fresh()))->toBeTrue();
 $event=\Stripe\Event::constructFrom(['id'=>'evt_refund','type'=>'charge.refunded','data'=>['object'=>['invoice'=>'in_listing_qa','payment_intent'=>'pi_listing_qa','amount_refunded'=>2000]]]);
 expect($service->webhook($event))->toBeTrue();
 $service->recordInvoice($sub,listingInvoice());
 expect(MembershipListingInvoice::first()->amount_refunded)->toBe('20.00')->and(Policy::visible($this->program->fresh()))->toBeTrue();
});
it('ignores stale subscription events and preserves the paid period after cancellation',function(){
 $s=listingSub($this,['paid_until'=>now()->addDay()]);$service=app(MembershipListingService::class);
 $service->syncSubscription($s,(object)['id'=>$s->stripe_subscription_id,'status'=>'canceled'],200);
 $service->syncSubscription($s,(object)['id'=>$s->stripe_subscription_id,'status'=>'active'],100);
 expect($s->fresh()->status)->toBe('canceled')->and(Policy::visible($this->program->fresh()))->toBeTrue();
});
it('preserves historical records when archiving and refuses moves while subscribed',function(){
 $s=listingSub($this); $this->deleteJson('/api/admin/subscriptions/programs/'.$this->program->id)->assertStatus(409);
 $s->update(['status'=>'canceled']); $this->deleteJson('/api/admin/subscriptions/programs/'.$this->program->id)->assertOk();
 $this->assertDatabaseHas('class_programs',['id'=>$this->program->id,'status'=>'inactive']); $this->assertDatabaseCount('membership_listing_subscriptions',1);
});
it('ignores retired listing fees without rewriting old invoices',function(){
 $sub=listingSub($this);MarketSetting::updateOrCreate(['scope'=>'global','scope_id'=>0],['values'=>['membership_listing_monthly'=>35]]);app(MarketSettings::class)->clear();
 expect(Policy::monthlyPrice($this->program))->toBe(0.0)->and($sub->fresh()->amount)->toBe('20.00');
});

it('rejects listing checkout and resume in both preview and production configurations',function(){
 $this->postJson('/api/admin/membership-listings/'.$this->program->id.'/checkout',[])->assertStatus(410);
 $this->postJson('/api/admin/membership-listings/'.$this->program->id.'/billing',['action'=>'resume'])->assertStatus(410);
 config(['preview.enabled'=>true]);$request=\Illuminate\Http\Request::create('/','POST');$request->setUserResolver(fn()=>$this->admin);
 expect(app(MembershipListingService::class)->checkout($request,$this->program->id)->status())->toBe(410);
 $this->assertDatabaseCount('membership_listing_subscriptions',0);$this->assertDatabaseCount('payments',0);
});

it('does not expose paid listing billing actions in the listing response',function(){
 $this->getJson('/api/admin/membership-listings')->assertOk()->assertJsonPath('data.billing_enabled',false)->assertJsonPath('data.programs.0.listing_monthly_price',0)->assertJsonPath('data.programs.0.website_entitled',true);
});

it('routes signed listing invoice metadata before legacy customer subscription handling',function(){
 $sub=listingSub($this,['status'=>'incomplete']);
 $invoice=listingInvoice()->toArray(); $invoice['subscription']='sub_listing_qa';$invoice['metadata']=[];$invoice['parent']=['subscription_details'=>['metadata'=>['source'=>'membership_listing','listing_subscription_id'=>(string)$sub->id]]];
 $event=\Stripe\Event::constructFrom(['id'=>'evt_listing_paid','type'=>'invoice.paid','created'=>now()->timestamp,'data'=>['object'=>$invoice]]);
 app(\App\Services\StripeService::class)->handleWebhookEvent($event);
 expect(MembershipListingInvoice::count())->toBe(1)->and($sub->fresh()->status)->toBe('active')->and(Policy::visible($this->program->fresh()))->toBeTrue();
 $this->assertDatabaseCount('payments',0);$this->assertDatabaseCount('class_subscriptions',0);
});
it('removes listing fee settings while retaining booking fee defaults',function(){
 expect(MarketSettings::DEFAULTS)->not->toHaveKey('membership_listing_monthly');
 expect(app(MarketSettings::class)->rate('facility'))->toBe(10.0);
});

it('retires membership wallet mutations even when only its ID is supplied', function () {
 $wallet=\App\Models\ProviderWallet::create(['owner_user_id'=>$this->owner->id,'currency'=>'USD','purpose'=>'subscription','status'=>'active']);
 $this->putJson('/api/admin/wallet-payouts/wallets/'.$wallet->id,['available_balance'=>999])->assertStatus(410);
 $this->deleteJson('/api/admin/wallet-payouts/wallets/'.$wallet->id)->assertStatus(410);
 $this->postJson('/api/admin/wallet-payouts/delta',['wallet_id'=>$wallet->id,'available'=>999])->assertStatus(410);
 $this->assertDatabaseHas('provider_wallets',['id'=>$wallet->id,'purpose'=>'subscription']);
});

it('allows an authorized manager to create a listing for a business without an owner', function () {
 Role::findOrCreate('facility_admin','web');
 $manager=User::factory()->create(); $manager->assignRole('facility_admin');
 $this->business->update(['owner_id'=>null]); $this->venue->forceFill(['owner_user_id'=>null,'business_id'=>$this->business->id])->saveQuietly();
 \App\Models\BusinessMembership::create(['business_id'=>$this->business->id,'user_id'=>$manager->id,'role'=>'staff','scope'=>'all','status'=>'active','version'=>1]);
 $this->actingAs($manager);
 $response=$this->postJson('/api/admin/subscriptions/programs',['name'=>'Ownerless academy','monthly_price'=>100,'currency'=>'QAR','location_id'=>$this->venue->id,'contact_phone'=>'+97455551234','show_on_provider_site'=>false,'status'=>'active']);
 $this->assertSame(200,$response->status(),(string)$response->json('message'));
 $this->getJson('/api/admin/membership-listings')->assertOk()->assertJsonCount(2,'data.programs');
});

it('discovers memberships by their own venue country, never another venue of the same owner',function(){
 foreach ([[179,'Qatar','QA','QAT'],[167,'Pakistan','PK','PAK']] as [$id,$name,$iso2,$iso3]) \Nnjeim\World\Models\Country::firstOrCreate(['id'=>$id],compact('name','iso2','iso3')+['phone_code'=>'0','region'=>'Asia','subregion'=>'Asia','status'=>1]);
 $this->venue->update(['country_id'=>179]); listingSub($this,['paid_until'=>now()->addDay()]);
 $otherVenue=Venue::create(['name'=>'Pakistan Academy','owner_user_id'=>$this->owner->id,'country_id'=>167,'currency_override'=>'PKR']);
 foreach ([$otherVenue->id,null] as $venueId) {
  $p=$this->program->replicate(['uuid']);$p->name='Other country or orphan';$p->venue_id=$venueId;$p->save();
  MembershipListingSubscription::create(['program_id'=>$p->id,'business_id'=>$this->business->id,'payer_id'=>$this->owner->id,'amount'=>20,'currency'=>'USD','status'=>'active','paid_until'=>now()->addDay()]);
 }
 $this->getJson('/api/marketplace/programs?country_iso=QA')->assertOk()->assertJsonCount(1,'data.programs')->assertJsonPath('data.programs.0.name','QA Football');
});

it('offers contact-only enrolment on both storefronts and enforces it on new purchases and trials', function () {
    $edit = '/api/admin/subscriptions/programs/'.$this->program->id;
    $public = '/api/marketplace/programs/'.$this->program->uuid;
    $form = ['name'=>$this->program->name, 'monthly_price'=>100, 'location_id'=>$this->venue->id, 'call_to_subscribe'=>true];
    $this->actingAs($this->owner)->putJson($edit, $form)->assertForbidden();
    $this->actingAs($this->admin)->putJson($edit, $form + ['subscription_phone'=>'invalid'])->assertUnprocessable();
    $this->putJson($edit, $form + ['subscription_phone'=>'+97455556789'])->assertOk()->assertJsonPath('data.program.call_to_subscribe', true);
    foreach (['', '?brand_owner='.$this->owner->id] as $channel) {
        $this->getJson($public.$channel)->assertOk()->assertJsonPath('data.program.membership_model', 'contact_only')
            ->assertJsonPath('data.program.subscription_phone', '+97455556789');
        $this->getJson($public.'/billing-quote'.$channel)->assertStatus(409);
        $this->postJson($public.'/purchase'.$channel, ['request_id'=>(string) \Illuminate\Support\Str::uuid()])->assertStatus(409);
        $this->postJson($public.'/trial'.$channel)->assertStatus(409);
    }
    $form['call_to_subscribe'] = false;
    $this->putJson($edit, $form)->assertOk();
    $this->getJson($public)->assertOk()->assertJsonPath('data.program.membership_model', 'online_enrolment');
    $this->getJson($public.'/billing-quote')->assertOk();
    $this->business->forceFill(['allow_optional_online_payment' => true])->save();
    $form['call_to_subscribe'] = true;
    $this->actingAs($this->owner)->putJson($edit, $form)->assertOk()->assertJsonPath('data.program.call_to_subscribe', true);
    expect($this->program->fresh()->offline_payment_authority)->toBe((string) $this->business->id);
    $this->business->forceFill(['allow_optional_online_payment' => false])->save();
    $this->getJson($public)->assertOk()->assertJsonPath('data.program.membership_model', 'online_enrolment');
});


it('saves membership calendar colours and returns them in the scoped schedule feed', function () {
    $endpoint='/api/admin/subscriptions/programs/'.$this->program->id;
    $body=['name'=>$this->program->name,'is_draft'=>true,'location_id'=>$this->venue->id,'color'=>'#db2777'];
    $this->putJson($endpoint,$body)->assertOk()->assertJsonPath('data.program.color','#db2777');
    expect($this->program->fresh()->color)->toBe('#db2777');
    $this->getJson('/api/admin/membership-schedule?from=2027-01-01&to=2027-01-07&schedule_only=1')->assertOk()->assertJsonFragment(['color'=>'#db2777']);
    $this->putJson($endpoint,array_replace($body,['color'=>'url(javascript:bad)']))->assertUnprocessable();
    unset($body['color']);
    $this->putJson($endpoint,$body)->assertOk();
    expect($this->program->fresh()->color)->toBe('#db2777');
});
