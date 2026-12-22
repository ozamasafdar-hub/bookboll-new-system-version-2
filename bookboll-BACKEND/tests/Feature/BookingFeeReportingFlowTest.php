<?php

use App\Models\{Booking, Business, BusinessMembership, BusinessPaymentConnection, BusinessSubscription, MarketSetting, Payment, ProviderWallet, StripeSession, User};
use App\Services\StripeService;
use App\Support\{Capabilities, MarketSettings};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http, Mail, Notification, Storage};
use Nnjeim\World\Models\{City, Country, State};
use Spatie\Permission\Models\{Permission, Role};
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

// Only the processor transport is simulated. Booking validation, fee resolution,
// persisted payments, Connect allocation, settlement, collection and reporting
// use the real application paths and the disposable MySQL database.
class FeeFlowStripeTransport implements \Stripe\HttpClient\ClientInterface
{
    public array $checkout = [];
    public array $calls = [];
    public array $sessions = [];
    public array $unpaid = [];
    public array $sessionStates = [];
    public array $intentStates = [];
    public bool $failSessionRead = false;
    public function request($method, $url, $headers, $params, $hasFile, $apiMode = 'v1')
    {
        $path = parse_url($url, PHP_URL_PATH);
        $this->calls[] = [$method, $path];
        if (str_starts_with($path,'/v1/checkout/sessions/cs_test_fee_flow')) {
            if ($this->failSessionRead) throw new RuntimeException('Processor unavailable');
            if (str_ends_with($path,'/expire')) {
                $id=basename(dirname($path));$this->sessionStates[$id]='expired';$this->unpaid[]=$id;
                return [json_encode($this->paidSession($id)->toArray()),200,[]];
            }
        }
        $body = match (true) {
            $path === '/v1/checkout/sessions' && $method === 'post' => $this->newCheckout($params),
            str_starts_with($path, '/v1/checkout/sessions/cs_test_fee_flow') => $this->paidSession(basename($path))->toArray(),
            $path === '/v1/customers/cus_fee_flow' => ['id'=>'cus_fee_flow','object'=>'customer'],
            $path === '/v1/accounts/acct_fee_flow' => ['id'=>'acct_fee_flow','object'=>'account','country'=>'US','charges_enabled'=>true,'payouts_enabled'=>true,'capabilities'=>['transfers'=>'active']],
            str_starts_with($path, '/v1/payment_intents/pi_fee_flow') => $this->intent(basename($path)),
            default => throw new RuntimeException("Unexpected Stripe request: $method $path"),
        };
        return [json_encode($body), 200, []];
    }
    private function newCheckout(array $params): array
    {
        $this->checkout = $params;
        $id = 'cs_test_fee_flow'.(count($this->sessions) ? '_'.(count($this->sessions)+1) : '');
        $this->sessions[$id] = $params;
        return ['id'=>$id,'object'=>'checkout.session','url'=>'https://checkout.stripe.com/'.$id];
    }
    private function intent(string $id): array
    {
        $checkout = $this->sessions[str_replace('pi_', 'cs_test_', $id)];
        return array_merge([
            'id'=>$id,'object'=>'payment_intent','status'=>$this->intentStates[$id]??'succeeded',
            'amount_received'=>array_sum(array_map(fn($line)=>$line['price_data']['unit_amount']*($line['quantity']??1),$checkout['line_items'])),
            'currency'=>$checkout['line_items'][0]['price_data']['currency'],
            'transfer_data'=>null,
            'latest_charge'=>['id'=>str_replace('pi_', 'ch_', $id),'object'=>'charge','receipt_url'=>'https://pay.stripe.com/receipts/test_fee_flow'],
        ], $checkout['payment_intent_data'] ?? []);
    }
    public function paidSession(?string $id = null): \Stripe\Checkout\Session
    {
        $id ??= array_key_last($this->sessions);
        $checkout = $this->sessions[$id];
        $paid = !in_array($id, $this->unpaid, true);
        return \Stripe\Checkout\Session::constructFrom([
            'id'=>$id,'object'=>'checkout.session','payment_status'=>$paid?'paid':'unpaid',
            'payment_intent'=>($paid||isset($this->intentStates[str_replace('cs_test_','pi_',$id)]))?str_replace('cs_test_', 'pi_', $id):null,'metadata'=>$checkout['metadata'],
            'status'=>$this->sessionStates[$id]??($paid?'complete':'expired'),
            'amount_total'=>array_sum(array_map(fn($line)=>$line['price_data']['unit_amount']*($line['quantity']??1),$checkout['line_items'])),
            'currency'=>$checkout['line_items'][0]['price_data']['currency'],
        ]);
    }
}

beforeEach(function () {
    config(['preview.enabled'=>false,'preview.workspace'=>false,'services.stripe.secret'=>'sk_test_fee_flow','cashier.secret'=>'sk_test_fee_flow']);
    Http::preventStrayRequests();
    Notification::fake();
    Mail::fake();
    Storage::fake('public');
    // Invoice layout is not under test; avoid loading remote PDF assets.
    \Barryvdh\DomPDF\Facade\Pdf::shouldReceive('loadView')->andReturnSelf();
    \Barryvdh\DomPDF\Facade\Pdf::shouldReceive('output')->andReturn('%PDF-test');
    foreach (['super_admin','provider_admin','customer'] as $name) {
        $role = Role::findOrCreate($name, 'web');
        $permissions = Capabilities::roleMap()[$name] ?? [];
        foreach ($permissions as $permission) Permission::findOrCreate($permission, 'web');
        $role->syncPermissions($permissions);
    }
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->platform = User::factory()->create(['status'=>'active']);
    $this->platform->assignRole('super_admin');
    $this->owner = User::factory()->create(['status'=>'active']);
    $this->owner->assignRole('provider_admin');
    $this->customer = User::factory()->create(['status'=>'active','stripe_id'=>'cus_fee_flow']);
    $this->customer->assignRole('customer');
    $this->country = Country::create(['name'=>'QA fee country','iso2'=>'ZQ','iso3'=>'ZQA','phone_code'=>'0','region'=>'Asia','subregion'=>'Asia','status'=>1]);
    $state = State::create(['name'=>'QA state','country_id'=>$this->country->id,'country_code'=>'ZQA']);
    $this->city = City::create(['name'=>'QA fee city','country_id'=>$this->country->id,'country_code'=>'ZQA','state_id'=>$state->id,'status'=>1]);
    $this->business = Business::create(['name'=>'QA fee business','username'=>'qa-fee-flow','owner_id'=>$this->owner->id,'country_id'=>$this->country->id,'plan'=>'free','status'=>'active']);
    BusinessMembership::create(['business_id'=>$this->business->id,'user_id'=>$this->owner->id,'role'=>'owner','scope'=>'all','status'=>'active']);
    ['venue'=>$this->venue,'listings'=>$listings,'date'=>$this->date] = courtPool(4, ['court'=>['max'=>2]]);
    $this->venue->forceFill(['owner_user_id'=>$this->owner->id,'business_id'=>$this->business->id,'operator_type'=>'provider','country_id'=>$this->country->id,'city_id'=>$this->city->id,'currency_override'=>'QAR','min_advance_booking'=>0])->save();
    $this->listing = $listings['court'];
    $this->listing->update(['base_price'=>100,'commission_rate'=>null,'min_advance_minutes'=>0,'show_on_customer'=>true,'show_on_admin'=>true,'payment_options'=>[
        'deposit_enabled'=>true,'deposit'=>['enabled'=>true,'percentage'=>99],
        'online_payment_enabled'=>true,'site_deposit_enabled'=>true,'site_deposit_percentage'=>99,'site_online_enabled'=>true,
    ]]);
    $this->stripeTransport = new FeeFlowStripeTransport();
    \Stripe\ApiRequestor::setHttpClient($this->stripeTransport);
});

afterEach(function () {
    \Stripe\ApiRequestor::setHttpClient(new \Stripe\HttpClient\CurlClient());
});

function shareableArrival($test, ?User $customer = null, string $start = '20:00'): Booking {
    config(['business_wallet.enabled'=>true,'business_wallet.settlement_currency'=>true,'business_wallet.processing_fees'=>true]);
    $test->actingAs($test->platform)->postJson('/api/admin/bookings/dashboard',[
        'listing_id'=>$test->listing->id,'location_id'=>$test->venue->id,'customer_id'=>($customer??$test->customer)->id,
        'booking_date'=>$test->date,'start_time'=>$start,'end_time'=>$start==='20:00'?'21:00':'22:00','payment_method'=>'cash','total'=>100,
    ])->assertCreated()->assertJsonPath('success',true);
    return Booking::latest('id')->firstOrFail();
}
function sharedLinkToken($test, array $ids): string {
    $url=$test->actingAs($test->owner)->postJson('/api/admin/bookings/shared-payment-link',['booking_ids'=>$ids])
        ->assertOk()->assertJsonPath('success',true)->json('data.link');
    return substr($url,strpos($url,'#token=')+7);
}

it('presents the same payment share details on combined links and individual collection drawers', function (?int $minutes) {
    $this->venue->update(['timezone_override'=>'Asia/Qatar']);
    $a = shareableArrival($this);
    $b = shareableArrival($this, null, '21:00');
    $links = app(\App\Services\BookingPaymentLinks::class);
    $link = $links->issue($this->owner, [$b->id, $a->id], 80, cancelAfter: $minutes);
    $shared = $links->staffSummary($link);
    $drawer = $this->actingAs($this->owner)->getJson("/api/admin/bookings/{$b->id}/crm")
        ->assertOk()->json('data.online_collection');

    foreach ([$shared, $drawer] as $summary) {
        expect($summary['booking_references'])->toBe([$a->booking_id, $b->booking_id])
            ->and($summary['venue_timezone'])->toBe('Asia/Qatar')
            ->and($summary['status'])->toBe('offered')
            ->and($summary['currency'])->toBe('QAR')
            ->and($summary['requires_account'])->toBeFalse()
            ->and($summary['expires_at'])->toBe($link->expires_at->toIso8601String())
            ->and($summary['cancel_after_minutes'])->toBe($minutes)
            ->and($summary['cancel_unpaid_at'])->toBe($link->cancel_unpaid_at?->toIso8601String());
    }
    expect($drawer['link'])->toBe($shared['link'])
        ->and($drawer['total_amount'])->toEqual(40)
        ->and($drawer['checkout_total_amount'])->toEqual(80)
        ->and($shared['total_amount'])->toEqual(80);
})->with([[null], [30]]);

