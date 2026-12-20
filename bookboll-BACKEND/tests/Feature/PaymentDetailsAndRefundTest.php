<?php
use App\Models\{Booking, Business, BusinessMembership, LoyaltyTier, Payment, PaymentRefund, User, Venue};
use App\Services\{PaymentRefundService, StripeRefundGateway};
use App\Support\Capabilities;
use Illuminate\Support\Facades\DB;
use Database\Seeders\LoyaltyTierTableSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\{Permission, Role};
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

class FakePaymentRefundGateway extends StripeRefundGateway
{
    public int $calls = 0;
    public string $resultStatus = 'succeeded';
    public bool $timeout = false;
    public array $data = ['id'=>'ch_refund_fixture','paid'=>true,'captured'=>true,'disputed'=>false,'currency'=>'qar',
        'amount'=>10000,'amount_refunded'=>0,'payment_intent'=>'pi_fixture','receipt_url'=>'https://pay.stripe.com/receipts/fixture', 'refunds'=>['data'=>[]]];
    public function charge(?string $chargeId, ?string $intentId, ?string $account = null): array { return $this->data; }
    public function create(array $charge, string $reason, string $key, ?string $account): array {
        $this->calls++;
        $result = ['id'=>$this->calls === 1 ? 're_fixture' : 're_fixture_'.$this->calls,'charge'=>$charge['id'],'amount'=>$charge['refund_amount'] ?? $charge['amount'],'currency'=>$charge['currency'],
            'status'=>$this->resultStatus,'metadata'=>['bookboll_refund_key'=>$key], 'created'=>time()];
        $this->data['refunds']['data'][] = $result;
        if ($result['status'] === 'succeeded') $this->data['amount_refunded'] += $result['amount'];
        if ($this->timeout) throw new RuntimeException('Simulated processor response timeout');
        return $result;
    }
}

beforeEach(function () {
    config(['preview.enabled'=>false, 'preview.workspace'=>false]);
    $this->seed(LoyaltyTierTableSeeder::class);
    $tier = LoyaltyTier::where('slug','bronze')->value('id');
    foreach (['super_admin','admin','country_admin','platform_staff','provider_admin','facility_admin','staff'] as $name) {
        $role = Role::findOrCreate($name,'web');
        foreach (Capabilities::roleMap()[$name] as $permission) Permission::findOrCreate($permission,'web');
        $role->syncPermissions(Capabilities::roleMap()[$name]);
    }
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->admin = User::factory()->create(['status'=>User::ACTIVE,'loyalty_tier_id'=>$tier]);
    $this->admin->assignRole('super_admin');
    $this->customer = User::factory()->create(['status'=>User::ACTIVE,'loyalty_tier_id'=>$tier]);
    $this->venue = Venue::create(['name'=>'Refund test court','status'=>Venue::ACTIVE,'maps_url'=>'https://maps.google.com/?q=0,0',
        'currency_override'=>'QAR','min_advance_booking'=>0,'max_bookings_per_slot'=>1]);
    $this->venue->forceFill(['operator_type'=>'bookboll'])->save();
    $this->booking = Booking::create(['user_id'=>$this->customer->id,'venue_id'=>$this->venue->id,'date'=>'2026-11-11',
        'start_time'=>'10:00','end_time'=>'11:00','subtotal'=>100,'total_price'=>100,'status'=>'confirmed','payment_status'=>'fully_paid',
        'payment_method'=>'online_payment','origin'=>'bookboll_web','commission_channel'=>'marketplace','commission_effective_pct'=>20]);
    $this->context = ['version'=>1,'operator'=>'bookboll','channel'=>'marketplace','fee_rate'=>20,'fee_minor'=>2000,
        'total_minor'=>10000,'currency'=>'QAR','payment_method'=>'online_payment'];
    // Keep the cancellation agreement when replacing the fixture's accounting data.
    $this->booking->forceFill(['financial_context'=>$this->context,'creation_context'=>['version'=>1,'channel'=>'marketplace',
        'actor_kind'=>'customer','refundable_window'=>$this->booking->creation_context['refundable_window']]])->saveQuietly();
    $this->payment = Payment::withoutEvents(fn () => Payment::create(['booking_id'=>$this->booking->id,'user_id'=>$this->customer->id,
        'type'=>'full','amount'=>100,'currency'=>'QAR','method'=>'online','status'=>'paid','date'=>'2026-11-11','paid_at'=>'2026-11-11 12:00:00',
        'payment_id'=>'PAY-REFUND-TEST','charge_id'=>'ch_refund_fixture','financial_context'=>$this->context]));
    $this->payment->ownedAllocations()->createMany([
        ['bucket'=>'platform','amount_minor'=>2000,'currency'=>'QAR','fee_rate'=>20,'basis'=>'saved_quote'],
        ['bucket'=>'venue','amount_minor'=>8000,'currency'=>'QAR','fee_rate'=>20,'basis'=>'saved_quote']]);
    verifiedRefundReceipt($this->payment);
    $this->gateway = new FakePaymentRefundGateway;
    app()->instance(StripeRefundGateway::class,$this->gateway);
    $this->actingAs($this->admin);
});

/** Explicit original receipt evidence; never infer settlement from a refund. */
function verifiedRefundReceipt(Payment $payment): void {
    $minor=\App\Support\Money::toMinor($payment->amount,$payment->currency);
    $ctx=$payment->financial_context;
    $fee=(int)round($minor*($ctx['fee_rate']??20)/100);
    $payment->forceFill(['financial_context'=>array_replace($ctx,[
        'processing_fee_policy'=>\App\Services\StripeProcessingFees::POLICY,
        'total_minor'=>$minor,'net_fee_minor'=>$fee]),
        'processing_cost'=>['status'=>'confirmed','payer'=>'bookboll','currency'=>$payment->currency,'amount_minor'=>0,
            'settlement_currency'=>'AUD','settlement_payment_minor'=>(int)round($minor*.4),
            'settlement_bookboll_fee_minor'=>(int)round($fee*.4),'settlement_fee_minor'=>0,
            'balance_transaction_id'=>'txn_original_'.$payment->id,'charge_amount_minor'=>$minor,
            'settlement_amount_minor'=>(int)round($minor*.4),'exchange_rate'=>.4]])->saveQuietly();
}

function creditBalanceForTest(): int {
    return (int)(app(\App\Services\CustomerBookingCredit::class)->statement(test()->customer)['balances'][0]['available_minor']??0);
}

function bankRefundForTest(): array {
    submitRefundForTest(refundPreviewForTest())->assertOk()->assertJsonPath('data.delivery_method','bookboll_credit');
    $credit=\App\Models\CustomerBookingCredit::sole();
    return ['/api/admin/customer-wallets/credits/'.$credit->id.'/bank-refund',[
        'amount_minor'=>10000,'request_key'=>(string)\Illuminate\Support\Str::uuid(),'reason'=>'Customer requests original card refund']];
}

it('downloads the booking payment document with its recorded currency and customer-facing fields', function () {
    $this->payment->forceFill(['currency'=>'AUD','notes'=>'Internal processing reference'])->saveQuietly();
    $path='/api/admin/payments/'.$this->payment->id.'/invoice';
    $response=$this->get($path)->assertOk()->assertHeader('content-type','application/pdf');
    expect($response->streamedContent())->toStartWith('%PDF-');
    $link=$this->postJson($path.'/document',['action'=>'link'])->assertOk()->json('data.url');
    $this->get($link)->assertOk()->assertSee('AUD 100.00')->assertDontSee('Internal processing reference');
    $this->postJson($path.'/document',['action'=>'revoke'])->assertOk();
    $this->get($link)->assertNotFound();
    $html=view('pdfs.payment-invoice',['payment'=>$this->payment,'date'=>'2026-11-11'])->render();
    expect($html)->toContain('AUD 100.00')->not->toContain('Internal processing reference');
    $owner=User::factory()->create(['status'=>User::ACTIVE]);
    $owner->assignRole('provider_admin');
    $this->actingAs($owner)->getJson($path)->assertNotFound();
    $this->postJson($path.'/document',['action'=>'link'])->assertNotFound();
});

function refundPreviewForTest(): string {
    return test()->getJson('/api/admin/payments/'.test()->payment->id.'/refund-preview')->assertOk()->json('data.fingerprint');
}
it('shows separate actual costs and their saved payer without changing the payment',function(){
    $this->payment->forceFill(['processing_cost'=>['status'=>'confirmed','payer'=>'bookboll','currency'=>'QAR','amount_minor'=>622,
        'settlement_currency'=>'AUD','settlement_fee_minor'=>259,'balance_transaction_id'=>'txn_detail','charge_amount_minor'=>10000,'settlement_amount_minor'=>4166],
        'dispute_costs'=>['dp_detail'=>['currency'=>'AUD','payer'=>'bookboll','amount_minor'=>2500,'original_amount_minor'=>6001]]])->saveQuietly();
    $before=$this->payment->fresh()->getRawOriginal();
    $data=$this->getJson('/api/admin/payments/'.$this->payment->id.'/details?row_id='.$this->payment->id.':platform')->assertOk()->json('data');
    expect(array_column($data['cost_components'],'settlement_amount_minor'))->toBe([259,2500])
        ->and($data['cost_components'][0]['amount_minor'])->toBe(622)
        ->and($data['cost_components'][1]['amount_minor'])->toBe(6001)
        ->and($data['cost_components'][1]['payer'])->toBe('bookboll')
        ->and($this->payment->fresh()->getRawOriginal())->toBe($before);
    $fee=collect([$data['payment'],...$data['connected_transactions']])->pluck('gateway_fee')->filter()->first();
    expect($fee['amount'])->toEqual(6.22)->and($fee['settlement_amount'])->toEqual(2.59);
});
function submitRefundForTest(string $fingerprint) {
    return test()->postJson('/api/admin/payments/'.test()->payment->id.'/refund', ['fingerprint'=>$fingerprint,'reason'=>'requested_by_customer','requested_for'=>'bookboll']);
}

it('credits all selected shared-deposit bookings immediately and preserves collected cash', function () {
    $this->payment->ownedAllocations()->delete();
    $this->payment->forceFill(['type'=>'deposit','amount'=>10])->saveQuietly();
    $second=Booking::withoutEvents(function () { $b=$this->booking->replicate();$b->uuid=(string)\Illuminate\Support\Str::uuid();$b->booking_id='QA-DEPOSIT-SECOND';$b->save();return $b; });
    $other=Payment::withoutEvents(function () use ($second) { $p=$this->payment->replicate();$p->booking_id=$second->id;$p->payment_id='QA-DEPOSIT-SECOND';$p->save();return $p; });
    $arrival=Payment::withoutEvents(fn()=>Payment::create(['booking_id'=>$this->booking->id,'user_id'=>$this->customer->id,'type'=>'remaining','amount'=>90,'currency'=>'QAR','method'=>'cash','status'=>'pending','payment_id'=>'QA-ARRIVAL','financial_context'=>$this->context]));
    $paid=Payment::withoutEvents(fn()=>Payment::create(['booking_id'=>$second->id,'user_id'=>$this->customer->id,'type'=>'remaining','amount'=>90,'currency'=>'QAR','method'=>'cash','status'=>'paid','payment_id'=>'QA-COLLECTED','financial_context'=>$this->context]));
    verifiedRefundReceipt($this->payment);verifiedRefundReceipt($other);
    $this->gateway->data['amount']=2000;$this->gateway->resultStatus='pending';
    $fingerprint=refundPreviewForTest();
    $response=$this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',['fingerprint'=>$fingerprint,'reason'=>'requested_by_customer','requested_for'=>'provider','cancel_booking_ids'=>[$this->booking->id,$second->id]])->assertOk()
        ->assertJsonPath('data.policy_version',4)->assertJsonPath('data.retains_bookboll_fee',true);
    expect($this->gateway->calls)->toBe(0)->and(creditBalanceForTest())->toBe(2000);
    app(PaymentRefundService::class)->sync(PaymentRefund::first());
    expect($this->booking->fresh()->status)->toBe('cancelled')->and($second->fresh()->status)->toBe('cancelled')
        ->and($arrival->fresh()->status)->toBe('cancelled')->and($arrival->fresh()->amount)->toBe('90.00')
        ->and($paid->fresh()->status)->toBe('paid')->and($other->fresh()->status)->toBe('refunded')
        ->and($this->booking->history()->where('action','booking_cancelled')->count())->toBe(1)
        ->and($this->booking->fresh()->cancelled_by)->toBe($this->admin->id);
    $this->putJson('/api/admin/bookings/'.$this->booking->id.'/dashboard',['booking_status'=>'confirmed'])->assertStatus(409);
    expect($this->booking->fresh()->status)->toBe('cancelled');
});

it('keeps the booking and arrival payment unchanged when deposit credit lacks settlement evidence', function () {
    $this->payment->ownedAllocations()->delete();
    $this->payment->forceFill(['type'=>'deposit','amount'=>10,'processing_cost'=>null])->saveQuietly();
    $arrival=Payment::withoutEvents(fn()=>Payment::create(['booking_id'=>$this->booking->id,'user_id'=>$this->customer->id,'type'=>'remaining','amount'=>90,'currency'=>'QAR','method'=>'cash','status'=>'pending','payment_id'=>'QA-ARRIVAL','financial_context'=>$this->context]));
    $this->gateway->data['amount']=1000;
    submitRefundForTest(refundPreviewForTest())->assertConflict();
    expect($this->booking->fresh()->status)->toBe('confirmed')->and($arrival->fresh()->status)->toBe('pending')
        ->and(PaymentRefund::count())->toBe(0)->and(creditBalanceForTest())->toBe(0)->and($this->gateway->calls)->toBe(0);
    $this->putJson('/api/admin/bookings/'.$this->booking->id.'/payments/'.$arrival->id.'/collect',['method'=>'cash'])->assertOk();
});

it('loads related allocations independently of table filters and preserves original amount', function () {
    $this->payment->forceFill(['notes'=>'Original collection note', 'financial_context'=>$this->context+['audit_evidence'=>str_repeat('history ',10000)]])->saveQuietly();
    $response = $this->getJson('/api/admin/payments/'.$this->payment->id.'/details?row_id='.$this->payment->id.':platform')->assertOk();
    expect($response->json('data.payment.amount'))->toEqual(20)
        ->and($response->json('data.connected_transactions.0.amount'))->toEqual(80)
        ->and($response->json('data.payment.receipt_amount'))->toEqual(100)
        ->and($response->json('data.can_request_refund'))->toBeTrue()
        ->and($response->json('data.payment.notes'))->toBe('Original collection note');
    $page = $this->getJson('/api/admin/payments/dashboard?report_version=2')->assertOk()->json('data.payments.data.0');
    expect($page)->not->toHaveKey('financial_context')->not->toHaveKey('owned_allocations')->not->toHaveKey('notes');
    $this->getJson('/api/admin/payments/'.$this->payment->id.'/details?row_id=999999:platform')->assertNotFound();
});

it('credits the full original charge once without changing on-site balances or original amounts', function () {
    $arrival = Payment::withoutEvents(fn()=>Payment::create(['booking_id'=>$this->booking->id,'user_id'=>$this->customer->id,'type'=>'remaining',
        'amount'=>50,'currency'=>'QAR','method'=>'cash','status'=>'pending','payment_id'=>'ARRIVAL','financial_context'=>$this->context]));
    $fingerprint = refundPreviewForTest();
    submitRefundForTest($fingerprint)->assertOk()->assertJsonPath('data.status','succeeded');
    submitRefundForTest($fingerprint)->assertOk()->assertJsonPath('data.status','succeeded');
    $link=$this->postJson('/api/admin/payments/'.$this->payment->id.'/refund/document',['action'=>'link'])->assertOk()->json('data.url');
    $this->get($link)->assertOk()->assertSee('Bookboll credit')->assertSee('QAR 100.00');
    $this->get($link.'/pdf')->assertOk()->assertHeader('content-type','application/pdf');
    expect($this->gateway->calls)->toBe(0)->and(creditBalanceForTest())->toBe(10000)->and(PaymentRefund::count())->toBe(1)
        ->and($this->payment->fresh()->status)->toBe('refunded')->and($this->payment->fresh()->amount)->toBe('100.00')
        ->and($this->payment->fresh()->paid_at->format('Y-m-d H:i:s'))->toBe('2026-11-11 12:00:00')
        ->and($arrival->fresh()->status)->toBe('pending')->and($this->booking->fresh()->status)->toBe('confirmed');
    $this->getJson('/api/admin/payments/'.$this->payment->id.'/details?row_id='.$this->payment->id.':platform')->assertOk()
        ->assertJsonPath('data.refund.status','succeeded')->assertJsonPath('data.refund.delivery_method','bookboll_credit')
        ->assertJsonPath('data.refund.receipt_url',null)
        ->assertJsonPath('data.can_request_refund',false);
    $this->getJson('/api/admin/payments/dashboard?report_version=2&status=refunded')->assertOk()
        ->assertJsonPath('data.summary.0.bookboll_received',0)->assertJsonPath('data.payments.total',2);
});

