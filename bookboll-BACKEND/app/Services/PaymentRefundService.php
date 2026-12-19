<?php
namespace App\Services;

use App\Models\Payment;
use App\Models\Booking;
use App\Models\PaymentRefund;
use App\Models\WalletTransaction;
use App\Support\Money;
use App\Support\RefundPortion;
use App\Support\PaymentRefundAccess;
use App\Support\PaymentReportRules;
use App\Support\StripeDocumentLink;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Refunds use reconciled receipt amounts and preserve the original wallet allocation. */
final class PaymentRefundService
{
    public function __construct(private StripeRefundGateway $gateway, private PaymentDetailService $details, private PaymentReportService $report) {}

    private function authorize($actor): void
    {
        abort_unless(PaymentRefundAccess::canRefund($actor), 403, 'Credit refund permission is required.');
        abort_if(config('preview.enabled') && !\App\Support\WorkspaceStripeSandbox::enabled(), 409, 'Online refunds are currently unavailable. No refund has been submitted.');
        app(\App\Support\PaymentReleaseGate::class)->assertReady('refunds');
    }

    private function charge(Payment $payment): array
    {
        abort_unless($payment->method === 'online' && ($payment->charge_id || $payment->payment_intent_id), 422, 'This record has no Stripe online payment to refund.');
        $account = $payment->financial_context['stripe_account_id'] ?? null;
        $charge = $this->gateway->charge($payment->charge_id, $payment->payment_intent_id, $account);
        abort_unless(($charge['paid'] ?? false) && ($charge['captured'] ?? false), 422, 'The Stripe payment has not been captured.');
        if (!empty($charge['disputed'])) {
            // Stripe keeps charge.disputed=true after a win. Verify the current
            // dispute and its explicit refund eligibility, never the saved status alone.
            $id = $payment->processor_adjustment['dispute_id'] ?? null;
            $dispute = $id ? $this->gateway->dispute($id, $account) : null;
            abort_unless($dispute && ($dispute['charge'] ?? null) === $charge['id']
                && ($dispute['status'] ?? '') === 'won' && ($dispute['is_charge_refundable'] ?? false) === true,
                422, 'Stripe has not confirmed this disputed payment is refundable. Resolve or refresh its dispute first.');
        }
        // Separate transfers cannot be reversed safely without durable transfer links.
        abort_if(!empty($charge['transfer_group']) && empty($charge['transfer_data']['destination'])
            && ($payment->financial_context['operator'] ?? '') === 'provider', 422, 'This payment uses separate transfers. Review and reverse its transfers in Stripe before refunding.');
        return [app(CustomerCreditBankRefunds::class)->withoutCashouts($charge), $account];
    }

    /** All rows affected by this charge, including explicitly linked ledger children. */
    public function chargePayments(Payment $source, array $charge)
    {
        $intent = $charge['payment_intent'] ?? $source->payment_intent_id;
        if (is_array($intent)) $intent = $intent['id'];
        $payments = Payment::where(function ($q) use ($source, $charge, $intent) {
            $q->where('id', $source->id)->orWhere('charge_id', $charge['id']);
            if ($intent) $q->orWhere('payment_intent_id', $intent);
        })->with(['booking','subscription','ownedAllocations'])->get();
        $ids = $payments->modelKeys();
        $bookings = $payments->pluck('booking_id')->filter()->unique();
        $subscriptions = $payments->pluck('subscription_id')->filter()->unique();
        $siblings = $bookings->isEmpty() && $subscriptions->isEmpty() ? collect() : Payment::where(function ($q) use ($bookings, $subscriptions) {
            $q->whereIn('booking_id', $bookings)->orWhereIn('subscription_id', $subscriptions);
        })->with(['booking','subscription','ownedAllocations'])->get();
        foreach ($siblings->groupBy(fn ($p) => $p->booking_id ? 'b'.$p->booking_id : 's'.$p->subscription_id) as $group) {
            $booking = $group->first()->booking;
            $facts = $booking ? array_merge($booking->getAttributes(), ['financial_context'=>$booking->financial_context ?? [], 'creation_context'=>$booking->creation_context ?? []]) : [];
            // Also include an unambiguous conserving legacy pair. Do not leave its
            // stored child statuses paid after its original receipt is refunded.
            foreach (PaymentReportRules::rows($group->map(fn ($p) => $this->report->raw($p))->all(), $facts) as $row) {
                $links = $row['source_receipt_ids'] ?? [];
                if ($links && !array_diff(array_map('intval', $links), $ids)) {
                    $child = $group->firstWhere('id', (int)($row['source_payment_id'] ?? $row['id']));
                    if ($child) $payments->push($child);
                }
            }
        }
        return $payments->unique('id')->sortBy('id')->values();
    }

    private function assertWalletSafe($payments): void
    {
        $bookings = $payments->pluck('booking_id')->filter()->unique()->map(fn ($id) => (string)$id)->all();
        $subscriptions = $payments->map(fn ($p) => $p->subscription?->uuid)->filter()->unique()->all();
        if (!$bookings && !$subscriptions) return;
        // Legacy wallet credits lack a receipt/charge foreign key. Matching just a
        // booking (or recurring subscription) could reverse a different collection.
        $hasCredits = WalletTransaction::where('direction', 'credit')->where(function ($q) use ($bookings, $subscriptions) {
            $q->where(fn ($b) => $b->where('type','booking_online')->whereIn('source_id', $bookings))
                ->orWhere(fn ($s) => $s->where('type','subscription_online')->whereIn('source_id', $subscriptions));
        })->exists();
        abort_if($hasCredits, 409, 'This payment has legacy provider-wallet credits without an exact Stripe receipt link. Reconcile its wallet and payout reversal before issuing a refund. No refund has been submitted.');
    }

    private function facts($payments): array
    {
        return $payments->map(fn ($p) => ['id'=>$p->id, 'amount'=>$p->amount, 'currency'=>$p->currency, 'status'=>$p->status,
            'method'=>$p->method, 'type'=>$p->type, 'charge_id'=>$p->charge_id, 'payment_intent_id'=>$p->payment_intent_id,
            'processing_cost'=>$p->processing_cost, 'financial_context'=>$p->financial_context, 'allocations'=>$p->ownedAllocations->toArray()])->values()->all();
    }

