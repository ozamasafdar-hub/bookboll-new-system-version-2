<?php

use App\Http\Controllers\PaymentController;
use App\Models\User;
use App\Services\{CustomerBookingAttempt, StripeService};
use App\Support\BookingPurpose;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;

function orderUnit(int $id, array $changes = []): array
{
    return array_replace([
        'id' => $id, 'booking_id' => "BKN-$id", 'user_id' => 10,
        'checkout_reference' => 'CHK-01KH0000000000000000000001',
        'listing_id' => 30, 'venue_id' => 20, 'players' => 5,
        'date' => '2027-02-02', 'start_time' => '18:00:00', 'end_time' => '19:00:00',
        'record_purpose' => BookingPurpose::SALE, 'status' => 'confirmed',
        'payment_method' => 'cash_on_arrival', 'payment_status' => 'pending',
        'currency' => 'QAR', 'total_price' => 100,
        'financial_context' => json_encode(['operator' => 'provider', 'business_id' => 40,
            'service_terms' => ['timezone' => 'Asia/Qatar']]),
    ], $changes);
}

beforeEach(function () {
    config([
        'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
        'database.connections.sqlite.foreign_key_constraints' => true,
        'cache.default' => 'array', 'activitylog.enabled' => false,
    ]);
    DB::purge('sqlite');
    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('status');
    });
    Schema::create('venues', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('timezone_override')->nullable();
        $table->unsignedBigInteger('business_id');
    });
    Schema::create('listings', function (Blueprint $table) {
        $table->id();
        $table->string('name');
    });
    Schema::create('businesses', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('owner_id');
        $table->string('status');
    });
    Schema::create('bookings', function (Blueprint $table) {
        $table->id();
        foreach (['user_id', 'venue_id', 'listing_id', 'players', 'program_id'] as $field) {
            $table->unsignedBigInteger($field)->nullable();
        }
        foreach (['booking_id', 'checkout_reference', 'date', 'start_time', 'end_time', 'status',
            'record_purpose', 'payment_status', 'payment_method', 'currency', 'financial_context'] as $field) {
            $table->string($field)->nullable();
        }
        $table->decimal('total_price');
    });
    Schema::create('payments', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('booking_id');
        foreach (['method', 'status', 'type', 'currency', 'notes'] as $field) {
            $table->string($field)->nullable();
        }
        $table->decimal('amount');
    });
    (require database_path('migrations/2026_12_22_000002_create_customer_booking_attempts.php'))->up();
    DB::table('users')->insert(['id' => 10, 'status' => 'active']);
    DB::table('venues')->insert(['id' => 20, 'business_id' => 40, 'name' => 'Club']);
    DB::table('listings')->insert(['id' => 30, 'name' => 'Court']);
    DB::table('businesses')->insert([
        ['id' => 40, 'owner_id' => 80, 'status' => 'active'],
        ['id' => 41, 'owner_id' => 81, 'status' => 'active'],
    ]);
    DB::table('bookings')->insert([
        orderUnit(1), orderUnit(2), orderUnit(3, ['date' => '2027-02-03']),
        orderUnit(4, ['user_id' => 11]), orderUnit(5, ['checkout_reference' => null]),
    ]);
    $this->actingAs(User::findOrFail(10))->withoutMiddleware();
});

