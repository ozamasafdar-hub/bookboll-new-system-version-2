<?php
use App\Models\{Booking,Payment,User,Venue};
use App\Services\ProductionPaymentReconciliation as Runner;
use App\Support\PaymentReleaseGate;
use App\Support\{PaymentReportRules,PaymentReportTotals};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function financialReceiptFixture(string $status='paid',float $amount=100,string $channel='marketplace',string $operator='bookboll'): Payment {
    $user=User::factory()->create();
    $venue=Venue::create(['name'=>'Historical split QA','status'=>'active','maps_url'=>'https://maps.google.com/?q=0,0','currency_override'=>'QAR']);
    $booking=Booking::withoutEvents(fn()=>Booking::create(['user_id'=>$user->id,'venue_id'=>$venue->id,'date'=>'2026-01-01',
        'start_time'=>'10:00','end_time'=>'11:00','subtotal'=>$amount,'total_price'=>$amount,'currency'=>'QAR',
        'payment_method'=>'online_payment','origin'=>'bookboll_web','status'=>$status==='cancelled'?'cancelled':'confirmed','payment_status'=>$status==='paid'?'fully_paid':'pending']));
    $context=['operator'=>$operator,'channel'=>'marketplace','ownership_basis'=>'preview_owner_confirmed_2026_11_10','fee_minor'=>null];
    $booking->forceFill(['financial_context'=>$context,'creation_context'=>['version'=>1,'channel'=>$channel,'actor_kind'=>$channel==='admin'?'staff':'customer']])->saveQuietly();
    return Payment::withoutEvents(fn()=>Payment::create(['booking_id'=>$booking->id,'user_id'=>$user->id,'payment_id'=>'legacy-rate-'.uniqid(),
        'amount'=>$amount,'currency'=>'QAR','method'=>'online','type'=>'full','status'=>$status,'recipient'=>'@bookboll','date'=>'2026-01-01','financial_context'=>$context]));
}


beforeEach(function () {
    $this->runner = new Runner;
    $this->dir = storage_path('framework/testing/reconciliation-'.bin2hex(random_bytes(8)));
    mkdir($this->dir, 0700, true);
    file_put_contents($this->dir.'/openssl.cnf', "[ req ]\ndistinguished_name = req_distinguished_name\n[ req_distinguished_name ]\n");
    $this->key = openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA,'config'=>$this->dir.'/openssl.cnf']);
    file_put_contents($this->dir.'/public.pem', openssl_pkey_get_details($this->key)['key']);
    config(['payment_release.public_key_file'=>$this->dir.'/public.pem']);
    $this->p = financialReceiptFixture();
    DB::table('payments')->where('id',$this->p->id)->update(['created_at'=>'2026-01-01 10:00:00']);
    DB::table('bookings')->where('id',$this->p->booking_id)->update(['created_at'=>'2026-01-01 10:00:00']);
    $this->source = ['identity'=>app(PaymentReleaseGate::class)->identity(),'environment'=>app()->environment(),
        'timezone'=>config('app.timezone'),'policy_version'=>'bookboll-payments-pooled-aud-v2',
        'batch'=>'fixture','as_of'=>'2026-01-02','cutoff'=>'2026-11-04','cohort'=>[[
            'booking_id'=>$this->p->booking_id, 'venue_id'=>$this->p->booking->venue_id,'venue_name'=>'Historical split QA',
            'operator'=>'bookboll','business_id'=>null,'channel'=>'marketplace','references'=>[$this->p->payment_id],
            'rule'=>'P10_MISSING_HISTORICAL_OWN_FEE','evidence_sha256'=>hash('sha256','fixture'),
        ]]];
    $this->plan = $this->runner->plan($this->source);
});

afterEach(function () {
    foreach (glob($this->dir.'/*') as $path) unlink($path);
    rmdir($this->dir);
});

function authorizeReceiptFixture(string $action = 'apply', array $changes = []): array
{
    $payload = json_encode($changes + ['purpose'=>'bookboll.reconciliation.v1','action'=>$action,'identity'=>test()->source['identity'],
        'actor'=>'test-owner','plan_sha256'=>Runner::digest(test()->plan),'issued_at'=>time()-10,'expires_at'=>time()+300,
        'restore_evidence_sha256'=>hash('sha256','test restoration')]);
    openssl_sign($payload,$signature,test()->key,OPENSSL_ALGO_SHA256);
    return ['payload'=>base64_encode($payload),'signature'=>base64_encode($signature)];
}

