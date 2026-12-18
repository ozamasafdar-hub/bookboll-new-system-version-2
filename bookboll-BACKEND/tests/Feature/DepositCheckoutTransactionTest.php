<?php

use App\Models\Booking;
use App\Models\Business;
use App\Models\Listing;
use App\Models\Payment;
use App\Models\Schedule;
use App\Models\User;
use App\Models\Venue;
use App\Services\BookingService;
use App\Services\PaymentService;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['services.stripe.secret'=>'sk_test_mock_deposit','cashier.secret'=>'sk_test_mock_deposit']);
    Notification::fake();

    $this->owner    = User::factory()->create();
    $this->customer = User::factory()->create();
    $this->business = Business::create([
        'name'     => 'Deposit Tx Biz',
        'username' => 'deposit-tx-biz-'.uniqid(),
        'status'   => 'active',
        'owner_id' => $this->owner->id,
    ]);
    $this->venue    = Venue::create([
        'name'              => 'Deposit Tx Venue',
        'business_id'       => $this->business->id,
        'operator_type'     => 'provider',
        'owner_user_id'     => $this->owner->id,
        'currency_override' => 'QAR',
        'status'            => 'active',
    ]);
    $this->listing = Listing::create([
        'name'                => 'Deposit Tx Court',
        'venue_id'            => $this->venue->id,
        'status'              => 'active',
        'base_price'          => 100,
        'capacity'            => 10,
        'slot_duration'       => 60,
        'commission_rate'     => 10,
        'show_on_customer'    => true,
        'show_on_admin'       => true,
        'min_advance_minutes' => 0,
        'payment_options'     => [
            'deposit_enabled'        => true,
            'deposit'                => ['amount' => 30],
            'online_payment_enabled' => true,
            'cash_on_arrival'        => true,
        ],
    ])->fresh('venue');

    $this->day = now()->addDays(4);
    foreach ([null, $this->listing->id] as $listingId) {
        Schedule::create([
            'venue_id'   => $this->venue->id,
            'listing_id' => $listingId,
            'day'        => strtolower($this->day->format('l')),
            'is_open'    => true,
            'start_time' => '00:00',
            'end_time'   => '23:59',
        ]);
    }

    $this->failStripeCheckout   = false;
    $this->previousStripeClient = ApiRequestor::httpClient();
    $test                       = $this;
    ApiRequestor::setHttpClient(new class($test) implements ClientInterface
    {
        public function __construct(private $test) {}

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1')
        {
            if (str_contains($absUrl, '/v1/customers')) {
                return [json_encode(['id' => 'cus_tx_test', 'object' => 'customer']), 200, []];
            }

            if (str_contains($absUrl, '/v1/checkout/sessions')) {
                if ($this->test->failStripeCheckout) {
                    return [json_encode(['error' => ['message' => 'Simulated Stripe failure']]), 500, []];
                }

                return [json_encode([
                    'id'     => 'cs_test_'.uniqid(),
                    'object' => 'checkout.session',
                    'url'    => 'https://checkout.stripe.com/test',
                ]), 200, []];
            }

            return [json_encode(['id' => 'ok']), 200, []];
        }
    });
});

afterEach(function () {
    ApiRequestor::setHttpClient($this->previousStripeClient);
});

function trackBookingServiceTransactions(): Closure
{
    $calls = 0;

    Event::listen(TransactionBeginning::class, function () use (&$calls) {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12) as $frame) {
            if (($frame['class'] ?? null) === BookingService::class
                && ($frame['function'] ?? null) === 'createCustomerBooking') {
                $calls++;
                break;
            }
        }
    });

    return function () use (&$calls): int {
        return $calls;
    };
}

it('creates a deposit_remaining_on_arrival checkout session without a nested transaction in createCustomerBooking', function () {
    $this->actingAs($this->customer);

    $baseLevel        = DB::transactionLevel();
    $bookingTxStarted = trackBookingServiceTransactions();

    $response = app(PaymentService::class)->createCheckoutSession([
        'venue_id'       => $this->venue->id,
        'listing_id'     => $this->listing->id,
        'payment_method' => 'deposit_remaining_on_arrival',
        'add_ons'        => [],
        'slots'          => [
            ['date' => $this->day->toDateString(), 'start_time' => '10:00', 'end_time' => '11:00', 'quantity' => 1],
            ['date' => $this->day->toDateString(), 'start_time' => '11:00', 'end_time' => '12:00', 'quantity' => 1],
        ],
    ], $this->customer);

    $payload = $response->getData();
    expect($payload->success)->toBeTrue(json_encode($payload))
        ->and($bookingTxStarted())->toBe(0)
        ->and(DB::transactionLevel())->toBe($baseLevel)
        ->and(Booking::count())->toBe(2)
        ->and((float) Payment::where('type', 'deposit')->first()->amount)->toBe(30.0)
        ->and((float) Payment::where('type', 'remaining')->first()->amount)->toBe(70.0);
});

