<?php

use App\Models\{Business, BusinessMembership, BusinessWalletPayout, BusinessWalletEntry, BookbollTreasuryEntry, ProviderWiseTransfer, User};
use App\Services\{BookbollTreasury, BusinessWalletLedger, ProviderWisePayouts};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);
beforeEach(function () {
    config(['preview.workspace'=>true, 'preview.enabled'=>false, 'business_wallet.settlement_currency'=>true,
        'bookboll_balance.sandbox_token'=>'sandbox-test', 'bookboll_balance.sandbox_profile_id'=>1,
        'bookboll_balance.sandbox_balance_id'=>2, 'bookboll_balance.sandbox_recipient_id'=>99]);
    foreach (['super_admin','provider_admin','platform_staff','customer'] as $role) Role::findOrCreate($role,'web');
    $this->admin=User::factory()->create(['status'=>'active']); $this->admin->assignRole('super_admin');
    $this->actingAs($this->admin);
    $this->ledger=app(BusinessWalletLedger::class); $this->service=app(ProviderWisePayouts::class);
    $this->owner=User::factory()->create(['status'=>'active']); $this->owner->assignRole('provider_admin');
    $this->business=Business::create(['name'=>'QA Wise provider', 'username'=>'qa-wise-'.uniqid(), 'owner_id'=>$this->owner->id,'status'=>'active']);
    BusinessMembership::create(['business_id'=>$this->business->id,'user_id'=>$this->owner->id,'role'=>'owner','scope'=>'all','status'=>'active']);
    $this->wallet=$this->ledger->wallet($this->business->id,'AUD');
    $this->ledger->entry($this->wallet,'qa-opening','opening',10000,now()->subDays(31));
    $this->bank=['country'=>'AU','holder'=>'QA Wise Provider','bank_name'=>'QA bank','account'=>'12345678','routing'=>'062000'];
    $this->payout=$this->wallet->payouts()->create(['cycle'=>now()->subMonth()->format('Y-m'), 'amount_minor'=>10000,'bank_snapshot'=>$this->bank,'sandbox_only'=>true]);
    $this->wiseState='processing'; $this->fundFails=false; $this->createFails=false; $this->recipientChanged=false; $this->cash=1000000;
    $this->wrongEvidence=false; $this->badQuote=false; $this->fundingEvidence=[]; $this->reportedTarget=98;
    $this->statement=null; $this->cancelFails=false;
    Http::preventStrayRequests();
    Http::fake(function ($r) {
        $path=parse_url($r->url(),PHP_URL_PATH);
        if ($path==='/2026Q4/profiles/1/balance-statements/2/statement.json') return Http::response($this->statement??[], $this->statement===null?403:200);
        if ($path==='/2026Q4/transfers/123/cancel' && $r->method()==='PUT') {
            if ($this->cancelFails) return Http::response(['errors'=>[['code'=>'cancellation.not.allowed']]],409);
            $this->wiseState='cancelled'; return Http::response(['id'=>123,'status'=>'cancelled']);
        }
        if ($path==='/2026Q4/accounts' && $r->method()==='POST') return Http::response(['id'=>3]);
        if ($path==='/2026Q4/accounts/3') return Http::response(['id'=>3,'profileId'=>1,'currency'=>'AUD','active'=>true,'isInternal'=>false,
            'name'=>['fullName'=>'QA Wise Provider'],'details'=>['accountNumber'=>$this->recipientChanged?'87654321':'12345678','bsbCode'=>'062000']]);
        if ($path==='/2026Q4/profiles/1/balances/2') return Http::response(['id'=>2,'currency'=>'AUD','amount'=>['currency'=>'AUD','value'=>$this->cash/100]]);
        if ($path==='/2026Q4/profiles/1/quotes') return Http::response(['id'=>'quote-'.uniqid(),'sourceCurrency'=>'AUD','targetCurrency'=>'AUD','rate'=>1,
            'expirationTime'=>now()->addMinutes(30)->toIso8601String(), 'paymentOptions'=>[['payIn'=>'BALANCE','payOut'=>'BANK_TRANSFER','disabled'=>false,
                'sourceAmount'=>$r['sourceAmount'], 'targetAmount'=>$r['sourceAmount']-($this->badQuote?1:2), 'price'=>['total'=>['value'=>['amount'=>2,'currency'=>'AUD']]]]]]);
        if ($path==='/2026Q4/transfers' && $r->method()==='POST') return Http::response($this->createFails?['errors'=>[]]:['id'=>123,'targetAccount'=>3],$this->createFails?502:200);
        if ($path==='/2026Q4/profiles/1/transfers/123/payments') return Http::response($this->fundFails?['errors'=>[]]:['status'=>'COMPLETED'],$this->fundFails?403:200);
        if ($path==='/2026Q4/transfers/123') return Http::response(['id'=>123,'targetAccount'=>$this->wrongEvidence?99:3,'sourceCurrency'=>'AUD','targetCurrency'=>'AUD','sourceValue'=>100,'targetValue'=>$this->reportedTarget,'status'=>$this->wiseState]);
        if ($path==='/2026Q4/transfers/123/receipt.pdf') return Http::response('%PDF-1.7 sandbox receipt',200,['Content-Type'=>'application/pdf']);
        if ($path==='/2026Q4/transfers/123/payments') return Http::response($this->fundingEvidence);
        if ($path==='/2026Q4/simulation/transfers/123/processing') return Http::response('',200);
        throw new RuntimeException('Unexpected Wise request: '.$r->method().' '.$path);
    });
});