    private function plan($actor, Payment $source, ?int $bookingScope = null): array
    {
        [$charge, $account] = $this->charge($source);
        $payments = $this->chargePayments($source, $charge);
        if ($actor) {
            $visible=$this->report->authorizedQuery($actor)->whereIn('id',$payments->modelKeys())->pluck('id')->all();
            abort_if(array_diff($payments->modelKeys(),$visible),403,'This checkout includes records outside your assigned access. Ask an authorised manager to refund it.');
        }
        $this->assertWalletSafe($payments);
        if ($bookingScope === null) {
            $authorized = $this->report->authorizedQuery($actor)->whereIn('id', $payments->modelKeys())->count();
            abort_unless($authorized === $payments->count(), 403, 'This Stripe payment includes records outside your access.');
        }
        $currency = strtoupper($charge['currency']);
        [$sum, $scopedAmount] = $this->chargeTotals($payments, $currency, $bookingScope);
        abort_unless($sum === (int)$charge['amount'], 422, 'The Stripe charge amount does not match all linked records. Review the payment before refunding.');
        if ($bookingScope) $payments = $payments->where('booking_id', $bookingScope)->values();
        if ($actor && $bookingScope) abort_unless($payments->isNotEmpty()
            && $this->report->authorizedQuery($actor)->whereIn('id',$payments->modelKeys())->count()===$payments->count(),403,'This booking is outside your refund access.');
        $facts = $this->facts($payments);
        $fingerprint = hash('sha256', json_encode([$charge['id'], $account, $charge['amount'], $charge['amount_refunded'] ?? 0, $facts]));
        return compact('charge','account','payments','currency','fingerprint','facts','scopedAmount');
    }

    public function chargeTotals($payments, string $currency, ?int $bookingScope = null): array
    {
        $sum = 0;
        $scopedAmount = 0;
        foreach ($payments->groupBy(fn ($p) => $p->booking_id ? 'b'.$p->booking_id : ($p->subscription_id ? 's'.$p->subscription_id : 'p'.$p->id)) as $group) {
            $booking = $group->first()->booking;
            $facts = $booking ? array_merge($booking->getAttributes(), ['financial_context'=>$booking->financial_context ?? [], 'creation_context'=>$booking->creation_context ?? []]) : [];
            foreach (PaymentReportRules::rows($group->map(fn ($p) => $this->report->raw($p))->all(), $facts) as $row) {
                if ($row['row_kind'] === 'receipt') continue;
                abort_unless($row['currency'] === $currency && $row['method'] === 'online', 422, 'The linked records do not match this Stripe payment. Review them before refunding.');
                $minor = Money::toMinor($row['amount'], $currency);
                $sum += $minor;
                if ($bookingScope && (int) $booking?->id === $bookingScope) $scopedAmount += $minor;
            }
        }
        return [$sum, $scopedAmount];
    }

    private function checkPortion($actor, array $plan, int $amount): array
    {
        abort_unless(PaymentRefundAccess::platform($actor) && config('refund_decisions.enabled')
            && config('refund_decisions.deliver_cards'),403,'Custom refunds require an administrator and customer refund choices.');
        $p = $plan['payments']->sole();
        $charge = $plan['charge'];
        abort_unless($p->charge_id === $charge['id'] && !$plan['account'] && empty($charge['transfer_data'])
            && empty($charge['disputed']) && empty($charge['amount_refunded']) && empty($charge['refunds']['data'])
            && empty($p->processor_adjustment['dispute_id']) && empty($p->processor_adjustment['loss_minor'])
            && $p->status === 'paid' && !$p->payment_refund_id && $p->method === 'online'
            && ($p->booking_id || $p->source_type === 'membership') && !in_array($p->source_type,['event_join','hosted_game'],true)
            && in_array($p->type,['full','deposit','remaining','booking'],true),409,'Review the original receipt before refunding.');
        $portion = RefundPortion::range($p, $amount);
        $portion['fingerprint'] = hash('sha256',json_encode([$plan['fingerprint'],$portion],JSON_THROW_ON_ERROR));
        return $portion;
    }

    private function approvePortion($actor, array $plan, int $amount, string $fingerprint, string $reason,
                                    string $requestedFor, ?string $feePayer): array
    {
        abort_unless(PaymentRefundAccess::platform($actor),403);
        abort_unless($plan['payments']->count() === 1,422,'Select one booking or membership receipt.');
        $charge = $plan['charge'];
        $approved = Cache::lock('stripe-refund:'.$charge['id'],120)->block(5, function () use ($actor,$plan,$amount,$fingerprint,$reason,$requestedFor,$feePayer,$charge) {
            return DB::transaction(function () use ($actor,$plan,$amount,$fingerprint,$reason,$requestedFor,$feePayer,$charge) {
                app(FinancialHandoverAccounting::class)->lockPayoutOwner();
                $this->lockFinancialBusinesses($plan['payments']);
                $source = $plan['payments']->first();
                if ($source->booking_id) Booking::whereKey($source->booking_id)->lockForUpdate()->firstOrFail();
                $locked = Payment::whereKey($source->id)->with('ownedAllocations')->lockForUpdate()->get();
                $p = $locked->sole();
                $requests = PaymentRefund::where('charge_id',$charge['id'])->lockForUpdate()->get();
                $previous = $requests->where('source_payment_id',$p->id)->where('portion','>',0);
                foreach ($previous as $prior) {
                    if (($prior->credit_context['partial']['fingerprint'] ?? null) !== $fingerprint) continue;
                    abort_unless($prior->amount_minor == $amount && $prior->feePayer() === $feePayer
                        && $prior->reason === $reason && $prior->requested_for === $requestedFor,
                        409,'This refund was already recorded with different details.');
                    return $prior;
                }
                abort_unless($this->facts($locked) === $plan['facts'] && $p->processor_adjustment === $source->processor_adjustment,
                    409,'The payment changed. Review the amount again.');
                $provider = ($p->financial_context['operator'] ?? '') === 'provider';
                abort_unless($provider === ($feePayer !== null),422,'Check who covers the refund fees.');
                if ($requestedFor === 'customer' && $p->booking_id) {
                    abort_if($p->type === 'deposit',422,'Online deposits are non-refundable on customer cancellation.');
                    $saved = DB::table(CustomerBookingCancellation::TABLE)->where('booking_id',$p->booking_id)->value('decision');
                    abort_unless($saved ? json_decode($saved,true)['early'] : CustomerBookingCancellation::timing($p->booking)['early'],
                        422,'The refundable window has closed for this booking.');
                }
                $portion = $this->checkPortion($actor,$plan,$amount);
                abort_unless(hash_equals($portion['fingerprint'],$fingerprint),409,'The refund amount changed. Review it again.');
                abort_if($requests->contains(fn($r)=>!$r->portion && (!$r->booking_scope || $r->booking_scope == $p->booking_id))
                    || $previous->sum('amount_minor') != $portion['start']
                    || $requests->sum('amount_minor') + $amount > $charge['amount'],409,'The refund history needs reconciliation.');
                $funding = app(CreditRefundFunding::class)->preview($locked,false,true,$feePayer==='provider',$feePayer,$portion);
                abort_unless($funding['available'],409,$funding['reason'] ?? 'Check the refund funding.');
                $row = $funding['rows'][0];
                $funding += ['partial'=>$portion,'refund_fee_payer'=>$feePayer,'retain_platform_fee'=>$feePayer==='provider'];
                $refund = PaymentRefund::create([
                    'charge_id'=>$charge['id'],'booking_scope'=>$p->booking_id ?: 0,'portion'=>$portion['end'],
                    'idempotency_key'=>(string)Str::uuid(),'requested_by'=>$actor->id,'requested_for'=>$requestedFor,
                    'source_payment_id'=>$p->id,'payment_ids'=>[$p->id],'amount_minor'=>$amount,'currency'=>$p->currency,
                    'reason'=>$reason,'policy_version'=>5,'before'=>[$p->getAttributes()],'status'=>'submitting',
                    'delivery_method'=>'bookboll_credit','credit_context'=>$funding,
                ]);
                RefundDecisions::open($refund,$funding);
                $refund->update(['status'=>'succeeded','synced_at'=>now()]);
                $ctx = $p->financial_context;
                $total = $ctx['partial_refund'] ?? ['state'=>'refunded','provider_debit_minor'=>0,'bookboll_minor'=>0,'fee_loss_minor'=>0];
                $total['loss_minor'] = $portion['end'];
                $total['fee_loss_minor'] += $portion['fee_minor'];
                $total['retained_fee_minor'] = ($total['retained_fee_minor'] ?? 0) + ($feePayer === 'provider' ? $portion['fee_minor'] : 0);
                $total['provider_loss_minor'] = $portion['end'] - $total['fee_loss_minor'];
                $total['provider_debit_minor'] += $row['provider_debit_minor'];
                $total['bookboll_minor'] += $row['aud_minor'] - $row['provider_debit_minor'];
                $ctx['partial_refund'] = $total;
                Payment::withoutTimestamps(fn()=>$p->forceFill(['financial_context'=>$ctx])->saveQuietly());
                if ($row['provider_debit_minor']) {
                    $ledger = app(BusinessWalletLedger::class);
                    $wallet = $ledger->wallet($row['business_id'],'AUD');
                    $ledger->entry($wallet,'partial-refund:'.$refund->id,'refund',-$row['provider_debit_minor'],now(),[
                        'payment_id'=>$p->id,'stripe_settlement_required'=>false,'description'=>'Partial refund · '.$p->payment_id,
                        'metadata'=>['refund_id'=>$refund->id,'currency'=>$p->currency,'native_minor'=>$amount,'fee_payer'=>$feePayer],
                    ]);
                }
                app(CreditRefundFunding::class)->issue($refund,$funding,$actor->id);
                DB::table('payment_refund_reviews')->where('payment_id',$p->id)->where('status','pending')
                    ->update(['status'=>'resolved','resolved_by'=>$actor->id,'refund_id'=>$refund->id,'updated_at'=>now()]);
                return $refund;
            });
        });
        return $this->details->refundSummary($approved);
    }

