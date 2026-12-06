<?php
namespace App\Console\Commands;
use App\Models\{Business,FinancialContract,Payment,User,VenueBusinessTransfer,VenueFinancialHandover};
use App\Services\{BookbollTreasury,BookbollWallet,BusinessWalletLedger,FinancialHandoverAccounting,StripeProcessingFees,StripeWalletAvailability};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB,Http};
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Database-only deployment rehearsal. Never calls Stripe/Wise; every fixture is rolled back. */
class VerifyFinancialHandoverPreview extends Command
{
    protected $signature='preview:verify-financial-handovers';
    protected $description='Verify funded historical handovers, refund attribution and replay using rollback fixtures';
    private int $checks=0;
    private function same($actual,$expected,string $label):void {if($actual!==$expected)throw new \RuntimeException($label.': '.json_encode([$actual,$expected]));$this->checks++;}
    public function handle():int
    {
        if(!config('preview.enabled')||!config('preview.workspace')||config('database.connections.mysql.database')!=='bookboll_preview')return self::FAILURE;
        Http::preventStrayRequests();$level=DB::transactionLevel();$enabled=config('business_wallet.financial_handovers_enabled');
        DB::beginTransaction();config(['business_wallet.financial_handovers_enabled'=>true]);
        try {
            $ledger=app(BusinessWalletLedger::class);$service=app(FinancialHandoverAccounting::class);
            $owners=[];
            foreach(['source','target','paidout'] as $name){
                $u=User::withoutEvents(fn()=>User::create(['name'=>'QA handover '.$name,'email'=>'qa-handover-'.Str::uuid().'@example.com','password'=>bcrypt(Str::random(40)),'status'=>'active']));
                $owners[$name]=Business::withoutEvents(fn()=>Business::create(['name'=>'QA handover '.$name,'username'=>'qa-ho-'.Str::lower(Str::random(12)),'owner_id'=>$u->id,'status'=>'active']));
            }
            $p=$this->receipt($owners['source']);$proposal=$this->proposal($p,$owners['target']);
            $source=$ledger->wallet($owners['source']->id,'AUD');$target=$ledger->wallet($owners['target']->id,'AUD');
            $service->activate($proposal);$service->activate($proposal);
            $this->same($ledger->balances($source)['balance_minor'],0,'Original owner receipt transferred once');
            $this->same($ledger->balances($target)['available_minor'],0,'Pending money cannot be paid out');
            $this->same($ledger->balances($target)['under_process_minor'],8700,'New owner retains exact Stripe hold');
            StripeWalletAvailability::recordBankProof('po_handover_'.$p->id,now()->subSecond(),[['id'=>$p->processing_cost['balance_transaction_id'],'source'=>$p->charge_id]]);
            $this->same($ledger->balances($target)['available_minor'],8700,'Verified clearing releases calculated share');
            $p->forceFill(['processor_adjustment'=>['loss_minor'=>10000],'status'=>'refunded'])->saveQuietly();
            $this->same($ledger->balances($source)['available_minor'],0,'Accepted refund obligation does not debit old owner twice');
            $this->same($ledger->balances($target)['available_minor'],-300,'Accepted owner carries retained processing cost');
            $before=DB::table('business_wallet_entries')->count();$service->synchronize();
            $this->same(DB::table('business_wallet_entries')->count(),$before,'Replayed synchronization has no new postings');
            $this->same($p->fresh()->financial_context['business_id'],$owners['source']->id,'Original payment ownership remains immutable');
            $paid=$this->receipt($owners['paidout']);
            StripeWalletAvailability::recordBankProof('po_handover_'.$paid->id,now()->subSecond(),[['id'=>$paid->processing_cost['balance_transaction_id'],'source'=>$paid->charge_id]]);
            $ledger->entry($ledger->wallet($owners['paidout']->id,'AUD'),'qa-handover-paidout:'.$paid->id,'payout',-8700,now(),['stripe_settlement_required'=>false]);
            $unfunded=$this->proposal($paid,$owners['target']);$blocked=false;
            try{$service->activate($unfunded);}catch(HttpException $e){$blocked=$e->getStatusCode()===409;}
            $this->same($blocked,true,'A previously paid-out share cannot create a new funded credit');
            $this->same(DB::table('financial_handover_lots')->where('handover_id',$unfunded->id)->count(),0,'Blocked handover is atomic');
            $this->info(json_encode(['financial_handovers'=>'passed','assertions'=>$this->checks,'rolled_back'=>true,'external_calls'=>false]));return self::SUCCESS;
        }catch(\Throwable $e){$this->error('Financial handover verification failed: '.$e->getMessage());return self::FAILURE;}
        finally{while(DB::transactionLevel()>$level)DB::rollBack();config(['business_wallet.financial_handovers_enabled'=>$enabled]);}
    }
    private function receipt(Business $business):Payment
    {
        $id=Str::lower(Str::random(20));$member=random_int(100000000,200000000);
        $p=Payment::withoutEvents(fn()=>Payment::forceCreate(['user_id'=>$business->owner_id,'payment_id'=>'QA-HANDOVER-'.$id,'charge_id'=>'ch_handover'.$id,'type'=>'full','source_type'=>'membership','method'=>'online','status'=>'paid','amount'=>100,'currency'=>'AUD','date'=>now(),'paid_at'=>now(),
            'financial_context'=>['wallet_version'=>2,'operator'=>'provider','business_id'=>$business->id,'member_id'=>$member,'channel'=>'marketplace','net_fee_minor'=>1000,'processing_fee_policy'=>StripeProcessingFees::POLICY],
            'processing_cost'=>['status'=>'confirmed','payer'=>'provider','currency'=>'AUD','amount_minor'=>300,'settlement_currency'=>'AUD','settlement_payment_minor'=>10000,'settlement_bookboll_fee_minor'=>1000,'settlement_fee_minor'=>300,'balance_transaction_id'=>'txn_handover'.$id]]));
        $ledger=app(BusinessWalletLedger::class);$wallet=$ledger->wallet($business->id,'AUD');
        foreach(['online_payment'=>10000,'platform_fee'=>-1000,'processing_fee'=>-300] as $type=>$amount)$ledger->entry($wallet,'qa-handover:'.$p->id.':'.$type,$type,$amount,now(),['payment_id'=>$p->id,'stripe_settlement_required'=>true]);
        return $p;
    }
    private function proposal(Payment $p,Business $target):VenueFinancialHandover
    {
        $source=$p->financial_context['business_id'];$snapshot=['business_id'=>$source,'operator'=>'provider'];
        $c=FinancialContract::create(['subject_type'=>'member','subject_id'=>$p->financial_context['member_id'],'original_business_id'=>$source,'original_operator'=>'provider','snapshot'=>$snapshot]);
        $t=VenueBusinessTransfer::create(['reference'=>(string)Str::uuid(),'venue_id'=>0,'from_business_id'=>$source,'to_business_id'=>$target->id,'from_operator'=>'provider','to_operator'=>'provider','actor_id'=>$p->user_id,'status'=>'active','effective_at'=>now()->subMinute(),'scope'=>[],'impact'=>[],'review_version'=>str_repeat('a',64)]);
        $candidate=['contracts'=>[['contract_id'=>$c->id,'expected_version'=>1,'payment_ids'=>[$p->id],'cost_responsibility'=>'assignee','obligations'=>['refunds'=>true,'disputes'=>true,'future_collections'=>false,'arrival_collection'=>'original_business']]],'compensation'=>['amount_minor'=>0,'currency'=>'AUD'],'reviewed_evidence'=>[['contract_id'=>$c->id,'payments'=>[$p->fresh()->getAttributes()]]]];
        $proposal=VenueFinancialHandover::create(['reference'=>(string)Str::uuid(),'venue_transfer_id'=>$t->id,'from_business_id'=>$source,'to_business_id'=>$target->id,'status'=>'approved','candidate'=>$candidate,'review_version'=>hash('sha256',json_encode($candidate)),'created_by'=>$p->user_id,'reviewed_by'=>$p->user_id,'approved_at'=>now()]);
        $candidate['economic_review']=app(FinancialHandoverAccounting::class)->preview($proposal);
        $proposal->update(['candidate'=>$candidate,'review_version'=>hash('sha256',json_encode($candidate))]);return $proposal;
    }
}