it('routes each payout stage once, suppresses stale email and confirms only reconciled returns', function () {
    $this->owner->forceFill(['email'=>'owner@example.com','email_verified_at'=>now(),'notification_preferences'=>['payout_pdf'=>true]])->save();
    $rows = fn($event)=>DB::table('notification_deliveries')->where('source','payout')->where('event','payout_'.$event);
    $publish = fn()=>\App\Services\PayoutNotifications::changed($this->payout);
    $publish(); $publish();
    expect($this->owner->notifications()->count())->toBe(1)
        ->and($this->admin->notifications()->count())->toBe(1);
    $q=providerQuote(); providerSubmit($q)->assertOk();
    $approved=$rows('approved')->sole();
    $notice=\App\Services\PayoutNotifications::resolve($approved);
    expect($notice['body'])->toContain('Bank ending 5678','&report='.$this->payout->id)->not->toContain('12345678')
        ->and($notice['pdf'])->toStartWith('%PDF');
    $this->wiseState='outgoing_payment_sent';
    providerRefresh()->assertOk();providerRefresh()->assertOk();
    expect(\App\Services\PayoutNotifications::resolve($approved))->toBeNull()
        ->and($rows('sent')->count())->toBe(1);
    $this->wiseState='bounced_back';providerRefresh()->assertOk();
    expect($rows('bounced')->count())->toBe(1)->and($rows('returned')->count())->toBe(0);
    $this->wiseState='funds_refunded';$this->statement=providerReturnStatement();
    providerRefresh()->assertOk();providerRefresh()->assertOk();
    $returned=$rows('returned')->sole();
    expect(\App\Services\PayoutNotifications::resolve($returned)['body'])->toContain('98.00 restored','2.00 remains');
    $this->statement=providerReturnStatement(10000);providerRefresh()->assertOk();
    expect($rows('returned')->count())->toBe(2)->and(\App\Services\PayoutNotifications::resolve($returned))->toBeNull();
    $this->owner->update(['status'=>'inactive']);
    expect(\App\Services\PayoutNotifications::resolve($rows('returned')->latest('id')->first()))->toBeNull();
});

it('sends readiness once per period and stops it if wallet conditions change',function(){
    $this->payout->update(['status'=>'cancelled']);
    $this->wallet->update(['bank_details'=>$this->bank,'auto_payout'=>true]);
    $this->owner->forceFill(['email'=>'finance@example.com','notification_preferences'=>['payout_ready'=>true]])->save();
    \App\Services\PayoutNotifications::scheduled($this->wallet);
    \App\Services\PayoutNotifications::scheduled($this->wallet);
    $row=DB::table('notification_deliveries')->where('event','payout_ready')->sole();
    expect(\App\Services\PayoutNotifications::resolve($row)['body'])->toContain('AUD 100.00 cleared');
    $this->wallet->update(['auto_payout'=>false]);
    expect(\App\Services\PayoutNotifications::resolve($row))->toBeNull();
});

it('generates both payout PDFs from the snapshot and refuses mismatched totals',function(){
    $service=app(\App\Services\ProviderWalletReport::class);
    $snap=$service->snapshot($this->wallet,\Carbon\CarbonImmutable::now(),10000);
    $this->payout->update(['statement_snapshot'=>$snap]);
    $this->ledger->entry($this->wallet,'later-sale','opening',1234,now());
    $path='/api/admin/business-wallets/'.$this->wallet->id.'/report?payout_id='.$this->payout->id;
    $this->getJson($path)->assertOk()->assertJsonPath('data.total',10000)->assertJsonPath('data.estimated',false);
    foreach(['pdf','detailed'] as $format){
        $response=$this->get($path.'&format='.$format)->assertOk();
        expect($response->getContent())->toStartWith('%PDF');
    }
    $this->payout->update(['amount_minor'=>9999]);
    $this->getJson($path)->assertStatus(409);
});

function providerQuote() { return test()->postJson('/api/admin/business-payouts/'.test()->payout->id.'/wise/quote')->assertOk()->json('data.wise'); }
function providerSubmit($q) { return test()->postJson('/api/admin/business-payouts/'.test()->payout->id.'/wise/submit',['confirmed'=>true,'fingerprint'=>$q['fingerprint']]); }
it('reuses and verifies a previous recipient only for a matching wallet and bank snapshot', function () {
    providerQuote();
    $this->payout->update(['status'=>'cancelled']);
    $this->payout=$this->wallet->payouts()->create(['cycle'=>now()->format('Y-m'), 'amount_minor'=>10000,'bank_snapshot'=>$this->bank,'sandbox_only'=>true]);
    providerQuote();
    $sent=collect(Http::recorded())->map(fn ($pair)=>$pair[0]);
    expect($sent->filter(fn ($r)=>$r->method()==='POST' && str_ends_with($r->url(),'/accounts'))->count())->toBe(1)
        ->and($sent->filter(fn ($r)=>str_ends_with($r->url(),'/accounts/3'))->count())->toBe(2);
});

it('excludes provider recipients from company linking and blocks a provider from checking the company directory', function () {
    providerQuote();
    $url='/api/admin/bookboll-balance/sandbox-recipients?recipient_id=3';
    $this->getJson($url)->assertConflict();
    $this->actingAs($this->owner);
    $this->getJson($url)->assertForbidden();
    $this->postJson('/api/admin/bookboll-balance/payout-banks',['recipient_id'=>3])->assertForbidden();
});

