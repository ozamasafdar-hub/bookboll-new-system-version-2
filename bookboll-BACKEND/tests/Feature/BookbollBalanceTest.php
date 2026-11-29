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

it('restricts all company balance operations to superadmins regardless of permission overrides', function ($role) {
    $u=User::factory()->create(['status'=>'active']); $u->assignRole($role);
    $t=treasuryTransfer();
    $this->actingAs($u);
    foreach (['','/earnings','/activity','/transfers','/transfers/'.$t->id,'/transfers/'.$t->id.'/receipt'] as $path) $this->getJson('/api/admin/bookboll-balance'.$path)->assertForbidden();
    foreach (['/simulation','/sandbox','/quotes','/send-live','/transfers/'.$t->id.'/submit','/transfers/'.$t->id.'/simulate','/transfers/'.$t->id.'/refresh'] as $path) $this->postJson('/api/admin/bookboll-balance'.$path,[])->assertForbidden();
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
    $full=treasuryPayment();
    $deposit=treasuryPayment(['settlement_payment_minor'=>413,'settlement_bookboll_fee_minor'=>413,'settlement_fee_minor'=>82,'payer'=>'bookboll'],['channel'=>'site'],['type'=>'deposit','amount'=>10]);
    $owned=treasuryPayment(['payer'=>'bookboll'],['operator'=>'bookboll']);
    $earnings=app(BookbollEarnings::class);
    expect($earnings->row($full)['amount_minor'])->toBe(413)->and($earnings->row($full)['provider_share_minor'])->toBe(3455)
        ->and($earnings->row($deposit)['amount_minor'])->toBe(331)->and($earnings->row($deposit)['provider_share_minor'])->toBe(0)
        ->and($earnings->row($owned)['amount_minor'])->toBe(3868);
    $this->getJson('/api/admin/bookboll-balance/earnings?channel=site')->assertOk()->assertJsonCount(1,'data.entries.data')->assertJsonPath('data.entries.data.0.payment_id',$deposit->id);
    $this->getJson('/api/admin/bookboll-balance/earnings/'.$full->id)->assertOk()->assertJsonPath('data.entry.stripe_transaction','txn_qa');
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

it('keeps refund liabilities and retained provider debts out of reconciliable cash', function ($by,$expected) {
    $p=treasuryPayment();
    $r=PaymentRefund::create(['source_payment_id'=>$p->id,'requested_by'=>$this->actor->id,'charge_id'=>$p->charge_id,'idempotency_key'=>uniqid(),'amount_minor'=>10000,'currency'=>'QAR','status'=>'succeeded','requested_for'=>$by,'reason'=>'requested_by_customer','payment_ids'=>[$p->id],'before'=>[]]);
    $p->forceFill(['payment_refund_id'=>$r->id])->saveQuietly();
    $row=app(BookbollEarnings::class)->row($p->fresh());
    expect($row['state'])->toBe('Refund / adjustment review')->and($row['amount_minor'])->toBe($expected);
    $this->getJson('/api/admin/bookboll-balance')->assertOk()->assertJsonPath('data.balances.awaiting_minor',0)->assertJsonPath('data.balances.review_count',1);
})->with([['bookboll',0],['provider',413]]);

function treasuryWiseFixtures(bool $failedFunding=false, bool $badQuote=false): void {
    config(['bookboll_balance.sandbox_token'=>'QA-not-a-real-token','bookboll_balance.sandbox_profile_id'=>1,'bookboll_balance.sandbox_balance_id'=>2,'bookboll_balance.sandbox_recipient_id'=>3]);
    Http::fake([
        '*/profiles/1/balances/2'=>Http::response(['id'=>2,'currency'=>'AUD','amount'=>['currency'=>'AUD','value'=>1000]]),
        '*/accounts/3'=>Http::response(['id'=>3,'profileId'=>1,'currency'=>'AUD','country'=>'AU','active'=>true,'isInternal'=>false,'name'=>['fullName'=>'QA Company'],'details'=>['accountNumber'=>'12345678'],'hash'=>'hash1']),
        '*/profiles/1/quotes'=>Http::response(['id'=>'quote-1','sourceCurrency'=>'AUD','targetCurrency'=>'AUD','rate'=>1,'payOut'=>'BANK_TRANSFER','expirationTime'=>now()->addMinutes(30)->toIso8601String(),'paymentOptions'=>$badQuote ? [] : [['payIn'=>'BALANCE','payOut'=>'BANK_TRANSFER','disabled'=>false,'sourceAmount'=>101.5,'targetAmount'=>100,'price'=>['total'=>['value'=>['amount'=>1.5,'currency'=>'AUD']]]]]]),
        '*/transfers'=>Http::response(['id'=>765,'targetAccount'=>3]),
        '*/profiles/1/transfers/765/payments'=>Http::response(['status'=>'COMPLETED'],$failedFunding ? 503 : 200),
        '*/transfers/765'=>Http::response(['id'=>765,'status'=>'outgoing_payment_sent']),
        '*/transfers/765/receipt.pdf'=>Http::response('%PDF-1.7 QA',200,['Content-Type'=>'application/pdf']),
    ]);
}

it('uses only Wise sandbox quotes, stored bank snapshots, idempotent funding and PDF evidence', function () {
    treasuryWiseFixtures();
    $a=$this->treasury->startSandbox();$this->treasury->startSandbox();
    expect($a->bank['last4'])->toBe('5678')->and($a->entries()->count())->toBe(1);
    $t=$this->treasury->quote($a,10000,$this->actor->id,'QA sandbox');
    expect($t->fee_minor)->toBe(150)->and($t->debit_minor)->toBe(10150);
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
