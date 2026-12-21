<?php
namespace App\Services;

use App\Models\{BookbollTreasuryAccount, BookbollTreasuryEntry, Payment};
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Company ownership projection over immutable receipts and adjustments.
 * Legacy Wise receipt postings remain audit evidence, never a second income credit.
 */
class BookbollWallet
{
    private const CREDIT_EARNINGS = ['booking_credit_income','booking_credit_return',
        'event_credit_income','event_credit_return','event_credit_forfeited'];

    public function __construct(private BookbollEarnings $earnings, private StripeWalletAvailability $availability) {}

    public function rows(): Collection
    {
        $payments = $this->earnings->query()->orderBy('id')->get();
        $states = $this->availability->paymentStates($payments->modelKeys());
        $movements = DB::table('stripe_reversal_movements')->whereIn('charge_id',$payments->pluck('charge_id'))->whereNotNull('allocations')->get()->groupBy('charge_id');
        return $payments->map(fn ($p) => $this->receipt($p, $states[$p->id] ?? [], $movements->get($p->charge_id,collect())));
    }

    public function receipt(Payment $p, ?array $state = null, ?Collection $movements = null): array
    {
        $movements ??= DB::table('stripe_reversal_movements')->where('charge_id',$p->charge_id)->whereNotNull('allocations')->get();
        $fx = ($p->processing_cost['payer']??'')==='bookboll' ? (int)$movements->sum(fn($m)=>json_decode($m->allocations,true)[$p->id]['fx_minor']??0) : 0;
        $row = $this->earnings->row($p,$fx);
        // Wallet chronology follows when the receipt was recorded, not its paid/service date.
        $row['created_at'] = $p->created_at;
        $state ??= $this->availability->paymentStates([$p->id])[$p->id] ?? [];
        $operator = $p->financial_context['operator'] ?? '';
        $owned = $operator === 'bookboll' || ($p->source_type==='event_join' && !empty($p->financial_context['event_join_forfeited_at']));
        $confirmed = $row['gross_minor'] !== null && in_array($operator,['provider','bookboll','event_host'],true)
            && in_array($row['fee_payer'],['provider','bookboll'],true)
            && (!$owned || $row['fee_payer']==='bookboll') && $row['gross_minor'] >= 0
            && $row['commission_minor'] >= 0 && $row['commission_minor'] <= $row['gross_minor']
            && $row['stripe_fee_minor'] >= 0 && !empty($row['stripe_transaction']);
        $basis = $confirmed ? ($owned ? $row['gross_minor'] : $row['commission_minor']) : 0;
        $original = max(1, Money::toMinor($p->amount,$p->currency));
        $refund = $p->paymentRefund;
        $activeRefund = $refund && !in_array($refund->status,['failed','canceled','cancelled'],true);
        // A pending refund reserves the affected entitlement immediately. Historical
        // retained fees are provider receivables; the refunded cash is not company income.
        $loss = min($original,max(0,(int)($p->processor_adjustment['loss_minor'] ?? 0)));
        if ($activeRefund || $p->status === 'refunded') $loss = $original;
        $reversed = (int)round($basis * $loss / $original);
        if ($activeRefund && (int)$refund->policy_version>=4 && $refund->retainsBookbollFee() && !$owned) $reversed=0;
        $portion = $p->financial_context['partial_refund'] ?? null;
        $reversed += $portion['bookboll_minor'] ?? 0;
        $heldFx = $fx > 0 && !StripeWalletAvailability::movementsReleased($movements) ? $fx : 0;
        $net = $confirmed ? $basis - $row['bookboll_processing_minor'] - $reversed + $fx : null;
        $released = !empty($state['released_at']) && ($state['balance_transaction_id']??null)===$row['stripe_transaction'] && ($state['currency']??null)==='AUD';
        if (!$released) $state['released_at']=null;
        $spendable = $net === null ? 0 : $net - $heldFx;
        $available = $released ? $spendable : min(0,$spendable);
        $refundStatus = $portion ? ($portion['loss_minor'] >= $original ? 'Fully refunded' : 'Partially refunded') : null;
        if ($activeRefund) {
            $refundStatus = $refund->status === 'succeeded' ? 'Fully refunded' : 'Refund pending';
        } elseif (!$refund && $loss && ($p->processor_adjustment['state'] ?? '') === 'refunded' && empty($p->processor_adjustment['dispute_id'])) {
            $refundStatus = $loss >= $original ? 'Fully refunded' : 'Partially refunded';
        }
        $product = match ($p->source_type) {
            'membership' => 'Membership',
            'event_join', 'hosted_game' => 'Event',
            default => 'Booking',
        };
        // A gateway reversal can affect the platform share without a customer refund.
        $processor = $p->processor_adjustment ?? [];
        $dispute = !empty($processor['dispute_id']) && $loss > 0;
        $reason = $refundStatus ?? (!$dispute ? 'Payment reversal' : match ($processor['dispute_status'] ?? '') {
            'lost' => 'Dispute lost',
            'needs_response', 'under_review' => 'Dispute in progress',
            default => 'Dispute adjustment',
        });
        return array_replace($row,[
            'adjustment_reason'=>$reversed > 0 ? $reason : null,
            'refund_status'=>$refundStatus, 'product'=>$product,
            'key'=>'payment:'.$p->id, 'type'=>'receipt', 'income_minor'=>$confirmed?$basis:null,
            'description'=>$p->source_type === 'hosted_game' ? 'Events fee' : $row['description'],
            'adjustment_minor'=>-$reversed, 'amount_minor'=>$net, 'available_minor'=>$available,
            'under_process_minor'=>$net === null ? 0 : max(0,$net-$available),
            'adjustment_hold_minor'=>$reversed,
            'state'=>$confirmed ? ($state['status'] ?? 'Under process') : 'Awaiting Stripe evidence',
            'adjustment_status'=>$loss ? ($loss >= $original ? 'Refunded / reversed' : 'Partly reversed') : null,
            'stripe_availability'=>$state, 'reversal_minor'=>$reversed, 'fx_held_minor'=>$heldFx,
            'ownership'=>$owned?'Bookboll owned':'Bookboll fee',
        ]);
    }

