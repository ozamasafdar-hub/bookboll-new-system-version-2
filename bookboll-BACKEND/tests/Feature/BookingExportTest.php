<?php

use App\Models\{Booking, Business, BusinessMembership, Resource, User, Venue};
use App\Support\Capabilities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\{Permission, Role};
use Spatie\Permission\PermissionRegistrar;

use Illuminate\Support\{Arr,Str};
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    foreach (['super_admin','provider_admin','staff'] as $name) {
        $caps = Capabilities::roleMap()[$name];
        foreach ($caps as $cap) Permission::findOrCreate($cap,'web');
        Role::findOrCreate($name,'web')->syncPermissions($caps);
    }
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->admin = User::factory()->create(['status'=>User::ACTIVE]);
    $this->admin->assignRole('super_admin');
    $this->actingAs($this->admin);
    $this->base = '/api/admin/bookings/export/';
    $this->customer = User::factory()->create(['name'=>'=SUM(1,2)']);
    $this->venue = Venue::create(['name'=>'ملعب Montréal','currency_override'=>'QAR','status'=>'active']);
    $this->payload = ['scope'=>'filtered','expected'=>1,'format'=>'csv','columns'=>['customer','venue','resources','total','creator']];
});

it('links treasury receipts and credit use to their own bookings without counting a funding receipt twice',function(){
    $source = reportBooking($this);
    $use = reportBooking($this);
    $payment = \App\Models\Payment::create(['booking_id'=>$source->id,'user_id'=>$source->user_id,'payment_id'=>'QA-'.Str::uuid(),
        'status'=>'paid','method'=>'online','currency'=>'QAR','amount'=>100,'type'=>'full']);
    $wallet = \App\Models\BookbollTreasuryAccount::firstOrCreate(['mode'=>'recorded']);
    $entry = ['payment_id'=>$payment->id,'description'=>'QA','amount_minor'=>10];
    $sale = $wallet->entries()->create($entry+['type'=>'wise_deposit_share','event_key'=>'test-sale']);
    $spent = $wallet->entries()->create($entry+['type'=>'booking_credit_income','event_key'=>'test-spent','metadata'=>['booking_id'=>$use->id]]);
    foreach ([[$source,$sale],[$use,$spent]] as [$booking,$expected]) {
        $ticket = $this->postJson($this->base.'prepare',['scope'=>'selected','ids'=>[$booking->id],
            'columns'=>['id','treasury','treasury_entries']]+$this->payload)->assertOk()->json('data');
        $csv = $this->postJson($this->base.'download',$ticket)->assertOk()->streamedContent();
        expect(trim($csv))->toEndWith($booking->id.','.$wallet->id.','.$expected->id);
    }
});

function reportBooking($test, array $extra = []) {
    return Booking::create($extra + ['venue_id'=>$test->venue->id,'user_id'=>$test->customer->id,'date'=>'2026-12-10',
        'start_time'=>'18:00','end_time'=>'19:00','subtotal'=>100,'total_price'=>100,'currency'=>'QAR',
        'status'=>'confirmed','payment_status'=>'fully_paid','origin'=>'bookboll_web']);
}