    public function preview($actor, int $id, ?int $bookingScope = null, ?int $partial = null): array
    {
        $this->authorize($actor);
        $source = $this->details->find($actor, $id);
        if ($source->source_type==='membership' && $source->method==='account_credit') {
            abort_if($partial !== null,422,'Custom refunds require an online receipt.');
            return app(MembershipCreditPayments::class)->refundPreview($source,false);
        }
        abort_if($source->source_type === EventJoinPaymentService::CHECKOUT_SOURCE, 422, 'Event spot refunds are handled through event cancellation or player cancellation.');
        $whole = $this->plan($actor, $source);
        $plan = $bookingScope ? $this->plan($actor,$source,$bookingScope) : $whole;
        $charge = $plan['charge'];
        $requests=PaymentRefund::where('charge_id',$charge['id'])->get();
        $external=collect($charge['refunds']['data']??[])->contains(fn($r)=>!$requests->contains(fn($saved)=>($r['id']??'')===$saved->stripe_refund_id || ($r['metadata']['bookboll_refund_key']??'')===$saved->idempotency_key));
        abort_if($external || ($charge['amount_refunded']??0)>$requests->whereNotIn('status',['failed','canceled'])->sum('amount_minor'),409,'Stripe has a refund to reconcile before another refund can be issued.');
        $eligible=$plan['payments']->isNotEmpty() && $plan['payments']->every(fn($p)=>$p->status==='paid' && !$p->payment_refund_id);
        abort_if(!$eligible && !$plan['payments']->contains(fn($p)=>$p->payment_refund_id || $p->status==='refunded'),422,'The selected receipts must be paid before a refund.');
        $bookings=$whole['payments']->whereNotNull('booking_id')->groupBy('booking_id')->map(fn($rows,$id)=>[
            'id'=>(int)$id,'reference'=>$rows->first()->booking?->booking_id,'date'=>$rows->first()->booking?->date,
            'status'=>$rows->first()->booking?->status,'amount'=>(float)$rows->sum('amount'),
            'refundable'=>$rows->every(fn($p)=>$p->status==='paid' && !$p->payment_refund_id
                && ($p->financial_context['partial_refund']['loss_minor'] ?? 0) < Money::toMinor($p->amount,$p->currency)),
        ])->values()->all();
        $funding = app(CreditRefundFunding::class);
        $single = $plan['payments']->count() === 1 ? $plan['payments']->first() : null;
        $prior = $plan['payments']->sum(fn($p)=>$p->financial_context['partial_refund']['loss_minor'] ?? 0);
        $custom = $single && $eligible && PaymentRefundAccess::platform($actor) && config('refund_decisions.enabled')
            && config('refund_decisions.deliver_cards') && !$plan['account'] && !$requests->contains(fn($r)=>!$r->portion && (!$r->booking_scope || $r->booking_scope == $single->booking_id))
            && ($single->booking_id || $single->source_type==='membership') && $single->source_type!=='hosted_game';
        $remaining = $single ? Money::toMinor($single->amount,$single->currency) - $prior : 0;
        if ($partial !== null) abort_unless($custom,422,'Select a single eligible booking or membership.');
        if ($custom && $prior && $remaining > 0) $partial ??= $remaining;
        $portion = $partial !== null ? $this->checkPortion($actor,$plan,$partial) : null;
        if ($prior && !$portion) $eligible = false;
        $choices = [];
        if (PaymentRefundAccess::platform($actor) && $plan['payments']->every(fn($p)=>($p->financial_context['operator']??null)==='provider')) {
            foreach (['provider','bookboll'] as $payer) {
                $choices[$payer] = $funding->preview($plan['payments'], false, true, $payer==='provider', $payer, $portion);
            }
        }
        return ['tax'=>$portion ? $portion['tax'] : \App\Support\SaleTax::receipts($plan['payments']),
            'partial_minor'=>$partial, 'custom_allowed'=>$custom && $remaining > 0,
            'remaining_minor'=>$remaining, 'factor'=>Money::factor($plan['currency']),
            'credit_refund'=>$funding->preview($plan['payments'],false,true,false,null,$portion), 'fee_options'=>$choices,
            'customer_choice'=>(bool)config('refund_decisions.enabled'),
            'platform_fee_aud_minor'=>$portion ? RefundPortion::slice($portion,(int)$single->processing_cost['settlement_bookboll_fee_minor']) : (int)$plan['payments']->sum(fn($p)=>$p->processing_cost['settlement_bookboll_fee_minor']??0),
            'eligible'=>$eligible,'booking_scope'=>$bookingScope,'bookings'=>$bookings,
            'selected_booking_ids'=>$plan['payments']->pluck('booking_id')->filter()->unique()->values()->all(),
            'selection_reason'=>$eligible?null:'Choose an unrefunded booking. Some receipts in this checkout have already been refunded.',
            'provider_authority'=>false,
            'fingerprint'=>$portion['fingerprint'] ?? $plan['fingerprint'], 'charge_id'=>$charge['id'], 'currency'=>$plan['currency'],
            'amount'=>Money::toMajor($partial ?? ($bookingScope?$plan['scopedAmount']:$charge['amount']), $plan['currency']), 'amount_minor'=>$partial ?? ($bookingScope?$plan['scopedAmount']:$charge['amount']),
            'payments'=>$plan['payments']->map(fn ($p) => ['id'=>$p->id, 'payment_id'=>$p->payment_id, 'booking_ref'=>$p->booking?->booking_id,
                'amount'=>$p->amount, 'type'=>$p->type])->all(),
            'wallet_fee_policy'=>$plan['payments']->contains(fn($p)=>$p->booking && BusinessWalletLedger::uses($p->booking)),
            'policy_version'=>4,
            'retained_wallet_fee'=>Money::toMajor($plan['payments']->sum(fn($p)=>SettlementWalletLedger::bookingFee($p)),$plan['currency']),
            'cancels_deposit_bookings'=>[],
            'processing_fee_policy'=>$plan['payments']->contains(fn($p)=>StripeProcessingFees::eligible($p)),
            'provider_processing_fee'=>Money::toMajor($plan['payments']->sum(fn($p)=>($p->processing_cost['payer']??'')==='provider'?(int)($p->processing_cost['amount_minor']??0):0),$plan['currency']),
            'processing_fee_pending'=>$plan['payments']->contains(fn($p)=>StripeProcessingFees::eligible($p)&&StripeProcessingFees::payer($p)==='provider'&&($p->processing_cost['status']??'')!=='confirmed'),
            'reverses_provider_transfer'=>!empty($charge['transfer_data']['destination']),
            'refunds_application_fee'=>!empty($charge['application_fee'])];
    }