it('blocks a changed recipient on a retry before funding a submitted transfer', function () {
    $q=providerQuote();
    $this->createFails=true;
    providerSubmit($q)->assertStatus(502);
    $this->createFails=false;
    $this->recipientChanged=true;
    providerSubmit($q)->assertConflict();
    Http::assertNotSent(fn ($request)=>str_ends_with($request->url(),'/payments'));
});

function providerRefresh() { return test()->postJson('/api/admin/business-payouts/'.test()->payout->id.'/wise/refresh'); }
function providerReturnStatement(int $returned=9800): array {
    return ['query'=>['currency'=>'AUD','accountId'=>2], 'transactions'=>[
        ['referenceNumber'=>'TRANSFER-123','date'=>now()->toIso8601String(),'type'=>'DEBIT','amount'=>['value'=>-100,'currency'=>'AUD']],
        ['referenceNumber'=>'TRANSFER-123','date'=>now()->toIso8601String(),'type'=>'CREDIT','amount'=>['value'=>$returned/100,'currency'=>'AUD']],
    ]];
}
function providerCancel() { return test()->postJson('/api/admin/business-payouts/'.test()->payout->id.'/wise/cancel',['confirmed'=>true,'notes'=>'Bank details need correction']); }

it('releases a confirmed unfunded Wise cancellation once and stops automatic retries for the month', function () {
    $this->wallet->update(['bank_details'=>$this->bank]);
    $q=providerQuote(); providerSubmit($q)->assertOk(); $this->wiseState='incoming_payment_waiting';
    $this->statement=['query'=>['currency'=>'AUD','accountId'=>2],'transactions'=>[]];
    providerCancel()->assertOk()->assertJsonPath('data.wise.status','cancelled');
    expect(DB::table('notification_deliveries')->where('event','payout_cancelled')->count())->toBe(1);
    providerRefresh()->assertOk();
    expect($this->payout->fresh()->status)->toBe('cancelled')->and(ProviderWiseTransfer::sole()->cancel_requested_by)->toBe($this->admin->id)
        ->and($this->ledger->balances($this->wallet)['available_minor'])->toBe(10000)
        ->and($this->wallet->entries()->count())->toBe(1)->and($this->ledger->requestMonthEnd($this->wallet->fresh()))->toBeNull();
    expect(app(BookbollTreasury::class)->balances(app(BookbollTreasury::class)->account('wise_sandbox'))['reserved_minor'])->toBe(0);
    providerSubmit($q)->assertConflict();
    $this->wiseState='outgoing_payment_sent'; providerRefresh()->assertOk()->assertJsonPath('data.wise.status','cancelled');
    expect($this->wallet->entries()->count())->toBe(1);
});

it('keeps funds reserved when a cancellation is refused or the outcome cannot be reconciled', function ($case) {
    $q=providerQuote(); providerSubmit($q)->assertOk(); $this->wiseState='incoming_payment_waiting';
    $this->cancelFails=$case==='refused';
    $response=providerCancel();
    if ($case==='refused') $response->assertStatus(502); else $response->assertOk()->assertJsonPath('data.wise.status','return_pending');
    expect($this->ledger->balances($this->wallet)['awaiting_payout_minor'])->toBe(10000)->and($this->payout->fresh()->status)->toBe('pending');
    providerSubmit($q)->assertConflict();
    $this->postJson('/api/admin/business-payouts/'.$this->payout->id.'/replacement',['confirmed'=>true,'notes'=>'Try another bank'])->assertConflict();
})->with(['refused','no statement access']);

it('does not send a cancellation request after Wise starts processing or sends the money', function ($state) {
    $q=providerQuote(); providerSubmit($q)->assertOk(); $this->wiseState=$state;
    providerCancel()->assertConflict();
    Http::assertNotSent(fn($r)=>$r->method()==='PUT');
})->with(['processing','funds_converted','outgoing_payment_sent']);

it('credits the actual returned amount once and preserves original payout and company earnings', function ($sentFirst,$returned) {
    $treasury=app(BookbollTreasury::class); $pool=$treasury->account('wise_sandbox');
    $pool->entries()->create(['event_key'=>'pool-opening','type'=>'opening','amount_minor'=>50000,'description'=>'Pool balance']);
    $q=providerQuote(); providerSubmit($q)->assertOk();
    if ($sentFirst) { $this->wiseState='outgoing_payment_sent'; providerRefresh()->assertOk(); }
    $this->wiseState='funds_refunded'; $this->statement=providerReturnStatement($returned);
    providerRefresh()->assertOk()->assertJsonPath('data.wise.status','returned')->assertJsonPath('data.wise.returned_minor',$returned);
    providerRefresh()->assertOk();
    expect($this->payout->fresh()->status)->toBe('returned')->and($this->ledger->balances($this->wallet)['available_minor'])->toBe($returned)
        ->and($this->wallet->entries()->where('type','payout')->sole()->amount_minor)->toBe(-10000)
        ->and($this->wallet->entries()->where('type','payout_return')->sole()->amount_minor)->toBe($returned)
        ->and($treasury->balances($pool)['cash_minor'])->toBe(40000+$returned)
        ->and($treasury->balances($pool)['reserved_minor'])->toBe(0)
        ->and($treasury->account('recorded')->entries()->count())->toBe(0);
    $this->getJson('/api/admin/business-wallets/'.$this->wallet->id.'/entries?statement=1&type=payout_return')->assertOk()
        ->assertJsonPath('data.entries.data.0.kind','payout_return')->assertJsonPath('data.entries.data.0.amount_minor',$returned);
    $this->wiseState='processing'; providerRefresh()->assertOk()->assertJsonPath('data.wise.status','returned');
})->with([[true,10000],[true,9800],[false,9800]]);

