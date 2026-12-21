<?php

use App\Models\Booking;
use App\Models\Business;
use App\Models\LoyaltyTier;
use App\Models\Listing;
use App\Models\Payment;
use App\Models\User;
use App\Models\Venue;
use App\Support\Capabilities;
use Database\Seeders\LoyaltyTierTableSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(LoyaltyTierTableSeeder::class);
    $tier = LoyaltyTier::where('slug','bronze')->value('id');
    foreach (['super_admin','provider_admin','provider_viewer'] as $name) {
        $role = Role::findOrCreate($name,'web');
        $permissions = Capabilities::roleMap()[$name];
        foreach ($permissions as $permission) Permission::findOrCreate($permission,'web');
        $role->syncPermissions($permissions);
    }
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->platform = User::factory()->create(['status'=>User::ACTIVE,'loyalty_tier_id'=>$tier]);
    $this->platform->assignRole('super_admin');
    $this->provider = User::factory()->create(['status'=>User::ACTIVE,'loyalty_tier_id'=>$tier]);
    $this->provider->assignRole('provider_admin');
    $this->business = Business::create(['owner_id'=>$this->provider->id,'name'=>'Report fixture business','username'=>'report-fixture','status'=>Business::STATUS_ACTIVE,'plan'=>'free']);
    $this->ownVenue = reportFixtureVenue('Owned fixture',null,null,'bookboll');
    $this->externalVenue = reportFixtureVenue('External fixture',$this->provider->id,$this->business->id,'provider');
});

function reportFixtureVenue($name,$owner,$business,$operator): Venue {
    $v = Venue::create(['name'=>$name,'status'=>Venue::ACTIVE,'maps_url'=>'https://maps.google.com/?q=0,0','owner_user_id'=>$owner,'currency_override'=>'QAR','min_advance_booking'=>0,'max_bookings_per_slot'=>1]);
    $v->forceFill(['operator_type'=>$operator,'business_id'=>$business])->save();
    return $v->fresh();
}
function reportFixtureBooking(Venue $v,User $customer,string $origin='bookboll_web'): Booking {
    return Booking::create(['user_id'=>$customer->id,'venue_id'=>$v->id,'date'=>'2026-11-10','start_time'=>'10:00','end_time'=>'11:00','subtotal'=>100,'total_price'=>100,'status'=>'confirmed','payment_status'=>'pending','payment_method'=>'deposit_remaining_on_arrival','origin'=>$origin,'commission_channel'=>'marketplace','commission_effective_pct'=>15]);
}
function reportFixturePayment(Booking $b,string $type,float $amount,string $method,string $status): Payment {
    // Tests report reads without sending payment notifications. Snapshot writer
    // itself is exercised separately below on a pending payment.
    return Payment::withoutEvents(fn()=>Payment::create(['booking_id'=>$b->id,'user_id'=>$b->user_id,'type'=>$type,'amount'=>$amount,'method'=>$method,'status'=>$status,'currency'=>'QAR','date'=>'2026-11-10','payment_id'=>'qa-'.uniqid(),'financial_context'=>$b->financial_context]));
}

function sharedCheckoutFixture($venue, $customer): array {
    $payments = [];
    foreach ([[25,100],[20,80]] as [$deposit,$balance]) {
        $b = reportFixtureBooking($venue,$customer);
        $p = reportFixturePayment($b,'deposit',$deposit,'online','paid');
        $p->forceFill(['charge_id'=>'ch_shared_checkout','payment_intent_id'=>'pi_shared_checkout'])->saveQuietly();
        $payments[] = $p;
        reportFixturePayment($b,'remaining',$balance,'cash','pending');
    }
    return $payments;
}

function reportFixtureListing(Venue $venue, string $name): Listing {
    return Listing::create(['name'=>$name,'venue_id'=>$venue->id,'base_price'=>100,'capacity'=>4,'slot_duration'=>1,'payment_options'=>['deposit_remaining_on_arrival']]);
}

it('shows Bookboll net earnings once per checkout and keeps external arrival money out of them', function () {
    $deposits=sharedCheckoutFixture($this->externalVenue,$this->provider);
    foreach($deposits as $p)$p->forceFill(['processing_cost'=>['status'=>'confirmed','payer'=>'bookboll','currency'=>'QAR','amount_minor'=>100,
        'settlement_currency'=>'AUD','settlement_payment_minor'=>(int)round($p->amount*40)]])->saveQuietly();
    $path='/api/admin/payments/dashboard?report_version=2&presentation=receipts&group_by=stripe';
    $rows=$this->actingAs($this->platform)->getJson($path)->assertOk()->json('data.payments.data');
    $online=collect($rows)->firstWhere('method','online');
    expect((float)$online['amount'])->toBe(45.0)->and((float)$online['bookboll_net_amount'])->toBe(43.0);
    expect((float)$online['bookboll_wallet_net_estimate']['amount'])->toBe(17.2);
    foreach(collect($rows)->where('method','cash') as $row)expect((float)$row['bookboll_net_amount'])->toBe(0.0);
    foreach($deposits as $p)$p->forceFill(['status'=>'refunded'])->saveQuietly();
    $online=collect($this->getJson($path)->assertOk()->json('data.payments.data'))->firstWhere('method','online');
    expect((float)$online['bookboll_net_amount'])->toBe(-2.0);
    expect((float)$online['bookboll_wallet_net_estimate']['amount'])->toBe(-0.8);
});

it('reports earned AUD fees from scoped allocations with their recorded conversions', function () {
    $fee = function ($currency, $amount, $status = 'paid', $date = '2026-11-10') {
        $booking = reportFixtureBooking($this->externalVenue, $this->provider);
        $payment = reportFixturePayment($booking, 'deposit', $amount, 'online', $status);
        $payment->forceFill(['currency'=>$currency, 'date'=>$date, 'paid_at'=>null])->saveQuietly();
        return $payment;
    };
    $fee('AUD', 10.36);
    $fee('AUD', 50, 'pending');
    $fee('AUD', 70, 'refunded');
    $fee('AUD', 90, 'paid', '2026-11-11');
    $fee('QAR', 20)->forceFill(['processing_cost'=>[
        'status'=>'confirmed', 'payer'=>'bookboll', 'currency'=>'QAR', 'amount_minor'=>90,
        'settlement_currency'=>'AUD', 'settlement_payment_minor'=>810,
    ]])->saveQuietly();
    $fee('QAR', 40);
    $full = reportFixturePayment(reportFixtureBooking($this->externalVenue, $this->provider), 'full', 100, 'online', 'paid');
    $full->forceFill([
        'financial_context'=>array_merge($full->financial_context ?? [], ['net_fee_minor'=>1000]),
        'processing_cost'=>['status'=>'confirmed', 'payer'=>'provider', 'currency'=>'QAR', 'amount_minor'=>150,
            'settlement_currency'=>'AUD', 'settlement_payment_minor'=>4001, 'settlement_bookboll_fee_minor'=>401],
    ])->saveQuietly();
    foreach (['platform'=>1000, 'venue'=>9000] as $bucket=>$minor) {
        $full->ownedAllocations()->create(['bucket'=>$bucket, 'amount_minor'=>$minor, 'currency'=>'QAR',
            'fee_rate'=>10, 'basis'=>'provider_booking_quote']);
    }

    $path = '/api/admin/payments/analytics?presentation=fees&from_date=2026-11-10&to_date=2026-11-10';
    $this->actingAs($this->platform)->getJson($path)->assertOk()
        ->assertJsonPath('data.platform_fees_aud', ['amount_minor'=>2247, 'missing_count'=>1]);
    $home = '/api/admin/dashboard/analytics/home?section=fees';
    $this->getJson($home.'&from_date=2026-11-10&to_date=2026-11-10')->assertOk()
        ->assertJsonPath('data.platform_fees_aud', ['amount_minor'=>2247, 'missing_count'=>1])
        ->assertJsonMissingPath('data.fees');
    $this->getJson($home.'&from_date=2026-11-01&to_date=2026-11-01')->assertOk()
        ->assertJsonPath('data.platform_fees_aud', ['amount_minor'=>0, 'missing_count'=>0]);
    $this->getJson($path.'&currency=AUD')->assertOk()
        ->assertJsonPath('data.platform_fees_aud', ['amount_minor'=>1036, 'missing_count'=>0]);
    $this->getJson($path.'&currency=QAR&amount_min=30')->assertOk()
        ->assertJsonPath('data.platform_fees_aud', ['amount_minor'=>null, 'missing_count'=>1]);
    $this->getJson($path.'&status=pending')->assertOk()
        ->assertJsonPath('data.platform_fees_aud', ['amount_minor'=>0, 'missing_count'=>0]);
    $this->getJson('/api/admin/payments/analytics?presentation=receipts')->assertOk()
        ->assertJsonMissingPath('data.platform_fees_aud');
    $this->actingAs($this->provider)->getJson($path)->assertForbidden();
    $this->getJson($home)->assertForbidden();
    $this->getJson('/api/admin/payments/analytics?presentation=payments')->assertOk()
        ->assertJsonMissingPath('data.platform_fees_aud');
});

it('caches derived report views without changing totals grouping or actor scope', function () {
    sharedCheckoutFixture($this->externalVenue, $this->provider);
    $own = reportFixtureBooking($this->ownVenue, $this->platform);
    reportFixturePayment($own, 'full', 75, 'online', 'refunded');
    $context = ['program_id'=>17,'member_id'=>42,'membership_title'=>'Cache membership',
        'venue_id'=>$this->externalVenue->id,'business_id'=>$this->business->id,'operator'=>'provider',
        'channel'=>'dashboard','fee_rate'=>10,'wallet_version'=>2,'currency'=>'QAR'];
    Payment::withoutEvents(fn()=>Payment::create(['payment_id'=>'MEM-cache','source_type'=>'membership',
        'type'=>'full','amount'=>100,'currency'=>'QAR','method'=>'online','status'=>'paid','date'=>'2026-11-10',
        'user_id'=>$this->provider->id,'financial_context'=>$context]));
    $this->freezeTime();
    // Exercise caching inside this test's rollback wrapper. Production transaction
    // bypass and after-commit invalidation are verified in PaymentReportCacheTest.
    $manager = \Illuminate\Support\Facades\DB::getFacadeRoot();
    $proxy = \Mockery::mock($manager)->makePartial();
    $proxy->shouldReceive('transactionLevel')->andReturn(0);
    \Illuminate\Support\Facades\DB::swap($proxy);
    try {
        $service = app(\App\Services\PaymentReportService::class);
        foreach ([$this->platform,$this->provider] as $actor) {
            $this->actingAs($actor);
            foreach (['stripe','allocation'] as $group) {
                $request = \Illuminate\Http\Request::create('/api/admin/payments/dashboard','GET',[
                    'report_version'=>2,'group_by'=>$group,'presentation'=>'payments','records_per_page'=>2]);
                $request->setUserResolver(fn()=>$actor);
                $uncached = clone $request;
                $uncached->attributes = clone $request->attributes;
                $uncached->attributes->set('payment_report_building',true);
                \Illuminate\Support\Facades\Cache::flush();
                $expected = $service->dashboard($uncached)->getData(true)['data'];
                $built = $service->dashboard($request)->getData(true)['data'];
                $cached = $service->dashboard($request)->getData(true)['data'];
                expect($built)->toBe($expected)->and($cached)->toBe($expected);
            }
        }
    } finally {
        \Illuminate\Support\Facades\DB::swap($manager);
        \Illuminate\Support\Facades\Cache::flush();
    }
});