it('plans without writes, verifies and reverses the exact signed batch once', function () {
    expect($this->plan['exceptions'])->toBe([])
        ->and($this->runner->plan($this->source))->toBe($this->plan)
        ->and(DB::table('payment_reconciliation_log')->count())->toBe(0)
        ->and($this->p->ownedAllocations()->count())->toBe(0);
    $approve = authorizeReceiptFixture();
    $undo = authorizeReceiptFixture('reverse');
    $first = $this->runner->apply($this->plan,$approve);
    expect($this->runner->apply($this->plan,$approve))->toBe($first)
        ->and($this->runner->verify($this->plan))->toBe($first)
        ->and($this->p->ownedAllocations()->orderBy('bucket')->pluck('amount_minor')->all())->toBe([2000,8000]);
    expect(fn () => $this->runner->reverse($this->plan,$approve))->toThrow(RuntimeException::class);
    $reversal = $this->runner->reverse($this->plan,$undo);
    expect($this->runner->reverse($this->plan,$undo))->toBe($reversal)
        ->and($this->runner->verify($this->plan,true))->toBe($reversal)
        ->and($this->p->ownedAllocations()->count())->toBe(0)
        ->and(DB::table('payment_reconciliation_log')->count())->toBe(2);
    expect(fn () => $this->runner->apply($this->plan,$approve))->toThrow(RuntimeException::class);
});

it('rejects forged, expired, foreign and cross-purpose approvals', function () {
    foreach ([[],['purpose'=>'release'],['expires_at'=>time()-1],['identity'=>[]],['plan_sha256'=>str_repeat('f',64)]] as $case) {
        $auth = authorizeReceiptFixture('apply',$case);
        if (!$case) $auth['signature'] = base64_encode('not signed');
        expect(fn () => $this->runner->apply($this->plan,$auth))->toThrow(RuntimeException::class);
    }
    expect($this->p->ownedAllocations()->count())->toBe(0);
});

it('refuses edited projections even with a valid signature and detects changed siblings', function () {
    $original = $this->plan;
    $this->plan['operations'][0]['after']['payments'][0]['amount'] = '200.00';
    $auth = authorizeReceiptFixture();
    expect(fn () => $this->runner->apply($this->plan,$auth))->toThrow(RuntimeException::class,'Plan drift');
    $this->plan = $original;
    DB::table('venues')->where('id',$this->p->booking->venue_id)->update(['name'=>'New operator']);
    expect(fn () => $this->runner->apply($this->plan,authorizeReceiptFixture()))->toThrow(RuntimeException::class,'Plan drift');
    expect(DB::table('payment_reconciliation_log')->count())->toBe(0);
});

it('leaves subsequent changes intact on reversal conflict', function () {
    $this->runner->apply($this->plan,authorizeReceiptFixture());
    $this->p->ownedAllocations()->update(['basis'=>'changed']);
    expect(fn () => $this->runner->reverse($this->plan,authorizeReceiptFixture('reverse')))->toThrow(RuntimeException::class);
    expect($this->p->ownedAllocations()->where('basis','changed')->count())->toBe(2);
});

it('keeps saved quotes and conflicting historical references out of the fallback', function () {
    DB::table('bookings')->where('id',$this->p->booking_id)->update(['commission_fee_minor'=>100]);
    expect($this->runner->plan($this->source)['exceptions'])->toHaveCount(1);
    $this->source['cohort'][0]['references'] = [];
    expect($this->runner->plan($this->source)['exceptions'][0]['reason'])->toContain('sibling');
});

it('emits an exclusive private CLI plan and rejects missing approval', function () {
    file_put_contents($this->dir.'/input',json_encode($this->source));
    $args = ['action'=>'plan','input'=>$this->dir.'/input','--output'=>$this->dir.'/plan'];
    $this->artisan('payments:reconcile-history',$args)->assertSuccessful();
    expect(hash_file('sha256',$this->dir.'/plan'))->toBe(Runner::digest($this->plan));
    $this->artisan('payments:reconcile-history',['action'=>'apply','input'=>$this->dir.'/plan'])->assertFailed();
});

