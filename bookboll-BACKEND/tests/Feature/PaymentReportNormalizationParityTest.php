<?php

use App\Models\{Booking,Business,ClassProgram,ClassSubscription,Listing,LoyaltyTier,Payment,PaymentRefund,ProviderMember,ProviderMemberPayment,User,Venue};
use App\Services\{LegacyPaymentReportService,PaymentReportService};
use App\Support\Capabilities;
use Database\Seeders\LoyaltyTierTableSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Http};
use Illuminate\Support\Str;
use Spatie\Permission\Models\{Permission,Role};
use Spatie\Permission\PermissionRegistrar;

require_once __DIR__.'/../Support/LegacyPaymentReportService.php';
uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(now()->parse('2026-12-06 12:00:00'));
    $this->seed(LoyaltyTierTableSeeder::class);
    foreach (['super_admin','provider_admin'] as $name) {
        $permissions=Capabilities::roleMap()[$name];
        foreach ($permissions as $permission) Permission::findOrCreate($permission,'web');
        Role::findOrCreate($name,'web')->syncPermissions($permissions);
    }
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->platform=User::factory()->create(['status'=>'active','loyalty_tier_id'=>LoyaltyTier::where('slug','bronze')->value('id')]);
    $this->platform->assignRole('super_admin');
    foreach (['a','b'] as $key) {
        $this->{$key}=User::factory()->create(['status'=>'active']);
        $this->{$key}->assignRole('provider_admin');
        $this->{'business'.$key}=Business::create(['owner_id'=>$this->{$key}->id,'name'=>'Parity '.$key,
            'username'=>'report-parity-'.$key,'status'=>'active','plan'=>'free']);
    }
    $this->venue=Venue::forceCreate(['name'=>'Parity provider venue','status'=>'active','business_id'=>$this->businessa->id,
        'owner_user_id'=>$this->a->id,'operator_type'=>'provider','currency_override'=>'QAR']);
    $this->owned=Venue::forceCreate(['name'=>'Parity owned venue','status'=>'active','operator_type'=>'bookboll','currency_override'=>'QAR']);
});

afterEach(function () { $this->travelBack(); });

function parityBooking(Venue $venue, User $customer, array $facts=[]): Booking {
    $context=array_replace(['operator'=>$venue->operator_type,'business_id'=>$venue->business_id,
        'business_name'=>$venue->business_id ? 'Parity a' : 'Bookboll','channel'=>'marketplace','currency'=>'QAR',
        'fee_rate'=>10,'net_fee_minor'=>1000,'total_minor'=>10000,'wallet_version'=>2],$facts);
    return Booking::withoutEvents(fn()=>Booking::forceCreate(['user_id'=>$customer->id,'venue_id'=>$venue->id,
        'booking_id'=>'PARITY-'.Str::random(12),'date'=>'2026-12-06','start_time'=>'10:00','end_time'=>'11:00',
        'subtotal'=>100,'total_price'=>100,'status'=>'confirmed','payment_status'=>'pending','payment_method'=>'online_payment',
        'origin'=>'bookboll_web','financial_context'=>$context,'creation_context'=>['channel'=>$context['channel'],'actor_kind'=>'customer']]));
}

function parityPayment(?Booking $booking, User $user, array $attributes=[], ?array $parts=null): Payment {
    $payment=Payment::withoutEvents(fn()=>Payment::forceCreate(array_replace(['booking_id'=>$booking?->id,'user_id'=>$user->id,
        'payment_id'=>'PARITY-PAY-'.Str::random(12),'source_type'=>'booking','type'=>'full','amount'=>100,'currency'=>'QAR',
        'method'=>'online','status'=>'paid','date'=>'2026-12-06','paid_at'=>'2026-12-06 10:00:00',
        'charge_id'=>'ch_parity_'.Str::random(12),'payment_intent_id'=>'pi_parity_'.Str::random(12),
        'financial_context'=>$booking?->financial_context ?? []],$attributes)));
    if ($parts !== null) foreach ($parts as $bucket=>$minor) $payment->ownedAllocations()->create([
        'bucket'=>$bucket,'amount_minor'=>$minor,'currency'=>$payment->currency,'fee_rate'=>10,'basis'=>'parity_saved_quote']);
    return $payment;
}

