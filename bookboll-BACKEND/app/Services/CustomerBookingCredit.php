<?php
namespace App\Services;

use App\Models\{Booking, BookbollTreasuryAccount, BookbollTreasuryEntry, CustomerBookingCredit as Credit, CustomerBookingCreditUse as CreditUse, GameJoinRequest, HostedGame, Payment, User, Venue};
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Native-currency non-withdrawable tender with separate AUD backing; every lot retains its original receipt and bank evidence. */
class CustomerBookingCredit
{
    public static function reservesReceipt(Credit $credit): bool
    {
        return in_array($credit->metadata['reserve_policy']??'', ['receipt_reserve_v1','bookboll_guarantee_v2'],true);
    }
    public function grantEventCredit(Payment $payment, HostedGame $game, GameJoinRequest $request, int $creditMinor, string $currency): void
    {
        if ($creditMinor <= 0) return;
        abort_unless($payment->source_type === 'event_join' && $payment->status === 'paid'
            && $creditMinor === (int)($payment->financial_context['host_credit_minor'] ?? -1)
            && strtoupper($currency) === $payment->currency, 409, 'Event credit must match its paid receipt.');
        $host = User::where('uuid', $game->host_customer_id)->first() ?? User::find($game->host_customer_id);
        abort_unless($host, 409, 'Event host account was not found.');
        $zone = Venue::find($game->location_id)?->timezone_override ?: config('app.timezone');
        $day = $game->game_date->format('Y-m-d');
        $start = CarbonImmutable::parse($day.' '.substr((string)$game->start_time, -8), $zone);
        $end = CarbonImmutable::parse($day.' '.substr((string)$game->end_time, -8), $zone);
        if ($end->lte($start)) $end = $end->addDay();
        $internal=$payment->method==='account_credit';
        $uses=$internal?CreditUse::where('payment_id',$payment->id)->where('state','spent')->get():collect();
        $backing=$internal?(int)$uses->sum(fn($u)=>$u->settlement_minor-$u->settlement_fee_minor):0;
        abort_if($internal && ($uses->isEmpty() || $backing<=0),409,'Host earnings require completed credit payments.');
        Credit::firstOrCreate(['payment_id'=>$payment->id,'source_type'=>'event_earnings'], [
            'user_id'=>$host->id, 'game_id'=>$game->id, 'request_id'=>$request->id,
            'currency'=>'AUD', 'amount_minor'=>$backing, 'native_currency'=>strtoupper($currency), 'native_amount_minor'=>$creditMinor, 'available_at'=>$end->setTimezone(config('app.timezone')),
            'metadata'=>['event_title'=>$game->title, 'policy'=>'event-host-credit-native-v3','original_currency'=>$currency,'original_minor'=>$creditMinor,
                ...($internal?['funding'=>'credit_transfer','reserve_policy'=>'bookboll_guarantee_v2','funded_at'=>now()->toIso8601String(),'source_use_ids'=>$uses->pluck('id')->all()]:[])],
        ]);
        $this->syncPayment($payment);
    }

    public function syncPayment(Payment $p): void
    {
        $cost=$p->processing_cost??[];
        if (($cost['status']??'')!=='confirmed'||($cost['settlement_currency']??'')!=='AUD') return;
        if (!isset($cost['settlement_payment_minor'],$cost['settlement_bookboll_fee_minor'])
            || empty($cost['balance_transaction_id']) || $cost['settlement_bookboll_fee_minor']<0
            || $cost['settlement_bookboll_fee_minor']>$cost['settlement_payment_minor']) return;
        $amount=(int)($cost['settlement_payment_minor']??0)-(int)($cost['settlement_bookboll_fee_minor']??0);
        if ($amount<=0) return;
        DB::transaction(function()use($p,$cost,$amount){
            $c=Credit::where('payment_id',$p->id)->where('source_type','event_earnings')->lockForUpdate()->first();if(!$c)return;
            abort_unless($c->currency==='AUD' && (!$c->amount_minor || $c->amount_minor===$amount),409,'Host credit settlement changed; financial review required.');
            $c->update(['amount_minor'=>$amount,'metadata'=>array_merge($c->metadata??[],['balance_transaction_id'=>$cost['balance_transaction_id']??null,'settlement_confirmed_at'=>now()->toIso8601String()])]);
        });
    }

    public function banked(Credit $credit): bool
    {
        $p=$credit->payment;if(!$p)return false;
        if (($credit->metadata['funding']??null)==='credit_transfer' || ($p->method==='account_credit' && Credit::where('payment_id',$p->id)->where('metadata->funding','credit_transfer')->exists())) return $p->method==='account_credit' && $p->status==='paid'
            && CreditUse::where('payment_id',$p->id)->where('state','spent')->exists();
        return DB::table('stripe_wallet_payout_items as i')->join('bookboll_wise_deposits as d','d.stripe_payout','=','i.payout_id')
            ->join('stripe_wallet_payouts as po','po.payout_id','=','i.payout_id')
            ->where('i.charge_id',$p->charge_id)->where('i.balance_transaction_id',$p->processing_cost['balance_transaction_id']??'')
            ->where('i.currency','AUD')->where('po.currency','AUD')->where('po.status','paid')->where('po.automatic',true)
            ->where('po.reconciliation_status','completed')->whereNotNull('po.transactions_synced_at')->where('d.received_at','<=',now())->exists();
    }

    public function revokeEventCredit(Payment $payment, string $reason): void
    {
        $credit = Credit::where('payment_id',$payment->id)->where('source_type','event_earnings')->first();
        if (!$credit) return;
        DB::transaction(function () use ($credit,$reason) {
            User::whereKey($credit->user_id)->lockForUpdate()->firstOrFail();
            $credit=Credit::whereKey($credit->id)->lockForUpdate()->firstOrFail();
            $credit->update(['revoked_at'=>$credit->revoked_at ?: now(), 'metadata'=>array_merge($credit->metadata??[], ['revocation_reason'=>$reason])]);
            if ($reason==='joiner_cancelled_non_refundable' && ($credit->metadata['funding']??'')==='credit_transfer') {
                $account=BookbollTreasuryAccount::firstOrCreate(['mode'=>'recorded'],['currency'=>'AUD']);
                $account->entries()->firstOrCreate(['event_key'=>'event-credit-forfeit:'.$credit->id],[
                    'payment_id'=>$credit->payment_id,'type'=>'event_credit_forfeited','amount_minor'=>$credit->amount_minor,
                    'description'=>'Event payment retained after participant cancellation',
                    'metadata'=>['credit_id'=>$credit->id,'hosted_game_id'=>$credit->game_id]]);
            }
        });
    }