it('uses the shorter checkout expiry for payment share without inventing a cancellation deadline', function () {
    $walkin = User::factory()->create(['email'=>'walkin@bookboll.local']);
    $walkin->assignRole('customer');
    $a = shareableArrival($this, $walkin);
    $links = app(\App\Services\BookingPaymentLinks::class);
    $link = $links->issue($this->owner, [$a->id]);
    $token = \Illuminate\Support\Facades\Crypt::decryptString($link->token_encrypted);
    $this->actingAs($this->customer, 'sanctum')->postJson('/api/customer/booking-payment-links/checkout', ['token'=>$token])->assertOk();
    $row = \App\Models\BookingOnlineCollection::where('booking_id', $a->id)->sole();
    expect($row->expires_at->lt($link->expires_at))->toBeTrue();
    foreach ([$links->staffSummary($link->fresh()), app(\App\Services\BookingOnlineCollections::class)->present($row)] as $summary) {
        expect($summary['status'])->toBe('open')
            ->and($summary['requires_account'])->toBeTrue()
            ->and($summary['booking_references'])->toBe([$a->booking_id])
            ->and($summary['expires_at'])->toBe($row->expires_at->toIso8601String())
            ->and($summary['cancel_unpaid_at'])->toBeNull()
            ->and($summary['cancel_after_minutes'])->toBeNull();
    }
});

it('expires opted-in unpaid bookings once at the deadline and keeps never bookings',function(int $minutes){
    $a=shareableArrival($this);$b=shareableArrival($this,null,'21:00');
    $service=app(\App\Services\BookingPaymentLinks::class);
    $link=$service->issue($this->owner,[$a->id],40,null,null,[],$minutes);
    $never=$service->issue($this->owner,[$b->id]);
    expect($link->cancel_after_minutes)->toBe($minutes)->and($never->cancel_unpaid_at)->toBeNull();
    $this->travel($minutes-1)->minutes();
    expect(app(\App\Services\BookingPaymentDeadlines::class)->sweep())->toBe(0);
    $this->travel(2)->minutes();
    expect(app(\App\Services\BookingPaymentDeadlines::class)->sweep())->toBe(1)
        ->and($a->fresh()->status)->toBe('cancelled')->and($b->fresh()->status)->toBe('confirmed')
        ->and($a->payments()->whereIn('status',['pending','unpaid'])->count())->toBe(0);
    expect(app(\App\Services\BookingPaymentDeadlines::class)->sweep())->toBe(0);
    $token=\Illuminate\Support\Facades\Crypt::decryptString($link->token_encrypted);
    $this->postJson('/api/customer/booking-payment-links/inspect',['token'=>$token])->assertStatus(410);
})->with([10,30,60]);

it('preserves a paid partial combined link after its deadline with a delayed webhook',function(){
    $a=shareableArrival($this);$b=shareableArrival($this,null,'21:00');
    $link=app(\App\Services\BookingPaymentLinks::class)->issue($this->owner,[$a->id,$b->id],80,null,null,[],10);
    $token=\Illuminate\Support\Facades\Crypt::decryptString($link->token_encrypted);
    $this->actingAs($this->customer,'sanctum')->postJson('/api/customer/booking-payment-links/checkout',['token'=>$token])->assertOk();
    $session=array_key_last($this->stripeTransport->sessions);
    $this->travel(11)->minutes();
    expect(app(\App\Services\BookingPaymentDeadlines::class)->sweep())->toBe(0)->and($a->fresh()->status)->toBe('confirmed');
    $result=app(StripeService::class)->fulfillPaidCheckoutSession($session,$this->stripeTransport->paidSession($session));
    expect($result['processed'])->toBeTrue($result['error']??'');
    expect(app(\App\Services\BookingPaymentDeadlines::class)->sweep())->toBe(0)
        ->and($a->payments()->where('status','pending')->where('type','full')->value('amount'))->toEqual(60)
        ->and($b->fresh()->status)->toBe('confirmed');
});

it('disarms closed timed links and waits for in-flight checkout creation',function(){
    $a=shareableArrival($this);$b=shareableArrival($this,null,'21:00');
    $service=app(\App\Services\BookingPaymentLinks::class);
    $link=$service->issue($this->owner,[$a->id],100,null,null,[],10);
    $other=$service->issue($this->owner,[$b->id],100,null,null,[],10);
    $service->close($this->owner,$link->id);$other->update(['status'=>'creating']);
    $this->travel(11)->minutes();
    expect(app(\App\Services\BookingPaymentDeadlines::class)->sweep())->toBe(0)
        ->and($a->fresh()->status)->toBe('confirmed')->and($b->fresh()->status)->toBe('confirmed');
});

it('closes an unpaid open checkout before cancelling and does not cancel on processor failure',function(){
    $a=shareableArrival($this);
    $link=app(\App\Services\BookingPaymentLinks::class)->issue($this->owner,[$a->id],100,null,null,[],10);
    $token=\Illuminate\Support\Facades\Crypt::decryptString($link->token_encrypted);
    $this->actingAs($this->customer,'sanctum')->postJson('/api/customer/booking-payment-links/checkout',['token'=>$token])->assertOk();
    $id=array_key_last($this->stripeTransport->sessions);$this->stripeTransport->unpaid[]=$id;$this->stripeTransport->sessionStates[$id]='open';
    $this->travel(11)->minutes();$this->stripeTransport->failSessionRead=true;
    expect(app(\App\Services\BookingPaymentDeadlines::class)->sweep())->toBe(0)->and($a->fresh()->status)->toBe('confirmed');
    $this->stripeTransport->failSessionRead=false;
    expect(app(\App\Services\BookingPaymentDeadlines::class)->sweep())->toBe(1)->and($a->fresh()->status)->toBe('cancelled')
        ->and($this->stripeTransport->calls)->toContain(['post','/v1/checkout/sessions/'.$id.'/expire']);
});

it('keeps a booking during asynchronous payment processing and after partial offline collection',function(){
    $a=shareableArrival($this);$b=shareableArrival($this,null,'21:00');
    $service=app(\App\Services\BookingPaymentLinks::class);
    $link=$service->issue($this->owner,[$a->id],100,null,null,[],10);
    $service->issue($this->owner,[$b->id],100,null,null,[],10);
    $p=$b->payments()->where('type','full')->first();
    $this->actingAs($this->owner)->putJson('/api/admin/bookings/'.$b->id.'/payments/'.$p->id.'/collect',['method'=>'cash','amount'=>40,'expected_amount'=>100,'discount'=>0])->assertOk();
    $token=\Illuminate\Support\Facades\Crypt::decryptString($link->token_encrypted);
    $this->actingAs($this->customer,'sanctum')->postJson('/api/customer/booking-payment-links/checkout',['token'=>$token])->assertOk();
    $id=array_key_last($this->stripeTransport->sessions);$this->stripeTransport->unpaid[]=$id;$this->stripeTransport->sessionStates[$id]='complete';
    $intent=str_replace('cs_test_','pi_',$id);$this->stripeTransport->intentStates[$intent]='processing';
    $this->travel(11)->minutes();
    expect(app(\App\Services\BookingPaymentDeadlines::class)->sweep())->toBe(0)
        ->and($a->fresh()->status)->toBe('confirmed')->and($b->fresh()->status)->toBe('confirmed');
    $this->stripeTransport->intentStates[$intent]='requires_payment_method';
    expect(app(\App\Services\BookingPaymentDeadlines::class)->sweep())->toBe(1)->and($a->fresh()->status)->toBe('cancelled');
});

it('creates selected timed links atomically with a batch and preserves the timer on retry',function(string $mode){
    config(['business_wallet.enabled'=>true,'business_wallet.settlement_currency'=>true,'business_wallet.processing_fees'=>true]);
    $body=['batch_id'=>(string)\Illuminate\Support\Str::uuid(),'listing_id'=>$this->listing->id,'location_id'=>$this->venue->id,
        'customer_id'=>$this->customer->id,'payment_method'=>'cash','slots'=>[
            ['booking_date'=>$this->date,'start_time'=>'20:00','end_time'=>'21:00','total'=>100],
            ['booking_date'=>$this->date,'start_time'=>'21:00','end_time'=>'22:00','total'=>100]],
        'payment_link_plan'=>['mode'=>$mode,'slot_indices'=>[0],'amount'=>40,'amounts'=>[40,100],'cancel_after_minutes'=>30]];
    $r=$this->actingAs($this->platform)->postJson('/api/admin/bookings/dashboard',$body)->assertCreated()->assertJsonPath('success',true);
    $link=$r->json('data.payment_links.0');expect($link['total_amount'])->toEqual(40)->and($link['booking_ids'])->toHaveCount(1);
    $again=$this->postJson('/api/admin/bookings/dashboard',$body)->assertOk();
    expect($again->json('data.payment_links.0.id'))->toBe($link['id'])->and($again->json('data.payment_links.0.cancel_unpaid_at'))->toBe($link['cancel_unpaid_at']);
    $this->travel(31)->minutes();
    expect(app(\App\Services\BookingPaymentDeadlines::class)->sweep())->toBe(1)
        ->and(Booking::find($r->json('data.bookings.1.id'))->status)->toBe('confirmed');
})->with(['combined','separate']);

it('rolls back a new batch if its payment-link amount is invalid',function(){
    config(['business_wallet.enabled'=>true,'business_wallet.settlement_currency'=>true]);
    $before=Booking::count();
    $this->actingAs($this->platform)->postJson('/api/admin/bookings/dashboard',[
        'batch_id'=>(string)\Illuminate\Support\Str::uuid(),'listing_id'=>$this->listing->id,'location_id'=>$this->venue->id,'customer_id'=>$this->customer->id,'payment_method'=>'cash',
        'slots'=>[['booking_date'=>$this->date,'start_time'=>'20:00','end_time'=>'21:00','total'=>100]],
        'payment_link_plan'=>['mode'=>'combined','slot_indices'=>[0],'amount'=>0.001,'cancel_after_minutes'=>10],
    ])->assertStatus(422);
    expect(Booking::count())->toBe($before);
});

