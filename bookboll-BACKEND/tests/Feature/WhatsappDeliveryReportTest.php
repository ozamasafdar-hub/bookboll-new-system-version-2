<?php

use App\Models\Business;
use App\Models\MarketingCampaign;
use App\Models\User;
use App\Models\WhatsappOutbound;
use App\Services\WhatsappService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    foreach (['super_admin', 'provider_admin', 'provider_viewer'] as $role) Role::findOrCreate($role, 'web');
    $this->owner = User::factory()->create()->assignRole('provider_admin');
    $this->other = User::factory()->create()->assignRole('provider_admin');
    $this->business = Business::create(['name' => 'Test sender', 'username' => 'test-sender',
        'owner_id' => $this->owner->id, 'whatsapp_config' => ['phone_number_id' => '123', 'app_secret' => 'own-app',
            'access_token' => 'fake', 'verify_token' => 'OwnToken']]);
    $this->actingAs($this->owner)->withHeader('from', 'admin-web');
    Http::preventStrayRequests();
});

function deliveryCampaign(?int $owner, string $subject = 'Reminder', int $planned = 12, string $channel = 'whatsapp'): MarketingCampaign
{
    return MarketingCampaign::create(['owner_user_id' => $owner, 'channel' => $channel, 'subject' => $subject,
        'recipient_count' => $planned]);
}

function deliveryMessage(?int $owner, ?int $campaign, string $status, array $extra = []): WhatsappOutbound
{
    return WhatsappOutbound::create($extra + ['owner_user_id' => $owner, 'campaign_id' => $campaign,
        'kind' => 'template', 'to_number' => '97455550000', 'template_name' => 'reminder', 'status' => $status]);
}

function receiveDeliveryReceipt($test, array $statuses, ?string $secret, string $phone = '123')
{
    $raw = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => 'waba', 'changes' => [[
        'field' => 'messages', 'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => $phone],
            'statuses' => $statuses],
    ]]]]], JSON_THROW_ON_ERROR);
    $headers = ['CONTENT_TYPE' => 'application/json'];
    if ($secret !== null) $headers['HTTP_X_HUB_SIGNATURE_256'] = 'sha256='.hash_hmac('sha256', $raw, $secret);
    return $test->call('POST', '/api/whatsapp/webhook', [], [], [], $headers, $raw);
}

it('paginates the correct sender history and measures messages across the whole campaign', function () {
    $owner = $this->owner->id;
    $campaign = deliveryCampaign($owner);
    $theirCampaign = deliveryCampaign($this->other->id);
    $platform = deliveryCampaign(null);
    $email = deliveryCampaign($owner, 'email', 1, 'email');
    foreach (['sent', 'read', 'delivered', 'pending', 'undocumented'] as $status) deliveryMessage($owner, $campaign->id, $status);
    deliveryMessage($owner, $campaign->id, 'failed', ['error_code' => 130403, 'wa_message_id' => 'accepted-then-failed']);
    deliveryMessage($owner, $campaign->id, 'failed', ['error_code' => 131050]);
    deliveryMessage($owner, $campaign->id, 'failed', ['error_code' => 131026]);
    deliveryMessage($owner, null, 'sent');
    deliveryMessage($this->other->id, $campaign->id, 'read');
    deliveryMessage(null, $platform->id, 'read');
    $orphan = 800001;
    deliveryMessage($owner, $orphan, 'delivered');
    deliveryMessage($this->other->id, $orphan, 'read');
    $base = '/api/admin/whatsapp';
    $reports = collect($this->getJson($base.'/campaigns')->assertOk()->assertJsonPath('data.pagination.total', 2)
        ->json('data.campaigns'))->keyBy('id');
    expect($reports[$orphan])->toMatchArray(['historical' => true, 'subject' => 'reminder', 'recipient_count' => null])
        ->and($reports[$orphan]['delivery'])->toMatchArray(['total' => 1, 'delivered' => 1, 'read' => 0, 'untracked' => null])
        ->and($reports[$campaign->id]['delivery'])->toMatchArray(['total' => 8, 'sent' => 4, 'delivered' => 2, 'read' => 1,
            'pending' => 1, 'failed' => 3, 'unknown' => 1, 'untracked' => 4, 'blocked_by_business' => 1, 'opted_out' => 1,
            'recipient_blocked' => null, 'awaiting_delivery' => 1]);
    $list = $base.'/outbound?campaign_id='.$campaign->id;
    $p1 = $this->getJson($list.'&per_page=3')->assertOk()->assertJsonPath('data.pagination.last_page', 3)
        ->assertJsonPath('data.campaign.delivery.total', 8)->json('data.outbound');
    $p2 = $this->getJson($list.'&per_page=3&page=2')->assertOk()->json('data.outbound');
    expect(array_intersect(array_column($p1, 'id'), array_column($p2, 'id')))->toBeEmpty();
    $this->getJson($list.'&status=delivered')->assertOk()->assertJsonPath('data.pagination.total', 1);
    $this->getJson($list.'&status=unknown')->assertOk()->assertJsonPath('data.outbound.0.status','unknown');
    $this->getJson($base.'/outbound?limit=2')->assertOk()->assertJsonPath('data.pagination.total', 10)->assertJsonCount(2, 'data.outbound');
    foreach ([$platform->id, $theirCampaign->id, $email->id] as $inaccessible) {
        $this->getJson($base.'/outbound?campaign_id='.$inaccessible)->assertNotFound();
    }
    $this->getJson($base.'/outbound?per_page=15000')->assertUnprocessable();
    $this->deleteJson('/api/admin/marketing/campaigns/'.$campaign->id)->assertConflict();
    $this->getJson($list)->assertOk()->assertJsonPath('data.campaign.id', $campaign->id);

    $admin = User::factory()->create()->assignRole('super_admin');
    $this->actingAs($admin)->getJson($base.'/campaigns')->assertOk()->assertJsonPath('data.pagination.total',1)
        ->assertJsonPath('data.campaigns.0.id', $platform->id);
});