it('filters membership sales by purpose, program and sales channel on both dashboards', function () {
    sharedCheckoutFixture($this->externalVenue, $this->provider);
    $context = ['program_id'=>17, 'member_id'=>42, 'membership_title'=>'Junior academy', 'member_name'=>'Test member',
        'venue_id'=>$this->externalVenue->id, 'business_id'=>$this->business->id, 'operator'=>'provider',
        'channel'=>'dashboard', 'fee_rate'=>10, 'wallet_version'=>2, 'currency'=>'QAR'];
    $sale = Payment::withoutEvents(fn () => Payment::create(['payment_id'=>'MEM-qa', 'source_type'=>'membership', 'type'=>'full',
        'amount'=>100, 'currency'=>'QAR', 'method'=>'online', 'status'=>'paid', 'date'=>'2026-11-10',
        'user_id'=>$this->provider->id, 'financial_context'=>$context]));
    foreach (['platform'=>1000, 'venue'=>9000] as $bucket=>$minor) {
        $sale->ownedAllocations()->create(['bucket'=>$bucket,'amount_minor'=>$minor,'currency'=>'QAR','fee_rate'=>10,'basis'=>'membership_sale']);
    }
    $legacy = Payment::withoutEvents(fn () => Payment::create(['payment_id'=>'sub-e-qa', 'source_type'=>'subscription',
        'type'=>'subscription_earning','amount'=>40,'currency'=>'QAR','method'=>'online','status'=>'paid','date'=>'2026-11-10',
        'user_id'=>$this->provider->id, 'financial_context'=>['business_id'=>$this->business->id]]));
    $url = '/api/admin/payments/dashboard?report_version=2&group_by=stripe&presentation=payments';
    foreach ([$this->platform, $this->provider] as $actor) {
        $this->actingAs($actor);
        $data = $this->getJson($url.'&source=subscription&program_id=17&channel=dashboard&search=academy')->assertOk()->json('data');
        $presentation = $actor->is($this->platform) ? 'receipts' : 'payments';
        $criteria = '?report_version=2&source=subscription&program_id=17&amount_min=95&status=paid&presentation='.$presentation;
        $register = $this->getJson('/api/admin/payments/dashboard'.$criteria)->assertOk()->json('data');
        $analytics = $this->getJson('/api/admin/payments/analytics'.$criteria)->assertOk()->json('data');
        expect($analytics['summary'])->toEqual($register['summary'])
            ->and($analytics['filter_options'])->toEqual($register['filter_options'])
            ->and($analytics['analytics']['purposes'])->toHaveCount(1)
            ->and($analytics['analytics']['purposes'][0]['key'])->toBe('subscription')
            ->and((float)$analytics['analytics']['purposes'][0]['summary'][0]['collected_sales'])->toBe(100.0);
        $rows = collect($data['payments']['data']);
        expect($rows)->toHaveCount($actor->is($this->platform) ? 2 : 1)
            ->and($rows->pluck('source')->unique()->all())->toBe(['subscription'])
            ->and($rows->first()['member_id'])->toEqual(42)
            ->and($data['filter_options']['programs'][0]['label'])->toBe('Junior academy')
            ->and((float) $data['summary'][0]['provider_received_online'])->toBe(90.0);
        $this->getJson($url.'&program_id=17&sales_origin=dashboard_unspecified&allocation_type=membership_online_share')
            ->assertOk()->assertJsonPath('data.payments.total', 1);
        foreach (['source=venue&program_id=17', 'source=subscription&channel=site', 'program_id=88', 'program_id=17&sales_origin=marketplace', 'program_id=17&allocation_type=booking_online_share'] as $mismatch) {
            $this->getJson($url.'&'.$mismatch)->assertOk()->assertJsonPath('data.payments.total', 0);
        }
        $old = $this->getJson($url.'&source=subscription&search=sub-e-qa')->assertOk()->json('data.payments.data.0');
        expect($old['source'])->toBe('subscription')->and($old['member_id'])->toBeNull();
        $detail = $this->getJson('/api/admin/payments/'.$sale->id.'/details')->assertOk()->json('data.payment');
        expect($detail['program_id'])->toBe('17')->and($detail['membership_name'])->toBe('Junior academy');
        $this->getJson('/api/admin/payments/'.$sale->id.'/details?share=provider')->assertOk()
            ->assertJsonPath('data.payment.category','provider_online')->assertJsonPath('data.provider_share_view',true)
            ->assertJsonPath('data.provider_payment.amount',100)->assertJsonPath('data.provider_payment.fee_amount',10)
            ->assertJsonPath('data.provider_payment.net_amount',90);
    }
    $this->actingAs($this->platform)->getJson($url.'&scope=provider&source=subscription&channel=dashboard')
        ->assertOk()->assertJsonPath('data.payments.total', 1)->assertJsonPath('data.payments.data.0.category', 'provider_online');
    $receiptUrl = '/api/admin/payments/dashboard?report_version=2&presentation=receipts&program_id=17';
    $feeUrl = '/api/admin/payments/dashboard?report_version=2&presentation=fees&program_id=17';
    $this->getJson($receiptUrl.'&amount_min=99&allocation_type=membership_online_share')->assertOk()
        ->assertJsonPath('data.payments.total',1)->assertJsonPath('data.payments.data.0.amount',100)
        ->assertJsonCount(2,'data.payments.data.0.allocations')->assertJsonPath('data.summary.0.total_sales',100);
    $this->getJson($receiptUrl.'&amount_max=90')->assertOk()->assertJsonPath('data.payments.total',0);
    $this->getJson($feeUrl)->assertOk()->assertJsonPath('data.payments.total',1)
        ->assertJsonPath('data.payments.data.0.category','provider_membership_fee');
    $feeAnalytics = '/api/admin/payments/analytics?presentation=fees&program_id=17&fee_rate=10';
    $this->getJson($feeAnalytics)->assertOk()->assertJsonPath('data.summary.0.earned_fees',10)
        ->assertJsonPath('data.summary.0.fee_records',1)->assertJsonPath('data.summary.0.pending_fees',0)
        ->assertJsonPath('data.analytics.fee_types.0.key','membership_platform_fee')
        ->assertJsonPath('data.analytics.fee_types.0.summary.0.earned_fees',10);
    $this->getJson($feeAnalytics.'&status=pending')->assertOk()->assertJsonCount(0,'data.summary');
    $this->getJson('/api/admin/payments/'.$sale->id.'/details')->assertOk()
        ->assertJsonPath('data.checkout_payment.amount',100)->assertJsonCount(2,'data.checkout_payment.allocations');
    $this->actingAs($this->provider)->getJson($feeUrl)->assertForbidden();
    $this->getJson($feeAnalytics)->assertForbidden();
    $this->actingAs($this->platform);
    // A second instalment keeps its own receipt even with identical member, price and program.
    $next = $sale->replicate()->forceFill(['payment_id'=>'MEM-qa-next','date'=>'2026-12-10']);
    $next->saveQuietly();
    foreach ($sale->ownedAllocations as $allocation) $next->ownedAllocations()->create($allocation->only('bucket','amount_minor','currency','fee_rate','basis'));
    $this->getJson($receiptUrl)->assertOk()->assertJsonPath('data.payments.total',2)->assertJsonPath('data.summary.0.total_sales',200);
    $this->getJson($feeUrl)->assertOk()->assertJsonPath('data.payments.total',2);
    foreach (['platform_dashboard','provider_dashboard'] as $origin) {
        $sale->update(['financial_context'=>array_merge($context, ['dashboard_origin'=>$origin])]);
        $this->getJson($url.'&refresh=1&program_id=17&sales_origin='.$origin.'&allocation_type=provider_membership_fee')
            ->assertOk()->assertJsonPath('data.payments.total', 1)->assertJsonPath('data.payments.data.0.sales_origin', $origin);
    }
});

it('counts grouped customer payments by outcome within the selected business and currency', function () {
    $deposits=sharedCheckoutFixture($this->externalVenue,$this->provider);
    $deposits[1]->forceFill(['status'=>'refunded'])->saveQuietly();
    $staff=reportFixtureBooking($this->externalVenue,$this->provider,'manual_admin');
    reportFixturePayment($staff,'full',32.78,'cash','paid');
    $own=reportFixtureBooking($this->ownVenue,$this->platform,'manual_admin');
    reportFixturePayment($own,'full',50,'cash','paid')->forceFill(['currency'=>'AUD'])->saveQuietly();
    $url='/api/admin/payments/analytics?presentation=';
    $platform=$this->actingAs($this->platform)->getJson($url.'receipts')->assertOk()->json('data.customer_payment_outcomes');
    expect($platform['QAR']['outcomes']['paid'])->toBe(['count'=>2, 'amount'=>57.78])
        ->and($platform['QAR']['outcomes']['refunded'])->toBe(['count'=>1, 'amount'=>20])
        ->and($platform['QAR']['outcomes']['pending'])->toBe(['count'=>2, 'amount'=>180])
        ->and($platform['QAR']['refund_origins']['unrecorded'])->toBe(['count'=>1, 'amount'=>20])
        ->and($platform['AUD']['outcomes']['paid'])->toBe(['count'=>1, 'amount'=>50]);
    $scoped=$this->actingAs($this->provider)->getJson($url.'payments&method=cash')->assertOk()->json('data.customer_payment_outcomes');
    expect($scoped)->not->toHaveKey('AUD')
        ->and($scoped['QAR']['outcomes']['paid'])->toBe(['count'=>1, 'amount'=>32.78])
        ->and($scoped['QAR']['outcomes']['pending'])->toBe(['count'=>2,'amount'=>180])
        ->and($scoped['QAR']['outcomes'])->not->toHaveKey('refunded');
});

it('keeps payment analytics identical to the ledger including paid staff bookings and every breakdown', function () {
    sharedCheckoutFixture($this->externalVenue,$this->provider);
    $staff=reportFixtureBooking($this->externalVenue,$this->provider,'manual_admin');
    reportFixturePayment($staff,'full',300,'cash','paid');
    $pending=reportFixtureBooking($this->externalVenue,$this->provider,'manual_admin');
    reportFixturePayment($pending,'full',40,'cash','pending');
    $own=reportFixtureBooking($this->ownVenue,$this->platform,'manual_admin');
    reportFixturePayment($own,'full',70,'cash','paid');
    $refunded=reportFixtureBooking($this->externalVenue,$this->provider,'manual_admin');
    reportFixturePayment($refunded,'full',9,'cash','refunded');
    $pkr=reportFixtureBooking($this->externalVenue,$this->provider,'manual_admin');
    reportFixturePayment($pkr,'full',50,'credit_card','paid')->forceFill(['currency'=>'PKR'])->saveQuietly();
    $this->actingAs($this->platform);
    $ledger=$this->getJson('/api/admin/payments/dashboard?report_version=2&group_by=stripe&records_per_page=1')->assertOk()->json('data');
    $report=$this->getJson('/api/admin/payments/analytics')->assertOk()->json('data');
    expect($report['summary'])->toBe($ledger['summary']);
    expect($report['filter_options'])->toBe($ledger['filter_options']);
    expect($report['payments']['data'])->toBe([]);
    $qar=collect($report['summary'])->firstWhere('currency','QAR');
    expect($qar['total_sales'])->toEqual(635)->and($qar['bookboll_received'])->toEqual(115)
        ->and($qar['provider_total_sales'])->toEqual(565)->and($qar['provider_sales'])->toEqual(225)
        ->and($qar['provider_received'])->toEqual(300)->and($qar['provider_manual'])->toEqual(300)
        ->and($qar['provider_pending'])->toEqual(220)->and($qar['platform_fees'])->toEqual(45);
    foreach (['timeline','channels','methods','venues'] as $group) {
        foreach ($report['summary'] as $currency) foreach ($currency as $key=>$amount) {
            if ($key === 'currency') continue;
            $sum=collect($report['analytics'][$group])->sum(fn ($bucket) => collect($bucket['summary'])->firstWhere('currency',$currency['currency'])[$key] ?? 0);
            expect($sum)->toEqual($amount,"$group / {$currency['currency']} / $key");
        }
    }
    $admin=collect($report['analytics']['channels'])->firstWhere('key','admin');
    foreach ($admin['summary'] as $row) expect($row['platform_fees'])->toEqual(0);
    $card=collect($report['analytics']['methods'])->firstWhere('key','card');
    expect($card['summary'][0]['provider_received'])->toEqual(50);
});