it('credits a later returned fee only as an additional adjustment and rejects decreasing evidence', function () {
    $q=providerQuote(); providerSubmit($q)->assertOk(); $this->wiseState='funds_refunded'; $this->statement=providerReturnStatement();
    providerRefresh()->assertOk(); $this->statement=providerReturnStatement(10000); providerRefresh()->assertOk(); providerRefresh()->assertOk();
    expect($this->wallet->entries()->where('type','payout_return')->pluck('amount_minor')->all())->toBe([9800,200]);
    $this->statement=providerReturnStatement(9800); providerRefresh()->assertConflict();
    expect($this->ledger->balances($this->wallet)['available_minor'])->toBe(10000);
});

it('does not release money for mismatched or incomplete statement evidence', function ($case) {
    $q=providerQuote(); providerSubmit($q)->assertOk(); $this->wiseState='funds_refunded'; $this->statement=providerReturnStatement();
    if($case==='wrong balance') $this->statement['query']['accountId']=99;
    if($case==='wrong currency') $this->statement['transactions'][1]['amount']['currency']='USD';
    if($case==='negative credit') $this->statement['transactions'][1]['amount']['value']=-98;
    if($case==='too much') $this->statement['transactions'][1]['amount']['value']=101;
    if($case==='different transfer') $this->statement['transactions'][1]['referenceNumber']='TRANSFER-321';
    if($case==='bank deposit') $this->statement['transactions'][1]['referenceNumber']='BNK-123';
    if($case==='no debit') array_shift($this->statement['transactions']);
    providerRefresh()->assertOk()->assertJsonPath('data.wise.status','return_pending');
    expect($this->ledger->balances($this->wallet)['awaiting_payout_minor'])->toBe(10000)->and($this->wallet->entries()->count())->toBe(1);
})->with(['wrong balance','wrong currency','negative credit','too much','different transfer','bank deposit','no debit']);

it('uses funding records if the statement confirms a return but does not contain the original debit', function () {
    $q=providerQuote(); providerSubmit($q)->assertOk(); $this->wiseState='funds_refunded'; $this->statement=providerReturnStatement();
    array_shift($this->statement['transactions']); $this->fundingEvidence=[['id'=>42,'method'=>'BALANCE','amount'=>100,'currency'=>'AUD']];
    providerRefresh()->assertOk()->assertJsonPath('data.wise.status','returned');
    expect($this->ledger->balances($this->wallet)['available_minor'])->toBe(9800);
});

it('recalculates one replacement against current funds and current bank without mutating the old request', function () {
    $this->wallet->update(['bank_details'=>array_replace($this->bank,['account'=>'87654321'])]);
    $this->postJson('/api/admin/business-payouts/'.$this->payout->id.'/cancel',['notes'=>'Owner changed bank'])->assertOk();
    $this->ledger->entry($this->wallet,'new-refund','refund',-2500,now());
    $url='/api/admin/business-payouts/'.$this->payout->id.'/replacement'; $body=['confirmed'=>true,'notes'=>'Reviewed new bank account'];
    $this->postJson($url,['notes'=>'Test replacement'])->assertUnprocessable();
    $id=$this->postJson($url,$body)->assertOk()->json('data.payout.id');
    $this->postJson($url,$body)->assertOk()->assertJsonPath('data.payout.id',$id);
    $p=BusinessWalletPayout::findOrFail($id);
    expect($p->amount_minor)->toBe(7500)->and($p->bank_snapshot['account'])->toBe('87654321')
        ->and($this->payout->fresh()->bank_snapshot['account'])->toBe('12345678')->and($p->status)->toBe('pending')
        ->and($p->sandbox_only)->toBeTrue()->and(BusinessWalletPayout::count())->toBe(2);
    $this->getJson('/api/admin/business-payouts/'.$this->payout->id)->assertOk()->assertJsonPath('data.can_replace',false)->assertJsonPath('data.replacement_id',$id);
    Http::assertNothingSent();
});

it('blocks a replacement with no bank details or no eligible funds', function ($case) {
    $this->payout->update(['status'=>'cancelled']);
    if ($case==='no funds') { $this->wallet->update(['bank_details'=>$this->bank]); $this->ledger->entry($this->wallet,'refund-all','refund',-11000,now()); }
    $r=$this->postJson('/api/admin/business-payouts/'.$this->payout->id.'/replacement',['confirmed'=>true,'notes'=>'Create replacement']);
    $case==='no funds'?$r->assertConflict():$r->assertUnprocessable();
    expect(BusinessWalletPayout::count())->toBe(1);
})->with(['no bank','no funds']);

it('allows later monthly cycles after a cancellation without resurrecting the cancelled cycle', function () {
    $this->wallet->update(['bank_details'=>$this->bank]); $this->payout->update(['status'=>'cancelled']);
    expect($this->ledger->requestMonthEnd($this->wallet->fresh()))->toBeNull();
    $this->travel(1)->months();
    $next=$this->ledger->requestMonthEnd($this->wallet->fresh());
    expect($next->cycle)->not->toBe($this->payout->cycle)->and($next->amount_minor)->toBe(10000);
});

