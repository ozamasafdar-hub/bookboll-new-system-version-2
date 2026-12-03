<?php

use App\Models\{Business, BusinessCustomer, MarketingCampaign, Setting, User, WhatsappOutbound, WhatsappQueuedCampaign};
use App\Services\WhatsappService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as MetaRequest;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    foreach (['super_admin','provider_admin','customer'] as $role) Role::findOrCreate($role, 'web');
    $this->owner = User::factory()->create()->assignRole('provider_admin');
    $this->owner->forceFill(['custom_permissions'=>['grant'=>['manage_customers','manage_website']]])->save();
    $this->business = Business::create(['name'=>'QA sender','username'=>'qa-campaign-sender','owner_id'=>$this->owner->id,'plan'=>'premium',
        'whatsapp_config'=>['phone_number_id'=>'123','waba_id'=>'456','access_token'=>'fake-token','enabled'=>true]]);
    $this->base = '/api/admin/whatsapp';
    $this->actingAs($this->owner)->withHeader('from','admin-web');
    Http::preventStrayRequests();
});

function campaignCustomer($test, string $phone, bool $consent = true, bool $linked = true): User
{
    $buyer = User::factory()->create(['phone'=>$phone, 'marketing_whatsapp'=>$consent])->assignRole('customer');
    if ($linked) BusinessCustomer::link($test->owner->id, $buyer->id);
    else $buyer->forceFill(['created_by'=>null])->saveQuietly();
    return $buyer;
}

it('returns local sender readiness independently of credentials access or delivery and preserves partial setup edits', function () {
    $this->getJson($this->base.'/campaign-readiness')->assertOk()->assertExactJson([
        'success'=>true, 'message'=>'Campaign sender', 'data'=>['ready'=>true,'is_provider'=>true,'missing'=>[],'delivery_enabled'=>true],
    ]);
    $this->putJson($this->base.'/config', ['display_number'=>'+974 5555 0000'])->assertOk()->assertJsonPath('data.campaign_readiness.ready',true);
    $this->owner->forceFill(['custom_permissions'=>['grant'=>['manage_customers'],'revoke'=>['manage_website','manage_platform_website']]])->save();
    $this->actingAs($this->owner->fresh())->getJson($this->base.'/campaign-readiness')->assertOk()->assertJsonPath('data.ready',true);
    $this->getJson($this->base.'/config')->assertForbidden();
    $this->owner->forceFill(['custom_permissions'=>['grant'=>['manage_website'],'revoke'=>['manage_customers']]])->save();
    $this->actingAs($this->owner->fresh())->getJson($this->base.'/config')->assertOk();
    $this->getJson($this->base.'/campaign-readiness')->assertForbidden();
    $this->postJson($this->base.'/action',['action'=>'send_campaign'])->assertForbidden();
    $this->postJson($this->base.'/queue',[])->assertForbidden();
    $this->postJson($this->base.'/queue/process')->assertForbidden();
    Http::assertNothingSent();
});

it('requires a current Premium entitlement for campaigns and leaves existing email recording intact', function () {
    $this->business->update(['plan'=>'free']);
    $this->getJson($this->base.'/campaign-readiness')->assertOk()->assertJsonPath('data.ready',true);
    $this->postJson($this->base.'/action',['action'=>'send_campaign'])->assertStatus(402);
    $this->postJson($this->base.'/queue',[])->assertStatus(402);
    $this->postJson($this->base.'/queue/process')->assertStatus(402);
    $this->postJson('/api/admin/marketing/campaigns',['channel'=>'whatsapp'])->assertStatus(402);
    $this->postJson('/api/admin/marketing/campaigns',['channel'=>'email'])->assertCreated();
    expect(WhatsappOutbound::count())->toBe(0)->and(WhatsappQueuedCampaign::count())->toBe(0);
    Http::assertNothingSent();
});