it('preserves confirmed delivery and failure evidence across duplicate and unordered signed receipts', function () {
    config(['services.whatsapp.app_secret' => 'shared-key']);
    $c = deliveryCampaign($this->owner->id);
    $m = deliveryMessage($this->owner->id, $c->id, 'pending', ['wa_message_id' => 'm123', 'accepted_by_meta' => false]);
    $event = ['id' => 'm123', 'recipient_id' => '97455550000'];
    $failed = $event + ['status' => 'failed', 'errors' => [['code' => 131026, 'title' => 'Undeliverable']]];
    $sent = $event + ['status' => 'sent'];
    receiveDeliveryReceipt($this, [$failed], 'shared-key')->assertOk();
    receiveDeliveryReceipt($this, [$sent, $failed], 'shared-key')->assertOk();
    expect($m->fresh()->status)->toBe('failed')->and((int) $m->fresh()->error_code)->toBe(131026)
        ->and((bool) $m->fresh()->accepted_by_meta)->toBeTrue();
    $read = $event + ['status' => 'read'];
    receiveDeliveryReceipt($this, [$read, $read, $failed, $event + ['status' => 'delivered'], $event + ['status' => 'deleted']], 'shared-key')->assertOk();
    expect($m->fresh()->status)->toBe('read')->and($m->fresh()->error_code)->toBeNull();
    $this->getJson('/api/admin/whatsapp/outbound?campaign_id='.$c->id)->assertOk()
        ->assertJsonPath('data.campaign.delivery.total',1)->assertJsonPath('data.campaign.delivery.delivered',1)
        ->assertJsonPath('data.campaign.delivery.read',1)->assertJsonPath('data.campaign.delivery.failed',0);
});