it('keeps the return and its actor visible to the owner without exposing bank or statement records', function () {
    $q=providerQuote(); providerSubmit($q)->assertOk(); $this->wiseState='incoming_payment_waiting';
    $this->statement=providerReturnStatement(); providerCancel()->assertOk();
    $this->actingAs($this->owner);
    $r=$this->getJson('/api/admin/business-wallets/'.$this->wallet->id.'/entries')->assertOk();
    expect($r->json('data.payouts.0.wise.history.2.actor_id'))->toBe($this->admin->id);
    expect($r->getContent())->toContain('returned','Bank payout returned')->not->toContain('return_evidence','accountId','12345678','sandbox-test');
    foreach(['cancel','replacement','wise/cancel'] as $action) $this->postJson('/api/admin/business-payouts/'.$this->payout->id.'/'.$action,['confirmed'=>true,'notes'=>'Try replacement'])->assertForbidden();
});

it('allows the sandbox cancel network request only for the persisted scoped cancellation', function () {
    $q=providerQuote(); providerSubmit($q)->assertOk();
    $check=fn($host='api.wise-sandbox.com',$id=123)=>\App\Support\WorkspaceIntegrations::allowsWiseSandboxRequest(new \GuzzleHttp\Psr7\Request('PUT',"https://$host/2026Q4/transfers/$id/cancel",['Authorization'=>'Bearer sandbox-test']));
    expect($check())->toBeFalse();
    $t=ProviderWiseTransfer::sole(); $t->update(['cancel_requested_at'=>now()]);
    expect($check())->toBeTrue()->and($check('api.wise.com'))->toBeFalse()->and($check('api.wise-sandbox.com',321))->toBeFalse();
    $t->update(['profile_id'=>99]); expect($check())->toBeFalse();
});

it('allows only a funded QA transfer to request an external sandbox transition without marking it paid', function () {
    $q=providerQuote(); providerSubmit($q)->assertOk();
    $url='/api/admin/business-payouts/'.$this->payout->id.'/wise/sandbox-test';
    $body=['confirmed'=>true,'state'=>'processing'];
    $this->postJson($url,$body)->assertConflict();
    $this->fundingEvidence=[['id'=>42,'method'=>'BALANCE','amount'=>99,'currency'=>'AUD']];
    $this->postJson($url,$body)->assertConflict();
    $this->fundingEvidence[0]['amount']=100;
    $this->postJson($url,['state'=>'processing'])->assertUnprocessable();
    $this->postJson($url,['confirmed'=>true,'state'=>'arbitrary'])->assertUnprocessable();
    $this->postJson($url,$body)->assertOk()->assertJsonPath('data.before.payments.0.id',42);
    expect($this->payout->fresh()->status)->toBe('pending')->and($this->wallet->entries()->where('type','payout')->count())->toBe(0);
    $this->actingAs($this->owner); $this->postJson($url,$body)->assertForbidden();
    $this->actingAs($this->admin); config(['preview.workspace'=>false]); $this->postJson($url,$body)->assertStatus(423);
});

it('quotes the saved provider bank and shows fee within the wallet debit', function () {
    $q=providerQuote();
    expect($q['debit_minor'])->toBe(10000)->and($q['fee_minor'])->toBe(200)->and($q['target_minor'])->toBe(9800);
    Http::assertSent(fn($r)=>str_ends_with($r->url(),'/accounts') && $r['accountHolderName']===$this->bank['holder'] && $r['profile']===1 && $r['details']['bsbCode']==='062000');
    Http::assertSent(fn($r)=>str_ends_with($r->url(),'/quotes') && $r['targetAccount']===3 && $r['sourceAmount']===100 && !isset($r['targetAmount']));
    expect(ProviderWiseTransfer::sole()->recipient_id)->not->toBe(99);
    $this->getJson('/api/admin/business-payouts/'.$this->payout->id)->assertOk()->assertJsonPath('data.can_use_wise',true);
    expect($this->ledger->balances($this->wallet)['awaiting_payout_minor'])->toBe(10000);
});

it('checks the full provider debit without reserving a quote or counting the fee twice', function () {
    $this->cash = 10000;
    $q = providerQuote();
    $url = '/api/admin/business-payouts/'.$this->payout->id;
    $this->getJson($url)->assertOk()->assertJsonPath('data.can_pay', true)
        ->assertJsonPath('data.payout_review.remaining_minor', 0)
        ->assertJsonPath('data.payout_review.debit_minor', 10000);
    $this->cash--;
    $this->getJson($url)->assertOk()->assertJsonPath('data.can_pay', false)
        ->assertJsonPath('data.payout_review.remaining_minor', -1);
    providerSubmit($q)->assertConflict();
    expect(ProviderWiseTransfer::sole()->submitted_at)->toBeNull();
    $this->cash++;
    providerSubmit($q)->assertOk();
    $this->getJson($url)->assertOk()->assertJsonPath('data.payout_review', null);
    $this->getJson('/api/admin/bookboll-balance?check_bank=1')->assertOk()
        ->assertJsonPath('data.payout_review.provider_held_minor', 10000)
        ->assertJsonPath('data.payout_review.remaining_minor', 0);
    $this->actingAs($this->owner)->getJson($url.'/wise')->assertJsonMissingPath('data.payout_review');
});