it('requires all campaign credentials, honors the platform server secret and blocks unconfigured submissions', function () {
    $admin = User::factory()->create()->assignRole('super_admin');
    Setting::updateOrCreate(['key'=>WhatsappService::CONFIG_KEY], ['value'=>json_encode(['phone_number_id'=>'123','waba_id'=>'456'])]);
    config(['services.whatsapp.access_token'=>'']);
    $this->actingAs($admin)->getJson($this->base.'/campaign-readiness')->assertOk()
        ->assertJsonPath('data.ready',false)->assertJsonPath('data.missing',['access_token']);
    config(['services.whatsapp.access_token'=>'server-secret']);
    $this->getJson($this->base.'/campaign-readiness')->assertOk()->assertJsonPath('data.ready',true)->assertDontSee('server-secret');
    $this->business->update(['whatsapp_config'=>['phone_number_id'=>'123','enabled'=>true]]);
    $this->actingAs($this->owner)->getJson($this->base.'/campaign-readiness')->assertOk()
        ->assertJsonPath('data.missing',['waba_id','access_token']);
    $this->postJson($this->base.'/queue',[])->assertConflict();
    $this->postJson('/api/admin/marketing/campaigns',['channel'=>'whatsapp'])->assertConflict();
    $this->postJson($this->base.'/action',['action'=>'send_campaign','template'=>['name'=>'qa'],'recipients'=>[['customerId'=>1]]])
        ->assertOk()->assertJsonPath('data.ok',false);
    expect(MarketingCampaign::count())->toBe(0)->and(WhatsappQueuedCampaign::count())->toBe(0);
    Http::assertNothingSent();
});

it('uses scoped opted-in customer numbers at review and actual dispatch, keeping preview read-only', function () {
    $allowed = campaignCustomer($this, '+974 5555 0000');
    $duplicate = campaignCustomer($this, '0097455550000');
    $withdrawn = campaignCustomer($this, '+974 5555 0001', false);
    $foreign = campaignCustomer($this, '+974 5555 0002', true, false);
    $invalid = campaignCustomer($this, 'invalid');
    $customers = [$allowed,$duplicate,$withdrawn,$foreign,$invalid];
    $ids = array_map(fn($c) => $c->id, $customers);
    $review = $this->postJson($this->base.'/campaign-audience',['customer_ids'=>$ids])->assertOk()->json('data');
    expect($review)->toMatchArray(['selected_count'=>5,'skipped_duplicate'=>1,'skipped_unavailable'=>1,'skipped_no_consent'=>1,'skipped_no_phone'=>1,'over_limit'=>0])
        ->and($review['recipients'])->toBe([['id'=>(string)$allowed->id,'full_name'=>$allowed->name,'phone'=>'97455550000']]);
    $input = ['action'=>'send_campaign','template'=>['name'=>'sample','language'=>'en_US'],
        'recipients'=>array_map(fn($id)=>['customerId'=>$id,'to'=>'+19990000000'], $ids)];
    config(['preview.enabled'=>true,'preview.workspace'=>true]);
    $this->owner->forceFill(['workspace_access'=>true])->save();
    $this->getJson($this->base.'/campaign-readiness')->assertOk()->assertJsonPath('data.ready',true)->assertJsonPath('data.delivery_enabled',false);
    $this->getJson($this->base.'/campaign-templates')->assertOk()->assertJsonPath('data.ok',false);
    $this->postJson($this->base.'/campaign-audience',['customer_ids'=>$ids])->assertOk();
    $this->postJson($this->base.'/queue',[])->assertConflict();
    $this->postJson($this->base.'/action',$input)->assertConflict();
    expect(WhatsappOutbound::count())->toBe(0)->and(MarketingCampaign::count())->toBe(0);
    Http::assertNothingSent();

    config(['preview.enabled'=>false,'preview.workspace'=>false]);
    Http::fake(['*/messages'=>Http::response(['messages'=>[['id'=>'fake-one','message_status'=>'accepted']]])]);
    $this->postJson($this->base.'/action',$input)->assertOk()->assertJsonPath('data.sent',1)->assertJsonPath('data.dropped',4);
    Http::assertSent(fn(MetaRequest $r) => $r['to']==='97455550000' && str_ends_with($r->url(), '/123/messages'));
    Http::assertSentCount(1);
});