    public function fundingAvailable(Payment $p): bool
    {
        $row = $this->receipt($p);
        return $p->status === 'paid' && $row['amount_minor'] !== null && !$row['reversal_minor']
            && !empty($row['stripe_availability']['released_at']);
    }

    public function localEntries(BookbollTreasuryAccount $a, bool $pool = false): Collection
    {
        // Imported Wise shares and FX postings are already represented in receipt rows.
        $entries = $a->entries()->where(fn ($q) => $q
            ->where(fn ($q) => $q->whereIn('type',['system_fee_collection','system_fee_reversal','stripe_dispute_fee','contract_transfer','contract_backing',...self::CREDIT_EARNINGS,'booking_credit_fx','booking_credit_fx_return','credit_refund_advance','customer_credit_bank_refund'])->whereNotNull('payment_id'))
            ->orWhere(fn ($q) => $q->whereIn('type',['bank_transfer','transfer_fee','transfer_return'])->whereNotNull('transfer_id')))
            ->orderBy('id')->get();

        // Split each historical card return without rewriting its audit entries.
        // Its original principal leaves the pool. Only settlement differences
        // affect company earnings. A failed return restores principal once.
        $ids=$entries->pluck('metadata.credit_bank_refund_id')->filter();
        if ($ids->isEmpty()) return $pool ? collect() : $entries;
        $refunds=\App\Models\CustomerCreditBankRefund::whereIn('id',$ids)->get()->keyBy('id');
        $allocated=[];
        return $entries->filter(function($entry) use ($pool,$refunds,&$allocated) {
            if ($entry->type!=='customer_credit_bank_refund') return !$pool;
            $id=$entry->metadata['credit_bank_refund_id']??null;
            $refund=$refunds->get($id);
            if (!$refund) return !$pool;
            $target=in_array($entry->metadata['status']??null,['failed','canceled'],true) ? 0 : -(int)$refund->backing_minor;
            $principal=$target-($allocated[$id]??0);
            $allocated[$id]=$target;
            $entry->amount_minor=$pool ? $principal : $entry->amount_minor-$principal;
            if (!$pool) {
                $entry->type='card_settlement_difference';
                $entry->description='Card refund settlement difference';
            }
            return $entry->amount_minor!==0;
        })->values();
    }

    public function balances(BookbollTreasuryAccount $a, ?Collection $rows = null, bool $explain = false): array
    {
        app(FinancialHandoverAccounting::class)->synchronize(null,true);
        return $this->recordedBalances($a, $rows, $explain);
    }