it('submits once and records one payout only after Wise reports sent', function () {
    $q=providerQuote(); providerSubmit($q)->assertOk(); providerSubmit($q)->assertOk();
    // Recheck the recipient before funding. A repeat click must never create or fund twice.
    Http::assertSentCount(9);
    $sent=collect(Http::recorded())->map(fn ($pair) => $pair[0]);
    expect($sent->filter(fn ($r)=>$r->method()==='POST' && str_ends_with($r->url(),'/transfers'))->count())->toBe(1)
        ->and($sent->filter(fn ($r)=>str_ends_with($r->url(),'/payments'))->count())->toBe(1)
        ->and($sent->filter(fn ($r)=>str_ends_with($r->url(),'/accounts/3'))->count())->toBe(3);
    expect($this->payout->fresh()->status)->toBe('pending');
    providerRefresh()->assertOk()->assertJsonPath('data.wise.status','processing');
    $this->wiseState='outgoing_payment_sent'; providerRefresh()->assertOk(); providerRefresh()->assertOk();
    expect($this->payout->fresh()->status)->toBe('paid')->and($this->wallet->entries()->where('type','payout')->count())->toBe(1)
        ->and($this->ledger->balances($this->wallet)['balance_minor'])->toBe(0)->and($this->ledger->balances($this->wallet)['awaiting_payout_minor'])->toBe(0);
    expect($this->wallet->entries()->where('type','payout')->sole()->metadata['wise_fee_minor'])->toBe(200);
    $this->get('/api/admin/business-payouts/'.$this->payout->id.'/receipt')->assertOk()->assertHeader('Content-Type','application/pdf');
});

it('does not fund again or release an ambiguous funded payout', function () {
    $q=providerQuote(); $this->fundFails=true;
    providerSubmit($q)->assertStatus(502);
    expect(ProviderWiseTransfer::sole()->status)->toBe('needs_review');
    providerSubmit($q)->assertOk();
    Http::assertSent(fn($r)=>str_ends_with($r->url(),'/payments'));
    expect(collect(Http::recorded())->filter(fn($pair)=>str_ends_with($pair[0]->url(),'/payments'))->count())->toBe(1);
    expect($this->ledger->balances($this->wallet)['awaiting_payout_minor'])->toBe(10000);
    $this->postJson('/api/admin/business-payouts/'.$this->payout->id.'/cancel',['notes'=>'Cancel this test'])->assertConflict();
    $review=$this->getJson('/api/admin/business-payouts/'.$this->payout->id)->json('data');
    $this->postJson('/api/admin/business-payouts/'.$this->payout->id.'/paid',['confirmed'=>true,'fingerprint'=>$review['fingerprint']])->assertConflict();
});

it('shows funding required without releasing funds and clears it only when Wise advances', function () {
    $q=providerQuote(); $this->fundFails=true; providerSubmit($q)->assertStatus(502);
    $this->wiseState='incoming_payment_waiting';
    providerRefresh()->assertOk()->assertJsonPath('data.wise.status','awaiting_funding');
    expect(ProviderWiseTransfer::sole()->last_error)->toContain('complete its funding');
    expect($this->ledger->balances($this->wallet)['awaiting_payout_minor'])->toBe(10000);
    $this->wiseState='processing';
    providerRefresh()->assertOk()->assertJsonPath('data.wise.status','processing')->assertJsonPath('data.wise.last_error',null);
    $this->wiseState='outgoing_payment_sent'; providerRefresh()->assertOk();
    $this->wiseState='incoming_payment_waiting'; providerRefresh()->assertOk()->assertJsonPath('data.wise.status','sent');
    expect($this->wallet->entries()->where('type','payout')->count())->toBe(1);
});

it('tracks an unfunded provisional Wise price but blocks different amounts after funding', function () {
    $q=providerQuote(); providerSubmit($q)->assertOk();
    $this->wiseState='incoming_payment_waiting'; $this->reportedTarget=97;
    providerRefresh()->assertOk()->assertJsonPath('data.wise.status','awaiting_funding')->assertJsonPath('data.wise.target_minor',9800);
    $this->wiseState='outgoing_payment_sent'; providerRefresh()->assertConflict()->assertSee('recipient amount');
    expect($this->payout->fresh()->status)->toBe('pending')->and($this->wallet->entries()->where('type','payout')->count())->toBe(0);
    $this->reportedTarget=98; providerRefresh()->assertOk()->assertJsonPath('data.wise.status','sent');
});

it('recovers a create timeout with the same UUID and never replaces the submitted quote', function () {
    $q=providerQuote(); $this->createFails=true; providerSubmit($q)->assertStatus(502);
    $key=ProviderWiseTransfer::sole()->request_key;
    $this->postJson('/api/admin/business-payouts/'.$this->payout->id.'/wise/quote')->assertConflict();
    $this->createFails=false; providerSubmit($q)->assertOk();
    foreach(Http::recorded() as [$r,$response]) if(str_ends_with($r->url(),'/transfers')) expect($r['customerTransactionId'])->toBe($key);
    expect(ProviderWiseTransfer::count())->toBe(1);
});

it('keeps failures and returns reserved until actual return evidence is reconciled', function ($state) {
    $q=providerQuote(); providerSubmit($q)->assertOk(); $this->wiseState=$state;
    providerRefresh()->assertOk()->assertJsonPath('data.wise.status','return_pending');
    expect($this->payout->fresh()->status)->toBe('pending')->and($this->ledger->balances($this->wallet)['awaiting_payout_minor'])->toBe(10000)
        ->and($this->wallet->entries()->where('type','payout')->count())->toBe(0);
})->with(['cancelled','funds_refunded','bounced_back']);

