<?php

use App\Models\{Booking, Payment, SlotLock, User};
use App\Services\DashboardSlotInventory;
use App\Support\Capabilities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http, Mail, Notification, Storage};
use Illuminate\Support\Str;
use Spatie\Permission\Models\{Permission, Role};
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    Notification::fake();
    Mail::fake();
    Storage::fake('public');
    \Barryvdh\DomPDF\Facade\Pdf::shouldReceive('loadView')->andReturnSelf();
    \Barryvdh\DomPDF\Facade\Pdf::shouldReceive('output')->andReturn('%PDF-test');
    $role = Role::findOrCreate('super_admin', 'web');
    $caps = Capabilities::roleMap()['super_admin'];
    foreach ($caps as $cap) {
        Permission::findOrCreate($cap, 'web');
    }
    $role->syncPermissions($caps);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $staff = User::factory()->create(['status'=>'active']);
    $staff->assignRole('super_admin');
    $this->actingAs($staff);
    $customer = User::factory()->create(['status'=>'active']);
    $customer->assignRole(Role::findOrCreate('customer', 'web'));
    ['venue'=>$venue, 'listings'=>$listings, 'date'=>$this->date] = courtPool(3, [
        'tennis'=>['max'=>3], 'other'=>['max'=>2, 'needs'=>2],
    ]);
    $venue->forceFill(['currency_override'=>'QAR'])->save();
    $this->court = $listings['tennis'];
    $this->other = $listings['other'];
    $this->row = ['booking_date'=>$this->date, 'start_time'=>'20:00', 'end_time'=>'21:00', 'total'=>45];
    $this->batch = [
        'listing_id'=>$this->court->id, 'location_id'=>$venue->id, 'customer_id'=>$customer->id,
        'payment_method'=>'cash', 'players'=>4, 'batch_id'=>(string) Str::uuid(),
        'slots'=>[$this->row, $this->row],
    ];
    $this->endpoint = '/api/admin/bookings/dashboard';
});

it('creates one reservation per unit with its own receipt and resource, and retries once', function () {
    $saved = $this->postJson($this->endpoint, $this->batch)->assertCreated()->assertJsonCount(2, 'data.bookings');
    $this->postJson($this->endpoint, $this->batch)->assertOk()->assertJsonCount(2, 'data.bookings');
    expect(Booking::count())->toBe(2)
        ->and(Booking::pluck('players')->map(fn ($n) => (int) $n)->all())->toBe([4, 4])
        ->and(Payment::count())->toBe(2)
        ->and((float) Payment::sum('amount'))->toBe(90.0)
        ->and((int) DB::table('booking_resource')->sum('quantity'))->toBe(2);
    $this->getJson('/api/admin/bookings/occupancy?listing_id='.$this->court->id.'&date='.$this->date)
        ->assertOk()->assertJsonPath('data.listing.max_bookings_per_slot', 3)
        ->assertJsonCount(2, 'data.existing_bookings')
        ->assertJsonCount(2, 'data.listing.resource_limits.0.used');
    $id = $saved->json('data.bookings.0.id');
    $this->putJson('/api/admin/bookings/'.$id.'/dashboard', ['start_time'=>'21:00', 'end_time'=>'22:00'])->assertOk();
    expect((int) DB::table('booking_resource')->sum('quantity'))->toBe(2);
});

it('rolls back the whole order if a shared resource runs out', function () {
    bookCourt($this->other, $this->date, '20:00', '21:00');
    $this->postJson($this->endpoint, $this->batch)->assertStatus(422);
    expect(Booking::where('listing_id', $this->court->id)->count())->toBe(0)
        ->and((int) DB::table('booking_resource')->sum('quantity'))->toBe(2);
});

it('counts active holds without exposing session details and releases expired holds', function () {
    foreach (range(1, 2) as $i) {
        SlotLock::create([
            'date'=>$this->date, 'start_time'=>'20:00', 'end_time'=>'21:00', 'listing_id'=>$this->court->id,
            'ip_address'=>'127.0.0.1', 'session_id'=>'anonymous', 'locked_until'=>now()->addMinutes(3),
        ]);
    }
    $inventory = DashboardSlotInventory::forDay($this->court, $this->date);
    expect($inventory['existing_bookings'])->toHaveCount(2)
        ->and($inventory['resource_limits'][0]['used'])->toHaveCount(2)
        ->and(json_encode($inventory))->not->toContain('anonymous');
    $this->postJson($this->endpoint, $this->batch)->assertStatus(422);
    expect(Booking::count())->toBe(0);
    $this->travel(4)->minutes();
    $this->postJson($this->endpoint, $this->batch)->assertCreated();
});

it('limits quantity at each time independently from players and other times', function () {
    $this->court->update(['allow_multiple_bookings'=>true, 'max_multiple_bookings'=>1]);
    $this->postJson($this->endpoint, $this->batch)->assertStatus(422);
    $body = $this->batch;
    $body['slots'][1]['start_time'] = '21:00';
    $body['slots'][1]['end_time'] = '22:00';
    $this->postJson($this->endpoint, $body)->assertCreated();
    expect(Booking::count())->toBe(2);
});

it('keeps completed bookings in dashboard capacity but releases cancelled units', function () {
    bookCourt($this->court, $this->date, '20:00', '21:00', 2);
    Booking::query()->update(['status'=>BookingStatus::COMPLETED]);
    $this->postJson($this->endpoint, $this->batch)->assertStatus(422);
    expect(Booking::count())->toBe(2);
    Booking::first()->update(['status'=>BookingStatus::CANCELLED]);
    $this->postJson($this->endpoint, $this->batch)->assertCreated();
});

it('includes the overnight booking from the previous date in the available capacity', function () {
    bookCourt($this->court, Carbon\Carbon::parse($this->date)->subDay()->toDateString(), '23:00', '01:00');
    $entries = DashboardSlotInventory::forDay($this->court, $this->date)['existing_bookings'];
    expect($entries)->toHaveCount(1)->and($entries[0]['day_offset'])->toBe(-1);
});