it('uses the ledger filters and permissions for payment analytics without leaking other businesses', function () {
    sharedCheckoutFixture($this->externalVenue,$this->provider);
    $staff=reportFixtureBooking($this->externalVenue,$this->provider,'manual_admin');
    reportFixturePayment($staff,'full',300,'cash','paid');
    $own=reportFixtureBooking($this->ownVenue,$this->platform,'manual_admin');
    reportFixturePayment($own,'full',70,'cash','paid');
    $this->actingAs($this->platform);
    foreach (['status=paid','channel=admin','method=online','business_id=bookboll','business_id='.$this->business->id,'location_id='.$this->externalVenue->id,'from_date=2026-11-10&to_date=2026-11-10','from_date=2026-10-01&to_date=2026-10-31'] as $filter) {
        $ledger=$this->getJson('/api/admin/payments/dashboard?report_version=2&'.$filter)->assertOk()->json('data.summary');
        $this->getJson('/api/admin/payments/analytics?'.$filter)->assertOk()->assertJsonPath('data.summary',$ledger);
    }
    $provider=$this->actingAs($this->provider)->getJson('/api/admin/payments/analytics')->assertOk()
        ->assertJsonPath('data.perspective','provider')->assertJsonPath('data.summary.0.total_sales',525)
        ->assertJsonPath('data.summary.0.provider_received',300)->json('data');
    expect(array_column($provider['analytics']['venues'],'key'))->toBe([(string)$this->externalVenue->id]);
    $this->getJson('/api/admin/payments/analytics?business_id=bookboll')->assertOk()->assertJsonPath('data.summary',[]);
    $this->getJson('/api/admin/payments/analytics?from_date=2026-11-11&to_date=2026-11-01')->assertUnprocessable();
    $viewer=User::factory()->create(['status'=>User::ACTIVE,'provider_id'=>$this->provider->id,
        'loyalty_tier_id'=>$this->provider->loyalty_tier_id]);
    $viewer->assignRole('provider_viewer');
    \App\Models\BusinessMembership::create(['business_id'=>$this->business->id,'user_id'=>$viewer->id,
        'role'=>'provider_viewer','scope'=>'all','status'=>'active']);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    // A scoped viewer can read the report but cannot export or share documents.
    $this->actingAs($viewer->fresh())->getJson('/api/admin/payments/analytics')->assertOk()
        ->assertJsonPath('data.summary.0.total_sales',525);
    $this->getJson('/api/admin/payments/analytics?export=1')->assertForbidden();
    $this->postJson('/api/admin/payments/1/invoice/document',['action'=>'link'])->assertForbidden();
});

it('zero fills daily and monthly payment trends while preserving separate currencies', function () {
    $booking=reportFixtureBooking($this->ownVenue,$this->platform,'manual_admin');
    reportFixturePayment($booking,'full',70,'cash','paid');
    $this->actingAs($this->platform);
    $daily=$this->getJson('/api/admin/payments/analytics?from_date=2026-11-09&to_date=2026-11-11')->assertOk()->json('data.analytics');
    expect($daily['grain'])->toBe('day')->and(array_column($daily['timeline'],'key'))->toBe(['2026-11-09','2026-11-10','2026-11-11']);
    expect($daily['timeline'][0]['summary'])->toBe([])->and($daily['timeline'][1]['summary'][0]['bookboll_received'])->toEqual(70);
    $monthly=$this->getJson('/api/admin/payments/analytics?from_date=2026-01-01&to_date=2026-12-31')->assertOk()->json('data.analytics');
    expect($monthly['grain'])->toBe('month')->and($monthly['timeline'])->toHaveCount(12);
    expect($monthly['timeline'][10]['summary'][0]['bookboll_received'])->toEqual(70);
});

it('filters listings across checkout allocations with stable scoped choices and totals', function () {
    $payments=sharedCheckoutFixture($this->externalVenue,$this->provider);
    $first=reportFixtureListing($this->externalVenue,'Court One');
    $second=reportFixtureListing($this->externalVenue,'Court Two');
    $private=reportFixtureListing($this->ownVenue,'Private Owned Court');
    foreach ([$first,$second] as $i=>$listing) $payments[$i]->booking->forceFill(['listing_id'=>$listing->id])->saveQuietly();
    $own=reportFixtureBooking($this->ownVenue,$this->platform,'manual_admin');
    $own->forceFill(['listing_id'=>$private->id])->saveQuietly();
    reportFixturePayment($own,'full',70,'cash','paid');
    $url='/api/admin/payments/dashboard?report_version=2&group_by=stripe';
    $all=$this->actingAs($this->platform)->getJson($url.'&records_per_page=1')->assertOk()
        ->assertJsonPath('data.summary.0.total_sales',295);
    $filtered=$this->getJson($url.'&listing_id='.$first->id.'&location_id='.$this->externalVenue->id)->assertOk()
        ->assertJsonPath('data.payments.total',2)->assertJsonPath('data.payments.allocation_total',2)
        ->assertJsonPath('data.summary.0.total_sales',125)->assertJsonPath('data.summary.0.platform_fees',25)
        ->assertJsonPath('data.summary.0.provider_pending',100);
    expect($filtered->json('data.filter_options'))->toBe($all->json('data.filter_options'));
    foreach ($filtered->json('data.payments.data') as $group) {
        expect($group['partial'])->toBe($group['kind']==='online')->and($group['booking_count'])->toBe(1);
    }
    $this->getJson($url.'&listing_id='.$first->id.','.$second->id)->assertOk()
        ->assertJsonPath('data.summary.0.total_sales',225)->assertJsonPath('data.payments.total',3);
    $this->getJson($url.'&listing_id='.$first->id.'&location_id='.$this->ownVenue->id)->assertOk()
        ->assertJsonPath('data.payments.total',0)->assertJsonPath('data.summary',[]);
    $provider=$this->actingAs($this->provider)->getJson($url)->assertOk()->assertJsonPath('data.summary.0.total_sales',225);
    expect(collect($provider->json('data.filter_options.listings'))->pluck('value')->sort()->values()->all())
        ->toBe([(string)$first->id,(string)$second->id]);
    expect($provider->json('data.filter_options.listings.0.venue_id'))->toBe((string)$this->externalVenue->id);
    $this->getJson($url.'&listing_id='.$private->id)->assertOk()->assertJsonPath('data.payments.total',0);
});

it('offers owned venues as a business filter without treating external fees as owned revenue', function () {
    $own=reportFixtureBooking($this->ownVenue,$this->platform,'manual_admin');
    reportFixturePayment($own,'full',70,'cash','paid');
    sharedCheckoutFixture($this->externalVenue,$this->provider);
    // Current ownership must not change the historical ownership filter.
    $this->ownVenue->forceFill(['operator_type'=>'provider','business_id'=>$this->business->id,'owner_user_id'=>$this->provider->id])->saveQuietly();
    $base='/api/admin/payments/dashboard?report_version=2';
    $this->actingAs($this->platform)->getJson($base.'&business_id=bookboll')->assertOk()
        ->assertJsonPath('data.payments.total',1)->assertJsonPath('data.summary.0.total_sales',70)
        ->assertJsonPath('data.filter_options.businesses.0.value','bookboll');
    $this->getJson($base.'&business_id='.$this->business->id)->assertOk()->assertJsonPath('data.payments.total',4)
        ->assertJsonPath('data.summary.0.total_sales',225)->assertJsonPath('data.summary.0.platform_fees',45);
    $this->getJson($base.'&business_id=bookboll,'.$this->business->id)->assertOk()
        ->assertJsonPath('data.summary.0.total_sales',295)->assertJsonPath('data.payments.total',5);
    $provider=$this->actingAs($this->provider)->getJson($base)->assertOk();
    expect(collect($provider->json('data.filter_options.businesses'))->pluck('value')->all())->not->toContain('bookboll');
    $this->getJson($base.'&business_id=bookboll')->assertOk()->assertJsonPath('data.payments.total',0);
});

it('shows one online payment and separate arrival records for each booking before pagination', function () {
    $payments=sharedCheckoutFixture($this->externalVenue,$this->provider);
    $this->actingAs($this->platform);
    $base='/api/admin/payments/dashboard?report_version=2&group_by=stripe&sort=amount&sort_dir=asc&records_per_page=1';
    $first=$this->getJson($base)->assertOk()->assertJsonPath('data.payments.total',3)
        ->assertJsonPath('data.payments.allocation_total',4)->assertJsonPath('data.summary.0.bookboll_received',45);
    $online=$first->json('data.payments.data.0');
    expect($online['row_kind'])->toBe('online_group')->and($online['amount'])->toEqual(45)->and($online['booking_count'])->toBe(2);
    $second=$this->getJson($base.'&page=2')->assertOk()->json('data.payments.data.0');
    $third=$this->getJson($base.'&page=3')->assertOk()->json('data.payments.data.0');
    expect($second['amount'])->toEqual(80)->and($third['amount'])->toEqual(100)
        ->and($second['booking_count'])->toBe(1)->and($third['booking_count'])->toBe(1)
        ->and($second['payment_id'])->not->toBe($third['payment_id']);
    $flat=$this->getJson('/api/admin/payments/dashboard?report_version=2&group_by=allocation')->assertOk();
    expect($flat->json('data.payments.total'))->toBe(4)->and($flat->json('data.summary'))->toBe($first->json('data.summary'));
    $this->getJson('/api/admin/payments/'.$payments[0]->id.'/details')->assertOk()->assertJsonPath('data.online_group.amount',45);
    $this->getJson('/api/admin/payments/'.$second['anchor']['id'].'/details')->assertOk()
        ->assertJsonPath('data.checkout_payment.amount',80)->assertJsonPath('data.checkout_payment.booking_count',1);
});

it('collects only the selected booking with an idempotent collection audit', function () {
    sharedCheckoutFixture($this->externalVenue,$this->provider);
    $balance=Payment::where('type','remaining')->first();$base='/api/admin/payments/'.$balance->id;
    $this->actingAs($this->platform)->getJson($base.'/collection-preview')->assertForbidden();
    $this->actingAs($this->provider);
    $review=$this->getJson($base.'/collection-preview')->assertOk()->assertJsonPath('data.amount',100)->assertJsonPath('data.booking_count',1)->json('data');
    $body=['fingerprint'=>$review['fingerprint'],'method'=>'cash'];
    $this->postJson($base.'/collect-checkout',$body)->assertOk()->assertJsonPath('data.already_recorded',false);
    $this->postJson($base.'/collect-checkout',$body)->assertOk()->assertJsonPath('data.already_recorded',true);
    expect(Payment::where('type','remaining')->where('status','paid')->count())->toBe(1)
        ->and(Payment::where('type','remaining')->where('status','pending')->count())->toBe(1);
    $this->assertDatabaseCount('checkout_payment_collections',1);
    $this->getJson($base.'/details')->assertOk()->assertJsonCount(1,'data.collections')->assertJsonPath('data.collections.0.recorded_by',$this->provider->name);
    $this->getJson('/api/admin/payments/dashboard?report_version=2&group_by=stripe&method=cash')->assertOk()
        ->assertJsonPath('data.payments.total',2)->assertJsonPath('data.summary.0.provider_received',100)->assertJsonPath('data.summary.0.provider_pending',80);
});