    private function loss(Credit $credit, bool $native = false): int
    {
        $basis=$native ? ($credit->native_amount_minor ?? $credit->amount_minor) : $credit->amount_minor;
        $p=$credit->payment;
        if ($credit->source_type==='refund_credit') {
            if ($credit->revoked_at || !$p || $credit->linkedRefund()?->delivery_method!=='bookboll_credit'
                || $credit->linkedRefund()?->status!=='succeeded') return $basis;
            // A real external refund/dispute can still remove backing after an
            // internal refund. Unused credit is held; spent credit creates debt.
            return min($basis,(int)ceil($basis*max(0,(int)($p->processor_adjustment['loss_minor']??0))
                /max(1,Money::toMinor($p->amount,$p->currency))));
        }
        if ($credit->revoked_at || !$p || $p->status === 'refunded') return $basis;
        if (in_array($credit->game?->status,['cancelled','removed'],true)
            || $credit->game?->moderation_status==='removed'
            || in_array($credit->request?->refund_state,['host_removed','event_cancelled','needs_review'],true)
            || !empty($p->financial_context['event_refund_required'])) return $basis;
        if ($p->paymentRefund && !in_array($p->paymentRefund->status,['failed','canceled','cancelled'],true)) return $basis;
        $gross=max(1,Money::toMinor($p->amount,$p->currency));
        return min($basis,(int)round($basis*max(0,(int)($p->processor_adjustment['loss_minor']??0))/$gross));
    }

    public function ready(Credit $credit): bool
    {
        $decision = RefundDecisions::state($credit);
        if (!in_array($decision, [null, 'credit_accepted'], true)) return false;
        $p=$credit->payment;
        if (($credit->metadata['funding']??null)==='credit_transfer') return !$credit->blocked_at && !$credit->revoked_at
            && $credit->available_at->lte(now()) && $credit->amount_minor>0 && $this->banked($credit) && !$this->loss($credit);
        if ($credit->source_type==='refund_credit') return !$credit->blocked_at && !$credit->revoked_at
            // Acceptance itself releases an immediately funded refund. Legacy
            // scheduled credit still observes its original availability date.
            && ($decision === 'credit_accepted' || $credit->available_at->lte(now()))
            && $credit->currency==='AUD' && $credit->amount_minor>0
            && !empty($credit->metadata['funded_at']) && $credit->linkedRefund()?->delivery_method==='bookboll_credit'
            && $credit->linkedRefund()?->status==='succeeded' && (self::reservesReceipt($credit) || $this->banked($credit));
        return !$credit->blocked_at && $credit->available_at->lte(now()) && $p?->status === 'paid'
            && ($p->processing_cost['status']??'')==='confirmed'
            && ($p->processing_cost['settlement_currency']??'')==='AUD' && $credit->currency==='AUD' && $credit->amount_minor>0 && $this->banked($credit);
    }

    /** One credit in its checkout currency. Keep signed remainders for statement debt. */
    public function nativeBreakdown(Credit $credit, ?\Illuminate\Support\Collection $cards = null): array
    {
        $amount = $credit->native_amount_minor ?? $credit->amount_minor;
        $loss = $this->nativeLoss($credit);
        $cards ??= $credit->bankRefunds->whereNotIn('status', ['failed', 'canceled']);
        $returned = (int) $cards->where('status', 'succeeded')->sum('amount_minor');
        $pending = (int) $cards->sum('amount_minor') - $returned;
        $uses = ['spent'=>0, 'reserved'=>0, 'refund_pending'=>0];
        foreach ($credit->uses as $use) {
            if (isset($uses[$use->state])) {
                $uses[$use->state] += $use->native_amount_minor ?? $use->amount_minor;
            }
        }
        return [
            'card_minor'=>$returned, 'pending_card_minor'=>$pending,
            'spent_minor'=>$uses['spent'], 'reserved_minor'=>$uses['reserved'],
            'restoring_minor'=>$uses['refund_pending'], 'reversed_minor'=>$loss,
            'remaining_minor'=>$amount - $loss - $returned - $pending - array_sum($uses),
        ];
    }

