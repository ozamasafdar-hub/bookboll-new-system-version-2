<?php

use App\Models\{Booking, Business, CustomerDocument, Listing, Payment, Setting, User, Venue};
use App\Services\{DocumentDelivery, NotificationAudience, NotificationOutbox, NotificationTransport};
use App\Support\Capabilities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Mail, Notification};
use Spatie\Permission\Models\{Permission, Role};

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Mail::fake();
    config(['preview.enabled'=>true,'preview.workspace'=>true]);
    $this->user = User::factory()->create(['email'=>'customer@example.com']);
    $this->owner = User::factory()->create(['email'=>'venue@example.com']);
    $role = Role::findOrCreate('provider_admin','web');
    foreach ([Capabilities::VIEW_BOOKINGS,Capabilities::VIEW_PAYMENTS] as $cap) {
        $role->givePermissionTo(Permission::findOrCreate($cap,'web'));
    }
    $this->owner->assignRole($role);
    $this->biz = Business::create(['owner_id'=>$this->owner->id,'name'=>'QA','username'=>'delivery-qa','status'=>'active']);
    $this->venue = Venue::forceCreate(['owner_user_id'=>$this->owner->id,'business_id'=>$this->biz->id,
        'name'=>'Test venue','status'=>'active','currency_override'=>'QAR','timezone_override'=>'Asia/Qatar']);
    $listing = Listing::create(['name'=>'Court','venue_id'=>$this->venue->id,'status'=>'active','base_price'=>100,
        'capacity'=>4,'slot_duration'=>60,'payment_options'=>[]]);
    $this->booking = Booking::withoutEvents(fn()=>Booking::forceCreate(['user_id'=>$this->user->id,
        'venue_id'=>$this->venue->id,'listing_id'=>$listing->id,'date'=>now()->addWeek()->toDateString(),
        'start_time'=>'12:00','end_time'=>'13:00','duration'=>1,'status'=>'pending','subtotal'=>100,'total_price'=>100,
        'currency'=>'QAR','financial_context'=>['operator'=>'provider','business_id'=>$this->biz->id]]));
    $this->outbox = app(NotificationOutbox::class);
    $this->rows = fn ($event='booking_confirmation',$who='client')=>DB::table(NotificationOutbox::TABLE)
        ->where('source_id',$this->booking->id)->where('event',$event)->where('audience',$who);
});

it('does not replay historical records and rolls back pending intents with a booking',function () {
    $this->outbox->run();
    expect(DB::table(NotificationOutbox::TABLE)->count())->toBe(0);
    DB::beginTransaction();
    try {
        $this->booking->update(['status'=>'confirmed']);
        expect(($this->rows)()->count())->toBe(1);
    } finally {
        DB::rollBack();
    }
    expect(DB::table(NotificationOutbox::TABLE)->count())->toBe(0);
});

it('deduplicates repeated events and rechecks personal preferences before delivery',function () {
    $this->booking->update(['status'=>'confirmed']);
    $this->outbox->booking($this->booking,'booking_confirmation');
    expect(($this->rows)()->count())->toBe(1)
        ->and(($this->rows)('booking_confirmation','provider')->count())->toBe(1);
    $this->owner->forceFill(['notification_preferences'=>['booking_new'=>false]])->save();
    $this->artisan('notifications:deliver')->assertSuccessful();
    expect(($this->rows)()->value('state'))->toBe('preview')
        ->and(($this->rows)('booking_confirmation','provider')->value('state'))->toBe('suppressed');
    expect($this->outbox->run())->toBe(0);
    Mail::assertNothingSent();
});

it('schedules a venue-local reminder once and skips the previous slot after a move',function ($days,$hours) {
    $this->biz->update(['notification_templates'=>['remind_before_days'=>$days]]);
    $this->booking->update(['status'=>'confirmed']);
    $start = \Carbon\CarbonImmutable::parse($this->booking->date.' 12:00','Asia/Qatar');
    $reminders = ($this->rows)('booking_reminder');
    expect((int)(clone $reminders)->value('due_at'))->toBe($start->timestamp-$hours*3600);
    $this->booking->update(['start_time'=>'14:00','end_time'=>'15:00']);
    $this->booking->update(['start_time'=>'16:00','end_time'=>'17:00']);
    $this->outbox->run();
    expect(($this->rows)('booking_changed')->orderBy('id')->pluck('state')->all())->toBe(['suppressed','preview']);
    $this->travelTo($start->addHours(4)->subHours($hours));
    $this->outbox->run();
    expect($reminders->orderBy('id')->pluck('state')->all())->toBe(['suppressed','suppressed','preview']);
})->with([[0.125,3],[0.5,12],[1,24],[2,48],[3,72]]);