it('intersects venue-local record dates with booked dates in the table, totals and export', function () {
    $this->venue->forceFill(['timezone_override'=>'America/New_York'])->saveQuietly();
    $booking = reportBooking($this);
    $next = reportBooking($this);
    $other = reportBooking($this,['date'=>'2026-12-11']);
    foreach ([[$booking,'23:59:45'],[$other,'23:59:45'],[$next,'00:00:00']] as [$row,$time]) {
        $day = $row===$next ? '2026-12-10' : '2026-12-09';
        $recorded = \Carbon\CarbonImmutable::parse("$day $time",'America/New_York')->setTimezone(config('app.timezone'));
        $row->forceFill(['created_at'=>$recorded])->saveQuietly();
    }
    $url = '/api/admin/bookings/dashboard?';
    $this->getJson($url.http_build_query(['analytics_only'=>1,'date_basis'=>'created','date_to'=>'2026-12-09']))
        ->assertOk()->assertJsonPath('data.activity.series.0.label','2026-12-09')
        ->assertJsonPath('data.activity.series.0.value',2);
    $filters = ['date_from'=>'2026-12-10','date_to'=>'2026-12-10','created_from'=>'2026-12-09','created_to'=>'2026-12-09'];
    $this->getJson($url.http_build_query($filters+['with_activity'=>1]))->assertOk()
        ->assertJsonPath('data.pagination.total',1)->assertJsonPath('data.activity.matched',1)->assertJsonPath('data.bookings.0.id',(string)$booking->id)
        ->assertJsonPath('data.bookings.0.created_date','2026-12-09')->assertJsonPath('data.bookings.0.created_time','23:59:45')
        ->assertJsonPath('data.bookings.0.created_zone','America/New_York');
    $this->postJson($this->base.'options',['scope'=>'filtered','filters'=>$filters])->assertOk()->assertJsonPath('data.count',1);
    $this->getJson($url.'date_basis=created&date_from=2026-12-09&date_to=2026-12-09')->assertOk()->assertJsonPath('data.pagination.total',2);
    $this->getJson($url.'sort=created_at&sort_dir=desc')->assertOk()->assertJsonPath('data.bookings.0.id',(string)$next->id);
    $this->getJson($url.'created_from=2026-12-30')->assertOk()->assertJsonPath('data.pagination.total',0)
        ->assertJsonPath('data.filter_groups.Date and time.created_date','Creation date');
});

it('filters the complete booking projection including receipt and resource values without duplicating bookings', function () {
    $booking = reportBooking($this);
    reportBooking($this);
    $resource = Resource::create(['name'=>'Side_%','unit_type'=>'court','total_quantity'=>1,'status'=>'active']);
    $booking->resourcesAllocated()->attach($resource->id,['quantity'=>1]);
    $payment = \App\Models\Payment::create(['booking_id'=>$booking->id,'user_id'=>$booking->user_id,'payment_id'=>'QA-'.Str::uuid(),
        'status'=>'paid','method'=>'online','currency'=>'QAR','amount'=>100,'type'=>'full']);
    $booking->forceFill(['payment_method'=>'paid_cash','payment_breakdown'=>['tax'=>['tax_minor'=>850],'addon_total'=>2.5]])->saveQuietly();
    $report = app(\App\Services\BookingReport::class);
    $columns = array_keys(array_merge(...array_values($report->groups())));
    $row = $report->rows($report->query([]),[$booking->id],$columns)[0];
    $rules = [];
    foreach (array_combine($columns,$row) as $field=>$value) {
        if ((string)$value!=='') $rules[] = ['field'=>$field,'op'=>'eq','value'=>(string)$value];
    }
    $filters = ['field_filters'=>json_encode($rules)];
    $this->getJson('/api/admin/bookings/dashboard?'.http_build_query($filters))->assertOk()
        ->assertJsonPath('data.filters.field_filters',$filters['field_filters'])
        ->assertJsonPath('data.pagination.total',1)->assertJsonPath('data.bookings.0.id',(string)$booking->id)
        ->assertJsonPath('data.filter_groups',$report->groups());
    $ticket = $this->postJson($this->base.'prepare',['filters'=>$filters,'columns'=>['id','payment_refs']]+$this->payload)
        ->assertOk()->json('data');
    $csv = $this->postJson($this->base.'download',$ticket)->assertOk()->streamedContent();
    expect(trim($csv))->toEndWith($booking->id.','.sprintf('PAY-%06d',$payment->id));
    foreach ([['method','eq','paid_cash'],['resources','contains','%%'],['paid','min','101'],['tax','max','8.49'],['extras_total','min','3']] as [$field,$op,$value]) {
        expect($report->query(['field_filters'=>json_encode([compact('field','op','value')])])->count())->toBe(0);
    }
});