it('does not undo sent money on stale statuses or guess that a bank return refunded all fees', function () {
    $q=providerQuote(); providerSubmit($q)->assertOk(); $this->wiseState='outgoing_payment_sent'; providerRefresh()->assertOk();
    $this->wiseState='processing'; providerRefresh()->assertOk()->assertJsonPath('data.wise.status','sent');
    $this->wiseState='funds_refunded'; providerRefresh()->assertOk()->assertJsonPath('data.wise.status','return_pending');
    expect($this->ledger->balances($this->wallet)['balance_minor'])->toBe(0)->and($this->payout->fresh()->status)->toBe('paid');
});

it('records actual sent funds even when a refund after submission creates a negative wallet', function () {
    $q=providerQuote(); providerSubmit($q)->assertOk();
    $this->ledger->entry($this->wallet,'later-refund','refund',-3000,now());
    $this->wiseState='outgoing_payment_sent'; providerRefresh()->assertOk();
    expect($this->ledger->balances($this->wallet)['available_minor'])->toBe(-3000);
});

it('rejects a reviewed provider payout when customer credit now needs the same cash',function(){
    $q=providerQuote();
    $this->cash=10000;
    $payment=\App\Models\Payment::withoutEvents(fn()=>\App\Models\Payment::forceCreate([
        'payment_id'=>'qa-host-credit','user_id'=>$this->owner->id,'type'=>'full','method'=>'online',
        'source_type'=>'event_join','status'=>'paid','amount'=>1,'currency'=>'AUD','paid_at'=>now()]));
    \App\Models\CustomerBookingCredit::create(['user_id'=>$this->owner->id,'payment_id'=>$payment->id,
        'source_type'=>'event_earnings','game_id'=>0,'request_id'=>0,'currency'=>'AUD','amount_minor'=>100,'available_at'=>now()->addDay()]);
    expect(BookbollTreasury::poolReservations())->toBe(100);
    providerSubmit($q)->assertConflict();
    expect(ProviderWiseTransfer::sole()->submitted_at)->toBeNull();
});

it('blocks approval after a refund reduces the available balance', function () {
    $q=providerQuote(); $this->ledger->entry($this->wallet,'refund','refund',-1000,now()); providerSubmit($q)->assertConflict();
    expect(ProviderWiseTransfer::sole()->submitted_at)->toBeNull();
});

it('requires a current confirmed unaltered quote', function ($case) {
    $q=providerQuote();
    if($case==='expiry') $this->travel(31)->minutes();
    if($case==='bank') $this->recipientChanged=true;
    if($case==='profile') config(['bookboll_balance.sandbox_profile_id'=>2]);
    if($case==='amount') $this->payout->update(['amount_minor'=>9000]);
    if($case==='fingerprint') $q['fingerprint']=str_repeat('0',64);
    if($case==='cash') $this->cash=9999;
    providerSubmit($q)->assertConflict();
    expect(ProviderWiseTransfer::sole()->submitted_at)->toBeNull();
})->with(['expiry','bank','profile','amount','fingerprint','cash']);

it('keeps the request bank snapshot when the owner changes the current bank', function () {
    $this->wallet->update(['bank_details'=>array_replace($this->bank,['account'=>'99999999'])]);
    $q=providerQuote(); providerSubmit($q)->assertOk();
    expect(ProviderWiseTransfer::sole()->bank_snapshot['account'])->toBe('12345678');
});

it('denies sandbox writes outside preview, for real requests and unsupported corridors', function ($case) {
    if($case==='preview') config(['preview.workspace'=>false]);
    if($case==='request') $this->payout->update(['sandbox_only'=>false]);
    if($case==='currency') $this->wallet->update(['currency'=>'USD']);
    if($case==='bank') $this->payout->update(['bank_snapshot'=>array_replace($this->bank,['country'=>'US'])]);
    $this->postJson('/api/admin/business-payouts/'.$this->payout->id.'/wise/quote')->assertStatus(423);
    Http::assertNothingSent();
})->with(['preview','request','currency','bank']);

it('restricts transfer approval to superadmin and reads to the correct provider', function ($role) {
    $u=$role==='provider_admin'?$this->owner:User::factory()->create(['status'=>'active']); $u->assignRole($role); $this->actingAs($u);
    foreach(['quote','submit','refresh'] as $action) $this->postJson('/api/admin/business-payouts/'.$this->payout->id.'/wise/'.$action)->assertForbidden();
    Http::assertNothingSent();
})->with(['provider_admin','platform_staff','customer']);

it('protects receipts and details from another business and masks bank records', function () {
    $q=providerQuote(); providerSubmit($q)->assertOk(); $this->wiseState='outgoing_payment_sent'; providerRefresh()->assertOk();
    $this->actingAs($this->owner);
    $r=$this->getJson('/api/admin/business-wallets/'.$this->wallet->id.'/entries')->assertOk();
    expect($r->getContent())->not->toContain('12345678','sandbox-test','quoteUuid');
    $this->get('/api/admin/business-payouts/'.$this->payout->id.'/receipt')->assertOk();
    $other=User::factory()->create(['status'=>'active']); $other->assignRole('provider_admin'); $this->actingAs($other);
    $this->getJson('/api/admin/business-payouts/'.$this->payout->id.'/wise')->assertForbidden();
    $this->getJson('/api/admin/business-payouts/'.$this->payout->id.'/receipt')->assertForbidden();
});

