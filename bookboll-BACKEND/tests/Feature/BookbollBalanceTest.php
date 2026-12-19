<?php

use App\Models\{BookbollTreasuryAccount, BookbollTreasuryEntry, BookbollTreasuryTransfer, BusinessSupportSession, BusinessWalletEntry, Payment, PaymentRefund, User};
use App\Services\{BookbollEarnings, BookbollTreasury, StripeProcessingFees, WiseTreasuryGateway};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);
beforeEach(function () {
    config(['preview.workspace'=>true,'preview.enabled'=>false,'bookboll_balance.sandbox_token'=>null]);
    foreach (['super_admin','provider_admin','platform_staff','customer'] as $role) Role::findOrCreate($role,'web');
    $this->actor=User::factory()->create(['status'=>'active']);
    $this->actor->assignRole('super_admin');
    $this->actingAs($this->actor);
    $this->treasury=app(BookbollTreasury::class);
    Http::preventStrayRequests();
    Http::fake([]);
});

it('shows a ledger-only check until a verified bank balance is available', function () {
    $this->getJson('/api/admin/bookboll-balance')->assertOk()
        ->assertJsonPath('data.payout_review.bank_minor', null)
        ->assertJsonPath('data.payout_review.max_debit_minor', null);
    Http::assertNothingSent();
    $checks = app(\App\Services\PayoutReconciliation::class);
    $balances = ['customer_credit_pool'=>['protected_minor'=>4000]];
    expect($checks->requireCoverage(5000, 1000, 409, $balances)['remaining_minor'])->toBe(0)
        ->and(fn() => $checks->requireCoverage(5000, 1001, 409, $balances))->toThrow(HttpException::class);
});

function treasuryPayment(array $cost = [], array $context = [], array $attributes = []): Payment {
    return Payment::withoutEvents(fn()=>Payment::forceCreate($attributes + ['user_id'=>test()->actor->id,'payment_id'=>'QA-TREASURY-'.uniqid(),
        'charge_id'=>'ch_'.uniqid(),'type'=>'full','method'=>'online','status'=>'paid','amount'=>100,'currency'=>'QAR','date'=>now(),'paid_at'=>now(),
        'financial_context'=>$context + ['operator'=>'provider','channel'=>'marketplace','processing_fee_policy'=>StripeProcessingFees::POLICY],
        'processing_cost'=>$cost + ['status'=>'confirmed','settlement_currency'=>'AUD','settlement_payment_minor'=>4125,'settlement_bookboll_fee_minor'=>413,
            'settlement_fee_minor'=>257,'payer'=>'provider','exchange_rate'=>0.4125,'balance_transaction_id'=>'txn_qa'] ]));
}
function treasuryTransfer(int $amount=10000): BookbollTreasuryTransfer {
    $s=app(BookbollTreasury::class);
    return $s->quote($s->startSimulation(),$amount,test()->actor->id,'QA test — no real money');
}
function submitTreasury($t) { $s=app(BookbollTreasury::class); return $s->submit($t,$s->fingerprint($t)); }

it('keeps the approved quote expiry fixed when transfer notes change', function () {
    $transfer=treasuryTransfer();
    $expires=$transfer->fresh()->expires_at;
    $transfer->update(['notes'=>'Additional review note']);
    expect($transfer->fresh()->expires_at->equalTo($expires))->toBeTrue();
});

it('separates sandbox verification status from SCA access without exposing identity or approval tokens', function () {
    config(['bookboll_balance.sandbox_token'=>'sandbox-secret','bookboll_balance.sandbox_profile_id'=>1]);
    Http::fake([
        '*/profiles/1'=>Http::response(['id'=>1,'type'=>'BUSINESS','currentState'=>'VISIBLE','email'=>'private@example.test','address'=>['countryIso2Code'=>'GB','addressFirstLine'=>'Private street']]),
        '*/profiles/1/kyc-reviews'=>Http::response([],403,['x-2fa-approval-result'=>'REJECTED','x-2fa-approval'=>'private-approval-token']),
    ]);
    $r=$this->getJson('/api/admin/bookboll-balance/sandbox-account-status')->assertOk()->assertJsonPath('data.country','GB')->assertJsonPath('data.real_transfers_enabled',false);
    expect($r->json('data.review_access_error'))->toContain('additional authorization');
    foreach(['private@example.test','Private street','private-approval-token','sandbox-secret'] as $secret) expect($r->getContent())->not->toContain($secret);
    config(['preview.workspace'=>false]); $this->getJson('/api/admin/bookboll-balance/sandbox-account-status')->assertStatus(423);
});

it('allows only the configured Wise sandbox write paths through the workspace outbound guard', function () {
    config(['bookboll_balance.sandbox_token'=>'sandbox-secret','bookboll_balance.sandbox_profile_id'=>1]);
    $check=fn($url,$method='POST',$auth='Bearer sandbox-secret')=>\App\Support\WorkspaceIntegrations::allowsWiseSandboxRequest(new \GuzzleHttp\Psr7\Request($method,$url,['Authorization'=>$auth]));
    foreach (['transfers','profiles/1/quotes','profiles/1/transfers/765/payments','simulation/profiles/1/verifications'] as $path) expect($check('https://api.wise-sandbox.com/2026Q4/'.$path))->toBeTrue();
    foreach (['https://api.wise.com/2026Q4/transfers','http://api.wise-sandbox.com/2026Q4/transfers','https://api.wise-sandbox.com.evil.test/2026Q4/transfers',
        'https://api.wise-sandbox.com:444/2026Q4/transfers','https://api.wise-sandbox.com/2026Q4/profiles/2/quotes',
        'https://api.wise-sandbox.com/2026Q4/accounts','https://api.wise-sandbox.com/2026Q4/simulation/profiles/2/verifications','https://api.wise-sandbox.com/2026Q4/simulation/verify-profile',
        'https://api.wise-sandbox.com/2026Q4/transfers?redirect=anything'] as $url) expect($check($url))->toBeFalse();
    expect($check('https://api.wise-sandbox.com/2026Q4/transfers','DELETE'))->toBeFalse()
        ->and($check('https://api.wise-sandbox.com/2026Q4/transfers','POST','Bearer different'))->toBeFalse();
    config(['bookboll_balance.sandbox_token'=>null]);expect($check('https://api.wise-sandbox.com/2026Q4/transfers'))->toBeFalse();
});

it('discovers only masked external AUD sandbox recipients before configuration is complete', function () {
    config(['bookboll_balance.sandbox_token'=>'sandbox-secret','bookboll_balance.sandbox_profile_id'=>1,'bookboll_balance.sandbox_recipient_id'=>null]);
    $bank=['id'=>3,'profileId'=>1,'currency'=>'AUD','active'=>true,'isInternal'=>false,'name'=>['fullName'=>'QA Business'],'details'=>['accountNumber'=>'12345678'],'email'=>'private@example.test'];
    Http::fake(['https://api.wise-sandbox.com/2026Q4/accounts?*'=>Http::response(['content'=>[$bank,array_replace($bank,['profileId'=>2]),array_replace($bank,['isInternal'=>true])],'seekPositionForNext'=>4])]);
    $response=$this->getJson('/api/admin/bookboll-balance/sandbox-recipients?seek=2')->assertOk()
        ->assertJsonCount(1,'data.recipients')->assertJsonPath('data.recipients.0.linked',false)->assertJsonPath('data.recipients.0.last4','5678')->assertJsonPath('data.next',4);
    foreach (['sandbox-secret','12345678','private@example.test'] as $secret) expect($response->getContent())->not->toContain($secret);
    Http::assertSent(fn($r)=>$r->method()==='GET' && str_contains($r->url(),'profileId=1') && str_contains($r->url(),'seekPosition=2'));
    expect(BookbollTreasuryTransfer::count())->toBe(0);
});

it('links an existing company AUD recipient only after a masked review and a fresh identity check', function ($scenario) {
    config(['bookboll_balance.sandbox_token'=>'test','bookboll_balance.sandbox_profile_id'=>1,'bookboll_balance.sandbox_balance_id'=>2]);
    $recipient=['id'=>45,'profileId'=>1,'currency'=>'AUD','country'=>'AU','active'=>true,'isInternal'=>false,
        'name'=>['fullName'=>'QA Company'],'details'=>['bsbCode'=>'062000','accountNumber'=>'12345678','bankName'=>'QA bank']];
    $next=match($scenario){
        'inactive'=>['active'=>false], 'profile'=>['profileId'=>8], 'internal'=>['isInternal'=>true],
        'same tail'=>['details'=>['accountNumber'=>'99995678']], 'routing'=>['details'=>['bsbCode'=>'062001']],
        'holder'=>['name'=>['fullName'=>'Changed']], default=>[],
    };
    Http::fake(['*/accounts/45'=>Http::sequence()->push($recipient)->push(array_replace_recursive($recipient,$next))->push($recipient)]);
    $url='/api/admin/bookboll-balance';
    $review=$this->getJson("$url/sandbox-recipients?recipient_id=45")->assertOk()->assertJsonPath('data.last4','5678');
    expect($review->getContent())->not->toContain('12345678')->not->toContain('062000');
    $body=['recipient_id'=>45,'review'=>$review->json('data.review')];
    $this->postJson("$url/payout-banks",$body)->assertUnprocessable();
    $body['confirmed']=true;
    if(in_array($scenario,['valid','existing'])){
        if ($scenario==='existing') {
            $existing=$this->postJson("$url/payout-banks",['holder'=>'QA Company','routing'=>'062000','account'=>'12345678','bank_name'=>'QA bank'])->assertOk();
        }
        $saved=$this->postJson("$url/payout-banks",$body)->assertOk()->assertJsonPath('data.banks.0.linked',true);
        if (isset($existing)) $saved->assertJsonPath('data.default_id',$existing->json('data.default_id'));
        expect($saved->getContent())->not->toContain('12345678')->not->toContain('062000');
        $this->postJson("$url/payout-banks",$body)->assertUnprocessable();
        $this->getJson("$url/payout-banks")->assertJsonCount(1,'data.banks');
    } else {
        $this->postJson("$url/payout-banks",$body)->assertConflict();
        $this->getJson("$url/payout-banks")->assertJsonCount(0,'data.banks');
    }
    Http::assertNotSent(fn ($r)=>$r->method()==='POST');
    expect(BookbollTreasuryTransfer::count())->toBe(0);
})->with(['valid','existing','inactive','profile','internal','same tail','routing','holder']);