it('charges the shared link fee only on the discounted receipt and releases expired points', function (bool $expire) {
    $this->actingAs($this->owner)->putJson('/api/admin/provider-rewards',[
        'currency'=>'QAR','revision'=>0,'published'=>true,
        'rules'=>array_replace(\App\Services\ProviderRewardRules::DEFAULTS,['discount_units'=>20]),
    ])->assertOk();
    $first=shareableArrival($this);
    $token=sharedLinkToken($this,[$first->id]);
    $path='/api/customer/booking-payment-links/checkout';
    $this->actingAs($this->customer,'sanctum')->postJson($path,['token'=>$token])->assertOk();
    $session=array_key_last($this->stripeTransport->sessions);
    $result=app(StripeService::class)->fulfillPaidCheckoutSession($session,$this->stripeTransport->paidSession($session));
    expect($result['processed'])->toBeTrue();
    $second=shareableArrival($this,$this->customer,'21:00');
    $token=sharedLinkToken($this,[$second->id]);
    $offer=app(\App\Services\BookingPaymentLinks::class)->rewardPreview($token,$this->customer);
    expect($offer['discount_minor'])->toBe(2000);
    $this->actingAs($this->customer,'sanctum')->postJson($path,['token'=>$token,'provider_reward'=>str_repeat('a',64)])->assertConflict();
    $this->postJson($path,['token'=>$token,'provider_reward'=>$offer['proof']])->assertOk();
    $session=array_key_last($this->stripeTransport->sessions);
    $balance=fn()=>app(\App\Services\ProviderRewards::class)->statement($this->customer,$this->business->id,'QAR');
    expect($balance()['held'])->toBe(100);
    if ($expire) {
        app(\App\Services\BookingPaymentLinks::class)->expireSession($session);
        expect($balance()['points'])->toBe(100)->and($second->fresh()->total_price)->toEqual(100);
        return;
    }
    $result=app(StripeService::class)->fulfillPaidCheckoutSession($session,$this->stripeTransport->paidSession($session));
    expect($result['processed'])->toBeTrue($result['error']??'');
    $receipt=$second->payments()->where('status','paid')->sole();
    expect($receipt->amount)->toEqual(80)->and($receipt->financial_context['net_fee_minor'])->toBe(400)
        ->and($second->fresh()->total_price)->toEqual(80)->and($balance()['points'])->toBe(80);
})->with([true,false]);

it('prices multiple slots and deposits after provider points on either online surface',function($surface,$method){
    $this->actingAs($this->owner)->putJson('/api/admin/provider-rewards',[
        'currency'=>'QAR','revision'=>0,'published'=>true,
        'rules'=>array_replace(\App\Services\ProviderRewardRules::DEFAULTS,['discount_units'=>20]),
    ])->assertOk();
    $this->listing->update(['commission_rate'=>10,'payment_options'=>array_merge($this->listing->payment_options,['online_deposit_pct'=>20])]);
    $first=shareableArrival($this);
    $token=sharedLinkToken($this,[$first->id]);
    $this->actingAs($this->customer,'sanctum')->postJson('/api/customer/booking-payment-links/checkout',['token'=>$token])->assertOk();
    $session=array_key_last($this->stripeTransport->sessions);
    $result=app(StripeService::class)->fulfillPaidCheckoutSession($session,$this->stripeTransport->paidSession($session));
    expect($result['processed'])->toBeTrue();
    $offer=app(\App\Services\ProviderRewards::class)->quote($this->customer,$this->listing,'QAR',20000);
    $this->actingAs($this->customer)->postJson('/api/customer/payments/create-checkout-session',[
        'venue_id'=>$this->venue->id,'listing_id'=>$this->listing->id,'surface'=>$surface,'payment_method'=>$method,
        'provider_reward'=>$offer['proof'],'slots'=>[
            ['date'=>$this->date,'start_time'=>'20:00','end_time'=>'21:00','quantity'=>1],
            ['date'=>$this->date,'start_time'=>'21:00','end_time'=>'22:00','quantity'=>1],
        ],
    ])->assertOk()->assertJsonPath('success',true);
    $slots=Booking::where('id','<>',$first->id)->get();
    expect($slots)->toHaveCount(2);
    foreach ($slots as $slot) {
        expect($slot->total_price)->toEqual(90)->and($slot->discount_amount)->toEqual(10);
        $rate=\App\Support\CommissionPolicy::resolve($this->listing,$surface)['rate'];
        expect((int)$slot->commission_fee_minor)->toBe((int)round(9000*$rate/100));
        if ($method==='deposit_remaining_on_arrival') expect($slot->payments()->sum('amount'))->toEqual(90);
    }
})->with(['marketplace','site'])->with(['online_payment','deposit_remaining_on_arrival']);

it('offers one combined walk-in link without sending messages and requires account ownership before one pooled checkout',function(){
    $walkin=User::factory()->create(['email'=>'walkin@bookboll.local']);$walkin->assignRole('customer');
    $a=shareableArrival($this,$walkin);$b=shareableArrival($this,$walkin,'21:00');
    $token=sharedLinkToken($this,[$a->id,$b->id]);
    expect(count($this->stripeTransport->sessions))->toBe(0)
        ->and(\App\Models\BookingOnlineCollection::where('status','offered')->count())->toBe(2);
    \Illuminate\Support\Facades\Auth::forgetGuards();
    $this->postJson('/api/customer/booking-payment-links/inspect',['token'=>$token])->assertOk()
        ->assertJsonPath('data.requires_account',true)->assertJsonPath('data.amount',200);
    $this->postJson('/api/customer/booking-payment-links/checkout',['token'=>$token])->assertUnauthorized();
    expect($a->fresh()->user_id)->toBe($walkin->id)->and($a->fresh()->status)->toBe('confirmed');
    $this->actingAs($this->customer,'sanctum')->postJson('/api/customer/booking-payment-links/checkout',['token'=>$token])->assertOk();
    $session=array_key_last($this->stripeTransport->sessions);
    foreach([$a,$b] as $booking){
        expect($booking->fresh()->user_id)->toBe($this->customer->id)
            ->and($booking->payments()->where('user_id','!=',$this->customer->id)->count())->toBe(0)
            ->and($booking->payments()->where('status','paid')->count())->toBe(0);
    }
    $other=User::factory()->create(['status'=>'active']);$other->assignRole('customer');
    $this->actingAs($other,'sanctum')->postJson('/api/customer/booking-payment-links/checkout',['token'=>$token])->assertForbidden();
    $result=app(StripeService::class)->fulfillPaidCheckoutSession($session,$this->stripeTransport->paidSession($session));
    expect($result['processed'])->toBeTrue($result['error']??'')->and($result['booking_ids'])->toEqual([$a->id,$b->id]);
    $again=app(StripeService::class)->fulfillPaidCheckoutSession($session,$this->stripeTransport->paidSession($session));
    expect($again['already_processed'])->toBeTrue();
    $receipts=Payment::where('method','online')->where('status','paid')->get();
    expect($receipts)->toHaveCount(2)->and($receipts->sum('amount'))->toEqual(200)
        ->and($receipts->pluck('charge_id')->unique())->toHaveCount(1);
    $charge=['id'=>$receipts->first()->charge_id,'currency'=>'qar','amount'=>20000,'paid'=>true,'captured'=>true,
        'balance_transaction'=>['id'=>'txn_shared','currency'=>'aud','amount'=>8000,'fee'=>200,'net'=>7800,'exchange_rate'=>0.4,'fee_details'=>[]]];
    app(\App\Services\StripeProcessingFees::class)->record($charge);
    app(\App\Services\StripeProcessingFees::class)->record($charge);
    expect((int)\App\Models\BusinessWallet::where('currency','AUD')->sole()->entries()->sum('amount_minor'))->toBe(7400);
    foreach([$a,$b] as $booking) expect($booking->fresh()->full_payment_received)->toBeTruthy();
    $this->get('/payment/success/'.$session)->assertOk()->assertSee($a->booking_id)->assertSee($b->booking_id);
});

it('allocates a custom combined amount exactly and updates each invoice only after payment',function($amount,$expected){
    $a=shareableArrival($this);$b=shareableArrival($this,null,'21:00');
    $b->update(['total_price'=>200,'subtotal'=>200]);$b->payments()->where('type','full')->update(['amount'=>200]);
    $body=['booking_ids'=>[$b->id,$a->id],'amount'=>$amount,'expected_amounts'=>[$a->id=>100,$b->id=>200]];
    $response=$this->actingAs($this->owner)->postJson('/api/admin/bookings/shared-payment-link',$body)->assertOk()->assertJsonPath('success',true);
    $link=\App\Models\BookingPaymentLink::findOrFail($response->json('data.id'));
    $again=$this->postJson('/api/admin/bookings/shared-payment-link',$body)->assertOk();expect($again->json('data.id'))->toBe($link->id);
    expect((float)$a->fresh()->total_price)->toBe(100.0)->and((float)$b->fresh()->total_price)->toBe(200.0);
    $rows=\App\Models\BookingOnlineCollection::whereIn('id',$link->collection_ids)->orderBy('booking_id')->get();
    expect($rows->pluck('amount_minor')->all())->toBe($expected)->and($rows->sum('amount_minor'))->toBe(\App\Support\Money::toMinor($amount,'QAR'));
    $token=\Illuminate\Support\Facades\Crypt::decryptString($link->token_encrypted);
    $this->postJson('/api/customer/booking-payment-links/checkout',['token'=>$token])->assertOk();
    $session=array_key_last($this->stripeTransport->sessions);
    $result=app(StripeService::class)->fulfillPaidCheckoutSession($session,$this->stripeTransport->paidSession($session));
    expect($result['processed'])->toBeTrue($result['error']??'');
    expect(\App\Support\StoredPaymentAllocationCheck::inspect()['invalid_receipts'])->toBe(0);
    $first = $rows->first()->fresh();
    $first->increment('fee_minor');
    expect(\App\Support\StoredPaymentAllocationCheck::inspect()['invalid_receipts'])->toBe(1);
    $first->decrement('fee_minor');
    foreach([$a,$b] as $i=>$booking){
        $initial=$i===0?100:200;$part=$expected[$i]/100;$fresh=$booking->fresh();
        expect((float)$fresh->total_price)->toBe(max((float)$initial,$part))
            ->and((float)$fresh->payments()->where('method','online')->where('status','paid')->sum('amount'))->toBe($part)
            ->and((float)$fresh->payments()->where('status','pending')->sum('amount'))->toBe(max(0.0,$initial-$part))
            ->and(app(\App\Support\BookingPaymentSync::class)->invoiceIsCurrent($fresh))->toBeTrue();
    }
    $count=Payment::count();app(StripeService::class)->fulfillPaidCheckoutSession($session,$this->stripeTransport->paidSession($session));expect(Payment::count())->toBe($count);
})->with([[80.01,[2667,5334]],[350.01,[11667,23334]]]);

it('rejects stale and imprecise custom totals without creating collections',function(){
    $a=shareableArrival($this);$b=shareableArrival($this,null,'21:00');$this->actingAs($this->owner);
    $body=['booking_ids'=>[$a->id,$b->id],'amount'=>80,'expected_amounts'=>[$a->id=>100,$b->id=>99]];
    $this->postJson('/api/admin/bookings/shared-payment-link',$body)->assertStatus(409);
    unset($body['expected_amounts']);$body['amount']=80.001;
    $this->postJson('/api/admin/bookings/shared-payment-link',$body)->assertStatus(422);
    expect(\App\Models\BookingOnlineCollection::count())->toBe(0);
    expect(\App\Services\BookingPaymentLinks::allocateTotal(100,[1=>100,2=>100,3=>100]))->toBe([1=>34,2=>33,3=>33]);
});

