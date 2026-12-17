<?php

namespace App\Services;

use App\Models\BusinessWallet;
use App\Models\BusinessWalletEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Read-only statement projection. The underlying accounting ledger stays append-only. */
class BusinessWalletStatement
{
    private function statementKey(): string
    {
        // A payment and its deductions are one wallet credit. Processing hold
        // transfers net to zero and must never look like extra payments/refunds.
        return "CASE
            WHEN type IN ('credit_refund_advance','advance_repayment') THEN REPLACE(event_key,':repayment','')
            WHEN payment_id IS NOT NULL AND type IN ('online_payment','platform_fee','processing_fee') THEN CONCAT('payment:',COALESCE((SELECT CONCAT(currency,':',COALESCE(NULLIF(charge_id,''),NULLIF(payment_intent_id,''),CONCAT('id:',id))) FROM payments WHERE payments.id=business_wallet_entries.payment_id),payment_id))
            WHEN JSON_EXTRACT(metadata,'$.membership_reversal')=true AND JSON_EXTRACT(metadata,'$.refund_id') IS NOT NULL AND type IN ('refund','retained_fee') THEN CONCAT('membership-refund:',JSON_UNQUOTE(JSON_EXTRACT(metadata,'$.refund_id')),IF(amount_minor>0,':reversed',':original'))
            WHEN event_key LIKE 'booking-credit:%:return%' THEN CONCAT(SUBSTRING_INDEX(event_key,':',2),':return')
            WHEN event_key LIKE 'settlement-refund:%' THEN CONCAT(SUBSTRING_INDEX(event_key,':',2),
                IF((type='refund' AND amount_minor>0) OR (type='fee_reversal' AND amount_minor<0)
                    OR (type='retained_fee' AND amount_minor>0),':reversed',':original'))
            WHEN event_key LIKE 'refund:%' THEN CONCAT(SUBSTRING_INDEX(event_key,':',2),IF(event_key LIKE '%:release',':release',':original'))
            ELSE CONCAT('entry:',id) END";
    }

    public function paymentIdsForEntry(BusinessWalletEntry $entry): array
    {
        $key = $this->statementKey();
        $entries = DB::table('business_wallet_entries')->where('wallet_id', $entry->wallet_id);
        $selected = (clone $entries)->where('id', $entry->id)->selectRaw($key);
        return $entries->whereNotNull('payment_id')->whereIn(DB::raw("($key)"), $selected)
            ->distinct()->pluck('payment_id')->all();
    }