    public function refund($actor, int $id, string $fingerprint, string $reason, string $requestedFor = 'bookboll', string $delivery = 'bookboll_credit', bool $customerAgreed = false, ?int $bookingScope = null, array $cancelBookingIds = [], ?string $feePayer = null, ?int $partial = null): array
    {
        $this->authorize($actor);
        abort_unless(in_array($requestedFor,['bookboll','provider','customer'],true),422,'Choose who requested the refund.');
        abort_unless($delivery==='bookboll_credit',403,'Bank refunds are available to Platform Admins and Super Admins only from Customer Wallets.');
        if ($feePayer !== null) {
            abort_unless(PaymentRefundAccess::platform($actor),403,'Only platform administrators can assign refund fees.');
            abort_unless(in_array($feePayer,['provider','bookboll'],true),422,'Choose who covers the fees.');
        }
        // The refund action explicitly issues credit; cash conversion is a separate platform operation.
        $source = $this->details->find($actor, $id);
        if ($source->source_type==='membership' && $source->method==='account_credit') {
            abort_if($partial !== null,422,'Custom refunds require an online receipt.');
            abort_if($feePayer !== null,422,'Credit payments have no card processing fee.');
            return app(MembershipCreditPayments::class)->refund($source,$actor,$fingerprint,$reason,PaymentRefundAccess::platform($actor) && $requestedFor==='provider');
        }
        abort_if($source->source_type === EventJoinPaymentService::CHECKOUT_SOURCE, 422, 'Event spot refunds are handled through event cancellation or player cancellation.');
        $plan = $this->plan($actor, $source, $bookingScope);
        abort_if($feePayer !== null && !$plan['payments']->every(fn($p)=>($p->financial_context['operator']??null)==='provider'),
            422,'Only provider sales can have refund fees assigned.');
        $charge = $plan['charge'];
        if ($partial !== null) {
            abort_if($cancelBookingIds,422,'A custom refund keeps the booking active.');
            return $this->approvePortion($actor,$plan,$partial,$fingerprint,$reason,$requestedFor,$feePayer);
        }
        $cancelBookingIds=array_values(array_unique(array_map('intval',$cancelBookingIds)));
        abort_if(array_diff($cancelBookingIds,$plan['payments']->pluck('booking_id')->filter()->all()),422,'Only bookings included in this refund can be cancelled here.');
        $amount=$bookingScope?$plan['scopedAmount']:(int)$charge['amount'];
        return Cache::lock('stripe-refund:'.$charge['id'], 120)->block(5, function () use ($actor, $source, $plan, $charge, $fingerprint, $reason, $requestedFor, $delivery, $bookingScope, $cancelBookingIds, $amount, $feePayer) {
            $requests=PaymentRefund::where('charge_id',$charge['id'])->get();
            abort_if($requests->contains(fn($r)=>$r->portion && (!$bookingScope || $r->booking_scope==$bookingScope)),
                409,'A partial refund exists. Review the remaining amount.');
            abort_if($bookingScope ? $requests->contains('booking_scope',0) : $requests->contains(fn($r)=>(int)$r->booking_scope>0),409,'This checkout has a different refund scope. Review each remaining booking separately.');
            if ($existing = $requests->firstWhere('booking_scope',$bookingScope??0)) {
                return $this->details->refundSummary($existing);
            }
            abort_unless(hash_equals($plan['fingerprint'], $fingerprint), 409, 'This payment changed. Review the refund amount again.');
            $external=collect($charge['refunds']['data']??[])->contains(fn($r)=>!$requests->contains(fn($saved)=>($r['id']??'')===$saved->stripe_refund_id || ($r['metadata']['bookboll_refund_key']??'')===$saved->idempotency_key));
            $reserved=(int)$requests->whereNotIn('status',['failed','canceled'])->sum('amount_minor');
            abort_if($amount<=0 || $external || ($charge['amount_refunded']??0)>$reserved || $reserved+$amount>$charge['amount'],409,'A connected refund needs reconciliation before another refund can be issued.');
            if ($requestedFor === 'customer') {
                abort_if($plan['payments']->contains('type', 'deposit'), 422, 'Online deposits are non-refundable on customer cancellation.');
                foreach ($plan['payments']->pluck('booking')->filter()->unique('id') as $booking) {
                    $saved = DB::table(CustomerBookingCancellation::TABLE)->where('booking_id', $booking->id)->value('decision');
                    $eligible = $saved ? json_decode($saved, true)['early'] : CustomerBookingCancellation::timing($booking)['early'];
                    abort_unless($eligible, 422, 'The refundable window has closed for this booking.');
                }
            }
            abort_if($plan['payments']->contains(fn ($p) => $p->status !== 'paid'), 409, 'A connected payment is no longer paid.');
            $refund = DB::transaction(function () use ($actor, $source, $plan, $charge, $reason, $requestedFor, $delivery, $bookingScope, $cancelBookingIds, $amount, $feePayer) {
                app(FinancialHandoverAccounting::class)->lockPayoutOwner();
                $this->lockFinancialBusinesses($plan['payments']);
                Booking::whereIn('id', $plan['payments']->pluck('booking_id')->filter())->orderBy('id')->lockForUpdate()->get();
                $locked = Payment::whereIn('id', $plan['payments']->modelKeys())->with('ownedAllocations')->orderBy('id')->lockForUpdate()->get();
                abort_unless($this->facts($locked) === $plan['facts'], 409, 'The connected transactions changed. Review the refund again.');
                $retainFee = $feePayer === 'provider' || ($feePayer === null && PaymentRefundAccess::platform($actor) && $requestedFor === 'provider');
                $funding = app(CreditRefundFunding::class)->preview($locked, false, true, $retainFee, $feePayer);
                abort_unless($funding['available'],409,$funding['reason'] ?? 'This refund needs funding.');
                if ($feePayer !== null) $funding['refund_fee_payer'] = $feePayer;
                $funding['retain_platform_fee'] = $retainFee;
                $refund = PaymentRefund::create(['charge_id'=>$charge['id'], 'booking_scope'=>$bookingScope??0, 'stripe_account_id'=>$plan['account'], 'idempotency_key'=>(string)Str::uuid(),
                    'requested_by'=>$actor->id, 'source_payment_id'=>$source->id, 'amount_minor'=>$amount, 'currency'=>$plan['currency'],
                    'reason'=>$reason, 'requested_for'=>$requestedFor, 'policy_version'=>$feePayer ? 5 : 4, 'booking_actions'=>['cancel_ids'=>$cancelBookingIds], 'payment_ids'=>$locked->modelKeys(), 'before'=>$locked->map->getAttributes()->all(), 'status'=>'submitting',
                    'delivery_method'=>$delivery, 'credit_context'=>$delivery==='bookboll_credit' ? $funding+['consented_by'=>$actor->id,'consented_at'=>now()->toIso8601String()] : null]);
                DB::table('payments')->whereIn('id', $locked->modelKeys())->update(['payment_refund_id'=>$refund->id]);
                if ($delivery==='bookboll_credit') {
                    $this->completeCredit($refund,$funding,$actor->id);
                    return $refund->fresh();
                }
                app(BusinessWalletLedger::class)->refund($refund,'pending');
                return $refund;
            });
            if ($delivery==='bookboll_credit') return $this->details->refundSummary($refund);
            try {
                $result = $this->gateway->create($charge+['refund_amount'=>$amount], $reason, $refund->idempotency_key, $plan['account']);
                $this->record($refund, $result, $charge);
            } catch (\Throwable $e) {
                // A timeout may mean Stripe accepted it. Never claim failure or auto-create another refund.
                PaymentRefund::whereKey($refund->id)->where('status','!=','succeeded')->update(['status'=>'unknown']);
                report($e);
            }
            return $this->details->refundSummary($refund->fresh());
        });
    }