it('accepts provider verification and applies a provider signature only to its own phone and sender', function () {
    config(['services.whatsapp.app_secret' => '']);
    Business::create(['name'=>'Other sender','username'=>'other-wa','owner_id'=>$this->other->id,
        'whatsapp_config'=>['phone_number_id'=>'123','app_secret'=>'another-app']]);
    $matching = [];
    foreach ([$this->owner->id, $this->other->id, null] as $owner) {
        $matching[] = deliveryMessage($owner, null, 'sent', ['sender_phone_number_id'=>'123','wa_message_id'=>'scope-id']);
    }
    $differentPhone = deliveryMessage($this->owner->id, null, 'sent', ['sender_phone_number_id'=>'456','wa_message_id'=>'scope-id']);
    $challenge = '/api/whatsapp/webhook?hub_mode=subscribe&hub_challenge=verified&hub_verify_token=';
    $this->get($challenge.'OwnToken')->assertOk()->assertSeeText('verified');
    $this->get($challenge.'owntoken')->assertForbidden();
    $event = [['id'=>'scope-id', 'status'=>'read']];
    receiveDeliveryReceipt($this, $event, null)->assertForbidden();
    receiveDeliveryReceipt($this, $event, 'incorrect')->assertForbidden();
    receiveDeliveryReceipt($this, $event, 'own-app', '456')->assertForbidden();
    receiveDeliveryReceipt($this, $event, 'own-app')->assertOk();
    expect(array_map(fn ($m) => $m->fresh()->status, $matching))->toBe(['read','sent','sent'])
        ->and($differentPhone->fresh()->status)->toBe('sent');
});

it('reports held, rejected, unknown and early delivered results from simulated Meta responses', function () {
    $this->business->update(['whatsapp_config'=>array_merge($this->business->whatsapp_config, ['enabled'=>true,'waba_id'=>'456'])]);
    $sender = app(WhatsappService::class)->senderForCaller($this->owner);
    $campaign = deliveryCampaign($this->owner->id, 'reminder', 5);
    $foreign = deliveryCampaign($this->other->id);
    Role::findOrCreate('customer','web');
    $recipients = [];
    foreach (range(0,4) as $n) {
        $customer = User::factory()->create(['phone'=>'+9745555000'.$n,'marketing_whatsapp'=>true])->assignRole('customer');
        \App\Models\BusinessCustomer::link($this->owner->id, $customer->id);
        $recipients[] = ['customerId'=>$customer->id, 'to'=>$customer->phone];
    }
    $template = ['template'=>['name'=>'reminder'], 'recipients'=>$recipients];
    receiveDeliveryReceipt($this, [['id'=>'early','status'=>'read']], 'own-app')->assertOk();
    Http::fake(['*' => Http::sequence()
        ->push(['messages'=>[['id'=>'early','message_status'=>'accepted']]])
        ->push(['messages'=>[['id'=>'held','message_status'=>'held_for_quality_assessment']]])
        ->push(['error'=>['code'=>130403,'message'=>'Business blocked this recipient']],400)
        ->push(['error'=>['code'=>131050,'message'=>'Marketing opt-out']],400)
        ->push(['messages'=>[]])]);
    $service = app(WhatsappService::class);
    expect($service->sendCampaign($sender, $template+['campaignId'=>$foreign->id], $this->owner)['ok'])->toBeFalse();
    Http::assertNothingSent();
    $out = $service->sendCampaign($sender, $template+['campaignId'=>$campaign->id], $this->owner);
    expect($out)->toMatchArray(['sent'=>1,'pending'=>1,'failed'=>2,'unknown'=>1,'dropped'=>0]);
    $this->getJson('/api/admin/whatsapp/outbound?campaign_id='.$campaign->id)->assertOk()
        ->assertJsonPath('data.campaign.delivery.read',1)->assertJsonPath('data.campaign.delivery.sent',1)
        ->assertJsonPath('data.campaign.delivery.blocked_by_business',1)->assertJsonPath('data.campaign.delivery.opted_out',1)
        ->assertJsonPath('data.campaign.delivery.untracked',0);
    Http::assertSentCount(5);
});

it('never falls back to platform settings or history for an unassigned provider manager', function () {
    Role::findOrCreate('facility_admin', 'web');
    $manager = User::factory()->create()->assignRole('facility_admin');
    $this->actingAs($manager);
    foreach (['outbound', 'campaigns', 'queue', 'config'] as $resource) {
        $this->getJson('/api/admin/whatsapp/'.$resource)->assertForbidden();
    }
    $this->putJson('/api/admin/whatsapp/config', ['phone_number_id'=>'123'])->assertForbidden();
    $this->postJson('/api/admin/whatsapp/action', ['action'=>'status'])->assertForbidden();
    Http::assertNothingSent();
});