it('disables sandbox recipient discovery outside preview and rejects invalid pagination', function () {
    $this->getJson('/api/admin/bookboll-balance/sandbox-recipients?seek=-1')->assertUnprocessable();
    config(['preview.workspace'=>false]);
    $this->getJson('/api/admin/bookboll-balance/sandbox-recipients')->assertStatus(423);
    Http::assertNothingSent();
});

it('restricts all company balance operations to superadmins regardless of permission overrides', function ($role) {
    $u=User::factory()->create(['status'=>'active']); $u->assignRole($role);
    $t=treasuryTransfer();
    $this->actingAs($u);
    foreach (['','/payout-banks','/sandbox-recipients','/earnings','/activity','/transfers','/transfers/'.$t->id,'/transfers/'.$t->id.'/receipt','/transfers/'.$t->id.'/wise-evidence','/transfers/'.$t->id.'/wise-reviews'] as $path) $this->getJson('/api/admin/bookboll-balance'.$path)->assertForbidden();
    foreach (['/payout-banks','/simulation','/sandbox','/quotes','/send-live','/transfers/'.$t->id.'/submit','/transfers/'.$t->id.'/simulate','/transfers/'.$t->id.'/refresh','/transfers/'.$t->id.'/wise-test'] as $path) $this->postJson('/api/admin/bookboll-balance'.$path,[])->assertForbidden();
    $this->putJson('/api/admin/bookboll-balance/payout-banks/'.\Illuminate\Support\Str::uuid().'/default')->assertForbidden();
})->with(['provider_admin','platform_staff','customer']);

it('blocks support sessions even when the actor is a superadmin', function () {
    $r=Request::create('/api/admin/bookboll-balance'); $r->setUserResolver(fn()=>$this->actor);
    $r->attributes->set('business_support_session',new BusinessSupportSession);
    app()->instance('request',$r);
    expect(fn()=>app(\App\Http\Controllers\Admin\BookbollBalanceController::class)->index($r,$this->treasury,app(BookbollEarnings::class)))->toThrow(HttpException::class);
});

it('cannot send real funds even with extra enabling parameters and configured credentials', function () {
    config(['bookboll_balance.live_enabled'=>true,'bookboll_balance.sandbox_token'=>'test','bookboll_balance.sandbox_profile_id'=>1,'bookboll_balance.sandbox_balance_id'=>2,'bookboll_balance.sandbox_recipient_id'=>3]);
    $this->postJson('/api/admin/bookboll-balance/send-live',['enabled'=>true,'mode'=>'live','amount_minor'=>10000])->assertStatus(423);
    $this->postJson('/api/admin/bookboll-balance/quotes',['mode'=>'recorded','amount_minor'=>10000])->assertStatus(423);
    $this->postJson('/api/admin/bookboll-balance/quotes',['mode'=>'live','amount_minor'=>10000])->assertUnprocessable();
    $this->getJson('/api/admin/bookboll-balance')->assertOk()->assertJsonPath('data.real_transfers_enabled',false)->assertJsonPath('data.balances.available_minor',0);
    expect(BookbollTreasuryTransfer::count())->toBe(0); Http::assertNothingSent();
});

it('separates simulated cash from recorded earnings and provider ledgers', function () {
    $before=BusinessWalletEntry::count(); treasuryPayment();
    $this->postJson('/api/admin/bookboll-balance/simulation')->assertOk();
    $this->postJson('/api/admin/bookboll-balance/simulation')->assertOk();
    $this->getJson('/api/admin/bookboll-balance?mode=simulation')->assertOk()->assertJsonPath('data.balances.available_minor',100000)->assertJsonPath('data.balances.awaiting_minor',0);
    $this->getJson('/api/admin/bookboll-balance')->assertOk()->assertJsonPath('data.balances.available_minor',0)->assertJsonPath('data.balances.awaiting_minor',413);
    expect(BookbollTreasuryEntry::count())->toBe(1)->and(BusinessWalletEntry::count())->toBe($before); Http::assertNothingSent();
});

it('rejects overspending, expired quotes, altered reviews and changed banks', function () {
    $this->postJson('/api/admin/bookboll-balance/simulation')->assertOk();
    $this->postJson('/api/admin/bookboll-balance/quotes',['mode'=>'simulation','amount_minor'=>99900])->assertUnprocessable();
    $t=treasuryTransfer();
    $this->postJson('/api/admin/bookboll-balance/transfers/'.$t->id.'/submit',['confirmed'=>true,'fingerprint'=>str_repeat('a',64)])->assertConflict();
    $t->account->update(['bank'=>['holder'=>'Changed bank']]);
    $this->postJson('/api/admin/bookboll-balance/transfers/'.$t->id.'/submit',['confirmed'=>true,'fingerprint'=>$this->treasury->fingerprint($t)])->assertConflict();
    $t->account->update(['bank'=>$t->bank_snapshot]);
    $this->travel(11)->minutes();
    $this->postJson('/api/admin/bookboll-balance/transfers/'.$t->id.'/submit',['confirmed'=>true,'fingerprint'=>$this->treasury->fingerprint($t)])->assertConflict();
});

it('reserves the full debit once and rechecks funds for competing confirmations', function () {
    $a=treasuryTransfer(70000); $b=treasuryTransfer(70000);
    $t=submitTreasury($a); submitTreasury($a);
    expect($this->treasury->balances($a->account)['available_minor'])->toBe(29800);
    expect(fn()=>submitTreasury($b))->toThrow(HttpException::class);
    $this->treasury->transition($t,'sent'); $this->treasury->transition($t,'sent');
    expect(BookbollTreasuryEntry::count())->toBe(3)->and($this->treasury->balances($a->account)['cash_minor'])->toBe(29800)
        ->and($this->treasury->balances($a->account)['reserved_minor'])->toBe(0);
});

it('returns a newly quoted transfer with its review state and requires confirmation before reserving', function () {
    $this->postJson('/api/admin/bookboll-balance/simulation')->assertOk();
    $data=$this->postJson('/api/admin/bookboll-balance/quotes',['mode'=>'simulation','amount_minor'=>10000])->assertOk()
        ->assertJsonPath('data.transfer.status','quoted')->assertJsonPath('data.transfer.debit_minor',10200)->json('data');
    $this->postJson('/api/admin/bookboll-balance/transfers/'.$data['transfer']['id'].'/submit',['fingerprint'=>$data['fingerprint'],'confirmed'=>false])->assertUnprocessable();
    $this->postJson('/api/admin/bookboll-balance/transfers/'.$data['transfer']['id'].'/submit',['fingerprint'=>$data['fingerprint'],'confirmed'=>true])->assertOk()->assertJsonPath('data.transfer.status','processing');
});

it('releases a failed transfer without losing fees or creating a false cash debit', function () {
    $t=submitTreasury(treasuryTransfer());
    $this->treasury->transition($t,'failed');
    expect($this->treasury->balances($t->account)['available_minor'])->toBe(100000)->and(BookbollTreasuryEntry::count())->toBe(1);
    expect(fn()=>$this->treasury->transition($t,'sent'))->toThrow(HttpException::class);
});

it('records actual returned funds once and preserves unreturned bank charges', function () {
    $t=submitTreasury(treasuryTransfer());
    $this->treasury->transition($t,'sent'); $t=$this->treasury->transition($t,'bounced_back');
    expect($this->treasury->balances($t->account)['cash_minor'])->toBe(89800)->and($this->treasury->balances($t->account)['reserved_minor'])->toBe(0);
    expect(fn()=>$this->treasury->transition($t,'refunded',10201))->toThrow(HttpException::class);
    $this->treasury->transition($t,'refunded',10000); $this->treasury->transition($t,'refunded',10000);
    expect($this->treasury->balances($t->account)['available_minor'])->toBe(99800)->and(BookbollTreasuryEntry::count())->toBe(4);
});

it('keeps running balances correct after filtering and links cash rows to transfer details', function () {
    $t=submitTreasury(treasuryTransfer());$this->treasury->transition($t,'sent');
    $this->getJson('/api/admin/bookboll-balance/activity?mode=simulation&search=fee')->assertOk()->assertJsonCount(1,'data.entries.data')
        ->assertJsonPath('data.entries.data.0.transfer_id',$t->id)->assertJsonPath('data.entries.data.0.balance_after_minor','89800');
    $this->getJson('/api/admin/bookboll-balance/transfers?mode=simulation&status=sent')->assertOk()->assertJsonCount(1,'data.entries.data');
    $this->getJson('/api/admin/bookboll-balance/activity?from=2026-12-02&to=2026-12-01')->assertUnprocessable();
});