    /** Only the immutable, owner-authorised cancellation decision can start this operation. */
    public function refundCancelledBooking(int $bookingId, int $sourceId, int $minor): string
    {
        $booking = Booking::findOrFail($bookingId);
        $saved = DB::table(CustomerBookingCancellation::TABLE)->where('booking_id', $bookingId)->value('decision');
        $decision = json_decode($saved ?? 'null', true);
        abort_unless($decision && $decision['early'] && $booking->status === 'cancelled' && (int) $booking->cancelled_by === (int) $booking->user_id
            && in_array(['source' => $sourceId, 'minor' => $minor], $decision['groups'], true) && $minor > 0, 409, 'No eligible cancellation decision.');
        $source = $booking->payments()->whereIn('type', ['full','remaining'])->where('method','online')->findOrFail($sourceId);
        abort_if(config('preview.enabled') && !\App\Support\WorkspaceStripeSandbox::enabled(), 409, 'Refunds require the isolated test workspace.');
        app(\App\Support\PaymentReleaseGate::class)->assertReady('refunds');
        [$charge] = $this->charge($source);
        return Cache::lock('stripe-refund:'.$charge['id'], 120)->block(5, function () use ($booking, $bookingId, $source, $minor, $charge) {
            $requests = PaymentRefund::where('charge_id', $charge['id'])->get();
            abort_if($requests->contains(fn($r)=>$r->portion && $r->booking_scope==$bookingId),409,'Review the partial refund before cancelling.');
            $refund = $requests->firstWhere('booking_scope', $bookingId);
            if ($refund && in_array($refund->status, ['succeeded','failed','canceled'], true)) return $refund->status;
            $plan = $this->plan(null, $source, $bookingId);
            $charge = $plan['charge'];
            if ($refund) {
                $this->sync($refund, $charge);
                $refund->refresh();
                if (!in_array($refund->status, ['submitting','unknown'], true)) return $refund->status;
                abort_if($refund->created_at->lt(now()->subHours(23)), 409, 'Refund requires processor reconciliation.');
            } else {
                abort_if($requests->contains(fn ($r) => (int) $r->booking_scope === 0), 409, 'The charge already has a whole-payment refund.');
                $payments = $plan['payments'];
                abort_unless($plan['scopedAmount'] === $minor && $payments->isNotEmpty()
                    && $payments->every(fn ($p) => $p->status === 'paid' && !$p->payment_refund_id && $p->type !== 'deposit'),
                    409, 'The booking receipts need reconciliation before refunding.');
                $external = collect($charge['refunds']['data'] ?? [])->contains(fn ($r) => !$requests->contains(fn ($saved) =>
                    ($r['id'] ?? '') === $saved->stripe_refund_id || ($r['metadata']['bookboll_refund_key'] ?? '') === $saved->idempotency_key));
                $reserved = $requests->whereNotIn('status', ['failed','canceled'])->sum('amount_minor');
                abort_if($external || ($charge['amount_refunded'] ?? 0) > $reserved || $reserved + $minor > $charge['amount'], 409, 'Stripe has another refund to reconcile.');
                $refund = DB::transaction(function () use ($booking, $source, $plan, $minor, $payments, $charge) {
                    app(FinancialHandoverAccounting::class)->lockPayoutOwner();
                    $this->lockFinancialBusinesses($payments);
                    Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
                    $locked = Payment::whereKey($payments->modelKeys())->with('ownedAllocations')->orderBy('id')->lockForUpdate()->get();
                    abort_unless($this->facts($locked) === $plan['facts'] && $locked->every(fn ($p) => !$p->payment_refund_id), 409, 'Booking payments have changed.');
                    $refund = PaymentRefund::create(['charge_id' => $charge['id'], 'booking_scope' => $booking->id,
                        'stripe_account_id' => $plan['account'], 'idempotency_key' => (string) Str::uuid(), 'requested_by' => $booking->user_id,
                        'source_payment_id' => $source->id, 'amount_minor' => $minor, 'currency' => $plan['currency'],
                        'reason' => 'requested_by_customer', 'requested_for' => 'customer', 'policy_version' => 2,
                        'payment_ids' => $locked->modelKeys(), 'before' => $locked->map->getAttributes()->all(), 'status' => 'submitting',
                        'delivery_method'=>'bookboll_credit']);
                    DB::table('payments')->whereIn('id', $locked->modelKeys())->update(['payment_refund_id' => $refund->id]);
                    $funding=app(CreditRefundFunding::class)->preview($locked);
                    abort_unless($funding['available'],409,$funding['reason']??'Credit refund needs review.');
                    $refund->update(['credit_context'=>$funding]);
                    $this->completeCredit($refund,$funding,$booking->user_id);
                    return $refund;
                });
            }
            if($refund->delivery_method==='bookboll_credit') return $refund->fresh()->status;
            $result = $this->gateway->create($charge + ['refund_amount' => $minor], 'requested_by_customer', $refund->idempotency_key, $plan['account']);
            $this->record($refund, $result, $charge);
            return $refund->fresh()->status;
        });
    }

