<?php
namespace App\Services;

use App\Models\{BookbollTreasuryAccount,Business,BusinessWallet,FinancialContract,FinancialContractAssignment,Payment,VenueBusinessTransfer,VenueFinancialHandover};
use App\Support\MembershipContractOwner;
use Illuminate\Support\Facades\{DB,Schema};

/** Conserved, backed transfers of selected historical economic rights. Future responsibility is assigned separately. */
final class FinancialHandoverAccounting
{
    private static bool $syncing=false;

    /** First query in a financial transaction: no snapshot may precede this common row lock. */
    public function lockPayoutOwner(): void
    {
        // A locking read on an absent mode can give both first-time writers
        // gap locks. Acquire the unique key atomically, including on first use.
        // Query builder avoids changing timestamps or balances on a match.
        DB::table('bookboll_treasury_accounts')->upsert([
            'mode'=>'recorded', 'currency'=>'AUD', 'created_at'=>now(), 'updated_at'=>now(),
        ], ['mode'], ['mode']);
        BookbollTreasuryAccount::where('mode', 'recorded')->lockForUpdate()->firstOrFail();
    }

    public function preview(VenueFinancialHandover $proposal): array
    {
        $rows=[];
        foreach($proposal->candidate['contracts'] as $selection){
            foreach(Payment::whereIn('id',$selection['payment_ids'])->orderBy('id')->get() as $payment){
                abort_unless($payment->method==='online' && ($payment->financial_context['wallet_version']??0)===2
                    && ($payment->processing_cost['status']??'')==='confirmed' && ($payment->processing_cost['settlement_currency']??'')==='AUD',409,'Unverified and offline receipt lots need separate reconciliation.');
                $values=$this->amounts(['source_business_id'=>$proposal->from_business_id,'cost_responsibility'=>$selection['cost_responsibility']],$payment,false);
                $rows[]=['payment_id'=>$payment->id,'target_minor'=>$values['target'],'available_minor'=>$values['available'],
                    'held_minor'=>$values['held'],'cash_backing_minor'=>$values['backing']];
            }
        }
        return ['currency'=>'AUD','source_available_minor'=>$this->available($proposal->from_business_id),
            'required_cleared_minor'=>array_sum(array_column($rows,'available_minor'))+array_sum(array_column($rows,'cash_backing_minor')),
            'rows'=>$rows,'fingerprint'=>hash('sha256',json_encode($rows))];
    }

