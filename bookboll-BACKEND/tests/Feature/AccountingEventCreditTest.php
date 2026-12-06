<?php

use App\Services\Accounting\{Journal,CapturePosting,RefundPosting,DisputePosting,BookingCreditPosting,PayoutPosting};
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:']); DB::purge('sqlite');
    (require database_path('migrations/2026_12_06_130000_create_accounting_shadow_journal.php'))->up();
    $this->journal = new Journal; $this->scope = $this->journal->scope('testing','bookboll','acct_event');
    $this->movement = ['id'=>'txn_event','charge_id'=>'ch_event','currency'=>'AUD','location'=>'stripe:acct_event',
        'gross_minor'=>10000,'fee_minor'=>300,'net_minor'=>9700,'occurred_at'=>'2026-12-01T00:00:00Z'];
    $this->receipt = ['id'=>'payment:1','operator'=>'event_host','host_customer_id'=>52,'fee_payer'=>'bookboll',
        'gross_minor'=>10000,'company_minor'=>2000,'processing_minor'=>300,'original_currency'=>'QAR','original_gross_minor'=>25000];
    $this->capture = (new CapturePosting($this->journal))->post($this->scope,$this->movement,[$this->receipt]);
});
afterEach(fn()=>DB::disconnect('sqlite'));

function eventCreditBalance($t, string $account, string $owner = 'customer:52'): int {
    return $t->journal->balance($t->scope,$account,$owner,'AUD');
}

it('allocates host credit separately from provider money and protects it from withdrawals', function () {
    expect(eventCreditBalance($this,'L_CUSTOMER_CREDIT'))->toBe(-8000)
        ->and(eventCreditBalance($this,'L_COMPANY_DEFERRED','company'))->toBe(-2000)
        ->and(eventCreditBalance($this,'E_PROCESSING','company'))->toBe(300)
        ->and(eventCreditBalance($this,'L_PROVIDER_PENDING','provider:52'))->toBe(0);
    $method = new ReflectionMethod(PayoutPosting::class,'claims');
    expect($method->invoke(new PayoutPosting($this->journal),$this->scope))->toBe(['all'=>8000,'reserved'=>8000]);
});

it('refunds the online principal while leaving all processing and FX costs with Bookboll', function () {
    $refund = new RefundPosting($this->journal);
    $request = ['id'=>'re_event','capture_event_id'=>$this->capture,'receipt_id'=>'payment:1','original_minor'=>25000,'company_minor'=>2000,
        'actor'=>'superadmin:1','reason'=>'Host cancelled','occurred_at'=>'2026-12-02T00:00:00Z'];
    $id=$refund->authorize($this->scope,$request); expect($refund->authorize($this->scope,$request))->toBe($id);
    $refund->settle($this->scope,'re_event',['status'=>'succeeded','currency'=>'AUD','charge_id'=>'ch_event','original_minor'=>25000,
        'principal_minor'=>10050,'fee_minor'=>25,'balance_transaction_id'=>'txn_refund','cash_account'=>'A_STRIPE_AVAILABLE','occurred_at'=>'2026-12-02T00:01:00Z']);
    expect(eventCreditBalance($this,'L_CUSTOMER_CREDIT'))->toBe(0)->and(eventCreditBalance($this,'D_CUSTOMER_CREDIT'))->toBe(0)
        ->and(eventCreditBalance($this,'E_PROCESSING','company'))->toBe(325)->and(eventCreditBalance($this,'E_FX','company'))->toBe(50)
        ->and(DB::table('accounting_debts')->count())->toBe(0);
});

it('holds disputed host credit and restores it only when principal returns', function () {
    $dispute = new DisputePosting($this->journal);
    $movement = ['id'=>'dp_event','charge_id'=>'ch_event','currency'=>'AUD','principal_minor'=>10000,'original_minor'=>25000,
        'balance_transaction_id'=>'txn_dispute','occurred_at'=>'2026-12-02T00:00:00Z'];
    $dispute->withdraw($this->scope,$this->capture,'payment:1',$movement);
    expect(eventCreditBalance($this,'L_CUSTOMER_CREDIT'))->toBe(0)->and(eventCreditBalance($this,'L_CUSTOMER_CREDIT_DISPUTE'))->toBe(-8000);
    $dispute->returnPrincipal($this->scope,'dp_event',['status'=>'won','currency'=>'AUD','amount_minor'=>10000,'balance_transaction_id'=>'txn_return','occurred_at'=>'2026-12-03T00:00:00Z']);
    expect(eventCreditBalance($this,'L_CUSTOMER_CREDIT'))->toBe(-8000)->and(eventCreditBalance($this,'L_CUSTOMER_CREDIT_DISPUTE'))->toBe(0)
        ->and(eventCreditBalance($this,'L_PROVIDER_PENDING','provider:52'))->toBe(0);
});