    public function statement(User $user, ?User $scopeActor=null, bool $readOnlyReport=false): array
    {
        // The pool report must read one repeatable snapshot. Locking reads would see newer rows.
        $lock = DB::transactionLevel() > 0 && !$readOnlyReport;
        $related = fn($q) => $q->when($lock, fn($query) => $query->lockForUpdate());
        $credits = Credit::where('user_id', $user->id)
            ->when($scopeActor, fn($q) => \App\Support\CustomerWalletScope::apply($q, $scopeActor))
            ->when($lock, fn($q) => $q->lockForUpdate())
            ->with(['payment'=>$related, 'payment.paymentRefund', 'refund', 'uses'=>$related,
                'uses.payment', 'game', 'request', 'bankRefunds'=>$related])
            ->orderByDesc('id')->get();
        $balances=[]; $entries=[]; $backing=['currency'=>'AUD','available_minor'=>0,'pending_minor'=>0,'reserved_minor'=>0,'spent_minor'=>0,'refund_pending_minor'=>0,'debt_minor'=>0];
        foreach ($credits as $c) {
            $used=(int)$c->uses->whereIn('state',['reserved','spent','refund_pending'])->sum('amount_minor');
            // A pending return is locked against spending but remains protected until it succeeds.
            $returns=$c->bankRefunds->whereNotIn('status',['failed','canceled']);
            $inFlight=$returns->where('status','!=','succeeded');
            $audRemaining=$c->amount_minor-$this->loss($c)-$used-(int)$returns->sum('backing_minor');
            $backing['refund_pending_minor']+=(int)$inFlight->sum('backing_minor');
            $nativeCurrency=$c->native_currency ?: $c->currency;
            $nativeAmount=$c->native_amount_minor ?? $c->amount_minor;
            $native=$this->nativeBreakdown($c, $returns);
            $nativeLoss=$native['reversed_minor'];
            $remaining=$native['remaining_minor'];
            $decision = RefundDecisions::state($c);
            $delivery = $decision==='card_requested' ? RefundCardDelivery::status($c) : null;
            $heldForChoice = !in_array($decision, [null, 'credit_accepted'], true);
            $key=($this->ready($c) && $this->banked($c)) || $audRemaining<0 ? 'available_minor':'pending_minor';
            $backing[$key]+=$audRemaining;
            foreach(['reserved','spent','refund_pending'] as $state) $backing[$state.'_minor']+=(int)$c->uses->where('state',$state)->sum('amount_minor');
            $balance=&$balances[$nativeCurrency];
            if (!$balance) $balance=['currency'=>$nativeCurrency,'factor'=>Money::factor($nativeCurrency),'available_minor'=>0,'pending_minor'=>0,'reserved_minor'=>0,'spent_minor'=>0,'refund_pending_minor'=>0];
            if ($heldForChoice) {
                $balance['decision_minor']=($balance['decision_minor']??0)+$remaining;
            } else {
                $balance[$this->ready($c) || $remaining<0 ? 'available_minor':'pending_minor'] += $remaining;
            }
            $balance['reserved_minor']+=$native['reserved_minor'];
            $balance['spent_minor']+=$native['spent_minor'];
            $balance['refund_pending_minor']+=$native['pending_card_minor']+$native['restoring_minor'];
            $entries[]=['id'=>$c->id,'event_id'=>$c->game_id,'source_type'=>$c->source_type,'refund_id'=>$c->refund_id,
                'title'=>$c->metadata['title']??$c->metadata['event_title']??'Event earnings','currency'=>$nativeCurrency,
                'amount_minor'=>$nativeAmount,'remaining_minor'=>max(0,$remaining),'reversed_minor'=>$nativeLoss,'backing_aud_minor'=>$c->amount_minor,'remaining_backing_aud_minor'=>max(0,$audRemaining),
                'decision_state'=>$delivery??$decision, 'available_at'=>$heldForChoice?null:$c->available_at->toIso8601String(),
                'recovery_id'=>$delivery==='card_failed' && config('refund_decisions.deliver_cards')
                    && !$c->blocked_at && !$c->revoked_at
                    ? $c->bankRefunds->max('id') : null,
                'state'=>$nativeLoss>0?'adjusted':($c->blocked_at?'on_hold':($heldForChoice?($delivery??$decision):($this->ready($c)?'available':'pending'))),
                'created_at'=>$c->created_at->toIso8601String(),
                'bank_refunds'=>$c->bankRefunds->reject(fn($r)=>!$r->stripe_refund_id && !empty($r->processor['rejected_before_creation']))
                    ->map->only(['id','amount_minor','currency','status','created_at'])->values()->all()];
            $entries[array_key_last($entries)]+=['payment_id'=>$c->payment_id,'banked'=>$this->banked($c),'original_currency'=>$c->metadata['original_currency']??$c->payment?->currency,
                'original_minor'=>$c->metadata['original_minor']??null,'settlement_pending'=>$c->amount_minor===0,'blocked_reason'=>$c->blocked_reason,
                'uses'=>$c->uses->map(fn($u)=>['id'=>$u->id,'booking_id'=>$u->booking_id,'source_type'=>$u->payment?->source_type,'title'=>$u->payment?->financial_context['membership_title']??$u->payment?->financial_context['event_title']??null,'payment_id'=>$u->payment_id,'amount_minor'=>$u->native_amount_minor ?? $u->amount_minor,'backing_aud_minor'=>$u->amount_minor,'settlement_aud_minor'=>$u->settlement_minor,'state'=>$u->state,'created_at'=>$u->created_at->toIso8601String()])->values()->all()];
            unset($balance);
        }
        if ($scopeActor && !\App\Support\AccessScope::isGlobal($scopeActor)) {
            $paymentIds=collect($entries)->flatMap(fn($e)=>array_column($e['uses'],'payment_id'))->filter()->unique();
            $visible=app(PaymentReportService::class)->authorizedQuery($scopeActor)->whereIn('id',$paymentIds)->pluck('id')->all();
            foreach($entries as &$entry) foreach($entry['uses'] as &$use) if(!in_array($use['payment_id'],$visible,true)) {
                $use['booking_id']=null;$use['payment_id']=null;$use['source_type']=null;$use['title']='Credit used outside your assigned scope';
            }
            unset($entry,$use);
        }
        foreach ($balances as &$b) { $b['debt_minor']=max(0,-$b['available_minor']); $b['available_minor']=max(0,$b['available_minor']); }
        $backing['debt_minor']=max(0,-$backing['available_minor']); $backing['available_minor']=max(0,$backing['available_minor']);
        return ['balances'=>array_values($balances),'backing'=>$backing,'entries'=>$entries,'withdrawable'=>false,'currency_policy'=>'same_currency'];
    }

    private function nativeLoss(Credit $c): int
    {
        return $this->loss($c,true);
    }

    public function fxReserved(): int
    {
        return (int) CreditUse::where('state','reserved')->whereNotNull('tender_aud_minor')
            ->get(['amount_minor','tender_aud_minor'])->sum(fn($u)=>max(0,$u->tender_aud_minor-$u->amount_minor));
    }

    /** Caller holds its checkout transaction. Reserve credit once, without calling it a discount. */
    public function reserve(User $user, array $bookingIds, ?string $quoteId = null): int
    {
        app(FinancialHandoverAccounting::class)->lockPayoutOwner();
        User::whereKey($user->id)->lockForUpdate()->firstOrFail();
        $payments=Payment::whereIn('booking_id',$bookingIds)->where('user_id',$user->id)->where('status','pending')->where('method','online')->whereIn('type',['full','deposit'])->orderBy('id')->lockForUpdate()->get();
        if ($payments->isEmpty()) return 0;
        abort_unless($payments->every(fn($p)=>($p->financial_context['operator']??'')==='bookboll'
            || (($p->financial_context['operator']??'')==='provider' && ($p->financial_context['wallet_version']??0)===2
                && (int)($p->financial_context['business_id']??0)>0)),422,'Booking credit requires a current pooled-wallet booking.');
        return $this->reservePayments($user, $payments, $quoteId);
    }