it('offers only an explicitly labelled simulated PDF receipt after sent', function () {
    $t=submitTreasury(treasuryTransfer());
    $this->getJson('/api/admin/bookboll-balance/transfers/'.$t->id.'/receipt')->assertConflict();
    $t=$this->treasury->transition($t,'sent');
    $html=view('pdfs.bookboll-transfer',['transfer'=>$t,'bank'=>$t->bank_snapshot])->render();
    expect($html)->toContain('TEST ONLY')->toContain('not a Wise receipt')->toContain('100.00')->toContain('102.00');
    $r=$this->get('/api/admin/bookboll-balance/transfers/'.$t->id.'/receipt')->assertOk();
    expect($r->headers->get('Content-Disposition'))->toContain('SIMULATION')->and(substr($r->getContent(),0,5))->toBe('%PDF-');
});

it('uses actual AUD settlement amounts for full payments, deposits and Bookboll venues', function () {
    $full=treasuryPayment(['amount_minor'=>623], ['net_fee_minor'=>1000]);
    $deposit=treasuryPayment(['settlement_payment_minor'=>413,'settlement_bookboll_fee_minor'=>413,'settlement_fee_minor'=>82,'payer'=>'bookboll'],['channel'=>'site'],['type'=>'deposit','amount'=>10]);
    $owned=treasuryPayment(['payer'=>'bookboll'],['operator'=>'bookboll']);
    $earnings=app(BookbollEarnings::class);
    expect($earnings->row($full)['amount_minor'])->toBe(413)->and($earnings->row($full)['provider_share_minor'])->toBe(3455)
        ->and($earnings->row($deposit)['amount_minor'])->toBe(331)->and($earnings->row($deposit)['provider_share_minor'])->toBe(0)
        ->and($earnings->row($owned)['amount_minor'])->toBe(3868);
    $this->getJson('/api/admin/bookboll-balance/earnings?channel=site')->assertOk()->assertJsonCount(1,'data.entries.data')->assertJsonPath('data.entries.data.0.payment_id',$deposit->id);
    $this->getJson('/api/admin/bookboll-balance/earnings/'.$full->id)->assertOk()->assertJsonPath('data.entry.stripe_transaction','txn_qa')
        ->assertJsonPath('data.entry.currency','AUD')->assertJsonPath('data.entry.original_currency','QAR')
        ->assertJsonPath('data.entry.original_minor',10000)->assertJsonPath('data.entry.original_earnings_minor',1000)
        ->assertJsonPath('data.entry.original_processing_minor',623)->assertJsonPath('data.entry.original_provider_share_minor',8377);
    $this->getJson('/api/admin/bookboll-balance/earnings/'.$full->id.'/link')->assertOk()->assertJsonPath('data.available',true);
    $legacy=treasuryPayment([],['processing_fee_policy'=>null]);
    $this->getJson('/api/admin/bookboll-balance/earnings/'.$legacy->id.'/link')->assertOk()->assertJsonPath('data.available',false);
});

it('does not invent AUD from missing or foreign settlement evidence', function ($cost) {
    $p=treasuryPayment($cost);
    $row=app(BookbollEarnings::class)->row($p);
    expect($row['amount_minor'])->toBeNull()->and($row['state'])->toBe('Awaiting Stripe evidence');
    $this->getJson('/api/admin/bookboll-balance')->assertOk()->assertJsonPath('data.balances.available_minor',0)->assertJsonPath('data.balances.awaiting_minor',0);
})->with([[['status'=>'pending']],[['settlement_currency'=>'USD']]]);

it('reverses settled booking earnings once and leaves the original Stripe cost with its payer', function ($operator, $payer, $initiator, $adjustment, $expense, $net) {
    $payment = treasuryPayment([
        'settlement_payment_minor' => 5212, 'settlement_bookboll_fee_minor' => 1042,
        'settlement_fee_minor' => 316, 'payer' => $payer,
    ], ['operator' => $operator], ['amount' => 125]);
    $refund = PaymentRefund::create([
        'source_payment_id' => $payment->id, 'requested_by' => $this->actor->id, 'charge_id' => $payment->charge_id,
        'idempotency_key' => uniqid(), 'amount_minor' => 12500, 'currency' => 'QAR', 'status' => 'succeeded',
        'requested_for' => $initiator, 'policy_version' => 2, 'reason' => 'requested_by_customer',
        'payment_ids' => [$payment->id], 'before' => [],
    ]);
    $payment->forceFill(['payment_refund_id' => $refund->id, 'status' => 'refunded'])->saveQuietly();

    $this->getJson('/api/admin/bookboll-balance/earnings/'.$payment->id)->assertOk()
        ->assertJsonPath('data.entry.adjustment_minor', $adjustment)
        ->assertJsonPath('data.entry.bookboll_processing_minor', $expense)
        ->assertJsonPath('data.entry.amount_minor', $net);
    $this->getJson('/api/admin/bookboll-balance/earnings')->assertOk()
        ->assertJsonPath('data.entries.data.0.amount_minor', $net);
    $this->getJson('/api/admin/bookboll-balance')->assertOk()
        ->assertJsonPath('data.balances.awaiting_minor', 0)->assertJsonPath('data.balances.available_minor', 0);
})->with([
    ['bookboll', 'bookboll', 'customer', -5212, 316, -316],
    ['provider', 'provider', 'customer', -1042, 0, 0],
    ['provider', 'provider', 'provider', -1042, 0, 0],
]);

it('keeps refund liabilities and retained provider debts out of reconciliable cash', function ($by,$expected) {
    $p=treasuryPayment();
    $r=PaymentRefund::create(['source_payment_id'=>$p->id,'requested_by'=>$this->actor->id,'charge_id'=>$p->charge_id,'idempotency_key'=>uniqid(),'amount_minor'=>10000,'currency'=>'QAR','status'=>'succeeded','requested_for'=>$by,'reason'=>'requested_by_customer','payment_ids'=>[$p->id],'before'=>[]]);
    $p->forceFill(['payment_refund_id'=>$r->id])->saveQuietly();
    $row=app(BookbollEarnings::class)->row($p->fresh());
    expect($row['state'])->toBe('Refund / adjustment review')->and($row['amount_minor'])->toBe($expected);
    $this->getJson('/api/admin/bookboll-balance')->assertOk()->assertJsonPath('data.balances.awaiting_minor',0)->assertJsonPath('data.balances.review_count',1);
})->with([['bookboll',0],['provider',413]]);

function treasuryWiseFixtures(bool $failedFunding=false, bool $badQuote=false, array $overrides=[]): void {
    config(['bookboll_balance.sandbox_token'=>'QA-not-a-real-token','bookboll_balance.sandbox_profile_id'=>1,'bookboll_balance.sandbox_balance_id'=>2,'bookboll_balance.sandbox_recipient_id'=>3]);
    Http::fake($overrides + [
        '*/profiles/1/balances/2'=>Http::response(['id'=>2,'currency'=>'AUD','amount'=>['currency'=>'AUD','value'=>1000]]),
        '*/accounts/3'=>Http::response(['id'=>3,'profileId'=>1,'currency'=>'AUD','country'=>'AU','active'=>true,'isInternal'=>false,'name'=>['fullName'=>'QA Company'],'details'=>['accountNumber'=>'12345678'],'hash'=>'hash1']),
        '*/profiles/1/quotes'=>Http::response(['id'=>'quote-1','sourceCurrency'=>'AUD','targetCurrency'=>'AUD','rate'=>1,'payOut'=>'BANK_TRANSFER','expirationTime'=>now()->addMinutes(30)->utc()->toIso8601String(),'paymentOptions'=>$badQuote ? [] : [['payIn'=>'BALANCE','payOut'=>'BANK_TRANSFER','disabled'=>false,'sourceAmount'=>101.5,'targetAmount'=>100,'price'=>['total'=>['value'=>['amount'=>1.5,'currency'=>'AUD']]]]]]),
        '*/transfers'=>Http::response(['id'=>765,'targetAccount'=>3]),
        '*/profiles/1/transfers/765/payments'=>Http::response(['status'=>'COMPLETED'],$failedFunding ? 503 : 200),
        '*/transfers/765'=>Http::response(['id'=>765,'status'=>'outgoing_payment_sent','targetAccount'=>3,'sourceCurrency'=>'AUD','sourceValue'=>101.5,'targetCurrency'=>'AUD','targetValue'=>100]),
        '*/profiles/1/balance-statements/2/statement.json?*'=>Http::response([],403),
        '*/transfers/765/receipt.pdf'=>Http::response('%PDF-1.7 QA',200,['Content-Type'=>'application/pdf']),
    ]);
}

it('reconciles company returns from actual Wise balance credits without double crediting', function ($returned) {
    $movements=[['referenceNumber'=>'TRANSFER-765','type'=>'DEBIT','amount'=>['value'=>-101.5,'currency'=>'AUD']],
        ['referenceNumber'=>'TRANSFER-765','type'=>'CREDIT','amount'=>['value'=>$returned/100,'currency'=>'AUD']]];
    treasuryWiseFixtures(overrides:[
        '*/transfers/765'=>Http::response(['id'=>765,'status'=>'funds_refunded','targetAccount'=>3,'sourceCurrency'=>'AUD','sourceValue'=>101.5,'targetCurrency'=>'AUD','targetValue'=>100]),
        '*/profiles/1/balance-statements/2/statement.json?*'=>Http::response(['query'=>['currency'=>'AUD','accountId'=>2],'transactions'=>$movements]),
        'https://api.wise-sandbox.com/2026Q4/transfers/765/payments'=>Http::response([['method'=>'BALANCE','currency'=>'AUD','amount'=>101.5]]),
    ]);
    $a=$this->treasury->startSandbox(); $t=submitTreasury($this->treasury->quote($a,10000,$this->actor->id,null));
    $t=$this->treasury->refresh($t); $this->treasury->refresh($t);
    expect($t->status)->toBe('refunded')->and($t->returned_minor)->toBe($returned)
        ->and($this->treasury->balances($a)['cash_minor'])->toBe(89850+$returned)
        ->and($this->treasury->balances($a)['reserved_minor'])->toBe(0)
        ->and($a->entries()->where('type','transfer_return')->count())->toBe(1)
        ->and(BusinessWalletEntry::count())->toBe(0);
})->with([10000,10150]);