it('rejects malformed booking conditions and unsupported comparisons', function () {
    foreach (['{}','invalid','[null]', '[{"field":"date","op":"min","value":"2026-02-31"}]',
        '[{"field":"reference","op":"min","value":"123"}]', '[{"field":"start","op":"eq","value":"11:99"}]',
        '[{"field":"price","op":"max","value":"false"}]', '[{"field":"id","op":"contains","value":"3"}]',
        json_encode(array_fill(0,49,['field'=>'status','op'=>'eq','value'=>'pending']))] as $input) {
        $this->postJson($this->base.'options',['scope'=>'filtered','filters'=>['field_filters'=>$input]])->assertStatus(422);
    }
});

it('matches filtered totals, masks previews and streams one safe row per booking', function () {
    DB::table('user_venue')->insert(['user_id'=>$this->admin->id,'venue_id'=>$this->venue->id]);
    $this->postJson($this->base.'options',['scope'=>'all'])->assertOk()->assertJsonStructure(['data'=>['groups'=>['Wallets'=>['treasury']]]]);
    $b = reportBooking($this);
    reportBooking($this,['status'=>'cancelled']);
    foreach (['Left','Right'] as $name) {
        $res = Resource::create(['name'=>$name,'unit_type'=>'court','total_quantity'=>1,'status'=>'active']);
        $b->resourcesAllocated()->attach($res->id,['quantity'=>1]);
    }
    $data = ['scope'=>'filtered','filters'=>['status'=>['confirmed']]];
    $this->postJson($this->base.'options',$data)->assertOk()->assertJsonPath('data.count',1)
        ->assertJsonPath('data.preview.customer','••••')->assertJsonMissing(['email'=>$this->customer->email]);
    $this->postJson($this->base.'options',['scope'=>'all']+$data)->assertJsonPath('data.count',2);
    $ticket = $this->postJson($this->base.'prepare',$data+$this->payload)->assertOk()->json('data');
    $body = $this->postJson($this->base.'download',$ticket)->assertOk()->streamedContent();
    expect(substr_count($body,"\n"))->toBe(2);
    expect($body)->toContain("'=SUM",'ملعب Montréal','Left × 1','Right × 1','100');
    $this->postJson($this->base.'download',$ticket)->assertGone();
    $this->assertDatabaseHas('audit_logs',['action'=>'report.download','actor_id'=>$this->admin->id]);
});

it('writes text cells and numeric money in a readable workbook and expires stale tickets', function () {
    $b = reportBooking($this);
    $ticket = $this->postJson($this->base.'prepare',['format'=>'xlsx','scope'=>'selected','ids'=>[$b->id]]+$this->payload)->assertOk()->json('data');
    $bytes = $this->postJson($this->base.'download',$ticket)->assertOk()->streamedContent();
    $path = tempnam(sys_get_temp_dir(),'xlsx');
    try {
        file_put_contents($path,$bytes);
        $sheet = (new \PhpOffice\PhpSpreadsheet\Reader\Xlsx)->load($path)->getActiveSheet();
        expect($sheet->getCell('A2')->getDataType())->toBe('inlineStr');
        expect((string)$sheet->getCell('A2')->getValue())->toBe('=SUM(1,2)');
        expect((float)$sheet->getCell('D2')->getValue())->toBe(100.0);
    } finally { unlink($path); }
    $ticket = $this->postJson($this->base.'prepare',$this->payload)->assertOk()->json('data');
    $this->travel(16)->minutes();
    $this->postJson($this->base.'download',$ticket)->assertGone();
    $this->travelBack();
});