function parityResponse(User $actor,array $criteria=[],bool $analytics=false): array {
    // Both builders must actually build. A shared cached result would conceal regressions.
    expect(DB::transactionLevel())->toBeGreaterThan(0);
    $request=Request::create('/api/admin/payments/dashboard','GET',array_replace(['report_version'=>2,
        'presentation'=>$actor->hasRole('super_admin') ? 'receipts' : 'payments','records_per_page'=>3],$criteria));
    $request->setUserResolver(fn()=>$actor);
    $request->attributes->set('payment_report_building',true);
    $expected=(new LegacyPaymentReportService)->dashboard($request,false,$analytics)->getData(true)['data'];
    $actual=(new PaymentReportService)->dashboard($request,false,$analytics)->getData(true)['data'];
    // The frozen builder predates company earnings and fee classifications.
    // Preserve exact parity for every original receipt and financial field.
    $comparison=$actual;
    expect($comparison['filter_options']['fee_kinds'])->toContain('booking_platform_fee','membership_platform_fee','event_fee');
    unset($comparison['filter_options']['fee_kinds']);
    // A group may contain full nested receipt rows as well as its top-level payment.
    // Remove only extensions absent from the historical contract at the same path.
    $originalFields = function (array $actualRow, array $oldRow) use (&$originalFields): array {
        foreach ($actualRow as $key => $value) {
            if (is_array($value) && is_array($oldRow[$key] ?? null)) {
                $actualRow[$key] = $originalFields($value, $oldRow[$key]);
            } elseif (!array_key_exists($key, $oldRow) && in_array($key, [
                'fee_kind', 'fee_kind_label', 'collection_fee', 'retained_platform_fee',
                'bookboll_net_amount','bookboll_pending_amount','bookboll_processing_pending','bookboll_wallet_net_estimate',
            ], true)) {
                unset($actualRow[$key]);
            }
        }
        return $actualRow;
    };
    $comparison = $originalFields($comparison, $expected);
    expect($comparison)->toBe($expected);
    return $actual;
}