it('cancels an unfunded company transfer only after confirmed Wise cancellation and evidence', function () {
    $state='incoming_payment_waiting';
    treasuryWiseFixtures(overrides:[
        '*/transfers/765'=>function()use(&$state){return Http::response(['id'=>765,'status'=>$state,'targetAccount'=>3,'sourceCurrency'=>'AUD','sourceValue'=>101.5,'targetCurrency'=>'AUD','targetValue'=>100]);},
        '*/transfers/765/cancel'=>function()use(&$state){$state='cancelled';return Http::response(['id'=>765,'status'=>'cancelled']);},
        '*/profiles/1/balance-statements/2/statement.json?*'=>Http::response(['query'=>['currency'=>'AUD','accountId'=>2],'transactions'=>[]]),
        'https://api.wise-sandbox.com/2026Q4/transfers/765/payments'=>Http::response([]),
    ]);
    $a=$this->treasury->startSandbox(); $t=submitTreasury($this->treasury->quote($a,10000,$this->actor->id,null));
    $this->postJson('/api/admin/bookboll-balance/transfers/'.$t->id.'/cancel',['confirmed'=>true,'notes'=>'Change bank account'])->assertOk()->assertJsonPath('data.transfer.status','cancelled');
    expect($this->treasury->balances($a)['available_minor'])->toBe(100000)->and($a->entries()->count())->toBe(1);
    expect(fn()=>submitTreasury($t->fresh()))->toThrow(HttpException::class);
});

it('does not request cancellation for a company transfer already sent and never permits a provider to cancel', function () {
    treasuryWiseFixtures(); $a=$this->treasury->startSandbox(); $t=submitTreasury($this->treasury->quote($a,10000,$this->actor->id,null));
    $url='/api/admin/bookboll-balance/transfers/'.$t->id.'/cancel'; $body=['confirmed'=>true,'notes'=>'Test cancellation'];
    $this->postJson($url,$body)->assertConflict(); Http::assertNotSent(fn($r)=>$r->method()==='PUT');
    $provider=User::factory()->create(['status'=>'active']);$provider->assignRole('provider_admin');$this->actingAs($provider);
    $this->postJson($url,$body)->assertForbidden();
});

it('uses only Wise sandbox quotes, stored bank snapshots, idempotent funding and PDF evidence', function () {
    treasuryWiseFixtures();
    $a=$this->treasury->startSandbox();$this->treasury->startSandbox();
    expect($a->bank['last4'])->toBe('5678')->and($a->entries()->count())->toBe(1);
    $t=$this->treasury->quote($a,10000,$this->actor->id,'QA sandbox');
    expect($t->fee_minor)->toBe(150)->and($t->debit_minor)->toBe(10150);
    $t=$t->fresh();
    expect($t->expires_at->isFuture())->toBeTrue()->and((int)round(now()->diffInMinutes($t->expires_at)))->toBe(30);
    $t=submitTreasury($t);submitTreasury($t);
    $t=$this->treasury->refresh($t);
    expect($t->status)->toBe('sent')->and(app(WiseTreasuryGateway::class)->receipt($t))->toStartWith('%PDF-');
    Http::assertSent(fn($r)=>str_ends_with($r->url(),'/transfers') && $r['customerTransactionId']===$t->request_key && $r['targetAccount']===3);
    expect(Http::recorded(fn($r)=>str_ends_with($r->url(),'/payments'))->count())->toBe(1);
    Http::assertNotSent(fn($r)=>!str_starts_with($r->url(),'https://api.wise-sandbox.com/2026Q4/'));
    expect($this->treasury->balances($a)['available_minor'])->toBe(89850);
});

it('does not release or repeatedly fund an uncertain Wise outcome', function () {
    treasuryWiseFixtures(true);
    $a=$this->treasury->startSandbox();$t=$this->treasury->quote($a,10000,$this->actor->id,null);
    expect(fn()=>submitTreasury($t))->toThrow(HttpException::class);
    submitTreasury($t->fresh());
    expect($this->treasury->balances($a)['reserved_minor'])->toBe(10150)
        ->and(Http::recorded(fn($r)=>str_ends_with($r->url(),'/payments'))->count())->toBe(1);
});

it('rejects incomplete Wise fee evidence and an unconfigured sandbox', function () {
    $this->postJson('/api/admin/bookboll-balance/sandbox')->assertConflict();
    treasuryWiseFixtures(false,true);
    expect(fn()=>app(WiseTreasuryGateway::class)->quote(10000))->toThrow(HttpException::class);
});

it('disables test funding outside preview and the test runtime', function () {
    config(['preview.workspace'=>false]);app()->instance('env','production');
    foreach ([fn()=>$this->treasury->startSimulation(),fn()=>$this->treasury->startSandbox(),fn()=>$this->treasury->account('simulation')] as $call) {
        try { $call(); $this->fail('Test funding must be blocked outside preview.'); }
        catch (HttpException $e) { expect($e->getStatusCode())->toBe(403); }
    }
    Http::assertNothingSent();
});

it('rejects invalid amounts before creating a transfer or contacting Wise', function ($amount) {
    $this->postJson('/api/admin/bookboll-balance/simulation')->assertOk();
    $this->postJson('/api/admin/bookboll-balance/quotes',['mode'=>'simulation','amount_minor'=>$amount])->assertUnprocessable();
    expect(BookbollTreasuryTransfer::count())->toBe(0);Http::assertNothingSent();
})->with([0,-100,99,100.5,100000001,'NaN']);

it('does not advertise unpaid or cancelled payment attempts as company earnings', function ($state) {
    $p=treasuryPayment([],[],['status'=>$state]);
    $this->getJson('/api/admin/bookboll-balance/earnings')->assertOk()->assertJsonCount(0,'data.entries.data');
    $this->getJson('/api/admin/bookboll-balance/earnings/'.$p->id.'/link')->assertOk()->assertJsonPath('data.available',false);
})->with(['pending','cancelled']);

it('reserves pending refunds for review without treating them as completed reversals', function ($status,$expectedState) {
    $p=treasuryPayment();
    $r=PaymentRefund::create(['source_payment_id'=>$p->id,'requested_by'=>$this->actor->id,'charge_id'=>$p->charge_id,'idempotency_key'=>uniqid(),
        'amount_minor'=>10000,'currency'=>'QAR','status'=>$status,'requested_for'=>'bookboll','reason'=>'requested_by_customer','payment_ids'=>[$p->id],'before'=>[]]);
    $p->forceFill(['payment_refund_id'=>$r->id])->saveQuietly();
    $row=app(BookbollEarnings::class)->row($p->fresh());
    expect($row['amount_minor'])->toBe(413)->and($row['adjustment_minor'])->toBe(0)->and($row['state'])->toBe($expectedState);
})->with([['pending','Refund / adjustment review'],['failed','Awaiting Wise reconciliation'],['canceled','Awaiting Wise reconciliation']]);

it('does not make a refunded payment with missing refund evidence reconcilable', function () {
    treasuryPayment([],[],['status'=>'refunded']);
    $this->getJson('/api/admin/bookboll-balance')->assertOk()->assertJsonPath('data.balances.awaiting_minor',0)->assertJsonPath('data.balances.review_count',1);
});

it('can cancel an unsubmitted quote without moving any funds', function () {
    $t=treasuryTransfer();
    $this->postJson('/api/admin/bookboll-balance/transfers/'.$t->id.'/simulate',['status'=>'cancelled'])->assertOk()->assertJsonPath('data.transfer.status','cancelled');
    submitTreasury($t->fresh());
    expect($this->treasury->balances($t->account)['available_minor'])->toBe(100000)->and(BookbollTreasuryEntry::count())->toBe(1);
});

it('holds bounced funds until the actual return is known and handles partial or zero returns', function ($returned,$expected) {
    $t=submitTreasury(treasuryTransfer());
    $t=$this->treasury->transition($t,'bounced_back');
    expect($this->treasury->balances($t->account)['reserved_minor'])->toBe(10200);
    $this->treasury->transition($t,'refunded',$returned);
    expect($this->treasury->balances($t->account)['cash_minor'])->toBe($expected)
        ->and($this->treasury->balances($t->account)['reserved_minor'])->toBe(0);
})->with([[10200,100000],[10000,99800],[5000,94800],[0,89800]]);

it('blocks a changed external Wise recipient even if its numeric id is unchanged', function () {
    $changed=false;
    treasuryWiseFixtures(overrides:['*/accounts/3'=>function()use(&$changed){return Http::response(['id'=>3,'profileId'=>1,'currency'=>'AUD','country'=>'AU','active'=>true,'isInternal'=>false,'name'=>['fullName'=>'QA Company'],'details'=>['accountNumber'=>$changed?'87654321':'12345678'],'hash'=>$changed?'hash2':'hash1']);}]);
    $a=$this->treasury->startSandbox();$t=$this->treasury->quote($a,10000,$this->actor->id,null);$changed=true;
    expect(fn()=>$this->treasury->quote($a,10000,$this->actor->id,null))->toThrow(HttpException::class)
        ->and(fn()=>submitTreasury($t))->toThrow(HttpException::class);
    expect($this->treasury->balances($a)['reserved_minor'])->toBe(0);
    Http::assertNotSent(fn($r)=>str_ends_with($r->url(),'/transfers')||str_ends_with($r->url(),'/payments'));
});