it('assigns only the selected walk-in booking and its receipts and closes stale invitations',function(){
    $walkin=User::factory()->create(['email'=>'walkin@bookboll.local']);$walkin->assignRole('customer');
    $a=shareableArrival($this,$walkin);$b=shareableArrival($this,$walkin,'21:00');
    $token=sharedLinkToken($this,[$a->id,$b->id]);
    $this->actingAs($this->owner)->putJson('/api/admin/bookings/'.$a->id.'/dashboard',['customer_id'=>$this->customer->id])->assertOk()->assertJsonPath('success',true);
    expect($a->fresh()->user_id)->toBe($this->customer->id)->and($b->fresh()->user_id)->toBe($walkin->id)
        ->and($a->payments()->where('user_id','!=',$this->customer->id)->count())->toBe(0)
        ->and($a->invoices()->where('user_id','!=',$this->customer->id)->count())->toBe(0)
        ->and((float)$a->fresh()->total_price)->toBe(100.0)->and($walkin->fresh()->email)->toBe('walkin@bookboll.local');
    $this->postJson('/api/customer/booking-payment-links/checkout',['token'=>$token])->assertStatus(410);
});

it('prevents a walk-in customer edit during checkout and rejects occupied reservation edits',function(){
    $walkin=User::factory()->create(['email'=>'walkin@bookboll.local']);$walkin->assignRole('customer');
    $a=shareableArrival($this,$walkin);$token=sharedLinkToken($this,[$a->id]);
    $row=\App\Models\BookingOnlineCollection::sole();$row->update(['status'=>'open']);
    $this->actingAs($this->owner)->putJson('/api/admin/bookings/'.$a->id.'/dashboard',['customer_id'=>$this->customer->id])->assertStatus(409);
    expect($a->fresh()->user_id)->toBe($walkin->id);$row->update(['status'=>'closed']);
    $this->listing->update(['max_bookings_per_slot'=>1]);$b=shareableArrival($this,$walkin,'21:00');
    $this->putJson('/api/admin/bookings/'.$a->id.'/dashboard',['booking_date'=>$this->date,'start_time'=>'21:00','end_time'=>'22:00'])->assertStatus(422);
    expect($a->fresh()->start_time)->toBe($a->start_time);
});

it('allows offline collection while a shared link is only offered and rejects its stale balance',function(){
    $booking=shareableArrival($this);$due=$booking->payments()->whereIn('type',['full','remaining'])->sole();
    $token=sharedLinkToken($this,[$booking->id]);
    $this->putJson('/api/admin/bookings/'.$booking->id.'/payments/'.$due->id.'/collect',['method'=>'cash','amount'=>40,'expected_amount'=>100])
        ->assertOk()->assertJsonPath('success',true);
    $this->postJson('/api/customer/booking-payment-links/checkout',['token'=>$token])->assertStatus(409);
    expect(count($this->stripeTransport->sessions))->toBe(0)->and((float)$due->fresh()->amount)->toBe(60.0);
    $newToken=sharedLinkToken($this,[$booking->id]);expect($newToken)->not->toBe($token);
    $this->postJson('/api/customer/booking-payment-links/inspect',['token'=>$newToken])->assertOk()->assertJsonPath('data.amount',60);
});

it('closes an abandoned combined checkout without cancelling bookings and permits offline payment',function(){
    $a=shareableArrival($this);$b=shareableArrival($this,null,'21:00');
    $token=sharedLinkToken($this,[$a->id,$b->id]);
    $this->postJson('/api/customer/booking-payment-links/checkout',['token'=>$token])->assertOk();
    $session=array_key_last($this->stripeTransport->sessions);$this->stripeTransport->unpaid[]=$session;
    $this->get('/payment/cancel?session_id='.$session)->assertOk()->assertSee('Your booking stays confirmed');
    expect(\App\Models\BookingOnlineCollection::where('status','closed')->count())->toBe(2);
    foreach([$a,$b] as $booking){
        expect($booking->fresh()->status)->toBe('confirmed');
        $p=$booking->payments()->whereIn('type',['full','remaining'])->sole();
        $this->putJson('/api/admin/bookings/'.$booking->id.'/payments/'.$p->id.'/collect',['method'=>'cash','amount'=>100])
            ->assertOk()->assertJsonPath('success',true);
    }
});

it('keeps separate links independent and refuses mixed customer or unauthorized groups',function(){
    $a=shareableArrival($this);$b=shareableArrival($this,null,'21:00');
    $tokenA=sharedLinkToken($this,[$a->id]);$tokenB=sharedLinkToken($this,[$b->id]);
    expect($tokenA)->not->toBe($tokenB);
    $this->postJson('/api/customer/booking-payment-links/checkout',['token'=>$tokenA])->assertOk();
    $session=array_key_last($this->stripeTransport->sessions);
    $result=app(StripeService::class)->fulfillPaidCheckoutSession($session,$this->stripeTransport->paidSession($session));
    expect($result['processed'])->toBeTrue($result['error']??'')->and($b->fresh()->full_payment_received)->toBeFalsy();
    $this->postJson('/api/customer/booking-payment-links/inspect',['token'=>$tokenB])->assertOk()->assertJsonPath('data.amount',100);
    $b->update(['user_id'=>User::factory()->create()->id]);
    $this->postJson('/api/admin/bookings/shared-payment-link',['booking_ids'=>[$a->id,$b->id]])->assertStatus(422);
    $this->actingAs($this->customer)->postJson('/api/admin/bookings/shared-payment-link',['booking_ids'=>[$b->id]])->assertForbidden();
});

it('rolls back every booking in a combined payment if one balance or the pooled amount mismatches',function(){
    $a=shareableArrival($this);$b=shareableArrival($this,null,'21:00');
    $token=sharedLinkToken($this,[$a->id,$b->id]);
    $this->postJson('/api/customer/booking-payment-links/checkout',['token'=>$token])->assertOk();
    $id=array_key_last($this->stripeTransport->sessions);$session=$this->stripeTransport->paidSession($id);
    $session->amount_total=19999;
    $result=app(StripeService::class)->fulfillPaidCheckoutSession($id,$session);
    expect($result['processed'])->toBeFalse()->and(Payment::where('method','online')->count())->toBe(0);
    $session->amount_total=20000;
    $b->payments()->whereIn('type',['full','remaining'])->update(['amount'=>80]);
    $result=app(StripeService::class)->fulfillPaidCheckoutSession($id,$session);
    expect($result['processed'])->toBeFalse()->and(Payment::where('method','online')->count())->toBe(0)
        ->and((float)$a->payments()->whereIn('type',['full','remaining'])->sole()->amount)->toBe(100.0);
});

it('records partial and increased offline arrivals without collection fees or duplicate receipts', function ($amount) {
    config(['business_wallet.enabled'=>true]);
    $this->actingAs($this->platform)->postJson('/api/admin/bookings/dashboard',[
        'listing_id'=>$this->listing->id,'location_id'=>$this->venue->id,
        'booking_date'=>$this->date,'start_time'=>'20:00','end_time'=>'21:00','payment_method'=>'cash','total'=>100,
    ])->assertCreated();
    $booking=Booking::sole(); $due=$booking->payments()->where('type','full')->sole();
    $before=\App\Models\BusinessWalletEntry::count();
    $this->actingAs($this->owner);
    $url='/api/admin/bookings/'.$booking->id.'/payments/'.$due->id.'/collect';
    $payload=['method'=>'cash','amount'=>$amount,'expected_amount'=>100];
    $id=$this->putJson($url,$payload)->assertOk()->assertJsonPath('success',true)->json('data.collected_payment_id');
    expect((float)Payment::find($id)->amount)->toBe((float)$amount)
        ->and((float)$booking->fresh()->total_price)->toBe((float)max(100,$amount))
        ->and(\App\Models\BusinessWalletEntry::count())->toBe($before);
    $this->putJson($url,$payload)->assertStatus(422)->assertJsonPath('success',false);
    expect($booking->payments()->whereIn('type',['full','remaining'])->where('status','paid')->sum('amount'))->toEqual($amount);
    if($amount<100) {
        expect((float)$due->fresh()->amount)->toBe(60.0)->and($due->status)->toBe('pending')->and($booking->fresh()->full_payment_received)->toBeFalsy();
        $this->putJson($url,['method'=>'card','amount'=>60,'expected_amount'=>60])->assertOk()->assertJsonPath('success',true);
    }
    expect($booking->fresh()->full_payment_received)->toBeTruthy()
        ->and(\App\Models\BusinessWalletEntry::count())->toBe($before);
})->with([40,200]);

it('checks out two slots at the same time with independent players, prices and resource use', function ($surface, $method) {
    config(['business_wallet.enabled'=>true, 'business_wallet.settlement_currency'=>true]);
    $this->listing->update(['payment_options'=>array_merge($this->listing->payment_options, [
        'online_deposit_pct'=>20, 'site_online_deposit_pct'=>20,
    ])]);
    $body = [
        'venue_id'=>$this->venue->id, 'listing_id'=>$this->listing->id, 'surface'=>$surface,
        'payment_method'=>$method, 'add_ons'=>[],
        'slots'=>[['date'=>$this->date, 'start_time'=>'20:00', 'end_time'=>'21:00', 'quantity'=>3, 'slot_count'=>2]],
    ];
    $url = '/api/customer/payments/create-checkout-session';
    $this->actingAs($this->customer)->postJson($url, $body)->assertOk()->assertJsonPath('success', true);
    $bookings = Booking::orderBy('id')->get();
    expect($bookings)->toHaveCount(2);
    foreach ($bookings as $booking) {
        expect((int) $booking->players)->toBe(3)
            ->and(substr($booking->start_time, 0, 5))->toBe('20:00')
            ->and((float) $booking->total_price)->toBe(100.0)
            ->and((int) $booking->resourcesAllocated()->sum('booking_resource.quantity'))->toBe(1);
    }
    $lines = $this->stripeTransport->checkout['line_items'];
    $online = array_sum(array_map(fn ($row) => $row['price_data']['unit_amount'] * ($row['quantity'] ?? 1), $lines));
    expect($online)->toBe($method === 'online_payment' ? 20000 : 4000)
        ->and((float) Payment::sum('amount'))->toBe(200.0);
    $this->postJson($url, $body)->assertJsonPath('success', false);
    expect(Booking::count())->toBe(2);
})->with(['marketplace','site'])->with(['online_payment','deposit_remaining_on_arrival']);