it('keeps a manual receipt unpaid and restores its context on rollback', function () {
    $this->source['cohort'][0] = array_replace($this->source['cohort'][0], [
        'rule'=>'P05_MANUAL_ZERO_FEE','channel'=>'admin','actor_id'=>User::factory()->create()->id,
    ]);
    DB::table('bookings')->where('id',$this->p->booking_id)->update(['creation_context'=>null]);
    DB::table('payments')->where('id',$this->p->id)->update(['status'=>'pending']);
    $this->plan = $this->runner->plan($this->source);
    expect($this->plan['exceptions'])->toBe([]);
    $this->runner->apply($this->plan,authorizeReceiptFixture());
    expect($this->p->fresh()->status)->toBe('pending')
        ->and($this->p->ownedAllocations()->pluck('bucket')->all())->toBe(['venue']);
    $this->runner->reverse($this->plan,authorizeReceiptFixture('reverse'));
    expect($this->p->booking->fresh()->creation_context)->toBeNull();
});

it('refuses operator conflict, unsupported cash and non-exact retained deposits', function () {
    foreach (['P09_PROVIDER_DIRECT_CASH_ASSERTION','P12_EXACT_RETAINED_DEPOSITS','unknown'] as $rule) {
        $this->source['cohort'][0]['rule'] = $rule;
        $this->source['cohort'][0]['target'] = $this->p->payment_id;
        expect($this->runner->plan($this->source)['exceptions'])->toHaveCount(1);
    }
});

it('detects changed receipt totals and additional siblings after signing', function () {
    $auth = authorizeReceiptFixture();
    $p = $this->p->replicate();
    $p->payment_id = 'new-sibling';
    $p->saveQuietly();
    expect(fn () => $this->runner->apply($this->plan,$auth))->toThrow(RuntimeException::class,'Plan drift');
    expect($this->p->ownedAllocations()->count())->toBe(0);
});

it('refuses different restoration evidence on retry or reversal', function () {
    $this->runner->apply($this->plan, authorizeReceiptFixture());
    foreach (['apply','reverse'] as $action) {
        $other = authorizeReceiptFixture($action, ['restore_evidence_sha256'=>hash('sha256','different backup')]);
        expect(fn () => $this->runner->$action($this->plan, $other))->toThrow(RuntimeException::class, 'Restore evidence changed');
    }
    expect(DB::table('payment_reconciliation_log')->count())->toBe(1);
});

it('checks the original audit trail even after a completed reversal', function () {
    $this->runner->apply($this->plan, authorizeReceiptFixture());
    $this->runner->reverse($this->plan, authorizeReceiptFixture('reverse'));
    $entry = DB::table('payment_reconciliation_log')->where('action','apply');
    $receipt = json_decode($entry->value('receipt'), true);
    $receipt['from']['payments'][0]['amount'] = '200.00';
    $entry->update(['receipt'=>json_encode($receipt)]);
    expect(fn () => $this->runner->verify($this->plan, true))->toThrow(RuntimeException::class, 'Changed apply evidence');
});

it('keeps partial batches from committing when a later checkpoint fails', function () {
    $other = financialReceiptFixture();
    DB::table('payments')->where('id',$other->id)->update(['created_at'=>'2026-01-01 10:00:00']);
    DB::table('bookings')->where('id',$other->booking_id)->update(['created_at'=>'2026-01-01 10:00:00']);
    $this->source['cohort'][] = array_replace($this->source['cohort'][0], [
        'booking_id'=>$other->booking_id,'venue_id'=>$other->booking->venue_id,'references'=>[$other->payment_id],
    ]);
    $this->plan = $this->runner->plan($this->source);
    expect($this->plan['operations'])->toHaveCount(2);
    $fail = true;
    DB::connection()->beforeExecuting(function ($sql, $bindings) use (&$fail, $other) {
        if ($fail && str_starts_with($sql, 'insert into `payment_reconciliation_log`') && $bindings[1] === $other->booking_id) {
            $fail = false;
            throw new RuntimeException('Interrupted second checkpoint');
        }
    });
    $signed = authorizeReceiptFixture();
    expect(fn () => $this->runner->apply($this->plan,$signed))->toThrow(RuntimeException::class, 'Interrupted second checkpoint');
    expect(DB::table('payment_reconciliation_log')->count())->toBe(0)
        ->and($this->p->ownedAllocations()->count())->toBe(0)
        ->and($other->ownedAllocations()->count())->toBe(0);
    expect($this->runner->apply($this->plan,$signed)['bookings'])->toBe(2);
    expect($this->runner->reverse($this->plan,authorizeReceiptFixture('reverse'))['bookings'])->toBe(2);
});