it('suppresses a stale confirmation and reminder on cancellation',function () {
    $this->booking->update(['status'=>'confirmed']);
    $this->booking->update(['status'=>'cancelled']);
    $this->travel(8)->days();
    $this->outbox->run();
    expect(($this->rows)()->value('state'))->toBe('suppressed')
        ->and(($this->rows)('booking_reminder')->value('state'))->toBe('suppressed')
        ->and(($this->rows)('booking_cancelled')->value('state'))->toBe('preview');
});

it('denies inactive recipients and a transferred business at dispatch',function () {
    $this->booking->update(['status'=>'confirmed']);
    $this->user->update(['status'=>'inactive']);
    $this->venue->forceFill(['business_id'=>null,'owner_user_id'=>null])->save();
    $this->outbox->run();
    expect(($this->rows)()->value('state'))->toBe('suppressed')
        ->and(($this->rows)('booking_confirmation','provider')->value('state'))->toBe('suppressed');
});

it('bounds retries, allows a verified failure retry and never retries an uncertain handoff',function () {
    $this->booking->update(['status'=>'confirmed']);
    $transport = new class extends NotificationTransport {
        public int $calls = 0;
        public function send(object $row,array $context): string {
            $this->calls++;
            if ($row->audience==='provider') throw new RuntimeException('Uncertain');
            return $this->calls <= 5 ? 'retry' : 'accepted';
        }
    };
    app()->instance(NotificationTransport::class,$transport);
    $box = app(NotificationOutbox::class);
    foreach ([60,300,1800,3600] as $delay) {
        $box->run();
        expect($box->run())->toBe(0);
        $this->travel($delay)->seconds();
    }
    expect(($this->rows)()->value('state'))->toBe('failed')
        ->and(($this->rows)('booking_confirmation','provider')->value('state'))->toBe('uncertain');
    $this->artisan('notifications:deliver',['--retry-failed'=>($this->rows)('booking_confirmation','provider')->value('id')])->assertFailed();
    $this->artisan('notifications:deliver',['--retry-failed'=>($this->rows)()->value('id')])->assertSuccessful();
    expect($transport->calls)->toBe(6)->and(($this->rows)()->value('state'))->toBe('accepted')
        ->and(Payment::count())->toBe(0);
});

it('reclaims an abandoned check but quarantines an interrupted send',function () {
    $this->booking->update(['status'=>'confirmed']);
    ($this->rows)()->update(['state'=>'sending','lease_until'=>1]);
    ($this->rows)('booking_confirmation','provider')->update(['state'=>'checking','lease_until'=>1]);
    $this->outbox->run();
    expect(($this->rows)()->value('state'))->toBe('uncertain')
        ->and(($this->rows)('booking_confirmation','provider')->value('state'))->toBe('preview');
});

it('queues a single receipt after duplicate captures and suppresses a revoked document',function () {
    $this->booking->update(['status'=>'confirmed']);
    $p = Payment::withoutEvents(fn()=>Payment::create(['booking_id'=>$this->booking->id,'user_id'=>$this->user->id,
        'type'=>PaymentType::FULL,'amount'=>100,'status'=>'paid','method'=>'cash','currency'=>'QAR',
        'date'=>now()->toDateString(),'payment_id'=>'PAY_N_1']));
    $delivery = app(DocumentDelivery::class);
    $delivery->capture('payment',$p->id);
    $delivery->capture('payment',$p->id);
    $rows = DB::table(NotificationOutbox::TABLE)->where('source','document');
    expect($rows->count())->toBe(1);
    CustomerDocument::whereKey($rows->value('source_id'))->increment('generation');
    $this->outbox->run();
    expect($rows->value('state'))->toBe('suppressed')->and(Payment::count())->toBe(1);
});

it('rehearses the preview checks on an isolated connection and rolls back',function () {
    $count = Booking::count();
    $this->artisan('preview:verify-notifications')->assertFailed();
    // The running test connection stays inside RefreshDatabase's transaction.
    config(['database.connections.mysql.database'=>'bookboll_preview']);
    $this->artisan('preview:verify-notifications')->assertSuccessful();
    expect(Booking::count())->toBe($count);
});