    /** Reserve from the same locked lots used by bookings and bank refunds. */
    public function reserveSale(User $user, Payment $payment, string $quoteId): ?Payment
    {
        return DB::transaction(function () use ($user, $payment, $quoteId) {
            app(FinancialHandoverAccounting::class)->lockPayoutOwner();
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            abort_unless((int)$payment->user_id === (int)$user->id
                && in_array($payment->source_type, ['event_join', 'membership'], true), 403);
            if ($id = $payment->financial_context['booking_credit_tender_id'] ?? null) {
                $tender = Payment::findOrFail($id);
                abort_unless(($tender->financial_context['credit_quote_id'] ?? null) === $quoteId, 409, 'This payment already has a credit reservation.');
                return $tender;
            }
            abort_unless($payment->status === 'pending' && $payment->method === 'online', 409, 'This payment cannot reserve credit.');
            $this->reservePayments($user, collect([$payment]), $quoteId);
            return Payment::findOrFail($payment->fresh()->financial_context['booking_credit_tender_id']);
        });
    }

    private function reservePayments(User $user, $payments, ?string $quoteId): int
    {
        abort_unless($payments->pluck('currency')->unique()->count()===1,422,'Choose one booking currency per checkout.');
        $currency=$payments->first()->currency;
        $quote=DB::table('customer_credit_quotes')->where('id',$quoteId)->where('user_id',$user->id)->lockForUpdate()->first();
        abort_unless($quote && !$quote->reserved_at && now()->lt($quote->expires_at) && $quote->currency===$currency
            && (int)$quote->due_minor===$payments->sum(fn($p)=>Money::toMinor($p->amount,$currency)),409,'Review a fresh credit quote before paying.');
        $balance=collect($this->statement($user)['balances'])->firstWhere('currency',$currency);
        $available=(int)($balance['available_minor']??0);
        abort_unless($quote->native_minor>0 && $quote->native_minor<=$available && $quote->aud_minor>0,409,'Available credit changed. Refresh your quote.');
        $fxCapacity=null; $fxNeeded=0;
        $credits=Credit::where('user_id',$user->id)->where(fn($q)=>$q->where('native_currency',$currency)->orWhere(fn($q)=>$q->whereNull('native_currency')->where('currency',$currency)))->orderBy('id')->lockForUpdate()->with(['payment.paymentRefund','refund','uses','game','request'])->get()->filter(fn($c)=>$this->ready($c));
        $total=0; $nativeLeft=(int)$quote->native_minor; $audAllocated=0;
        foreach ($payments as $p) {
            $gross=Money::toMinor($p->amount,$currency); $take=min($gross,$nativeLeft);
            if ($take<=0) break;
            $aud=intdiv(($total+$take)*(int)$quote->aud_minor,(int)$quote->native_minor)-$audAllocated;
            abort_unless($aud>0,422,'This booking is too small for a credit allocation.');
            $fee=$p->booking_id ? SettlementWalletLedger::bookingFee($p) : (int)($p->financial_context['net_fee_minor'] ?? 0);
            $creditFee=(int)round($fee*$take/max(1,$gross));
            $context=$p->financial_context??[];
            // Dashboard collection commission applies only to newly collected cash.
            if (!empty($context['online_collection_fee'])) $creditFee=0;
            if (isset($context['tax'])) $context['tax_offset_minor'] = $p->type === 'remaining' ? $context['tax']['total_minor'] - $gross : 0;
            $creditContext=array_merge($context,['total_minor'=>$take,'net_fee_minor'=>$creditFee,'booking_credit'=>true,'processing_fee_policy'=>null,
                'credit_aud_minor'=>$aud,'credit_quote_id'=>$quote->id,'credit_rate'=>json_decode($quote->rate,true)]);
            if ($p->type==='deposit') $creditContext['deposit_minor']=$take;
            $tender=Payment::create(['booking_id'=>$p->booking_id,'user_id'=>$user->id,'type'=>$p->type,'method'=>'account_credit','status'=>'pending',
                'payment_id'=>'CREDIT-'.\Illuminate\Support\Str::uuid(),
                'source_type'=>$p->booking_id?'booking_credit':$p->source_type,'amount'=>Money::toMajor($take,$currency),'currency'=>$currency,'date'=>now()->toDateString(),
                'recipient'=>$p->recipient,'notes'=>'Booking credit reserved','financial_context'=>$creditContext]);
            $left=$take; $allocated=0; $audFee=(int)round($aud*$creditFee/max(1,$take));
            foreach ($credits as $c) {
                $uses=CreditUse::where('credit_id',$c->id)->whereIn('state',['reserved','spent','refund_pending'])->lockForUpdate()->get();
                $nativeRemaining=($c->native_amount_minor ?? $c->amount_minor)-$this->nativeLoss($c)-CustomerCreditBankRefunds::reserved($c,true)-(int)$uses->sum(fn($u)=>$u->native_amount_minor ?? $u->amount_minor);
                $backingRemaining=$c->amount_minor-$this->loss($c)-CustomerCreditBankRefunds::reserved($c)-(int)$uses->sum('amount_minor');
                $part=min($left,max(0,$nativeRemaining));
                if (!$part) continue;
                $backing=intdiv($part*max(0,$backingRemaining),$nativeRemaining);
                $partAud=intdiv(($allocated+$part)*$aud,$take)-intdiv($allocated*$aud,$take);
                $partFee=intdiv(($allocated+$part)*$audFee,$take)-intdiv($allocated*$audFee,$take);
                abort_unless($partAud>0,422,'This credit allocation is below one settlement cent. Use credit on a larger booking.');
                $fxNeeded+=($c->metadata['reserve_policy']??'')==='bookboll_guarantee_v2'?0:max(0,$partAud-$backing);
                if ($fxNeeded && $fxCapacity===null) {
                    $account=BookbollTreasuryAccount::where('mode','recorded')->lockForUpdate()->first();
                    $fxCapacity=$account?app(BookbollWallet::class)->balances($account)['operating_minor']:0;
                    // Earlier lots in this checkout may already have reserved a top-up.
                    $fxCapacity+=max(0,$fxNeeded-max(0,$partAud-$backing));
                }
                abort_unless($fxNeeded<=($fxCapacity??0),409,'Bookboll needs more cleared funds to cover the credit exchange rate. You can pay online instead.');
                CreditUse::create(['credit_id'=>$c->id,'booking_id'=>$p->booking_id,'payment_id'=>$tender->id,'amount_minor'=>$backing,
                    'native_amount_minor'=>$part,'tender_aud_minor'=>$partAud,'fee_minor'=>$partFee,'state'=>'reserved',
                    'metadata'=>['quote_id'=>$quote->id,'currency'=>$currency,'fx_payer'=>'bookboll','policy'=>'native-credit-v1']]);
                $left-=$part; $allocated+=$part;
                if (!$left) break;
            }
            abort_unless($left===0,409,'Booking credit changed. Please try again.');
            $context['total_minor']=$gross-$take; $context['net_fee_minor']=$fee-$creditFee;
            $context['booking_credit_tender_id']=$tender->id;
            if (isset($context['tax_offset_minor'])) $context['tax_offset_minor'] += $take;
            if ($p->source_type==='event_join') {
                $creditContext['host_credit_minor']=$take-$creditFee;
                $creditContext['platform_fee_minor']=$creditFee;
                $tender->update(['financial_context'=>$creditContext]);
                $context['host_credit_minor']=$gross-$take-($fee-$creditFee);
                $context['platform_fee_minor']=$fee-$creditFee;
            }
            if ($p->type==='deposit') $context['deposit_minor']=$gross-$take;
            $p->update(['amount'=>Money::toMajor($gross-$take,$currency),'financial_context'=>$context,'status'=>$gross===$take?'cancelled':'pending']);
            $p->ownedAllocations()->delete();
            $plan=\App\Support\OwnedVenueAllocation::plan($p->getAttributes(),$context) ?? \App\Support\ProviderOnlineAllocation::plan($p->getAttributes(),$context);
            if ($plan) $p->ownedAllocations()->createMany($plan);
            $nativeLeft-=$take; $total+=$take; $audAllocated+=$aud;
        }
        abort_unless($audAllocated===(int)$quote->aud_minor && !$nativeLeft,409,'Credit quote allocation did not reconcile.');
        DB::table('customer_credit_quotes')->where('id',$quote->id)->update(['reserved_at'=>now(),'updated_at'=>now()]);
        return $total;
    }