it('records a customer request and returns the entire charge once in its original currency', function () {
    $this->travelTo(\Carbon\Carbon::parse('2026-11-01'));
    $url = '/api/admin/payments/'.$this->payment->id.'/refund';
    $request = ['fingerprint' => refundPreviewForTest(), 'reason' => 'requested_by_customer', 'requested_for' => 'customer'];
    $this->postJson($url, $request)->assertOk()->assertJsonPath('data.requested_for_label', 'Customer');
    $this->postJson($url, $request)->assertOk();
    $refund = PaymentRefund::sole();
    expect($refund->requested_for)->toBe('customer')->and((int) $refund->requested_by)->toBe(auth()->id())
        ->and((int) $refund->amount_minor)->toBe(10000)->and($refund->currency)->toBe('QAR')
        ->and(creditBalanceForTest())->toBe(10000)->and($this->gateway->data['amount_refunded'])->toBe(0)->and($this->gateway->calls)->toBe(0);
    $this->getJson('/api/admin/payments/dashboard?report_version=2&refund_for=customer')
        ->assertOk()->assertJsonPath('data.payments.total', 2);
});

it('rejects provider and non-admin platform bank refunds even with payment permissions', function () {
    [$path,$body]=bankRefundForTest();
    foreach (['provider_admin','facility_admin','staff','platform_staff','country_admin'] as $role) {
        $actor = User::factory()->create(['status'=>User::ACTIVE]); $actor->assignRole($role);
        $this->actingAs($actor)->postJson($path,$body)->assertForbidden();
        expect(creditBalanceForTest())->toBe(10000);
    }
    expect($this->gateway->calls)->toBe(0)->and(\App\Models\CustomerCreditBankRefund::count())->toBe(0);
});

it('shows a legacy direct provider receipt but requires review before pooled credit', function () {
    $owner = User::factory()->create(['status'=>User::ACTIVE]);
    $owner->assignRole('provider_admin');
    $business = Business::create(['owner_id'=>$owner->id,'name'=>'Connect refund QA','username'=>'connect-refund-qa','status'=>'active','plan'=>'free']);
    BusinessMembership::create(['business_id'=>$business->id,'user_id'=>$owner->id,'role'=>'owner','scope'=>'all','status'=>'active']);
    $this->venue->forceFill(['operator_type'=>'provider','business_id'=>$business->id,'owner_user_id'=>$owner->id])->save();
    $context = array_merge($this->context, ['operator'=>'provider','business_id'=>$business->id,'business_name'=>$business->name,'connect_destination'=>'acct_refund_qa','net_fee_minor'=>2000]);
    $this->booking->forceFill(['financial_context'=>$context])->saveQuietly();
    $this->payment->forceFill(['financial_context'=>$context])->saveQuietly();
    $this->payment->ownedAllocations()->update(['basis'=>'provider_booking_quote']);
    $this->gateway->data['transfer_data'] = ['destination'=>'acct_refund_qa'];
    $this->getJson('/api/admin/payments/'.$this->payment->id.'/details?row_id='.$this->payment->id.':venue')->assertOk()
        ->assertJsonPath('data.payment.amount',80)->assertJsonPath('data.payment.recipient_kind','provider')
        ->assertJsonPath('data.connected_transactions.0.amount',20)->assertJsonPath('data.payment.receipt_amount',fn($value)=>(float)$value === 100.0);
    submitRefundForTest(refundPreviewForTest())->assertConflict();
    expect($this->gateway->calls)->toBe(0)->and(PaymentRefund::count())->toBe(0)
        ->and($this->payment->fresh()->status)->toBe('paid')->and(creditBalanceForTest())->toBe(0);
});

it('also refuses a provider identity carrying an admin role', function () {
    $actor = User::factory()->create(['status'=>User::ACTIVE,'owner_user_id'=>$this->customer->id]); $actor->assignRole('admin');
    $this->actingAs($actor)->getJson('/api/admin/payments/'.$this->payment->id.'/refund-preview')->assertForbidden();
});

it('does not expose another business connected payment or allow forged detail IDs', function () {
    $provider = User::factory()->create(['status'=>User::ACTIVE]); $provider->assignRole('provider_admin');
    $business = Business::create(['owner_id'=>$provider->id,'name'=>'Private business','username'=>'private-refund','status'=>'active','plan'=>'free']);
    $this->actingAs($provider)->getJson('/api/admin/payments/'.$this->payment->id.'/details')->assertNotFound();
    $this->venue->forceFill(['owner_user_id'=>$provider->id,'business_id'=>$business->id,'operator_type'=>'provider'])->save();
    $this->payment->forceFill(['financial_context'=>array_merge($this->context,['operator'=>'provider','business_id'=>$business->id])])->saveQuietly();
    $other = Payment::withoutEvents(fn()=>Payment::create(['booking_id'=>$this->booking->id,'user_id'=>$this->customer->id,'type'=>'remaining',
        'amount'=>90,'currency'=>'QAR','method'=>'cash','status'=>'paid','payment_id'=>'OTHER-BUSINESS',
        'financial_context'=>['operator'=>'provider','business_id'=>$business->id+1]]));
    $response = $this->getJson('/api/admin/payments/'.$this->payment->id.'/details')->assertOk();
    expect(collect($response->json('data.connected_transactions'))->pluck('payment_id')->all())->not->toContain('OTHER-BUSINESS');
    $this->getJson('/api/admin/payments/'.$other->id.'/details')->assertNotFound();
});

it('rechecks every refund page, replacing the partial embedded list', function () {
    $client=Mockery::mock(\Stripe\StripeClient::class)->makePartial();
    $charges=Mockery::mock();
    $refunds=Mockery::mock();
    $client->shouldReceive('getService')->with('charges')->andReturn($charges);
    $client->shouldReceive('getService')->with('refunds')->andReturn($refunds);
    $charges->shouldReceive('retrieve')->once()->andReturn(\Stripe\Charge::constructFrom([
        'id'=>'ch_multiple','refunds'=>['data'=>[['id'=>'re_first']],'has_more'=>true],
    ]));
    $list=Mockery::mock();
    $refunds->shouldReceive('all')->once()->andReturn($list);
    $list->shouldReceive('autoPagingIterator')->once()->andReturn((function(){
        for ($i=1;$i<=101;$i++) yield \Stripe\Refund::constructFrom(['id'=>'re_'.$i]);
    })());
    $gateway=new class($client) extends StripeRefundGateway {
        public function __construct(private \Stripe\StripeClient $fixture) {}
        protected function client(): \Stripe\StripeClient { return $this->fixture; }
    };
    $history=$gateway->charge('ch_multiple',null)['refunds'];
    expect($history['has_more'])->toBeFalse()->and($history['data'])->toHaveCount(101)
        ->and($history['data'][100]['id'])->toBe('re_101');
});

it('rechecks the entire charge after a timeout without initiating another refund', function () {
    $this->payment->forceFill(['payment_intent_id'=>'pi_fixture'])->saveQuietly();
    [$path,$body]=bankRefundForTest();
    $this->gateway->timeout=true;
    $this->postJson($path,$body)->assertOk()->assertJsonPath('data.status','unknown');
    $check='/api/admin/customer-wallets/payments/'.$this->payment->id.'/reconciliation';
    $this->getJson($check)->assertOk()->assertJsonPath('data.verified',false);
    $this->getJson($check)->assertJsonPath('data.missing_update',true)->assertJsonPath('data.last_checked_at',null);
    $history=&$this->gateway->data['refunds'];
    $history['has_more']=true;
    $history['data'][0]+=['payment_intent'=>'pi_fixture','balance_transaction'=>['id'=>'txn_refund','source'=>'re_fixture','net'=>-4000,'currency'=>'aud']];
    $this->postJson($check)->assertOk()->assertJsonPath('data.verified',false);
    $history['has_more']=false;
    $history['data'][]=$history['data'][0];
    $this->postJson($check)->assertOk()->assertJsonPath('data.verified',false);
    array_pop($history['data']);
    $history['data'][0]['amount']--;
    $this->postJson($check)->assertOk()->assertJsonPath('data.verified',false);
    expect(\App\Models\CustomerCreditBankRefund::sole()->status)->toBe('unknown');
    $history['data'][0]['amount']++;
    foreach (['super_admin','admin'] as $role) {
        $actor=User::factory()->create(['status'=>User::ACTIVE]);
        $actor->assignRole($role);
        $this->actingAs($actor)->postJson($check)->assertOk()->assertJsonPath('data.verified',true)
            ->assertJsonPath('data.missing_update',false)->assertJsonStructure(['data'=>['last_checked_at']])
            ->assertJsonPath('data.returned_minor',10000)->assertJsonPath('data.card_status','Card refunded');
    }
    expect($this->gateway->calls)->toBe(1)->and(creditBalanceForTest())->toBe(0);
    $entries=DB::table('bookboll_treasury_entries')->where('type','customer_credit_bank_refund');
    (clone $entries)->orderBy('id')->limit(1)->increment('amount_minor',1);
    $this->getJson($check)->assertOk()->assertJsonPath('data.verified',false);
    $this->postJson($check)->assertOk()->assertJsonPath('data.verified',true);
    expect((int)$entries->sum('amount_minor'))->toBe(-4000)->and($this->gateway->calls)->toBe(1);
    $history['data'][0]['status']='pending';
    $this->postJson($check)->assertOk()->assertJsonPath('data.verified',false)->assertJsonPath('data.card_status','Card refunded');
    foreach (['provider_admin','platform_staff'] as $role) {
        $actor=User::factory()->create(['status'=>User::ACTIVE]);
        $actor->assignRole($role);
        $this->actingAs($actor)->getJson($check)->assertForbidden();
        $this->postJson($check)->assertForbidden();
    }
});

it('keeps issued credit separate from pending and failed bank conversion', function () {
    [$path,$body]=bankRefundForTest();
    $this->gateway->resultStatus='pending';
    $this->postJson($path,$body)->assertOk()->assertJsonPath('data.status','pending');
    expect($this->payment->fresh()->status)->toBe('refunded')->and(creditBalanceForTest())->toBe(0);
    $this->gateway->data['refunds']['data'][0]['status']='failed';
    $id=\App\Models\CustomerCreditBankRefund::sole()->id;
    $this->postJson('/api/admin/customer-wallets/bank-refunds/'.$id.'/refresh')->assertOk()->assertJsonPath('data.status','failed');
    expect($this->payment->fresh()->status)->toBe('refunded')->and(creditBalanceForTest())->toBe(10000)->and($this->gateway->calls)->toBe(1);
});

it('recovers an accepted wallet bank refund after timeout without another money-moving request', function () {
    [$path,$body]=bankRefundForTest();
    $this->gateway->timeout=true;
    $this->postJson($path,$body)->assertOk()->assertJsonPath('data.status','unknown');
    expect(creditBalanceForTest())->toBe(0);
    $id=\App\Models\CustomerCreditBankRefund::sole()->id;
    $this->postJson('/api/admin/customer-wallets/bank-refunds/'.$id.'/refresh')->assertOk()->assertJsonPath('data.status','succeeded');
    $this->postJson($path,$body)->assertOk()->assertJsonPath('data.status','succeeded');
    expect($this->payment->fresh()->status)->toBe('refunded')->and(creditBalanceForTest())->toBe(0)->and($this->gateway->calls)->toBe(1);
});

it('updates wallet bank refunds through replay-safe processor events without duplicating credit', function () {
    [$path,$body]=bankRefundForTest();
    $this->gateway->resultStatus='pending';
    $this->postJson($path,$body)->assertOk();
    $this->gateway->data['refunds']['data'][0]['status']='succeeded';
    $event=\Stripe\Event::constructFrom(['id'=>'evt_refund','type'=>'refund.updated','data'=>['object'=>['charge'=>'ch_refund_fixture']]]);
    app(PaymentRefundService::class)->webhook($event);
    app(\App\Services\BusinessWalletProcessor::class)->webhook($event);
    app(PaymentRefundService::class)->webhook($event);
    app(\App\Services\BusinessWalletProcessor::class)->webhook($event);
    expect(\App\Models\CustomerCreditBankRefund::sole()->status)->toBe('succeeded')
        ->and($this->payment->fresh()->status)->toBe('refunded')->and(PaymentRefund::count())->toBe(1)
        ->and(creditBalanceForTest())->toBe(0)->and($this->gateway->calls)->toBe(1);
});

it('rejects changed payment facts, mismatched processor amounts and previous partial refunds', function () {
    $fingerprint = refundPreviewForTest();
    $this->payment->forceFill(['financial_context'=>array_merge($this->context,['business_name'=>'Updated label'])])->saveQuietly();
    submitRefundForTest($fingerprint)->assertStatus(409);
    $this->gateway->data['amount'] = 10100;
    $this->getJson('/api/admin/payments/'.$this->payment->id.'/refund-preview')->assertStatus(422);
    $this->gateway->data['amount'] = 10000; $this->gateway->data['amount_refunded'] = 1000;
    $this->getJson('/api/admin/payments/'.$this->payment->id.'/refund-preview')->assertStatus(409);
    expect($this->gateway->calls)->toBe(0);
});

it('blocks cash, unpaid and disputed payments from refunds', function () {
    $this->payment->forceFill(['method'=>'cash'])->saveQuietly();
    $this->getJson('/api/admin/payments/'.$this->payment->id.'/refund-preview')->assertStatus(422);
    $this->payment->forceFill(['method'=>'online','status'=>'pending'])->saveQuietly();
    $this->getJson('/api/admin/payments/'.$this->payment->id.'/refund-preview')->assertStatus(422);
    $this->payment->forceFill(['status'=>'paid'])->saveQuietly(); $this->gateway->data['disputed'] = true;
    $this->getJson('/api/admin/payments/'.$this->payment->id.'/refund-preview')->assertStatus(422);
});

it('blocks real refunds in the workspace even when a gateway is configured', function () {
    config(['preview.enabled'=>true, 'preview.workspace'=>true, 'preview.admin_email'=>$this->admin->email]);
    $this->getJson('/api/admin/payments/'.$this->payment->id.'/refund-preview')->assertStatus(409);
    expect($this->gateway->calls)->toBe(0)->and(PaymentRefund::count())->toBe(0);
});

it('inherits original Stripe receipts on legacy allocation rows without inventing pooled refund backing', function (bool $explicit) {
    $this->payment->ownedAllocations()->delete();
    $context = array_merge($this->context, ['operator'=>'provider','business_id'=>987]);
    $this->payment->forceFill(['financial_context'=>$context,'stripe_receipt_url'=>'https://pay.stripe.com/receipts/fixture'])->saveQuietly();
    $children = collect();
    foreach (['booking_commission'=>20,'booking_earning'=>80] as $type=>$amount) {
        $children->push(Payment::withoutEvents(fn()=>Payment::create(['booking_id'=>$this->booking->id,'user_id'=>$this->customer->id,
            'type'=>$type,'amount'=>$amount,'currency'=>'QAR','method'=>'online','status'=>'paid','date'=>'2026-11-11',
            'payment_id'=>$type,'financial_context'=>$explicit ? $context+['receipt_ids'=>[$this->payment->id]] : $context])));
    }
    $this->getJson('/api/admin/payments/dashboard?report_version=2')->assertOk()
        ->assertJsonPath('data.payments.total',2)->assertJsonPath('data.payments.data.0.stripe_receipt_url','https://pay.stripe.com/receipts/fixture');
    $this->getJson('/api/admin/payments/'.$children->first()->id.'/details')->assertOk()
        ->assertJsonPath('data.refund_source_payment_id',$this->payment->id)
        ->assertJsonCount(2,'data.connected_transactions');
    submitRefundForTest(refundPreviewForTest())->assertConflict();
    expect($this->payment->fresh()->status)->toBe('paid')->and(PaymentRefund::count())->toBe(0)->and($this->gateway->calls)->toBe(0);
    foreach ($children as $child) expect($child->fresh()->status)->toBe('paid');
    // Even when opened via a child without Stripe IDs, reveal another booking
    // settled by this charge and its separately stored fee/share records.
    $otherBooking = $this->booking->replicate(); $otherBooking->uuid = (string)\Illuminate\Support\Str::uuid();
    $otherBooking->booking_id = 'BK-OTHER-CHARGE'; $otherBooking->saveQuietly();
    $otherRoot = $this->payment->replicate(); $otherRoot->booking_id = $otherBooking->id; $otherRoot->payment_id = 'OTHER-ROOT'; $otherRoot->saveQuietly();
    foreach ($children as $child) {
        $copy = $child->replicate(); $copy->booking_id = $otherBooking->id; $copy->payment_id = 'OTHER-'.$child->type;
        $copy->financial_context = $context + ['receipt_ids'=>[$otherRoot->id]]; $copy->saveQuietly();
    }
    $this->getJson('/api/admin/payments/'.$children->first()->id.'/details')->assertOk()
        ->assertJsonCount(5,'data.connected_transactions');
})->with(['explicit receipt links'=>[true], 'conserving legacy pair'=>[false]]);