it('creates a multi-date batch once and rolls the entire batch back on a capacity conflict', function () {
    $this->listing->update(['max_bookings_per_slot'=>1]);
    $slot=['booking_date'=>$this->date,'start_time'=>'18:00','end_time'=>'19:00','total'=>100];
    $payload=['batch_id'=>(string)\Illuminate\Support\Str::uuid(),'listing_id'=>$this->listing->id,'location_id'=>$this->venue->id,'payment_method'=>'cash',
        'slots'=>[$slot,array_merge($slot,['start_time'=>'19:00','end_time'=>'20:00']),array_merge($slot,['booking_date'=>\Carbon\Carbon::parse($this->date)->addDay()->toDateString(),'total'=>150])]];
    $this->actingAs($this->platform)->postJson('/api/admin/bookings/dashboard',$payload)->assertCreated()->assertJsonCount(3,'data.bookings');
    expect(Booking::count())->toBe(3)->and(Booking::sum('total_price'))->toEqual(350);
    $this->postJson('/api/admin/bookings/dashboard',$payload)->assertOk()->assertJsonCount(3,'data.bookings');
    expect(Booking::count())->toBe(3);
    $payload['slots'][0]['total']=110;
    $this->postJson('/api/admin/bookings/dashboard',$payload)->assertStatus(409);
    $payload['batch_id']=(string)\Illuminate\Support\Str::uuid();
    $payload['slots']=[array_merge($slot,['start_time'=>'21:00','end_time'=>'22:00']),$slot];
    $this->postJson('/api/admin/bookings/dashboard',$payload)->assertStatus(422);
    expect(Booking::count())->toBe(3)->and(Booking::where('start_time','21:00')->count())->toBe(0);
});

function feeFlowReport(User $actor, array $expected, int $entries): array
{
    $test = test()->actingAs($actor);
    $ledger = $test->getJson('/api/admin/payments/dashboard?report_version=2&group_by=stripe')->assertOk()->json('data');
    $analytics = $test->getJson('/api/admin/payments/analytics')->assertOk()->json('data');
    expect($analytics['summary'])->toBe($ledger['summary']);
    expect($ledger['payments']['total'])->toBe($entries);
    $qar = collect($ledger['summary'])->firstWhere('currency', 'QAR');
    foreach ($expected as $key=>$amount) expect($qar[$key] ?? null)->toEqual($amount, $key);
    foreach (['timeline','channels','methods','venues'] as $dimension) {
        foreach ($expected as $key=>$amount) {
            $sum = collect($analytics['analytics'][$dimension])->sum(fn($bucket)=>collect($bucket['summary'])->firstWhere('currency','QAR')[$key] ?? 0);
            expect(round($sum, 2))->toEqual($amount, "$dimension / $key");
        }
    }
    return $ledger;
}

it('keeps real checkout, Stripe allocation, receipts and analytics consistent', function ($plan, $surface, $level, $method, $operator) {
    if ($plan === 'premium') {
        $this->business->update(['plan'=>'premium']);
        BusinessSubscription::create(['business_id'=>$this->business->id,'plan'=>'premium','status'=>'active','billing'=>'yearly','amount'=>588,'currency'=>'USD','current_period_end'=>now()->addYear()]);
    }
    if ($operator === 'bookboll') $this->venue->forceFill(['operator_type'=>'bookboll','business_id'=>null,'owner_user_id'=>null])->save();
    if ($level !== 'global') MarketSetting::updateOrCreate(['scope'=>'country','scope_id'=>$this->country->id],['values'=>['facility'=>18.5,'site'=>8.25]]);
    if (in_array($level, ['city','zero'])) MarketSetting::updateOrCreate(['scope'=>'city','scope_id'=>$this->city->id],['values'=>$level==='zero'?['facility'=>0,'site'=>0]:['facility'=>12.75,'site'=>6.5]]);
    app(MarketSettings::class)->clear();
    $rate = ['global'=>['marketplace'=>10,'site'=>10],'country'=>['marketplace'=>18.5,'site'=>8.25],'city'=>['marketplace'=>12.75,'site'=>6.5],'zero'=>['marketplace'=>0,'site'=>0]][in_array($level,['business','venue','venue-zero','listing','fixed','listing-zero'])?'country':$level][$surface];
    if (in_array($level, ['business','venue','venue-zero','listing','fixed','listing-zero'])) {
        $this->business->forceFill(['marketplace_commission_rate'=>23,'website_commission_rate'=>9.5])->save();
        $rate=$operator==='provider'?($surface==='site'?9.5:23):($surface==='site'?8.25:18.5);
        if (in_array($level,['venue','venue-zero','listing','fixed','listing-zero'])) {
            $this->venue->forceFill(['marketplace_commission_rate'=>$level==='venue-zero'?0:16.5,'website_commission_rate'=>$level==='venue-zero'?0:6.25])->save();
            $rate=$level==='venue-zero'?0:($surface==='site'?6.25:16.5);
        }
        if (in_array($level,['listing','fixed','listing-zero'])) {
            $this->listing->forceFill(['commission_rate'=>$level==='listing-zero'?0:19.25,'website_commission_rate'=>$level==='listing-zero'?0:7.5])->save();
            $rate=$level==='listing-zero'?0:($surface==='site'?7.5:19.25);
        }
        if ($level==='fixed') $this->listing->update(['payment_options'=>array_replace_recursive($this->listing->payment_options,['deposit'=>['amount'=>25],'deposit_amount'=>99,'site_deposit_amount'=>40])]);
    }
    $fixed=$level==='fixed' && $method==='deposit_remaining_on_arrival';
    $catalog=(new ReflectionMethod(\App\Services\MarketplaceCatalogService::class,'paymentOptions'))->invoke(app(\App\Services\MarketplaceCatalogService::class), $this->listing->fresh());
    expect((float)$catalog[$surface==='site'?'site_deposit_percentage':'deposit_percentage'])->toBe($level==='fixed'?0.0:(float)$rate);
    if ($level==='fixed') expect((float)$catalog['deposit_amount'])->toBe(25.0)->and((float)$catalog['site_deposit_amount'])->toBe(40.0);
    $fee = $rate * 2;
    $onlineDeposit = $fixed ? ($surface==='site'?80:50) : $fee; // One fixed amount per slot, selected by channel.
    $share = 200 - $fee;
    $deposit = $method === 'deposit_remaining_on_arrival';
    if (!$deposit && $operator === 'provider') BusinessPaymentConnection::create([
        'business_id'=>$this->business->id,'stripe_account_id'=>'acct_fee_flow','connected_by'=>$this->owner->id,
        'livemode'=>false,'status'=>'active','charges_enabled'=>true,'payouts_enabled'=>true,'transfers_enabled'=>true,
    ]);

    $this->actingAs($this->customer);
    $response = $this->postJson('/api/customer/payments/create-checkout-session', [
        'venue_id'=>$this->venue->id,'listing_id'=>$this->listing->id,'surface'=>$surface,'payment_method'=>$method,'add_ons'=>[],
        'slots'=>[
            ['date'=>$this->date,'start_time'=>'20:00','end_time'=>'21:00','quantity'=>1],
            ['date'=>$this->date,'start_time'=>'21:00','end_time'=>'22:00','quantity'=>1],
        ],
        // Client-provided fees, geography and plan cannot override server policy.
        'commission_rate'=>99,'platform_fee'=>1,'country_id'=>99999,'plan'=>'free',
    ])->assertOk()->assertJsonPath('success', true);
    $bookings = Booking::orderBy('id')->get();
    expect($bookings)->toHaveCount(2);
    foreach ($bookings as $b) {
        expect((float)$b->total_price)->toBe(100.0)
            ->and((float)$b->commission_effective_pct)->toBe((float)$rate)
            ->and((int)$b->commission_fee_minor)->toBe((int)round($fee * 50))
            ->and((int)$b->merchant_share_minor)->toBe(10000 - (int)round($fee * 50))
            ->and($b->commission_fee_type)->toBe('percentage')
            ->and($b->financial_context['channel'])->toBe($surface)
            ->and($b->financial_context['operator'])->toBe($operator);
    }
    expect((float)Payment::sum('amount'))->toBe(200.0);
    if (!$deposit) foreach ($bookings as $b) {
        $allocations = $b->payments()->where('type','full')->firstOrFail()->ownedAllocations;
        expect($allocations->where('bucket','platform')->sum('amount_minor'))->toBe((int)round($fee*50))
            ->and($allocations->where('bucket','venue')->sum('amount_minor'))->toBe(10000-(int)round($fee*50));
    }
    feeFlowReport($this->platform, [
        'total_sales'=>200,'platform_fees'=>0,'bookboll_received'=>0,
        'provider_pending'=>$operator==='provider'?$share:0,
        'owned_pending'=>$operator==='bookboll'?200:0,
    ], $deposit?3:1);

    // Changing settings and plan between checkout and settlement must not
    // rewrite the amount already quoted, or any later analytics read.
    MarketSetting::updateOrCreate(['scope'=>'city','scope_id'=>$this->city->id],['values'=>['facility'=>44,'site'=>33]]);
    app(MarketSettings::class)->clear();
    $this->business->update(['plan'=>$plan==='free'?'premium':'free']);
    $this->business->subscriptions()->update(['status'=>'canceled']);
    $this->business->forceFill(['marketplace_commission_rate'=>41,'website_commission_rate'=>32])->save();
    $this->venue->forceFill(['marketplace_commission_rate'=>43,'website_commission_rate'=>34])->save();
    $this->listing->forceFill(['commission_rate'=>43,'website_commission_rate'=>34])->save();
    if ($level==='fixed') $this->listing->update(['payment_options'=>array_replace_recursive($this->listing->payment_options,['deposit'=>['amount'=>88],'site_deposit_amount'=>77])]);
    if ($deposit && $rate == 0) {
        expect($this->stripeTransport->calls)->toBe([]);
        $response->assertJsonPath('data.remaining_on_arrival', true);
    } else {
        $checkout = $this->stripeTransport->checkout;
        expect(array_sum(array_map(fn($line)=>$line['price_data']['unit_amount']*($line['quantity']??1),$checkout['line_items'])))->toBe((int)round(($deposit?$onlineDeposit:200)*100));
        $conversion = $response->json('data.checkout_conversion');
        expect($conversion['value'])->toEqual($deposit?$onlineDeposit:200)
            ->and($conversion['currency'])->toBe('QAR')
            ->and($conversion['surface'])->toBe($surface)
            ->and($conversion['num_items'])->toBe(2)
            ->and($conversion['content_ids'])->toBe([(string)$this->listing->id]);
        if (!$deposit && $operator === 'provider') {
            expect($checkout)->not->toHaveKey('payment_intent_data');
        } else expect($checkout)->not->toHaveKey('payment_intent_data');
        $result = app(StripeService::class)->fulfillPaidCheckoutSession('cs_test_fee_flow', $this->stripeTransport->paidSession());
        expect($result['processed'])->toBeTrue($result['error'] ?? '')
            ->and($result['unsettled'])->toBe([]);
        $again = app(StripeService::class)->fulfillPaidCheckoutSession('cs_test_fee_flow', $this->stripeTransport->paidSession());
        expect($again['already_processed'])->toBeTrue();
        expect(StripeSession::sole()->processed)->toBeTrue();
        // The return endpoint exposes one verified conversion for the entire charge.
        $return = $this->actingAs($this->customer)->getJson('/api/customer/payments/checkout-session/cs_test_fee_flow')->assertOk()->json('data');
        expect($return['conversion']['value'])->toEqual($deposit?$onlineDeposit:200)
            ->and($return['conversion']['currency'])->toBe('QAR')
            ->and($return['conversion']['num_items'])->toBe(2)
            ->and($return['conversion']['event_id'])->toBe('bb_purchase_'.hash('sha256','pi_fee_flow'));
        $this->getJson('/api/customer/payments/checkout-session/cs_test_fee_flow')->assertJsonPath('data.conversion', $return['conversion']);
        $redirect = $this->get('/payment/success/cs_test_fee_flow')->assertRedirect()->headers->get('Location');
        parse_str(parse_url($redirect, PHP_URL_QUERY), $returnQuery);
        expect($returnQuery['checkout_session'])->toBe('cs_test_fee_flow')
            ->and($returnQuery['booking_ids'])->toBe($bookings->pluck('id')->implode(','));
        if ($surface === 'site' && $operator === 'provider') expect($returnQuery['b'])->toBe('qa-fee-flow');
        $other = User::factory()->create(['status'=>'active']);
        $other->assignRole('customer');
        $this->actingAs($other)->getJson('/api/customer/payments/checkout-session/cs_test_fee_flow')->assertNotFound();
        $this->actingAs($this->customer);
        foreach (Payment::where('status','paid')->get() as $p) expect($p->charge_id)->toBe('ch_fee_flow');
    }
    expect(ProviderWallet::count())->toBe(0); // New bookings never credit the legacy wallet.
    if (!$deposit && $operator === 'provider') {
        // Settlement-currency wallets wait for the asynchronous Stripe balance
        // transaction. This matrix isolates commission overrides (zero processor
        // cost); cross-currency actual costs have their own settlement suite.
        expect(\App\Models\BusinessWallet::where('business_id',$this->business->id)->count())->toBe(0);
        app(\App\Services\StripeProcessingFees::class)->record(['id'=>'ch_fee_flow','currency'=>'qar','amount'=>20000,'paid'=>true,'captured'=>true,
            'balance_transaction'=>['id'=>'txn_fee_flow','currency'=>'qar','amount'=>20000,'fee'=>0,'net'=>20000,'exchange_rate'=>null,'fee_details'=>[]]]);
        $w=\App\Models\BusinessWallet::where('business_id',$this->business->id)->sole();
        expect(app(\App\Services\BusinessWalletLedger::class)->balances($w)['on_hold_minor'])->toBe((int)round($share*100));
    }
    foreach ($bookings as $b) {
        expect($b->fresh()->status)->toBe('confirmed')
            ->and($b->fresh()->payment_status)->toBe($deposit?'deposit_paid':'fully_paid')
            ->and($b->fresh()->due_amount)->toEqual($deposit?(200-$onlineDeposit)/2:0);
    }

    $owned = $operator === 'bookboll';
    $expected = [
        'total_sales'=>200,'platform_fees'=>$fee,'bookboll_received'=>$owned?($deposit?$onlineDeposit:200):$fee,
        'provider_total_sales'=>$owned?0:200,'provider_received'=>$owned?0:($deposit?$onlineDeposit-$fee:$share),
        'provider_pending'=>!$owned&&$deposit?200-$onlineDeposit:0,
        'owned_venue_received'=>$owned?($deposit?$onlineDeposit-$fee:$share):0,
        'owned_pending'=>$owned&&$deposit?200-$onlineDeposit:0,
        'owned_venue_pending'=>$owned&&$deposit?200-$onlineDeposit:0,
        'owned_platform_fees'=>$owned?$fee:0,
        'external_booking_fees'=>$owned?0:$fee,
        'marketplace_fees'=>$surface==='marketplace'?$fee:0,
        'site_fees'=>$surface==='site'?$fee:0,
    ];
    // Online checkout stays shared; each booking's on-arrival record is separate.
    $entries = $deposit ? 3 : 1;
    $report = feeFlowReport($this->platform, $expected, $entries);
    expect($report['review_count'])->toBe(0)->and($report['fee_split_count'])->toBe(0);
    if (!$owned) feeFlowReport($this->owner, $expected, $entries);
    else $this->actingAs($this->owner)->getJson('/api/admin/payments/analytics')->assertOk()->assertJsonPath('data.summary', []);

    if ($deposit) {
        $this->actingAs($owned ? $this->platform : $this->owner);
        $balances = Payment::where('type','remaining')->orderBy('id')->get();
        foreach ($balances as $balance) {
            if ($balance->fresh()->status === 'paid') continue;
            $base = '/api/admin/payments/'.$balance->id;
            $review = $this->getJson($base.'/collection-preview')->assertOk()->json('data');
            $this->postJson($base.'/collect-checkout',['fingerprint'=>$review['fingerprint'],'method'=>'cash'])->assertOk();
        }
        $expected['bookboll_received'] = $owned ? 200 : $fee;
        $expected['provider_received'] = $owned ? 0 : $share;
        $expected['provider_pending'] = 0;
        $expected['owned_venue_received'] = $owned ? $share : 0;
        $expected['owned_pending'] = $expected['owned_venue_pending'] = 0;
        feeFlowReport($this->platform, $expected, $entries);
        if (!$owned) feeFlowReport($this->owner, $expected, $entries);
        expect((float)Payment::where('status','paid')->sum('amount'))->toBe(200.0);
    }
})->with(['free','premium'])->with(['marketplace','site'])->with(['global','country','city','zero','business','venue','venue-zero','listing','fixed','listing-zero'])
  ->with(['deposit_remaining_on_arrival','online_payment'])->with(['provider','bookboll']);