    public function activate(VenueFinancialHandover $proposal): array
    {
        abort_unless(config('business_wallet.financial_handovers_enabled',false),409,'Financial handovers await policy acceptance and controlled release verification.');
        $this->synchronize($proposal->from_business_id,$proposal->from_business_id===null);
        $this->synchronize($proposal->to_business_id,$proposal->to_business_id===null);
        return DB::transaction(function()use($proposal){
            $p=VenueFinancialHandover::whereKey($proposal->id)->lockForUpdate()->firstOrFail();
            if($p->status==='active') return ['status'=>'active','handover_id'=>$p->id,'lot_ids'=>DB::table('financial_handover_lots')->where('handover_id',$p->id)->pluck('id')->all()];
            abort_unless($p->status==='approved' && $p->approved_at && $p->reviewed_by,409,'The exact financial handover must be approved.');
            abort_unless(hash_equals($p->review_version,hash('sha256',json_encode($p->candidate))),409,'The reviewed financial handover changed.');
            abort_unless((int)($p->candidate['compensation']['amount_minor']??0)===0,409,'Separate compensation needs verified funding before this handover.');
            $transfer=VenueBusinessTransfer::whereKey($p->venue_transfer_id)->lockForUpdate()->firstOrFail();
            abort_unless($transfer->status==='active' && $transfer->effective_at<=now(),409,'The operational venue transfer must be active first.');
            $this->lockOwners($p->from_business_id,$p->to_business_id);
            self::$syncing=true;
            try {
                $economic=$this->preview($p);
                abort_unless(isset($p->candidate['economic_review']['fingerprint'])
                    && hash_equals($p->candidate['economic_review']['fingerprint'],$economic['fingerprint']),409,'Settlement amounts or clearing status changed. Review the updated handover amounts.');
                $lots=[];$contracts=[];$actualRows=[];$required=0;
                foreach($p->candidate['contracts'] as $selection){
                    $contract=FinancialContract::whereKey($selection['contract_id'])->lockForUpdate()->firstOrFail();
                    $owner=MembershipContractOwner::effective($contract);
                    abort_unless((int)$owner['ownership_version']===(int)$selection['expected_version'] && (int)($contract->original_business_id??0)===(int)$p->from_business_id,409,'Contract responsibility or original financial ownership changed. Review a fresh proposal.');
                    abort_unless(!empty($selection['obligations']['refunds'])&&!empty($selection['obligations']['disputes']),422,'Selected earnings must include their refund and dispute obligations.');
                    $payments=Payment::whereIn('id',$selection['payment_ids'])->orderBy('id')->lockForUpdate()->get();
                    $review=collect($p->candidate['reviewed_evidence'])->firstWhere('contract_id',$contract->id);
                    abort_unless($review && hash_equals(hash('sha256',json_encode($payments->map->getAttributes()->all())),hash('sha256',json_encode($review['payments']))),409,'A selected payment changed since review.');
                    foreach($payments as $payment){
                        abort_unless(!DB::table('financial_handover_lots')->where('payment_id',$payment->id)->exists(),409,'This receipt already belongs to an earlier financial handover.');
                        abort_unless($payment->method==='online' && ($payment->financial_context['wallet_version']??0)===2
                            && ($payment->processing_cost['status']??'')==='confirmed' && ($payment->processing_cost['settlement_currency']??'')==='AUD',409,'Only verified AUD online receipt lots can move. Unverified and offline obligations remain for review.');
                        $lot=['handover_id'=>$p->id,'contract_id'=>$contract->id,'payment_id'=>$payment->id,
                            'source_business_id'=>$p->from_business_id,'target_business_id'=>$p->to_business_id,
                            'cost_responsibility'=>$selection['cost_responsibility'],'currency'=>'AUD'];
                        $amounts=$this->amounts($lot,$payment);
                        abort_unless($amounts['target']>=0,409,'Existing debt cannot become a funded credit. Reconcile this contract before transfer.');
                        $required+=$amounts['available']+$amounts['backing'];
                        $actualRows[]=['payment_id'=>$payment->id,'target_minor'=>$amounts['target'],'available_minor'=>$amounts['available'],
                            'held_minor'=>$amounts['held'],'cash_backing_minor'=>$amounts['backing']];
                        $lots[]=[$lot,$payment,$amounts];
                    }
                    if(!empty($selection['obligations']['future_collections'])) $contracts[]=[$contract,$selection,$owner];
                }
                abort_unless(hash_equals($p->candidate['economic_review']['fingerprint'],hash('sha256',json_encode($actualRows))),409,'The wallet lots changed during reconciliation. Review the updated amounts.');
                $available=$this->available($p->from_business_id);
                $owed=$p->from_business_id && \App\Models\BusinessWalletDebt::where('business_id',$p->from_business_id)
                    ->whereNull('voided_at')->whereNull('conversion->collected_at')->exists();
                abort_unless($available>=0 && !$owed,409,'Recover the original owner’s outstanding balance and system-fee debts before moving these earnings.');
                abort_unless($required<=$available,409,'The original owner does not have enough cleared, unreserved money. Paid-out or owed amounts cannot fund the receiving wallet.');
                $ids=[];
                foreach($lots as [$lot,$payment,$amounts]){
                    $lot['evidence']=json_encode(['review_version'=>$p->review_version,'reviewed_by'=>$p->reviewed_by,'original_amounts'=>$amounts,'original_payment'=>$payment->getAttributes()]);
                    $lot['created_at']=now();$lot['updated_at']=now();
                    $id=DB::table('financial_handover_lots')->insertGetId($lot);$ids[]=$id;
                    $this->post((array)DB::table('financial_handover_lots')->find($id),$amounts);
                }
                foreach($contracts as [$contract,$selection,$owner]) FinancialContractAssignment::create([
                    'contract_id'=>$contract->id,'version'=>(int)$owner['ownership_version']+1,'business_id'=>$p->to_business_id,
                    'operator'=>$p->to_business_id?'provider':'bookboll','effective_at'=>now(),'handover_id'=>$p->id,
                    'terms'=>['scope'=>'financial_handover','financial_snapshot'=>$owner,'obligations'=>$selection['obligations'],
                        'cost_responsibility'=>$selection['cost_responsibility'],'review_version'=>$p->review_version],'created_at'=>now()]);
                $p->update(['status'=>'active','activated_at'=>now(),'error'=>null]);
                return ['status'=>'active','handover_id'=>$p->id,'lot_ids'=>$ids,'backed_cash_minor'=>$required,'currency'=>'AUD'];
            } finally {self::$syncing=false;}
        },3);
    }

