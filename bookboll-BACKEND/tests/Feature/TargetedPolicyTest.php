<?php

use App\Services\CommissionAgreements;
use App\Models\Business;
use App\Models\BusinessMembership;
use App\Models\City;
use App\Models\ClassProgram;
use App\Models\MarketSetting;
use App\Models\User;
use App\Support\CommissionPolicy;
use App\Support\Capabilities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Nnjeim\World\Models\Country;
use Nnjeim\World\Models\State;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->freezeSecond();
    foreach (['super_admin','provider_admin','facility_admin','junior_employee'] as $name) {
        $role = Role::findOrCreate($name, 'web');
        foreach (Capabilities::roleMap()[$name] ?? [] as $key) {
            $role->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($key, 'web'));
        }
    }
    $this->admin = User::factory()->create(['status'=>'active'])->assignRole('super_admin');
    $this->owner = User::factory()->create(['status'=>'active'])->assignRole('provider_admin');
    $this->country = Country::create(['name'=>'Rules Country','iso2'=>'ZQ','iso3'=>'ZQA','phone_code'=>'0','region'=>'Asia','subregion'=>'Asia','status'=>1]);
    $state = State::create(['name'=>'Rules State','country_id'=>$this->country->id,'country_code'=>'ZQA']);
    $this->city = City::create(['name'=>'Rules City','country_id'=>$this->country->id,'country_code'=>'ZQA','state_id'=>$state->id,'status'=>1]);
    $this->business = Business::create(['name'=>'Rules Business','username'=>'rules-business','owner_id'=>$this->owner->id,'country_id'=>$this->country->id,'plan'=>'free','status'=>'active']);
    BusinessMembership::create(['business_id'=>$this->business->id,'user_id'=>$this->owner->id,'role'=>'owner','scope'=>'all','status'=>'active']);
    $this->pool = courtPool(2,['court'=>['max'=>1]]);
    $this->venue = $this->pool['listings']['court']->venue;
    $this->venue->forceFill(['business_id'=>$this->business->id,'owner_user_id'=>$this->owner->id,'city_id'=>$this->city->id,'country_id'=>$this->country->id])->save();
    $this->listing = $this->pool['listings']['court'];
    $this->listing->forceFill(['commission_rate'=>null,'website_commission_rate'=>null])->save();
    $this->url = '/api/admin/commercial-terms';
    $this->actingAs($this->owner,'sanctum');
});

it('uses the account UUID for hosts, players and class subscribers without matching a numeric prefix', function () {
    $path = '/api/customer/agreements';
    $other = User::factory()->create(['status'=>'active']);
    $make = fn () => User::factory()->create(['status'=>'active',
        'uuid'=>str_pad((string)$other->id,8,'0',STR_PAD_LEFT).substr((string)\Illuminate\Support\Str::uuid(),8)]);
    $host = $make();
    $player = $make();
    $member = $make();
    $program = ClassProgram::create(['venue_id'=>$this->venue->id,'name'=>'Policy test club']);
    $game = \App\Models\HostedGame::create(['uuid'=>(string)\Illuminate\Support\Str::uuid(),
        'location_id'=>$this->venue->id,'host_customer_id'=>$host->uuid,'title'=>'Policy test match','published_at'=>now()]);
    \App\Models\GameJoinRequest::create(['uuid'=>(string)\Illuminate\Support\Str::uuid(),
        'game_id'=>$game->id,'joiner_customer_id'=>$player->uuid]);
    \App\Models\ClassSubscription::create(['program_id'=>$program->id,'customer_id'=>$member->uuid]);
    localTerms($this,'customer','business',$this->business->id);
    foreach ([$host,$player,$member] as $user) {
        $this->actingAs($user,'sanctum')->getJson($path)->assertOk()->assertJsonPath('data.pending',true);
    }
    $this->actingAs($other,'sanctum')->getJson($path)->assertOk()->assertJsonPath('data.pending',false);
    $this->postJson('/api/marketplace/programs/'.$program->uuid.'/purchase')->assertStatus(428);
    $this->actingAs($make(),'sanctum')->postJson('/api/customer/games/'.$game->uuid.'/join')->assertStatus(428);
});

