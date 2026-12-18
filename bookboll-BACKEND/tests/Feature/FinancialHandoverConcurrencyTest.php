<?php
use App\Console\Commands\VerifyFinancialHandoverPreview;
use App\Models\{Business,Payment,User};
use App\Services\{BusinessWalletLedger,FinancialHandoverAccounting,StripeWalletAvailability};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

beforeEach(function(){
    if(DB::connection()->getDriverName()!=='mysql'||!in_array(DB::connection()->getDatabaseName(),['bookboll_test','bookboll_fee_details_test'],true))$this->markTestSkipped('Requires disposable MariaDB for real process contention.');
    config(['business_wallet.financial_handovers_enabled'=>true,'preview.enabled'=>false]);
    $this->hadTreasury = DB::table('bookboll_treasury_accounts')->where('mode','recorded')->exists();
    $this->owners=[];$this->users=[];
    foreach(['source','target'] as $name){$u=User::factory()->create(['status'=>'active']);$this->users[]=$u->id;$this->owners[$name]=Business::create(['name'=>'QA race '.$name,'username'=>'race-'.Str::lower(Str::random(12)),'owner_id'=>$u->id,'status'=>'active']);}
    $command=new VerifyFinancialHandoverPreview;
    $this->payment=(new ReflectionMethod($command,'receipt'))->invoke($command,$this->owners['source']);
    StripeWalletAvailability::recordBankProof('po_race_'.$this->payment->id,now()->subSecond(),[['id'=>$this->payment->processing_cost['balance_transaction_id'],'source'=>$this->payment->charge_id]]);
    $this->proposal=(new ReflectionMethod($command,'proposal'))->invoke($command,$this->payment,$this->owners['target']);
    $this->ledger=app(BusinessWalletLedger::class);
    $this->source=$this->ledger->wallet($this->owners['source']->id,'AUD');$this->target=$this->ledger->wallet($this->owners['target']->id,'AUD');
    $this->source->update(['auto_payout'=>true,'bank_details'=>['holder'=>'QA test','country'=>'AU','routing'=>'123456','account'=>'12345678']]);
});
afterEach(function(){
    if(!isset($this->proposal))return;
    // These tests commit data for subprocesses to see. Remove their bank proof
    // as well as the wallet rows so later payout checks start with a clean ledger.
    DB::table('stripe_wallet_payouts')->where('payout_id','po_race_'.$this->payment->id)->delete();
    DB::table('stripe_wallet_charges')->where('charge_id',$this->payment->charge_id)->delete();
    $p=$this->proposal;
    DB::table('financial_handover_lots')->where('handover_id',$p->id)->delete();
    DB::table('financial_contract_assignments')->where('contract_id',$p->candidate['contracts'][0]['contract_id'])->delete();
    DB::table('financial_contracts')->where('id',$p->candidate['contracts'][0]['contract_id'])->delete();
    DB::table('venue_financial_handovers')->where('id',$p->id)->delete();DB::table('venue_business_transfers')->where('id',$p->venue_transfer_id)->delete();
    $wallets=[$this->source->id,$this->target->id];
    DB::table('business_wallet_payouts')->whereIn('wallet_id',$wallets)->delete();DB::table('business_wallet_entries')->whereIn('wallet_id',$wallets)->delete();DB::table('business_wallets')->whereIn('id',$wallets)->delete();
    if (!$this->hadTreasury) DB::table('bookboll_treasury_accounts')->where('mode','recorded')->delete();
    Payment::withoutEvents(fn()=>Payment::whereKey($this->payment->id)->delete());
    Business::whereIn('id',array_map(fn($b)=>$b->id,$this->owners))->delete();User::whereIn('id',$this->users)->delete();
});
function contendHandover($t,array $actions):array{
    $start=(string)(microtime(true)+1);$jobs=array_map(fn($action)=>new Process([PHP_BINARY,'-d','display_errors=stderr',base_path('tests/Support/handover-concurrency-worker.php'),(string)$t->proposal->id,$action,$start],base_path(),timeout:20),$actions);
    foreach($jobs as $job)$job->start();$results=[];
    foreach ($jobs as $job) {
        $job->wait();
        $output = $job->getOutput();
        $diagnostics = $job->getErrorOutput().$output;
        expect($job->getExitCode())->toBe(0, $diagnostics);
        $result = json_decode($output, true);
        expect($result['result'] ?? null)->toBeIn(['completed','blocked'], $diagnostics);
        $results[] = $result;
    }
    return $results;
}
it('cannot reserve a provider payout and transfer the same cleared share concurrently',function($actions){
    contendHandover($this,$actions);
    $source=$this->ledger->balances($this->source);$target=$this->ledger->balances($this->target);
    expect($target['available_minor']+$source['awaiting_payout_minor'])->toBe(8700)->and($source['available_minor'])->toBe(0);
})->with([[['activate','payout']],[['payout','activate']]]);
it('serializes a historical handover with a refund without creating spendable money',function($actions){
    contendHandover($this,$actions);
    $source=$this->ledger->balances($this->source);$target=$this->ledger->balances($this->target);
    expect($source['available_minor']+$target['available_minor'])->toBe(-300)
        ->and(max(0,$source['available_minor'])+max(0,$target['available_minor']))->toBe(0);
})->with([[['activate','refund']],[['refund','activate']]]);
it('collapses concurrent replay into one balanced historical transfer',function(){
    $results=contendHandover($this,['activate','activate']);
    expect(array_column($results,'result'))->toBe(['completed','completed'])
        ->and(DB::table('financial_handover_lots')->where('handover_id',$this->proposal->id)->count())->toBe(1)
        ->and($this->ledger->balances($this->target)['available_minor'])->toBe(8700)
        ->and($this->ledger->balances($this->source)['available_minor'])->toBe(0);
});