it('prevents cross-business selection, forged treasury fields, expired plans and legacy bypasses',function(){
    $outside = reportBooking($this);
    $user = User::factory()->create(['status'=>User::ACTIVE]);
    $user->assignRole('provider_admin');
    $business = Business::create(['name'=>'Export QA','username'=>'exportqa','owner_id'=>$user->id,'status'=>'active']);
    $business->forceFill(['plan'=>'premium'])->saveQuietly();
    BusinessMembership::create(['business_id'=>$business->id,'user_id'=>$user->id,'role'=>'provider_admin','scope'=>'all','status'=>'active','version'=>1]);
    $this->venue->forceFill(['business_id'=>$business->id,'operator_type'=>'provider','owner_user_id'=>$user->id])->saveQuietly();
    $inside = reportBooking($this);
    $inside->forceFill(['financial_context'=>['operator'=>'provider','business_id'=>$business->id]])->saveQuietly();
    $this->actingAs($user->fresh());
    $data = $this->postJson($this->base.'options',['scope'=>'all'])->assertOk()->json('data');
    expect($data['count'])->toBe(1);
    expect(json_encode($data))->not->toContain('treasury');
    $this->getJson('/api/admin/bookings/dashboard?'.http_build_query([
        'field_filters'=>'[{"field":"treasury","op":"eq","value":"1"}]',
    ]))->assertForbidden();
    $this->postJson($this->base.'prepare',['columns'=>['treasury']]+$this->payload)->assertForbidden();
    $this->postJson($this->base.'prepare',['scope'=>'selected','ids'=>[$outside->id]]+$this->payload)->assertForbidden();
    $ticket = $this->postJson($this->base.'prepare',$this->payload)->assertOk()->json('data');
    $this->postJson($this->base.'download',$ticket)->assertOk()->assertStreamed();
    $transfer = reportBooking($this);
    $transfer->forceFill(['financial_context'=>['operator'=>'bookboll']])->saveQuietly();
    DB::table('financial_contracts')->updateOrInsert(['subject_type'=>'booking','subject_id'=>$transfer->id],
        ['original_operator'=>'bookboll','original_business_id'=>null,'snapshot'=>'{}']);
    $contract = DB::table('financial_contracts')->where('subject_id',$transfer->id)->where('subject_type','booking')->value('id');
    DB::table('financial_contract_assignments')->insert(['contract_id'=>$contract,'version'=>2,'business_id'=>$business->id,
        'operator'=>'provider','effective_at'=>now()->subDay(),'terms'=>'{"service_from":"2026-01-01"}']);
    $handover = $this->postJson($this->base.'prepare',['scope'=>'selected','ids'=>[$transfer->id],
        'columns'=>['id','total','paid','payments']]+$this->payload)->assertOk()->json('data');
    $csv = $this->postJson($this->base.'download',$handover)->assertOk()->streamedContent();
    expect(trim($csv))->toEndWith($transfer->id.',,,');
    $this->postJson($this->base.'options',['scope'=>'filtered','filters'=>[
        'field_filters'=>'[{"field":"total","op":"min","value":"0"}]',
    ]])->assertOk()->assertJsonPath('data.count',1);
    $ticket = $this->postJson($this->base.'prepare',['expected'=>2]+$this->payload)->assertOk()->json('data');
    $business->forceFill(['plan'=>'premium','plan_override'=>'premium','plan_override_expires_on'=>now()->subDay()->toDateString()])->saveQuietly();
    $this->postJson($this->base.'download',$ticket)->assertStatus(402);
    $this->getJson('/api/admin/bookings/export')->assertStatus(402);
    $this->getJson('/api/admin/bookings/dashboard?export=1')->assertStatus(402);
});

it('requires every large batch, respects revocation and does not duplicate retried rows',function(){
    $b = reportBooking($this);
    $row = Arr::only($b->getAttributes(),['venue_id','date','status','start_time','end_time','currency','user_id','total_price','subtotal']);
    $rows = [];
    foreach (range(1,500) as $id) $rows[] = ['uuid'=>(string)Str::uuid(),'booking_id'=>'TEST-'.$id]+$row;
    DB::table('bookings')->insert($rows);
    $ticket = $this->postJson($this->base.'prepare',['expected'=>501,'columns'=>['id']]+$this->payload)->assertOk()->json('data');
    expect($ticket['batches'])->toBe(2);
    foreach ([0,0,1] as $batch) $this->postJson($this->base.'next',['batch'=>$batch]+$ticket)->assertOk();
    $csv = $this->postJson($this->base.'download',$ticket)->assertOk()->streamedContent();
    expect(count(array_unique(explode("\n",trim($csv)))))->toBe(502);
    $ticket = $this->postJson($this->base.'prepare',['expected'=>501]+$this->payload)->assertOk()->json('data');
    $this->admin->syncRoles(['staff']);
    $this->actingAs($this->admin->fresh())->postJson($this->base.'download',$ticket)->assertForbidden();
});
