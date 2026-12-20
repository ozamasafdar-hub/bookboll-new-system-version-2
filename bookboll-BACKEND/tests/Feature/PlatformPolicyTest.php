<?php

use App\Models\User;
use App\Support\Capabilities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    foreach (['super_admin','admin','platform_staff','provider_admin','country_admin'] as $role) {
        Role::findOrCreate($role,'web');
    }
    $this->boss = User::factory()->create(['status'=>User::ACTIVE])->assignRole('super_admin');
    $this->actingAs($this->boss);
    $this->url = '/api/admin/platform-policies/customer';
    $this->public = '/api/marketplace/policies/customer';
    $item = $this->getJson($this->url)->assertOk()->json('data');
    $this->payload = ['revision'=>0,'rule_id'=>$item['rule_id'],'summary'=>'Test terms',
        'sections'=>array_map(fn($s)=>['en'=>$s['en']],$item['draft']['sections'])];
    $this->approve = ['revision'=>1,'rule_id'=>$item['rule_id'],'confirmed'=>true,'reviewed'=>true];
});

it('keeps default event settlement and explicit agreement notices consistent in English', function () {
    $defaults = [];
    foreach (['customer','provider','privacy'] as $document) {
        $defaults[$document] = $this->getJson('/api/admin/platform-policies/'.$document)
            ->assertOk()->json('data.draft.sections');
    }

    foreach (['customer','provider'] as $audience) {
        $terms = $defaults[$audience];
        expect($terms['events']['en'])->toContain('Wise', 'credit')->not->toContain('own connected Stripe account');
        expect($terms['changes']['en'])->toContain('Accept and continue')->not->toContain('Not now', 'can view existing records');
    }
    expect($defaults['privacy']['changes']['en'])->toContain('No acceptance is required')->not->toContain('Accept and continue');
});

it('keeps venue rules with Bookboll and leaves variable rates and deadlines out of general terms', function () {
    $provider = $this->getJson('/api/admin/platform-policies/provider')->assertOk()->json('data');
    $terms = $provider['draft']['sections'];
    expect($terms['cancellations']['en'])->toContain('Bookboll sets', 'marketplace', 'provider websites', 'My Wallet')
        ->not->toContain('Publish and honour');
    expect($terms['website']['en'])->toContain('cannot override');
    expect($terms['fees']['en'])->toContain('country or city', 'business, venue or listing', 'excluding provider tax')
        ->not->toContain('%');
    expect($terms['wallets']['en'])->not->toContain('after rollout', 'offline charges');
    expect($provider['rules'])->toBe([]);

    $customer = $this->getJson($this->url)->assertOk()->json('data');
    $terms = $customer['draft']['sections'];
    expect($terms['refunds']['en'])->toContain('Bookboll sets', 'venue’s time zone', 'Online deposits', 'returns as credit')
        ->not->toContain('under their own policy', '[[cancellation]]');
    expect($terms['events']['en'])->toContain('event location', '[[event_hours]]')->not->toContain('[[event]]%');
    expect($customer['tokens']['bookings'])->toBe([]);
    expect($customer['tokens']['refunds'])->toBe(['[[noshow_policy]]']);
});

it('requires a fresh review before publishing a draft with a retired global rate', function () {
    $this->payload['sections']['events']['en'] .= ' Default fee [[event]]%.';
    $this->putJson($this->url,$this->payload)->assertOk();
    $this->postJson($this->url.'/publish',$this->approve)->assertJsonValidationErrors('events');
    $this->getJson($this->public)->assertJsonPath('data.release',null);
});

it('keeps drafts private and releases English terms at the UTC boundary', function () {
    $this->putJson($this->url,$this->payload)->assertOk();
    $this->getJson($this->public)->assertJsonPath('data.release',null);
    $this->putJson($this->url,$this->payload)->assertStatus(409);
    $this->postJson($this->url.'/publish',$this->approve+['effective_at'=>now()->addHour()->toISOString()])->assertOk();
    $this->getJson($this->public.'/1')->assertNotFound();
    $this->getJson($this->public)->assertJsonPath('data.release',null);
    $this->travel(61)->minutes();
    $this->getJson($this->public)->assertJsonPath('data.release.version',1)
        ->assertJsonPath('data.release.sections.about.en',$this->payload['sections']['about']['en'])
        ->assertDontSee('[[event_hours]]')->assertDontSee('editor_id');
    $first=$this->getJson($this->public.'/1')->json('data.release');
    $this->payload['sections']['about']['en']='Updated text';
    $this->payload['revision']=2;
    $this->putJson($this->url,$this->payload)->assertOk();
    $this->approve['revision']=3;
    $this->postJson($this->url.'/publish',$this->approve)->assertOk();
    $this->postJson($this->url.'/publish',$this->approve)->assertStatus(409);
    $this->getJson($this->public)->assertJsonPath('data.release.version',2);
    expect($this->getJson($this->public.'/1')->json('data.release'))->toBe($first);
});