it('rechecks permissions when the worker runs and limits financial alerts', function () {
    $this->booking->update(['status'=>'confirmed']);
    $this->owner->forceFill(['custom_permissions'=>['revoke'=>[Capabilities::VIEW_BOOKINGS, Capabilities::VIEW_WALLET]]])->save();
    $this->outbox->run();
    expect(($this->rows)('booking_confirmation','provider')->value('state'))->toBe('suppressed')
        ->and(($this->rows)()->value('state'))->toBe('preview');
    \App\Support\AdminAlerts::toUser($this->owner->id,'wallet','ok','Test payout');
    Notification::assertNotSentTo($this->owner,\App\Notifications\AdminAlert::class,
        fn($alert)=>$alert->toArray($this->owner)['kind']==='wallet');
});

it('deduplicates each channel and respects a later opt out',function () {
    $this->biz->update(['notification_templates'=>['events'=>['booking_confirmation'=>['client'=>['whatsapp'=>['on'=>true]]]]]]);
    $this->user->forceFill(['phone'=>'97455551111'])->save();
    $this->booking->update(['status'=>'confirmed']);
    $this->outbox->booking($this->booking,'booking_confirmation');
    expect(($this->rows)()->count())->toBe(2);
    $this->biz->update(['notification_templates'=>[]]);
    $this->outbox->run();
    expect(($this->rows)()->where('channel','whatsapp')->value('state'))->toBe('suppressed')
        ->and(($this->rows)()->where('channel','email')->value('state'))->toBe('preview');
});

it('reports a queued confirmation without claiming an email was sent', function () {
    $this->actingAs($this->owner);
    $request = \Illuminate\Http\Request::create('/api/admin/bookings/confirm','POST',['booking_id'=>$this->booking->id]);
    $result = app(\App\Services\BookingService::class)->confirm($request)->getData(true);
    expect($result['message'])->toContain('Confirmation email queued')->not->toContain('email sent')
        ->and($result['data']['emailQueued'])->toBeTrue()
        ->and($result['data']['emailSent'])->toBeFalse()
        ->and(($this->rows)()->count())->toBe(1);
    Mail::assertNothingSent();
});

it('keeps explicit silent confirmations from older clients silent on replay', function () {
    $this->actingAs($this->owner);
    $request = \Illuminate\Http\Request::create('/api/admin/bookings/confirm','POST',[
        'booking_id'=>$this->booking->id,'send_confirmation_email'=>false,
    ]);
    $result = app(\App\Services\BookingService::class)->confirm($request)->getData(true);
    $this->outbox->booking($this->booking->fresh(),'booking_confirmation');
    $this->outbox->run();
    expect($result['data']['emailQueued'])->toBeFalse()
        ->and(($this->rows)()->value('state'))->toBe('suppressed');
});

it('applies the provider lead time at 9am locally and rechecks the customer preference at handoff',function(){
    $this->travelTo(\Carbon\Carbon::parse('2027-01-09 08:59','Asia/Qatar'));
    $this->biz->update(['notification_templates'=>['membership_notice_days'=>1]]);
    $program = \App\Models\ClassProgram::create(['name'=>'QA club','venue_id'=>$this->venue->id,'owner_user_id'=>(string)$this->owner->id,
        'mapped_owner_user_id'=>$this->owner->id,'status'=>'active','currency'=>'QAR','monthly_price'=>100,'billing_interval'=>'monthly']);
    $m = \App\Models\ProviderMember::create(['program_id'=>$program->id,'name'=>'Member','email'=>$this->user->email,
        'currency'=>'QAR','starts_on'=>'2026-12-10','created_at'=>now()->subMonth(),'next_due_on'=>'2027-01-10',
        'billing_interval'=>'monthly','agreed_fee'=>100,'status'=>'active','created_by'=>$this->user->id]);
    $rows=DB::table(NotificationOutbox::TABLE)->where('event','member_renewal')->where('source_id',$m->id);
    \App\Services\ServiceNotices::scan();
    expect($rows->count())->toBe(0);
    $this->travel(1)->minutes();
    \App\Services\ServiceNotices::scan();
    \App\Services\ServiceNotices::scan();
    expect($rows->count())->toBe(1);
    $this->user->forceFill(['notification_preferences'=>['membership_reminders'=>false]])->save();
    $this->outbox->attempt($rows->value('id'));
    expect($rows->value('state'))->toBe('suppressed');
    $m->update(['email'=>'different@example.com']);
    $start=DB::table(NotificationOutbox::TABLE)->where('event','member_started')->where('source_id',$m->id);
    $this->outbox->attempt($start->value('id'));
    expect($start->value('state'))->toBe('suppressed');
});

it('uses the decline wording only when a provider cancels an unconfirmed request',function(){
    $this->booking->update(['status'=>'cancelled','cancelled_by'=>$this->owner->id]);
    expect(($this->rows)('booking_cancelled')->value('revision'))->toBe('declined');
});