it('reviews and refunds all bookings sharing one Stripe charge as one operation', function () {
    $this->payment->ownedAllocations()->delete();
    $context = array_merge($this->context,['total_minor'=>5000,'fee_minor'=>1000]);
    $this->payment->forceFill(['amount'=>50,'financial_context'=>$context])->saveQuietly();
    $secondBooking = $this->booking->replicate(); $secondBooking->uuid = (string)\Illuminate\Support\Str::uuid(); $secondBooking->booking_id = 'BK-SECOND-REFUND'; $secondBooking->saveQuietly();
    $second = $this->payment->replicate(); $second->booking_id = $secondBooking->id; $second->payment_id = 'SECOND-CHARGE-RECORD'; $second->saveQuietly();
    foreach ([$this->payment,$second] as $payment) $payment->ownedAllocations()->createMany([
        ['bucket'=>'platform','amount_minor'=>1000,'currency'=>'QAR','fee_rate'=>20,'basis'=>'saved_quote'],
        ['bucket'=>'venue','amount_minor'=>4000,'currency'=>'QAR','fee_rate'=>20,'basis'=>'saved_quote']]);
    $this->getJson('/api/admin/payments/'.$this->payment->id.'/details?row_id='.$this->payment->id.':platform')->assertOk()
        ->assertJsonCount(3,'data.connected_transactions');
    $preview = $this->getJson('/api/admin/payments/'.$this->payment->id.'/refund-preview')->assertOk()
        ->assertJsonCount(2,'data.payments')->assertJsonPath('data.amount',100);
    verifiedRefundReceipt($this->payment);verifiedRefundReceipt($second);
    submitRefundForTest(refundPreviewForTest())->assertOk();
    expect($this->gateway->calls)->toBe(0)->and(creditBalanceForTest())->toBe(10000)->and($second->fresh()->status)->toBe('refunded');
});

it('blocks legacy provider wallet credits that cannot be tied to an exact receipt reversal', function () {
    \App\Models\WalletTransaction::withoutEvents(fn()=>\App\Models\WalletTransaction::create([
        'uuid'=>(string)\Illuminate\Support\Str::uuid(),'owner_user_id'=>$this->customer->id,'type'=>'booking_online','direction'=>'credit',
        'source_id'=>(string)$this->booking->id,'amount'=>100,'provider_share'=>80,'platform_fee'=>20,'currency'=>'QAR','status'=>'completed']));
    $this->getJson('/api/admin/payments/'.$this->payment->id.'/refund-preview')->assertStatus(409);
    $this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',['fingerprint'=>str_repeat('a',64),'reason'=>'duplicate','requested_for'=>'bookboll'])->assertStatus(409);
    expect($this->gateway->calls)->toBe(0)->and(PaymentRefund::count())->toBe(0);
});

it('allows a platform admin and preserves original collection timestamps', function () {
    $this->admin->syncRoles(['admin']);
    $before = $this->payment->fresh()->updated_at->toDateTimeString();
    $this->travel(1)->days();
    submitRefundForTest(refundPreviewForTest())->assertOk()->assertJsonPath('data.status','succeeded');
    expect($this->payment->fresh()->updated_at->toDateTimeString())->toBe($before)
        ->and($this->payment->fresh()->paymentRefund->requested_by)->toBe($this->admin->id);
    $this->travelBack();
});

it('applies the venue-local refundable window at its exact boundary and retains online deposits', function ($seconds, $type, $expected) {
    $this->venue->forceFill(['timezone_override'=>'Asia/Qatar'])->save();
    $this->booking->forceFill(['date'=>'2026-12-20', 'start_time'=>'18:00:00',
        'creation_context'=>array_replace($this->booking->creation_context,
            ['refundable_window'=>['hours'=>48,'timezone'=>'Asia/Qatar']])])->saveQuietly();
    $this->venue->forceFill(['timezone_override'=>'America/Toronto'])->save();
    $this->payment->update(['type'=>$type]);
    $this->travelTo(\Carbon\Carbon::parse('2026-12-18 18:00:00', 'Asia/Qatar')->addSeconds($seconds));
    $this->actingAs($this->customer);
    $request = ['booking_id'=>$this->booking->id];
    $estimate = $this->getJson('/api/customer/bookings/cancellation-preview?'.http_build_query($request))
        ->assertOk()->assertJsonPath('data.refund_minor', $expected)->json('data');
    $request['fingerprint'] = $estimate['fingerprint'];
    $state = $expected ? 'credited' : 'none';
    $this->postJson('/api/customer/bookings/cancel', $request)->assertOk()
        ->assertJsonPath('data.cancellation.state', $state)->assertJsonPath('data.booking.id', $this->booking->id);
    $this->postJson('/api/customer/bookings/cancel', $request)->assertOk()->assertJsonPath('data.booking.status', 'cancelled');
    expect($this->booking->fresh()->status)->toBe('cancelled')->and(creditBalanceForTest())->toBe($expected)->and($this->gateway->data['amount_refunded'])->toBe(0)
        ->and($this->gateway->calls)->toBe(0)
        ->and($this->payment->fresh()->status)->toBe($expected ? 'refunded' : 'paid');
})->with([[0,'full',10000], [1,'full',0], [-3600,'deposit',0], [-1,'remaining',10000]]);

it('requires a new confirmation if the refundable deadline passed during review and enforces ownership', function () {
    $this->travelTo(\Carbon\Carbon::parse('2026-11-09 09:59:59', config('app.timezone')));
    $url = '/api/customer/bookings/cancellation-preview?booking_id='.$this->booking->id;
    $this->actingAs($this->admin)->getJson($url)->assertNotFound();
    $preview = $this->actingAs($this->customer)->getJson($url)->assertOk()->json('data');
    $this->travel(2)->seconds();
    $this->postJson('/api/customer/bookings/cancel', ['booking_id'=>$this->booking->id,'fingerprint'=>$preview['fingerprint']])->assertConflict();
    expect($this->booking->fresh()->status)->toBe('confirmed')->and($this->gateway->calls)->toBe(0);
});

it('keeps a paid legacy booking and its funds intact if the refund agreement is missing', function () {
    $this->booking->forceFill(['creation_context'=>['version'=>1,'channel'=>'marketplace']])->saveQuietly();
    $this->actingAs($this->customer);
    $request = ['booking_id'=>$this->booking->id];
    $preview = $this->getJson('/api/customer/bookings/cancellation-preview?'.http_build_query($request))
        ->assertOk()->assertJsonPath('data.review',true)->assertJsonPath('data.early',null)->json('data');
    $this->postJson('/api/customer/bookings/cancel', $request+['fingerprint'=>$preview['fingerprint']])->assertConflict();
    expect($this->booking->fresh()->status)->toBe('confirmed')
        ->and($this->payment->fresh()->status)->toBe('paid')
        ->and(PaymentRefund::count())->toBe(0)->and($this->gateway->calls)->toBe(0);
});

it('refunds only the cancelled slot on a shared charge and refunds its sibling independently', function () {
    $this->travelTo(\Carbon\Carbon::parse('2026-11-01'));
    $second = Booking::withoutEvents(function () {
        $b = $this->booking->replicate(); $b->uuid = (string)\Illuminate\Support\Str::uuid(); $b->booking_id='SECOND-SLOT'; $b->save(); return $b;
    });
    $p = Payment::withoutEvents(function () use ($second) {
        $p = $this->payment->replicate(); $p->booking_id=$second->id; $p->payment_id='SECOND-CHARGE-PART'; $p->save(); return $p;
    });
    $this->gateway->data['amount'] = 20000;
    $this->actingAs($this->customer);
    foreach ([$this->booking,$second] as $index=>$booking) {
        $preview=$this->getJson('/api/customer/bookings/cancellation-preview?booking_id='.$booking->id)->assertOk()->json('data');
        $this->postJson('/api/customer/bookings/cancel',['booking_id'=>$booking->id,'fingerprint'=>$preview['fingerprint']])
            ->assertOk()->assertJsonPath('data.cancellation.state','credited');
        if (!$index) expect($p->fresh()->status)->toBe('paid')->and($second->fresh()->status)->toBe('confirmed');
        expect(creditBalanceForTest())->toBe(($index+1)*10000)->and($this->gateway->calls)->toBe(0);
    }
    expect(PaymentRefund::count())->toBe(2);
});


it('shows verified customer refund amounts without describing dispute losses as refunds', function () {
    $this->payment->forceFill(['processor_adjustment'=>['state'=>'refunded','loss_minor'=>3000]])->saveQuietly();
    expect(\App\Support\ReceiptRefundEvidence::forPayment($this->payment->fresh()))->toMatchArray(['amount'=>30.0,'currency'=>'QAR']);
    $this->payment->forceFill(['processor_adjustment'=>['state'=>'refunded','loss_minor'=>3000,'dispute_id'=>'dp_lost','dispute_status'=>'lost']])->saveQuietly();
    expect(\App\Support\ReceiptRefundEvidence::forPayment($this->payment->fresh()))->toBeNull();
    $this->payment->forceFill(['processor_adjustment'=>null])->saveQuietly();
    submitRefundForTest(refundPreviewForTest())->assertOk();
    expect(\App\Support\ReceiptRefundEvidence::forPayment($this->payment->fresh()))->toMatchArray(['amount'=>100.0,'currency'=>'QAR']);
    $response=$this->getJson('/api/admin/payments/'.$this->payment->id.'/details')->assertOk();
    expect(collect($response->json('data.checkout_payment.bookings'))->flatMap(fn($b)=>$b['allocations'])->pluck('refund_evidence')->filter()->first())->toMatchArray(['amount'=>100.0,'currency'=>'QAR']);
});


function fundedCreditRefundFixture($t, bool $provider=false): void
{
    $t->travelTo(\Carbon\CarbonImmutable::parse('2026-12-07 12:00:00','UTC'));
    $t->account=app(\App\Services\BookbollTreasury::class)->account('recorded');
    $context=['version'=>2,'operator'=>$provider?'provider':'bookboll','channel'=>'marketplace','wallet_version'=>2,
        'processing_fee_policy'=>\App\Services\StripeProcessingFees::POLICY,'payment_recorded_at'=>now()->subDay()->toDateTimeString(),'total_minor'=>10000,'net_fee_minor'=>1000,'currency'=>'QAR'];
    if($provider){
        $t->owner=User::factory()->create(['status'=>User::ACTIVE]);$t->owner->assignRole('provider_admin');
        $t->business=Business::create(['name'=>'Credit refund owner','username'=>'credit-refund-owner','owner_id'=>$t->owner->id,'status'=>'active']);
        $context['business_id']=$t->business->id;
        $t->venue->forceFill(['owner_user_id'=>$t->owner->id,'business_id'=>$t->business->id,'operator_type'=>'provider'])->save();
    }
    $t->booking->forceFill(['date'=>'2027-01-20','financial_context'=>$context,'creation_context'=>['channel'=>'marketplace','refundable_window'=>['hours'=>24,'timezone'=>'UTC']]])->saveQuietly();
    $cost=['status'=>'confirmed','payer'=>$provider?'provider':'bookboll','currency'=>'QAR','amount_minor'=>500,
        'payment_recorded_at'=>now()->subDay()->toDateTimeString(),'settlement_currency'=>'AUD','settlement_payment_minor'=>4000,'settlement_bookboll_fee_minor'=>400,'settlement_fee_minor'=>200,
        'balance_transaction_id'=>'txn_credit_refund','charge_amount_minor'=>10000,'settlement_amount_minor'=>4000,'exchange_rate'=>.4];
    $t->payment->forceFill(['financial_context'=>$context,'processing_cost'=>$cost,'paid_at'=>now()->subDay()])->saveQuietly();
    $t->payment->ownedAllocations()->delete();
    $buffer=Payment::withoutEvents(fn()=>Payment::forceCreate(['payment_id'=>'QA-CREDIT-BUFFER','user_id'=>$t->customer->id,'type'=>'full','method'=>'online','status'=>'paid','amount'=>100,'currency'=>'AUD','paid_at'=>now()->subDay(),'charge_id'=>'ch_credit_buffer',
        'financial_context'=>['operator'=>'bookboll','net_fee_minor'=>0,'processing_fee_policy'=>\App\Services\StripeProcessingFees::POLICY],
        'processing_cost'=>['status'=>'confirmed','payer'=>'bookboll','settlement_currency'=>'AUD','settlement_payment_minor'=>10000,'settlement_bookboll_fee_minor'=>0,'settlement_fee_minor'=>0,'balance_transaction_id'=>'txn_credit_buffer']]));
    \App\Services\StripeWalletAvailability::recordBankProof('po_credit_refund',now()->subHour(),[
        ['id'=>'txn_credit_refund','source'=>$t->payment->charge_id],['id'=>'txn_credit_buffer','source'=>'ch_credit_buffer']]);
    DB::table('bookboll_wise_deposits')->insert(['account_id'=>$t->account->id,'wise_reference'=>'wise_credit_refund','stripe_payout'=>'po_credit_refund','wise_balance'=>'qa','received_minor'=>13800,'company_minor'=>13800,'received_at'=>now()->subHour()]);
    if($provider){
        app(\App\Services\SettlementWalletLedger::class)->sync($t->payment->fresh());
        $t->wallet=app(\App\Services\BusinessWalletLedger::class)->wallet($t->business->id,'AUD');
        app(\App\Services\BusinessWalletLedger::class)->entry($t->wallet,'qa-credit-buffer','online_payment',2000,now()->subDay(),['stripe_settlement_required'=>false]);
    }
}

it('issues a funded credit refund once without a Stripe refund and preserves its backing',function(){
    fundedCreditRefundFixture($this);
    $funding=app(\App\Services\CreditRefundFunding::class)->preview(collect([$this->payment->fresh()]));
    $this->assertTrue($funding['available'], $funding['reason']??'Funded');
    $fingerprint=refundPreviewForTest();$before=app(\App\Services\BookbollWallet::class)->balances($this->account)['available_minor'];
    $body=['fingerprint'=>$fingerprint,'reason'=>'requested_by_customer','requested_for'=>'bookboll','delivery_method'=>'bookboll_credit','customer_agreed'=>true];
    $this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',$body)->assertOk()->assertJsonPath('data.delivery_method','bookboll_credit')->assertJsonPath('data.credit_amount_minor',10000)->assertJsonPath('data.credit_currency','QAR');
    $this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',$body)->assertOk();
    $this->service=app(\App\Services\CustomerBookingCredit::class);
    expect($this->gateway->calls)->toBe(0)->and(\App\Models\CustomerBookingCredit::count())->toBe(1)
        ->and($this->service->statement($this->customer)['balances'][0])->toMatchArray(['currency'=>'QAR','available_minor'=>10000])
        ->and($this->service->statement($this->customer)['backing']['available_minor'])->toBe(4000)
        ->and(app(\App\Services\BookbollWallet::class)->balances($this->account)['available_minor'])->toBe($before-4000);
    app(PaymentRefundService::class)->sync(PaymentRefund::first(),$this->gateway->data);
    expect($this->service->statement($this->customer)['backing']['available_minor'])->toBe(4000);
    $this->gateway->data['amount_refunded']=10000;
    $this->gateway->data['refunds']['data']=[['id'=>'re_external_after_credit','amount'=>10000,'status'=>'succeeded']];
    app(\App\Services\BusinessWalletProcessor::class)->reconcile($this->gateway->data);
    expect($this->service->statement($this->customer)['backing']['available_minor'])->toBe(0);
});

it('issues credit without an extra agreement field and preserves pending receipt backing',function(){
    fundedCreditRefundFixture($this);$fingerprint=refundPreviewForTest();
    $body=['fingerprint'=>$fingerprint,'reason'=>'requested_by_customer','requested_for'=>'bookboll','delivery_method'=>'bookboll_credit'];
    DB::table('bookboll_wise_deposits')->delete();
    $this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',$body)->assertOk();
    $this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',$body)->assertOk();
    $statement=app(\App\Services\CustomerBookingCredit::class)->statement($this->customer);
    expect(PaymentRefund::count())->toBe(1)->and($this->gateway->calls)->toBe(0)
        ->and($statement['balances'][0]['available_minor'])->toBe(10000)
        ->and($statement['backing']['pending_minor'])->toBe(4000);
});