it('lists only owned reservations and documents and keeps operator accounts isolated', function () {
    Schema::table('venues', function (Blueprint $t) {
        foreach (['address', 'latitude', 'longitude', 'phone'] as $key) $t->string($key)->nullable();
    });
    Schema::create('invoices', function (Blueprint $t) {
        $t->id();
        foreach (['booking_id', 'user_id', 'payment_id'] as $key) $t->integer($key)->nullable();
    });
    Schema::create('customer_documents', function (Blueprint $t) {
        $t->id();
        foreach (['customer_id', 'source_id', 'generation'] as $key) $t->integer($key)->default(1);
        $t->string('kind');
        $t->string('reference');
    });
    DB::table('invoices')->insert(['id'=>20, 'user_id'=>10, 'booking_id'=>1]);
    foreach ([10, 11] as $user) {
        DB::table('customer_documents')->insert(['customer_id'=>$user, 'kind'=>'invoice', 'source_id'=>20, 'reference'=>'INV-'.$user]);
    }
    DB::table('bookings')->insert(orderUnit(6, ['program_id'=>12]));
    $path = '/api/customer/bookings/activity';
    $rows = $this->getJson($path)->assertOk()->assertJsonCount(4, 'data.bookings')->json('data.bookings');
    expect(array_column($rows, 'id'))->toEqualCanonicalizing([1,2,3,5]);
    expect($rows[0]['documents'])->toHaveCount(1)
        ->and($rows[0]['documents'][0]['reference'])->toBe('INV-10')
        ->and($rows[0])->not->toHaveKeys(['financial_context', 'user_id']);
    $this->getJson($path.'?brand_owner=80')->assertOk()->assertJsonPath('data.bookings.0.documents', []);
    $this->getJson($path.'?brand_owner=81')->assertOk()->assertJsonCount(0,'data.bookings');
});

it('reopens two simultaneous units and a second day from any owned anchor with only public receipt fields', function () {
    DB::table('bookings')->where('id', 1)->update([
        'status' => 'pending', 'payment_method' => 'deposit_remaining_on_arrival', 'payment_status' => 'deposit_paid',
    ]);
    foreach (['account_credit' => 1.12, 'online' => 8.88, 'cash' => 90] as $method => $amount) {
        DB::table('payments')->insert([
            'booking_id' => 1, 'status' => $method === 'cash' ? 'pending' : 'paid', 'amount' => $amount,
            'method' => $method, 'currency' => 'QAR', 'type' => 'deposit', 'notes' => 'Staff only',
        ]);
    }
    $path = '/api/customer/bookings/order?booking_id=';
    $order = $this->getJson($path.'3&brand_owner=80')->assertOk()
        ->assertJsonPath('data.booking_ids', [1, 2, 3])->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.bookings.0.listing.name', 'Court')->assertJsonPath('data.bookings.0.venue.name', 'Club')
        ->assertJsonPath('data.bookings.0.timezone', 'Asia/Qatar')->assertJsonPath('data.bookings.0.paid_amount', 10)
        ->assertJsonPath('data.bookings.0.booking_credit', 1.12)->assertJsonPath('data.bookings.0.due_amount', 90)
        ->assertJsonPath('data.bookings.1.due_amount', 100)->assertJsonPath('data.bookings.2.booking_id', 'BKN-3')
        ->assertDontSee('Staff only')->assertDontSee('financial_context')->assertDontSee('user_id')->json('data');
    $this->getJson($path.'1&booking_ids=1,4,5')->assertOk()->assertJsonPath('data', $order);
    $this->getJson($path.'4')->assertNotFound();
    $this->getJson($path.'2&brand_owner=81')->assertNotFound();
    DB::table('venues')->where('id', 20)->update(['business_id' => 41]);
    $this->getJson($path.'1&brand_owner=80')->assertNotFound();
    $this->getJson($path.'1&brand_owner=81')->assertNotFound();
    $this->getJson('/api/customer/bookings/by-ids?booking_ids=1oops,4')->assertUnprocessable();
});

it('keeps legacy and malformed references individual and shows changes after a cancellation', function () {
    $path = '/api/customer/bookings/order?booking_id=';
    foreach ([null, '', 'same-code'] as $reference) {
        DB::table('bookings')->whereIn('id', [1, 5])->update(['checkout_reference' => $reference]);
        $this->getJson($path.'5')->assertOk()->assertJsonPath('data.checkout_reference', null)
            ->assertJsonPath('data.booking_ids', [5]);
    }
    DB::table('bookings')->where('id', 2)->update(['status' => 'cancelled']);
    $this->getJson($path.'3')->assertOk()->assertJsonPath('data.status', 'changed')
        ->assertJsonPath('data.bookings.0.due_amount', 0);
});