function parityModernHistory($test): array {
    $full=parityPayment(parityBooking($test->venue,$test->a),$test->a,[],['platform'=>1000,'venue'=>9000]);
    $full->forceFill(['processing_cost'=>['status'=>'confirmed','payer'=>'provider','currency'=>'QAR','amount_minor'=>320,
        'settlement_currency'=>'AUD','settlement_fee_minor'=>130,'balance_transaction_id'=>'txn_parity_full']])->saveQuietly();
    $depositBooking=parityBooking($test->venue,$test->a,['deposit_minor'=>3000]);
    $depositBooking->forceFill(['checkout_reference'=>'CHK-PARITY-SHARED','payment_method'=>'deposit_remaining_on_arrival'])->saveQuietly();
    parityPayment($depositBooking,$test->a,['type'=>'deposit','amount'=>30,'charge_id'=>'ch_parity_shared'],['platform'=>1000,'venue'=>2000]);
    parityPayment($depositBooking,$test->a,['type'=>'remaining','amount'=>70,'method'=>'cash','status'=>'pending','paid_at'=>null,'charge_id'=>null,'payment_intent_id'=>null]);
    $second=parityBooking($test->venue,$test->a,['deposit_minor'=>3000]);
    $second->forceFill(['checkout_reference'=>'CHK-PARITY-SHARED','payment_method'=>'deposit_remaining_on_arrival'])->saveQuietly();
    parityPayment($second,$test->a,['type'=>'deposit','amount'=>30,'charge_id'=>'ch_parity_shared'],['platform'=>1000,'venue'=>2000]);
    parityPayment($second,$test->a,['type'=>'remaining','amount'=>70,'method'=>'card','charge_id'=>null,'payment_intent_id'=>null]);
    foreach (['paid','refunded'] as $status) {
        parityPayment(parityBooking($test->owned,$test->platform),$test->platform,['status'=>$status,
            'processing_cost'=>['status'=>'confirmed','payer'=>'bookboll','currency'=>'QAR','amount_minor'=>320]],['platform'=>1000,'venue'=>9000]);
    }
    $ownedDeposit=parityBooking($test->owned,$test->platform,['deposit_minor'=>3000]);
    $ownedDeposit->forceFill(['payment_method'=>'deposit_remaining_on_arrival'])->saveQuietly();
    parityPayment($ownedDeposit,$test->platform,['type'=>'deposit','amount'=>30],['platform'=>1000,'venue'=>2000]);
    parityPayment($ownedDeposit,$test->platform,['type'=>'remaining','amount'=>70,'method'=>'cash','status'=>'pending','charge_id'=>null,
        'payment_intent_id'=>null,'paid_at'=>null],['platform'=>0,'venue'=>7000]);
    $refunded=parityPayment(parityBooking($test->venue,$test->a),$test->a,['status'=>'refunded'],['platform'=>1000,'venue'=>9000]);
    $refund=PaymentRefund::create(['charge_id'=>$refunded->charge_id,'stripe_refund_id'=>'re_parity','idempotency_key'=>(string)Str::uuid(),
        'source_payment_id'=>$refunded->id,'amount_minor'=>10000,'currency'=>'QAR','status'=>'succeeded','reason'=>'requested_by_customer',
        'payment_ids'=>[$refunded->id],'before'=>[],'requested_for'=>'provider','synced_at'=>now()]);
    $refunded->forceFill(['payment_refund_id'=>$refund->id,'processing_cost'=>['status'=>'confirmed','payer'=>'provider','currency'=>'QAR','amount_minor'=>320]])->saveQuietly();
    foreach (['refunded','disputed','chargeback'] as $state) {
        parityPayment(parityBooking($test->venue,$test->a),$test->a,['processor_adjustment'=>['state'=>$state,'loss_minor'=>2500,
            'fee_loss_minor'=>250,'provider_loss_minor'=>2250],'processing_cost'=>['status'=>'confirmed','payer'=>'provider','currency'=>'QAR','amount_minor'=>320],
            'dispute_costs'=>$state==='disputed' ? [['original_amount_minor'=>6250]] : []],['platform'=>1000,'venue'=>9000]);
    }
    foreach (['JPY'=>1000,'KWD'=>12.34] as $currency=>$amount) parityPayment(parityBooking($test->owned,$test->platform,['channel'=>'admin','currency'=>$currency]),$test->platform,
        ['amount'=>$amount,'currency'=>$currency,'method'=>'cash','charge_id'=>null,'payment_intent_id'=>null]);
    $program=ClassProgram::create(['name'=>'Parity membership','venue_id'=>$test->venue->id,'owner_user_id'=>(string)$test->a->id,
        'mapped_owner_user_id'=>$test->a->id,'status'=>'active','currency'=>'QAR','monthly_price'=>100]);
    $member=ProviderMember::create(['program_id'=>$program->id,'name'=>'Parity member','email'=>'parity-member@example.com',
        'starts_on'=>'2026-12-01','currency'=>'QAR','billing_interval'=>'monthly','agreed_fee'=>100,'status'=>'active','created_by'=>$test->a->id]);
    $memberFacts=['operator'=>'provider','business_id'=>$test->businessa->id,'business_name'=>'Parity a','channel'=>'site','currency'=>'QAR','wallet_version'=>2,
        'program_id'=>$program->id,'member_id'=>$member->id,'membership_title'=>$program->name,'member_name'=>$member->name,'member_email'=>$member->email,'venue_id'=>$test->venue->id];
    parityPayment(null,$test->a,['source_type'=>'membership','financial_context'=>$memberFacts],['platform'=>1000,'venue'=>9000]);
    $ownMemberFacts=array_replace($memberFacts,['operator'=>'bookboll','business_id'=>null,'business_name'=>'Bookboll']);
    parityPayment(null,$test->platform,['source_type'=>'membership','financial_context'=>$ownMemberFacts]);
    $offline=ProviderMemberPayment::create(['member_id'=>$member->id,'request_id'=>(string)Str::uuid(),'amount'=>80,'method'=>'cash','paid_on'=>'2026-12-05',
        'recorded_by'=>$test->a->id,'platform_fee_minor'=>400,'platform_fee_rate'=>5,'financial_context'=>$memberFacts]);
    // Subscription pairs use the legacy standalone-share representation.
    $subscription=ClassSubscription::create(['uuid'=>(string)Str::uuid(),'program_id'=>$program->id,'customer_id'=>$test->a->id,
        'customer_name'=>'Legacy member','customer_email'=>'legacy-member@example.com','status'=>'active']);
    foreach (['subscription_commission'=>10,'subscription_earning'=>90] as $type=>$amount)
        parityPayment(null,$test->a,['subscription_id'=>$subscription->id,'source_type'=>'subscription','type'=>$type,'amount'=>$amount,
            'charge_id'=>'ch_parity_legacy_sub','financial_context'=>$memberFacts]);
    parityPayment(null,$test->platform,['source_type'=>'hosted_game','type'=>'commission','amount'=>5,'financial_context'=>['operator'=>'bookboll','channel'=>'marketplace','event_fee_rate'=>5]]);
    $feeContext=$full->financial_context+['wallet_charge'=>true,'wallet_booking_id'=>$full->booking_id,'venue_id'=>$test->venue->id,'conversion_pending'=>true];
    parityPayment(null,$test->a,['source_type'=>'wallet_fee','type'=>'offline_fee','amount'=>4,'method'=>'wallet','financial_context'=>$feeContext]);
    return [$full,$program,$offline];
}