it('rolls back the selected collection if receipt recording fails', function () {
    sharedCheckoutFixture($this->externalVenue,$this->provider);
    $balance=Payment::where('type','remaining')->first();$base='/api/admin/payments/'.$balance->id;
    $this->actingAs($this->provider);$review=$this->getJson($base.'/collection-preview')->assertOk()->json('data');
    $mock=\Mockery::mock(\App\Services\BookingService::class);
    $mock->shouldReceive('dashboardCollect')->once()->andReturn(sendError('Collection changed',[],409));
    app()->instance(\App\Services\BookingService::class,$mock);
    $this->postJson($base.'/collect-checkout',['fingerprint'=>$review['fingerprint'],'method'=>'cash'])->assertStatus(409);
    expect(Payment::where('type','remaining')->where('status','pending')->count())->toBe(2);
    $this->assertDatabaseCount('checkout_payment_collections',0);
});

it('keeps other booking collections independent and rejects a cancelled booking review', function () {
    sharedCheckoutFixture($this->externalVenue,$this->provider);$balances=Payment::where('type','remaining')->orderBy('id')->get();
    $this->actingAs($this->provider);$base='/api/admin/payments/'.$balances[1]->id;
    $old=$this->getJson($base.'/collection-preview')->assertOk()->json('data.fingerprint');
    $balances[0]->forceFill(['status'=>'paid'])->saveQuietly();
    $review=$this->getJson($base.'/collection-preview')->assertOk()->assertJsonPath('data.amount',80)->json('data');
    expect($review['fingerprint'])->toBe($old);
    $balances[1]->booking->forceFill(['status'=>'cancelled'])->saveQuietly();
    $this->postJson($base.'/collect-checkout',['fingerprint'=>$review['fingerprint'],'method'=>'cash'])->assertStatus(409);
    expect($balances[1]->fresh()->status)->toBe('pending');
});

it('keeps arrival balances separate across bookings and operators', function () {
    sharedCheckoutFixture($this->externalVenue,$this->provider);
    $other=reportFixtureBooking($this->ownVenue,$this->provider);$p=reportFixturePayment($other,'deposit',10,'online','paid');
    $p->forceFill(['charge_id'=>'ch_shared_checkout','payment_intent_id'=>'pi_shared_checkout'])->saveQuietly();
    reportFixturePayment($other,'remaining',40,'cash','pending');
    $rows=$this->actingAs($this->platform)->getJson('/api/admin/payments/dashboard?report_version=2&group_by=stripe&method=cash')
        ->assertOk()->assertJsonPath('data.payments.total',3)->json('data.payments.data');
    expect(collect($rows)->pluck('amount')->sort()->values()->all())->toEqual([40,80,100]);
});

it('stamps new checkout slots with one stable reference before Stripe confirmation', function () {
    $payments=sharedCheckoutFixture($this->externalVenue,$this->provider);
    $bookings=Booking::whereIn('id',array_map(fn ($p)=>$p->booking_id,$payments))->get();
    $reference=\App\Support\CheckoutReference::stamp($bookings);
    expect($bookings->map(fn ($b)=>$b->fresh()->checkout_reference)->unique()->all())->toBe([$reference]);
    foreach ($payments as $p) $p->forceFill(['charge_id'=>null,'payment_intent_id'=>null])->saveQuietly();
    $path='/api/admin/payments/dashboard?report_version=2&group_by=stripe&method=online';
    $before=$this->actingAs($this->platform)->getJson($path)->assertOk()->assertJsonPath('data.payments.total',1)->json('data.payments.data.0');
    foreach ($payments as $p) $p->forceFill(['charge_id'=>'ch_later','payment_intent_id'=>'pi_later'])->saveQuietly();
    $after=$this->getJson($path)->assertOk()->json('data.payments.data.0');
    expect($after['payment_id'])->toBe($before['payment_id'])->and($after['checkout_reference'])->toBe($reference);
});

it('labels a filtered part of a shared payment and does not add unmatched fees into its total', function () {
    $payments=sharedCheckoutFixture($this->externalVenue,$this->provider);
    $this->actingAs($this->platform)->getJson('/api/admin/payments/dashboard?report_version=2&group_by=stripe&search='.$payments[0]->payment_id)
        ->assertOk()->assertJsonPath('data.payments.total',1)->assertJsonPath('data.payments.allocation_total',1)
        ->assertJsonPath('data.payments.data.0.partial',true)->assertJsonPath('data.payments.data.0.amount',25)
        ->assertJsonPath('data.payments.data.0.booking_count',1)->assertJsonPath('data.payments.data.0.can_request_refund',false)
        ->assertJsonPath('data.summary.0.platform_fees',25);
});

it('keeps short payment references consistent across search filters details and independent collections', function () {
    $payments=sharedCheckoutFixture($this->externalVenue,$this->provider);
    $path='/api/admin/payments/dashboard?report_version=2&group_by=stripe';
    $reference='PAY-'.str_pad((string)$payments[0]->id,6,'0',STR_PAD_LEFT);
    $this->actingAs($this->platform);
    $this->getJson($path.'&search='.$reference)->assertOk()->assertJsonPath('data.payments.total',1)
        ->assertJsonPath('data.payments.data.0.display_reference',$reference)->assertJsonPath('data.payments.data.0.amount',45);
    $this->getJson($path.'&method=online&booking_id='.$payments[1]->booking_id)->assertOk()
        ->assertJsonPath('data.payments.data.0.display_reference',$reference)->assertJsonPath('data.payments.data.0.booking_count',1);
    $this->getJson('/api/admin/payments/'.$payments[1]->id.'/details')->assertOk()
        ->assertJsonPath('data.checkout_payment.display_reference',$reference);
    $this->getJson($path.'&search='.$payments[1]->payment_id)->assertOk()->assertJsonPath('data.payments.total',1);
    $arrivals=Payment::where('type','remaining')->orderBy('id')->get();
    foreach ($arrivals as $arrival) {
        $short='PAY-'.str_pad((string)$arrival->id,6,'0',STR_PAD_LEFT);
        $this->actingAs($this->provider)->getJson($path.'&search='.$short)->assertOk()
            ->assertJsonPath('data.payments.total',1)->assertJsonPath('data.payments.data.0.display_reference',$short)
            ->assertJsonPath('data.payments.data.0.booking_count',1);
        $this->getJson('/api/admin/payments/'.$arrival->id.'/details')->assertOk()
            ->assertJsonPath('data.provider_payment.display_reference',$short);
    }
});

it('uses the referenced receipt creation time and booking contact across payment views', function () {
    [$first, $second] = sharedCheckoutFixture($this->externalVenue, $this->provider);
    $first->forceFill(['created_at'=>'2026-10-31 23:58:07'])->saveQuietly();
    $second->forceFill(['created_at'=>'2026-11-01 09:01:02'])->saveQuietly();
    $expected = '2026-10-31T23:58:07+03:00';
    $base = '/api/admin/payments/dashboard?report_version=2&group_by=stripe&method=online&booking_id='.$second->booking_id;
    $this->actingAs($this->platform)->getJson($base.'&presentation=receipts')->assertOk()
        ->assertJsonPath('data.payments.data.0.created_at', $expected)
        ->assertJsonPath('data.payments.data.0.payment_date', '2026-11-10');
    foreach ([$this->platform, $this->provider] as $actor) {
        $this->actingAs($actor)->getJson('/api/admin/payments/'.$second->id.'/details')->assertOk()
            ->assertJsonPath('data.checkout_payment.created_at', $expected)
            ->assertJsonCount(1,'data.booking_contacts')
            ->assertJsonPath('data.booking_contacts.0.email',$this->provider->email)
            ->assertJsonPath('data.booking_contacts.0.booking_customer_id',$this->provider->id)
            ->assertJsonPath('data.booking_contacts.0.customer_id',null);
        $this->getJson('/api/admin/bookings/'.$first->booking_id.'/crm')->assertOk()
            ->assertJsonPath('data.customer_contact.booking_customer_id',$this->provider->id);
    }
});

it('links a wallet booking fee to the booked customer even when the fee is charged to the owner', function () {
    $guest = User::factory()->create(['status'=>User::ACTIVE,'loyalty_tier_id'=>$this->provider->loyalty_tier_id]);
    $booking = reportFixtureBooking($this->externalVenue,$guest,'manual_admin');
    $fee = Payment::withoutEvents(fn () => Payment::create([
        'user_id'=>$this->provider->id,'source_type'=>'wallet_fee','type'=>'offline_fee','amount'=>4,
        'method'=>'wallet','status'=>'paid','currency'=>'QAR','date'=>'2026-11-10','payment_id'=>'wallet-source-booking',
        'financial_context'=>['operator'=>'provider','business_id'=>$this->business->id,'venue_id'=>$booking->venue_id,
            'wallet_charge'=>true,'wallet_booking_id'=>$booking->id,'booking_ref'=>$booking->booking_id],
    ]));
    $this->actingAs($this->provider)->getJson('/api/admin/payments/'.$fee->id.'/details')->assertOk()
        ->assertJsonPath('data.payment.can_view_booking',true)
        ->assertJsonPath('data.records.booking_customer_id',$guest->id)
        ->assertJsonPath('data.records.email',$guest->email);
    $this->externalVenue->forceFill(['operator_type'=>'bookboll','owner_user_id'=>null,'business_id'=>null])->save();
    $this->getJson('/api/admin/payments/'.$fee->id.'/details')->assertOk()
        ->assertJsonPath('data.payment.can_view_booking',true)
        ->assertJsonPath('data.records.email',$guest->email);
});

it('timestamps a legacy split with multiple receipts from its displayed reference without inheriting a charge', function () {
    [$first,$second] = sharedCheckoutFixture($this->externalVenue,$this->provider);
    $first->forceFill(['created_at'=>'2026-10-30 10:30:45'])->saveQuietly();
    $row = ['id'=>123456,'method'=>'online','source_receipt_ids'=>[$second->id,$first->id]];
    [$result] = app(\App\Services\PaymentReportService::class)->withProcessorIdentity($this->platform, [$row]);
    expect($result['created_at'])->toBe('2026-10-30T10:30:45+03:00')
        ->and($result)->not->toHaveKey('charge_id');
});

it('keeps shared payments in the same-day order of their original receipt ids', function () {
    $older=reportFixturePayment(reportFixtureBooking($this->externalVenue,$this->provider),'deposit',12,'online','cancelled');
    sharedCheckoutFixture($this->externalVenue,$this->provider);
    $newer=reportFixturePayment(reportFixtureBooking($this->externalVenue,$this->provider),'deposit',18,'online','paid');
    $rows=$this->actingAs($this->platform)->getJson('/api/admin/payments/dashboard?report_version=2&group_by=stripe&method=online&sort=date&sort_dir=desc')
        ->assertOk()->json('data.payments.data');
    expect((int)$rows[0]['id'])->toBe($newer->id)->and($rows[1]['row_kind'])->toBe('online_group')
        ->and((int)$rows[2]['id'])->toBe($older->id);
});

it('groups only authorized provider records and never exposes another business in context', function () {
    sharedCheckoutFixture($this->externalVenue,$this->provider);
    $foreign=reportFixtureBooking($this->ownVenue,$this->platform);
    $p=reportFixturePayment($foreign,'deposit',900,'online','paid');
    $p->forceFill(['charge_id'=>'ch_shared_checkout'])->saveQuietly();
    reportFixturePayment($foreign,'remaining',400,'cash','pending');
    $data=$this->actingAs($this->provider)->getJson('/api/admin/payments/dashboard?report_version=2&group_by=stripe&method=online')
        ->assertOk()->assertJsonPath('data.payments.total',1)->json('data.payments.data.0');
    expect($data['amount'])->toEqual(45)->and($data['scoped'])->toBeTrue()->and($data['booking_count'])->toBe(2)
        ->and($data['can_request_refund'])->toBeFalse()->and(json_encode($data))->not->toContain('Owned fixture');
});