it('checks Wise cash including its fee at quote and confirmation', function () {
    $cash=1000;
    treasuryWiseFixtures(overrides:['*/profiles/1/balances/2'=>function()use(&$cash){return Http::response(['id'=>2,'currency'=>'AUD','amount'=>['currency'=>'AUD','value'=>$cash]]);}]);
    $a=$this->treasury->startSandbox();$t=$this->treasury->quote($a,10000,$this->actor->id,null);$cash=100;
    expect(fn()=>$this->treasury->quote($a,10000,$this->actor->id,null))->toThrow(HttpException::class)
        ->and(fn()=>submitTreasury($t))->toThrow(HttpException::class);
    expect($this->treasury->balances($a)['reserved_minor'])->toBe(0);
});

it('keeps funds reserved when Wise times out during funding and does not fund twice', function () {
    treasuryWiseFixtures(overrides:['*/profiles/1/transfers/765/payments'=>Http::failedConnection()]);
    $a=$this->treasury->startSandbox();$t=$this->treasury->quote($a,10000,$this->actor->id,null);
    $this->postJson('/api/admin/bookboll-balance/transfers/'.$t->id.'/submit',['confirmed'=>true,'fingerprint'=>$this->treasury->fingerprint($t)])->assertStatus(502);
    submitTreasury($t->fresh());
    expect($this->treasury->balances($a)['reserved_minor'])->toBe(10150)->and($t->fresh()->external_id)->toBe('765');
    $this->treasury->refresh($t->fresh());
    expect($this->treasury->balances($a)['available_minor'])->toBe(89850);
});

it('rejects a Wise status response for another transfer without moving funds', function () {
    treasuryWiseFixtures(overrides:['*/transfers/765'=>Http::response(['id'=>999,'status'=>'outgoing_payment_sent'])]);
    $a=$this->treasury->startSandbox();$t=submitTreasury($this->treasury->quote($a,10000,$this->actor->id,null));
    expect(fn()=>$this->treasury->refresh($t))->toThrow(HttpException::class);
    expect($this->treasury->balances($a)['reserved_minor'])->toBe(10150)->and($a->entries()->count())->toBe(1);
});

it('does not infer returned cash from Wise cancellation or refund status', function ($state) {
    treasuryWiseFixtures(overrides:['*/transfers/765'=>Http::response(['id'=>765,'status'=>$state,'targetAccount'=>3,'sourceCurrency'=>'AUD','sourceValue'=>101.5,'targetCurrency'=>'AUD','targetValue'=>100])]);
    $a=$this->treasury->startSandbox();$t=submitTreasury($this->treasury->quote($a,10000,$this->actor->id,null));
    $t=$this->treasury->refresh($t);$this->treasury->refresh($t);
    expect($t->status)->toBe('needs_review')->and($this->treasury->balances($a)['reserved_minor'])->toBe(10150)->and($a->entries()->count())->toBe(1);
})->with(['cancelled','funds_refunded']);

it('never accepts HTML as a Wise receipt or follows a redirect for its token', function ($kind) {
    $response=$kind==='html'?Http::response('<html>Not a PDF</html>',200):Http::response('',302,['Location'=>'https://wise.com']);
    treasuryWiseFixtures(overrides:['*/transfers/765/receipt.pdf'=>$response]);
    $a=$this->treasury->startSandbox();$t=submitTreasury($this->treasury->quote($a,10000,$this->actor->id,null));$t=$this->treasury->refresh($t);
    $this->get('/api/admin/bookboll-balance/transfers/'.$t->id.'/receipt')->assertStatus(502);
    expect($this->treasury->balances($a)['available_minor'])->toBe(89850);
    Http::assertNotSent(fn($r)=>!str_starts_with($r->url(),'https://api.wise-sandbox.com/'));
})->with(['html','redirect']);

it('rejects incomplete or contradictory Wise quotes without reserving funds', function ($change) {
    $quote=['id'=>'quote-check','sourceCurrency'=>'AUD','targetCurrency'=>'AUD','rate'=>1,'payOut'=>'BANK_TRANSFER','expirationTime'=>now()->addMinutes(30)->toIso8601String(),
        'paymentOptions'=>[['payIn'=>'BALANCE','payOut'=>'BANK_TRANSFER','disabled'=>false,'sourceAmount'=>101.5,'targetAmount'=>100,'price'=>['total'=>['value'=>['amount'=>1.5,'currency'=>'AUD']]]]]];
    $quote=array_replace_recursive($quote,$change);
    treasuryWiseFixtures(overrides:['*/profiles/1/quotes'=>Http::response($quote)]);
    $a=$this->treasury->startSandbox();
    expect(fn()=>$this->treasury->quote($a,10000,$this->actor->id,null))->toThrow(HttpException::class);
    expect(BookbollTreasuryTransfer::count())->toBe(0)->and($this->treasury->balances($a)['available_minor'])->toBe(100000);
})->with([
    [['targetCurrency'=>'USD']], [['rate'=>0.95]], [['id'=>'']], [['expirationTime'=>'invalid-date']], [['expirationTime'=>'2000-01-01T00:00:00Z']],
    [['paymentOptions'=>[['sourceAmount'=>null]]]], [['paymentOptions'=>[['targetAmount'=>99]]]], [['paymentOptions'=>[['sourceAmount'=>102]]]],
    [['paymentOptions'=>[['price'=>['total'=>['value'=>['amount'=>-1]]]]]]], [['paymentOptions'=>[['price'=>['total'=>['value'=>['currency'=>'USD']]]]]]],
]);

it('refuses a mismatched, inactive or internal Wise recipient', function ($change) {
    $recipient=array_replace_recursive(['id'=>3,'profileId'=>1,'currency'=>'AUD','country'=>'AU','active'=>true,'isInternal'=>false,'name'=>['fullName'=>'QA Company'],'details'=>['accountNumber'=>'12345678'],'hash'=>'hash1'],$change);
    treasuryWiseFixtures(overrides:['*/accounts/3'=>Http::response($recipient)]);
    $this->postJson('/api/admin/bookboll-balance/sandbox')->assertConflict();
    expect(BookbollTreasuryEntry::count())->toBe(0);
})->with([[['id'=>4]],[['profileId'=>7]],[['currency'=>'USD']],[['active'=>false]],[['isInternal'=>true]]]);

it('never returns sandbox secrets or full account numbers in API responses', function () {
    treasuryWiseFixtures();$a=$this->treasury->startSandbox();
    $t=$this->treasury->quote($a,10000,$this->actor->id,null);
    foreach (['?mode=wise_sandbox','/transfers/'.$t->id,'/transfers?mode=wise_sandbox'] as $path) {
        $body=$this->getJson('/api/admin/bookboll-balance'.$path)->assertOk()->getContent();
        expect($body)->not->toContain('QA-not-a-real-token')->not->toContain('12345678')->not->toContain('bank_snapshot')->not->toContain('paymentOptions');
    }
});

function treasurySandboxTestTransfer(array $payments = [], array $overrides = []): BookbollTreasuryTransfer {
    treasuryWiseFixtures(overrides:$overrides + [
        '*/transfers/765'=>Http::response(['id'=>765,'targetAccount'=>3,'status'=>'processing','hasActiveIssues'=>true,'sourceCurrency'=>'AUD','sourceValue'=>101.5,'targetCurrency'=>'AUD','targetValue'=>100]),
        'https://api.wise-sandbox.com/2026Q4/transfers/765/payments'=>Http::response($payments),
        '*/simulation/profiles/1/verifications'=>Http::response('',200),
        '*/simulation/transfers/765/*'=>Http::response('',200),
    ]);
    $s=app(BookbollTreasury::class);
    return submitTreasury($s->quote($s->startSandbox(),10000,test()->actor->id,'External sandbox QA'));
}

it('uses confirmed Wise funding for sandbox tests without directly changing ledger state', function () {
    $t=treasurySandboxTestTransfer([['id'=>99,'method'=>'BALANCE','currency'=>'AUD','amount'=>101.5,'private'=>'not exposed']]);
    $root='/api/admin/bookboll-balance/transfers/'.$t->id;
    $r=$this->getJson($root.'/wise-evidence')->assertOk()->assertJsonPath('data.payments.0.amount',101.5)->assertJsonPath('data.has_active_issues',true);
    expect($r->getContent())->not->toContain('not exposed');
    $this->postJson($root.'/wise-test',['confirmed'=>true,'action'=>'verify_profile'])->assertOk();
    $this->postJson($root.'/wise-test',['confirmed'=>true,'action'=>'verify_profiles'])->assertUnprocessable();
    $this->postJson($root.'/wise-test',['confirmed'=>true,'action'=>'outgoing_payment_sent'])->assertOk()->assertJsonPath('data.requested','outgoing_payment_sent');
    expect($t->fresh()->status)->toBe('processing')->and($this->treasury->balances($t->account)['reserved_minor'])->toBe(10150)
        ->and(BookbollTreasuryEntry::count())->toBe(1);
    Http::assertSent(fn($r)=>$r->url()==='https://api.wise-sandbox.com/2026Q4/simulation/profiles/1/verifications' && $r->method()==='POST');
    Http::assertSent(fn($r)=>$r->url()==='https://api.wise-sandbox.com/2026Q4/simulation/transfers/765/outgoing_payment_sent' && $r->method()==='GET');
});

