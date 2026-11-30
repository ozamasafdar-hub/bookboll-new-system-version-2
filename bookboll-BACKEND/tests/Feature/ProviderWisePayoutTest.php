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
    Http::preventStrayRequests();
    Http::fake(function ($r) {
        $path=parse_url($r->url(),PHP_URL_PATH);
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

function providerQuote() { return test()->postJson('/api/admin/business-payouts/'.test()->payout->id.'/wise/quote')->assertOk()->json('data.wise'); }
function providerSubmit($q) { return test()->postJson('/api/admin/business-payouts/'.test()->payout->id.'/wise/submit',['confirmed'=>true,'fingerprint'=>$q['fingerprint']]); }
function providerRefresh() { return test()->postJson('/api/admin/business-payouts/'.test()->payout->id.'/wise/refresh'); }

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

it('submits once and records one payout only after Wise reports sent', function () {
    $q=providerQuote(); providerSubmit($q)->assertOk(); providerSubmit($q)->assertOk();
    Http::assertSentCount(7); // recipient create/read, quote, recipient check, cash, create, fund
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
    $this->wiseState='outgoing_payment_sent'; providerRefresh()->assertConflict();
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
    providerRefresh()->assertOk()->assertJsonPath('data.wise.status','needs_review');
    expect($this->payout->fresh()->status)->toBe('pending')->and($this->ledger->balances($this->wallet)['awaiting_payout_minor'])->toBe(10000)
        ->and($this->wallet->entries()->where('type','payout')->count())->toBe(0);
})->with(['cancelled','funds_refunded','bounced_back']);

it('does not undo sent money on stale statuses or guess that a bank return refunded all fees', function () {
    $q=providerQuote(); providerSubmit($q)->assertOk(); $this->wiseState='outgoing_payment_sent'; providerRefresh()->assertOk();
    $this->wiseState='processing'; providerRefresh()->assertOk()->assertJsonPath('data.wise.status','sent');
    $this->wiseState='funds_refunded'; providerRefresh()->assertOk()->assertJsonPath('data.wise.status','needs_review');
    expect($this->ledger->balances($this->wallet)['balance_minor'])->toBe(0)->and($this->payout->fresh()->status)->toBe('paid');
});

it('records actual sent funds even when a refund after submission creates a negative wallet', function () {
    $q=providerQuote(); providerSubmit($q)->assertOk();
    $this->ledger->entry($this->wallet,'later-refund','refund',-3000,now());
    $this->wiseState='outgoing_payment_sent'; providerRefresh()->assertOk();
    expect($this->ledger->balances($this->wallet)['available_minor'])->toBe(-3000);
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
    providerRefresh()->assertConflict();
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