it('applies date status and amount filters before grouping and preserves flat summaries', function () {
    $payments=sharedCheckoutFixture($this->externalVenue,$this->provider);
    $payments[1]->forceFill(['date'=>'2026-11-09','status'=>'refunded'])->saveQuietly();
    $this->actingAs($this->platform);
    foreach (['from_date=2026-11-10&to_date=2026-11-10','status=paid','amount_min=25&amount_max=25'] as $filter) {
        $base='/api/admin/payments/dashboard?report_version=2&method=online&'.$filter;
        $group=$this->getJson($base.'&group_by=stripe')->assertOk()
            ->assertJsonPath('data.payments.data.0.amount',25)->assertJsonPath('data.payments.data.0.partial',true)
            ->assertJsonPath('data.payments.allocation_total',1);
        $flat=$this->getJson($base.'&group_by=allocation')->assertOk();
        expect($group->json('data.summary'))->toBe($flat->json('data.summary'));
    }
});

it('groups conserving full-payment allocations without adding their gross receipt again', function () {
    $b=reportFixtureBooking($this->externalVenue,$this->provider);
    $root=reportFixturePayment($b,'full',100,'online','paid');
    $root->forceFill(['charge_id'=>'ch_full_split'])->saveQuietly();
    reportFixturePayment($b,'booking_commission',15,'online','paid');
    reportFixturePayment($b,'booking_earning',85,'online','paid');
    $this->actingAs($this->platform)->getJson('/api/admin/payments/dashboard?report_version=2&group_by=stripe')
        ->assertOk()->assertJsonPath('data.payments.total',1)->assertJsonPath('data.payments.data.0.amount',100)
        ->assertJsonPath('data.payments.data.0.allocation_count',2)->assertJsonPath('data.summary.0.bookboll_received',15)
        ->assertJsonPath('data.summary.0.total_sales',100);
    $this->getJson('/api/admin/payments/analytics')->assertOk()
        ->assertJsonPath('data.summary.0.total_sales',100)->assertJsonPath('data.summary.0.provider_received',85)
        ->assertJsonPath('data.analytics.methods.0.summary.0.bookboll_received',15);
    $this->getJson('/api/admin/payments/dashboard?report_version=2&group_by=stripe&scope=bookboll')
        ->assertOk()->assertJsonPath('data.payments.data.0.partial',true)->assertJsonPath('data.payments.data.0.amount',15);
    $root->forceFill(['processing_cost'=>['status'=>'confirmed','payer'=>'provider','currency'=>'QAR','amount_minor'=>511,
        'settlement_currency'=>'AUD','settlement_fee_minor'=>212,'balance_transaction_id'=>'txn_split']])->saveQuietly();
    $detail = $this->getJson('/api/admin/payments/'.$root->id.'/details?share=provider')->assertOk()
        ->assertJsonPath('data.payment.category','provider_online')->assertJsonPath('data.provider_payment.net_amount',79.89)
        ->assertJsonPath('data.payment.gateway_fee.amount',5.11)->assertJsonPath('data.payment.gateway_fee.settlement_amount',2.12)
        ->assertJsonPath('data.payment.gateway_fee.net_share',79.89)->json('data.checkout_payment.bookings.0.allocations');
    expect(collect($detail)->filter(fn ($row)=>isset($row['gateway_fee'])))->toHaveCount(1);

});

it('never merges missing identities different currencies or distinct charge attempts', function () {
    $payments=sharedCheckoutFixture($this->externalVenue,$this->provider);
    $payments[1]->forceFill(['charge_id'=>'ch_other_attempt'])->saveQuietly();
    $path='/api/admin/payments/dashboard?report_version=2&group_by=stripe&method=online&refresh=1';
    $this->actingAs($this->platform)->getJson($path)->assertOk()->assertJsonPath('data.payments.total',2);
    $unknown=reportFixturePayment(reportFixtureBooking($this->externalVenue,$this->provider),'deposit',10,'online','paid');
    $unknown->forceFill(['payment_intent_id'=>'pi_shared_checkout'])->saveQuietly();
    $this->getJson($path)->assertOk()->assertJsonPath('data.payments.total',3);
    $unknown->forceFill(['payment_intent_id'=>null])->saveQuietly();
    $payments[1]->forceFill(['charge_id'=>'ch_shared_checkout','currency'=>'PKR'])->saveQuietly();
    $this->getJson($path)->assertOk()->assertJsonPath('data.payments.total',3);
    foreach ($payments as $p) $p->forceFill(['charge_id'=>null,'payment_intent_id'=>null,'currency'=>'QAR'])->saveQuietly();
    $this->getJson($path)->assertOk()->assertJsonPath('data.payments.total',3);
});

it('groups intent-only siblings and filters their confirmed paid and refunded portions', function () {
    $payments=sharedCheckoutFixture($this->externalVenue,$this->provider);
    $payments[1]->forceFill(['charge_id'=>null,'status'=>'refunded'])->saveQuietly();
    $this->actingAs($this->platform)->getJson('/api/admin/payments/dashboard?report_version=2&group_by=stripe&method=online')
        ->assertOk()->assertJsonPath('data.payments.data.0.status','partially_refunded')->assertJsonPath('data.payments.data.0.amount',45)
        ->assertJsonPath('data.payments.data.0.paid_amount',25)->assertJsonPath('data.payments.data.0.refunded_amount',20)
        ->assertJsonPath('data.payments.data.0.can_request_refund',false)->assertJsonPath('data.summary.0.bookboll_received',25);
    $receipts = '/api/admin/payments/dashboard?report_version=2&presentation=receipts&method=online';
    $this->getJson($receipts.'&status=partially_refunded&amount_min=45&amount_max=45')->assertOk()
        ->assertJsonPath('data.payments.total',1)->assertJsonPath('data.payments.data.0.amount',45)
        ->assertJsonPath('data.summary.0.bookboll_received',25);
    $this->getJson($receipts.'&status=paid,refunded')->assertOk()->assertJsonPath('data.payments.total',0);
    $this->getJson($receipts.'&status=partially_refunded&group_by=allocation')->assertOk()->assertJsonPath('data.payments.total',2);
});

it('returns the same recorded staff author to booking history and payments',function(){
    $b=reportFixtureBooking($this->ownVenue,$this->provider,'manual_admin');
    $b->forceFill(['created_by'=>$this->platform->id,'creation_context'=>['version'=>1,'channel'=>'admin',
        'actor_id'=>$this->platform->id,'actor_name'=>'Recorded Front Desk','actor_kind'=>'staff','basis'=>'creation_log_admin']])->saveQuietly();
    reportFixturePayment($b,'full',100,'cash','paid');
    $this->actingAs($this->platform)->getJson('/api/admin/bookings/'.$b->id.'/crm')->assertOk()
        ->assertJsonPath('data.booking.creation_context.actor_name','Recorded Front Desk')
        ->assertJsonPath('data.booking.creation_context.channel','admin')
        ->assertJsonPath('data.booking.customer_id',(string)$this->provider->id);
    $this->getJson('/api/admin/payments/dashboard?report_version=2&channel=admin')->assertOk()
        ->assertJsonPath('data.payments.data.0.created_by_name','Recorded Front Desk')
        ->assertJsonPath('data.payments.data.0.channel','admin');
});

it('filters booking channels using creation evidence before legacy web origins',function(){
    foreach (['admin','marketplace','unknown'] as $channel) {
        $b=reportFixtureBooking($this->ownVenue,$this->provider);
        $b->forceFill(['creation_context'=>['version'=>1,'channel'=>$channel]])->saveQuietly();
    }
    $this->actingAs($this->platform);
    foreach (['manual'=>'admin','marketplace'=>'marketplace','unknown'=>'unknown'] as $filter=>$channel) {
        $this->getJson('/api/admin/bookings/dashboard?channel='.$filter)->assertOk()
            ->assertJsonPath('data.pagination.total',1)
            ->assertJsonPath('data.bookings.0.creation_context.channel',$channel);
    }
});

it('summarizes the entire filtered set independently of pagination and excludes external pending',function(){
    $external = reportFixtureBooking($this->externalVenue,$this->provider);
    reportFixturePayment($external,'deposit',15,'online','paid');
    reportFixturePayment($external,'remaining',85,'cash','pending');
    $own = reportFixtureBooking($this->ownVenue,$this->platform,'manual_admin');
    reportFixturePayment($own,'full',100,'cash','paid');
    reportFixturePayment($own,'remaining',50,'cash','pending');
    $res = $this->actingAs($this->platform)->getJson('/api/admin/payments/dashboard?report_version=2&records_per_page=1');
    $res->assertOk()->assertJsonPath('data.report_version',2)->assertJsonPath('data.perspective','platform')->assertJsonPath('data.payments.total',4);
    expect($res->json('data.payments.data'))->toHaveCount(1);
    expect((float)$res->json('data.summary.0.bookboll_received'))->toBe(115.0);
    expect((float)$res->json('data.summary.0.owned_pending'))->toBe(50.0);
    expect((float)$res->json('data.summary.0.provider_pending'))->toBe(85.0);
    $filtered = $this->getJson('/api/admin/payments/dashboard?report_version=2&status=paid&from_date=2026-11-10&to_date=2026-11-10');
    $filtered->assertOk()->assertJsonPath('data.payments.total',2);
    expect((float)$filtered->json('data.summary.0.owned_pending'))->toBe(0.0);
});

it('separates confirmed Bookboll receipts with missing fee splits from unresolved recipients',function(){
    $own=reportFixtureBooking($this->ownVenue,$this->platform);
    $own->forceFill(['financial_context'=>['operator'=>'bookboll','channel'=>'marketplace','ownership_basis'=>'preview_owner_confirmed_2026_11_10']])->saveQuietly();
    foreach ([['paid',100],['pending',40],['cancelled',30]] as [$status,$amount]) reportFixturePayment($own,'full',$amount,'online',$status);
    $external=reportFixtureBooking($this->externalVenue,$this->provider);
    reportFixturePayment($external,'full',10,'online','paid');
    $all=$this->actingAs($this->platform)->getJson('/api/admin/payments/dashboard?report_version=2')->assertOk()
        ->assertJsonPath('data.review_count',1)->assertJsonPath('data.fee_split_count',3)
        ->assertJsonPath('data.fee_split_statuses.paid',1)->assertJsonPath('data.fee_split_statuses.cancelled',1);
    expect((float)$all->json('data.summary.0.bookboll_received'))->toBe(100.0);
    expect((float)$all->json('data.summary.0.owned_pending'))->toBe(40.0);
    $this->getJson('/api/admin/payments/dashboard?report_version=2&scope=review')->assertOk()
        ->assertJsonPath('data.payments.total',1)->assertJsonPath('data.fee_split_count',0)
        ->assertJsonPath('data.payments.data.0.category','unclassified');
    $this->getJson('/api/admin/payments/dashboard?report_version=2&scope=fee_split&status=paid')->assertOk()
        ->assertJsonPath('data.payments.total',1)->assertJsonPath('data.review_count',0)
        ->assertJsonPath('data.fee_split_count',1)->assertJsonPath('data.payments.data.0.recipient_kind','bookboll');
});