    /** Run before wallet balance/payout reads so subsequent reversals follow the accepted obligations. */
    public function synchronize(?int $businessId=null,bool $companyOnly=false): void
    {
        if(self::$syncing || !Schema::hasTable('financial_handover_lots')) return;
        self::$syncing=true;
        try {
            $query=DB::table('financial_handover_lots');
            if($businessId!==null) $query->where(fn($q)=>$q->where('source_business_id',$businessId)->orWhere('target_business_id',$businessId));
            elseif($companyOnly) $query->where(fn($q)=>$q->whereNull('source_business_id')->orWhereNull('target_business_id'));
            foreach($query->orderBy('id')->pluck('id') as $id) {
                $identity=DB::table('financial_handover_lots')->find($id);
                DB::transaction(function()use($id,$identity){
                $this->lockOwners($identity->source_business_id,$identity->target_business_id);
                $lot=(array)DB::table('financial_handover_lots')->where('id',$id)->lockForUpdate()->first();
                $payment=Payment::whereKey($lot['payment_id'])->lockForUpdate()->firstOrFail();
                $this->post($lot,$this->amounts($lot,$payment));
                },3);
            }
        } finally {self::$syncing=false;}
    }

    private function lockOwners(?int $source,?int $target): void
    {
        $this->lockPayoutOwner();
        $ids=array_values(array_unique(array_filter([$source,$target])));sort($ids);
        Business::whereIn('id',$ids)->orderBy('id')->lockForUpdate()->get();
        foreach($ids as $id) app(BusinessWalletLedger::class)->wallet($id,'AUD');
        BusinessWallet::whereIn('business_id',$ids)->where('currency','AUD')->orderBy('id')->lockForUpdate()->get();
    }

    private function available(?int $business): int
    {
        if($business) return app(BusinessWalletLedger::class)->balances(app(BusinessWalletLedger::class)->wallet($business,'AUD'))['available_minor'];
        $balance=app(BookbollWallet::class)->balances(app(BookbollTreasury::class)->account('recorded'));
        return $balance['operating_minor']+$balance['negative_minor'];
    }