it('reserves pending refund receipts, holds the receiving provider payout, and restores spent credit once',function(bool $paidOut,bool $providerRefund,bool $whileProcessing){
    fundedCreditRefundFixture($this,true);
    DB::table('stripe_wallet_payout_items')->where('charge_id',$this->payment->charge_id)->delete();
    $body=['fingerprint'=>refundPreviewForTest(),'reason'=>'requested_by_customer','requested_for'=>'provider','delivery_method'=>'bookboll_credit','customer_agreed'=>true];
    $this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',$body)->assertOk();
    $this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',$body)->assertOk();
    expect(app(\App\Services\BusinessWalletLedger::class)->balances($this->wallet)['available_minor'])->toBe(1400);
    $nextOwner=User::factory()->create();
    $nextBusiness=Business::create(['name'=>'New credit recipient','username'=>'new-credit-recipient','owner_id'=>$nextOwner->id,'status'=>'active']);
    $ctx=array_replace($this->booking->financial_context,['business_id'=>$nextBusiness->id]);
    $booking=Booking::withoutEvents(function() use($ctx) {
        $b=$this->booking->replicate();$b->forceFill(['uuid'=>(string)\Illuminate\Support\Str::uuid(),'booking_id'=>'QA-RESERVE-NEXT','financial_context'=>$ctx,'status'=>'confirmed']);$b->save();return $b;
    });
    Payment::withoutEvents(function() use($booking,$ctx) {
        $p=$this->payment->replicate();$p->forceFill(['booking_id'=>$booking->id,'payment_id'=>'QA-RESERVE-TENDER','status'=>'pending','financial_context'=>$ctx,'payment_refund_id'=>null,'charge_id'=>null,'payment_intent_id'=>null,'processing_cost'=>null,'paid_at'=>null]);$p->save();
    });
    $service=app(\App\Services\CustomerBookingCredit::class);
    $quote=app(\App\Services\CustomerCreditQuote::class)->create($this->customer,'QAR',10000);
    DB::transaction(function()use($service,$booking,$quote){$service->reserve($this->customer,[$booking->id],$quote['id']);$service->consumeBookings([$booking->id]);$service->consumeBookings([$booking->id]);});
    $recipient=app(\App\Services\BusinessWalletLedger::class)->wallet($nextBusiness->id,'AUD');
    $balance=app(\App\Services\BusinessWalletLedger::class)->balances($recipient);
    expect($balance['available_minor'])->toBe(0)->and($balance['under_process_minor'])->toBe(3600)
        ->and($service->statement($this->customer)['balances'][0]['available_minor'])->toBe(0);
    $walletStatement=app(\App\Services\BusinessWalletStatement::class);
    expect($walletStatement->paginate($recipient,[],$recipient->entries())->getCollection()->first()->statement_status)->toBe('Under process');
    expect(app(\App\Services\BookbollWallet::class)->statement($this->account)->firstWhere('type','booking_credit_income')['state'])->toBe('Under process');
    \App\Services\StripeWalletAvailability::recordBankProof('po_credit_refund',now()->subMinute(),[
        ['id'=>'txn_credit_refund','source'=>$this->payment->charge_id],['id'=>'txn_credit_buffer','source'=>'ch_credit_buffer']]);
    expect(app(\App\Services\BusinessWalletLedger::class)->balances($recipient)['available_minor'])->toBe(0);
    if(!$whileProcessing)$this->travel(7)->days();
    expect(app(\App\Services\BusinessWalletLedger::class)->balances($recipient)['available_minor'])->toBe($whileProcessing?0:3600);
    expect($walletStatement->paginate($recipient,[],$recipient->entries())->getCollection()->first()->statement_status)->toBe($whileProcessing?'Under process':'Completed');
    expect(app(\App\Services\BookbollWallet::class)->statement($this->account)->firstWhere('type','booking_credit_income')['state'])->toBe('Completed');
    if($paidOut){
        app(\App\Services\BusinessWalletLedger::class)->entry($recipient,'qa-recipient-paid-out','payout',-3600,now(),['stripe_settlement_required'=>false]);
        $this->account->update(['reserve_minor'=>20000]);
    }
    DB::transaction(function()use($service,$booking,$providerRefund){$service->cancelBooking($booking,true,false,$providerRefund);$service->cancelBooking($booking,true,false,$providerRefund);});
    expect(app(\App\Services\BusinessWalletLedger::class)->balances($recipient)['available_minor'])->toBe(($paidOut?-3600:0)-($providerRefund?400:0))
        ->and($service->statement($this->customer)['balances'][0]['available_minor'])->toBe(10000)
        ->and(\App\Models\CustomerBookingCredit::count())->toBe(1)->and($this->gateway->calls)->toBe(0);
    if($paidOut)expect($this->account->entries()->where('event_key','like','credit-return-advance:%')->sum('amount_minor'))->toBe($providerRefund?'-4000':'-3600');
})->with([[false,false,false],[true,false,false],[false,true,false],[true,true,false],[false,true,true]]);

it('instantly credits a pending receipt with a Bookboll shortfall and blocks unfunded payouts',function(){
    fundedCreditRefundFixture($this,true);
    DB::table('stripe_wallet_payout_items')->where('charge_id',$this->payment->charge_id)->delete();
    $this->wallet->entries()->where('event_key','qa-credit-buffer')->delete();
    $this->account->update(['reserve_minor'=>20000]);
    $funding=app(\App\Services\CreditRefundFunding::class)->preview(collect([$this->payment->fresh()]));
    expect($funding['available'])->toBeTrue()->and($funding['bookboll_shortfall_minor'])->toBeGreaterThan(0);
    $body=['fingerprint'=>refundPreviewForTest(),'reason'=>'requested_by_customer','requested_for'=>'provider','delivery_method'=>'bookboll_credit','customer_agreed'=>true];
    $this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',$body)->assertOk();
    $this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',$body)->assertOk();
    $service=app(\App\Services\CustomerBookingCredit::class);
    expect($service->statement($this->customer)['balances'][0]['available_minor'])->toBe(10000)
        ->and(\App\Models\CustomerBookingCredit::count())->toBe(1)
        ->and($this->account->entries()->where('type','credit_refund_advance')->sum('amount_minor'))->toBe('-600')
        ->and(app(\App\Services\BookbollWallet::class)->balances($this->account)['negative_minor'])->toBeLessThan(0)
        ->and($this->gateway->calls)->toBe(0);
    $statement = $this->getJson('/api/admin/business-wallets/'.$this->wallet->id.'/entries?statement=1&overview=1&type=advance')
        ->assertOk()->assertJsonCount(1,'data.entries.data')->assertJsonPath('data.entries.data.0.advance_minor',600)
        ->assertJsonPath('data.entries.data.0.amount_minor',0)->assertJsonPath('data.overview.debts.0.remaining',600)->json('data');
    expect(array_sum($statement['overview']['lines']))->toBe($statement['balances']['available_minor']);
    expect(fn()=>$service->assertPayoutBacking())->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class,'shortfall');
});

it('guarantees credit after provider funds were paid out and records the shortfall only once',function(){
    fundedCreditRefundFixture($this,true);
    $this->wallet->entries()->where('event_key','qa-credit-buffer')->delete();
    Payment::where('payment_id','QA-CREDIT-BUFFER')->delete();
    app(\App\Services\BusinessWalletLedger::class)->entry($this->wallet,'qa-already-paid-out','payout',-3400,now()->subMinute(),['stripe_settlement_required'=>false]);
    $funding=app(\App\Services\CreditRefundFunding::class)->preview(collect([$this->payment->fresh()]));
    expect($funding['available'])->toBeTrue()->and($funding['rows'][0]['provider_advance_minor'])->toBe(3600);
    $body=['fingerprint'=>refundPreviewForTest(),'reason'=>'requested_by_customer','requested_for'=>'provider','delivery_method'=>'bookboll_credit','customer_agreed'=>true];
    $this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',$body)->assertOk();
    $this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',$body)->assertOk();
    $this->getJson('/api/admin/bookboll-balance')->assertOk()->assertJsonPath('data.balances.advanced_minor',4000)
        ->assertJsonPath('data.balances.recovered_minor',0)->assertJsonPath('data.balances.provider_advances_minor',4000);
    $this->getJson('/api/admin/bookboll-balance/statement?movement=advance')->assertOk()
        ->assertJsonPath('data.entries.data.0.recovery.owed_minor',4000)
        ->assertJsonPath('data.entries.data.0.payment_id',$this->payment->id);
    expect($this->account->entries()->where('type','credit_refund_advance')->sum('amount_minor'))->toBe('-4000')
        ->and(\App\Models\BusinessWalletDebt::where('type','credit_refund_advance')->sum('amount_minor'))->toBe('4000')
        ->and(app(\App\Services\BookbollWallet::class)->balances($this->account)['negative_minor'])->toBe(-3600)
        ->and(app(\App\Services\BookbollWallet::class)->balances($this->account)['available_minor'])->toBe(0)
        ->and(app(\App\Services\CustomerBookingCredit::class)->statement($this->customer)['balances'][0]['available_minor'])->toBe(10000)
        ->and($this->gateway->calls)->toBe(0);
});

it('rejects credit when the original company allocation cannot be debited',function(){
    fundedCreditRefundFixture($this);
    $this->payment->forceFill(['processing_cost'=>array_merge($this->payment->processing_cost,['payer'=>'provider'])])->saveQuietly();
    $funding=app(\App\Services\CreditRefundFunding::class)->preview(collect([$this->payment->fresh()]));
    expect($funding['available'])->toBeFalse()->and(PaymentRefund::count())->toBe(0);
});

it('lets the admin refund a provider sale with the recorded fee allocation and no extra privileges',function(){
    fundedCreditRefundFixture($this,true);$fingerprint=refundPreviewForTest();
    $this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',['fingerprint'=>$fingerprint,'reason'=>'requested_by_customer','requested_for'=>'provider','delivery_method'=>'bookboll_credit','customer_agreed'=>true])->assertOk();
    expect(app(\App\Services\BusinessWalletLedger::class)->balances($this->wallet)['available_minor'])->toBe(1400)
        ->and(app(\App\Services\BookbollWallet::class)->balances($this->account)['available_minor'])->toBe(10400)
        ->and(app(\App\Services\CustomerBookingCredit::class)->statement($this->customer)['backing']['available_minor'])->toBe(4000)
        ->and(\App\Support\PaymentRefundAccess::allows($this->owner))->toBeFalse();
});

it('atomically cancels an eligible customer booking into native credit without queueing a bank refund',function(){
    fundedCreditRefundFixture($this);
    $this->actingAs($this->customer);
    $preview=$this->getJson('/api/customer/bookings/cancellation-preview?booking_id='.$this->booking->id);
    $preview->assertOk();
    $this->postJson('/api/customer/bookings/cancel',['booking_id'=>$this->booking->id,'fingerprint'=>$preview->json('data.fingerprint'),'delivery_method'=>'bookboll_credit','customer_agreed'=>true])->assertOk()->assertJsonPath('data.cancellation.state','credited');
    expect($this->gateway->calls)->toBe(0)->and($this->booking->fresh()->status)->toBe('cancelled')
        ->and(app(\App\Services\CustomerBookingCredit::class)->statement($this->customer)['backing']['available_minor'])->toBe(4000);
});

it('preserves company reserves while allowing an admin to issue guaranteed customer credit',function(){
    fundedCreditRefundFixture($this,true);
    $this->account->update(['reserve_minor'=>20000]);
    $fingerprint=refundPreviewForTest();
    $this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',['fingerprint'=>$fingerprint,'reason'=>'requested_by_customer','requested_for'=>'provider','delivery_method'=>'bookboll_credit','customer_agreed'=>true])->assertOk();
    expect($this->account->fresh()->reserve_minor)->toBe(20000)
        ->and(app(\App\Services\CustomerBookingCredit::class)->statement($this->customer)['balances'][0]['available_minor'])->toBe(10000)
        ->and(PaymentRefund::count())->toBe(1)->and($this->gateway->calls)->toBe(0);
});

it('denies provider credit and card refunds even with legacy grants',function(string $role,bool $grant){
    fundedCreditRefundFixture($this,true);
    Role::findOrCreate($role,'web');
    $actor=User::factory()->create(['status'=>User::ACTIVE,'owner_user_id'=>$this->owner->id,
        'custom_permissions'=>['grant'=>$grant?[Capabilities::REFUND_CREDIT]:[]]]);
    $actor->assignRole($role);$this->actingAs($actor);
    $path='/api/admin/payments/'.$this->payment->id;
    expect($actor->hasCapability(Capabilities::REFUND_CREDIT))->toBeFalse();
    $this->getJson($path.'/refund-preview')->assertForbidden();
    foreach (['bookboll_credit','online'] as $method) {
        $this->postJson($path.'/refund',['delivery_method'=>$method,'fee_payer'=>'provider','fingerprint'=>str_repeat('a',64),'reason'=>'requested_by_customer'])->assertForbidden();
    }
    expect(PaymentRefund::count())->toBe(0);
    expect($this->gateway->calls)->toBe(0);
})->with([
    ['facility_admin',false],['provider_supervisor',false],['staff',false],
    ['provider_supervisor',true],['staff',true],['provider_viewer',true],
]);

it('uses the joiner event preference only when funded and reverses the host credit',function(bool $funded){
    fundedCreditRefundFixture($this);
    $host=User::factory()->create();
    $game=\App\Models\HostedGame::withoutEvents(fn()=>\App\Models\HostedGame::forceCreate(['uuid'=>(string)\Illuminate\Support\Str::uuid(),'host_customer_id'=>$host->uuid,'title'=>'Refund preference test','status'=>'cancelled','moderation_status'=>'active','payment_model_version'=>2,'payment_mode'=>'full_online','game_date'=>'2027-01-20','start_time'=>'10:00','end_time'=>'11:00']));
    $join=\App\Models\GameJoinRequest::create(['game_id'=>$game->id,'joiner_customer_id'=>$this->customer->uuid,'status'=>'cancelled','refund_state'=>'event_cancelled']);
    $ctx=array_merge($this->payment->financial_context,['operator'=>'event_host','hosted_game_id'=>$game->id,'event_join_request_id'=>$join->id,'host_customer_id'=>$host->id,'net_fee_minor'=>2000,
        'cancellation_refund_preference'=>'bookboll_credit','credit_refund_consented_by'=>$this->customer->id,'credit_refund_consented_at'=>now()->toIso8601String()]);
    $cost=array_merge($this->payment->processing_cost,['settlement_bookboll_fee_minor'=>800]);
    $this->payment->forceFill(['booking_id'=>null,'source_type'=>'event_join','financial_context'=>$ctx,'processing_cost'=>$cost])->saveQuietly();
    $credit=\App\Models\CustomerBookingCredit::create(['user_id'=>$host->id,'payment_id'=>$this->payment->id,'game_id'=>$game->id,'request_id'=>$join->id,'source_type'=>'event_earnings','currency'=>'AUD','amount_minor'=>3200,'available_at'=>now()->addDay()]);
    if(!$funded)DB::table('bookboll_wise_deposits')->delete();
    $result=app(PaymentRefundService::class)->refundCancelledEvent($this->payment->fresh(),$host->id,'event_cancelled');
    expect($result)->toBe('succeeded')->and(PaymentRefund::sole()->delivery_method)->toBe('bookboll_credit')
        ->and($this->gateway->calls)->toBe(0)
        ->and(app(\App\Services\CustomerBookingCredit::class)->statement($this->customer)['backing']['available_minor'])->toBe($funded?4000:0)
        ->and(app(\App\Services\CustomerBookingCredit::class)->statement($host)['backing']['available_minor'])->toBe(0);
})->with([true,false]);

it('reconciles membership receipts and access when refunded to credit',function(){
    fundedCreditRefundFixture($this);
    $program=\App\Models\ClassProgram::create(['name'=>'Credit membership','owner_user_id'=>(string)$this->admin->id,'status'=>'active','currency'=>'QAR','venue_id'=>$this->venue->id]);
    $member=\App\Models\ProviderMember::create(['program_id'=>$program->id,'name'=>'Credit member','currency'=>'QAR','starts_on'=>now()->toDateString(),'agreed_fee'=>100,'billing_interval'=>'monthly','status'=>'active','created_by'=>$this->admin->id]);
    app(\App\Services\ProviderMemberLedger::class)->sync($member);
    $reference=(string)\Illuminate\Support\Str::uuid();
    $order=\App\Models\MembershipCollection::create(['reference'=>$reference,'program_id'=>$program->id,'member_id'=>$member->id,'customer_id'=>$this->customer->id,'payment_id'=>$this->payment->id,'channel'=>'marketplace','status'=>'paid','title'=>'Credit membership','currency'=>'QAR','amount_minor'=>10000,'interval'=>'monthly']);
    $receipt=$member->payments()->create(['request_id'=>$reference,'charge_id'=>$member->charges()->firstOrFail()->id,'amount'=>100,'method'=>'stripe','paid_on'=>today(),'recorded_by'=>$this->admin->id]);
    $this->payment->forceFill(['booking_id'=>null,'source_type'=>'membership'])->saveQuietly();
    $this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',['fingerprint'=>refundPreviewForTest(),'reason'=>'requested_by_customer','requested_for'=>'bookboll','delivery_method'=>'bookboll_credit','customer_agreed'=>true])->assertOk();
    expect((float)$receipt->fresh()->reversed_amount)->toBe(100.0)
        ->and(app(\App\Services\MembershipReceiptReconciliation::class)->accessHeld($member))->toBeTrue()
        ->and(app(\App\Services\CustomerBookingCredit::class)->statement($this->customer)['backing']['available_minor'])->toBe(4000)
        ->and($this->gateway->calls)->toBe(0);
});