    /** Project posted entries without triggering ledger reconciliation on the dashboard. */
    public function recordedBalances(BookbollTreasuryAccount $a, ?Collection $rows = null, bool $explain = false): array
    {
        $rows ??= $this->rows();
        $local = $this->localEntries($a);
        $hold = 0;
        foreach ($local->whereIn('type',['system_fee_collection','system_fee_reversal'])->groupBy('payment_id') as $id => $entries) {
            $receipt = Payment::find($id);
            if (!$receipt || !$this->fundingAvailable($receipt)) $hold += max(0,(int)$entries->sum('amount_minor'));
        }
        $creditStates=$this->availability->paymentStates($local->whereIn('type',self::CREDIT_EARNINGS)->pluck('payment_id')->unique()->all());
        $creditHold=0;
        foreach ($local->whereIn('type',self::CREDIT_EARNINGS)->groupBy('payment_id') as $id=>$entries) {
            $proof=new \App\Models\CustomerBookingCredit; $proof->setRelation('payment',Payment::find($id));
            if ((empty($creditStates[$id]['released_at']) && $proof->payment?->method!=='account_credit') || !app(CustomerBookingCredit::class)->banked($proof)) $creditHold+=max(0,(int)$entries->sum('amount_minor'));
        }
        $hold+=$creditHold;
        // A returned FX subsidy is not cash while the provider still owes the
        // refund. Only release a positive company return after backing recovery.
        $creditReturns=$local->whereIn('type',['booking_credit_return','booking_credit_fx_return'])->groupBy('metadata.credit_use_id');
        $pendingReturns=\App\Models\CustomerBookingCreditUse::whereIn('id',$creditReturns->keys())->where('state','refund_pending')->pluck('id')->all();
        foreach ($creditReturns as $useId=>$entries) {
            if (in_array((int)$useId,$pendingReturns,true)) $hold+=max(0,(int)$entries->sum('amount_minor'));
        }
        $contractStates=$this->availability->paymentStates($local->whereIn('type',['contract_transfer','contract_backing'])->pluck('payment_id')->unique()->all());
        $contractHold=(int)$local->filter(fn($e)=>in_array($e->type,['contract_transfer','contract_backing'],true)
            && in_array($e->metadata['component']??'', ['held','backing_held'],true)
            && empty($contractStates[$e->payment_id]['released_at']))->sum('amount_minor');
        $creditRisk=app(CustomerBookingCredit::class)->backingRisk();
        $creditPool=app(CustomerBookingCredit::class)->protectedPool();
        $cash = (int)$rows->sum('available_minor') + (int)$local->sum('amount_minor') - $hold - $contractHold - $creditRisk['hold_minor'];
        $fxReserved=app(CustomerBookingCredit::class)->fxReserved();
        $reserved = $fxReserved + (int)$a->transfers()->whereIn('status',['reserved','processing','bounced_back','needs_review','sent'])
            ->whereNotIn('id',$local->where('type','bank_transfer')->pluck('transfer_id'))->sum('debit_minor');
        $states = $rows->mapWithKeys(fn ($r) => [$r['payment_id']=>$r['fx_held_minor'] ? [] : $r['stripe_availability']])->all();
        $pending = $rows->mapWithKeys(fn ($r) => [$r['payment_id']=>$r['under_process_minor']])->all();
        foreach($local->whereIn('type',['contract_transfer','contract_backing'])->groupBy('payment_id') as $id=>$entries){
            $states[$id] ??= $contractStates[$id]??[];
            if(empty($contractStates[$id]['released_at'])) $pending[$id]=max(0,($pending[$id]??0)+(int)$entries
                ->filter(fn($e)=>in_array($e->metadata['component']??'', ['held','backing_held'],true))->sum('amount_minor'));
        }
        $net=$cash-$reserved-$a->reserve_minor;
        $recorded=(int)$rows->sum('amount_minor')+(int)$local->sum('amount_minor');
        $sales=(int)$rows->sum('amount_minor')+(int)$local->whereIn('type',self::CREDIT_EARNINGS)->sum('amount_minor');
        $debts=\App\Models\BusinessWalletDebt::where('type','credit_refund_advance')->whereNull('voided_at')
            ->get(['amount_minor','conversion']);
        $adjustedCount=$rows->filter(fn($r)=>$r['reversal_minor']>0)->count();
        $advanced=(int)$debts->sum('amount_minor');
        $advances=(int)$debts->sum(fn($d)=>max(0,$d->amount_minor-(int)($d->conversion['collected_minor']??0)));
        return [
            'cash_minor'=>$cash, 'available_minor'=>max(0,$net), 'operating_minor'=>max(0,$net),
            'sales_net_minor'=>$sales,'provider_advances_minor'=>$advances,'statement_minor'=>$recorded,
            'advanced_minor'=>$advanced,'recovered_minor'=>$advanced-$advances,
            'in_transfer_minor'=>$reserved-$fxReserved,
            'uncleared_minor'=>$recorded-$cash,
            'negative_minor'=>min(0,$net),
            'under_process_minor'=>max(0,(int)$rows->sum('under_process_minor')+$contractHold+$creditHold),
            'awaiting_minor'=>max(0,(int)$rows->sum('under_process_minor')+$contractHold+$creditHold),
            'reserved_minor'=>$reserved, 'credit_fx_reserved_minor'=>$fxReserved, 'reserve_minor'=>$a->reserve_minor,
            'host_credit_backing_hold_minor'=>$creditRisk['hold_minor'],
            'customer_credit_pool'=>$creditPool,
            'adjustment_hold_minor'=>$hold+(int)$rows->sum('adjustment_hold_minor'),
            'pending_evidence_count'=>$rows->whereNull('amount_minor')->count(),
            'adjusted_payment_count'=>$adjustedCount,
            'review_count'=>$adjustedCount, // Compatibility with earlier dashboards.
            'sent_minor'=>(int)$a->transfers()->where('status','sent')->sum(DB::raw('debit_minor-fee_minor')),
            'transfer_fees_minor'=>-(int)$local->where('type','transfer_fee')->sum('amount_minor'),
        ] + $this->availability->forecastAmounts($pending,$states)
            + ($explain ? ['coverage'=>$this->coverage($rows,$local,$hold+$contractHold,$reserved,(int)$a->reserve_minor,$creditRisk)] : []);
    }

