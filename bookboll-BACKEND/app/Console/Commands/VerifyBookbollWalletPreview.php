<?php
namespace App\Console\Commands;
use App\Models\{Payment,User,BookbollTreasuryEntry};
use App\Services\{BookbollWallet,BookbollTreasury,StripeWalletAvailability,StripeProcessingFees};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB,Http};
use Illuminate\Support\Str;

/** Deployment verification only: no external API calls, every write rolls back. */
class VerifyBookbollWalletPreview extends Command
{
    protected $signature='preview:verify-bookboll-wallet';
    protected $description='Verify company ownership, clearing, refunds and payout accounting using rollback fixtures';
    public function handle(): int
    {
        if (!config('preview.workspace') || config('database.connections.mysql.database')!=='bookboll_preview') return self::FAILURE;
        Http::preventStrayRequests();$level=DB::transactionLevel();DB::beginTransaction();$checks=0;
        $same=function($a,$b,$label)use(&$checks){if($a!==$b)throw new \RuntimeException($label.': '.json_encode([$a,$b]));$checks++;};
        try {
            $actor=User::withoutEvents(fn()=>User::create(['name'=>'QA company rollback','email'=>'qa-company-'.Str::uuid().'@example.com','password'=>bcrypt(Str::random(40)),'status'=>'active']));
            $wallet=app(BookbollWallet::class);$treasury=app(BookbollTreasury::class);$account=$treasury->account('recorded');
            $base=$wallet->balances($account);$expected=0;$payments=collect();
            foreach(['marketplace','site','admin'] as $channel)foreach(['booking','membership','hosted_game'] as $source)foreach(['provider','bookboll'] as $operator){
                if($source==='hosted_game' && $operator==='provider')continue;
                $id=Str::lower(Str::random(20));$payer=$operator==='provider'?'provider':'bookboll';
                $p=Payment::withoutEvents(fn()=>Payment::forceCreate(['user_id'=>$actor->id,'payment_id'=>'QA-COMPANY-'.$id,'charge_id'=>'ch_qacompany'.$id,
                    'amount'=>100,'currency'=>'AUD','method'=>'online','type'=>$source==='hosted_game'?'commission':'full','source_type'=>$source,'status'=>'paid','date'=>now(),'paid_at'=>now(),
                    'financial_context'=>['operator'=>$operator,'channel'=>$channel,'processing_fee_policy'=>StripeProcessingFees::POLICY],
                    'processing_cost'=>['status'=>'confirmed','settlement_currency'=>'AUD','settlement_payment_minor'=>10000,'settlement_bookboll_fee_minor'=>1000,'settlement_fee_minor'=>300,'payer'=>$payer,'balance_transaction_id'=>'txn_qacompany'.$id]]));
                $row=$wallet->receipt($p);$net=$operator==='provider'?1000:9700;
                $same($row['amount_minor'],$net,'Ownership '.$source.' '.$operator.' '.$channel);$same($row['available_minor'],0,'No release without evidence');
                $payments->push($p);$expected+=$net;
            }
            $same($wallet->balances($account)['under_process_minor']-$base['under_process_minor'],$expected,'Only calculated shares enter processing');
            $po='po_qacompany'.Str::lower(Str::random(20));
            StripeWalletAvailability::recordBankProof($po,now(),$payments->map(fn($p)=>['id'=>$p->processing_cost['balance_transaction_id'],'source'=>$p->charge_id]));
            $same($wallet->balances($account)['cash_minor']-$base['cash_minor'],$expected,'Pooled clearing preserves ownership');
            $same($wallet->balances($account)['under_process_minor'],$base['under_process_minor'],'Cleared processing released');
            $p=$payments->firstWhere('financial_context.operator','bookboll');
            foreach([2500,5000,10000] as $loss){
                $p->forceFill(['processor_adjustment'=>['loss_minor'=>$loss]])->saveQuietly();
                $same($wallet->receipt($p)['amount_minor'],9700-$loss,'Partial and full reversal');
            }
            $p->forceFill(['processor_adjustment'=>null])->saveQuietly();
            $same($wallet->receipt($p)['available_minor'],9700,'Won dispute restores original net');
            DB::table('stripe_wallet_payouts')->where('payout_id',$po)->update(['status'=>'failed']);
            $same($wallet->balances($account)['cash_minor'],$base['cash_minor'],'Failed payout reholds all shares');
            DB::table('stripe_wallet_payouts')->where('payout_id',$po)->update(['status'=>'paid']);
            $account->entries()->create(['event_key'=>'qa-company-fee:'.Str::uuid(),'payment_id'=>$p->id,'type'=>'stripe_dispute_fee','amount_minor'=>-2500,'description'=>'QA rollback dispute fee']);
            $same($wallet->balances($account)['cash_minor']-$base['cash_minor'],$expected-2500,'Company dispute expense');
            $t=$treasury->quote($treasury->startSimulation(),1000,$actor->id,'QA rollback only');
            $t->update(['account_id'=>$account->id,'status'=>'processing']);
            $same($wallet->balances($account)['reserved_minor']-$base['reserved_minor'],1200,'Manual transfer reservation');
            $treasury->transition($t,'sent');$treasury->transition($t,'sent');
            $same($wallet->balances($account)['cash_minor']-$base['cash_minor'],$expected-3700,'Single transfer principal and fee');
            $same($wallet->balances($account)['reserved_minor'],$base['reserved_minor'],'Sent transfer releases reservation only');
            $treasury->transition($t,'bounced_back');$treasury->transition($t,'refunded',1000);$treasury->transition($t,'refunded',1000);
            $same($wallet->balances($account)['cash_minor']-$base['cash_minor'],$expected-2700,'Return credits confirmed principal once, fee retained');
            $same($account->entries()->where('transfer_id',$t->id)->count(),3,'Immutable transfer history');
            $this->info(json_encode(['bookboll_wallet'=>'passed','assertions'=>$checks,'environment'=>'Railway preview','rolled_back'=>true,'external_calls'=>false]));
            return self::SUCCESS;
        } catch(\Throwable $e){$this->error('Company wallet verification failed: '.$e->getMessage());return self::FAILURE;}
        finally{while(DB::transactionLevel()>$level)DB::rollBack();}
    }
}