it('refuses sandbox advancement without an exact completed AUD balance payment', function ($payments) {
    $t=treasurySandboxTestTransfer($payments);
    $this->postJson('/api/admin/bookboll-balance/transfers/'.$t->id.'/wise-test',['confirmed'=>true,'action'=>'processing'])->assertConflict();
    Http::assertNotSent(fn($r)=>str_contains($r->url(),'/simulation/'));
    expect($t->fresh()->status)->toBe('processing')->and(BookbollTreasuryEntry::count())->toBe(1);
})->with([
    'unfunded'=>[[]], 'wrong amount'=>[[['method'=>'BALANCE','currency'=>'AUD','amount'=>100]]],
    'wrong currency'=>[[['method'=>'BALANCE','currency'=>'USD','amount'=>101.5]]],
    'bank transfer'=>[[['method'=>'BANK_TRANSFER','currency'=>'AUD','amount'=>101.5]]],
    'multiple payments'=>[[['method'=>'BALANCE','currency'=>'AUD','amount'=>101.5],['method'=>'BALANCE','currency'=>'AUD','amount'=>101.5]]],
]);

it('disables external sandbox diagnostics outside preview and requires a specific confirmed test action', function () {
    $t=treasurySandboxTestTransfer(); $root='/api/admin/bookboll-balance/transfers/'.$t->id;
    $this->postJson($root.'/wise-test',['confirmed'=>false,'action'=>'processing'])->assertUnprocessable();
    $this->postJson($root.'/wise-test',['confirmed'=>true,'action'=>'other'])->assertUnprocessable();
    config(['preview.workspace'=>false]);
    $this->getJson($root.'/wise-evidence')->assertStatus(423);
    $this->postJson($root.'/wise-test',['confirmed'=>true,'action'=>'verify_profile'])->assertStatus(423);
    Http::assertNotSent(fn($r)=>str_contains($r->url(),'/simulation/'));
});

it('keeps sandbox test controls tied to the original profile and external transfer', function () {
    $sim=treasuryTransfer();
    $this->postJson('/api/admin/bookboll-balance/transfers/'.$sim->id.'/wise-test',['confirmed'=>true,'action'=>'verify_profile'])->assertStatus(423);
    $t=treasurySandboxTestTransfer();
    config(['bookboll_balance.sandbox_profile_id'=>8]);
    $this->postJson('/api/admin/bookboll-balance/transfers/'.$t->id.'/wise-test',['confirmed'=>true,'action'=>'verify_profile'])->assertConflict();
    Http::assertNotSent(fn($r)=>str_contains($r->url(),'/simulation/'));
});

it('keeps paused Wise transfers reserved and provides their exact external details link', function () {
    $t=treasurySandboxTestTransfer([['id'=>99,'method'=>'BALANCE','currency'=>'AUD','amount'=>101.5]]);
    $root='/api/admin/bookboll-balance/transfers/'.$t->id;
    $this->postJson($root.'/refresh',[])->assertOk()->assertJsonPath('data.transfer.status','needs_review')
        ->assertJsonPath('data.wise_url','https://wise-sandbox.com/transactions/activities/by-resource/TRANSFER/765')->assertJsonPath('data.has_receipt',false);
    $this->postJson($root.'/refresh',[])->assertOk();
    expect($this->treasury->balances($t->account)['reserved_minor'])->toBe(10150)->and(BookbollTreasuryEntry::count())->toBe(1);
});

it('shows safe Wise failure codes without exposing the raw upstream response', function () {
    $t=treasurySandboxTestTransfer([['id'=>99,'method'=>'BALANCE','currency'=>'AUD','amount'=>101.5]],[
        'https://api.wise-sandbox.com/2026Q4/simulation/transfers/765/funds_converted'=>Http::response(['errors'=>[['code'=>'wrong_status','message'=>'private upstream details','arguments'=>['accountNumber'=>'12345678']]]],400),
    ]);
    $r=$this->postJson('/api/admin/bookboll-balance/transfers/'.$t->id.'/wise-test',['confirmed'=>true,'action'=>'funds_converted'])->assertStatus(502);
    expect($r->getContent())->toContain('wrong_status')->not->toContain('private upstream details')->not->toContain('12345678');
    expect(BookbollTreasuryEntry::count())->toBe(1);
});

it('limits review simulation to submitted reviews in the original configured sandbox business', function () {
    $id='46e1a5c4-4a9b-4563-39d3-18174d3ac0f8';
    $t=treasurySandboxTestTransfer(overrides:[
        'https://api.wise-sandbox.com/2026Q4/profiles/1/kyc-reviews'=>Http::response([['id'=>$id,'status'=>'PROCESSING','requirements'=>[[['key'=>'SOURCE_OF_FUNDS','state'=>'IN_REVIEW','private'=>'private-details']]],'redirectUrl'=>'private-link']]),
        'https://api.wise-sandbox.com/2026Q4/simulation/profiles/1/kyc-reviews/'.$id.'/verify'=>Http::response('',202),
    ]);
    $root='/api/admin/bookboll-balance/transfers/'.$t->id;
    $r=$this->getJson($root.'/wise-reviews')->assertOk()->assertJsonPath('data.0.requirements.0.key','SOURCE_OF_FUNDS');
    expect($r->getContent())->not->toContain('private-details')->not->toContain('private-link');
    $this->postJson($root.'/wise-test',['confirmed'=>true,'action'=>'verify_review'])->assertUnprocessable();
    $this->postJson($root.'/wise-test',['confirmed'=>true,'action'=>'verify_review','review_id'=>'00000000-0000-0000-0000-000000000001'])->assertConflict();
    $this->postJson($root.'/wise-test',['confirmed'=>true,'action'=>'verify_review','review_id'=>$id])->assertOk();
    Http::assertSent(fn($r)=>$r->url()==='https://api.wise-sandbox.com/2026Q4/simulation/profiles/1/kyc-reviews/'.$id.'/verify' && $r['requestedAction']==='APPROVE');
    expect($t->fresh()->status)->toBe('processing')->and(BookbollTreasuryEntry::count())->toBe(1);
    config(['preview.workspace'=>false]);$this->getJson($root.'/wise-reviews')->assertStatus(423);
});

it('refuses verification of sandbox reviews still waiting for user information', function () {
    $id='46e1a5c4-4a9b-4563-39d3-18174d3ac0f8';
    $t=treasurySandboxTestTransfer(overrides:['*/profiles/1/kyc-reviews'=>Http::response([['id'=>$id,'status'=>'WAITING_CUSTOMER_INPUT','requirements'=>[]]])]);
    $this->postJson('/api/admin/bookboll-balance/transfers/'.$t->id.'/wise-test',['confirmed'=>true,'action'=>'verify_review','review_id'=>$id])->assertConflict();
    Http::assertNotSent(fn($r)=>str_contains($r->url(),'/simulation/'));
    $auth=['Authorization'=>'Bearer QA-not-a-real-token'];
    $base='https://api.wise-sandbox.com/2026Q4/simulation/profiles/';
    expect(\App\Support\WorkspaceIntegrations::allowsWiseSandboxRequest(new \GuzzleHttp\Psr7\Request('POST',$base.'1/kyc-reviews/'.$id.'/verify',$auth)))->toBeTrue()
        ->and(\App\Support\WorkspaceIntegrations::allowsWiseSandboxRequest(new \GuzzleHttp\Psr7\Request('POST',$base.'2/kyc-reviews/'.$id.'/verify',$auth)))->toBeFalse();
});

it('saves masked company banks and pins reviewed test transfers to the selected destination', function () {
    $url = '/api/admin/bookboll-balance';
    $first = ['holder'=>'Bookboll QA', 'bank_name'=>'First test bank', 'routing'=>'001-234', 'account'=>'001123456'];
    $second = array_replace($first, ['bank_name'=>'Second test bank', 'account'=>'009876543']);
    $this->getJson("$url/payout-banks")->assertOk()->assertJsonCount(0,'data.banks');
    $saved = $this->postJson("$url/payout-banks", $first)->assertOk()->assertJsonPath('data.banks.0.last4','3456');
    $firstId = $saved->json('data.banks.0.id');
    $saved->assertJsonPath('data.default_id', $firstId);
    $this->postJson("$url/payout-banks", array_replace($first,['routing'=>'001234']))->assertUnprocessable();
    $this->postJson("$url/payout-banks", array_replace($second,['account'=>'1234','routing'=>'oops']))->assertUnprocessable();
    $secondId = $this->postJson("$url/payout-banks", $second)->assertOk()->assertJsonPath('data.default_id',$firstId)->json('data.banks.1.id');
    $account = $this->treasury->account('recorded');
    foreach ([$account->getRawOriginal('payout_banks'), $account->toJson(), $saved->getContent(), $this->getJson($url)->getContent()] as $value) {
        expect($value)->not->toContain($first['account'])->not->toContain('001234');
    }
    expect($account->payout_banks[0]['account'])->toBe($first['account']);
    $issued = treasuryTransfer(1000);
    $pending = treasuryTransfer(1500);
    expect($issued->bank_snapshot['id'])->toBe($firstId);
    $submitted = submitTreasury($issued);
    $this->putJson("$url/payout-banks/$secondId/default")->assertOk()->assertJsonPath('data.default_id',$secondId);
    $this->putJson("$url/payout-banks/".\Illuminate\Support\Str::uuid().'/default')->assertNotFound();
    $this->postJson("$url/transfers/$pending->id/submit", ['confirmed'=>true,'fingerprint'=>$this->treasury->fingerprint($pending)])->assertConflict();
    $this->treasury->transition($submitted,'sent');
    $this->treasury->transition($submitted,'sent');
    expect($submitted->fresh()->bank_snapshot['id'])->toBe($firstId)
        ->and($this->treasury->balances($submitted->account)['cash_minor'])->toBe(98800)
        ->and($account->fresh()->entries()->count())->toBe(0)
        ->and(treasuryTransfer(1000)->bank_snapshot['id'])->toBe($secondId);
    $this->getJson($url)->assertOk()->assertJsonPath('data.bank.id',$secondId)->assertJsonPath('data.real_transfers_enabled',false);
    Http::assertNothingSent();
});