    /** Explain the existing balance; never post a second charge or count pending income as cash. */
    private function coverage(Collection $rows, Collection $local, int $hold, int $reserved, int $reserve, array $creditRisk): array
    {
        $items = $rows->filter(fn($r)=>(int)$r['available_minor']!==0)->map(function($r) {
            $retained = $r['available_minor']<0 && $r['reversal_minor']>0
                && (int)$r['available_minor']===-(int)$r['bookboll_processing_minor'];
            return ['key'=>$r['key'],'payment_id'=>$r['payment_id'],'payment_ref'=>$r['payment_ref'],
                'label'=>$retained?'Original processing fee after refund / dispute':($r['available_minor']<0?'Payment adjustment':$r['description']),
                'amount_minor'=>(int)$r['available_minor'],'created_at'=>$r['created_at']];
        })->values();
        foreach($local as $entry) {
            if (!$entry->amount_minor) continue;
            $items->push(['key'=>'entry:'.$entry->id,'entry_id'=>$entry->id,'payment_id'=>$entry->payment_id,
                'transfer_id'=>$entry->transfer_id,'label'=>$entry->description,'amount_minor'=>(int)$entry->amount_minor,'created_at'=>$entry->created_at]);
        }
        foreach(['Income and handovers awaiting clearing'=>$hold,'Reserved for bank transfers'=>$reserved,'Refund reserve'=>$reserve] as $label=>$minor) {
            if ($minor) $items->push(['key'=>$label,'label'=>$label,'amount_minor'=>-$minor]);
        }
        foreach ($creditRisk['entries']??[] as $risk) {
            if ($risk['hold_minor']) $items->push(['key'=>'event-credit-risk:'.$risk['user_id'].':'.$risk['currency'],
                'label'=>'Spent host credit awaiting recovery','amount_minor'=>-$risk['hold_minor'],'credit_backing'=>$risk]);
        }
        return ['currency'=>'AUD','amount_minor'=>(int)$items->sum('amount_minor'),'entries'=>$items->all()];
    }