it('queues only the requested language and rechecks consent and cancellation before dispatch', function () {
    $eligible = campaignCustomer($this, '+97455550000');
    $dropsOut = campaignCustomer($this, '+97455550001');
    $body = ['template_name'=>'announcement','template_language'=>'en_US','payload'=>['recipients'=>[
        ['customerId'=>$eligible->id],['customerId'=>$dropsOut->id]],'bodyText'=>'Hello']];
    $discard = $this->postJson($this->base.'/queue',$body)->assertCreated()->json('data.row.id');
    $this->postJson($this->base.'/queue/'.$discard.'/cancel')->assertOk();
    $id = $this->postJson($this->base.'/queue',$body)->assertCreated()->assertJsonPath('data.row.recipient_count',2)
        ->assertJsonMissingPath('data.row.payload')->json('data.row.id');
    $dropsOut->update(['marketing_whatsapp'=>false]);
    Http::assertNothingSent();
    $templates = fn($enStatus)=>['data'=>[
        ['name'=>'announcement','language'=>'en_US','status'=>$enStatus],['name'=>'announcement','language'=>'ar','status'=>'APPROVED']]];
    Http::fake(['*/message_templates*'=>Http::sequence()->push($templates('PENDING'))->push($templates('APPROVED')),
        '*/messages'=>Http::response(['messages'=>[['id'=>'fake-queued','message_status'=>'accepted']]])]);
    $this->postJson($this->base.'/queue/process')->assertOk()->assertJsonPath('data.sent',[]);
    expect(WhatsappQueuedCampaign::find($id)->status)->toBe('awaiting_approval');
    $this->postJson($this->base.'/queue/process')->assertOk()->assertJsonPath('data.sent.0.status','sent')
        ->assertJsonPath('data.sent.0.result.sent',1)->assertJsonPath('data.sent.0.result.dropped',1);
    $this->postJson($this->base.'/queue/process')->assertOk()->assertJsonPath('data.checked',0);
    expect(WhatsappQueuedCampaign::find($discard)->status)->toBe('cancelled')->and(WhatsappOutbound::count())->toBe(1);
    Http::assertSentCount(3);
});

it('counts valid destinations beyond the campaign cap after removing duplicates and unavailable selections', function () {
    $ids = [];
    foreach (range(1,201) as $number) {
        $ids[] = campaignCustomer($this, '+9745'.str_pad((string)$number,7,'0',STR_PAD_LEFT))->id;
    }
    $duplicate = campaignCustomer($this, '+97450000001');
    array_splice($ids, 1, 0, [$duplicate->id]);
    $ids[] = 99999999;
    $data = $this->postJson($this->base.'/campaign-audience',['customer_ids'=>$ids])->assertOk()->json('data');
    expect($data)->toMatchArray(['selected_count'=>203,'skipped_duplicate'=>1,'skipped_unavailable'=>1,'over_limit'=>1])
        ->and($data['recipients'])->toHaveCount(200)
        ->and($data['recipients'][199]['phone'])->toBe('97450000200');
    Http::assertNothingSent();
});

it('records no successful submission if every queued customer withdraws consent', function () {
    $customer = campaignCustomer($this, '+97455551111');
    $response = $this->postJson($this->base.'/queue', ['template_name'=>'qa','payload'=>['recipients'=>[['customerId'=>$customer->id]]]])->assertCreated();
    $customer->update(['marketing_whatsapp'=>false]);
    Http::fake(['*/message_templates*'=>Http::response(['data'=>[['name'=>'qa','language'=>'en_US','status'=>'APPROVED']]])]);
    $this->postJson($this->base.'/queue/process')->assertOk()->assertJsonPath('data.sent.0.status','failed')
        ->assertJsonPath('data.sent.0.result.sent',0)->assertJsonPath('data.sent.0.sent_at',null);
    expect(WhatsappQueuedCampaign::find($response->json('data.row.id'))->status)->toBe('failed')->and(WhatsappOutbound::count())->toBe(0);
    Http::assertSentCount(1); // Only the template status was read.
});