it('refunds one booking from a pooled charge and only cancels explicitly selected bookings',function(){
    $this->payment->ownedAllocations()->delete();
    $this->payment->forceFill(['amount'=>50,'financial_context'=>array_replace($this->context,['total_minor'=>5000,'fee_minor'=>1000])])->saveQuietly();
    $second=Booking::withoutEvents(function(){$b=$this->booking->replicate();$b->uuid=(string)\Illuminate\Support\Str::uuid();$b->booking_id='QA-SELECTED-REFUND';$b->save();return $b;});
    $other=Payment::withoutEvents(function()use($second){$p=$this->payment->replicate();$p->booking_id=$second->id;$p->payment_id='QA-SELECTED-RECEIPT';$p->save();return $p;});
    verifiedRefundReceipt($this->payment);verifiedRefundReceipt($other);
    $path='/api/admin/payments/'.$this->payment->id;
    $preview=$this->getJson($path.'/refund-preview?booking_id='.$this->booking->id)->assertOk()->assertJsonPath('data.amount',50)->json('data');
    $body=['fingerprint'=>$preview['fingerprint'],'booking_id'=>$this->booking->id,'reason'=>'requested_by_customer','requested_for'=>'bookboll'];
    $this->postJson($path.'/refund',$body+['cancel_booking_ids'=>[$second->id]])->assertStatus(422);
    $this->postJson($path.'/refund',$body+['cancel_booking_ids'=>[$this->booking->id]])->assertOk();
    $this->postJson($path.'/refund',$body+['cancel_booking_ids'=>[$this->booking->id]])->assertOk();
    expect($this->gateway->calls)->toBe(0)->and(creditBalanceForTest())->toBe(5000)
        ->and($this->payment->fresh()->status)->toBe('refunded')->and($this->booking->fresh()->status)->toBe('cancelled')
        ->and($other->fresh()->status)->toBe('paid')->and($second->fresh()->status)->toBe('confirmed');
    $this->getJson($path.'/details')->assertOk()->assertJsonPath('data.can_request_refund',true)->assertJsonPath('data.refund_source_payment_id',$other->id);
    $preview=$this->getJson($path.'/refund-preview?booking_id='.$second->id)->assertOk()->assertJsonPath('data.amount',50)->json('data');
    $this->postJson($path.'/refund',['fingerprint'=>$preview['fingerprint'],'booking_id'=>$second->id,'reason'=>'requested_by_customer','requested_for'=>'bookboll'])->assertOk();
    expect($this->gateway->calls)->toBe(0)->and(creditBalanceForTest())->toBe(10000)
        ->and($other->fresh()->status)->toBe('refunded')->and($second->fresh()->status)->toBe('confirmed');
});

it('advances retained platform and processing fees and recovers them once from future cleared income',function(){
    fundedCreditRefundFixture($this,true);
    DB::table('stripe_wallet_payout_items')->where('charge_id',$this->payment->charge_id)->delete();
    $this->wallet->entries()->where('event_key','qa-credit-buffer')->delete();
    $funding=app(\App\Services\CreditRefundFunding::class)->preview(collect([$this->payment->fresh()]));
    expect($funding['available'])->toBeTrue()->and($funding['processing_advance_minor'])->toBe(200);
    expect(app(\App\Services\CreditRefundFunding::class)->preview(collect([$this->payment->fresh()]),false,false)['available'])->toBeFalse();
    $path='/api/admin/payments/'.$this->payment->id.'/refund';
    $body=['fingerprint'=>refundPreviewForTest(),'reason'=>'requested_by_customer','requested_for'=>'provider','delivery_method'=>'bookboll_credit','customer_agreed'=>true];
    $this->postJson($path,$body)->assertOk();$this->postJson($path,$body)->assertOk();
    expect($this->gateway->calls)->toBe(0)->and(\App\Models\BusinessWalletDebt::where('type','credit_refund_advance')->count())->toBe(1)
        ->and(app(\App\Services\BusinessWalletLedger::class)->balances($this->wallet)['available_minor'])->toBe(-600)
        ->and(app(\App\Services\BookbollWallet::class)->balances($this->account)['available_minor'])->toBe(9400)
        ->and(app(\App\Services\CustomerBookingCredit::class)->statement($this->customer)['balances'][0]['available_minor'])->toBe(10000);
    $new=Payment::withoutEvents(function(){ $p=$this->payment->replicate();$p->forceFill(['payment_id'=>'QA-ADVANCE-RECOVERY','status'=>'paid','payment_refund_id'=>null,'charge_id'=>'ch_advance_recovery','processing_cost'=>array_replace($p->processing_cost,['balance_transaction_id'=>'txn_advance_recovery'])]);$p->save();return $p;});
    app(\App\Services\SettlementWalletLedger::class)->sync($new);
    \App\Services\StripeWalletAvailability::recordBankProof('po_credit_refund',now()->subHour(),[['id'=>'txn_advance_recovery','source'=>'ch_advance_recovery']]);
    app(\App\Services\SystemFeeCollections::class)->collect($this->business->id);
    app(\App\Services\SystemFeeCollections::class)->collect($this->business->id);
    expect(app(\App\Services\BusinessWalletLedger::class)->balances($this->wallet)['available_minor'])->toBe(2800)
        ->and($this->account->entries()->where('type','system_fee_collection')->sum('amount_minor'))->toBe('600')
        ->and(app(\App\Services\BookbollWallet::class)->balances($this->account)['available_minor'])->toBe(10400);
});

it('prevents providers from refunding deposits even when they choose provider as requester',function(){
    fundedCreditRefundFixture($this,true);
    $this->payment->forceFill(['type'=>'deposit'])->saveQuietly();
    $fingerprint=refundPreviewForTest();
    $this->actingAs($this->owner);
    $path='/api/admin/payments/'.$this->payment->id;
    $this->getJson($path.'/refund-preview')->assertForbidden();
    $this->postJson($path.'/refund',['fingerprint'=>$fingerprint,'requested_for'=>'provider','reason'=>'requested_by_customer'])->assertForbidden();
    expect($this->gateway->calls)->toBe(0)->and(PaymentRefund::count())->toBe(0)->and($this->payment->fresh()->status)->toBe('paid');
});


it('reconciles provider credit backing through a second provider, return and card refund',function(string $requestedFor){
    fundedCreditRefundFixture($this,true);
    $treasury=app(\App\Services\BookbollWallet::class);
    $credits=app(\App\Services\CustomerBookingCredit::class);
    $ledger=app(\App\Services\BusinessWalletLedger::class);
    $second=Business::create(['name'=>'Second venue owner','username'=>'other-credit-provider','owner_id'=>User::factory()->create()->id,'status'=>'active']);
    $recipient=$ledger->wallet($second->id,'AUD');
    $snapshot=function()use($treasury,$recipient){
        $balance=$treasury->balances($this->account);
        $statement=$treasury->statement($this->account);
        expect($statement->first()['balance_after_minor'])->toBe($balance['statement_minor'])
            ->and($statement->sum('amount_minor')-$balance['uncleared_minor'])->toBe($balance['cash_minor']);
        return [$balance['cash_minor'],(int)$this->wallet->entries()->sum('amount_minor'),(int)$recipient->entries()->sum('amount_minor'),
            $balance['customer_credit_pool']['outstanding_minor'],creditBalanceForTest()];
    };
    [$cash,$first]=$snapshot();
    $this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',['fingerprint'=>refundPreviewForTest(),'reason'=>'requested_by_customer',
        'requested_for'=>$requestedFor,'delivery_method'=>'bookboll_credit','customer_agreed'=>true])->assertOk();
    // AUD 40 gross, AUD 4 fee. Provider-initiated refunds retain the original fee.
    $debit=$requestedFor==='provider'?4000:3600;
    $afterRefund=[$cash+$debit-4000,$first-$debit,0,4000,10000];
    expect($snapshot())->toBe($afterRefund);
    $entry=$treasury->statement($this->account,true)->firstWhere('credit_kind','issued');
    expect($entry['amount_minor'])->toBe(4000)->and($entry['customer_id'])->toBe($this->customer->id)
        ->and($entry['business_id'])->toBe($this->business->id);
    $ctx=array_replace($this->booking->financial_context,['business_id'=>$second->id]);
    $booking=Booking::withoutEvents(function()use($ctx){
        $b=$this->booking->replicate();
        $b->forceFill(['uuid'=>(string)\Illuminate\Support\Str::uuid(),'booking_id'=>'QA-CROSS-PROVIDER','financial_context'=>$ctx,'status'=>'confirmed'])->save();
        return $b;
    });
    Payment::withoutEvents(fn()=>Payment::create(['booking_id'=>$booking->id,'user_id'=>$this->customer->id,'payment_id'=>'QA-NEW-PROVIDER',
        'type'=>'full','amount'=>100,'currency'=>'QAR','method'=>'online','status'=>'pending','financial_context'=>$ctx]));
    $quote=app(\App\Services\CustomerCreditQuote::class)->create($this->customer,'QAR',10000);
    DB::transaction(function()use($credits,$booking,$quote){
        $credits->reserve($this->customer,[$booking->id],$quote['id']);
        $credits->consumeBookings([$booking->id]);
    });
    expect($snapshot())->toBe([$cash+$debit-3600,$first-$debit,3600,0,0])
        ->and($ledger->balances($recipient)['under_process_minor'])->toBe(3600);
    $spent=$treasury->statement($this->account,true)->where('credit_kind','spent');
    expect($spent->sum('amount_minor'))->toBe(-4000)->and($spent->pluck('business_id')->unique()->values()->all())->toBe([$second->id]);
    $this->getJson('/api/admin/bookboll-balance/statement?movement=spent')->assertOk()->assertJsonPath('data.entries.total',1);
    $pool='/api/admin/customer-wallets/pool';
    $this->getJson('/api/admin/bookboll-balance/earnings/'.$this->payment->id)->assertOk()
        ->assertJsonPath('data.entry.refund_evidence.delivery_method','bookboll_credit')
        ->assertJsonPath('data.entry.refund_evidence.card_minor',0);
    foreach (['Payment #'.$this->payment->id,'Credit #'.$spent->first()['credit_id']] as $term) {
        $this->getJson('/api/admin/customer-wallets?search='.urlencode($term))->assertOk()
            ->assertJsonPath('data.data.0.id',$this->customer->id);
        $this->getJson($pool.'?movement=spent&search='.urlencode($term))->assertOk()
            ->assertJsonPath('data.entries.total',1)->assertJsonPath('data.difference_minor',0);
    }
    $this->getJson($pool.'?movement=spent&search=QA-CROSS-PROVIDER')->assertOk()
        ->assertJsonPath('data.entries.total',1)->assertJsonPath('data.entries.data.0.amount_minor',-4000)
        ->assertJsonPath('data.entries.data.0.native_minor',-10000)->assertJsonPath('data.entries.data.0.provider_share_minor',3600)
        ->assertJsonPath('data.activity_difference_minor',0)->assertJsonPath('data.difference_minor',0);
    $this->getJson('/api/admin/customer-wallets/'.$this->customer->id)->assertOk()->assertJsonPath('data.entries.0.card_eligible_minor',0);
    DB::transaction(fn()=>$credits->cancelBooking($booking,true));
    expect($snapshot())->toBe($afterRefund);
    $credit=\App\Models\CustomerBookingCredit::sole();
    $this->postJson('/api/admin/customer-wallets/credits/'.$credit->id.'/bank-refund',['amount_minor'=>10000,
        'request_key'=>(string)\Illuminate\Support\Str::uuid(),'reason'=>'Return to original card'])->assertOk()->assertJsonPath('data.status','succeeded');
    $this->getJson($pool.'?movement=bank')->assertOk()->assertJsonPath('data.entries.total',2)
        ->assertJsonPath('data.pool.protected_minor',0)->assertJsonPath('data.activity_difference_minor',0)->assertJsonPath('data.difference_minor',0);
    $this->getJson($pool.'?from=2099-01-01')->assertOk()->assertJsonPath('data.entries.total',0)->assertJsonPath('data.activity_minor',0);
    expect($snapshot())->toBe([$cash+$debit-4000,$first-$debit,0,0,0])
        ->and($this->gateway->calls)->toBe(1);
})->with(['bookboll','provider']);

it('excludes all protected credit even with a legacy zero reserve and a partial card return',function(){
    fundedCreditRefundFixture($this,true);
    $this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',['fingerprint'=>refundPreviewForTest(),'reason'=>'requested_by_customer','requested_for'=>'provider','delivery_method'=>'bookboll_credit','customer_agreed'=>true])->assertOk();
    $wallet=app(\App\Services\BookbollWallet::class);
    $before=$wallet->balances($this->account,null,true);
    expect($before['available_minor'])->toBe(10400)
        ->and($before['coverage']['amount_minor'])->toBe(10400)
        ->and($before['customer_credit_pool']['protected_minor'])->toBe(4000)
        ->and(\App\Services\BookbollTreasury::poolReservations())->toBe(4000)
        ->and($wallet->statement($this->account)->where('type','credit_backing'))->toHaveCount(0);
    $this->putJson('/api/admin/bookboll-balance/credit-reserve',['previous'=>0,'percent'=>0])->assertNotFound();
    $credit=\App\Models\CustomerBookingCredit::sole();
    $this->postJson('/api/admin/customer-wallets/credits/'.$credit->id.'/bank-refund',['amount_minor'=>2500,
        'request_key'=>(string)\Illuminate\Support\Str::uuid(),'reason'=>'Return to original card'])->assertOk();
    $after=$wallet->balances($this->account->refresh());
    expect($after['available_minor'])->toBe($before['available_minor'])
        ->and($after['customer_credit_pool']['protected_minor'])->toBe(3000)
        ->and($wallet->statement($this->account,true)->sum('amount_minor'))->toBe(3000)
        ->and(creditBalanceForTest())->toBe(7500);
});

it('protects credits after a full company withdrawal and releases only the new commission on spend',function(){
    fundedCreditRefundFixture($this,true);
    $this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',['fingerprint'=>refundPreviewForTest(),'reason'=>'requested_by_customer','requested_for'=>'provider','delivery_method'=>'bookboll_credit','customer_agreed'=>true])->assertOk();
    $wallet=app(\App\Services\BookbollWallet::class);$service=app(\App\Services\CustomerBookingCredit::class);
    $before=$wallet->balances($this->account);
    expect($before['customer_credit_pool'])->toMatchArray(['cleared_minor'=>4000,'outstanding_minor'=>4000]);
    $transfer=$this->account->transfers()->create(['request_key'=>(string)\Illuminate\Support\Str::uuid(),'quote_id'=>'qa-credit-pool','status'=>'sent','debit_minor'=>$before['available_minor'],'target_minor'=>$before['available_minor'],'target_currency'=>'AUD','fee_minor'=>0,'expires_at'=>now()->addHour(),'bank_snapshot'=>[],'quote'=>[],'created_by'=>$this->admin->id]);
    $this->account->entries()->create(['type'=>'bank_transfer','event_key'=>'qa-credit-pool-company-payout','transfer_id'=>$transfer->id,'amount_minor'=>-$before['available_minor'],'description'=>'Company earnings only']);
    expect($wallet->balances($this->account)['available_minor'])->toBe(0)
        ->and($service->statement($this->customer)['balances'][0]['available_minor'])->toBe(10000);
    $ctx=$this->booking->financial_context;
    $booking=Booking::withoutEvents(function()use($ctx){$b=$this->booking->replicate();$b->forceFill(['uuid'=>(string)\Illuminate\Support\Str::uuid(),'booking_id'=>'QA-CREDIT-POOL-USE','financial_context'=>$ctx]);$b->save();return $b;});
    Payment::withoutEvents(function()use($booking,$ctx){$p=$this->payment->replicate();$p->forceFill(['booking_id'=>$booking->id,'payment_id'=>'QA-CREDIT-POOL-TENDER','status'=>'pending','financial_context'=>$ctx,'payment_refund_id'=>null,'charge_id'=>null,'payment_intent_id'=>null,'processing_cost'=>null,'paid_at'=>null]);$p->save();});
    $quote=app(\App\Services\CustomerCreditQuote::class)->create($this->customer,'QAR',10000);
    DB::transaction(fn()=>$service->reserve($this->customer,[$booking->id],$quote['id']));
    expect($wallet->balances($this->account)['customer_credit_pool'])->toMatchArray(['reserved_minor'=>4000,'protected_minor'=>4000])
        ->and(\App\Services\BookbollTreasury::poolReservations())->toBe(4000);
    DB::transaction(function()use($service,$booking){$service->consumeBookings([$booking->id]);$service->consumeBookings([$booking->id]);});
    expect($wallet->balances($this->account))->toMatchArray(['available_minor'=>400,'negative_minor'=>0])
        ->and($wallet->balances($this->account)['customer_credit_pool']['outstanding_minor'])->toBe(0)
        ->and(\App\Models\CustomerBookingCreditUse::where('state','spent')->count())->toBe(1);
    DB::transaction(function()use($service,$booking){$service->cancelBooking($booking,true);$service->cancelBooking($booking,true);});
    expect($wallet->balances($this->account))->toMatchArray(['available_minor'=>0,'negative_minor'=>0])
        ->and($service->statement($this->customer)['balances'][0]['available_minor'])->toBe(10000)
        ->and(\App\Models\CustomerBookingCreditUse::where('state','returned')->count())->toBe(1);
});