it('uses the selected Wise sandbox recipient for the quote and transfer and keeps earlier reviews pinned', function () {
    $testBank = ['id'=>4,'profileId'=>1,'currency'=>'AUD','active'=>true,'isInternal'=>false,
        'name'=>['fullName'=>'Second test account'],'details'=>['accountNumber'=>'001234567'],'hash'=>'second-bank'];
    treasuryWiseFixtures(overrides:[
        '*/accounts/4'=>Http::response($testBank),
        '*/transfers'=>Http::response(['id'=>765,'targetAccount'=>4]),
    ]);
    $url = '/api/admin/bookboll-balance';
    $old = $this->treasury->quote($this->treasury->startSandbox(), 10000, $this->actor->id, null);
    $this->postJson("$url/sandbox", ['recipient_id'=>4])->assertOk();
    config(['bookboll_balance.sandbox_recipient_id'=>null]);
    $this->postJson("$url/transfers/$old->id/submit", ['confirmed'=>true,'fingerprint'=>$this->treasury->fingerprint($old)])->assertConflict();
    $current = $this->treasury->startSandbox();
    expect($current->bank['recipient_id'])->toBe(4)->and($current->entries()->count())->toBe(1);
    $review = $this->treasury->quote($current, 10000, $this->actor->id, null);
    $sent = submitTreasury($review);
    submitTreasury($review->fresh());
    expect($sent->bank_snapshot['last4'])->toBe('4567')->and($sent->external_id)->toBe('765');
    Http::assertSent(fn ($r)=>str_ends_with($r->url(),'/quotes') && $r['targetAccount'] === 4);
    expect(Http::recorded(fn ($r)=>str_ends_with($r->url(),'/transfers') && $r['targetAccount'] === 4)->count())->toBe(1);
    expect(Http::recorded(fn ($r)=>str_ends_with($r->url(),'/payments'))->count())->toBe(1);
    $this->getJson($url)->assertOk()->assertJsonPath('data.bank',null)->assertJsonPath('data.real_transfers_enabled',false);
});

it('excludes known provider payout banks from the company picker and rejects direct selection', function () {
    $business = \App\Models\Business::create(['name'=>'Test provider','username'=>'qa-recipient','owner_id'=>$this->actor->id,'status'=>'active']);
    $wallet = app(\App\Services\BusinessWalletLedger::class)->wallet($business->id,'AUD');
    $payout = $wallet->payouts()->create(['cycle'=>'2026-12','amount_minor'=>1000,'bank_snapshot'=>['holder'=>'Test provider'],'sandbox_only'=>true]);
    \App\Models\ProviderWiseTransfer::create(['payout_id'=>$payout->id,'request_key'=>(string)\Illuminate\Support\Str::uuid(),
        'profile_id'=>1,'balance_id'=>2,'recipient_id'=>4,'bank_snapshot'=>['holder'=>'Test provider'],'debit_minor'=>1000,'created_by'=>$this->actor->id]);
    $recipient = ['id'=>3,'profileId'=>1,'currency'=>'AUD','active'=>true,'isInternal'=>false,'name'=>['fullName'=>'Test company']];
    treasuryWiseFixtures(overrides:['*/accounts?*'=>Http::response(['content'=>[$recipient,array_replace($recipient,['id'=>4])]])]);
    $this->getJson('/api/admin/bookboll-balance/sandbox-recipients')->assertOk()->assertJsonCount(1,'data.recipients')->assertJsonPath('data.recipients.0.id',3);
    $this->postJson('/api/admin/bookboll-balance/sandbox',['recipient_id'=>4])->assertConflict();
    Http::assertNotSent(fn ($r)=>str_ends_with($r->url(),'/accounts/4'));
});

function mixedWiseDepositEvidence(): array
{
    return [
        ['query'=>['currency'=>'AUD','accountId'=>42], 'endOfStatementBalance'=>['value'=>9000], 'transactions'=>[
            ['referenceNumber'=>'TRANSFER-42','type'=>'CREDIT','amount'=>['value'=>97,'currency'=>'AUD'],
                'date'=>'2026-12-04T10:00:00Z','details'=>['paymentReference'=>'Stripe po_fixture']],
        ]],
        ['id'=>'po_fixture','automatic'=>true,'status'=>'paid','reconciliation_status'=>'completed','amount'=>9700,'currency'=>'aud'],
        [['id'=>'txn_fixture','type'=>'charge','source'=>'ch_fixture','currency'=>'aud','amount'=>10000,'fee'=>300,'net'=>9700]],
    ];
}

it('allocates a mixed Wise credit once and deducts the company transfer exactly once at each stage', function () {
    [$statement, $payout, $items] = mixedWiseDepositEvidence();
    $payment = treasuryPayment(['balance_transaction_id'=>'txn_fixture','settlement_payment_minor'=>10000,'settlement_fee_minor'=>300,
        'settlement_bookboll_fee_minor'=>700], [], ['charge_id'=>'ch_fixture']);
    $account = $this->treasury->account('recorded');
    $account->entries()->create(['type'=>'opening','amount_minor'=>900000,'description'=>'Unclassified pool','event_key'=>'unknown-opening']);
    $read = fn () => $this->getJson('/api/admin/bookboll-balance')->assertOk();
    $read()->assertJsonPath('data.balances.available_minor', 0)->assertJsonPath('data.balances.awaiting_minor', 700);
    $post = fn () => app(\App\Services\WiseDepositReconciliation::class)->reconcile($statement, '42', 'TRANSFER-42', $payout, $items);
    expect($post())->toBe(700)->and($post())->toBe(700);
    $read()->assertJsonPath('data.balances.available_minor', 700)->assertJsonPath('data.balances.awaiting_minor', 0);
    $this->getJson('/api/admin/bookboll-balance/activity')->assertOk()->assertJsonPath('data.entries.total', 1)
        ->assertJsonPath('data.entries.data.0.amount_minor',700)->assertJsonPath('data.entries.data.0.metadata.provider_share_minor',9000);
    $transfer = treasuryTransfer(150);
    $transfer->update(['account_id'=>$account->id,'status'=>'processing']);
    $account->update(['reserve_minor'=>50]);
    $read()->assertJsonPath('data.balances.available_minor',300)->assertJsonPath('data.balances.reserved_minor',350);
    $this->treasury->transition($transfer,'sent');
    $this->treasury->transition($transfer,'sent');
    $read()->assertJsonPath('data.balances.available_minor',300)->assertJsonPath('data.balances.reserved_minor',0);
    $payment->forceFill(['status'=>'refunded'])->saveQuietly();
    $read()->assertJsonPath('data.balances.available_minor',0)->assertJsonPath('data.balances.adjustment_hold_minor',700);
});

it('rejects unverified Wise deposits without posting any part of the payout', function (string $fault) {
    [$statement, $payout, $items] = mixedWiseDepositEvidence();
    treasuryPayment(['balance_transaction_id'=>'txn_fixture','settlement_payment_minor'=>10000,'settlement_fee_minor'=>300,
        'settlement_bookboll_fee_minor'=>700], [], ['charge_id'=>'ch_fixture']);
    if ($fault === 'reference') $statement['transactions'][0]['details']['paymentReference'] = 'po_fixture2';
    if ($fault === 'direction') $statement['transactions'][0]['type'] = 'DEBIT';
    if ($fault === 'amount') $statement['transactions'][0]['amount']['value'] = 98;
    if ($fault === 'balance') $statement['query']['accountId'] = 41;
    if ($fault === 'incomplete') $items[0]['net']--;
    if ($fault === 'unallocated') {
        $items[] = ['id'=>'txn_2','type'=>'charge','source'=>'ch_missing','currency'=>'aud','amount'=>100,'fee'=>0,'net'=>100];
        $payout['amount'] += 100;
        $statement['transactions'][0]['amount']['value']++;
    }
    expect(fn () => app(\App\Services\WiseDepositReconciliation::class)->reconcile($statement,'42','TRANSFER-42',$payout,$items))
        ->toThrow(HttpException::class);
    expect(\Illuminate\Support\Facades\DB::table('bookboll_wise_deposits')->count())->toBe(0)->and(BookbollTreasuryEntry::count())->toBe(0);
})->with(['reference','direction','amount','balance','incomplete','unallocated']);