    public function refresh($actor, int $id): array
    {
        $this->authorize($actor);
        $source = $this->details->find($actor, $id);
        $refund = $source->paymentRefund;
        if ($refund) $this->sync($refund);
        return ['refund'=>$refund ? $this->details->refundSummary($refund->fresh()) : null];
    }

    /** Event cancellation is a narrow refund authority, not a general host refund API. */
    public function refundCancelledEvent(Payment $payment, int $actorId, string $reason): string
    {
        abort_unless($payment->source_type === EventJoinPaymentService::CHECKOUT_SOURCE, 409, 'This is not an event spot receipt.');
        $context = $payment->financial_context ?? [];
        abort_if(!empty($context['event_join_forfeited_at']),409,'Voluntary event cancellation is non-refundable.');
        $game = \App\Models\HostedGame::withUnpublished()->findOrFail($context['hosted_game_id'] ?? 0);
        $request = \App\Models\GameJoinRequest::findOrFail($context['event_join_request_id'] ?? 0);
        abort_unless((int) $game->payment_model_version === 2 && (int) $request->game_id === (int) $game->id
            && ($game->status === 'cancelled' || $game->moderation_status === 'removed'
                || (in_array($request->status, ['rejected','cancelled'], true) && in_array($request->refund_state, ['host_removed','event_cancelled','needs_review','player_cancelled'], true))
                || !empty($context['event_refund_required'])), 409, 'No eligible event cancellation exists.');
        abort_if(config('preview.enabled') && !\App\Support\WorkspaceStripeSandbox::enabled(), 409, 'Refunds require the isolated test workspace.');
        app(\App\Support\PaymentReleaseGate::class)->assertReady('refunds');
        [$charge, $account] = $this->charge($payment);
        $minor = Money::toMinor($payment->amount, $payment->currency);
        abort_unless($minor === (int) $charge['amount'] && strtoupper($charge['currency']) === $payment->currency, 409, 'The event receipt does not match the captured payment.');
        return Cache::lock('stripe-refund:'.$charge['id'], 120)->block(5, function () use ($payment, $actorId, $reason, $charge, $account, $minor) {
            $refund = PaymentRefund::where('charge_id', $charge['id'])->where('booking_scope', 0)->first();
            if ($refund) {
                $this->sync($refund, $charge);
                $refund->refresh();
                if (!in_array($refund->status, ['submitting','unknown'], true)) return $refund->status;
                abort_if($refund->created_at->lt(now()->subHours(23)), 409, 'This refund needs Stripe reconciliation before another attempt.');
            } else {
                abort_unless($payment->status === 'paid' && empty($charge['refunds']['data']) && (int) ($charge['amount_refunded'] ?? 0) === 0, 409, 'This event payment needs refund reconciliation.');
                $refund = DB::transaction(function () use ($payment, $actorId, $reason, $charge, $account, $minor) {
                    app(FinancialHandoverAccounting::class)->lockPayoutOwner();
                    $customerIds=[$payment->user_id,$payment->financial_context['host_customer_id']??0];
                    \App\Models\User::whereIn('id',array_filter($customerIds))->orderBy('id')->lockForUpdate()->get();
                    $locked = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
                    abort_unless($locked->status === 'paid' && !$locked->payment_refund_id, 409, 'This receipt already has a refund request.');
                    $ctx=$locked->financial_context??[];
                    $hostRemoved=$reason==='host_removed';
                    $funding=app(CreditRefundFunding::class)->preview(collect([$locked]),true);
                    abort_unless($funding['available'],409,$funding['reason']??'The event receipt needs reconciliation before credit can be issued.');
                    $credit=true;
                    $refund = PaymentRefund::create(['charge_id' => $charge['id'], 'stripe_account_id' => $account,
                        'idempotency_key' => (string) Str::uuid(), 'requested_by' => $actorId ?: null, 'source_payment_id' => $payment->id,
                        'amount_minor' => $minor, 'currency' => $payment->currency, 'reason' => 'requested_by_customer',
                        'requested_for' => 'bookboll', 'policy_version' => 2, 'payment_ids' => [$payment->id],
                        'before' => [$locked->getAttributes()], 'status' => 'submitting',
                        'delivery_method'=>$credit?'bookboll_credit':'online','credit_context'=>$credit?$funding+[
                            'consented_by'=>$locked->user_id,'consented_at'=>$ctx['credit_refund_consented_at']??$ctx['non_refundable_accepted_at']??null,
                            'consent_basis'=>$hostRemoved?'host_removal_refund_policy':($reason==='player_cancelled'?'player_cancellation_48h':'customer_preference'),
                            'cancellation_reason'=>$reason,'delivery_policy'=>$hostRemoved?'host_removal_credit_v3':'customer_preference']:null]);
                    $locked->forceFill(['payment_refund_id' => $refund->id])->save();
                    if ($credit) $this->completeCredit($refund,$funding,$actorId);
                    // Credit availability observes this active refund request; a
                    // failed refund can release the hold without a second grant.
                    return $refund;
                });
            }
            if ($refund->delivery_method==='bookboll_credit') return $refund->fresh()->status;
            try {
                $result = $this->gateway->create($charge, 'requested_by_customer', $refund->idempotency_key, $account);
                $this->record($refund, $result, $charge);
            } catch (\Throwable $e) {
                PaymentRefund::whereKey($refund->id)->where('status', '!=', 'succeeded')->update(['status' => 'unknown']);
                report($e);
            }
            return $refund->fresh()->status;
        });
    }