it('does not expand a provider scope through a requested foreign venue filter',function(){
    $own = reportFixtureBooking($this->ownVenue,$this->platform);
    reportFixturePayment($own,'full',100,'cash','paid');
    $external = reportFixtureBooking($this->externalVenue,$this->provider,'manual_admin');
    reportFixturePayment($external,'full',90,'cash','paid');
    $res = $this->actingAs($this->provider)->getJson('/api/admin/payments/dashboard?report_version=2');
    $res->assertOk()->assertJsonPath('data.perspective','provider')->assertJsonPath('data.payments.total',1);
    expect((float)$res->json('data.summary.0.provider_received'))->toBe(90.0);
    $this->getJson('/api/admin/payments/dashboard?report_version=2&location_id='.$this->ownVenue->id)->assertOk()->assertJsonPath('data.payments.total',0);
});

it('includes staff collections in the provider method breakdown without counting them twice',function(){
    $b=reportFixtureBooking($this->externalVenue,$this->provider,'manual_admin');
    foreach ([['cash',100],['credit_card',20],['wire_transfer',30],['online',40]] as [$method,$amount]) {
        reportFixturePayment($b,'full',$amount,$method,'paid');
    }
    $res=$this->actingAs($this->provider)->getJson('/api/admin/payments/dashboard?report_version=2')->assertOk();
    expect((float)$res->json('data.summary.0.provider_received'))->toBe(190.0)
        ->and((float)$res->json('data.summary.0.provider_received_offline'))->toBe(150.0)
        ->and((float)$res->json('data.summary.0.provider_received_online'))->toBe(40.0)
        ->and((float)$res->json('data.summary.0.platform_fees'))->toBe(0.0);
});

it('keeps original financial history readable after transfer while blocking booking changes',function(){
    $b=reportFixtureBooking($this->externalVenue,$this->provider,'manual_admin');
    reportFixturePayment($b,'full',100,'cash','paid');
    $this->externalVenue->forceFill(['operator_type'=>'bookboll','owner_user_id'=>null,'business_id'=>null])->save();
    $this->actingAs($this->provider)->getJson('/api/admin/payments/dashboard?report_version=2')->assertOk()
        ->assertJsonPath('data.payments.total',1)
        ->assertJsonPath('data.payments.data.0.can_view_booking',true)
        ->assertJsonPath('data.payments.data.0.can_collect',false);
    $this->getJson('/api/admin/bookings/'.$b->id.'/crm')->assertOk()->assertJsonPath('data.booking.history_readonly',true);
    $this->putJson('/api/admin/bookings/'.$b->id.'/dashboard',['notes'=>'unauthorized'])->assertForbidden();
    $foreign=reportFixtureBooking($this->externalVenue,$this->platform,'manual_admin');
    reportFixturePayment($foreign,'full',999,'cash','paid');
    $this->getJson('/api/admin/payments/dashboard?report_version=2')->assertOk()->assertJsonPath('data.payments.total',1);
});

it('does not give a new venue owner the previous operators booking finances',function(){
    $b=reportFixtureBooking($this->ownVenue,$this->platform,'manual_admin');
    reportFixturePayment($b,'full',100,'cash','paid');
    $this->ownVenue->forceFill(['business_id'=>$this->business->id,'owner_user_id'=>$this->provider->id,'operator_type'=>'provider'])->save();
    $this->actingAs($this->provider)->getJson('/api/admin/bookings/'.$b->id.'/crm')->assertForbidden();
});

it('derives booking receipt totals without adding the online split twice',function(){
    $b=reportFixtureBooking($this->externalVenue,$this->provider);
    $root=reportFixturePayment($b,'full',100,'online','paid');
    reportFixturePayment($b,'booking_commission',15,'online','paid');
    reportFixturePayment($b,'booking_earning',85,'online','paid');
    $this->actingAs($this->platform)->getJson('/api/admin/bookings/'.$b->id.'/crm')->assertOk()
        ->assertJsonPath('data.booking.recorded_payment_summary.paid',100)
        ->assertJsonPath('data.booking.recorded_payment_summary.status','Paid');
    expect($b->fresh()->payment_status)->toBe('pending');
});

it('rejects foreign, online and already settled receipt collection requests',function(){
    $b=reportFixtureBooking($this->ownVenue,$this->platform,'manual_admin');
    $pending=reportFixturePayment($b,'full',100,'cash','pending');
    $path='/api/admin/bookings/'.$b->id.'/payments/'.$pending->id.'/collect';
    $this->actingAs($this->provider)->putJson($path,['method'=>'cash'])->assertForbidden();
    $this->actingAs($this->platform)->putJson($path,['method'=>'online'])->assertStatus(422);
    $pending->update(['method'=>'online']);
    $this->putJson($path,['method'=>'cash'])->assertStatus(422);
    $pending->update(['method'=>'cash','status'=>'refunded']);
    $this->putJson($path,['method'=>'cash'])->assertStatus(422);
    expect($pending->fresh()->status)->toBe('refunded');
});

it('records own-venue offline collection to Bookboll instead of a generic provider',function(){
    $b=reportFixtureBooking($this->ownVenue,$this->platform,'manual_admin');
    $p=reportFixturePayment($b,'full',100,'cash','pending');
    $this->actingAs($this->platform)->putJson('/api/admin/bookings/'.$b->id.'/payments/'.$p->id.'/collect',['method'=>'cash'])->assertOk();
    expect($p->fresh()->recipient)->toBe('@bookboll');
    $this->getJson('/api/admin/payments/dashboard?report_version=2')->assertOk()
        ->assertJsonPath('data.summary.0.bookboll_received',100)
        ->assertJsonPath('data.summary.0.platform_fees',0);
});

it('captures recipient and preserves historical ownership after venue changes',function(){
    $booking = reportFixtureBooking($this->externalVenue,$this->provider);
    $p = Payment::create(['booking_id'=>$booking->id,'user_id'=>$booking->user_id,'type'=>'remaining','amount'=>85,'method'=>'cash','status'=>'pending','currency'=>'QAR','payment_id'=>'qa-snapshot']);
    expect($p->fresh()->financial_context['operator'])->toBe('provider');
    expect($p->fresh()->recipient)->toBe('@report-fixture');
    $this->externalVenue->forceFill(['operator_type'=>'bookboll','owner_user_id'=>null,'business_id'=>null])->save();
    $res = $this->actingAs($this->platform)->getJson('/api/admin/payments/dashboard?report_version=2');
    $res->assertOk()->assertJsonPath('data.payments.data.0.recipient_kind','provider');
    expect((float)$res->json('data.summary.0.owned_pending'))->toBe(0.0);
});

it('rejects reversed date and amount filters instead of returning misleading totals',function(){
    $this->actingAs($this->platform)->getJson('/api/admin/payments/dashboard?report_version=2&from_date=2026-11-10&to_date=2026-11-01')->assertStatus(422);
    $this->getJson('/api/admin/payments/dashboard?report_version=2&amount_min=20&amount_max=10')->assertStatus(422);
});

it('persists internal allocations for full online and full arrival payments without extra receipts', function () {
    foreach (['online','cash'] as $method) {
        $b = reportFixtureBooking($this->ownVenue, $this->platform);
        // Recreate the quote before the payment is written, as checkout does.
        $b->forceFill(['financial_context'=>array_merge($b->financial_context, [
            'fee_minor'=>1500,'net_fee_minor'=>1500,'total_minor'=>10000,'currency'=>'QAR',
            'payment_method'=>$method === 'online' ? 'online_payment' : 'cash_on_arrival',
        ])])->save();
        $p = Payment::create(['booking_id'=>$b->id,'user_id'=>$b->user_id,'type'=>'full','amount'=>100,'method'=>$method,'status'=>'pending','currency'=>'QAR','payment_id'=>'qa-internal-'.$method]);
        expect($p->ownedAllocations()->sum('amount_minor'))->toBe('10000');
        expect($p->ownedAllocations()->where('bucket','platform')->value('amount_minor'))->toBe(1500);
        expect($p->ownedAllocations()->where('bucket','venue')->value('amount_minor'))->toBe(8500);
        expect($b->payments()->count())->toBe(1);
        $p->update(['status'=>'paid']);
        $p->update(['status'=>'paid']); // Replayed status update must not duplicate allocations.
        expect($p->ownedAllocations()->count())->toBe(2);
        if ($method === 'online') $p->forceFill(['charge_id'=>'ch_owned_full'])->saveQuietly();
    }
    $res = $this->actingAs($this->platform)->getJson('/api/admin/payments/dashboard?report_version=2');
    $res->assertOk()->assertJsonPath('data.payments.total',4);
    expect((float)$res->json('data.summary.0.bookboll_received'))->toBe(200.0);
    expect((float)$res->json('data.summary.0.platform_fees'))->toBe(30.0);
    expect((float)$res->json('data.summary.0.owned_venue_received'))->toBe(170.0);
    expect((float)$res->json('data.summary.0.owned_online'))->toBe(85.0);
    expect((float)$res->json('data.summary.0.owned_onsite'))->toBe(85.0);
    $grouped=$this->getJson('/api/admin/payments/dashboard?report_version=2&group_by=stripe&method=online')->assertOk();
    $grouped->assertJsonPath('data.payments.total',1)->assertJsonPath('data.payments.data.0.amount',100)
        ->assertJsonPath('data.payments.data.0.allocation_count',2)->assertJsonPath('data.summary.0.bookboll_received',100)
        ->assertJsonPath('data.summary.0.platform_fees',15)->assertJsonPath('data.summary.0.owned_venue_received',85);
    $fees=$this->getJson('/api/admin/payments/dashboard?report_version=2&category=owned_platform_fee');
    $fees->assertOk()->assertJsonPath('data.payments.total',2);
    expect((float)$fees->json('data.summary.0.bookboll_received'))->toBe(30.0);
});

it('keeps own-venue deposits as platform fees and the arrival balance as venue revenue', function () {
    $b = reportFixtureBooking($this->ownVenue,$this->platform);
    foreach ([['deposit',15,'online','paid'],['remaining',85,'cash','pending']] as [$type,$amount,$method,$status]) {
        Payment::create(['booking_id'=>$b->id,'user_id'=>$b->user_id,'type'=>$type,'amount'=>$amount,'method'=>$method,'status'=>$status,'currency'=>'QAR','payment_id'=>'qa-own-'.$type]);
    }
    $res=$this->actingAs($this->platform)->getJson('/api/admin/payments/dashboard?report_version=2');
    $res->assertOk()->assertJsonPath('data.payments.total',2);
    expect((float)$res->json('data.summary.0.platform_fees'))->toBe(15.0);
    expect((float)$res->json('data.summary.0.owned_venue_received'))->toBe(0.0);
    expect((float)$res->json('data.summary.0.owned_venue_pending'))->toBe(85.0);
    $b->payments()->where('type','remaining')->first()->update(['status'=>'paid']);
    $paid=$this->getJson('/api/admin/payments/dashboard?report_version=2');
    expect((float)$paid->json('data.summary.0.bookboll_received'))->toBe(100.0);
    expect((float)$paid->json('data.summary.0.owned_venue_received'))->toBe(85.0);
});

it('does not allocate internal platform fees on manual own-venue bookings', function () {
    $b=reportFixtureBooking($this->ownVenue,$this->platform,'manual_admin');
    $p=Payment::create(['booking_id'=>$b->id,'user_id'=>$b->user_id,'type'=>'full','amount'=>100,'method'=>'cash','status'=>'paid','currency'=>'QAR','payment_id'=>'qa-manual-own']);
    expect($p->ownedAllocations()->where('bucket','platform')->count())->toBe(0);
    $res=$this->actingAs($this->platform)->getJson('/api/admin/payments/dashboard?report_version=2');
    expect((float)$res->json('data.summary.0.platform_fees'))->toBe(0.0);
    expect((float)$res->json('data.summary.0.owned_venue_received'))->toBe(100.0);
});