it('matches the frozen report for modern receipts allocations reversals costs and every presentation', function () {
    [$full,$program]=parityModernHistory($this);
    $before=Payment::orderBy('id')->get()->map->getAttributes()->all();
    foreach ([$this->platform,$this->a] as $actor) {
        $this->actingAs($actor);
        foreach ([[],['page'=>2],['group_by'=>'allocation'],['sort'=>'amount','sort_dir'=>'asc'],['currency'=>'QAR','status'=>'partially_refunded'],
            ['amount_min'=>90],['from_date'=>'2026-12-06','to_date'=>'2026-12-06'],['program_id'=>$program->id],
            ['search'=>'Legacy member'],['refund_for'=>'provider'],['collection_kind'=>'arrival_balance'],['scope'=>'review']] as $criteria)
            parityResponse($actor,$criteria);
        parityResponse($actor,['currency'=>'QAR'],true);
    }
    foreach (['fees','payments'] as $presentation) parityResponse($this->platform,['presentation'=>$presentation,'group_by'=>'stripe']);
    expect(Payment::orderBy('id')->get()->map->getAttributes()->all())->toBe($before);
    $receipt=parityResponse($this->platform,['booking_id'=>$full->booking_id,'records_per_page'=>25]);
    expect($receipt['summary'][0]['total_sales'])->toBe(100)->and($receipt['payments']['total'])->toBe(1);
});

it('keeps original receipt ownership after venue transfer in both report builders', function () {
    parityModernHistory($this);
    $this->venue->forceFill(['business_id'=>$this->businessb->id,'owner_user_id'=>$this->b->id])->saveQuietly();
    $new=parityPayment(parityBooking($this->venue,$this->b,['business_name'=>'Parity b']),$this->b,[],['platform'=>1000,'venue'=>9000]);
    foreach ([$this->a,$this->b] as $actor) {
        $this->actingAs($actor);
        $result=parityResponse($actor,['records_per_page'=>250]);
        $other=$actor->is($this->a) ? $this->businessb->id : $this->businessa->id;
        expect(collect($result['filter_options']['businesses'])->pluck('value')->all())->not->toContain((string)$other);
    }
    $this->actingAs($this->a);
    expect(parityResponse($this->a,['booking_id'=>$new->booking_id])['payments']['total'])->toBe(0);
    $this->actingAs($this->b);
    expect(parityResponse($this->b,['booking_id'=>$new->booking_id])['payments']['total'])->toBe(1);
});