    public function consumeBookings(array $bookingIds): void
    {
        $this->consumePayments(Payment::whereIn('booking_id',$bookingIds)->where('method','account_credit')->pluck('id')->all());
    }

    public function consumePayments(array $paymentIds): void
    {
        app(FinancialHandoverAccounting::class)->lockPayoutOwner();
        foreach (CreditUse::whereIn('payment_id',$paymentIds)->where('state','reserved')->with('credit.payment')->orderBy('id')->get() as $use) {
            User::whereKey($use->credit->user_id)->lockForUpdate()->firstOrFail();
            $use=CreditUse::whereKey($use->id)->lockForUpdate()->firstOrFail();
            if ($use->state!=='reserved') continue;
            $credit=$use->credit;
            $source=Payment::whereKey($credit->payment_id)->lockForUpdate()->firstOrFail();
            $credit->setRelation('payment',$source); $cost=$source->processing_cost;
            abort_unless($this->ready($credit) && $this->loss($credit)===0,409,'Reserved credit needs review before this payment can be confirmed.');
            $settlement=$use->tender_aud_minor ?? $use->amount_minor; $fee=$use->fee_minor;
            $use->update(['state'=>'spent','settlement_minor'=>$settlement,'settlement_fee_minor'=>$fee]);
            $this->postUse($use,false);
        }
        foreach (Payment::whereIn('id',$paymentIds)->where('method','account_credit')->where('status','pending')->get() as $payment) {
            $payment->update(['status'=>'paid','paid_at'=>now(),'notes'=>'Paid with Bookboll credit']);
            if ($payment->booking?->loyalty_quote_id && ($quote=\App\Models\LoyaltyCheckoutQuote::where('quote_id',$payment->booking->loyalty_quote_id)->first())) app(LoyaltyRedemptionService::class)->consume($quote,$payment->booking_id);
        }
    }