    public function sync(PaymentRefund $refund, ?array $charge = null): void
    {
        if ($refund->delivery_method==='bookboll_credit') return;
        $charge ??= $this->gateway->charge($refund->charge_id, null, $refund->stripe_account_id);
        $result = collect($charge['refunds']['data'] ?? [])->first(fn ($r) => ($r['id'] ?? '') === $refund->stripe_refund_id
            || ($r['metadata']['bookboll_refund_key'] ?? '') === $refund->idempotency_key);
        if ($result) $this->record($refund, $result, $charge);
    }

    private function completeCredit(PaymentRefund $refund, array $funding, int $actorId): void
    {
        RefundDecisions::open($refund, $funding);
        $refund->update(['status'=>'succeeded','synced_at'=>now()]);
        DB::table('payment_refund_reviews')->whereIn('payment_id',$refund->payment_ids)->where('status','pending')
            ->update(['status'=>'resolved','resolved_by'=>$actorId,'refund_id'=>$refund->id,'updated_at'=>now()]);
        app(BusinessWalletLedger::class)->refund($refund,'succeeded');
        foreach (Payment::whereIn('id',$refund->payment_ids)->get() as $payment) {
            Payment::withoutTimestamps(fn()=>$payment->forceFill(['status'=>'refunded'])->saveQuietly());
            if ($payment->source_type==='event_join') app(CustomerBookingCredit::class)->revokeEventCredit($payment,'event_refunded_to_credit');
            app(MembershipReceiptReconciliation::class)->sync($payment);
        }
        app(CreditRefundFunding::class)->issue($refund,$funding,(int)($refund->credit_context['consented_by']??$actorId));
        foreach (Booking::whereIn('id',Payment::whereIn('id',$refund->payment_ids)->pluck('booking_id'))->get() as $booking) {
            if ($booking->status!=='cancelled' && ((int)$refund->policy_version>=3
                ? in_array($booking->id,$refund->booking_actions['cancel_ids']??[],true)
                : Payment::whereIn('id',$refund->payment_ids)->where('booking_id',$booking->id)->where('type','deposit')->exists())) {
                $previous=$booking->status; $paid=$booking->payment_status; $reason='Booking cancellation selected with Bookboll credit refund.';
                $booking->update(['status'=>'cancelled','cancelled_at'=>now(),'cancelled_by'=>$actorId,'cancel_reason'=>$reason]);
                processBookingCancellation($booking,$actorId,$reason,false,$previous,$paid);
            }
            app(\App\Support\BookingPaymentSync::class)->reversal($booking);
        }
    }

    /** Acquire processor locks before the shared database payout lock, matching bank refunds. */
    public function withCustomerCreditPlans(Booking $booking, array $groups, callable $action)
    {
        abort_if(config('preview.enabled') && !\App\Support\WorkspaceStripeSandbox::enabled(),409,'Refunds require the isolated test workspace.');
        app(\App\Support\PaymentReleaseGate::class)->assertReady('refunds');
        $sources=Payment::where('booking_id',$booking->id)->whereIn('id',array_column($groups,'source'))->orderBy('charge_id')->get();
        abort_unless($sources->count()===count($groups) && $sources->isNotEmpty(),409,'Review the refundable receipts again.');
        $locks=[];
        try {
            foreach ($sources as $source) {
                [$charge]=$this->charge($source);
                $lock=Cache::lock('stripe-refund:'.$charge['id'],120); $lock->block(5); $locks[]=$lock;
            }
            $plans=[];
            foreach ($groups as $group) {
                $source=$sources->firstWhere('id',$group['source']); $plan=$this->plan(null,$source,$booking->id);
                $requests=PaymentRefund::where('charge_id',$plan['charge']['id'])->get();
                abort_if($requests->contains(fn($r)=>(int)$r->booking_scope===0 || (int)$r->booking_scope===$booking->id),409,'This receipt already has a refund decision.');
                abort_unless($plan['scopedAmount']===$group['minor'] && $plan['payments']->every(fn($p)=>$p->type!=='deposit' && (int)$p->user_id===(int)$booking->user_id),409,'The refundable receipts changed.');
                $external=collect($plan['charge']['refunds']['data']??[])->contains(fn($r)=>!$requests->contains(fn($saved)=>($r['id']??'')===$saved->stripe_refund_id));
                abort_if($external || $requests->whereNotIn('status',['failed','canceled'])->sum('amount_minor')+$group['minor']>$plan['charge']['amount'],409,'A connected refund needs reconciliation.');
                $plans[]=$plan+['source_id'=>$source->id];
            }
            return $action($plans);
        } finally { foreach (array_reverse($locks) as $lock) $lock->release(); }
    }

    /** Called inside the immutable customer cancellation transaction. */
    public function creditCancelledBooking(Booking $booking, array $plans, int $actorId, ?\App\Models\User $moderator = null): array
    {
        $authorized = $moderator
            ? \App\Support\AccountAdministration::isSuperAdmin($moderator) && (int)$moderator->id === $actorId
            : (int)$booking->user_id === $actorId;
        abort_unless($authorized && $booking->status==='cancelled',403,'This cancellation is not authorized.');
        $authority = $moderator
            ? ['consent_basis'=>'platform_event_cancellation','authorized_by'=>$actorId,'authorized_at'=>now()->toIso8601String()]
            : ['consented_by'=>$actorId,'consented_at'=>now()->toIso8601String()];
        $ids=collect($plans)->flatMap(fn($plan)=>$plan['payments']->modelKeys())->unique()->all();
        $payments=Payment::whereIn('id',$ids)->orderBy('id')->lockForUpdate()->get();
        foreach ($plans as $plan) abort_unless($this->facts($payments->whereIn('id',$plan['payments']->modelKeys()))===$plan['facts'],409,'A refundable receipt changed.');
        $funding=app(CreditRefundFunding::class)->preview($payments);
        abort_unless($funding['available'],409,$funding['reason']??'Credit refund funding is unavailable.');
        foreach ($plans as $plan) {
            $selected=$payments->whereIn('id',$plan['payments']->modelKeys());
            $part=$funding; $part['rows']=array_values(array_filter($funding['rows'],fn($r)=>$selected->contains('id',$r['payment_id'])));
            foreach (['amount_minor'=>'aud_minor','provider_minor'=>'provider_minor','bookboll_minor'=>'bookboll_minor'] as $key=>$column) $part[$key]=array_sum(array_column($part['rows'],$column));
            $refund=PaymentRefund::create(['charge_id'=>$plan['charge']['id'],'booking_scope'=>$booking->id,'stripe_account_id'=>$plan['account'],
                'idempotency_key'=>(string)Str::uuid(),'requested_by'=>$actorId,'source_payment_id'=>$plan['source_id'],'amount_minor'=>$plan['scopedAmount'],
                'currency'=>$plan['currency'],'reason'=>'requested_by_customer','requested_for'=>'customer','policy_version'=>2,
                'payment_ids'=>$selected->modelKeys(),'before'=>$selected->map->getAttributes()->all(),'status'=>'submitting','delivery_method'=>'bookboll_credit',
                'credit_context'=>$part+$authority]);
            DB::table('payments')->whereIn('id',$selected->modelKeys())->update(['payment_refund_id'=>$refund->id]);
            $this->completeCredit($refund,$part,$actorId);
        }
        return ['amount_minor'=>(int)collect($funding['rows'])->sum('native_minor'),'currency'=>$funding['rows'][0]['currency'],'backing_aud_minor'=>$funding['amount_minor']];
    }