    private function amounts(array $lot,Payment $p,bool $synchronize=true): array
    {
        $state=app(StripeWalletAvailability::class)->paymentStates([$p->id])[$p->id]??[];
        $released=!empty($state['released_at']) && ($state['balance_transaction_id']??null)===($p->processing_cost['balance_transaction_id']??null);
        if($lot['source_business_id']){
            abort_unless((int)($p->financial_context['business_id']??0)===(int)$lot['source_business_id'],409,'The receipt owner does not match the selected lot.');
            if($synchronize){
                if($p->source_type==='membership') app(MembershipWalletLedger::class)->sync($p);
                else app(SettlementWalletLedger::class)->sync($p);
            }
            $wallet=app(BusinessWalletLedger::class)->wallet($lot['source_business_id'],'AUD');
            abort_unless($wallet->entries()->where('payment_id',$p->id)->where('type','online_payment')->exists(),409,'The original provider receipt has not been posted to its wallet.');
            $query=$wallet->entries()->where('payment_id',$p->id)->whereNotIn('type',['contract_transfer','contract_backing']);
            $net=(int)(clone $query)->sum('amount_minor');
            $costs=(int)(clone $query)->whereIn('type',['processing_fee','dispute_fee','stripe_fx_adjustment'])->sum('amount_minor');
            $held=(int)(clone $query)->processingAt(now())->sum('amount_minor');
        }else{
            abort_unless(($p->financial_context['operator']??'')==='bookboll',409,'The receipt is not a Bookboll-owned contract.');
            $receipt=app(BookbollWallet::class)->receipt($p,$state);
            abort_unless($receipt['amount_minor']!==null,409,'The selected company receipt needs settlement evidence.');
            $disputes=(int)app(BookbollTreasury::class)->account('recorded')->entries()->where('payment_id',$p->id)->where('type','stripe_dispute_fee')->sum('amount_minor');
            $net=(int)$receipt['amount_minor']+$disputes;
            $costs=-(int)$receipt['bookboll_processing_minor']+(int)$receipt['fx_adjustment_minor']+$disputes;
            $held=(int)$receipt['under_process_minor'];
        }
        // Bookboll-paid processing costs always remain Bookboll's costs, even for a transferred owned venue.
        $retainCosts=$lot['cost_responsibility']==='original_party'||!$lot['source_business_id'];
        $target=$net-($retainCosts?$costs:0);
        $available=$released||$target<0?$target:0;$pending=$target-$available;
        return ['target'=>$target,'available'=>$available,'held'=>$pending,'backing'=>max(0,$pending-max(0,$held))];
    }

    private function post(array $lot,array $amounts): void
    {
        $revision=(int)$lot['revision']+1;$changed=false;
        foreach(['available'=>$amounts['available'],'held'=>$amounts['held']] as $component=>$target){
            $changed=$this->target($lot,'target',$component,$target,$revision)||$changed;
            $changed=$this->target($lot,'source',$component,-$target,$revision)||$changed;
        }
        // Cash backing for a pending gross entitlement is reserved by a same-owner reclassification, not a loan.
        $changed=$this->target($lot,'source','backing_available',-$amounts['backing'],$revision)||$changed;
        $changed=$this->target($lot,'source','backing_held',$amounts['backing'],$revision)||$changed;
        if($changed) DB::table('financial_handover_lots')->where('id',$lot['id'])->update(['amount_minor'=>$amounts['target'],'revision'=>$revision,'updated_at'=>now()]);
    }

    private function target(array $lot,string $side,string $component,int $target,int $revision): bool
    {
        $business=$lot[$side.'_business_id'];$owner=$business ? app(BusinessWalletLedger::class)->wallet($business,'AUD') : app(BookbollTreasury::class)->account('recorded');
        $rows=$owner->entries()->where('metadata->handover_lot_id',$lot['id'])->where('metadata->handover_side',$side)->where('metadata->component',$component);
        $delta=$target-(int)(clone $rows)->sum('amount_minor');if(!$delta)return false;
        $held=in_array($component,['held','backing_held'],true);$backing=str_starts_with($component,'backing');
        $key='handover:'.$lot['id'].':'.$revision.':'.$side.':'.$component;
        $data=['type'=>$backing?'contract_backing':'contract_transfer','payment_id'=>$lot['payment_id'],'amount_minor'=>$delta,
            'description'=>$backing?'Financial handover · cash backing':'Financial handover · contract rights and obligations',
            'metadata'=>['handover_lot_id'=>$lot['id'],'handover_id'=>$lot['handover_id'],'handover_side'=>$side,'component'=>$component,'cost_responsibility'=>$lot['cost_responsibility'],'currency'=>'AUD']];
        if($business) app(BusinessWalletLedger::class)->entry($owner,$key,$data['type'],$delta,now(),$data+['stripe_settlement_required'=>$held]);
        else $owner->entries()->firstOrCreate(['event_key'=>$key],$data);
        return true;
    }
}