    /** Lost backing already spent must not become a company withdrawal. Future
     * unspent host credit offsets that debt only after its own cash has cleared. */
    public function backingRisk(): array
    {
        $credits=Credit::with(['payment.paymentRefund','refund','uses.payment','game','request'])->orderBy('id')->get();
        $pendingRecovery=[]; $providerDebt=[];
        foreach ($credits as $c) {
            if (!$this->loss($c)) continue;
            foreach ($c->uses->where('state','refund_pending')->sortBy('id') as $use) {
                $ctx=$use->payment?->financial_context??[];
                if (($ctx['operator']??'')!=='provider') continue;
                $business=(int)($ctx['business_id']??0);
                if (!array_key_exists($business,$providerDebt)) {
                    $wallet=\App\Models\BusinessWallet::where('business_id',$business)->where('currency','AUD')->first();
                    $providerDebt[$business]=$wallet ? max(0,-app(BusinessWalletLedger::class)->balances($wallet)['available_minor']) : 0;
                }
                // The recipient reversal has already debited Bookboll's fee.
                // Only the provider share still awaiting recovery is unbacked;
                // count each business's debt once across all affected lots.
                $unfunded=min($providerDebt[$business],max(0,$use->settlement_minor-$use->settlement_fee_minor));
                $pendingRecovery[$c->id]=($pendingRecovery[$c->id]??0)+$unfunded;
                $providerDebt[$business]-=$unfunded;
            }
        }
        $groups=$credits->groupBy(fn($c)=>$c->user_id.':'.$c->currency);
        $result=['hold_minor'=>0,'entries'=>[]];
        foreach ($groups as $credits) {
            if (!$credits->contains(fn($c)=>$c->amount_minor-$this->loss($c)-(int)$c->uses->where('state','spent')->sum('amount_minor')-($pendingRecovery[$c->id]??0)<0)) continue;
            $debt=0; $cover=0; $evidence=[];
            foreach ($credits as $c) {
                $cost=$c->payment?->processing_cost??[];
                $backing=($c->source_type==='refund_credit' || ($c->metadata['funding']??'')==='credit_transfer') ? $c->amount_minor : max(0,(int)($cost['settlement_payment_minor']??0)-(int)($cost['settlement_bookboll_fee_minor']??0));
                $spent=(int)$c->uses->where('state','spent')->sum('amount_minor');
                $remaining=$c->amount_minor-$this->loss($c)-CustomerCreditBankRefunds::reserved($c)-$spent-($pendingRecovery[$c->id]??0);
                if ($remaining<0) {
                    $loss=(int)ceil(-$remaining*$backing/max(1,$c->amount_minor));
                    $debt+=$loss; $evidence[]=['payment_id'=>$c->payment_id,'credit_id'=>$c->id,'debt_minor'=>$loss,
                        'pending_provider_recovery_minor'=>$pendingRecovery[$c->id]??0];
                } elseif ($remaining>0 && $this->ready($c) && $this->banked($c) && ($c->source_type==='refund_credit' || app(BookbollWallet::class)->fundingAvailable($c->payment))) {
                    $reserved=(int)$c->uses->where('state','reserved')->sum('amount_minor');
                    $cover+=intdiv(max(0,$remaining-$reserved)*$backing,max(1,$c->amount_minor));
                }
            }
            if ($debt) {
                $held=max(0,$debt-$cover); $result['hold_minor']+=$held;
                $result['entries'][]=['user_id'=>$credits->first()->user_id,'currency'=>$credits->first()->currency,
                    'debt_minor'=>$debt,'cleared_backing_minor'=>min($debt,$cover),'hold_minor'=>$held,'sources'=>$evidence];
            }
        }
        return $result;
    }

    /** Called while the shared payout-owner lock is held. Pooled cash belonging
     * to other customers cannot cover a spent-credit source reversal. */
    public function assertPayoutBacking(): void
    {
        abort_if(app(PayoutReconciliation::class)->unmatchedReturns() > 0, 409,
            'Check customer card refunds against the Bookboll ledger before paying out.');
        $balances = $this->payoutBalances();
        abort_unless(empty($balances['missing_account']) && ($balances['negative_minor'] ?? 0) >= 0,
            409,'Customer credit backing has a shortfall. Recover or fund it before sending payouts.');
    }

    public function payoutBalances(): ?array
    {
        if (!Credit::exists()) return null;
        $account = BookbollTreasuryAccount::where('mode', 'recorded')->first();
        return $account ? app(BookbollWallet::class)->balances($account) : ['missing_account' => true];
    }

    /** AUD backing belongs to the credit ledger, including holds and host earnings.
     * Moving credit between available and reserved never changes company cash. */
    public function protectedPool(): array
    {
        // Decision holds are a breakdown of pending funds, never an extra debit.
        $pool=['outstanding_minor'=>0,'cleared_minor'=>0,'pending_minor'=>0,'reserved_minor'=>0,'card_pending_minor'=>0,'return_pending_minor'=>0,
            'awaiting_decision_minor'=>0,'card_requested_minor'=>0,'unverified_reserves'=>0];
        $held = [];
        $issued = [];
        foreach (Credit::with(['payment.paymentRefund','refund','uses','game','request','bankRefunds'])->get() as $credit) {
            $used=(int)$credit->uses->whereIn('state',['spent','refund_pending'])->sum('amount_minor');
            $bank=$credit->bankRefunds->whereNotIn('status',['failed','canceled']);
            $remaining=max(0,$credit->amount_minor-$this->loss($credit)-$used-(int)$bank->sum('backing_minor'));
            $pool['return_pending_minor']+=(int)$credit->uses->where('state','refund_pending')->sum('amount_minor');
            $pool['card_pending_minor']+=(int)$bank->where('status','!=','succeeded')->sum('backing_minor');
            $reserved=min($remaining,(int)$credit->uses->where('state','reserved')->sum('amount_minor'));
            $pool['reserved_minor']+=$reserved;
            $pool['outstanding_minor']+=$remaining;
            $state=RefundDecisions::state($credit);
            if ($state==='credit_accepted' && !empty($credit->metadata['accepted_after_failure'])) {
                if ($bank->isNotEmpty()) $pool['unverified_reserves']++;
                $held[$credit->refund_id]=($held[$credit->refund_id]??0)+$credit->amount_minor;
            }
            if ($state) {
                $issued[$credit->refund_id]=($issued[$credit->refund_id]??0)+$credit->amount_minor;
                if ($credit->user_id != $credit->payment?->user_id || $credit->currency !== 'AUD'
                    || $credit->linkedRefund()?->status !== 'succeeded') $pool['unverified_reserves']++;
            }
            if ($state && $state !== 'credit_accepted') {
                if (!in_array($state, ['awaiting_decision','card_requested'],true)) {
                    $pool['unverified_reserves']++;
                } else {
                    $pool[$state.'_minor']+=$remaining;
                    // Bank returns already moved out of remaining. Pending returns are
                    // protected in card_pending, completed ones discharge the liability.
                    $delivered = $state==='card_requested' ? (int)$bank->sum('backing_minor') : 0;
                    if ($delivered && ($bank->count()!==1 || $delivered!==$credit->amount_minor
                        || !RefundCardDelivery::authorized($credit) || $bank->first()->amount_minor!==$credit->native_amount_minor
                        || $bank->first()->charge_id!==$credit->payment->charge_id)) $pool['unverified_reserves']++;
                    $held[$credit->refund_id]=($held[$credit->refund_id]??0)+$remaining+$delivered;
                }
            }
            if ($credit->amount_minor <= 0 && !$credit->revoked_at && $credit->payment?->status === 'paid') {
                $pool['unverified_reserves']++;
            }
            $bucket=$remaining && $this->ready($credit) && $this->banked($credit) ? 'cleared_minor' : 'pending_minor';
            $pool[$bucket]+=$remaining-$reserved;
        }
        // Check the approval independently so a missing lot cannot silently release its backing.
        foreach (\App\Models\PaymentRefund::whereNotNull('credit_context->decision->state')
            ->get(['id','credit_context']) as $refund) {
            $decision = $refund->credit_context['decision'];
            $expected = (int)($decision['backing_minor']??0);
            if ($expected <= 0 || ($issued[$refund->id]??0) !== $expected
                || ($decision['state'] !== 'credit_accepted' && ($held[$refund->id]??0) !== $expected)) {
                $pool['unverified_reserves']++;
            }
        }
        $pool['protected_minor']=$pool['outstanding_minor']+$pool['card_pending_minor']+$pool['return_pending_minor'];
        return $pool;
    }

