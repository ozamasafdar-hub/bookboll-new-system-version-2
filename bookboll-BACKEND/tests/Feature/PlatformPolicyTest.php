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
        'sections'=>array_map(fn($s)=>['en'=>$s['en'],'ar'=>$s['ar']],$item['draft']['sections'])];
    $this->approve = ['revision'=>1,'rule_id'=>$item['rule_id'],'confirmed'=>true,'reviewed'=>true];
});

it('keeps default event settlement and explicit agreement notices consistent in both languages', function () {
    $defaults = [];
    foreach (['customer','provider','privacy'] as $document) {
        $defaults[$document] = $this->getJson('/api/admin/platform-policies/'.$document)
            ->assertOk()->json('data.draft.sections');
    }

    foreach (['en'=>'Accept and continue', 'ar'=>'الموافقة والمتابعة'] as $language=>$action) {
        foreach (['customer','provider'] as $audience) {
            $terms = $defaults[$audience];
            expect($terms['events'][$language])->toContain('Wise')
                ->toContain($language === 'en' ? 'credit' : 'رصيد')
                ->not->toContain('own connected Stripe account', 'حسابه الخاص المرتبط بمنصة Stripe');
            expect($terms['changes'][$language])->toContain($action);
        }
        expect($defaults['privacy']['changes'][$language])
            ->toContain($language === 'en' ? 'No acceptance is required' : 'لا يلزم قبول')
            ->not->toContain($action);
    }
});

it('keeps drafts private and releases both languages at the UTC boundary', function () {
    $this->putJson($this->url,$this->payload)->assertOk();
    $this->getJson($this->public)->assertJsonPath('data.release',null);
    $this->putJson($this->url,$this->payload)->assertStatus(409);
    $this->postJson($this->url.'/publish',$this->approve+['effective_at'=>now()->addHour()->toISOString()])->assertOk();
    $this->getJson($this->public.'/1')->assertNotFound();
    $this->getJson($this->public)->assertJsonPath('data.release',null);
    $this->travel(61)->minutes();
    $this->getJson($this->public)->assertJsonPath('data.release.version',1)
        ->assertJsonPath('data.release.sections.about.ar',$this->payload['sections']['about']['ar'])
        ->assertDontSee('[[event]]')->assertDontSee('editor_id');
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

it('requires review, both languages and current checkout rules', function () {
    $this->payload['sections']['events']['ar']='';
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

it('releases complete Arabic defaults with the same rule tokens and figures as English', function () {
    foreach (['customer'=>16, 'provider'=>17, 'privacy'=>12] as $document=>$count) {
        $url = '/api/admin/platform-policies/'.$document;
        $item = $this->getJson($url)->assertOk()->json('data');
        $sections = $item['draft']['sections'];
        expect($sections)->toHaveCount($count);
        foreach ($sections as $key=>$section) {
            expect($section['title_ar'])->toMatch('/\p{Arabic}/u');
            expect($section['ar'])->toMatch('/\p{Arabic}/u');
            foreach (['en','ar'] as $locale) {
                preg_match_all('/\[\[\w+\]\]%?|\d+|•|\n\n|support@bookboll\.com/u', $section[$locale], $matches);
                $values[$locale] = $matches[0];
                sort($values[$locale]);
            }
            $this->assertSame($values['en'], $values['ar'], "$document/$key");
        }

        $this->putJson($url, [
            'revision'=>0, 'rule_id'=>$item['rule_id'], 'summary'=>'Test terms',
            'sections'=>array_map(fn($s)=>['en'=>$s['en'],'ar'=>$s['ar']], $sections),
        ])->assertOk();
        $this->postJson($url.'/publish', array_replace($this->approve, ['rule_id'=>$item['rule_id']]))->assertOk();
        $released = $this->getJson('/api/marketplace/policies/'.$document)->assertOk()->json('data.release.sections');
        expect(array_keys($released))->toBe(array_keys($sections));
        foreach ($released as $section) {
            expect($section['ar'])->toMatch('/\p{Arabic}/u')->not->toContain('[[');
        }
    }
});