it('flags changed receipt amounts rather than silently changing saved internal allocations', function () {
    $b=reportFixtureBooking($this->ownVenue,$this->platform);
    $p=Payment::create(['booking_id'=>$b->id,'user_id'=>$b->user_id,'type'=>'deposit','amount'=>15,'method'=>'online','status'=>'paid','currency'=>'QAR','payment_id'=>'qa-change-own']);
    $p->update(['amount'=>20]);
    $res=$this->actingAs($this->platform)->getJson('/api/admin/payments/dashboard?report_version=2');
    $res->assertOk()->assertJsonPath('data.review_count',1)->assertJsonPath('data.payments.data.0.category','unclassified');
    expect($p->ownedAllocations()->sum('amount_minor'))->toBe('1500');
});

it('preserves a fractional own-site fee and separates pending and refunded internal shares', function () {
    $b=reportFixtureBooking($this->ownVenue,$this->platform);
    $b->forceFill(['financial_context'=>array_merge($b->financial_context,[
        'channel'=>'site','fee_rate'=>7.5,'fee_minor'=>1500,'net_fee_minor'=>1500,
        'total_minor'=>20000,'currency'=>'QAR','payment_method'=>'online_payment',
    ]), 'creation_context'=>array_merge($b->creation_context ?? [], ['channel'=>'site'])])->save();
    $p=Payment::create(['booking_id'=>$b->id,'user_id'=>$b->user_id,'type'=>'full','amount'=>200,'method'=>'online','status'=>'pending','currency'=>'QAR','payment_id'=>'qa-own-site']);
    $res=$this->actingAs($this->platform)->getJson('/api/admin/payments/dashboard?report_version=2');
    expect((float)$res->json('data.summary.0.owned_platform_pending'))->toBe(15.0);
    expect((float)$res->json('data.summary.0.owned_venue_pending'))->toBe(185.0);
    $b->forceFill(['financial_context'=>array_merge($b->financial_context,['fee_rate'=>30,'fee_minor'=>6000])])->save();
    $p->update(['status'=>'paid']);
    $paid=$this->getJson('/api/admin/payments/dashboard?report_version=2&category=owned_platform_fee');
    expect((float)$paid->json('data.summary.0.owned_site_fees'))->toBe(15.0);
    expect((float)$paid->json('data.payments.data.0.fee_rate'))->toBe(7.5);
    $p->update(['status'=>'refunded']);
    $refunded=$this->getJson('/api/admin/payments/dashboard?report_version=2');
    expect((float)$refunded->json('data.summary.0.bookboll_received'))->toBe(0.0);
    expect((float)$refunded->json('data.summary.0.refunded'))->toBe(200.0);
    expect($p->ownedAllocations()->count())->toBe(2);
});

it('links exact booking payments without collecting cancelled bookings or exposing another business', function () {
    config(['preview.enabled'=>false]);
    $booking=reportFixtureBooking($this->externalVenue,$this->provider);
    $payment=reportFixturePayment($booking,'remaining',90,'cash','pending');
    $other=reportFixtureBooking($this->ownVenue,$this->platform);
    reportFixturePayment($other,'remaining',90,'cash','pending');
    $this->actingAs($this->platform);
    $url='/api/admin/payments/dashboard?report_version=2&booking_id='.$booking->id;
    $this->getJson($url)->assertOk()->assertJsonPath('data.payments.total',1)
        ->assertJsonPath('data.payments.data.0.booking_id',(string)$booking->id)
        ->assertJsonPath('data.payments.data.0.can_collect',true);
    $booking->update(['status'=>'cancelled']);
    $this->getJson($url.'&refresh=1')->assertOk()->assertJsonPath('data.payments.data.0.can_collect',false);
    $this->getJson('/api/admin/payments/'.$payment->id.'/details')->assertOk()->assertJsonPath('data.payment.can_collect',false);
    $this->actingAs($this->provider)->getJson('/api/admin/payments/dashboard?report_version=2&booking_id='.$other->id)
        ->assertOk()->assertJsonPath('data.payments.total',0);
});


it('opens an exact customer booking history within the actors existing access scope', function () {
    $one=User::factory()->create(['name'=>'Same Name']);$two=User::factory()->create(['name'=>'Same Name']);
    $mine=reportFixtureBooking($this->externalVenue,$one);
    reportFixtureBooking($this->externalVenue,$two);
    reportFixtureBooking($this->ownVenue,$one);
    $this->actingAs($this->provider)->getJson('/api/admin/bookings/dashboard?customer_id='.$one->id)->assertOk()
        ->assertJsonPath('data.pagination.total',1)->assertJsonPath('data.bookings.0.id',(string)$mine->id);
    $crm=$this->getJson('/api/admin/bookings/'.$mine->id.'/crm')->assertOk()->json('data');
    expect($crm)->not->toHaveKey('other_pending');
});

it('matches collections and refund origins without treating online deposits as provider payments', function () {
    $deposits = sharedCheckoutFixture($this->externalVenue, $this->provider);
    $refund = \App\Models\PaymentRefund::create([
        'charge_id'=>'test-charge', 'idempotency_key'=>(string)\Illuminate\Support\Str::uuid(),
        'source_payment_id'=>$deposits[0]->id, 'amount_minor'=>2500, 'currency'=>'QAR', 'status'=>'succeeded',
        'reason'=>'requested_by_customer','requested_for'=>'provider','payment_ids'=>[$deposits[0]->id], 'before'=>[],
    ]);
    $deposits[0]->forceFill(['status'=>'refunded','payment_refund_id'=>$refund->id])->saveQuietly();
    $deposits[1]->forceFill(['status'=>'refunded'])->saveQuietly();
    $path = '/api/admin/payments/dashboard?report_version=2&presentation=payments';
    $this->actingAs($this->platform);
    foreach (['provider'=>25,'unrecorded'=>20] as $initiator=>$amount) {
        $url = $path.'&collection_kind=online_deposit&refund_for='.$initiator;
        $screen = $this->getJson($url.'&group_by=stripe')->assertOk()->assertJsonPath('data.payments.total',1)
            ->assertJsonPath('data.payments.data.0.amount',$amount);
        $flat = $this->getJson($url.'&group_by=allocation')->assertOk();
        expect($flat->json('data.summary'))->toBe($screen->json('data.summary'));
    }
    $this->getJson($path.'&refund_for=bookboll')->assertOk()->assertJsonPath('data.payments.total',0);
    $this->getJson($path.'&collection_kind=anything')->assertUnprocessable();
    $this->actingAs($this->provider)->getJson($path.'&collection_kind=online_deposit')->assertOk()
        ->assertJsonPath('data.payments.total',0)->assertJsonPath('data.summary',[]);
    $this->getJson($path.'&collection_kind=arrival_balance&status=pending')->assertOk()
        ->assertJsonPath('data.payments.total',2)->assertJsonPath('data.summary.0.provider_pending',180);
});

it('combines chosen booking and membership listings within the selected business', function () {
    $deposits=sharedCheckoutFixture($this->externalVenue,$this->provider);
    $listing=reportFixtureListing($this->externalVenue,'Basketball');
    $deposits[0]->booking->forceFill(['listing_id'=>$listing->id])->saveQuietly();
    $sale=Payment::withoutEvents(fn()=>Payment::create(['payment_id'=>'MEM-qa', 'source_type'=>'membership','type'=>'full',
        'amount'=>100,'currency'=>'QAR','method'=>'online','status'=>'paid','date'=>'2026-11-10','user_id'=>$this->provider->id,
        'financial_context'=>['operator'=>'provider','business_id'=>$this->business->id,'channel'=>'site','program_id'=>17,
            'member_id'=>39,'membership_title'=>'Swim team','venue_id'=>$this->externalVenue->id,'currency'=>'QAR']]));
    foreach (['platform'=>1000,'venue'=>9000] as $bucket=>$minor) $sale->ownedAllocations()->create([
        'bucket'=>$bucket,'amount_minor'=>$minor,'currency'=>'QAR','fee_rate'=>10,'basis'=>'membership_sale']);
    $base='/api/admin/payments/dashboard?report_version=2&presentation=payments&group_by=stripe';
    $query='&listing_id='.$listing->id.'&program_id=17&business_id='.$this->business->id;
    foreach ([$this->platform,$this->provider] as $actor) {
        $this->actingAs($actor);
        $view=$this->getJson($base.$query)->assertOk();
        expect((float)$view->json('data.summary.0.total_sales'))->toBe($actor->is($this->platform)?225.0:200.0)
            ->and($view->json('data.filter_options.listings.0.business_ids'))->toBe([(string)$this->business->id])
            ->and($view->json('data.filter_options.programs.0.business_ids'))->toBe([(string)$this->business->id]);
        $this->getJson($base.$query.'&search=member%20%2339&collection_kind=online_full')->assertOk()
            ->assertJsonPath('data.summary.0.provider_received_online',90);
        $this->getJson($base.$query.'&search=member%20%2340')->assertOk()->assertJsonPath('data.payments.total',0);
    }
});

it('includes historical aliases in direct collections with consistent filter, row and earnings totals', function () {
    $booking=reportFixtureBooking($this->externalVenue,$this->provider,'manual_admin');
    foreach (['paid_cash','wire','paid_credit_card','paid_cheque'] as $method) {
        reportFixturePayment($booking,'full',12,$method,'paid');
    }
    $deposit=reportFixtureBooking($this->externalVenue,$this->provider);
    reportFixturePayment($deposit,'deposit',10,'online','paid');
    $base='/api/admin/payments/dashboard?report_version=2&presentation=payments&collection_kind=direct';
    foreach (['cash','wire_transfer','card','cheque'] as $method) {
        $this->actingAs($this->provider)->getJson($base.'&method='.$method)->assertOk()
            ->assertJsonPath('data.payments.total',1)->assertJsonPath('data.payments.data.0.method',$method)
            ->assertJsonPath('data.summary.0.provider_received_offline',12)->assertJsonPath('data.summary.0.provider_received_other',0);
    }
    $response=$this->getJson($base)->assertOk()->assertJsonPath('data.summary.0.provider_received_offline',48);
    expect($response->json('data.filter_options.collection_kinds'))->toBe(['direct']);
});