function eventCancellationFixture($t): array {
    fundedCreditRefundFixture($t);
    $host=User::factory()->create();
    $game=\App\Models\HostedGame::withoutEvents(fn()=>\App\Models\HostedGame::forceCreate(['uuid'=>(string)\Illuminate\Support\Str::uuid(),'host_customer_id'=>$host->uuid,'title'=>'Event cancellation ledger test','published_at'=>now(),'status'=>'published','moderation_status'=>'active','payment_model_version'=>2,'payment_mode'=>'full_online','max_players'=>10,'game_date'=>'2027-01-20','start_time'=>'10:00','end_time'=>'11:00']));
    $join=\App\Models\GameJoinRequest::create(['game_id'=>$game->id,'joiner_customer_id'=>$t->customer->uuid,'status'=>'confirmed','payment_status'=>'paid','payment_id'=>$t->payment->id]);
    $ctx=array_merge($t->payment->financial_context,['operator'=>'event_host','hosted_game_id'=>$game->id,'event_join_request_id'=>$join->id,'host_customer_id'=>$host->id,'net_fee_minor'=>1000,'host_credit_minor'=>9000,'cancellation_refund_preference'=>'original_payment']);
    $cost=array_merge($t->payment->processing_cost,['settlement_bookboll_fee_minor'=>400]);
    $t->payment->forceFill(['booking_id'=>null,'source_type'=>'event_join','financial_context'=>$ctx,'processing_cost'=>$cost])->saveQuietly();
    $credit=\App\Models\CustomerBookingCredit::create(['user_id'=>$host->id,'payment_id'=>$t->payment->id,'game_id'=>$game->id,'request_id'=>$join->id,'source_type'=>'event_earnings','currency'=>'AUD','amount_minor'=>3600,'native_currency'=>'QAR','native_amount_minor'=>9000,'available_at'=>now()->addDay()]);
    return [$host,$game,$join,$credit];
}

it('retains voluntary event cancellation for Bookboll and never refunds it on a later event cancellation',function(){
    [$host,$game,$join,$credit]=eventCancellationFixture($this);
    $game->forceFill(['game_date'=>now()->addDay()->toDateString()])->saveQuietly();
    $service=app(\App\Services\EventJoinPaymentService::class);
    $service->cancelRequest($this->customer,$join);$service->cancelRequest($this->customer,$join);
    expect($join->fresh()->refund_state)->toBe('non_refundable')->and($credit->fresh()->revoked_at)->not->toBeNull()
        ->and($this->payment->fresh()->status)->toBe('paid')->and(PaymentRefund::count())->toBe(0)
        ->and(app(\App\Services\BookbollWallet::class)->receipt($this->payment->fresh())['amount_minor'])->toBe(3800);
    $game->forceFill(['status'=>'cancelled'])->saveQuietly();$service->cancelEvent($game);
    expect(PaymentRefund::count())->toBe(0)->and($this->gateway->calls)->toBe(0);
});

it('keeps released host earnings spend-only after a credit booking is cancelled',function(string $role){
    [$host,$game,$join,$earnings]=eventCancellationFixture($this);
    $this->admin->syncRoles([$role]);
    $game->forceFill(['game_date'=>now()->addDay()->toDateString()])->saveQuietly();
    $service=app(\App\Services\CustomerBookingCredit::class);
    $this->travelTo($earnings->available_at->copy()->addHour());
    $check=function()use($host,$earnings,$role){
        $this->actingAs($this->admin->fresh());
        $base='/api/admin/customer-wallets';
        $this->getJson("$base/$host->id")->assertOk()->assertJsonCount(1,'data.entries')
            ->assertJsonPath('data.entries.0.id',$earnings->id)->assertJsonPath('data.entries.0.state','available')
            ->assertJsonPath('data.entries.0.source_type','event_earnings')->assertJsonPath('data.entries.0.bank_refund_eligible',false)
            ->assertJsonPath('data.balances.0.available_minor',9000);
        $this->postJson("$base/credits/$earnings->id/bank-refund",['amount_minor'=>9000,
            'request_key'=>(string)\Illuminate\Support\Str::uuid(),'reason'=>'Bank return attempt by '.$role])->assertStatus(422);
        expect(\App\Models\CustomerCreditBankRefund::where('credit_id',$earnings->id)->exists())->toBeFalse()
            ->and($this->gateway->calls)->toBe(0);
    };
    $check();
    $booking=$this->booking;
    $context=array_replace($booking->financial_context,['total_minor'=>9000,'net_fee_minor'=>900]);
    $booking->forceFill(['user_id'=>$host->id,'subtotal'=>90,'total_price'=>90,'currency'=>'QAR','financial_context'=>$context])->saveQuietly();
    Payment::withoutEvents(fn()=>Payment::create(['booking_id'=>$booking->id,'user_id'=>$host->id,'payment_id'=>'QA-EARNED-CREDIT',
        'type'=>'full','amount'=>90,'currency'=>'QAR','method'=>'online','status'=>'pending','financial_context'=>$context]));
    $quote=app(\App\Services\CustomerCreditQuote::class)->create($host,'QAR',9000);
    DB::transaction(function()use($service,$host,$booking,$quote){
        $service->reserve($host,[$booking->id],$quote['id']);
        $service->consumeBookings([$booking->id]);
    });
    $use=$earnings->uses()->sole();
    expect($use->state)->toBe('spent')->and($use->native_amount_minor)->toBe(9000)
        ->and($service->statement($host)['balances'][0]['available_minor'])->toBe(0);
    $this->actingAs($host);
    $preview=$this->getJson('/api/customer/bookings/cancellation-preview?booking_id='.$booking->id)->assertOk()
        ->assertJsonPath('data.refund_minor',0)->assertJsonPath('data.booking_credit_refund_minor',9000);
    $body=['booking_id'=>$booking->id,'fingerprint'=>$preview->json('data.fingerprint')];
    $this->postJson('/api/customer/bookings/cancel',$body+['delivery_method'=>'online'])->assertForbidden();
    $this->postJson('/api/customer/bookings/cancel',$body)->assertOk()->assertJsonPath('data.cancellation.booking_credit_returned_minor',9000);
    expect($booking->fresh()->status)->toBe('cancelled')->and($use->fresh()->state)->toBe('returned');
    $check();
})->with(['admin','super_admin']);

it('returns only a joiner’s unused online payment to their card, never the host share',function(string $role){
    [$host,$game,$join,$earnings]=eventCancellationFixture($this);
    $this->admin->syncRoles([$role]);
    $this->actingAs($this->admin->fresh());
    $base='/api/admin/customer-wallets';
    $body=['amount_minor'=>2500,'request_key'=>(string)\Illuminate\Support\Str::uuid(),'reason'=>'Joiner requested original card refund'];
    $this->getJson("$base/$host->id")->assertOk()->assertJsonPath('data.entries.0.bank_refund_eligible',false);
    $this->postJson("$base/credits/$earnings->id/bank-refund",$body)->assertStatus(422);
    expect($this->gateway->calls)->toBe(0);
    app(\App\Services\EventJoinPaymentService::class)->cancelRequest($this->customer,$join);
    $refund=\App\Models\CustomerBookingCredit::where('source_type','refund_credit')->sole();
    expect($refund->user_id)->toBe($this->customer->id);
    $this->getJson($base.'/'.$this->customer->id)->assertOk()->assertJsonPath('data.entries.0.bank_refund_eligible',true)
        ->assertJsonPath('data.entries.0.payment_type','event_join')->assertJsonPath('data.balances.0.available_minor',10000);
    $path="$base/credits/$refund->id/bank-refund";
    $this->postJson($path,$body)->assertOk()->assertJsonPath('data.status','succeeded')->assertJsonPath('data.currency','QAR');
    $this->postJson($path,$body)->assertOk();
    $this->postJson($path,array_replace($body,['request_key'=>(string)\Illuminate\Support\Str::uuid(),'amount_minor'=>7501]))->assertStatus(409);
    expect($this->gateway->calls)->toBe(1)->and($this->gateway->data['amount_refunded'])->toBe(2500)
        ->and($earnings->fresh()->revoked_at)->not->toBeNull();
    $this->getJson($base)->assertOk()->assertJsonPath('data.currency_totals.0.currency','QAR')
        ->assertJsonPath('data.currency_totals.0.available_minor',7500);
    $this->getJson("$base/$host->id")->assertOk()->assertJsonPath('data.balances.0.available_minor',0);
})->with(['admin','super_admin']);

it('blocks a refund credit assigned to someone other than the original payer',function(){
    [$host,$game,$join]=eventCancellationFixture($this);
    app(\App\Services\EventJoinPaymentService::class)->cancelRequest($this->customer,$join);
    $refund=\App\Models\CustomerBookingCredit::where('source_type','refund_credit')->sole();
    $refund->update(['user_id'=>$host->id]);
    $this->getJson('/api/admin/customer-wallets/'.$host->id)->assertOk()->assertJsonPath('data.entries.0.bank_refund_eligible',false);
    $this->postJson('/api/admin/customer-wallets/credits/'.$refund->id.'/bank-refund',[
        'amount_minor'=>100,'request_key'=>(string)\Illuminate\Support\Str::uuid(),'reason'=>'Incorrect payer test',
    ])->assertStatus(422);
    expect($this->gateway->calls)->toBe(0);
});

it('separates customer wallet totals and sorts by the selected checkout currency',function(){
    [$host,$game,$join,$earnings]=eventCancellationFixture($this);
    foreach([[$host,'CAD',2000],[$this->customer,'CAD',3300]] as [$user,$code,$minor]){
        $payment=$this->payment->replicate();
        $payment->forceFill(['payment_id'=>uniqid('qa-'),'currency'=>$code,'charge_id'=>uniqid('ch_')])->saveQuietly();
        $earnings->replicate()->forceFill(['user_id'=>$user->id,'payment_id'=>$payment->id,'native_currency'=>$code,
            'native_amount_minor'=>$minor,'amount_minor'=>5000-$minor])->saveQuietly();
    }
    $this->getJson('/api/admin/customer-wallets?currency=CAD&sort=pending&direction=desc')->assertOk()
        ->assertJsonPath('data.data.0.id',$this->customer->id)
        ->assertJsonPath('data.currency_totals.0.currency','CAD')->assertJsonPath('data.currency_totals.0.pending_minor',5300)
        ->assertJsonPath('data.currency_totals.1.currency','QAR')->assertJsonPath('data.currency_totals.1.pending_minor',9000);
    $this->getJson('/api/admin/customer-wallets?currency=QAR')->assertOk()->assertJsonPath('data.total',1)->assertJsonPath('data.data.0.id',$host->id);
});

it('blocks host removal and refunds early player cancellation once as native customer credit without requiring a bank-refund preference',function(){
    [$host,$game,$join,$credit]=eventCancellationFixture($this);
    $service=app(\App\Services\EventJoinPaymentService::class);
    expect(fn()=>$service->cancelRequest($host,$join))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect(PaymentRefund::count())->toBe(0)->and($credit->fresh()->revoked_at)->toBeNull();
    $service->cancelRequest($this->customer,$join);
    $service->cancelRequest($this->customer,$join);
    expect(PaymentRefund::count())->toBe(1)->and(PaymentRefund::sole()->delivery_method)->toBe('bookboll_credit')
        ->and($credit->fresh()->revoked_at)->not->toBeNull()->and($this->gateway->calls)->toBe(0)
        ->and(app(\App\Services\CustomerBookingCredit::class)->statement($this->customer)['balances'][0])->toMatchArray(['currency'=>'QAR','available_minor'=>10000]);
});

it('credit-only policy blocks online refunds outside Customer Wallets',function(){
    fundedCreditRefundFixture($this);
    $this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',['fingerprint'=>refundPreviewForTest(),'reason'=>'requested_by_customer','requested_for'=>'bookboll','delivery_method'=>'online'])->assertForbidden();
    expect($this->gateway->calls)->toBe(0)->and(PaymentRefund::count())->toBe(0);
});

it('denies provider refunds and lets admins assign fees independently of the requester',function($payer,$debit,$companyNet){
    fundedCreditRefundFixture($this,true);
    $before=(int)$this->wallet->entries()->sum('amount_minor');
    $fingerprint=refundPreviewForTest();
    $path='/api/admin/payments/'.$this->payment->id;
    $body=['fingerprint'=>$fingerprint,'reason'=>'requested_by_customer','requested_for'=>'bookboll','fee_payer'=>$payer,'delivery_method'=>'bookboll_credit'];
    $this->actingAs($this->owner)->getJson($path.'/refund-preview')->assertForbidden();
    $this->postJson($path.'/refund',$body)->assertForbidden();
    expect(PaymentRefund::count())->toBe(0)->and((int)$this->wallet->entries()->sum('amount_minor'))->toBe($before);
    $this->actingAs($this->admin)->getJson($path.'/refund-preview')->assertOk()->assertJsonPath("data.fee_options.$payer.provider_debit_minor",$debit);
    $this->postJson($path.'/refund',$body)->assertOk();
    expect(PaymentRefund::sole()->requested_for)->toBe('bookboll')->and(PaymentRefund::sole()->feePayer())->toBe($payer)
        ->and(app(\App\Services\BookbollWallet::class)->receipt($this->payment->fresh())['amount_minor'])->toBe($companyNet)
        ->and((int)$this->wallet->entries()->sum('amount_minor'))->toBe($before-$debit)
        ->and(app(\App\Services\CustomerBookingCredit::class)->statement($this->customer)['balances'][0]['available_minor'])->toBe(10000)
        ->and($this->gateway->calls)->toBe(0);
})->with([['provider',4000,400],['bookboll',3400,-200]]);


it('honours only recorded card deadlines, with reserves intact and no duplicate delivery', function ($scenario) {
    $this->freezeTime();
    config(['refund_decisions.fallback_days'=>$scenario==='legacy' ? 0 : 7]);
    $lot=prepareCardDelivery($this, false);
    config(['refund_decisions.fallback_days'=>7]);
    $worker=app(\App\Services\RefundCardDelivery::class);
    $decisions=app(\App\Services\RefundDecisions::class);
    $due=$decisions->pending($this->customer)[0]['auto_card_at'];
    expect($due)->toBe($scenario==='legacy' ? null : now()->timestamp + 7*86400);
    $this->travel(6)->days();
    $worker->run();
    expect($lot->bankRefunds()->count())->toBe(0);
    if ($scenario==='chosen') $decisions->choose($this->customer,$lot->refund_id,'credit');
    if ($scenario==='held') $lot->update(['blocked_at'=>now()]);
    $this->travel(1)->day();
    $this->gateway->resultStatus='pending';
    $worker->run();
    $worker->run();
    $decision=$lot->fresh()->payment->paymentRefund->credit_context['decision'];
    expect(app(\App\Services\CustomerBookingCredit::class)->protectedPool()['protected_minor'])->toBe(4000);
    if ($scenario !== 'due') {
        expect($decision['state'])->toBe($scenario==='chosen' ? 'credit_accepted' : 'awaiting_decision')
            ->and($lot->bankRefunds()->count())->toBe(0);
        return;
    }
    expect($decision['state'])->toBe('card_requested')->and($decision['decided_by'])->toBeNull()
        ->and($decision['decision_source'])->toBe('deadline')
        ->and($lot->bankRefunds()->sole()->reason)->toBe(\App\Services\RefundCardDelivery::DEADLINE_REASON)
        ->and($lot->bankRefunds()->sole()->status)->toBe('pending');
})->with(['legacy','held','chosen','due']);

function prepareCardDelivery($t, bool $choose=true): \App\Models\CustomerBookingCredit {
    config(['refund_decisions.enabled'=>true,'refund_decisions.deliver_cards'=>true]);
    fundedCreditRefundFixture($t,true);
    $t->postJson('/api/admin/payments/'.$t->payment->id.'/refund',[
        'fingerprint'=>refundPreviewForTest(),'reason'=>'requested_by_customer',
        'requested_for'=>'provider','delivery_method'=>'bookboll_credit',
    ])->assertOk();
    $lot=\App\Models\CustomerBookingCredit::sole();
    if ($choose) app(\App\Services\RefundDecisions::class)->choose($t->customer,$lot->refund_id,'card');
    return $lot;
}

it('lets only the payer recover a failed deadline return and never backdates consent',function(){
    config(['refund_decisions.fallback_days'=>7]);
    $lot=prepareCardDelivery($this,false);
    $this->travel(8)->days();
    $this->gateway->resultStatus='failed';
    app(\App\Services\RefundCardDelivery::class)->run();
    $first=$lot->bankRefunds()->sole();
    $url='/api/customer/booking-credits/card-returns/'.$first->id.'/retry';
    $body=['confirmed'=>true,'destination'=>'credit','amount_minor'=>10000,'currency'=>'QAR'];
    $this->actingAs($this->owner)->postJson($url,$body)->assertNotFound();
    $this->actingAs($this->customer)->postJson($url,$body)->assertOk();
    expect(\App\Services\RefundDecisions::state($lot->fresh()))->toBe('credit_accepted')
        ->and($this->gateway->calls)->toBe(1);
});