it('reallocates banked credit without adding cash and returns exact original allocations', function () {
    $posting = new BookingCreditPosting($this->journal);
    $use = ['id'=>'booking-credit:1','capture_event_id'=>$this->capture,'source_receipt_id'=>'payment:1','target_receipt_id'=>'payment:2',
        'currency'=>'AUD','amount_minor'=>4000,'company_minor'=>400,'operator'=>'provider','business_id'=>17,'occurred_at'=>'2026-12-03T00:00:00Z'];
    expect(fn()=>$posting->spend($this->scope,$use))->toThrow(DomainException::class,'confirmed in Wise');
    $this->journal->evidence($this->scope,'banked:txn_event',['payout_id'=>'po_event']);
    $id=$posting->spend($this->scope,$use); expect($posting->spend($this->scope,$use))->toBe($id);
    expect(eventCreditBalance($this,'L_CUSTOMER_CREDIT'))->toBe(-4000)
        ->and(eventCreditBalance($this,'L_PROVIDER_AVAILABLE','provider:17'))->toBe(-3600)
        ->and(eventCreditBalance($this,'A_STRIPE_PENDING','treasury'))->toBe(9700);
    $posting->returnCredit($this->scope,$use['id'],['state'=>'returned','occurred_at'=>'2026-12-04T00:00:00Z']);
    expect(eventCreditBalance($this,'L_CUSTOMER_CREDIT'))->toBe(-8000)->and(eventCreditBalance($this,'L_PROVIDER_AVAILABLE','provider:17'))->toBe(0)
        ->and(eventCreditBalance($this,'L_COMPANY_DEFERRED','company'))->toBe(-2000);
});

it('records spent credit recovery as customer debt when the original event payment is lost', function () {
    $this->journal->evidence($this->scope,'banked:txn_event',['payout_id'=>'po_event']);
    (new BookingCreditPosting($this->journal))->spend($this->scope,['id'=>'booking-credit:1','capture_event_id'=>$this->capture,'source_receipt_id'=>'payment:1',
        'currency'=>'AUD','amount_minor'=>8000,'company_minor'=>8000,'operator'=>'bookboll','occurred_at'=>'2026-12-03T00:00:00Z']);
    $dispute = new DisputePosting($this->journal);
    $dispute->withdraw($this->scope,$this->capture,'payment:1',['id'=>'dp_event','charge_id'=>'ch_event','currency'=>'AUD','principal_minor'=>10000,
        'original_minor'=>25000,'balance_transaction_id'=>'txn_dispute','occurred_at'=>'2026-12-04T00:00:00Z']);
    $dispute->lose($this->scope,'dp_event',['status'=>'lost','external_reference'=>'dp_event','occurred_at'=>'2026-12-05T00:00:00Z']);
    expect(eventCreditBalance($this,'D_CUSTOMER_CREDIT'))->toBe(8000)->and(eventCreditBalance($this,'L_CUSTOMER_CREDIT_DISPUTE'))->toBe(0)
        ->and(eventCreditBalance($this,'D_PROVIDER','provider:52'))->toBe(0)->and(DB::table('accounting_debts')->count())->toBe(0);
});
it('does not restore spendable credit against an unpaid provider debt', function () {
    $this->journal->evidence($this->scope,'banked:txn_event',['payout_id'=>'po_event']);
    $posting=new BookingCreditPosting($this->journal);
    $use=['id'=>'booking-credit:paid','capture_event_id'=>$this->capture,'source_receipt_id'=>'payment:1','currency'=>'AUD','amount_minor'=>4000,'company_minor'=>400,'operator'=>'provider','business_id'=>17,'occurred_at'=>'2026-12-03T00:00:00Z'];
    $posting->spend($this->scope,$use);
    $this->journal->post($this->scope,['movement_id'=>'test-reservation','allocation_id'=>'provider:17','purpose'=>'payout_reservation','actor'=>'test','reason'=>'Provider payout reserved','occurred_at'=>'2026-12-03T00:01:00Z','source'=>[]],[
        ['account'=>'L_PROVIDER_AVAILABLE','owner'=>'provider:17','currency'=>'AUD','location'=>'credit:banked','side'=>'debit','amount_minor'=>3600],
        ['account'=>'L_PROVIDER_PAYOUT','owner'=>'provider:17','currency'=>'AUD','location'=>'credit:banked','side'=>'credit','amount_minor'=>3600],
    ]);
    expect(fn()=>$posting->returnCredit($this->scope,$use['id'],['state'=>'returned','occurred_at'=>'2026-12-04T00:00:00Z']))->toThrow(DomainException::class,'debt recovery');
    expect(eventCreditBalance($this,'L_CUSTOMER_CREDIT'))->toBe(-4000);
});