    public function backingLoss(Credit $credit): int
    {
        return $this->loss($credit);
    }

    private function postUse(CreditUse $use, bool $reverse): void
    {
        $p=$use->payment; $context=$p->financial_context; $source=$use->credit->payment;
        if ($p->source_type==='event_join') {
            // Event credit remains a customer liability. Transfer the host's
            // portion into an event earnings lot; only the fee is income.
            $account=BookbollTreasuryAccount::firstOrCreate(['mode'=>'recorded'],['currency'=>'AUD']);
            $sign=$reverse?-1:1;
            $income=$use->settlement_fee_minor-($use->settlement_minor-$use->amount_minor);
            $account->entries()->firstOrCreate(['event_key'=>'event-credit:'.$use->id.($reverse?':return':'')],[
                'payment_id'=>$source->id,'type'=>$reverse?'event_credit_return':'event_credit_income',
                'amount_minor'=>$sign*$income,'description'=>$reverse?'Event credit returned':'Event fee · paid with credit',
                'metadata'=>['credit_use_id'=>$use->id,'credit_payment_id'=>$p->id,'hosted_game_id'=>$context['hosted_game_id']]]);
            return;
        }
        $label=$p->booking?->booking_id ?: ($context['membership_title']??$p->payment_id);
        $company=($context['operator']??'')==='bookboll' ? $use->settlement_minor : $use->settlement_fee_minor;
        $retained=$reverse && ($context['operator']??'')==='provider' && !empty($use->metadata['return_retains_platform_fee']);
        if($retained)$company=0;
        $provider=$use->settlement_minor-$company; $sign=$reverse?-1:1; $suffix=$reverse?':return':'';
        if ($provider) {
            $ledger=app(BusinessWalletLedger::class); $w=$ledger->wallet((int)$context['business_id'],'AUD');
            // A return cancels the same held share; it must not create temporary
            // provider debt while the original seven-day credit is processing.
            $original=$reverse?$w->entries()->where('event_key','booking-credit:'.$use->id)->first():null;
            $available=$reverse?($original?->available_at ?? now()):now()->addDays(7);
            $ledger->entry($w,'booking-credit:'.$use->id.$suffix,$reverse?'booking_credit_return':'booking_credit_payment',$sign*($provider-($retained?$use->settlement_fee_minor:0)),$available,[
                'booking_id'=>$use->booking_id,'payment_id'=>$source->id,'channel'=>$context['channel']??'marketplace',
                'stripe_settlement_required'=>self::reservesReceipt($use->credit) && ($use->credit->metadata['funding']??'')!=='credit_transfer',
                'description'=>($reverse?'Credit returned':'Paid with credit').' · '.$label,
                'metadata'=>['credit_use_id'=>$use->id,'credit_payment_id'=>$p->id,'source_payment_id'=>$source->id,
                    'retained_platform_fee_minor'=>$retained?$use->settlement_fee_minor:0,
                    'release_policy'=>self::reservesReceipt($use->credit)?'customer_credit_reserve':'cleared_customer_credit']]);
        }
        if($retained && $use->settlement_fee_minor) {
            $ledger->entry($w,'booking-credit:'.$use->id.':return:fee','retained_fee',-$use->settlement_fee_minor,now(),[
                'booking_id'=>$use->booking_id,'payment_id'=>$source->id,'stripe_settlement_required'=>false,
                'description'=>'Original platform fee retained on provider credit refund',
                'metadata'=>['credit_use_id'=>$use->id,'credit_payment_id'=>$p->id,'retained_platform_fee_minor'=>$use->settlement_fee_minor]]);
        }
        $fx=$use->settlement_minor-$use->amount_minor;
        if ($fx) {
            $account=BookbollTreasuryAccount::firstOrCreate(['mode'=>'recorded'],['currency'=>'AUD']);
            BookbollTreasuryEntry::firstOrCreate(['event_key'=>'booking-credit-fx:'.$use->id.$suffix],[
                'account_id'=>$account->id,'type'=>$reverse?'booking_credit_fx_return':'booking_credit_fx','amount_minor'=>-$sign*$fx,
                'payment_id'=>$source->id,'description'=>($reverse?'Reversed credit exchange difference':'Credit exchange difference').' · '.$label,
                'metadata'=>['credit_use_id'=>$use->id,'booking_id'=>$use->booking_id,'credit_payment_id'=>$p->id,'payer'=>'bookboll',
                    'backing_aud_minor'=>$use->amount_minor,'tender_aud_minor'=>$use->settlement_minor]]);
        }
        if ($company) {
            $account=BookbollTreasuryAccount::firstOrCreate(['mode'=>'recorded'],['currency'=>'AUD']);
            BookbollTreasuryEntry::firstOrCreate(['event_key'=>'booking-credit:'.$use->id.$suffix],[
                'account_id'=>$account->id,'type'=>$reverse?'booking_credit_return':'booking_credit_income','amount_minor'=>$sign*$company,
                'payment_id'=>$source->id,'description'=>($reverse?'Credit returned':'Paid with credit').' · '.$label,
                'metadata'=>['credit_use_id'=>$use->id,'booking_id'=>$use->booking_id,'credit_payment_id'=>$p->id]]);
        }
    }

    public function cancelBooking(Booking $booking, bool $refundPaid, bool $refundDeposit = false, bool $retainPlatformFee = false): void
    {
        $this->returnPayments(Payment::where('booking_id',$booking->id)->where('method','account_credit')->pluck('id')->all(), $refundPaid, $refundDeposit, $retainPlatformFee);
    }