it('falls back to live commission rate when deposit amount and percentage are zero or omitted', function (array $paymentOptions) {
    $this->actingAs($this->customer);
    $this->listing->update(['payment_options' => $paymentOptions]);

    $baseLevel        = DB::transactionLevel();
    $bookingTxStarted = trackBookingServiceTransactions();

    $response = app(PaymentService::class)->createCheckoutSession([
        'venue_id'       => $this->venue->id,
        'listing_id'     => $this->listing->id,
        'payment_method' => 'deposit_remaining_on_arrival',
        'add_ons'        => [],
        'slots'          => [
            ['date' => $this->day->toDateString(), 'start_time' => '12:00', 'end_time' => '13:00', 'quantity' => 1],
        ],
    ], $this->customer);

    $payload = $response->getData();
    $booking = Booking::sole();
    expect($payload->success)->toBeTrue(json_encode($payload))
        ->and($bookingTxStarted())->toBe(0)
        ->and(DB::transactionLevel())->toBe($baseLevel)
        ->and((float) ($booking->payment_breakdown['deposit_amount'] ?? -1))->toBe(10.0)
        ->and((float) ($booking->payment_breakdown['remaining_amount'] ?? -1))->toBe(90.0)
        ->and((float) Payment::where('type', 'deposit')->sole()->amount)->toBe(10.0)
        ->and((float) Payment::where('type', 'remaining')->sole()->amount)->toBe(90.0);
})->with([
    'zero amount and percentage in deposit array' => [[
        'deposit_enabled' => true,
        'deposit'         => ['enabled' => true, 'amount' => 0, 'percentage' => 0],
    ]],
    'no deposit sub-array' => [[
        'deposit_enabled' => true,
    ]],
]);

it('rolls back cleanly without SAVEPOINT errors when checkout fails after booking creation', function () {
    $this->actingAs($this->customer);
    $this->failStripeCheckout = true;

    $baseLevel        = DB::transactionLevel();
    $bookingTxStarted = trackBookingServiceTransactions();

    $thrown = null;
    try {
        app(PaymentService::class)->createCheckoutSession([
            'venue_id'       => $this->venue->id,
            'listing_id'     => $this->listing->id,
            'payment_method' => 'deposit_remaining_on_arrival',
            'add_ons'        => [],
            'slots'          => [
                ['date' => $this->day->toDateString(), 'start_time' => '13:00', 'end_time' => '14:00', 'quantity' => 1],
            ],
        ], $this->customer);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->not->toBeNull()
        ->and($thrown->getMessage())->not->toContain('SAVEPOINT')
        ->and($bookingTxStarted())->toBe(0)
        ->and(DB::transactionLevel())->toBe($baseLevel)
        ->and(Booking::count())->toBe(0)
        ->and(Payment::count())->toBe(0);
});

it('still manages its own transaction when createCustomerBooking is called directly', function () {
    $this->actingAs($this->customer);

    $baseLevel        = DB::transactionLevel();
    $bookingTxStarted = trackBookingServiceTransactions();

    $request = Request::create('/api/customer/bookings/create', 'POST', [
        'venue_id'       => $this->venue->id,
        'listing_id'     => $this->listing->id,
        'payment_method' => 'cash_on_arrival',
        'add_ons'        => [],
        'slots'          => [
            ['date' => $this->day->toDateString(), 'start_time' => '14:00', 'end_time' => '15:00', 'quantity' => 1],
        ],
    ]);
    $request->setUserResolver(fn () => $this->customer);

    $response = app(BookingService::class)->createCustomerBooking($request);

    expect($response->getData()->success)->toBeTrue(json_encode($response->getData()))
        ->and($bookingTxStarted())->toBe(1)
        ->and(DB::transactionLevel())->toBe($baseLevel)
        ->and(Booking::count())->toBe(1);
});