it('reconciles interleaved siblings across the configured batch boundary before filters and paging', function () {
    $booking=parityBooking($this->venue,$this->a);
    $root=parityPayment($booking,$this->a,['charge_id'=>'ch_parity_boundary']);
    $secondBooking=parityBooking($this->venue,$this->a);
    $secondRoot=parityPayment($secondBooking,$this->a,['charge_id'=>'ch_parity_boundary_second']);
    $filler=[];
    for ($i=0;$i<\App\Support\PaymentReportBatch::SIZE+1;$i++) $filler[]=['payment_id'=>'PARITY-FILL-'.$i,'user_id'=>$this->platform->id,'source_type'=>'hosted_game',
        'type'=>'commission','amount'=>1,'currency'=>'QAR','method'=>'online','status'=>'paid','date'=>'2026-12-05',
        'financial_context'=>json_encode(['operator'=>'bookboll','channel'=>'marketplace']),'created_at'=>'2026-12-05 12:00:00','updated_at'=>'2026-12-05 12:00:00'];
    foreach (array_chunk($filler,250) as $chunk) DB::table('payments')->insert($chunk);
    // A fee, B fee, A share, B share: releasing a classifier group early must
    // not drop its later allocation, including when its receipt was in an earlier batch.
    foreach (['booking_commission'=>10,'booking_earning'=>90] as $type=>$amount) {
        foreach ([[$booking,$root],[$secondBooking,$secondRoot]] as [$sourceBooking,$receipt]) parityPayment($sourceBooking,$this->a,
            ['type'=>$type,'amount'=>$amount,'charge_id'=>null,'payment_intent_id'=>null,
                'financial_context'=>$sourceBooking->financial_context+['receipt_ids'=>[$receipt->id]]]);
    }
    $this->actingAs($this->platform);
    foreach ([['page'=>2],['booking_id'=>$booking->id],['from_date'=>'2026-12-06','to_date'=>'2026-12-06'],
        ['amount_min'=>95],['sort'=>'amount','sort_dir'=>'asc','page'=>17]] as $criteria) parityResponse($this->platform,$criteria);
    $matched=parityResponse($this->platform,['booking_id'=>$booking->id]);
    expect($matched['payments']['total'])->toBe(1)->and($matched['summary'][0]['total_sales'])->toBe(100);
    $other=parityResponse($this->platform,['booking_id'=>$secondBooking->id]);
    expect($other['payments']['total'])->toBe(1)->and($other['summary'][0]['total_sales'])->toBe(100);
});

it('preserves receipt timestamps and payment dates in a non UTC application timezone', function () {
    $previous=date_default_timezone_get();
    $configured=config('app.timezone');
    try {
        date_default_timezone_set('Asia/Qatar');
        config(['app.timezone'=>'Asia/Qatar']);
        $payment=parityPayment(parityBooking($this->venue,$this->a),$this->a,[],['platform'=>1000,'venue'=>9000]);
        Payment::withoutTimestamps(fn()=>$payment->forceFill(['created_at'=>'2026-12-05 23:45:12','paid_at'=>'2026-12-06 00:15:00'])->saveQuietly());
        $this->actingAs($this->platform);
        $result=parityResponse($this->platform,['booking_id'=>$payment->booking_id]);
        expect($result['payments']['data'][0]['created_at'])->toBe('2026-12-05T23:45:12+03:00')
            ->and($result['payments']['data'][0]['payment_date'])->toBe('2026-12-06');
    } finally {
        date_default_timezone_set($previous);
        config(['app.timezone'=>$configured]);
    }
});

it('keeps the current batch list mapper aligned with the current payment detail mapper', function () {
    parityModernHistory($this);
    $sources=Payment::with(['booking.venue','booking.listing','booking.user','subscription.program.venue','user','paymentRefund'])
        ->orderBy('id')->get()->keyBy('id');
    $batch=Payment::orderBy('id')->toBase()->get();
    $service=new PaymentReportService;
    $rows=iterator_to_array(\App\Support\PaymentReportBatch::rows($batch,true),false);
    expect($rows)->not->toBeEmpty();
    foreach ($rows as $row) {
        // An expanded allocation/reversal keeps its own source payment. A linked
        // legacy receipt is a display reference, not this mapper's source model.
        $sourceId=(int)($row['source_payment_id'] ?? $row['id']);
        $payment=$sources->get($sourceId);
        expect($payment)->not->toBeNull();
        expect($service->describe($row,$payment))->toBe($row);
    }
});