it('delivers card choices once and restores the reserve on late failure before explicit credit acceptance',function(){
    $lot=prepareCardDelivery($this);
    $before=$this->wallet->entries()->sum('amount_minor');
    $pool=fn()=>app(\App\Services\CustomerBookingCredit::class)->protectedPool();
    $worker=app(\App\Services\RefundCardDelivery::class);
    $this->gateway->resultStatus='pending';
    $worker->run();
    $first=$lot->bankRefunds()->sole();
    expect($first->status)->toBe('pending')->and($pool()['protected_minor'])->toBe(4000)
        ->and($pool()['unverified_reserves'])->toBe(0)->and($pool()['card_pending_minor'])->toBe(4000);
    $chargeEvent = \Stripe\Event::constructFrom(['type'=>'charge.refunded','data'=>['object'=>$this->gateway->data]]);
    expect(app(PaymentRefundService::class)->webhook($chargeEvent))->toBeTrue();
    $this->gateway->data['refunds']['data'][]=['id'=>'re_external','status'=>'failed'];
    expect(app(PaymentRefundService::class)->webhook($chargeEvent))->toBeFalse();
    array_pop($this->gateway->data['refunds']['data']);
    $worker->run();
    $webhook=function($state){
        $this->gateway->data['refunds']['data'][0]['status']=$state;
        $this->gateway->data['amount_refunded']=$state==='succeeded'?10000:0;
        $event=\Stripe\Event::constructFrom(['type'=>$state==='failed'?'refund.failed':'refund.updated',
            'data'=>['object'=>$this->gateway->data['refunds']['data'][0]]]);
        app(PaymentRefundService::class)->webhook($event);
    };
    $webhook('succeeded');
    $webhook('succeeded');
    expect(\App\Services\RefundNotifications::detail($this->customer,$lot->refund_id)['event'])->toBe('refund_sent');
    expect($first->fresh()->status)->toBe('succeeded')->and($pool()['protected_minor'])->toBe(0)
        ->and($pool()['unverified_reserves'])->toBe(0)->and($this->gateway->calls)->toBe(1);
    $webhook('failed');
    $webhook('failed');
    expect(\App\Services\RefundNotifications::detail($this->customer,$lot->refund_id)['event'])->toBe('refund_reversed');
    $worker->run();
    expect($first->fresh()->status)->toBe('failed')->and($pool()['protected_minor'])->toBe(4000)
        ->and($pool()['unverified_reserves'])->toBe(0)->and($this->gateway->calls)->toBe(1);
    $summary=\App\Support\ReceiptRefundEvidence::summary(collect([$this->payment->fresh()]));
    expect($summary['remaining_minor'])->toBe(0)->and($summary['decision_minor'])->toBe(10000);
    $url='/api/customer/booking-credits/card-returns/'.$first->id.'/retry';
    $this->actingAs($this->owner)->postJson($url,['confirmed'=>true])->assertNotFound();
    $this->actingAs($this->customer)->postJson($url,[])->assertUnprocessable();
    $this->postJson($url,['confirmed'=>true])->assertConflict();
    $accept=['confirmed'=>true,'destination'=>'credit','amount_minor'=>10000,'currency'=>'QAR'];
    $this->postJson($url,['amount_minor'=>9999]+$accept)->assertConflict();
    $this->postJson($url,$accept)->assertOk();
    $this->postJson($url,$accept)->assertOk();
    expect(\App\Services\RefundNotifications::detail($this->customer,$lot->refund_id)['event'])->toBe('refund_recovered');
    $worker->run();
    expect($pool()['protected_minor'])->toBe(4000)->and($pool()['unverified_reserves'])->toBe(0)
        ->and($this->gateway->calls)->toBe(1)->and($lot->bankRefunds()->count())->toBe(1)
        ->and($this->wallet->entries()->sum('amount_minor'))->toBe($before)
        ->and(app(\App\Services\CustomerBookingCredit::class)->statement($this->customer)['balances'][0]['available_minor'])->toBe(10000);
});

it('reconciles a lost card delivery response without submitting twice',function(){
    $lot=prepareCardDelivery($this);
    $this->gateway->timeout=true;
    $worker=app(\App\Services\RefundCardDelivery::class);
    $worker->run();
    expect($lot->bankRefunds()->sole()->status)->toBe('unknown');
    $worker->run();
    expect($lot->bankRefunds()->sole()->status)->toBe('succeeded')->and($this->gateway->calls)->toBe(1);
});

it('recovers a rejected card delivery retry only with a confirmed prior failure',function(){
    $lot=prepareCardDelivery($this);
    $this->gateway->resultStatus='failed';
    $worker=app(\App\Services\RefundCardDelivery::class);
    $first=$worker->deliver($lot->id);
    $retry=$first->replicate();
    $retry->forceFill(['status'=>'unknown','processor'=>null,'stripe_refund_id'=>null,'idempotency_key'=>'rejected-return'])->save();
    $bank=app(\App\Services\CustomerCreditBankRefunds::class);
    expect($bank->rejectRetry($retry,['id'=>$retry->charge_id]))->toBeFalse()
        ->and($bank->rejectRetry($retry,$this->gateway->data))->toBeTrue();
    $retry->refresh();
    expect($retry->status)->toBe('failed')->and($retry->stripe_refund_id)->toBeNull();
    $worker->deliver($lot->id,$retry,true);
    expect(\App\Services\RefundDecisions::state($lot->fresh()))->toBe('credit_accepted')
        ->and($this->gateway->calls)->toBe(1);
});

it('blocks card delivery when the source is disputed or the customer accepted credit',function(){
    $lot=prepareCardDelivery($this);
    $worker=app(\App\Services\RefundCardDelivery::class);
    $this->gateway->data['disputed']=true;
    expect(fn()=>$worker->deliver($lot->id))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    $this->gateway->data['disputed']=false;
    $r=$lot->payment->paymentRefund;
    $context=$r->credit_context;
    $context['decision']['state']='credit_accepted';
    $r->update(['credit_context'=>$context]);
    expect(fn()=>$worker->deliver($lot->id))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect($this->gateway->calls)->toBe(0);
});

it('protects a refund choice through acceptance or card selection without another sale reversal',function(string $destination){
    config(['refund_decisions.enabled'=>true]);
    fundedCreditRefundFixture($this,true);
    $path='/api/admin/payments/'.$this->payment->id.'/refund';
    $body=['fingerprint'=>refundPreviewForTest(),'reason'=>'requested_by_customer','requested_for'=>'provider','delivery_method'=>'bookboll_credit'];
    $this->postJson($path,$body)->assertOk();
    $this->postJson($path,$body)->assertOk();
    $lot=\App\Models\CustomerBookingCredit::sole();
    $credit=app(\App\Services\CustomerBookingCredit::class);
    $decisions=app(\App\Services\RefundDecisions::class);
    $check=app(\App\Services\PayoutReconciliation::class);
    $provider=(int)$this->wallet->entries()->sum('amount_minor');
    $view=fn()=>$credit->statement($this->customer)['balances'][0];
    expect($view()['available_minor'])->toBe(0)->and($view()['decision_minor'])->toBe(10000)
        ->and($credit->protectedPool()['awaiting_decision_minor'])->toBe(4000)
        ->and($credit->protectedPool()['protected_minor'])->toBe(4000)
        ->and(\App\Services\CustomerCreditBankRefunds::eligibleSource($lot))->toBeFalse()
        ->and($lot->metadata)->not->toHaveKey('consented_by');
    expect(fn()=>$check->requireCoverage(4999,1000,409,['customer_credit_pool'=>['protected_minor'=>0]]))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class,'Insufficient funds');
    expect($check->requireCoverage(5000,1000)['remaining_minor'])->toBe(0);
    expect(fn()=>$decisions->choose($this->owner,$lot->refund_id,$destination))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class,'original payer');
    config(['refund_decisions.enabled'=>false]);
    $result=$decisions->choose($this->customer,$lot->refund_id,$destination);
    expect($decisions->choose($this->customer,$lot->refund_id,$destination))->toBe($result)
        ->and($view()['available_minor'])->toBe($destination==='credit'?10000:0)
        ->and($credit->protectedPool()['card_requested_minor'])->toBe($destination==='card'?4000:0)
        ->and($credit->protectedPool()['protected_minor'])->toBe(4000)
        ->and($credit->protectedPool()['unverified_reserves'])->toBe(0)
        ->and((int)$this->wallet->entries()->sum('amount_minor'))->toBe($provider)
        ->and(\App\Services\CustomerCreditBankRefunds::eligibleSource($lot->fresh()))->toBeFalse();
    expect(fn()=>$decisions->choose($this->customer,$lot->refund_id,$destination==='credit'?'card':'credit'))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class,'no longer awaiting');
    $this->actingAs($this->admin)->postJson('/api/admin/customer-wallets/credits/'.$lot->id.'/bank-refund',[
        'amount_minor'=>10000,'request_key'=>(string)\Illuminate\Support\Str::uuid(),'reason'=>'No manual conversion allowed'])->assertStatus(422);
})->with(['credit','card']);

it('offers the original payer one confirmed refund choice with replay protection',function(string $destination){
    config(['refund_decisions.enabled'=>true]);
    fundedCreditRefundFixture($this,true);
    $this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',[
        'fingerprint'=>refundPreviewForTest(),'reason'=>'requested_by_customer','requested_for'=>'provider',
        'delivery_method'=>'bookboll_credit',
    ])->assertOk();
    $lot=\App\Models\CustomerBookingCredit::sole();
    $wallet='/api/customer/booking-credits';
    $url=$wallet.'/refunds/'.$lot->refund_id.'/choice';
    $body=['amount_minor'=>10000,'currency'=>'QAR','destination'=>$destination,'confirmed'=>true];
    $this->actingAs($this->owner)->getJson($wallet)->assertOk()->assertJsonCount(0,'data.refund_requests');
    $this->postJson($url,$body)->assertForbidden();
    $this->actingAs($this->customer)->getJson($wallet)->assertOk()
        ->assertJsonCount(1,'data.refund_requests')->assertJsonPath('data.refund_requests.0.amount_minor',10000)
        ->assertJsonPath('data.refund_requests.0.payment_ids.0',$this->payment->id);
    $this->getJson('/api/customer/notifications/feed')->assertOk()->assertJsonPath('data.refundRequests.0.id',$lot->refund_id);
    $this->postJson($url,['confirmed'=>false]+$body)->assertUnprocessable();
    $this->postJson($url,['destination'=>'cash']+$body)->assertUnprocessable();
    $this->postJson($url,['amount_minor'=>5000]+$body)->assertStatus(409);
    $this->postJson($url,['currency'=>'AUD']+$body)->assertStatus(409);
    $lot->update(['blocked_at'=>now()]);
    $this->getJson($wallet)->assertOk()->assertJsonCount(0,'data.refund_requests');
    $this->postJson($url,$body)->assertStatus(409);
    $lot->update(['blocked_at'=>null]);
    config(['refund_decisions.enabled'=>false]);
    $state=$destination==='credit'?'credit_accepted':'card_requested';
    $result=$this->postJson($url,$body)->assertOk()->assertJsonPath('data.state',$state)->json('data');
    $this->postJson($url,$body)->assertOk()->assertJsonPath('data',$result);
    $this->postJson($url,['destination'=>$destination==='credit'?'card':'credit']+$body)->assertStatus(409);
    $this->getJson($wallet)->assertOk()->assertJsonCount(0,'data.refund_requests')
        ->assertJsonPath('data.entries.0.decision_state',$state)
        ->assertJsonPath('data.balances.0.available_minor',$destination==='credit'?10000:0);
    $this->getJson('/api/customer/notifications/feed')->assertOk()->assertJsonCount(0,'data.refundRequests');
    expect(app(\App\Services\CustomerBookingCredit::class)->protectedPool()['protected_minor'])->toBe(4000);
})->with(['credit','card']);

it('blocks payouts when an approved decision loses its reserve',function(){
    config(['refund_decisions.enabled'=>true]);
    fundedCreditRefundFixture($this);
    $this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',['fingerprint'=>refundPreviewForTest(),
        'reason'=>'requested_by_customer','requested_for'=>'bookboll','delivery_method'=>'bookboll_credit'])->assertOk();
    \App\Models\CustomerBookingCredit::sole()->update(['amount_minor'=>3999]);
    expect(fn()=>app(\App\Services\PayoutReconciliation::class)->requireCoverage(999999,1))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class,'unresolved refund');
});

it('reserves legacy pending returns and fails closed without AUD evidence',function(){
    fundedCreditRefundFixture($this);
    $r=\App\Models\PaymentRefund::create(['charge_id'=>$this->payment->charge_id,'source_payment_id'=>$this->payment->id,
        'payment_ids'=>[$this->payment->id],'booking_scope'=>0,'idempotency_key'=>(string)\Illuminate\Support\Str::uuid(),
        'requested_by'=>$this->admin->id,'requested_for'=>'customer','reason'=>'requested_by_customer','policy_version'=>3,
        'delivery_method'=>'online','status'=>'unknown','amount_minor'=>10000,'currency'=>'QAR','before'=>[]]);
    $this->payment->forceFill(['payment_refund_id'=>$r->id])->saveQuietly();
    $checks=app(\App\Services\PayoutReconciliation::class);
    expect($checks->review(4000)['pending_refund_minor'])->toBe(4000)
        ->and($checks->review(4000)['remaining_minor'])->toBe(0)
        ->and(fn()=>$checks->requireCoverage(4000,1))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    $this->payment->forceFill(['processing_cost'=>null])->saveQuietly();
    expect($checks->review(10000)['unverified_refunds'])->toBe(1)
        ->and(fn()=>$checks->requireCoverage(10000,1))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    $r->update(['status'=>'failed']);
    expect($checks->requireCoverage(10000,1)['remaining_minor'])->toBe(9999);
});

it('credit-only policy converts unused credit to card once without a second provider debit',function(){
    fundedCreditRefundFixture($this,true);
    $this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',['fingerprint'=>refundPreviewForTest(),'reason'=>'requested_by_customer','requested_for'=>'provider','delivery_method'=>'bookboll_credit'])->assertOk();
    $credit=\App\Models\CustomerBookingCredit::sole();$ledger=app(\App\Services\BookbollWallet::class);
    $provider=(int)$this->wallet->entries()->sum('amount_minor');$company=$ledger->balances($this->account)['cash_minor'];
    $body=['amount_minor'=>2500,'request_key'=>(string)\Illuminate\Support\Str::uuid(),'reason'=>'Customer requests original card refund'];
    $path='/api/admin/customer-wallets/credits/'.$credit->id.'/bank-refund';
    $this->postJson($path,$body)->assertOk()->assertJsonPath('data.status','succeeded');
    $this->postJson($path,$body)->assertOk();
    app(\App\Services\BusinessWalletProcessor::class)->reconcile($this->gateway->data);
    app(\App\Services\BusinessWalletProcessor::class)->reconcile($this->gateway->data);
    $this->getJson('/api/admin/bookboll-balance/earnings/'.$this->payment->id)->assertOk()
        ->assertJsonPath('data.entry.refund_evidence.card_minor',2500);
    $entry=$this->wallet->entries()->where('type','refund')->firstOrFail();
    foreach (['/api/admin/payments/'.$this->payment->id.'/details',
        '/api/admin/business-wallets/'.$this->wallet->id.'/entries/'.$entry->id.'/records'] as $url) {
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.refund_breakdown.card_minor',2500)
            ->assertJsonPath('data.refund_breakdown.remaining_minor',7500)
            ->assertJsonPath('data.refund_breakdown.total_minor',10000)
            ->assertJsonMissingPath('data.refund_breakdown.user_id');
    }
    expect($this->gateway->calls)->toBe(1)->and((int)$this->wallet->entries()->sum('amount_minor'))->toBe($provider)
        ->and(app(\App\Services\CustomerBookingCredit::class)->statement($this->customer)['balances'][0]['available_minor'])->toBe(7500)
        ->and($ledger->balances($this->account)['cash_minor'])->toBe($company);
    $this->actingAs($this->owner)->postJson($path,array_replace($body,['request_key'=>(string)\Illuminate\Support\Str::uuid()]))->assertForbidden();
});

it('credit-only policy restores failed bank refunds and reserves uncertain outcomes',function(bool $timeout){
    fundedCreditRefundFixture($this);
    $this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',['fingerprint'=>refundPreviewForTest(),'reason'=>'requested_by_customer','requested_for'=>'bookboll','delivery_method'=>'bookboll_credit'])->assertOk();
    $credit=\App\Models\CustomerBookingCredit::sole();$ledger=app(\App\Services\BookbollWallet::class);$before=$ledger->balances($this->account)['cash_minor'];
    $this->gateway->resultStatus=$timeout?'pending':'failed';$this->gateway->timeout=$timeout;
    $body=['amount_minor'=>10000,'request_key'=>(string)\Illuminate\Support\Str::uuid(),'reason'=>'Customer requests bank refund'];
    $path='/api/admin/customer-wallets/credits/'.$credit->id.'/bank-refund';
    $this->postJson($path,$body)->assertOk()->assertJsonPath('data.status',$timeout?'unknown':'failed');
    $this->getJson('/api/admin/customer-wallets/pool?movement=bank')->assertOk()
        ->assertJsonPath('data.pool.protected_minor',4000)->assertJsonPath('data.pool.card_pending_minor',$timeout?4000:0)
        ->assertJsonPath('data.entries.data.0.amount_minor',0)->assertJsonPath('data.activity_difference_minor',0)
        ->assertJsonPath('data.difference_minor',0);
    expect(app(\App\Services\CustomerBookingCredit::class)->statement($this->customer)['balances'][0]['available_minor'])->toBe($timeout?0:10000)
        ->and($ledger->balances($this->account)['cash_minor'])->toBe($before)
        ->and($ledger->balances($this->account)['customer_credit_pool']['protected_minor'])->toBe(4000);
    if($timeout) {
        $this->postJson($path,array_replace($body,['request_key'=>(string)\Illuminate\Support\Str::uuid()]))->assertStatus(409);
        $this->gateway->data['refunds']['data'][0]['status']='failed';
        $this->postJson('/api/admin/customer-wallets/bank-refunds/'.\App\Models\CustomerCreditBankRefund::sole()->id.'/refresh')->assertOk();
        expect(app(\App\Services\CustomerBookingCredit::class)->statement($this->customer)['balances'][0]['available_minor'])->toBe(10000)
            ->and($ledger->balances($this->account)['cash_minor'])->toBe($before);
    }
})->with([false,true]);