    public function paginate(BusinessWallet $wallet, array $filters, $matchingEntries, ?array &$summary = null)
    {
        app(FinancialHandoverAccounting::class)->synchronize($wallet->business_id);
        $key = $this->statementKey();
        $base = DB::table('business_wallet_entries')->where('wallet_id', $wallet->id)->select('*')->selectRaw("$key AS statement_key");
        $groups = DB::query()->fromSub(clone $base, 'ledger')->selectRaw("statement_key, MIN(id) AS first_id,
            COALESCE(MIN(CASE WHEN type = 'online_payment' THEN id END), MAX(CASE WHEN type IN ('refund','refund_failed') THEN id END), MIN(id)) AS entry_id,
            MIN(created_at) AS recorded_at, MIN(payment_id) AS payment_id, SUM(amount_minor) AS net_minor,
            SUM(CASE WHEN type='online_payment' THEN amount_minor ELSE 0 END) AS gross_minor,
            SUM(CASE WHEN type='credit_refund_advance' THEN amount_minor ELSE 0 END) AS advance_minor,
            MAX(CASE WHEN type='booking_credit_payment' THEN JSON_UNQUOTE(JSON_EXTRACT(metadata,'$.credit_use_id')) END) AS credit_use_id,
            SUM(CASE WHEN type='platform_fee' THEN amount_minor ELSE 0 END) AS platform_minor,
            SUM(CASE WHEN type='processing_fee' THEN amount_minor ELSE 0 END) AS processing_minor,
            SUM(CASE WHEN type IN ('refund','booking_credit_return') THEN amount_minor ELSE 0 END) AS refunded_minor,
            SUM(CASE WHEN type='fee_reversal' THEN amount_minor ELSE 0 END) AS returned_fee_minor,
            SUM(CASE WHEN type='retained_fee' THEN amount_minor ELSE 0 END) AS retained_fee_minor,
            CASE WHEN MAX(type='online_payment')=1 THEN 'payment'
                WHEN MAX(type='credit_refund_advance')=1 THEN 'advance'
                WHEN MAX(type='booking_credit_payment')=1 THEN 'credit_payment'
                WHEN MAX(type='refund_failed')=1 OR (MAX(type='refund')=1 AND SUM(amount_minor)>0) THEN 'refund_reversed'
                WHEN MAX(type IN ('refund','booking_credit_return'))=1 THEN 'refund'
                WHEN MAX(type='retained_fee')=1 THEN 'cancellation_fee'
                WHEN MAX(type='offline_fee')=1 THEN 'offline_fee'
                WHEN MAX(type='dispute_fee')=1 THEN 'dispute_fee'
                WHEN MAX(type='payout')=1 THEN 'payout'
                WHEN MAX(type='payout_return')=1 THEN 'payout_return'
                WHEN MAX(type IN ('processor_reversal','processor_recovery'))=1 THEN 'adjustment'
                ELSE 'adjustment' END AS kind")->groupBy('statement_key');
        $running = DB::query()->fromSub($groups, 'grouped')->select('*')
            ->selectRaw('SUM(net_minor) OVER (ORDER BY first_id ROWS UNBOUNDED PRECEDING) AS balance_after_minor');
        $query = DB::query()->fromSub($running, 'statement');
        if (!empty($filters['entry_id']) || !empty($filters['search']) || !empty($filters['booking_id']) || !empty($filters['payment_id']) || !empty($filters['channel'])) {
            $matches = (clone $matchingEntries)->reorder()->select('business_wallet_entries.id');
            if (!empty($filters['channel'])) $matches->where('channel', $filters['channel']);
            $keys = DB::query()->fromSub(clone $base, 'matching')->whereIn('id', $matches->toBase())->select('statement_key');
            $query->whereIn('statement_key', $keys);
        }
        foreach (['from'=>'>=', 'to'=>'<='] as $field=>$operator) {
            if (!empty($filters[$field])) {
                $date = CarbonImmutable::parse($filters[$field], $wallet->timezone);
                $query->where('recorded_at', $operator, ($field==='from'?$date->startOfDay():$date->endOfDay())->setTimezone(config('app.timezone')));
            }
        }
        if (!empty($filters['type'])) {
            match ($filters['type']) {
                'earnings' => $query->whereIn('kind',['payment','credit_payment']),
                'refunds' => $query->whereIn('kind',['refund','refund_reversed','cancellation_fee']),
                'credit' => $query->where(fn ($q) => $q->where('kind','credit_payment')->orWhere('statement_key','like','booking-credit:%')),
                'fees' => $query->where(fn ($q) => $q->whereIn('kind',['offline_fee','dispute_fee','cancellation_fee'])
                    ->orWhere('platform_minor','<>',0)->orWhere('processing_minor','<>',0)->orWhere('retained_fee_minor','<>',0)->orWhere('returned_fee_minor','<>',0)
                    ->orWhereIn('credit_use_id',\App\Models\CustomerBookingCreditUse::where('settlement_fee_minor','>',0)->select('id'))),
                'payouts' => $query->whereIn('kind',['payout','payout_return']),
                default => $query->where('kind', $filters['type']),
            };
        }
        if (!empty($filters['state'])) {
            $heldPayments = $wallet->entries()->select('payment_id')->whereNotNull('payment_id')->processingAt(now())
                ->groupBy('payment_id')->havingRaw('SUM(amount_minor)>0');
            $query->where(function ($q) use ($filters, $heldPayments) {
                if (in_array($filters['state'], ['held','next_month'], true)) $q->whereIn('kind',['payment','credit_payment'])->whereIn('payment_id',$heldPayments);
                else $q->whereNotIn('kind',['payment','credit_payment'])->orWhereNotIn('payment_id',$heldPayments);
            });
        }
        $totals = DB::query()->fromSub(clone $query, 'filtered')->selectRaw('COUNT(*) AS count,
            COALESCE(SUM(CASE WHEN net_minor > 0 THEN net_minor ELSE 0 END),0) AS money_in_minor,
            COALESCE(SUM(CASE WHEN net_minor < 0 THEN -net_minor ELSE 0 END),0) AS money_out_minor,
            COALESCE(SUM(net_minor),0) AS net_minor')->first();
        $summary = array_map('intval', (array)$totals);
        $sort = ['date'=>'recorded_at','amount'=>'net_minor','transaction'=>'kind','balance'=>'balance_after_minor'][$filters['sort'] ?? 'date'] ?? 'recorded_at';
        $direction = ($filters['direction'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
        $page = $query->orderBy($sort,$direction)->orderBy('first_id',$direction)->paginate(25);
        $rows = BusinessWalletEntry::where('wallet_id',$wallet->id)->whereIn('id',$page->getCollection()->pluck('entry_id'))->with([
            'booking:id,booking_id,listing_id,venue_id,date,start_time,end_time,status,financial_context',
            'booking.listing:id,name','booking.venue:id,name',
            'payment:id,payment_id,type,status,processing_cost,financial_context,amount,currency,processor_adjustment,payment_refund_id',
        ])->get()->keyBy('id');
        $paymentIds = $page->getCollection()->pluck('payment_id')->filter()->unique();
        $held = $wallet->entries()->whereIn('payment_id',$paymentIds)->processingAt(now())->selectRaw('payment_id, SUM(amount_minor) AS held_minor')->groupBy('payment_id')->pluck('held_minor','payment_id');
        $stripeStates = app(StripeWalletAvailability::class)->paymentStates($paymentIds->all());
        $pendingCreditIds=$wallet->entries()->whereIn('id',$rows->keys())->where('type','booking_credit_payment')->processingAt(now())->pluck('id')->all();
        $refunds = \App\Models\PaymentRefund::with('requester')->whereIn('id',$rows->pluck('payment.payment_refund_id')->filter())->get()->keyBy('id');
        $handovers=app(FinancialHandoverDetails::class)->forLots($rows->pluck('metadata.handover_lot_id')->filter()->unique()->values()->all());
        $members=DB::query()->fromSub(clone $base,'members')->whereIn('statement_key',$page->getCollection()->pluck('statement_key'))->get()->groupBy('statement_key');
        $bookings=\App\Models\Booking::whereIn('id',$members->flatten(1)->pluck('booking_id')->filter()->unique())->with(['listing:id,name','venue:id,name'])->get()->keyBy('id');
        $payments=\App\Models\Payment::with('paymentRefund')->whereIn('id',$members->flatten(1)->pluck('payment_id')->filter()->unique())->get()->keyBy('id');
        $creditConversions = app(WalletDisplayConversion::class)->forEntries($rows->filter(fn($e) => !empty($e->metadata['credit_use_id'])));
        $uses = \App\Models\CustomerBookingCreditUse::whereIn('id',$rows->pluck('metadata.credit_use_id')->filter())->get()->keyBy('id');
        $page->setCollection($page->getCollection()->map(function ($group) use ($rows,$held,$refunds,$stripeStates,$handovers,$members,$bookings,$payments,$pendingCreditIds,$creditConversions,$uses) {
            $entry = $rows[$group->entry_id];
            if ($group->kind==='credit_payment' && ($use=$uses->get($entry->metadata['credit_use_id']??null))) {
                $group->gross_minor = $use->settlement_minor;
                $group->platform_minor = -$use->settlement_fee_minor;
            }
            $entry->setAttribute('advance_minor',(int)$group->advance_minor);
            if ($conversion = $creditConversions[$entry->id] ?? null) $entry->setAttribute('statement_conversion', $conversion);
            $parts=$members->get($group->statement_key,collect());
            $entry->setAttribute('related_bookings',$parts->pluck('booking_id')->filter()->unique()->map(fn($id)=>$bookings->get($id))->filter()->values());
            $entry->setAttribute('allocation_payment_ids',$parts->pluck('payment_id')->filter()->unique()->values());
            $entry->setAttribute('booking_count',$entry->related_bookings->count());
            $sources=$entry->allocation_payment_ids->map(fn($id)=>$payments->get($id))->filter();
            $conversionGross=$group->kind==='refund'?abs((int)$group->refunded_minor):(int)$group->gross_minor;
            if (in_array($group->kind,['payment','refund'],true) && $sources->count()>1 && $sources->pluck('currency')->unique()->count()===1 && $conversionGross>0) {
                $currency=$sources->first()->currency;
                $entry->setAttribute('statement_conversion',['currency'=>$currency,'factor'=>\App\Support\Money::factor($currency),
                    'originalMinor'=>$sources->sum(fn($p)=>\App\Support\Money::toMinor($p->amount,$currency)),'audMinor'=>$conversionGross]);
            }
            $entry->setAttribute('handover',$handovers[$entry->metadata['handover_lot_id']??0]??null);
            $refund = $refunds->get($entry->payment?->payment_refund_id);
            $entry->setAttribute('refund', $refund ? \App\Support\PaymentActionEvidence::refund($refund) : null);
            $activeRefund = $refund && !in_array($refund->status,['failed','canceled'],true);
            $status = 'Completed';
            if ($entry->type==='booking_credit_payment' && $group->net_minor>0) {
                $status=in_array($entry->id,$pendingCreditIds)?'Under process':'Completed';
            } elseif ($group->kind==='payment') {
                $status = $activeRefund ? ($refund->status==='succeeded'?'Refunded':'Refund pending')
                    : (($entry->payment?->processor_adjustment['loss_minor']??0)>0 ? 'Adjusted' : ($stripeStates[$group->payment_id]['status'] ?? 'Awaiting Stripe confirmation'));
            } elseif ($group->kind==='refund' || $group->kind==='cancellation_fee') {
                $status = $group->net_minor>0?'Reversed':($activeRefund && $refund->status!=='succeeded'?'Pending':'Completed');
            } elseif ($entry->metadata['handover_lot_id']??null) {
                $status=$entry->stripe_settlement_required?($stripeStates[$group->payment_id]['status']??'Under process'):'Completed';
            }
            $entry->setAttribute('amount_minor',(int)$group->net_minor);
            if ($group->kind==='payment' && $entry->allocation_payment_ids->count()>1) {
                $statuses=$entry->allocation_payment_ids->map(fn($id)=>$payments->get($id)?->status)->unique();
                if($entry->allocation_payment_ids->contains(fn($id)=>$payments->get($id)?->paymentRefund && !in_array($payments->get($id)->paymentRefund->status,['succeeded','failed','canceled','cancelled'],true))) $status='Refund pending';
                elseif($statuses->contains('refunded')) $status=$statuses->count()>1?'Partially refunded':'Refunded';
            }
            $entry->setAttribute('statement_id',$group->statement_key);
            $entry->setAttribute('kind',$group->kind);
            $entry->setAttribute('statement_status',$status);
            $entry->setAttribute('stripe_availability',$group->kind === 'payment' ? ($stripeStates[$group->payment_id] ?? null) : null);
            $entry->setAttribute('created_at',$group->recorded_at);
            foreach (['gross_minor','platform_minor','processing_minor','refunded_minor','returned_fee_minor','retained_fee_minor','balance_after_minor'] as $field) $entry->setAttribute($field,(int)$group->$field);
            return $entry;
        }));
        return $page;
    }
}