it('keeps January partial refunds on the December payment in both outcome charts and registers', function () {
    $booking = reportFixtureBooking($this->externalVenue, $this->provider);
    $payment = reportFixturePayment($booking, 'full', 100, 'online', 'paid');
    $tax = \App\Support\CheckoutTax::line(10000, ['pricing'=>'inclusive', 'components'=>[['name'=>'VAT','rate_bps'=>500]]]);
    $payment->forceFill(['financial_context'=>['tax'=>$tax]+($payment->financial_context ?? []),
        'paid_at'=>'2026-12-21 12:00:00', 'date'=>'2026-12-21', 'charge_id'=>'ch_december_partial'])->saveQuietly();
    foreach (['platform'=>700, 'venue'=>9300] as $bucket=>$minor) {
        $payment->ownedAllocations()->create(['bucket'=>$bucket, 'amount_minor'=>$minor, 'currency'=>'QAR',
            'fee_rate'=>7, 'basis'=>'provider_booking_quote']);
    }
    $this->travelTo(now()->parse('2027-01-08 12:00:00'));
    $payment->forceFill(['processor_adjustment'=>['state'=>'refunded', 'loss_minor'=>2500,
        'fee_loss_minor'=>175, 'provider_loss_minor'=>2325]])->saveQuietly();
    foreach ([['receipts', $this->platform], ['payments', $this->provider]] as [$view, $actor]) {
        $this->actingAs($actor);
        $base = '?report_version=2&presentation='.$view;
        $december = $base.'&from_date=2026-12-01&to_date=2026-12-31';
        $january = $base.'&from_date=2027-01-01&to_date=2027-01-31';
        $record = $this->getJson('/api/admin/payments/dashboard'.$december)->assertOk()->assertJsonPath('data.payments.total', 1)
            ->assertJsonPath('data.payments.data.0.amount', 100)->assertJsonPath('data.payments.data.0.status', 'partially_refunded')
            ->assertJsonPath('data.summary.0.provider_tax_collected', 4.76)
            ->assertJsonPath('data.summary.0.provider_tax_returned', 1.19)
            ->assertJsonPath('data.summary.0.provider_tax_net', 3.57)
            ->assertJsonPath('data.payments.data.0.refunded_amount', 25)->json('data.payments.data.0');
        $parts = $record['allocations'] ?? array_merge(...array_column($record['bookings'], 'allocations'));
        expect(collect($parts)->where('status','paid')->sum('amount'))->toEqual(75)
            ->and(collect($parts)->where('status','refunded')->sum('amount'))->toEqual(25);
        $analytics = $this->getJson('/api/admin/payments/analytics'.$december)->assertOk()
            ->assertJsonPath('data.customer_payment_outcomes.QAR.outcomes.paid.amount', 75)
            ->assertJsonPath('data.customer_payment_outcomes.QAR.outcomes.refunded.amount', 25)
            ->assertJsonPath('data.customer_payment_outcomes.QAR.outcomes.refunded.count', 1)->json('data.analytics');
        foreach (['timeline'=>'2026-12-21', 'methods'=>'online'] as $group=>$key) {
            $bucket = collect($analytics[$group])->firstWhere('key', $key)['summary'][0];
            expect($bucket['provider_tax_net'])->toEqual(3.57)->and($bucket['provider_tax_returned'])->toEqual(1.19);
            expect($bucket['collected_sales'])->toEqual(75)->and($bucket['customer_refunded'])->toEqual(25)
                ->and($bucket['customer_pending'])->toEqual(0);
        }
        $this->getJson('/api/admin/payments/dashboard'.$january)->assertOk()->assertJsonPath('data.payments.total', 0);
        $this->getJson('/api/admin/payments/analytics'.$january)->assertOk()->assertJsonPath('data.customer_payment_outcomes', []);
    }
});

it('filters mixed provider payments by the actual combination of collection outcomes', function () {
    $payments = [];
    foreach ([1,2] as $i) {
        $b=reportFixtureBooking($this->externalVenue,$this->provider);
        $b->forceFill(['checkout_reference'=>'CHK-MIXED-QA'])->saveQuietly();
        $p=reportFixturePayment($b,'full',100,'online','paid');
        foreach (['platform'=>1000,'venue'=>9000] as $bucket=>$minor) $p->ownedAllocations()->create([
            'bucket'=>$bucket,'amount_minor'=>$minor,'currency'=>'QAR','fee_rate'=>10,'basis'=>'provider_booking_quote']);
        $payments[]=$p;
    }
    $base='/api/admin/payments/dashboard?report_version=2&presentation=payments&group_by=stripe';
    $this->actingAs($this->provider);
    foreach ([['paid','pending','partially_paid'],['paid','refunded','partially_refunded'],['pending','refunded','mixed']] as [$first,$second,$expected]) {
        $payments[0]->forceFill(['status'=>$first])->saveQuietly();
        $payments[1]->forceFill(['status'=>$second])->saveQuietly();
        $this->getJson($base.'&status='.$expected)->assertOk()->assertJsonPath('data.payments.total',1)
            ->assertJsonPath('data.payments.data.0.status',$expected)->assertJsonPath('data.payments.data.0.amount',200);
    }
    $this->getJson($base.'&status=partially_paid')->assertOk()->assertJsonPath('data.payments.total',0);
});


it('filters all six fee types without splitting a pooled customer checkout', function () {
    sharedCheckoutFixture($this->externalVenue,$this->provider);
    $path='/api/admin/payments/dashboard?report_version=2&presentation=receipts&group_by=stripe';
    $result=$this->actingAs($this->platform)->getJson($path.'&fee_kind=booking_platform_fee')->assertOk()
        ->assertJsonPath('data.payments.total',1)->assertJsonPath('data.payments.data.0.amount',45)
        ->assertJsonPath('data.filter_options.fee_kinds',['online_collection_fee','booking_platform_fee',
            'membership_platform_fee','retained_refund_fee','event_fee','offline_system_fee']);
    $this->getJson($path.'&fee_kind=membership_platform_fee')->assertOk()->assertJsonPath('data.payments.total',0);
    $groups=$this->getJson('/api/admin/payments/analytics?presentation=receipts&fee_kind=booking_platform_fee')->assertOk()->json('data.analytics.fee_types');
    expect(collect($groups)->firstWhere('key','booking_platform_fee')['summary'][0]['earned_fees'])->toEqual(45);
});

it('keeps the whole provider payment when its commission matches the selected fee type', function () {
    $b=reportFixtureBooking($this->externalVenue,$this->provider);
    $p=reportFixturePayment($b,'full',100,'online','paid');
    foreach (['platform'=>1000,'venue'=>9000] as $bucket=>$minor) $p->ownedAllocations()->create([
        'bucket'=>$bucket,'amount_minor'=>$minor,'currency'=>'QAR','fee_rate'=>10,'basis'=>'provider_booking_quote']);
    $path='/api/admin/payments/dashboard?report_version=2&presentation=payments&group_by=stripe';
    $this->actingAs($this->provider)->getJson($path.'&fee_kind=booking_platform_fee')->assertOk()
        ->assertJsonPath('data.payments.total',1)->assertJsonPath('data.payments.data.0.amount',100);
    $this->getJson($path.'&fee_kind=event_fee')->assertOk()->assertJsonPath('data.payments.total',0);
});


it('classifies only the refunded booking fee as retained within a pooled checkout', function () {
    $payments=[];
    foreach([1,2] as $i) {
        $b=reportFixtureBooking($this->externalVenue,$this->provider);
        $p=reportFixturePayment($b,'full',100,'online','paid');
        $p->forceFill(['charge_id'=>'ch_fee_taxonomy_pool','payment_intent_id'=>'pi_fee_taxonomy_pool'])->saveQuietly();
        foreach(['platform'=>1000,'venue'=>9000] as $bucket=>$minor) $p->ownedAllocations()->create([
            'bucket'=>$bucket,'amount_minor'=>$minor,'currency'=>'QAR','fee_rate'=>10,'basis'=>'provider_booking_quote']);
        $payments[]=$p;
    }
    $p=$payments[0];
    $refund=\App\Models\PaymentRefund::create(['charge_id'=>$p->charge_id,'idempotency_key'=>(string)\Illuminate\Support\Str::uuid(),
        'source_payment_id'=>$p->id,'amount_minor'=>10000,'currency'=>'QAR','status'=>'succeeded','reason'=>'requested_by_customer',
        'payment_ids'=>[$p->id],'before'=>[],'requested_for'=>'provider','policy_version'=>4,'synced_at'=>now()]);
    $p->forceFill(['status'=>'refunded','payment_refund_id'=>$refund->id])->saveQuietly();
    $path='/api/admin/payments/dashboard?report_version=2&presentation=receipts&group_by=stripe&fee_kind=retained_refund_fee';
    $this->actingAs($this->platform)->getJson($path)->assertOk()->assertJsonPath('data.payments.total',1)
        ->assertJsonPath('data.payments.data.0.amount',200)->assertJsonPath('data.summary.0.collected_sales',100)
        ->assertJsonPath('data.summary.0.customer_refunded',100)->assertJsonPath('data.summary.0.bookboll_received',20);
    $this->getJson('/api/admin/payments/analytics?presentation=fees&fee_kind=retained_refund_fee')->assertOk()
        ->assertJsonPath('data.summary.0.earned_fees',10)->assertJsonPath('data.summary.0.fee_records',1);
    $this->getJson('/api/admin/payments/analytics?presentation=fees&fee_kind=booking_platform_fee')->assertOk()
        ->assertJsonPath('data.summary.0.earned_fees',20)->assertJsonPath('data.summary.0.fee_records',2)
        ->assertJsonCount(1,'data.analytics.fee_types')
        ->assertJsonPath('data.analytics.fee_types.0.key','booking_platform_fee')
        ->assertJsonPath('data.analytics.fee_types.0.summary.0.earned_fees',20);
    $this->actingAs($this->provider)->getJson('/api/admin/payments/dashboard?report_version=2&presentation=payments&fee_kind=retained_refund_fee')->assertOk()
        ->assertJsonPath('data.payments.data.0.amount',200)->assertJsonPath('data.payments.data.0.net_amount',80);
});

it('uses the recorded refund decision for commission even when the requester differs', function ($requester, $retain) {
    $b=reportFixtureBooking($this->externalVenue,$this->provider);
    $p=reportFixturePayment($b,'full',100,'online','paid');
    foreach (['platform'=>1000,'venue'=>9000] as $bucket=>$minor) $p->ownedAllocations()->create([
        'bucket'=>$bucket,'amount_minor'=>$minor,'currency'=>'QAR','fee_rate'=>10,'basis'=>'provider_booking_quote']);
    $refund=\App\Models\PaymentRefund::create(['charge_id'=>'ch_fee_analytics','idempotency_key'=>(string)\Illuminate\Support\Str::uuid(),
        'source_payment_id'=>$p->id,'amount_minor'=>10000,'currency'=>'QAR','status'=>'succeeded','reason'=>'requested_by_customer',
        'payment_ids'=>[$p->id],'before'=>[],'requested_for'=>$requester,'policy_version'=>4,'synced_at'=>now(),
        'credit_context'=>['retain_platform_fee'=>$retain]]);
    $p->forceFill(['status'=>'refunded','payment_refund_id'=>$refund->id])->saveQuietly();

    foreach ([[$this->platform,'receipts'],[$this->provider,'payments']] as [$user,$mode]) {
        $this->actingAs($user)->getJson('/api/admin/payments/analytics?presentation='.$mode)->assertOk()
            ->assertJsonPath('data.summary.0.customer_refunded',100)
            ->assertJsonPath('data.summary.0.collected_sales',0)
            ->assertJsonPath('data.summary.0.commission_fees',$retain ? 10 : 0)
            ->assertJsonPath('data.analytics.purposes.0.key','venue')
            ->assertJsonPath('data.analytics.purposes.0.summary.0.customer_refunded',100)
            ->assertJsonPath('data.analytics.purposes.0.summary.0.commission_fees',$retain ? 10 : 0)
            ->assertJsonPath('data.analytics.fee_types.0.key','booking_platform_fee')
            ->assertJsonPath('data.analytics.fee_types.0.summary.0.earned_fees',$retain ? 10 : 0)
            ->assertJsonPath('data.analytics.fee_types.0.summary.0.refunded',$retain ? 0 : 10);
    }
})->with([['provider',false],['customer',true]]);


it('classifies paid event joins as events and counts only the platform share as events fee', function () {
    Payment::withoutEvents(fn()=>Payment::create(['user_id'=>$this->provider->id,'payment_id'=>'EVENT-FEE-TAXONOMY',
        'source_type'=>'event_join','type'=>'commission','amount'=>50,'currency'=>'QAR','method'=>'online','status'=>'paid',
        'date'=>'2026-12-10','charge_id'=>'ch_event_fee_taxonomy','financial_context'=>['operator'=>'event_host','channel'=>'marketplace',
            'platform_fee_minor'=>500,'host_credit_minor'=>4500,'event_fee_rate'=>10]]));
    $this->actingAs($this->platform)->getJson('/api/admin/payments/dashboard?report_version=2&presentation=receipts&group_by=stripe&source=event&fee_kind=event_fee')
        ->assertOk()->assertJsonPath('data.payments.total',1)->assertJsonPath('data.payments.data.0.source','event')
        ->assertJsonPath('data.payments.data.0.amount',50)->assertJsonPath('data.summary.0.event_fees',5)
        ->assertJsonPath('data.summary.0.event_host_credits',45);
});
