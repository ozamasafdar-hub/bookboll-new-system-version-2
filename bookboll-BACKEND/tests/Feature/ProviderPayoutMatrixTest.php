<?php

use App\Models\{Business, BusinessWallet, BusinessWalletPayout, Payment, PaymentRefund, User};
use App\Services\BusinessWalletLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Artisan, DB, Storage};
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

it('reconciles separate provider payout ledgers with full payments, deposits, refunds and cancelled offline fees', function () {
    Storage::fake('local');
    // RefreshDatabase has already opened the disposable test connection.
    // The command checks the config name; no connection is purged or reopened.
    DB::connection()->getPdo();
    config(['database.connections.mysql.database'=>'bookboll_preview', 'preview.enabled'=>true, 'preview.workspace'=>true,
        'preview.admin_password'=>str_repeat('qa-test-only-',3), 'business_wallet.enabled'=>true, 'business_wallet.settlement_currency'=>true, 'business_wallet.processing_fees'=>true]);
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-30 03:00:00','UTC'));
    expect(Artisan::call('preview:seed-provider-payout-qa'))->toBe(0);
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-30 03:00:00','UTC'));
    $report = json_decode(Storage::disk('local')->get('qa/provider-payout-20261130.json'), true);
    expect($report['providers'])->toHaveCount(2);
    $ledger = app(BusinessWalletLedger::class);
    Role::findOrCreate('super_admin','web');
    $admin = User::factory()->create(['status'=>'active']); $admin->assignRole('super_admin');
    foreach ($report['providers'] as $i => $fixture) {
        // The preview seed has no real processor evidence and must not auto-release.
        expect($fixture['payout_id'])->toBeNull();
        $fixtureWallet = BusinessWallet::findOrFail($fixture['wallet_id']);
        walletStripePayoutEvidence($fixtureWallet, '2026-10-28 12:00:00 UTC', array_column($fixture['cases'],'payment_id'));
        $fixture['before_request']=$ledger->balances($fixtureWallet);
        $fixture['payout_id']=$ledger->requestMonthEnd($fixtureWallet)->id;
        $fixture['after_request']=$ledger->balances($fixtureWallet);
        // The assessed offline charge on QAR 100 is QAR 4, or AUD 1.60 at the fixture's 0.40 settlement rate.
        $amount = ($i === 0 ? 2800 : 5800) - 160;
        expect($fixture['before_request']['available_minor'])->toBe($amount)
            ->and($fixture['before_request']['on_hold_minor'])->toBe(3400)
            ->and($fixture['after_request']['awaiting_payout_minor'])->toBe($amount)
            ->and($fixture['after_request']['available_minor'])->toBe(0);
        $w = BusinessWallet::findOrFail($fixture['wallet_id']);
        $p = BusinessWalletPayout::findOrFail($fixture['payout_id']);
        expect($ledger->requestMonthEnd($w))->toBeNull();
        $url = '/api/admin/business-payouts/'.$p->id;
        $owner = User::findOrFail($fixture['owner_id']);
        $other = User::findOrFail($report['providers'][1-$i]['owner_id']);
        $this->actingAs($other)->getJson('/api/admin/business-wallets/'.$w->id.'/entries')->assertForbidden();
        $this->actingAs($owner)->postJson($url.'/paid',[])->assertForbidden();
        $review = $this->actingAs($admin)->getJson($url)->assertOk()->json('data');
        $query = '?report_version=2&listing_id='.$fixture['listing_id'];
        $summary = $this->getJson('/api/admin/payments/dashboard'.$query)->assertOk()->json('data.summary');
        expect($this->getJson('/api/admin/payments/analytics'.$query)->assertOk()->json('data.summary'))->toBe($summary);
        $totals = collect($summary)->firstWhere('currency','QAR');
        // The wallet deducts the assessment immediately. Payment totals include
        // the QAR 4 offline fee only once it has actually been collected.
        expect((int)$w->entries()->where('type','offline_fee')->sum('amount_minor'))->toBe(-160);
        expect((float)$totals['platform_fees'])->toBe($i === 0 ? 30.0 : 50.0)
            ->and((float)$totals['provider_received'])->toBe($i === 0 ? 155.0 : 230.0);
        foreach (Payment::where('financial_context->business_id',$fixture['business_id'])->where('source_type','wallet_fee')->get() as $charge) {
            foreach ([$owner,$admin] as $actor) {
                $detail=$this->actingAs($actor)->getJson('/api/admin/payments/'.$charge->id.'/details')->assertOk()->json('data');
                expect((int)$detail['payment']['booking_id'])->toBe((int)$charge->financial_context['wallet_booking_id']);
            }
        }
        $this->actingAs($admin);
        $w->update(['bank_details'=>['country'=>'AU','account'=>'99999999','holder'=>'Changed QA bank']]);
        expect($p->fresh()->bank_snapshot['account'])->not->toBe('99999999');
        $this->postJson($url.'/paid',['fingerprint'=>str_repeat('0',64),'confirmed'=>true])->assertConflict();
        $this->postJson($url.'/paid',['fingerprint'=>$review['fingerprint'],'confirmed'=>true,'notes'=>'QA simulated payout — no bank transfer'])->assertOk();
        $this->postJson($url.'/paid',['fingerprint'=>$review['fingerprint'],'confirmed'=>true])->assertConflict();
        $balances = $ledger->balances($w);
        expect($balances['balance_minor'])->toBe(3400)->and($balances['on_hold_minor'])->toBe(3400)
            ->and($balances['available_minor'])->toBe(0)->and($balances['awaiting_payout_minor'])->toBe(0)
            ->and($w->entries()->where('type','payout')->count())->toBe(1);
        $state = $this->actingAs($owner)->getJson('/api/admin/business-wallets/'.$w->id.'/entries?statement=1')->assertOk()->json('data');
        expect($state['balances'])->toBe($balances);
        $running = 0;
        foreach (array_reverse($state['entries']['data']) as $row) {
            $running += $row['amount_minor'];
            expect($row['balance_after_minor'])->toBe($running);
        }
        expect($running)->toBe(3400);
        // A refund after the bank payout must become debt, never consume another business's money.
        $otherWallet = BusinessWallet::findOrFail($report['providers'][1-$i]['wallet_id']);
        $otherBalance = $ledger->balances($otherWallet);
        $payment = Payment::findOrFail($fixture['cases'][0]['payment_id']);
        $refund = PaymentRefund::create(['source_payment_id'=>$payment->id, 'requested_by'=>$admin->id, 'charge_id'=>$payment->charge_id,
            'idempotency_key'=>'qa-late-'.$payment->id, 'amount_minor'=>10000, 'currency'=>'QAR', 'status'=>'succeeded',
            'requested_for'=>$i===0?'bookboll':'provider', 'reason'=>'requested_by_customer', 'payment_ids'=>[$payment->id], 'before'=>[]]);
        $payment->forceFill(['payment_refund_id'=>$refund->id])->saveQuietly();
        $ledger->refund($refund,'succeeded'); $ledger->refund($refund,'succeeded');
        expect($ledger->balances($w)['available_minor'])->toBe($i===0?-3600:-4000)
            ->and($ledger->balances($w)['on_hold_minor'])->toBe(3400)
            ->and($ledger->balances($otherWallet))->toBe($otherBalance);
    }
    expect(Artisan::call('preview:seed-provider-payout-qa'))->toBe(0)
        ->and(Business::where('username','like','qa-payout-%-20261130')->count())->toBe(2);
});

it('refuses provider payout fixtures outside the isolated workspace', function () {
    config(['preview.enabled'=>false,'preview.workspace'=>false]);
    expect(Artisan::call('preview:seed-provider-payout-qa'))->toBe(1)->and(Business::count())->toBe(0);
});