it('keeps sequential different-listing checkouts distinct even when payment returns arrive out of order', function ($plan, $surface, $method) {
    config(['payments.minimum_charge.PKR'=>200]);
    if ($plan === 'premium') {
        $this->business->update(['plan'=>'premium']);
        BusinessSubscription::create(['business_id'=>$this->business->id,'plan'=>'premium','status'=>'active','billing'=>'yearly','amount'=>588,'currency'=>'USD','current_period_end'=>now()->addYear()]);
    }
    BusinessPaymentConnection::create(['business_id'=>$this->business->id,'stripe_account_id'=>'acct_fee_flow',
        'connected_by'=>$this->owner->id,'livemode'=>false,'status'=>'active','charges_enabled'=>true,'payouts_enabled'=>true,'transfers_enabled'=>true]);
    MarketSetting::updateOrCreate(['scope'=>'country','scope_id'=>$this->country->id],['values'=>['facility'=>18.5,'site'=>8.25]]);
    MarketSetting::updateOrCreate(['scope'=>'city','scope_id'=>$this->city->id],['values'=>['facility'=>12.5,'site'=>6.5]]);
    app(MarketSettings::class)->clear();
    $deposit = $method === 'deposit_remaining_on_arrival';
    // Representative Railway listing configurations, copied into disposable fixtures.
    // Prices must come from the selected slot, not the cheaper listing-card price.
    $cases = [
        ['name'=>'Badminton', 'base'=>45, 'minutes'=>60, 'prices'=>[50,60], 'rate'=>20],
        ['name'=>'Indoor padel', 'base'=>100, 'minutes'=>120, 'prices'=>[125], 'rate'=>20],
        ['name'=>'Cricket nets', 'base'=>75, 'minutes'=>120, 'prices'=>[100], 'rate'=>null, 'city'=>false],
        ['name'=>'Shared safari', 'base'=>99, 'minutes'=>180, 'prices'=>[99], 'quantity'=>3, 'rate'=>15],
        ['name'=>'Lahore court', 'base'=>100, 'minutes'=>60, 'prices'=>[2299,2299], 'currency'=>'PKR', 'rate'=>15],
        ['name'=>'Low deposit Lahore court', 'base'=>100, 'minutes'=>60, 'prices'=>[555], 'currency'=>'PKR', 'rate'=>15],
        ['name'=>'Fixed deposit court', 'base'=>250, 'minutes'=>60, 'prices'=>[250], 'fixed'=>25, 'rate'=>15],
        ['name'=>'Court with equipment', 'base'=>125, 'minutes'=>60, 'prices'=>[125], 'addon'=>9.5, 'rate'=>15],
        ['name'=>'Provider promo court', 'base'=>125, 'minutes'=>60, 'prices'=>[125], 'promo'=>'provider', 'rate'=>15],
        ['name'=>'Bookboll promo court', 'base'=>125, 'minutes'=>60, 'prices'=>[125], 'promo'=>'bookboll', 'rate'=>15],
    ];
    $runs = [];
    $firstPayload = null;
    $this->listing->resources()->first()->update(['name'=>'Fee flow initial court']);
    $this->actingAs($this->customer);
    foreach ($cases as $case) {
        ['venue'=>$venue,'resource'=>$resource,'listings'=>$listings,'date'=>$date] = courtPool(12, ['court'=>['max'=>8]]);
        $resource->update(['name'=>'Fee flow court '.$venue->id]);
        $currency = $case['currency'] ?? 'QAR';
        $hasCity = $case['city'] ?? true;
        $venue->forceFill(['owner_user_id'=>$this->owner->id,'business_id'=>$this->business->id,'operator_type'=>'provider',
            'country_id'=>$this->country->id,'city_id'=>$hasCity?$this->city->id:null,'currency_override'=>$currency,'min_advance_booking'=>0])->save();
        $listing = $listings['court'];
        $listing->update(['name'=>$case['name'],'base_price'=>$case['base'],'slot_duration'=>$case['minutes'],
            'listing_type'=>isset($case['quantity'])?'per_person':'court','commission_rate'=>$case['rate'],
            'min_advance_minutes'=>0,'show_on_customer'=>true,'show_on_admin'=>true,
            'payment_options'=>['deposit_enabled'=>true,'deposit'=>['enabled'=>true,'amount'=>$case['fixed']??0],
                'online_payment_enabled'=>true,'site_deposit_enabled'=>true,'site_online_enabled'=>true]]);
        $payload = ['venue_id'=>$venue->id,'listing_id'=>$listing->id,'surface'=>$surface,'payment_method'=>$method,'slots'=>[],'add_ons'=>[]];
        $time = \Carbon\Carbon::parse($date.' 20:00');
        foreach ($case['prices'] as $price) {
            $start = $time->format('H:i');
            $end = $time->addMinutes($case['minutes'])->format('H:i');
            $listing->pricingGroups()->create(['name'=>'QA selected-slot price','days'=>[strtolower(\Carbon\Carbon::parse($date)->format('l'))],
                'start_time'=>$start,'end_time'=>$end,'price_per_hour'=>$price,'currency'=>$currency]);
            $payload['slots'][] = ['date'=>$date,'start_time'=>$start,'end_time'=>$end,'quantity'=>$case['quantity']??1];
        }
        if (isset($case['addon'])) {
            $addon = \App\Models\AddOn::create(['name'=>'QA equipment','price'=>$case['addon'],'status'=>'active','currency'=>$currency]);
            $listing->addOns()->attach($addon->id);
            $payload['add_ons'] = [$addon->id];
        }
        if (isset($case['promo'])) {
            $promo = \App\Models\Promocode::create(['description'=>'QA conversion discount','code'=>'QACONV'.$listing->id,
                'status'=>'active','discount_type'=>'percentage','discount_value'=>10,'recipient'=>$case['promo'],
                'owner_user_id'=>$case['promo']==='provider'?$this->owner->id:null,'payment_methods'=>'all']);
            $payload['promocode'] = $promo->code;
        }
        $gross = array_sum($case['prices']) * ($case['quantity']??1) + ($case['addon']??0);
        $rate = $surface === 'site' ? ($hasCity?6.5:8.25) : ($case['rate']??18.5);
        // Each booking's receipt is rounded first, then the checkout sums them.
        $fee = 0;
        foreach ($case['prices'] as $index=>$price) {
            $slotGross = $price * ($case['quantity']??1) + ($index===0?($case['addon']??0):0);
            $fee += round($slotGross*$rate/100,2);
        }
        $fee = round($fee,2);
        $discount = isset($case['promo']) ? round($gross*0.1,2) : 0;
        if (($case['promo']??'') === 'bookboll') $discount = min($discount,$fee);
        $total = round($gross-$discount,2);
        $fee = ($case['promo']??'') === 'bookboll' ? round($fee-$discount,2)
            : (isset($case['promo']) ? round($total*$rate/100,2) : $fee);
        $amount = $deposit ? $fee : $total;
        if ($deposit && $surface === 'marketplace' && isset($case['fixed'])) $amount = min($total, max($case['fixed'], $fee));
        $before = count($this->stripeTransport->sessions);
        $response = $this->postJson('/api/customer/payments/create-checkout-session',$payload);
        if ($currency === 'PKR' && $amount < 200) {
            $response->assertUnprocessable()->assertJsonPath('success',false);
            expect($response->json('data.checkout_conversion'))->toBeNull()
                ->and(count($this->stripeTransport->sessions))->toBe($before);
            continue;
        }
        $result = $response->assertOk()->assertJsonPath('success',true)->json('data');
        if ($amount == 0) {
            expect($result['free_booking'])->toBeTrue()->and($result['checkout_conversion']??null)->toBeNull()
                ->and(count($this->stripeTransport->sessions))->toBe($before);
            continue;
        }
        expect($result['checkout_conversion']['value'])->toEqual($amount)
            ->and($result['checkout_conversion']['currency'])->toBe($currency)
            ->and($result['checkout_conversion']['content_ids'])->toBe([(string)$listing->id])
            ->and($result['checkout_conversion']['num_items'])->toBe(count($case['prices']));
        $runs[] = ['id'=>$result['session_id'],'conversion'=>$result['checkout_conversion']];
        $firstPayload ??= $payload;
    }
    // Buying the SAME listing again is a new payment, not a duplicate event.
    $repeat = $this->postJson('/api/customer/payments/create-checkout-session',$firstPayload)->assertOk()->json('data');
    expect($repeat['checkout_conversion']['event_id'])->not->toBe($runs[0]['conversion']['event_id']);
    $runs[] = ['id'=>$repeat['session_id'],'conversion'=>$repeat['checkout_conversion']];
    $expired = $this->postJson('/api/customer/payments/create-checkout-session',$firstPayload)->assertOk()->json('data.session_id');
    $this->stripeTransport->unpaid[] = $expired;
    $this->getJson('/api/customer/payments/checkout-session/'.$expired)->assertOk()->assertJsonPath('data.conversion',null);

    $events = [];
    foreach (array_reverse($runs) as $run) {
        $data = $this->getJson('/api/customer/payments/checkout-session/'.$run['id'])->assertOk()->json('data');
        $event = $data['conversion'];
        expect($event)->not->toBeNull();
        foreach (['value','currency','content_ids','num_items','surface','business_id'] as $field) expect($event[$field])->toBe($run['conversion'][$field]);
        expect($event['content_ids'])->toBe(Booking::whereIn('id',$data['booking_ids'])->pluck('listing_id')->unique()->map(fn($id)=>(string)$id)->values()->all());
        expect((float)Payment::whereIn('booking_id',$data['booking_ids'])->where('status','paid')->where('method','online')->sum('amount'))->toEqual($event['value']);
        $this->getJson('/api/customer/payments/checkout-session/'.$run['id'])->assertOk()->assertJsonPath('data.conversion',$event);
        $events[] = $event['event_id'];
    }
    expect(array_unique($events))->toHaveCount(count($runs));
    // A rejected booking cannot accidentally reuse the previous successful payload.
    $firstPayload['slots'][0]['quantity'] = 999;
    $count = count($this->stripeTransport->sessions);
    $failed = $this->postJson('/api/customer/payments/create-checkout-session',$firstPayload);
    expect($failed->json('success'))->toBeFalse()->and($failed->json('data.checkout_conversion'))->toBeNull()
        ->and(count($this->stripeTransport->sessions))->toBe($count);
})->with(['free','premium'])->with(['marketplace','site'])->with(['deposit_remaining_on_arrival','online_payment']);