    private function lockFinancialBusinesses($payments): void
    {
        // Match settlement, payout and handover lock order before receipt/refund rows.
        $ids = $payments->filter(fn ($p) => ($p->financial_context['wallet_version']??0)===2)
            ->map(fn ($p) => $p->financial_context['business_id'] ?? null)->filter()->unique()->sort()->values();
        if ($ids->isNotEmpty()) \App\Models\Business::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
    }

    private function record(PaymentRefund $refund, array $result, array $charge): void
    {
        abort_unless(($result['charge'] ?? null) === $refund->charge_id && (int)($result['amount'] ?? 0) === (int)$refund->amount_minor
            && strtoupper($result['currency'] ?? '') === $refund->currency, 409, 'Stripe refund does not match the requested payment.');
        DB::transaction(function () use ($refund, $result, $charge) {
            app(FinancialHandoverAccounting::class)->lockPayoutOwner();
            $this->lockFinancialBusinesses(Payment::whereIn('id', $refund->payment_ids)->get());
            $bookings = Booking::whereIn('id', Payment::whereIn('id',$refund->payment_ids)->pluck('booking_id')->filter())->orderBy('id')->lockForUpdate()->get();
            $locked = PaymentRefund::lockForUpdate()->findOrFail($refund->id);
            // A late pending event cannot undo a successful refund.
            if (in_array($locked->status,['succeeded','failed','canceled'],true) && $result['status'] !== $locked->status) return;
            $status = $result['status'] ?? 'pending';
            $url = StripeDocumentLink::sanitize($charge['receipt_url'] ?? null);
            $locked->update(['stripe_refund_id'=>$result['id'], 'status'=>$status, 'processor'=>array_intersect_key($result, array_flip([
                'id','status','amount','currency','charge','created','failure_reason','pending_reason','receipt_number','transfer_reversal','source_transfer_reversal'])),
                'receipt_url'=>$status === 'succeeded' ? $url : null, 'synced_at'=>now()]);
            app(BusinessWalletLedger::class)->refund($locked,$status);
            if ($status !== 'succeeded') return;
            DB::table('payment_refund_reviews')->whereIn('payment_id',$locked->payment_ids)->where('status','pending')
                ->update(['status'=>'resolved','resolved_by'=>$locked->requested_by,'refund_id'=>$locked->id,'updated_at'=>now()]);
            foreach (Payment::whereIn('id', $locked->payment_ids)->lockForUpdate()->get() as $payment) {
                Payment::withoutTimestamps(fn () => $payment->forceFill(['status'=>'refunded',
                    'stripe_receipt_url'=>$url ?: $payment->stripe_receipt_url])->saveQuietly());
                app(MembershipReceiptReconciliation::class)->sync($payment);
            }
            // New deposit refunds end the reservation as well as its online payment.
            // Preserve historical requests and all money already collected on site.
            if ((int)$locked->policy_version >= 2) {
                $depositBookings = (int)$locked->policy_version>=3 ? ($locked->booking_actions['cancel_ids']??[])
                    : Payment::whereIn('id',$locked->payment_ids)->where('type','deposit')->pluck('booking_id')->all();
                foreach ($bookings->whereIn('id',$depositBookings) as $booking) {
                    if ($booking->status === 'cancelled') continue;
                    $previousStatus=$booking->status; $previousPaymentStatus=$booking->payment_status;
                    $requester = match ($locked->requested_for) {
                        'customer' => 'the customer',
                        'provider' => 'the provider',
                        default => 'Bookboll',
                    };
                    $reason = 'Booking cancellation selected with refund requested by '.$requester.'. Stripe refund '.$locked->stripe_refund_id;
                    $booking->update(['status'=>'cancelled','cancelled_at'=>now(),'cancelled_by'=>$locked->requested_by,'cancel_reason'=>$reason]);
                    processBookingCancellation($booking,$locked->requested_by,$reason,false,$previousStatus,$previousPaymentStatus);
                }
            }
            foreach ($bookings as $booking) app(\App\Support\BookingPaymentSync::class)->reversal($booking->fresh());
        });
        $evidence=$charge;
        $evidence['refunds']['data']=collect($charge['refunds']['data']??[])->reject(fn($r)=>($r['id']??null)===$result['id'])->push($result)->all();
        app(StripeReversalMovements::class)->reconcile($evidence);
    }

    /** True only when the charge event is entirely a return of already reversed wallet funds. */
    public function webhook(\Stripe\Event $event): bool
    {
        $object = $event->data->object;
        $chargeId = $event->type === 'charge.refunded' ? $object->id : $object->charge;
        if (!$chargeId) return false;
        $refunds = PaymentRefund::where('charge_id', $chargeId)->where('stripe_account_id', $event->account ?? null)->get();
        if ($refunds->isEmpty()) return false;
        $charge = $this->gateway->charge($chargeId, null, $event->account ?? null);
        $clean = empty($event->account) ? app(CustomerCreditBankRefunds::class)->withoutCashouts($charge) : $charge;
        foreach ($refunds as $refund) $this->sync($refund, $charge);
        return $event->type==='charge.refunded' && empty($event->account)
            && !empty($charge['refunds']['data']) && empty($clean['refunds']['data'])
            && empty($clean['amount_refunded']) && empty($charge['disputed'])
            && $refunds->every(fn($r)=>$r->delivery_method==='bookboll_credit' && $r->status==='succeeded');
    }
}