it('sends a reviewed sandbox transfer to a saved third-party bank and reuses its verified recipient', function (string $legalType) {
    $url = '/api/admin/bookboll-balance';
    $bank = ['holder'=>'Alex Test', 'bank_name'=>'External bank', 'legal_type'=>$legalType, 'routing'=>'062-000','account'=>'012345678'];
    $remote = ['id'=>4,'profileId'=>1,'currency'=>'AUD','country'=>'AU','active'=>true,'isInternal'=>false,
        'name'=>['fullName'=>'Alex Test'],'details'=>['accountNumber'=>'012345678','bsbCode'=>'062000'],'hash'=>'saved-4'];
    treasuryWiseFixtures(overrides:['*/accounts'=>Http::response(['id'=>4]),'*/accounts/4'=>Http::response($remote),
        '*/transfers'=>Http::response(['id'=>765,'targetAccount'=>4])]);
    $id = $this->postJson("$url/payout-banks", $bank)->assertOk()->json('data.banks.0.id');
    $this->postJson("$url/sandbox", ['bank_id'=>$id])->assertOk();
    $this->postJson("$url/sandbox", ['bank_id'=>$id])->assertOk();
    $this->getJson("$url?mode=wise_sandbox")->assertOk()->assertJsonPath('data.bank.saved_bank_id',$id)->assertJsonPath('data.bank.last4','5678');
    config(['bookboll_balance.wallet_payouts_enabled'=>true]);
    $this->postJson("$url/prepare-payout", ['bank_id'=>$id])->assertOk();
    $this->postJson("$url/prepare-payout", ['bank_id'=>$id])->assertOk();
    $this->getJson($url)->assertOk()->assertJsonPath('data.bank.saved_bank_id',$id)->assertJsonPath('data.balances.available_minor',0);
    expect($this->treasury->account('recorded')->entries()->count())->toBe(0);
    $this->postJson("$url/quotes", ['mode'=>'recorded','amount_minor'=>1000,'bank_id'=>$id])->assertUnprocessable();
    $quote = ['mode'=>'wise_sandbox','amount_minor'=>10000,'bank_id'=>$id];
    $this->postJson("$url/quotes", array_replace($quote, ['bank_id'=>(string)\Illuminate\Support\Str::uuid()]))->assertConflict();
    $review = $this->postJson("$url/quotes", $quote)->assertOk()->json('data');
    $this->postJson("$url/transfers/{$review['transfer']['id']}/submit", ['fingerprint'=>$review['fingerprint'],'confirmed'=>true])->assertOk();
    expect(Http::recorded(fn ($r)=>$r->method()==='POST' && str_ends_with($r->url(),'/accounts')))->toHaveCount(1);
    Http::assertSent(fn ($r)=>str_ends_with($r->url(),'/accounts') && $r['ownedByCustomer']===false && $r['details']['legalType']===$legalType);
    Http::assertSent(fn ($r)=>str_ends_with($r->url(),'/transfers') && $r['targetAccount']===4);
    config(['bookboll_balance.sandbox_recipient_id'=>null]);
    $this->deleteJson("$url/payout-banks/$id")->assertOk();
    $this->postJson("$url/sandbox", ['bank_id'=>$id])->assertNotFound();
    $this->getJson("$url/transfers/{$review['transfer']['id']}")->assertOk()->assertJsonPath('data.bank.holder','Alex Test');
})->with(['PRIVATE','BUSINESS']);

it('blocks confirmation when Wise returns a different BSB for the saved account', function () {
    $url='/api/admin/bookboll-balance';
    $routing='062000';
    treasuryWiseFixtures(overrides:['*/accounts'=>Http::response(['id'=>4]), '*/accounts/4'=>function () use (&$routing) {
        return Http::response(['id'=>4,'profileId'=>1,'currency'=>'AUD','active'=>true,'isInternal'=>false,
            'name'=>['fullName'=>'Recipient'],'details'=>['accountNumber'=>'00112345','bsbCode'=>$routing]]);
    }]);
    $id=$this->postJson("$url/payout-banks",['holder'=>'Recipient','bank_name'=>'Bank','routing'=>$routing,'account'=>'00112345'])->assertOk()->json('data.default_id');
    $this->postJson("$url/sandbox",['bank_id'=>$id])->assertOk();
    $review=$this->postJson("$url/quotes",['mode'=>'wise_sandbox','bank_id'=>$id,'amount_minor'=>10000])->assertOk()->json('data');
    $routing='063000';
    $this->postJson("$url/transfers/{$review['transfer']['id']}/submit", ['fingerprint'=>$review['fingerprint'],'confirmed'=>true])->assertConflict();
    Http::assertNotSent(fn ($r)=>str_ends_with($r->url(),'/transfers'));
});

it('keeps a funding challenge on the existing transfer and exposes its Wise action without retrying the debit', function () {
    treasuryWiseFixtures(overrides:['*/transfers/765/payments'=>Http::response([],403,['x-2fa-approval-result'=>'REJECTED','x-2fa-approval'=>'secret-challenge'])]);
    $service=$this->treasury; $account=$service->startSandbox(); $t=$service->quote($account,10000,$this->actor->id,null);
    $url='/api/admin/bookboll-balance/transfers/'.$t->id;
    for ($i=0; $i<2; $i++) {
        $r=$this->postJson($url.'/submit',['confirmed'=>true,'fingerprint'=>$service->fingerprint($t)])->assertOk()
            ->assertJsonPath('data.transfer.external_id','765')->assertJsonPath('data.transfer.funding_action','authorize')
            ->assertJsonPath('data.transfer.status','processing');
        expect($r->getContent())->not->toContain('secret-challenge');
    }
    expect($service->balances($account)['reserved_minor'])->toBe(10150)
        ->and(Http::recorded(fn($r)=>$r->method()==='POST' && str_ends_with($r->url(),'/payments')))->toHaveCount(1);
});

it('quotes the AUD debit and records only AUD principal in the transfer total for an overseas bank', function ($currency, $receives, $expectedMinor) {
    $id = '778fe549-d6da-447a-aea5-9e202434c853';
    treasuryWiseFixtures(overrides: ['*/profiles/1/quotes'=>Http::response([
        'id'=>$id,'sourceCurrency'=>'AUD','targetCurrency'=>$currency,'targetAccount'=>3,'rate'=>$receives/90,
        'payOut'=>'SWIFT','expirationTime'=>now()->addMinutes(20)->toIso8601String(),
        'paymentOptions'=>[['payIn'=>'BALANCE','payOut'=>'SWIFT','disabled'=>false,'sourceAmount'=>100,'targetAmount'=>$receives,
            'price'=>['total'=>['value'=>['currency'=>'AUD','amount'=>10]]]]],
    ])]);
    $quote = app(WiseTreasuryGateway::class)->quote(10000,3,$currency);
    expect($quote['target_minor'])->toBe($expectedMinor)->and($quote['fee_minor'])->toBe(1000)
        ->and($quote['debit_minor'])->toBe(10000)->and($quote['target_currency'])->toBe($currency);
    Http::assertSent(fn ($r) => $r['targetCurrency'] === $currency && ($r['sourceAmount'] ?? null) == 100 && !isset($r['targetAmount']));
    Http::assertSent(fn ($r) => $r['targetCurrency'] === $currency && ($r['targetAmount'] ?? null) == $receives && !isset($r['sourceAmount']));
    $account = $this->treasury->startSimulation();
    $transfer = $account->transfers()->create($quote+['status'=>'processing','request_key'=>(string) \Illuminate\Support\Str::uuid(),
        'bank_snapshot'=>$account->bank, 'created_by'=>$this->actor->id]);
    expect($this->treasury->fingerprint($transfer))->toBe($this->treasury->fingerprint($transfer->fresh()));
    $this->treasury->transition($transfer, 'sent');
    $balances = $this->treasury->balances($account);
    $path='/api/admin/bookboll-balance/transfers?mode=simulation';
    $this->getJson($path)->assertOk()->assertJsonPath('data.sent_minor',9000);
    $this->getJson($path.'&from=2099-01-01')->assertOk()->assertJsonPath('data.sent_minor',0);
    $this->getJson($path.'&status=processing')->assertOk()->assertJsonPath('data.sent_minor',0);
    expect($balances['sent_minor'])->toBe(9000)->and($balances['transfer_fees_minor'])->toBe(1000)
        ->and($balances['available_minor'])->toBe(90000);
})->with([['QAR',207,20700], ['JPY',9105,9105], ['KWD',18.351,18351]]);

it('uses recorded Bookboll earnings for preview manual payouts and rechecks reservations and refunds',function(){
    config(['bookboll_balance.wallet_payouts_enabled'=>true]);treasuryWiseFixtures();
    $a=$this->treasury->account('recorded');
    $p=treasuryPayment(['balance_transaction_id'=>'txn_recorded','settlement_payment_minor'=>30000,'settlement_bookboll_fee_minor'=>30000,'settlement_fee_minor'=>300,'payer'=>'bookboll'],['operator'=>'bookboll'],['charge_id'=>'ch_recorded']);
    \App\Services\StripeWalletAvailability::recordBankProof('po_recorded',now(),[['id'=>'txn_recorded','source'=>'ch_recorded']]);
    $sandbox=$this->treasury->startSandbox();$a->update(['bank'=>$sandbox->bank]);
    $service=Mockery::mock(BookbollTreasury::class,[app(WiseTreasuryGateway::class)])->makePartial();
    $service->shouldReceive('refreshRecordedEvidence')->times(4);
    $one=$service->quote($a,10000,$this->actor->id,'Recorded wallet sandbox test');
    $two=$service->quote($a,10000,$this->actor->id,'Second reviewed request');
    $review = $one->quote['payout_review'];
    expect($review['debit_minor'])->toBe(10150)
        ->and($review['remaining_minor'])->toBe($review['bank_minor'] - 10150);
    $sent=$service->submit($one,$service->fingerprint($one));$service->submit($one,$service->fingerprint($one));
    expect($service->balances($a)['reserved_minor'])->toBe(10150)->and($service->balances($a)['available_minor'])->toBe(19550);
    expect($a->entries()->count())->toBe(0);
    $service->refresh($sent);$service->refresh($sent);
    expect($service->balances($a)['available_minor'])->toBe(19550)->and($a->entries()->count())->toBe(2);
    Http::assertSent(fn($r)=>str_ends_with($r->url(),'/transfers') && $r['customerTransactionId']===$one->request_key);
    expect(collect(Http::recorded())->filter(fn($pair)=>str_ends_with($pair[0]->url(),'/transfers/765/payments'))->count())->toBe(1);
    $p->forceFill(['status'=>'refunded'])->saveQuietly();
    expect($service->balances($a)['cash_minor'])->toBe(-10450);
    // Direct reservation uses current accounting even if the reviewed quote was valid earlier.
    expect(fn()=>$service->submit($two,$service->fingerprint($two)))->toThrow(HttpException::class);
    expect($two->fresh()->status)->toBe('quoted');
});