it('conserves a shared booking deposit in AUD and collects its arrival balance exactly once', function ($online, $depositGatewayFee) {
    config(['business_wallet.enabled'=>true, 'business_wallet.settlement_currency'=>true, 'business_wallet.processing_fees'=>true]);
    $this->listing->update(['commission_rate'=>7, 'payment_options' => array_merge($this->listing->payment_options, ['online_deposit_pct'=>20])]);
    $this->actingAs($this->customer)->postJson('/api/customer/payments/create-checkout-session', [
        'venue_id'=>$this->venue->id,'listing_id'=>$this->listing->id,'surface'=>'marketplace','payment_method'=>'deposit_remaining_on_arrival',
        'add_ons'=>[], 'slots'=>[['date'=>$this->date,'start_time'=>'20:00','end_time'=>'21:00','quantity'=>1]]
    ])->assertOk()->assertJsonPath('success',true);
    $booking = Booking::sole();
    $deposit = $booking->payments()->where('type','deposit')->sole();
    $arrival = $booking->payments()->where('type','remaining')->sole();
    expect((float)$arrival->amount)->toBe(80.0)->and((float)$deposit->amount)->toBe(20.0)
        ->and($this->stripeTransport->checkout['line_items'][0]['price_data']['unit_amount'])->toBe(2000);
    $this->listing->update(['commission_rate'=>33]);
    $fulfil = function ($id) {
        $result = app(StripeService::class)->fulfillPaidCheckoutSession($id, $this->stripeTransport->paidSession($id));
        expect($result['processed'])->toBeTrue($result['error'] ?? '');
    };
    $record = function ($receipt, $gross, $fee) {
        $charge = ['id'=>$receipt->charge_id,'currency'=>'qar','amount'=>(int) round($receipt->amount*100),'paid'=>true,'captured'=>true,
            'balance_transaction'=>['id'=>'txn_'.$receipt->id,'currency'=>'aud','amount'=>$gross,'fee'=>$fee,'net'=>$gross-$fee,'exchange_rate'=>0.4,'fee_details'=>[]]];
        app(\App\Services\StripeProcessingFees::class)->record($charge);
        app(\App\Services\StripeProcessingFees::class)->record($charge);
    };
    $fulfil('cs_test_fee_flow');
    $record($deposit->fresh(), 800, $depositGatewayFee);
    $wallet = \App\Models\BusinessWallet::where('currency','AUD')->sole();
    expect((int)$wallet->entries()->sum('amount_minor'))->toBe(520)
        ->and((int)$deposit->ownedAllocations()->where('bucket','platform')->value('amount_minor'))->toBe(700)
        ->and(app(\App\Services\BookbollEarnings::class)->row($deposit->fresh())['amount_minor'])->toBe(280 - $depositGatewayFee)
        ->and(app(\App\Services\BusinessWalletLedger::class)->balances($wallet)['on_hold_minor'])->toBe(520);
    $this->actingAs($this->owner);
    if ($online) {
        $link = $this->postJson('/api/admin/bookings/dashboard-payment-link', ['booking_id'=>$booking->id,'payment_id'=>$arrival->id,'amount'=>80])
            ->assertOk()->assertJsonPath('success',true)->json('data.link');
        $token=substr($link,strpos($link,'#token=')+7);
        $this->postJson('/api/customer/booking-payment-links/checkout',['token'=>$token])->assertOk();
        $link=array_key_last($this->stripeTransport->sessions);
        $fulfil($link);
        $fulfil($link);
        $arrival = Payment::findOrFail(\App\Models\BookingOnlineCollection::where('booking_id',$booking->id)->value('payment_id'));
        $record($arrival->fresh(), 3200, 110);
        expect((int)$wallet->entries()->sum('amount_minor'))->toBe(3450)
            ->and(app(\App\Services\BookbollEarnings::class)->row($arrival->fresh())['amount_minor'])->toBe(160);
    } else {
        $this->putJson('/api/admin/bookings/'.$booking->id.'/payments/'.$arrival->id.'/collect', ['method'=>'cash','amount'=>80])->assertOk()->assertJsonPath('success',true);
        expect((int)$wallet->entries()->sum('amount_minor'))->toBe(520);
    }
    expect($arrival->fresh()->status)->toBe('paid')->and($booking->fresh()->full_payment_received)->toBeTruthy()
        ->and(\App\Models\BusinessWalletDebt::where('booking_id',$booking->id)->count())->toBe(0);
    $summary = collect($this->actingAs($this->platform)->getJson('/api/admin/payments/analytics')->assertOk()->json('data.summary'))->firstWhere('currency','QAR');
    expect($summary['collected_sales'])->toEqual(100)->and($summary['platform_fees'])->toEqual($online ? 11 : 7);
    if ($depositGatewayFee > 280) {
        $deposit->refresh();
        $refund = \App\Models\PaymentRefund::create(['source_payment_id'=>$deposit->id, 'requested_by'=>$this->owner->id,
            'charge_id'=>$deposit->charge_id, 'idempotency_key'=>'qa-deposit-reversal', 'amount_minor'=>2000, 'currency'=>'QAR',
            'status'=>'succeeded','requested_for'=>'provider','policy_version'=>2,'reason'=>'requested_by_customer','payment_ids'=>[$deposit->id],'before'=>[]]);
        $deposit->forceFill(['payment_refund_id'=>$refund->id, 'status'=>'refunded'])->saveQuietly();
        $ledger = app(\App\Services\BusinessWalletLedger::class);
        $ledger->refund($refund, 'succeeded');
        $ledger->refund($refund, 'succeeded');
        expect((int)$wallet->entries()->sum('amount_minor'))->toBe(0)
            ->and(app(\App\Services\BookbollEarnings::class)->row($deposit->fresh())['amount_minor'])->toBe(-$depositGatewayFee);
    }
})->with([[false,65],[true,65],[false,325]]);