    public function returnPayments(array $paymentIds, bool $refundPaid = true, bool $refundDeposit = true, bool $retainPlatformFee = false): void
    {
        app(FinancialHandoverAccounting::class)->lockPayoutOwner();
        foreach (CreditUse::whereIn('payment_id',$paymentIds)->whereIn('state',['reserved','spent'])->with('credit')->orderBy('id')->get() as $use) {
            User::whereKey($use->credit->user_id)->lockForUpdate()->firstOrFail();
            $use=CreditUse::whereKey($use->id)->lockForUpdate()->firstOrFail();
            if ($use->state==='spent' && (!$refundPaid || ($use->payment->type==='deposit' && !$refundDeposit))) continue;
            $returnShortfall=0;
            if ($use->state==='spent') {
                $ctx=$use->payment->financial_context;
                $wallet=($ctx['operator']??'')==='provider'?app(BusinessWalletLedger::class)->wallet((int)$ctx['business_id'],'AUD'):null;
                $before=$wallet?app(BusinessWalletLedger::class)->balances($wallet)['owed_minor']:0;
                $use->update(['metadata'=>array_merge($use->metadata??[],['return_retains_platform_fee'=>$retainPlatformFee])]);
                $this->postUse($use,true);
                $after=$wallet?app(BusinessWalletLedger::class)->balances($wallet)['owed_minor']:0;
                // Only this return's new shortfall is guaranteed, not a debt
                // that the receiving business already owed for another receipt.
                // An unsubmitted payout only reserves cash. Cancelling that
                // request releases it; it is not money advanced to a provider.
                $returnShortfall=max(0,$after-$before);
            }
            $paid=$use->state==='spent';
            $use->update(['state'=>$paid && $use->payment->source_type!=='event_join'?'refund_pending':'returned','metadata'=>array_merge($use->metadata??[],[
                'return_provider_shortfall_minor'=>$returnShortfall,
                'return_reserve_policy'=>'bookboll_guarantee_v2',
            ])]);
            $use->payment->update(['status'=>$paid?'refunded':'cancelled']);
        }
        $this->reconcileReturns();
    }

    /** Refund reversals debit recipients first. Bookboll guarantees new returns
     * regardless of the original credit source; the debt still reduces payouts.
     * Historical pending returns without a guarantee keep their recovery gate. */
    public function reconcileReturns(?int $bookingId=null): void
    {
        DB::transaction(function()use($bookingId){
            app(FinancialHandoverAccounting::class)->lockPayoutOwner();
            $uses=CreditUse::where('state','refund_pending')->when($bookingId,fn($q)=>$q->where('booking_id',$bookingId))->orderBy('id')->lockForUpdate()->get();
            foreach($uses as $use){
                User::whereKey($use->credit->user_id)->lockForUpdate()->firstOrFail();
                $ctx=$use->payment->financial_context; $company=($ctx['operator']??'')==='bookboll'?$use->settlement_minor:$use->settlement_fee_minor;
                if(($ctx['operator']??'')==='provider' && !empty($use->metadata['return_retains_platform_fee']))$company=0;
                $guaranteed=($use->metadata['return_reserve_policy']??$use->credit->metadata['reserve_policy']??'')==='bookboll_guarantee_v2';
                $provider=$use->settlement_minor-$company;
                if($provider){
                    $w=app(BusinessWalletLedger::class)->wallet((int)$ctx['business_id'],'AUD');
                    \App\Models\BusinessWallet::whereKey($w->id)->lockForUpdate()->firstOrFail();
                    $shortfall=min($provider,max(0,-app(BusinessWalletLedger::class)->balances($w)['available_minor']));
                    if($guaranteed && isset($use->metadata['return_provider_shortfall_minor']))$shortfall=min($shortfall,(int)$use->metadata['return_provider_shortfall_minor']);
                    if($shortfall && !$guaranteed)continue;
                    if($shortfall){
                        $key='credit-return-advance:'.$use->id;
                        $ledger=app(BusinessWalletLedger::class);
                        $meta=['credit_use_id'=>$use->id,'business_id'=>(int)$ctx['business_id'],'reserve_policy'=>'bookboll_guarantee_v2'];
                        $ledger->entry($w,$key,'credit_refund_advance',$shortfall,now(),['payment_id'=>$use->payment_id,'stripe_settlement_required'=>false,'description'=>'Bookboll guarantee for returned credit','metadata'=>$meta]);
                        $repayment=$ledger->entry($w,$key.':repayment','advance_repayment',-$shortfall,now(),['payment_id'=>$use->payment_id,'stripe_settlement_required'=>false,'description'=>'Returned credit advance owed to Bookboll','metadata'=>$meta]);
                        \App\Models\BusinessWalletDebt::firstOrCreate(['event_key'=>$key],['business_id'=>$w->business_id,'type'=>'credit_refund_advance','currency'=>'AUD','amount_minor'=>$shortfall,'wallet_entry_id'=>$repayment->id,'converted_at'=>now(),'conversion'=>['currency'=>'AUD','amount_minor'=>$shortfall,'credit_use_id'=>$use->id]]);
                        $a=BookbollTreasuryAccount::firstOrCreate(['mode'=>'recorded'],['currency'=>'AUD']);
                        $a->entries()->firstOrCreate(['event_key'=>$key],['payment_id'=>$use->payment_id,'type'=>'credit_refund_advance','amount_minor'=>-$shortfall,'description'=>'Returned credit shortfall · recoverable from provider','metadata'=>$meta]);
                        SystemFeeCollections::schedule($w->business_id);
                    }
                }
                $companyReturn=$company-($use->settlement_minor-$use->amount_minor);
                if($companyReturn>0){
                    $a=BookbollTreasuryAccount::where('mode','recorded')->firstOrFail();
                    if(!$guaranteed && app(BookbollWallet::class)->balances($a)['negative_minor']<0)continue;
                }
                $use->update(['state'=>'returned','metadata'=>array_merge($use->metadata??[],['refund_backing_confirmed_at'=>now()->toIso8601String()])]);
            }
        });
    }
}