it('keeps all one hundred reservations, never a silently truncated group', function () {
    DB::table('bookings')->insert(array_map(fn ($i) => orderUnit($i), range(6, 102)));
    $path = '/api/customer/bookings/order?booking_id=102';
    $this->getJson($path)->assertOk()->assertJsonCount(100, 'data.bookings')
        ->assertJsonPath('data.bookings.99.id', 3);
    DB::table('bookings')->insert(orderUnit(103));
    $this->getJson($path)->assertConflict();
});

it('reserves only once, releases on rollback and never creates another checkout on retry', function (string $channel, ?string $session) {
    $payload = ['request_id' => (string) Str::uuid(), 'slots' => [['date' => '2027-02-02', 'slot_count' => 2]]];
    $attempt = CustomerBookingAttempt::forRequest(10, $payload, $channel);
    DB::beginTransaction();
    expect($attempt->claim())->toBeNull();
    DB::rollBack();
    DB::transaction(function () use ($attempt, $session) {
        expect($attempt->claim())->toBeNull();
        $attempt->record([1, 2, 3], $session);
    });
    $replay = DB::transaction(fn () => $attempt->claim()->getData(true)['data']);
    expect($replay['replayed'])->toBeTrue()->and($replay)->not->toHaveKey('url');
    if ($session) {
        expect($replay['session_id'])->toBe($session);
    } else {
        expect(array_column($replay['bookings'], 'id'))->toBe([1, 2, 3]);
    }
    $payload['slots'][0]['slot_count'] = 1;
    $changed = CustomerBookingAttempt::forRequest(10, $payload, $channel);
    expect(DB::transaction(fn () => $changed->claim()->status()))->toBe(409);
    DB::table('bookings')->where('id', 2)->update(['user_id' => 11]);
    expect(DB::transaction(fn () => $attempt->claim()->status()))->toBe(409);
    DB::table('bookings')->where('id', 1)->delete();
    expect(DB::table('customer_booking_attempts')->count())->toBe(0);
})->with([['direct', null], ['checkout', null], ['checkout', 'cs_test_order']]);

it('recognises a committed request on the actual creation route before repricing or collecting again', function (
    string $route, string $channel, string $method, ?string $session
) {
    Schema::create('resources', function (Blueprint $table) {
        $table->id();
        $table->integer('total_quantity');
    });
    Schema::create('listing_resource', function (Blueprint $table) {
        $table->unsignedBigInteger('listing_id');
        $table->unsignedBigInteger('resource_id');
        $table->integer('quantity');
    });
    auth()->user()->setRelation('roles', collect());
    $payload = [
        'request_id' => (string) Str::uuid(), 'venue_id' => 20, 'listing_id' => 30,
        'payment_method' => $method, 'notes' => null,
        'slots' => [['date' => now()->addDay()->toDateString(), 'start_time' => '18:00', 'end_time' => '19:00', 'slot_count' => 2]],
    ];
    DB::transaction(function () use ($payload, $channel, $session) {
        $attempt = CustomerBookingAttempt::forRequest(10, $payload, $channel);
        $attempt->claim();
        $attempt->record([1, 2, 3], $session);
    });
    $retry = $this->postJson('/api/customer/'.$route, $payload)->assertOk()->assertJsonPath('data.replayed', true);
    if ($session) {
        $retry->assertJsonPath('data.session_id', $session)->assertJsonMissingPath('data.url');
    } else {
        $retry->assertJsonCount(3, 'data.bookings');
    }
    $payload['slots'][0]['slot_count'] = 1;
    $this->postJson('/api/customer/'.$route, $payload)->assertConflict();
    expect(DB::table('bookings')->count())->toBe(5)
        ->and(DB::table('customer_booking_attempts')->count())->toBe(1);
})->with([
    ['bookings/create', 'direct', 'cash_on_arrival', null],
    ['payments/create-checkout-session', 'checkout', 'online_payment', 'cs_test_full'],
    ['payments/create-checkout-session', 'checkout', 'deposit_remaining_on_arrival', 'cs_test_deposit'],
]);