it('settles flexible arrival collections without duplicate money or premature booking changes', function ($amount, $owned) {
    config(['business_wallet.enabled'=>true,'business_wallet.settlement_currency'=>true,'business_wallet.processing_fees'=>true]);
    if ($owned) $this->venue->forceFill(['operator_type'=>'bookboll','business_id'=>null,'owner_user_id'=>null])->save();
    $this->actingAs($this->platform)->postJson('/api/admin/bookings/dashboard',[
        'listing_id'=>$this->listing->id,'location_id'=>$this->venue->id,'customer_id'=>$this->customer->id,
        'booking_date'=>$this->date,'start_time'=>'20:00','end_time'=>'21:00','payment_method'=>'cash','total'=>100,
    ])->assertCreated()->assertJsonPath('success',true);
    $booking = Booking::sole(); $due = $booking->payments()->whereIn('type',['full','remaining'])->sole();
    expect($booking->status)->toBe('confirmed')->and($due->status)->toBe('pending');
    $actor = $owned ? $this->platform : $this->owner;
    $this->actingAs($actor);
    $payload = ['booking_id'=>$booking->id,'payment_id'=>$due->id,'amount'=>$amount,'expected_fee_rate'=>5];
    $offered=$this->postJson('/api/admin/bookings/dashboard-payment-link',$payload)->assertOk()->assertJsonPath('success',true)->json('data');
    $this->postJson('/api/admin/bookings/dashboard-payment-link',$payload)->assertOk()->assertJsonPath('data.link',$offered['link']);
    expect(count($this->stripeTransport->sessions))->toBe(0);
    $token=substr($offered['link'],strpos($offered['link'],'#token=')+7);
    $this->postJson('/api/customer/booking-payment-links/checkout',['token'=>$token])->assertOk();
    $link=array_key_last($this->stripeTransport->sessions);
    expect(count($this->stripeTransport->sessions))->toBe(1)->and((float)$due->fresh()->amount)->toBe(100.0)->and((float)$booking->fresh()->total_price)->toBe(100.0);
    $this->putJson('/api/admin/bookings/'.$booking->id.'/payments/'.$due->id.'/collect',['method'=>'cash'])->assertJsonPath('success',false);
    $this->postJson('/api/admin/bookings/dashboard-cancel',['booking_id'=>$booking->id])->assertJsonPath('success',false);
    expect($booking->fresh()->status)->toBe('confirmed');
    $this->listing->forceFill(['collection_commission_rate'=>19])->save();
    $this->stripeTransport->unpaid[]=$link;
    $unpaid=app(StripeService::class)->fulfillPaidCheckoutSession($link,$this->stripeTransport->paidSession($link));
    expect($unpaid['processed'])->toBeFalse()->and((float)$due->fresh()->amount)->toBe(100.0);
    $this->stripeTransport->unpaid=[];
    $result=app(StripeService::class)->fulfillPaidCheckoutSession($link,$this->stripeTransport->paidSession($link));
    expect($result['processed'])->toBeTrue($result['error']??'');
    $again=app(StripeService::class)->fulfillPaidCheckoutSession($link,$this->stripeTransport->paidSession($link));
    expect($again['already_processed'])->toBeTrue();
    $this->get('/payment/success/'.$link)->assertOk()->assertSee('Remaining on arrival:')->assertSee('QAR '.number_format($amount,2));
    $receipt=$booking->payments()->where('method','online')->sole();
    expect((float)$receipt->amount)->toBe((float)$amount)->and((float)$receipt->financial_context['fee_rate'])->toBe(5.0)
        ->and((float)$due->fresh()->amount)->toBe((float)max(0,100-$amount))->and((float)$booking->fresh()->total_price)->toBe((float)max(100,$amount));
    $charge=['id'=>$receipt->charge_id,'currency'=>'qar','amount'=>$amount*100,'paid'=>true,'captured'=>true,
        'balance_transaction'=>['id'=>'txn_collection','currency'=>'aud','amount'=>$amount*40,'fee'=>100,'net'=>$amount*40-100,'exchange_rate'=>0.4,'fee_details'=>[]]];
    app(\App\Services\StripeProcessingFees::class)->record($charge);
    app(\App\Services\StripeProcessingFees::class)->record($charge);
    if (!$owned) {
        $wallet=\App\Models\BusinessWallet::where('currency','AUD')->sole();
        expect((int)$wallet->entries()->where('payment_id',$receipt->id)->sum('amount_minor'))->toBe($amount*38-100);
    }
    $summary=collect($this->actingAs($this->platform)->getJson('/api/admin/payments/analytics')->assertOk()->json('data.summary'))->firstWhere('currency','QAR');
    expect($summary['collected_sales'])->toEqual($amount)->and($summary['platform_fees'])->toEqual($amount*.05);
    $rows=$this->getJson('/api/admin/payments/dashboard?report_version=2&fee_kind=online_collection_fee')->assertOk()->json('data');
    expect($rows['payments']['total'])->toBeGreaterThan(0);
    if ($amount < 100) {
        $this->actingAs($actor)->putJson('/api/admin/bookings/'.$booking->id.'/payments/'.$due->id.'/collect',['method'=>'cash','amount'=>100-$amount])->assertOk()->assertJsonPath('success',true);
    }
    expect($booking->fresh()->full_payment_received)->toBeTruthy();
})->with([40,200])->with([false,true]);


it('resolves arrival collection country and city defaults independently from booking commission', function () {
    $resolve=fn()=>\App\Support\CommissionPolicy::resolve($this->listing->fresh(),'collection');
    expect($resolve())->toBe(['rate'=>5.0,'source'=>'global']);
    MarketSetting::updateOrCreate(['scope'=>'country','scope_id'=>$this->country->id],['values'=>['booking_collection'=>8]]);
    app(MarketSettings::class)->clear();
    expect($resolve())->toBe(['rate'=>8.0,'source'=>'country']);
    MarketSetting::updateOrCreate(['scope'=>'city','scope_id'=>$this->city->id],['values'=>['booking_collection'=>0]]);
    app(MarketSettings::class)->clear();
    expect($resolve())->toBe(['rate'=>0.0,'source'=>'city'])->and(\App\Support\CommissionPolicy::resolve($this->listing->fresh(),'marketplace')['rate'])->toBe(10.0);
});


it('closes an expired collection before allowing offline collection', function () {
    config(['business_wallet.enabled'=>true,'business_wallet.settlement_currency'=>true]);
    $this->actingAs($this->platform)->postJson('/api/admin/bookings/dashboard',[
        'listing_id'=>$this->listing->id,'location_id'=>$this->venue->id,'customer_id'=>$this->customer->id,
        'booking_date'=>$this->date,'start_time'=>'20:00','end_time'=>'21:00','payment_method'=>'cash','total'=>100,
    ])->assertCreated();
    $booking=Booking::sole(); $due=$booking->payments()->whereIn('type',['full','remaining'])->sole();
    $this->actingAs($this->owner);
    $url=$this->postJson('/api/admin/bookings/dashboard-payment-link',['booking_id'=>$booking->id,'payment_id'=>$due->id,'amount'=>40])->assertOk()->json('data.link');
    $token=substr($url,strpos($url,'#token=')+7);
    $this->postJson('/api/customer/booking-payment-links/checkout',['token'=>$token])->assertOk();
    $link=array_key_last($this->stripeTransport->sessions);
    $this->deleteJson('/api/admin/bookings/'.$booking->id.'/online-collection')->assertStatus(409);
    $this->stripeTransport->unpaid[]=$link;
    $this->deleteJson('/api/admin/bookings/'.$booking->id.'/online-collection')->assertOk();
    expect($booking->payments()->where('status','paid')->count())->toBe(0)->and((float)$due->fresh()->amount)->toBe(100.0);
    $this->putJson('/api/admin/bookings/'.$booking->id.'/payments/'.$due->id.'/collect',['method'=>'cash','amount'=>100])->assertOk()->assertJsonPath('success',true);
    expect($booking->fresh()->full_payment_received)->toBeTruthy();
});


it('exposes timed payment status only for selected unpaid bookings and clears it when paid or closed',function(){
    $a=shareableArrival($this);$b=shareableArrival($this,null,'21:00');
    $service=app(\App\Services\BookingPaymentLinks::class);
    $link=$service->issue($this->owner,[$a->id],40,null,null,[],30);
    $service->issue($this->owner,[$b->id]);
    $this->actingAs($this->owner);
    $mapper=new \ReflectionMethod(\App\Services\BookingService::class,'mapDashboardBookings');
    $mapped=collect($mapper->invoke(app(\App\Services\BookingService::class),collect([$a->fresh(),$b->fresh()])))->keyBy('id');
    expect($mapped[$a->id]['payment_deadline'])->toBe($link->cancel_unpaid_at->toIso8601String())
        ->and($mapped[$a->id]['payment_due_online'])->toEqual(40)->and($mapped[$b->id]['payment_deadline'])->toBeNull();
    // A received partial payment satisfies the timed requirement; arrival balance can remain.
    Payment::create(['payment_id'=>'TIMED-STATUS-PAID','booking_id'=>$a->id,'user_id'=>$a->user_id,'type'=>'remaining','method'=>'cash','status'=>'paid','amount'=>40,'currency'=>'QAR','date'=>$this->date]);
    \App\Services\BookingPaymentDeadlines::attachStatus([$a=$a->fresh()]);
    expect($a->getRelation('timedPaymentState'))->toBe([]);
    $c=shareableArrival($this,null,'22:00');
    $closed=$service->issue($this->owner,[$c->id],100,null,null,[],10);
    $service->close($this->owner,$closed->id);
    \App\Services\BookingPaymentDeadlines::attachStatus([$c=$c->fresh()]);
    expect($c->getRelation('timedPaymentState'))->toBe([]);
    $a->update(['status'=>'cancelled']);
    \App\Services\BookingPaymentDeadlines::attachStatus([$a=$a->fresh()]);
    expect($a->getRelation('timedPaymentState'))->toBe([]);
});

it('rejects a below-minimum amount before issuing single or shared links',function(){
    $a=shareableArrival($this);
    $this->actingAs($this->owner);
    $this->postJson('/api/admin/bookings/shared-payment-link',['booking_ids'=>[$a->id],'amount'=>1.99])->assertStatus(422);
    $this->postJson('/api/admin/bookings/dashboard-payment-link',['booking_id'=>$a->id,'amount'=>1.99])->assertStatus(422);
    expect(\App\Models\BookingOnlineCollection::count())->toBe(0)
        ->and(\App\Models\BookingPaymentLink::count())->toBe(0)
        ->and($this->stripeTransport->sessions)->toBeEmpty();
});