it('reconciles shared sandbox cash without changing recorded Bookboll earnings', function () {
    $treasury=app(BookbollTreasury::class); $pool=$treasury->account('wise_sandbox');
    $pool->entries()->create(['event_key'=>'qa-opening','type'=>'opening','amount_minor'=>50000,'description'=>'Test cash']);
    $recorded=$treasury->account('recorded');
    $q=providerQuote(); providerSubmit($q)->assertOk();
    expect($treasury->balances($pool)['available_minor'])->toBe(40000)->and($treasury->balances($recorded)['cash_minor'])->toBe(0);
    $this->wiseState='outgoing_payment_sent'; providerRefresh()->assertOk();
    expect($treasury->balances($pool)['cash_minor'])->toBe(40000)->and($treasury->balances($pool)['reserved_minor'])->toBe(0)
        ->and(BookbollTreasuryEntry::count())->toBe(2)->and($recorded->entries()->count())->toBe(0);
});

it('allows only correctly scoped AUD recipient creation through the sandbox network guard', function () {
    $body=['profile'=>1,'currency'=>'AUD','type'=>'australian','ownedByCustomer'=>false];
    $check=fn($b)=>\App\Support\WorkspaceIntegrations::allowsWiseSandboxRequest(new \GuzzleHttp\Psr7\Request('POST','https://api.wise-sandbox.com/2026Q4/accounts',['Authorization'=>'Bearer sandbox-test'],json_encode($b)));
    expect($check($body))->toBeTrue()->and($check($body+['irrelevant'=>true]))->toBeTrue();
    foreach(['profile'=>2,'currency'=>'USD','type'=>'iban','ownedByCustomer'=>true] as $key=>$value) expect($check(array_replace($body,[$key=>$value])))->toBeFalse();
});

it('rejects unbalanced fees and wrong transfer evidence without touching the wallet', function () {
    $this->badQuote=true; $this->postJson('/api/admin/business-payouts/'.$this->payout->id.'/wise/quote')->assertConflict();
    expect(ProviderWiseTransfer::count())->toBe(0);
    $this->badQuote=false; $q=providerQuote(); providerSubmit($q)->assertOk(); $this->wiseState='outgoing_payment_sent'; $this->wrongEvidence=true;
    providerRefresh()->assertConflict()->assertSee('(recipient)');
    expect($this->payout->fresh()->status)->toBe('pending')->and($this->ledger->balances($this->wallet)['balance_minor'])->toBe(10000);
});

it('requires explicit confirmation and allows an expired quote to be replaced before submission', function () {
    $q=providerQuote();
    $this->postJson('/api/admin/business-payouts/'.$this->payout->id.'/wise/submit',['fingerprint'=>$q['fingerprint']])->assertUnprocessable();
    $this->travel(31)->minutes(); $next=providerQuote(); expect($next['fingerprint'])->not->toBe($q['fingerprint']);
    providerSubmit($q)->assertConflict(); providerSubmit($next)->assertOk();
});

it('can cancel an unsubmitted quote but never submit it afterwards', function () {
    $q=providerQuote();
    $this->postJson('/api/admin/business-payouts/'.$this->payout->id.'/cancel',['notes'=>'Changed bank details'])->assertOk();
    providerSubmit($q)->assertConflict();
    expect($this->ledger->balances($this->wallet)['available_minor'])->toBe(10000);
});

it('keeps another provider ledger unchanged while one is paid', function () {
    $other=User::factory()->create(['status'=>'active']);
    $b=Business::create(['name'=>'Other QA','username'=>'qa-other','owner_id'=>$other->id,'status'=>'active']);
    $w=$this->ledger->wallet($b->id,'AUD'); $this->ledger->entry($w,'other-funds','opening',8000,now()->subMonth());
    $before=$this->ledger->balances($w);
    $q=providerQuote(); providerSubmit($q)->assertOk(); $this->wiseState='outgoing_payment_sent'; providerRefresh()->assertOk();
    expect($this->ledger->balances($w))->toBe($before)->and($w->entries()->count())->toBe(1);
});

it('does not allow support sessions to submit provider transfers', function () {
    $r=\Illuminate\Http\Request::create('/api/admin/business-payouts/'.$this->payout->id.'/wise/quote','POST');
    $r->setUserResolver(fn()=>$this->admin); $r->attributes->set('business_support_session',new \App\Models\BusinessSupportSession);
    app()->instance('request',$r);
    expect(fn()=>app(\App\Http\Controllers\Admin\BusinessWalletController::class)->wiseAction($r,$this->payout->id,'quote',$this->service))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    Http::assertNothingSent();
});

it('creates distinct idempotent QA provider fixtures without external calls', function () {
    \Illuminate\Support\Facades\Storage::fake('local');
    // RefreshDatabase already connected to the isolated test database; only exercise the command's configuration guard.
    config(['preview.enabled'=>true,'preview.admin_password'=>str_repeat('qa-',15),'database.connections.mysql.database'=>'bookboll_preview']);
    $this->artisan('preview:seed-provider-wise-qa')->assertSuccessful();
    $fixtures=Business::where('username','like','qa-wise-provider-%')->get(); expect($fixtures)->toHaveCount(2);
    $balances=[];
    foreach($fixtures as $b) {
        $w=$this->ledger->wallet($b->id,'AUD'); $p=$w->payouts()->sole();
        expect($p->sandbox_only)->toBeTrue()->and($w->entries()->count())->toBe(2)->and($b->wallet_bank_profile['bank']['holder'])->toContain('QA Wise Provider');
        $balances[]=$p->amount_minor;
    }
    sort($balances); expect($balances)->toBe([6000,10000]);
    $this->artisan('preview:seed-provider-wise-qa')->assertSuccessful();
    expect(Business::where('username','like','qa-wise-provider-%')->count())->toBe(2);
    Http::assertNothingSent();
});