it('checks session owner and site before abandonment and never expires a processing payment', function () {
    config(['services.stripe.secret' => 'sk_test_order', 'app.frontend_url' => 'https://example.test']);
    Schema::create('stripe_sessions', function (Blueprint $table) {
        $table->id();
        $table->string('session_id');
        $table->boolean('processed');
    });
    Schema::create('bookboll_treasury_accounts', function (Blueprint $table) {
        $table->id();
        $table->string('mode')->unique();
        $table->string('currency');
        $table->timestamps();
    });
    $transport = new class implements \Stripe\HttpClient\ClientInterface {
        public string $status = 'complete';
        public string $payment = 'unpaid';
        public int $expires = 0;
        public function request($method, $url, $headers, $params, $hasFile, $apiMode = 'v1')
        {
            if (str_ends_with($url, '/expire')) {
                $this->status = 'expired';
                $this->expires++;
            }
            return [json_encode([
                'object' => 'checkout.session', 'id' => 'cs_test_order', 'status' => $this->status,
                'payment_status' => $this->payment, 'url' => 'https://example.test/continue',
                'metadata' => ['source' => 'customer', 'user_id' => '10', 'all_booking_ids' => '[1,2,3]',
                    'conversion_surface' => 'site', 'conversion_site_slug' => 'club'],
            ]), 200, []];
        }
    };
    \Stripe\ApiRequestor::setHttpClient($transport);
    try {
        $path = '/api/customer/payments/checkout-session/cs_test_order';
        $this->getJson($path.'?brand_owner=80')->assertOk()->assertJsonPath('data.status', 'processing');
        $this->postJson($path.'/abandon')->assertOk()->assertJsonPath('data.status', 'processing');
        expect(app(StripeService::class)->abandonCheckoutSession('cs_test_order')['status'])->toBe('processing');
        $transport->payment = 'paid';
        expect(app(StripeService::class)->abandonCheckoutSession('cs_test_order')['status'])->toBe('processing');
        $transport->payment = 'unpaid';
        $transport->status = 'open';
        $this->postJson($path.'/abandon?brand_owner=81')->assertNotFound();
        DB::table('bookings')->where('id', 3)->update(['user_id' => 11]);
        $this->postJson($path.'/abandon')->assertNotFound();
        DB::table('bookings')->where('id', 3)->update(['user_id' => 10]);
        expect($transport->expires)->toBe(0);
        $this->getJson($path)->assertOk()->assertJsonPath('data.checkout_status', 'open')
            ->assertJsonPath('data.url', 'https://example.test/continue');
        $this->postJson($path.'/abandon')->assertOk()->assertJsonPath('data.checkout_status', 'expired')
            ->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.url', null);
        $this->postJson($path.'/abandon')->assertOk()->assertJsonPath('data.checkout_status', 'expired');
        expect($transport->expires)->toBe(1);
        // A non-online reservation must not be released by an expired checkout.
        expect(DB::table('bookings')->where('status', 'cancelled')->count())->toBe(0);
        $controller = app(PaymentController::class);
        $redirect = $controller->paymentSuccess('cs_test_order');
        expect($redirect->getTargetUrl())->toBe('https://example.test/payment/cancel?checkout_session=cs_test_order&b=club');
        $transport->status = 'complete';
        expect($controller->paymentSuccess('cs_test_order')->getTargetUrl())
            ->toContain('/thank-you?')->toContain('checkout_session=cs_test_order&b=club');
    } finally {
        \Stripe\ApiRequestor::setHttpClient(new \Stripe\HttpClient\CurlClient());
    }
});
