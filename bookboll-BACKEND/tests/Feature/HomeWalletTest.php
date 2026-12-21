<?php

use App\Models\{BookbollTreasuryAccount, Business, BusinessMembership, BusinessWallet, Payment, User};
use App\Services\{BusinessWalletLedger, StripeProcessingFees};
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Auth, Http};
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['business_wallet.enabled'=>true, 'preview.workspace'=>false, 'preview.enabled'=>false]);
    Http::preventStrayRequests();
    Http::fake([]);
    foreach (['super_admin','admin','provider_admin','facility_admin'] as $role) {
        Role::findOrCreate($role, 'web');
    }
    $this->owner = User::factory()->create(['status'=>'active'])->assignRole('provider_admin');
    $this->business = Business::create([
        'name'=>'Home wallet', 'username'=>'home-wallet', 'status'=>'active',
        'owner_id'=>$this->owner->id, 'legacy_owner_id'=>$this->owner->id,
    ]);
    BusinessMembership::create([
        'business_id'=>$this->business->id, 'user_id'=>$this->owner->id,
        'role'=>'owner', 'status'=>'active', 'scope'=>'all',
    ]);
});

it('shows only this business’s cleared AUD less reservations, processing funds and local request date', function () {
    // The wallet has already crossed into January, though it is still December in UTC.
    $this->travelTo(CarbonImmutable::parse('2026-12-31 22:00:00', 'UTC'));
    $wallet = BusinessWallet::create([
        'business_id'=>$this->business->id, 'currency'=>'AUD', 'timezone'=>'Asia/Qatar',
        'bank_details'=>['country'=>'AU','account'=>'12345678'], 'auto_payout'=>true,
    ]);
    $ledger = app(BusinessWalletLedger::class);
    $ledger->entry($wallet, 'home-cleared', 'online_payment', 10500, now()->subDay());
    $ledger->entry($wallet, 'home-refund', 'refund', -500, now()->subHour());
    $ledger->entry($wallet, 'home-held', 'online_payment', 2100, now()->addDay());
    $wallet->payouts()->create(['cycle'=>'2026-12','amount_minor'=>1500,'status'=>'pending','bank_snapshot'=>[]]);
    $other = Business::create(['name'=>'Other', 'username'=>'other-home', 'status'=>'active', 'owner_id'=>User::factory()->create()->id]);
    $ledger->entry($ledger->wallet($other->id, 'AUD'), 'other-business', 'online_payment', 77777, now()->subDay());
    $ledger->entry($ledger->wallet($this->business->id, 'QAR'), 'other-currency', 'online_payment', 99999, now()->subDay());

    $this->actingAs($this->owner)->getJson('/api/admin/business-wallets/home?business_id='.$other->id)
        ->assertOk()->assertJsonCount(5, 'data')->assertJson(['data'=>[
            'currency'=>'AUD', 'available_minor'=>8500, 'under_process_minor'=>2100,
            'request_date'=>app(\App\Services\ProviderPayoutSchedule::class)->periods($wallet, CarbonImmutable::now())['request_date'],
            'reason'=>'An earlier payout is still open.',
        ]]);
    expect($wallet->entries()->count())->toBe(3)->and($wallet->payouts()->count())->toBe(1);
    Http::assertNothingSent();
});

it('handles an empty business without creating a wallet or inventing a request date', function () {
    $this->actingAs($this->owner)->getJson('/api/admin/business-wallets/home')
        ->assertOk()->assertJsonCount(5, 'data')->assertJsonPath('data.available_minor', 0)
        ->assertJsonPath('data.under_process_minor', 0)->assertJsonPath('data.request_date', null);
    expect(BusinessWallet::where('business_id', $this->business->id)->exists())->toBeFalse();
    Http::assertNothingSent();
});