it('requires the editor grant and reserves publication for super admins',function(){
    foreach (['provider_admin','country_admin','platform_staff','admin'] as $role) {
        $actor=User::factory()->create(['status'=>User::ACTIVE])->assignRole($role);
        $this->actingAs($actor)->getJson($this->url)->assertForbidden();
        $actor->forceFill(['custom_permissions'=>['grant'=>[Capabilities::DRAFT_POLICIES]]])->save();
        $this->actingAs($actor->fresh());
        if ($role==='admin') $this->putJson($this->url,$this->payload)->assertOk();
        else $this->putJson($this->url,$this->payload)->assertForbidden();
        $this->postJson($this->url.'/publish',$this->approve)->assertForbidden();
    }
});

it('requires review, English text and current checkout rules', function () {
    $this->payload['sections']['events']['en']='';
    $this->putJson($this->url,$this->payload)->assertOk();
    $this->postJson($this->url.'/publish',$this->approve)->assertStatus(422);
    $this->postJson($this->url.'/publish',array_diff_key($this->approve,['confirmed'=>1]))->assertStatus(422);
    $this->approve['rule_id']='old';
    $this->postJson($this->url.'/publish',$this->approve)->assertStatus(409);
    $this->getJson($this->public)->assertJsonPath('data.release',null);
});

it('isolates disposable preview releases from the live policy',function(){
    $header=['X-Policy-Rehearsal'=>str_repeat('b',32)];
    config(['preview.workspace'=>false]);
    $this->putJson($this->url,$this->payload,$header)->assertForbidden();
    config(['preview.workspace'=>true]);
    $this->putJson($this->url,$this->payload,$header)->assertOk();
    $this->postJson($this->url.'/publish',$this->approve,$header)->assertOk();
    $this->getJson($this->public,$header)->assertJsonPath('data.release.version',1);
    $this->getJson($this->public)->assertJsonPath('data.release',null);
    $this->deleteJson($this->url.'/rehearsal')->assertForbidden();
    $this->deleteJson($this->url.'/rehearsal',[],$header)->assertOk();
    $this->assertDatabaseCount('platform_policies',0);
});

it('publishes all English topics with resolved checkout values', function () {
    foreach (['customer'=>16, 'provider'=>17, 'privacy'=>12] as $document=>$count) {
        $url = '/api/admin/platform-policies/'.$document;
        $item = $this->getJson($url)->assertOk()->json('data');
        $sections = $item['draft']['sections'];
        expect($sections)->toHaveCount($count);
        $this->putJson($url, [
            'revision'=>0, 'rule_id'=>$item['rule_id'], 'summary'=>'Updated terms',
            'sections'=>array_map(fn($s)=>['en'=>$s['en']], $sections),
        ])->assertOk();
        $this->postJson($url.'/publish', ['rule_id'=>$item['rule_id']]+$this->approve)->assertOk();
        $released = $this->getJson('/api/marketplace/policies/'.$document)->assertOk()->json('data.release.sections');
        expect(array_keys($released))->toBe(array_keys($sections));
        foreach ($sections as $key=>$section) {
            expect(array_keys($section))->toBe(['title','en']);
            $expected = $section['en'];
            foreach ($item['rules'] as $name=>$value) {
                $expected = str_replace("[[$name]]", (string)$value, $expected);
            }
            expect($released[$key])->toBe(['title'=>$section['title'], 'en'=>trim($expected)]);
            expect($expected)->not->toContain('[[')->not->toMatch('/\p{Arabic}/u');
        }
    }
});

it('rejects translated fields and mixed-language copy', function () {
    $data = $this->payload;
    $data['sections']['about']['ar'] = 'الموافقة';
    $this->putJson($this->url,$data)->assertUnprocessable();
    $this->payload['sections']['about']['en'] .= ' الموافقة';
    $this->payload['summary'] = 'الموافقة';
    $this->putJson($this->url,$this->payload)->assertJsonValidationErrors(['sections.about.en','summary']);
});

it('reads only English from older releases without rewriting or republishing them', function () {
    $this->putJson($this->url,$this->payload)->assertOk();
    $this->postJson($this->url.'/publish',$this->approve)->assertOk();
    $row = \Illuminate\Support\Facades\DB::table('platform_policies')->where('version',1);
    $snapshot = json_decode($row->value('snapshot'),true);
    $snapshot['about'] += ['ar'=>'الموافقة', 'title_ar'=>'شروط'];
    $saved = json_encode($snapshot);
    $row->update(['snapshot'=>$saved]);
    $this->getJson($this->public.'/1')->assertOk()->assertJsonMissingPath('data.release.sections.about.ar');
    $this->getJson($this->url)->assertOk()->assertJsonMissingPath('data.history.0.sections.about.title_ar');
    $this->putJson($this->url,['revision'=>2]+$this->payload)->assertOk();
    $this->postJson($this->url.'/publish',['revision'=>3]+$this->approve)->assertUnprocessable();
    expect($row->value('snapshot'))->toBe($saved);
});