it('credit-only policy refunds one pooled booking and leaves the other paid',function(){
    fundedCreditRefundFixture($this,true);
    $cost=array_replace($this->payment->processing_cost,['settlement_payment_minor'=>2000,'settlement_bookboll_fee_minor'=>200,'settlement_fee_minor'=>100,'amount_minor'=>250]);
    $ctx=array_replace($this->payment->financial_context,['total_minor'=>5000,'net_fee_minor'=>500]);
    $this->wallet->entries()->where('payment_id',$this->payment->id)->delete();
    $this->payment->forceFill(['amount'=>50,'processing_cost'=>$cost,'financial_context'=>$ctx])->saveQuietly();
    $second=Booking::withoutEvents(function(){$b=$this->booking->replicate();$b->uuid=(string)\Illuminate\Support\Str::uuid();$b->booking_id='QA-CREDIT-SECOND';$b->save();return $b;});
    $other=Payment::withoutEvents(function()use($second){$p=$this->payment->replicate();$p->booking_id=$second->id;$p->payment_id='QA-CREDIT-OTHER';$p->save();return $p;});
    foreach([$this->payment,$other] as $p)app(\App\Services\SettlementWalletLedger::class)->sync($p->fresh());
    $this->actingAs($this->admin);
    $path='/api/admin/payments/'.$this->payment->id;
    $preview=$this->getJson($path.'/refund-preview?booking_id='.$this->booking->id)->assertOk()->json('data');
    $body=['fingerprint'=>$preview['fingerprint'],'reason'=>'requested_by_customer','booking_id'=>$this->booking->id,'cancel_booking_ids'=>[$this->booking->id]];
    $before=(int)$this->wallet->entries()->sum('amount_minor');
    $this->postJson($path.'/refund',$body)->assertOk();$this->postJson($path.'/refund',$body)->assertOk();
    $entry=$this->wallet->entries()->where('type','online_payment')->where('payment_id',$other->id)->firstOrFail();
    foreach ([$path.'/details','/api/admin/business-wallets/'.$this->wallet->id.'/entries/'.$entry->id.'/records'] as $url) {
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.refund_breakdown.original_minor',10000)
            ->assertJsonPath('data.refund_breakdown.total_minor',5000)
            ->assertJsonPath('data.refund_breakdown.remaining_minor',5000)
            ->assertJsonPath('data.refund_breakdown.card_minor',0);
    }
    expect((int)$this->wallet->entries()->sum('amount_minor'))->toBe($before-2000)
        ->and((int)$this->wallet->entries()->where('type','retained_fee')->sum('amount_minor'))->toBe(-200)
        ->and($other->fresh()->status)->toBe('paid')->and($second->fresh()->status)->toBe('confirmed')
        ->and($this->booking->fresh()->status)->toBe('cancelled')
        ->and(app(\App\Services\CustomerBookingCredit::class)->statement($this->customer)['balances'][0]['available_minor'])->toBe(5000);
});

it('credit-only policy automatically credits customer cancellation without a provider fee charge',function(){
    fundedCreditRefundFixture($this,true);
    $this->actingAs($this->customer);
    $request=\Illuminate\Http\Request::create('/','POST',['booking_id'=>$this->booking->id]);$request->setUserResolver(fn()=>$this->customer);
    $service=app(\App\Services\CustomerBookingCancellation::class);
    $preview=$service->preview($request)->getData(true)['data'];$request->merge(['fingerprint'=>$preview['fingerprint']]);
    $before=(int)$this->wallet->entries()->sum('amount_minor');
    $service->cancel($request);$service->cancel($request);
    expect((int)$this->wallet->entries()->sum('amount_minor'))->toBe($before-3600)
        ->and((int)$this->wallet->entries()->where('type','retained_fee')->sum('amount_minor'))->toBe(0)
        ->and(app(\App\Services\CustomerBookingCredit::class)->statement($this->customer)['balances'][0]['available_minor'])->toBe(10000)
        ->and($this->gateway->calls)->toBe(0);
});

it('credit-only policy rejects spent and reserved credit and event earnings for bank refunds',function(){
    fundedCreditRefundFixture($this);
    $this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',['fingerprint'=>refundPreviewForTest(),'reason'=>'requested_by_customer','requested_for'=>'bookboll'])->assertOk();
    $credit=\App\Models\CustomerBookingCredit::sole();
    \App\Models\CustomerBookingCreditUse::create(['credit_id'=>$credit->id,'booking_id'=>$this->booking->id,'payment_id'=>$this->payment->id,'amount_minor'=>1000,'native_amount_minor'=>2500,'fee_minor'=>100,'state'=>'reserved']);
    $path='/api/admin/customer-wallets/credits/'.$credit->id.'/bank-refund';
    $body=['amount_minor'=>10000,'request_key'=>(string)\Illuminate\Support\Str::uuid(),'reason'=>'Customer requested bank refund'];
    $this->postJson($path,$body)->assertStatus(409);
    $credit->update(['source_type'=>'event_earnings']);
    $this->postJson($path,$body)->assertStatus(422);
    expect($this->gateway->calls)->toBe(0);
});

it('credit-only policy leaves a paid-out provider owing its share plus fee',function(){
    fundedCreditRefundFixture($this,true);
    $this->wallet->entries()->where('event_key','qa-credit-buffer')->delete();
    app(\App\Services\BusinessWalletLedger::class)->entry($this->wallet,'qa-paid-credit-only','payout',-3400,now(),['stripe_settlement_required'=>false]);
    $this->actingAs($this->admin);
    $this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',['fingerprint'=>refundPreviewForTest(),'reason'=>'requested_by_customer'])->assertOk();
    expect(app(\App\Services\BusinessWalletLedger::class)->balances($this->wallet)['owed_minor'])->toBe(4000)
        ->and(\App\Models\BusinessWalletDebt::where('type','credit_refund_advance')->sum('amount_minor'))->toEqual(4000);
    app(\App\Services\BusinessWalletLedger::class)->entry($this->wallet,'qa-next-credit-only','online_payment',5000,now(),['stripe_settlement_required'=>false]);
    expect(app(\App\Services\BusinessWalletLedger::class)->balances($this->wallet)['available_minor'])->toBe(1000);
});

it('credit-only policy charges actual bank refund FX to Bookboll and recognizes its Wise movement',function(){
    fundedCreditRefundFixture($this,true);
    $this->postJson('/api/admin/payments/'.$this->payment->id.'/refund',['fingerprint'=>refundPreviewForTest(),'reason'=>'requested_by_customer','requested_for'=>'provider'])->assertOk();
    $credit=\App\Models\CustomerBookingCredit::sole();$ledger=app(\App\Services\BookbollWallet::class);
    $before=$ledger->balances($this->account)['cash_minor'];$provider=(int)$this->wallet->entries()->sum('amount_minor');
    $body=['amount_minor'=>2500,'request_key'=>(string)\Illuminate\Support\Str::uuid(),'reason'=>'Customer requested original card'];
    $this->postJson('/api/admin/customer-wallets/credits/'.$credit->id.'/bank-refund',$body)->assertOk();
    $bt=['id'=>'txn_credit_bank_refund','source'=>'re_fixture','currency'=>'aud','amount'=>-1002,'fee'=>3,'net'=>-1005,'type'=>'refund'];
    $this->gateway->data['refunds']['data'][0]['balance_transaction']=$bt;
    app(\App\Services\BusinessWalletProcessor::class)->reconcile($this->gateway->data);
    $service=app(\App\Services\CustomerCreditBankRefunds::class);
    $deposit=(int)DB::table('bookboll_wise_deposits')->value('id');
    expect($service->bankMovement($this->account,$deposit,$bt))->toBe(-1005);
    $service->bankMovement($this->account,$deposit,$bt);
    $checks = app(\App\Services\PayoutReconciliation::class);
    expect($checks->requireCoverage(4000, 1000)['remaining_minor'])->toBe(0);
    $posting = $this->account->entries()->where('type','customer_credit_bank_refund')->firstOrFail();
    $posting->increment('amount_minor');
    expect($checks->review(100000)['unmatched_returns'])->toBe(1)
        ->and($checks->review(100000)['review_payment_id'])->toEqual($this->payment->id)
        ->and(fn() => $checks->requireCoverage(100000, 1000))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class)
        ->and(fn() => app(\App\Services\CustomerBookingCredit::class)->assertPayoutBacking())->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    $posting->decrement('amount_minor');
    expect($checks->unmatchedReturns())->toBe(0);
    $this->gateway->data['refunds']['data'][0]['balance_transaction']=$bt['id'];
    app(\App\Services\BusinessWalletProcessor::class)->reconcile($this->gateway->data);
    expect($ledger->balances($this->account)['cash_minor'])->toBe($before-5)
        ->and((int)$this->wallet->entries()->sum('amount_minor'))->toBe($provider)
        ->and(app(\App\Services\CustomerBookingCredit::class)->statement($this->customer)['balances'][0]['available_minor'])->toBe(7500);
});

it('rejects unsupported amounts before quoting or executing a full refund', function () {
    $path = '/api/admin/payments/'.$this->payment->id;
    $fingerprint = refundPreviewForTest();
    foreach (['amount','amount_minor','refund_amount','refund_amount_minor'] as $field) {
        $this->getJson($path.'/refund-preview?'.$field.'=42')->assertStatus(422);
        $this->postJson($path.'/refund',[$field=>42,'fingerprint'=>$fingerprint,
            'reason'=>'requested_by_customer','delivery_method'=>'bookboll_credit'])->assertStatus(422);
    }
    expect($this->payment->fresh()->status)->toBe('paid')->and($this->payment->fresh()->payment_refund_id)->toBeNull();
});

it('reserves custom portions once and reconciles original tax and card or credit decisions', function () {
    config(['refund_decisions.enabled'=>true,'refund_decisions.deliver_cards'=>true]);
    fundedCreditRefundFixture($this,true);
    $tax = ['total_minor'=>10000,'net_minor'=>9524,'tax_minor'=>476,
        'components'=>[['name'=>'VAT','rate_bps'=>500,'amount_minor'=>476]]];
    $this->payment->forceFill(['financial_context'=>$this->payment->financial_context + ['tax'=>$tax]])->saveQuietly();
    $path = '/api/admin/payments/'.$this->payment->id;
    $quote = fn($amount)=>$this->getJson($path.'/refund-preview?partial_minor='.$amount);
    $body = ['fee_payer'=>'bookboll','reason'=>'requested_by_customer','requested_for'=>'provider'];
    $full = refundPreviewForTest();
    $quote(0)->assertStatus(422);
    $quote(10001)->assertStatus(422);
    $quoted = $quote(3333)->assertOk()->json('data');
    $first = $body + ['partial_minor'=>3333,'fingerprint'=>$quoted['fingerprint']];
    $this->postJson($path.'/refund',array_replace($first,['partial_minor'=>2222]))->assertStatus(409);
    $this->postJson($path.'/refund',$first)->assertOk();
    $this->postJson($path.'/refund',$first)->assertOk();
    $this->postJson($path.'/refund',$body + ['fingerprint'=>$full])->assertStatus(409);
    $this->postJson($path.'/refund',array_replace($first,['fee_payer'=>'provider']))->assertStatus(409);
    $quote(6668)->assertStatus(422);
    $firstLot = \App\Models\CustomerBookingCredit::sole();
    $decisions = app(\App\Services\RefundDecisions::class);
    $decisions->choose($this->customer,$firstLot->refund_id,'card');
    expect(\App\Services\RefundCardDelivery::authorized($firstLot->fresh()))->toBeTrue();
    $second = $quote(6667)->assertOk()->json('data');
    expect($quoted['tax']['tax_minor'] + $second['tax']['tax_minor'])->toBe(476);
    $this->postJson($path.'/refund',$body + ['partial_minor'=>6667,'fingerprint'=>$second['fingerprint']])->assertOk();
    $decisions->choose($this->customer,\App\Models\CustomerBookingCredit::latest('id')->first()->refund_id,'credit');
    $notice=\App\Services\RefundNotifications::detail($this->customer,$firstLot->refund_id);
    expect($notice['amount_minor'])->toBe(3333)->and($notice['totals']['remaining_minor'])->toBe(6667)
        ->and($notice['totals']['total_minor'])->toBe(10000);
    $this->postJson($path.'/refund/document',['action'=>'link','refund_id'=>$firstLot->refund_id])->assertOk();
    $this->postJson($path.'/refund/document',['action'=>'link','refund_id'=>99999999])->assertNotFound();
    $pool = app(\App\Services\CustomerBookingCredit::class)->protectedPool();
    $p = $this->payment->fresh();
    $detail = \App\Support\ReceiptRefundEvidence::breakdown($p);
    expect($pool['unverified_reserves'])->toBe(0)->and($pool['protected_minor'])->toBe(4000)
        ->and($detail['remaining_minor'])->toBe(6667)->and($detail['total_minor'])->toBe(10000)
        ->and($p->financial_context['partial_refund']['provider_debit_minor'])->toBe(3400)
        ->and($p->financial_context['partial_refund']['bookboll_minor'])->toBe(600)
        ->and(\App\Support\SaleTax::payment($p)['returned_minor'])->toBe(476)
        ->and(\App\Models\PaymentRefund::count())->toBe(2);
    $quote(1)->assertStatus(422);
});

it('keeps only the commission portion paid by the provider across mixed refund fee choices', function () {
    $row = ['id'=>'5:platform','operator'=>'provider','row_kind'=>'allocation','status'=>'paid',
        'recipient_kind'=>'bookboll','currency'=>'QAR','amount'=>10,'source_payment_id'=>5,
        'financial_context'=>['partial_refund'=>['loss_minor'=>6300,'fee_loss_minor'=>600,
            'retained_fee_minor'=>200,'provider_loss_minor'=>5700,'state'=>'refunded']]];
    $parts = \App\Support\ProcessorReversalRows::expand($row);
    expect(array_map(fn($r)=>(int)$r['amount'],$parts))->toBe([4,4,2])
        ->and($parts[2]['retained_portion'])->toBeTrue()
        ->and($parts[1]['status'])->toBe('refunded');
});

it('rechecks the payer and suppresses a stale choice while delivering one wallet outcome',function(){
    $this->customer->update(['email'=>'wallet-test@example.com']);
    $lot=prepareCardDelivery($this,false);
    $id=$lot->refund_id;
    $out=app(\App\Services\NotificationOutbox::class);
    $rows=fn($event)=>\Illuminate\Support\Facades\DB::table($out::TABLE)
        ->where('source','refund_update')->where('source_id',$id)->where('event',$event);
    \App\Services\RefundNotifications::prepare($id,'initial');
    \App\Services\RefundNotifications::prepare($id,'initial');
    $provider=$this->actingAs($this->owner)->getJson('/api/admin/notifications/feed')->assertOk()->json('data.items');
    $effect=collect($provider)->where('title','Customer refund')->sole();
    expect($effect['sub'])->toContain('AUD','Entry #')->not->toContain('QAR')
        ->and($effect['to'])->toContain('entry=')->and($effect['action'])->toBeFalse();
    config(['preview.enabled'=>true]);
    $prompt=$rows('refund_choice')->sole();
    $message=\App\Services\RefundNotifications::resolve($prompt);
    expect($message['body'])->toContain('/my-credit-wallet?refund='.$id,'QAR 100.00')
        ->and(\App\Services\RefundNotifications::detail($this->owner,$id))->toBeNull();
    $choices=app(\App\Services\RefundDecisions::class);
    $choices->choose($this->customer,$id,'credit');
    $choices->choose($this->customer,$id,'credit');
    $out->run();
    $out->run();
    expect($rows('refund_choice')->sole()->state)->toBe('suppressed')
        ->and($rows('refund_credit')->sole()->state)->toBe('preview')
        ->and(\App\Services\RefundNotifications::inbox($this->customer)[0]['event'])->toBe('refund_credit')
        ->and(\App\Services\RefundNotifications::inbox($this->owner))->toBe([])
        ->and($this->gateway->calls)->toBe(0);
});

it('keeps a delayed card request protected and routes only one overdue notice',function(){
    $lot=prepareCardDelivery($this);
    $this->travel(25)->hours();
    $id=$lot->refund_id;
    $before=app(\App\Services\CustomerBookingCredit::class)->protectedPool();
    \App\Services\RefundNotifications::prepare($id,'delay-0');
    \App\Services\RefundNotifications::prepare($id,'delay-0');
    expect(DB::table('notification_deliveries')->where('event','refund_delayed')->where('source_id',$id)->count())->toBe(1)
        ->and(app(\App\Services\CustomerBookingCredit::class)->protectedPool())->toBe($before)
        ->and($this->gateway->calls)->toBe(0);
});