it('rehearses a fee change in isolation, then requires the actual signed update only after saving', function () {
    $this->actingAs($this->admin,'sanctum');
    $base = '/api/admin/businesses/'.$this->business->id.'/booking-fees';
    $draft = $this->getJson($base)->assertOk()->json('data');
    $input = ['channels'=>['marketplace'],'marketplace'=>4.5,'website'=>null,'scope'=>'selected',
        'venue_ids'=>[],'listing_ids'=>[$this->listing->id],'membership_ids'=>[],
        'revision'=>$draft['revision'],'reason'=>'Review a selected exception'];
    $this->postJson($base.'/preview',$input+['rehearse_agreement'=>true])->assertForbidden();
    config(['preview.workspace'=>true]);
    $header = ['X-Policy-Rehearsal'=>str_repeat('a',32)];
    $plan = $this->postJson($base.'/preview',$input+['rehearse_agreement'=>true],$header)->assertOk()->json('data');
    expect($this->listing->fresh()->commission_rate)->toBeNull();
    $path = '/api/business/agreements';
    $this->actingAs($this->owner,'sanctum')->getJson($path)->assertJsonPath('data.pending',false);
    $this->getJson($path,$header)->assertJsonPath('data.current.scope','fees');
    $undo = ['marketplace'=>10,'rehearse_agreement'=>true]+$input;
    $this->actingAs($this->admin,'sanctum')->postJson($base.'/preview',$undo,$header)->assertOk();
    $this->actingAs($this->owner,'sanctum')->getJson($path,$header)->assertJsonPath('data.pending',false);
    $this->actingAs($this->admin,'sanctum')->putJson($base,$input+['confirmed'=>true,'review_token'=>$plan['review_token']])->assertOk();
    $this->actingAs($this->owner,'sanctum')->getJson($path)->assertJsonPath('data.current.scope','fees');
    $this->getJson($this->url)->assertStatus(428);
});

function localTerms($test, string $doc, string $scope, int $target, string $body = 'Test conditions for this location.'): void
{
    $url = '/api/admin/platform-policies/'.$doc;
    $params = '?scope='.$scope.'&target='.$target;
    $draft = $test->actingAs($test->admin,'sanctum')->getJson($url.$params)->assertOk()->json('data');
    $test->putJson($url.$params,['revision'=>$draft['revision'],'rule_id'=>$draft['rule_id'],
        'sections'=>['addendum'=>['en'=>$body]],'summary'=>$body])->assertOk();
    $test->postJson($url.'/publish'.$params,['revision'=>$draft['revision']+1,'rule_id'=>$draft['rule_id'],
        'confirmed'=>true,'reviewed'=>true])->assertOk();
}

it('applies private local editions independently and keeps global public terms unchanged', function () {
    $path = '/api/business/agreements';
    $second = User::factory()->create(['status'=>'active'])->assignRole('provider_admin');
    $other = Business::create(['name'=>'Other','username'=>'other-b','country_id'=>$this->country->id,'status'=>'active']);
    BusinessMembership::create(['business_id'=>$other->id,'user_id'=>$second->id,'role'=>'owner','scope'=>'all','status'=>'active']);
    localTerms($this,'provider','business',$this->business->id);
    $this->getJson('/api/marketplace/policies/provider/1?scope=business&target='.$this->business->id)->assertNotFound();
    $this->actingAs($this->owner,'sanctum')->getJson($this->url)->assertStatus(428);
    $update = $this->getJson($path)->assertJsonPath('data.pending',true)
        ->assertJsonPath('data.changes.0.summary','Test conditions for this location.')->json('data.current.id');
    $payload = ['policy_id'=>$update,'subject_id'=>$this->business->id,'user_id'=>$this->owner->id,'locale'=>'en','surface'=>'dashboard','accepted'=>true];
    $this->actingAs($second,'sanctum')->getJson($path.'?check=1')->assertJsonPath('data.pending',false);
    $this->getJson($path.'?copy='.$update)->assertNotFound();
    $this->postJson($path,['subject_id'=>$other->id,'user_id'=>$second->id]+$payload)->assertStatus(409);
    localTerms($this,'provider','city',$this->city->id);
    localTerms($this,'provider','country',$this->country->id);
    $this->actingAs($this->owner,'sanctum')->postJson($path,$payload)->assertOk()->assertJsonPath('data.current.scope','city');
    foreach (['city','country'] as $scope) {
        $edition = $this->getJson($path)->assertJsonPath('data.current.scope',$scope)->json('data.current');
        $this->postJson($path,['policy_id'=>$edition['id']]+$payload)->assertOk();
    }
    $this->getJson($path)->assertJsonCount(3,'data.history')->assertJsonPath('data.previous_version',0)
        ->assertJsonPath('data.pending',false);
    $this->getJson($path.'?copy='.$update)->assertOk();
    $this->getJson($this->url)->assertOk();
    localTerms($this,'provider','business',$this->business->id,'New local conditions.');
    $this->actingAs($this->owner,'sanctum')->postJson($path,$payload)->assertStatus(409);
    $this->getJson($path)->assertJsonPath('data.current.version',2)->assertJsonCount(3,'data.history');
});