it('shows only the recorded Bookboll balance to a superadmin without checking the bank or creating a test account', function () {
    $admin = User::factory()->create(['status'=>'active'])->assignRole('super_admin');
    $payment = Payment::withoutEvents(fn () => Payment::forceCreate([
        'user_id'=>$admin->id, 'payment_id'=>'home-company', 'charge_id'=>'ch_home_company',
        'type'=>'full', 'source_type'=>'booking', 'method'=>'online', 'status'=>'paid',
        'amount'=>100, 'currency'=>'AUD', 'date'=>now(), 'paid_at'=>now(),
        'financial_context'=>['operator'=>'bookboll', 'channel'=>'marketplace', 'processing_fee_policy'=>StripeProcessingFees::POLICY],
        'processing_cost'=>['status'=>'confirmed', 'settlement_currency'=>'AUD', 'settlement_payment_minor'=>10000,
            'settlement_bookboll_fee_minor'=>1000, 'settlement_fee_minor'=>300, 'payer'=>'bookboll', 'balance_transaction_id'=>'txn_home_company'],
    ]));
    $this->actingAs($admin)->getJson('/api/admin/bookboll-balance/home')
        ->assertOk()->assertJsonPath('data.under_process_minor', 9700);
    expect(BookbollTreasuryAccount::count())->toBe(0);

    $account = BookbollTreasuryAccount::create(['mode'=>'recorded', 'currency'=>'AUD', 'reserve_minor'=>200]);
    $account->entries()->create(['type'=>'contract_transfer', 'payment_id'=>$payment->id, 'amount_minor'=>5000,
        'event_key'=>'home-transfer', 'description'=>'Cleared transfer', 'metadata'=>['component'=>'cleared']]);

    $this->actingAs($admin)->getJson('/api/admin/bookboll-balance/home?mode=simulation&check_bank=1')
        ->assertOk()->assertJsonCount(5, 'data')->assertJson(['data'=>[
            'currency'=>'AUD', 'available_minor'=>4800, 'under_process_minor'=>9700, 'request_date'=>null, 'reason'=>null,
        ]]);
    expect(BookbollTreasuryAccount::count())->toBe(1)->and($account->entries()->count())->toBe(1)
        ->and($account->transfers()->count())->toBe(0);
    Http::assertNothingSent();
});

it('keeps homepage balances separate even for a global platform admin', function () {
    $admin = User::factory()->create(['status'=>'active', 'platform_scope_all'=>true])->assignRole('admin');
    $super = User::factory()->create(['status'=>'active'])->assignRole('super_admin');
    $this->actingAs($this->owner)->getJson('/api/admin/bookboll-balance/home')->assertForbidden();
    $this->actingAs($admin)->getJson('/api/admin/bookboll-balance/home')->assertForbidden();
    $this->getJson('/api/admin/business-wallets/home')->assertForbidden();
    $this->actingAs($super)->getJson('/api/admin/business-wallets/home')->assertForbidden();
});

it('requires business-wide wallet access for a provider manager', function () {
    $manager = User::factory()->create(['status'=>'active', 'owner_user_id'=>$this->owner->id])->assignRole('facility_admin');
    $path = '/api/admin/business-wallets/home';
    $this->actingAs($manager)->getJson($path)->assertForbidden();
    $manager->forceFill(['custom_permissions'=>['grant'=>['view_wallet'], 'revoke'=>[]]])->save();
    $this->actingAs($manager->fresh())->getJson($path)->assertOk();
    $manager->forceFill(['assigned_location_ids'=>[123]])->save();
    $this->actingAs($manager->fresh())->getJson($path)->assertForbidden();
});

it('shows the selected provider summary in support without permitting bank changes or access to the company balance', function () {
    $ledger = app(BusinessWalletLedger::class);
    $wallet = $ledger->wallet($this->business->id, 'AUD');
    $ledger->entry($wallet, 'support-cleared', 'online_payment', 10500, now()->subDay());
    $ledger->entry($wallet, 'support-held', 'online_payment', 2100, now()->addDay());
    $other = Business::create(['name'=>'Other', 'username'=>'other-support', 'status'=>'active', 'owner_id'=>User::factory()->create()->id]);
    $ledger->entry($ledger->wallet($other->id, 'AUD'), 'support-other', 'online_payment', 77777, now()->subDay());
    $admin = User::factory()->create(['status'=>'active'])->assignRole('super_admin');
    $token = $admin->createToken('normal-admin')->plainTextToken;
    $session = $this->withToken($token)->postJson('/api/admin/businesses/'.$this->business->id.'/support-session')
        ->assertOk()->json('data.token');
    Auth::forgetGuards();
    $this->withToken($session)->getJson('/api/admin/business-wallets/home?business_id='.$other->id)
        ->assertOk()->assertJsonCount(5, 'data')->assertJson(['data'=>[
            'currency'=>'AUD', 'available_minor'=>10500, 'under_process_minor'=>2100,
            'request_date'=>app(\App\Services\ProviderPayoutSchedule::class)->periods($wallet, CarbonImmutable::now())['request_date'],
            'reason'=>'Add a receiving bank account.',
        ]]);
    $this->getJson('/api/admin/bookboll-balance/home')->assertForbidden();
    $this->putJson('/api/admin/business-wallets/'.$wallet->id.'/bank', [])->assertForbidden();
    expect($wallet->entries()->count())->toBe(2)->and($wallet->payouts()->count())->toBe(0);
    $this->postJson('/api/business-support/exit')->assertOk();
    $this->getJson('/api/admin/business-wallets/home')->assertUnauthorized();
    Http::assertNothingSent();
});