    public function statement(BookbollTreasuryAccount $a, bool $pool = false): Collection
    {
        app(FinancialHandoverAccounting::class)->synchronize(null,true);
        $rows = $pool ? collect() : $this->rows()->groupBy(fn($r)=>!empty($r['charge_id']) ? 'charge:'.$r['original_currency'].':'.$r['charge_id'] : $r['key'])->map(function($parts){
            $row=$parts->sortBy('payment_id')->first();
            $row['related_bookings']=$parts->filter(fn($r)=>!empty($r['booking_id']))->map(fn($r)=>['id'=>$r['booking_id'],'booking_id'=>$r['booking_ref'],'listing_name'=>$r['listing_name']])->unique('id')->values()->all();
            $row['allocation_payment_ids']=$parts->pluck('payment_id')->values()->all();
            $row['checkout_search']=$parts->map(fn($r)=>implode(' ',[$r['payment_ref']??'', $r['booking_ref']??'', $r['listing_name']??'', $r['venue_name']??'']))->implode(' ');
            if($parts->count()>1){
                foreach(array_keys($row) as $field) if(str_ends_with($field,'_minor')) $row[$field]=$parts->contains(fn($r)=>($r[$field]??null)===null)?null:(int)$parts->sum($field);
                $row['description']=count($row['related_bookings'])>1?'Online payment · '.count($row['related_bookings']).' bookings':'Online payment';
                $refunds=$parts->pluck('refund_status')->filter();
                $row['refund_payment_ids']=$parts->filter(fn($item)=>!empty($item['refund_status']))->pluck('payment_id')->values()->all();
                $row['refund_status']=$refunds->contains('Refund pending') ? 'Refund pending'
                    : ($refunds->isEmpty() ? null : ($refunds->filter(fn($status)=>$status==='Fully refunded')->count()===$parts->count() ? 'Fully refunded' : 'Partially refunded'));
                if ($parts->pluck('product')->unique()->count()>1) $row['product']='Payment';
                // These allocations share one captured charge. Refund state must
                // never replace the charge's independently verified clearing state.
                $row['state']=$parts->contains(fn($r)=>$r['amount_minor']===null)?'Awaiting Stripe evidence':($row['stripe_availability']['status']??'Under process');
                $adjusted=$parts->filter(fn($r)=>!empty($r['adjustment_status']))->count();
                $row['adjustment_status']=$adjusted ? ($adjusted===$parts->count()?'Refunded / reversed':'Partially refunded / reversed') : null;
                $row['booking_id']=null;$row['booking_ref']=null;$row['listing_name']=null;
            }
            return $row;
        })->values();
        $local=$this->localEntries($a,$pool);
        $handovers=app(FinancialHandoverDetails::class)->forLots($local->pluck('metadata.handover_lot_id')->filter()->unique()->values()->all());
        $states=$this->availability->paymentStates($local->whereIn('type',['contract_transfer','contract_backing',...self::CREDIT_EARNINGS])->pluck('payment_id')->unique()->all());
        $creditPayments=Payment::whereIn('id',$local->whereIn('type',self::CREDIT_EARNINGS)->pluck('payment_id'))->get()->keyBy('id');
        $bankRefunds=\App\Models\CustomerCreditBankRefund::whereIn('id',$local->pluck('metadata.credit_bank_refund_id')->filter())->pluck('status','id');
        $conversions=app(WalletDisplayConversion::class)->forEntries($local);
        foreach ($local as $e) {
            $held=in_array($e->type,['contract_transfer','contract_backing'],true)
                && in_array($e->metadata['component']??'', ['held','backing_held'],true) && empty($states[$e->payment_id]['released_at']);
            if (in_array($e->type,self::CREDIT_EARNINGS,true)) {
                $proof=new \App\Models\CustomerBookingCredit; $proof->setRelation('payment',$creditPayments->get($e->payment_id));
                $held=(empty($states[$e->payment_id]['released_at']) && $proof->payment?->method!=='account_credit') || !app(CustomerBookingCredit::class)->banked($proof);
            }
            $rows->push([
            'id'=>$e->id, 'key'=>'entry:'.$e->id,'payment_id'=>$e->payment_id,'payment_ref'=>null,
            'description'=>$e->description,'created_at'=>$e->created_at,'amount_minor'=>$e->amount_minor,
            'available_minor'=>$held?0:$e->amount_minor,'under_process_minor'=>$held?$e->amount_minor:0,'state'=>$e->type==='customer_credit_bank_refund' ? match($bankRefunds[$e->metadata['credit_bank_refund_id']??0]??'unknown') { 'succeeded'=>'Completed', 'failed','canceled'=>'Failed · credit restored', default=>'Under process' } : ($held?'Under process':'Completed'),
            'type'=>$e->type,'transfer_id'=>$e->transfer_id,'channel'=>null,'currency'=>'AUD',
            'advance_key'=>$e->type==='credit_refund_advance' ? $e->event_key : null,
            'metadata'=>$e->metadata,'stripe_availability'=>null,'handover'=>$handovers[$e->metadata['handover_lot_id']??0]??null,
            'statement_conversion'=>$conversions[$e->id]??null,
            ]);
        }
        $rows=app(BookbollCreditStatement::class)->append($rows,$pool);
        $balance = 0;
        return $rows->sortBy([['created_at','asc'],['key','asc']])->map(function ($r) use (&$balance) {
            $balance += $r['amount_minor'] ?? 0;
            return $r + ['balance_after_minor'=>$balance];
        })->reverse()->values();
    }
}