it('requires matching terms before a first booking and ignores guessed locations', function () {
    localTerms($this,'customer','city',$this->city->id);
    $customer = User::factory()->create(['status'=>'active']);
    $this->actingAs($customer,'sanctum');
    $path = '/api/customer/agreements';
    $this->getJson($path.'?city_id='.$this->city->id)->assertJsonPath('data.pending',false);
    $this->postJson('/api/customer/payments/create-checkout-session',['listing_id'=>$this->listing->id])->assertStatus(428);
    $id = $this->getJson($path)->assertJsonPath('data.current.scope','city')->json('data.current.id');
    $this->postJson($path,['policy_id'=>$id,'subject_id'=>$customer->id,'user_id'=>$customer->id,
        'accepted'=>true,'surface'=>'provider_site','locale'=>'en'])->assertOk()->assertJsonPath('data.pending',false);
    $this->getJson($path.'?check=1')->assertJsonPath('data.pending',false);
});

it('compares effective rates, ignores event and overridden rates, and keeps the owner decision private', function () {
    $this->listing->forceFill(['commission_rate'=>0])->save();
    $url = '/api/admin/geography/settings/city/'.$this->city->id;
    $path = '/api/business/agreements';
    $values = ['facility'=>14,'event'=>15,'module_listings'=>null,'module_classes'=>null,'module_matchmaking'=>null];
    $this->actingAs($this->admin,'sanctum')->putJson($url,['values'=>$values])->assertOk();
    $this->actingAs($this->owner,'sanctum')->getJson($path)->assertJsonPath('data.pending',false);
    $this->actingAs($this->admin,'sanctum')->putJson($url,['values'=>['site'=>7.5]+$values])->assertOk();
    $this->actingAs($this->owner,'sanctum')->getJson('/api/customer/agreements')->assertJsonPath('data.pending',false);
    $release = $this->getJson($path)->assertJsonPath('data.current.scope','fees')->json('data.current');
    $this->getJson($path.'?copy='.$release['id'])->assertOk()->assertJsonFragment(['en'=>'Provider website · 10% → 7.5%']);
    $staff = User::factory()->create(['status'=>'active'])->assignRole('facility_admin');
    BusinessMembership::create(['business_id'=>$this->business->id,'user_id'=>$staff->id,'role'=>'staff','scope'=>'all','status'=>'active']);
    $this->actingAs($staff,'sanctum')->getJson($path)->assertJsonPath('data.subject.can_sign',false)->assertDontSee('7.5%');
    $this->getJson($path.'?copy='.$release['id'])->assertNotFound();
    $this->actingAs($this->admin,'sanctum')->putJson($url,['values'=>['site'=>null]+$values])->assertOk();
    $this->actingAs($this->owner,'sanctum')->getJson($path)->assertJsonPath('data.pending',false);
});

it('merges unsigned changes, skips a source-only edit and makes an accepted commission visible once',function () {
    $path = '/api/business/agreements';
    $edit = function ($model,$field,$rate) {
        \Illuminate\Support\Facades\DB::transaction(function () use ($model,$field,$rate) {
            $before = $model instanceof Business ? new CommissionAgreements('business',$model->id)
                : ($model instanceof \App\Models\Venue ? new CommissionAgreements('venue',$model->id)
                    : CommissionAgreements::item($model,[$field=>$rate]));
            $model->forceFill([$field=>$rate])->save();
            $before->finish($this->admin->id);
        });
    };
    $edit($this->business,'marketplace_commission_rate',8);
    $id = $this->getJson($path)->assertJsonPath('data.pending',true)->json('data.current.id');
    $edit($this->venue,'marketplace_commission_rate',8);
    $this->getJson($path)->assertJsonPath('data.current.id',$id);
    $edit($this->listing,'commission_rate',0);
    $current = $this->getJson($path)->assertJsonPath('data.current.version',2)->json('data.current.id');
    $this->getJson($path.'?copy='.$current)->assertJsonFragment(['en'=>'Marketplace · 10% → 0%']);
    $payload = ['subject_id'=>$this->business->id,'user_id'=>$this->owner->id,'accepted'=>true,'surface'=>'dashboard','locale'=>'en'];
    $this->postJson($path,['policy_id'=>$id]+$payload)->assertStatus(409);
    $this->postJson($path,['policy_id'=>$current]+$payload)->assertOk()->assertJsonPath('data.pending',false);
    $this->postJson($path,['policy_id'=>$current]+$payload)->assertOk()->assertJsonCount(1,'data.history');
    $edit($this->business,'marketplace_commission_rate',16);
    $this->getJson($path.'?check=1')->assertJsonPath('data.pending',false);
    $program = ClassProgram::create(['name'=>'Indoor club','venue_id'=>$this->venue->id]);
    $edit($program,'marketplace_commission_rate',3.5);
    $this->getJson($path)->assertJsonPath('data.pending',true)->assertJsonCount(1,'data.history');
});
