<?php

namespace App\Services;

use App\Models\MembershipCollection;
use App\Models\ProviderMember;
use App\Models\ProviderMemberCharge;
use App\Models\User;
use App\Support\Money;
use App\Support\PrepaidMembershipAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Stripe\Event;

class AutomaticMembershipBilling
{
    public function __construct(private MembershipCheckoutGateway $gateway) {}

    public function packageInvoice(MembershipCollection $contract): string
    {
        $observed = $this->observation();
        $sub = $this->gateway->fixedSubscription($contract);
        $contract = $this->sync($contract, $sub, $observed);
        abort_if(in_array($contract->billing_state['status'], ['canceled','incomplete_expired'], true), 409, 'This payment link has expired. Start a new enrolment.');
        $invoice = $this->gateway->invoice($sub['latest_invoice']);
        $url = $this->hostedInvoice($invoice);
        abort_unless($url && ($invoice['subscription'] ?? null) === $sub['id'] && in_array($invoice['status'], ['open','paid'], true), 409,
            'Stripe is preparing your first instalment. Please try again.');
        if ($invoice['status'] === 'open' && $sub['status'] === 'incomplete') {
            MembershipCollection::whereKey($contract->id)->where('status','open')->update([
                'billing_state->invoice_url' => $url, 'billing_state->invoice_due' => $invoice['amount_due'],
            ]);
        }
        if ($invoice['status'] === 'paid') $this->invoice($invoice['id']);
        return $url;
    }

    public function refreshPackage(MembershipCollection $contract): string
    {
        $observed = $this->observation();
        $sub = $this->gateway->subscription($contract->stripe_subscription_id);
        $contract = $this->sync($contract, $sub, $observed);
        $status = $contract->billing_state['status'];
        if (in_array($status, ['incomplete','incomplete_expired','canceled'], true)) return $status;
        return isset($sub['latest_invoice']) ? $this->invoice($sub['latest_invoice']) : $status;
    }

    public function expireInitialInvoice(MembershipCollection $contract): void
    {
        $sub = $this->gateway->subscription($contract->stripe_subscription_id);
        abort_unless($sub['status'] === 'incomplete' && !empty($sub['latest_invoice']), 409, 'This subscription has already started. Check My memberships.');
        $invoice = $this->gateway->invoice($sub['latest_invoice']);
        // Stripe refuses to void a paid invoice, including when a payment wins this race.
        if ($invoice['status'] === 'open') $this->gateway->voidInvoice($invoice['id']);
        $invoice = $this->gateway->invoice($sub['latest_invoice']);
        abort_unless($invoice['status'] === 'void', 409, 'Stripe has already processed this invoice. Check My memberships.');
        $sub = $this->gateway->subscription($sub['id']);
        if ($sub['status'] === 'incomplete') $this->gateway->cancelSubscription($sub['id'], null, false, 'expire-package:'.$contract->reference);
    }

    public function checkout(MembershipCollection $contract, array $session): string
    {
        abort_unless($session['id'] === $contract->session_id && ($session['mode'] ?? null) === 'subscription'
            && ($session['metadata']['source'] ?? null) === 'member_subscription'
            && ($session['metadata']['reference'] ?? null) === $contract->reference, 409, 'Subscription checkout mismatch.');
        if (($session['status'] ?? null) !== 'complete') {
            if ($session['status'] === 'expired') {
                MembershipCollection::whereKey($contract->id)->where('status', 'open')->update(['status' => 'expired']);
                \App\Support\MembershipPromotion::releaseExpired($contract);
                app(MembershipCreditPayments::class)->release($contract);
            }
            return $contract->refresh()->status;
        }
        $observed = $this->observation();
        $subscription = $this->gateway->subscription($session['subscription']);
        $contract = $this->sync($contract, $subscription, $observed, true);
        $result = isset($subscription['latest_invoice']) ? $this->invoice($subscription['latest_invoice']) : 'open';
        return $contract->billing_state['status'] === 'active' ? $result : $contract->billing_state['status'];
    }

    /** Re-read current Stripe state so delayed webhook deliveries cannot independently grant access. */
    private function sync(MembershipCollection $contract, array $sub, int $observed, bool $checkoutComplete = false): MembershipCollection
    {
        $quote = $contract->terms['sale_quote'];
        $price = $sub['items']['data'][0]['price'] ?? [];
        abort_unless(($sub['metadata']['source'] ?? null) === 'member_subscription' && ($sub['metadata']['reference'] ?? null) === $contract->reference
            && (($contract->terms['stripe_terms_version'] ?? 0) < 1 || ($sub['metadata']['terms_fingerprint'] ?? null) === $quote['fingerprint'])
            && ($contract->stripe_subscription_id === null || $sub['id'] === $contract->stripe_subscription_id)
            && strtoupper($price['currency'] ?? '') === $contract->currency
            && ($price['unit_amount'] ?? null) === Money::toMinor($quote['regular_amount'], $contract->currency), 409, 'Stripe subscription terms do not match the enrolment.');
        $packageEnd = null;
        if (isset($quote['package_months'])) {
            $packageEnd = $contract->billing_state['package_end'] ?? CarbonImmutable::createFromTimestamp((int) ($sub['billing_cycle_anchor'] ?? $sub['start_date']), 'UTC')
                ->addMonthsNoOverflow($quote['package_months'])->timestamp;
            if ($sub['status'] === 'active' && (!$sub['cancel_at'] || $sub['cancel_at'] > $packageEnd
                || ($sub['cancel_at'] === ($contract->billing_state['package_cutoff'] ?? null) && $sub['cancel_at'] < $packageEnd))) {
                $sub = $this->gateway->cancelSubscription($sub['id'], $packageEnd, false, 'end-package:'.$contract->reference);
            }
        }
        // A trialing subscription alone can precede confirmation of the card setup in Checkout.
        if (!$contract->member_id && ($sub['status'] === 'trialing' || MembershipCreditPayments::amount($contract)>0) && !$checkoutComplete && empty($sub['default_payment_method']) && $contract->session_id) {
            $session = $this->gateway->retrieve($contract->session_id);
            $checkoutComplete = ($session['status'] ?? '') === 'complete' && ($session['subscription'] ?? '') === $sub['id']
                && ($session['metadata']['reference'] ?? '') === $contract->reference;
        }
        return DB::transaction(function () use ($contract, $sub, $quote, $observed, $checkoutComplete, $packageEnd) {
            $contract = MembershipCollection::whereKey($contract->id)->lockForUpdate()->firstOrFail();
            $state = $contract->billing_state ?? [];
            $status = $sub['status'];
            if ($observed < ($state['observed_at'] ?? 0)) return $contract;
            if (in_array($state['status'] ?? '', ['canceled','incomplete_expired'], true) && !in_array($status, ['canceled','incomplete_expired'], true)) return $contract;
            if ($packageEnd && $status === 'canceled' && ($state['status'] ?? null) !== 'canceled') {
                // Invoices may arrive after the subscription-ended event. Queue the final Stripe statement.
                $state['next_sync'] = now()->timestamp;
            }
            $start = (int) ($sub['start_date'] ?? $sub['created']);
            $trialEnd = (int) ($sub['trial_end'] ?? 0);
            if ($status === 'trialing' && ($quote['trial_timing'] ?? '') === 'fixed') {
                abort_unless($trialEnd === CarbonImmutable::parse($quote['trial_ends_at'])->timestamp, 409, 'The Stripe trial end does not match the date accepted at checkout.');
            }
            $periodEnd = (int) ($sub['current_period_end'] ?? $sub['items']['data'][0]['current_period_end'] ?? 0);
            $zone = $quote['timezone'] ?? config('app.timezone');
            $termEnd = (int) ($state['term_end'] ?? 0);
            if (!$termEnd && $quote['commitment_months']) {
                $termEnd = CarbonImmutable::createFromTimestamp($trialEnd ?: $start, 'UTC')->addMonthsNoOverflow($quote['commitment_months'])->timestamp;
            }
            $cancelAt = (int) ($sub['cancel_at'] ?? 0) ?: (!empty($sub['cancel_at_period_end']) ? $periodEnd : 0);
            if ($packageEnd) {
                $state['package_end'] = $packageEnd;
                $state['package_completed'] = $status === 'canceled' && ($sub['ended_at'] ?? 0) >= $packageEnd;
                if (!$cancelAt && $status === 'canceled') $cancelAt = (int) ($sub['ended_at'] ?? $state['cancel_at'] ?? $packageEnd);
            }
            $invoice = $sub['latest_invoice'] ?? null;
            if ($invoice !== ($state['latest_invoice'] ?? null) || !in_array($status, ['past_due','unpaid','incomplete'], true)) {
                unset($state['invoice_url'], $state['invoice_due']);
            }
            $state = array_merge($state, ['status' => $status, 'observed_at' => $observed, 'period_end' => $periodEnd, 'trial_end' => $trialEnd,
                'term_end' => $termEnd, 'cancel_at' => $cancelAt, 'latest_invoice' => $invoice, 'stripe_customer' => $sub['customer'] ?? null,
                'next_sync' => array_key_exists('next_sync', $state) ? $state['next_sync'] : now()->addHours(6)->timestamp]);
            $contract->stripe_subscription_id = $sub['id'];
            $contract->billing_state = $state;
            if (!$contract->member_id && (in_array($status, ['incomplete_expired','canceled'], true) || ($status === 'incomplete' && !$packageEnd)
                || (($status === 'trialing' || MembershipCreditPayments::amount($contract)>0) && !$checkoutComplete && empty($sub['default_payment_method'])))) {
                if (in_array($status, ['incomplete_expired','canceled'], true)) $contract->status = 'expired';
                $contract->save();
                return $contract;
            }
            $member = $contract->member_id ? ProviderMember::whereKey($contract->member_id)->lockForUpdate()->firstOrFail() : new ProviderMember();
            if (!$member->exists) {
                $customer = User::findOrFail($contract->customer_id);
                $member->fill(['program_id' => $contract->program_id, 'name' => $customer->name, 'email' => $customer->email,
                    'plan_id' => $contract->plan_id, 'plan_name' => $contract->plan_name, 'starts_on' => self::date($start, $zone),
                    'created_by' => $customer->id, 'agreed_fee' => $quote['regular_amount'], 'currency' => $contract->currency,
                    'billing_interval' => $contract->interval, 'billing_initialized' => true, 'automatic_contract_id' => $contract->id]);
            }
            $member->status = match ($status) {
                'active','trialing' => 'active', 'canceled','incomplete_expired' => !empty($state['package_completed']) ? 'active' : 'cancelled', default => 'paused',
            };
            $member->next_due_on = $member->status === 'active' && (!$cancelAt || $cancelAt > $periodEnd) ? self::date($periodEnd, $zone) : null;
            $accessEnd = $packageEnd && (!$cancelAt || $cancelAt === ($state['package_cutoff'] ?? null)) ? $packageEnd : $cancelAt;
            $member->ends_on = $packageEnd ? CarbonImmutable::createFromTimestamp($accessEnd, $zone)->subDay()->toDateString()
                : ($cancelAt ? self::date($cancelAt - 1, $zone) : null);
            if ($packageEnd) {
                $member->package_terms = Arr::only($quote, ['package_months','payment_option','package_cancel','package_total','installment_dates'])
                    + ['package_ends_on' => self::date($packageEnd, $zone)];
                if (PrepaidMembershipAccess::fixed($quote)) {
                    // The instalment agreement and the programme can end on different dates.
                    $early = $cancelAt && $cancelAt < $packageEnd && $cancelAt !== ($state['package_cutoff'] ?? null);
                    $member->access_terms = PrepaidMembershipAccess::snapshot($quote);
                    $member->package_terms = array_merge($member->package_terms, ['package_ends_on'=>$quote['package_ends_on']]);
                    $member->starts_on = $quote['term_starts_on'];
                    $member->ends_on = $early ? min($member->ends_on, $quote['term_ends_on']) : $quote['term_ends_on'];
                    if (!empty($state['package_completed']) || (!$early && $periodEnd >= $packageEnd)) {
                        $paidCount = MembershipCollection::where('contract_id', $contract->id)->whereNotNull('payment_id')->whereIn('status', ['paid','settling'])->count();
                        $state['billing_complete'] = $paidCount >= $quote['package_months'];
                        if (!empty($state['package_completed'])) $member->status = $state['billing_complete'] ? 'active' : 'paused';
                    }
                }
            }
            $member->save();
            if (!$contract->member_id) {
                $trial = MembershipCollection::where('program_id', $contract->program_id)->where('customer_id', $contract->customer_id)
                    ->where('status','trial')->lockForUpdate()->first();
                if ($trial && empty($trial->terms['converted_member_id'])) {
                    ProviderMember::whereKey($trial->member_id)->where('status','active')->update(['status'=>'cancelled']);
                    $trial->update(['terms'=>array_merge($trial->terms ?? [], ['converted_member_id'=>$member->id])]);
                }
            }
            $contract->billing_state = $state;
            $contract->member_id = $member->id;
            $contract->status = $packageEnd && $status === 'incomplete' ? 'open' : 'subscribed';
            $contract->save();
            return $contract;
        }, 3);
    }

    /** Each actual paid invoice owns its own receipt, wallet hold and gateway evidence. */
    public function invoice(string $invoiceId): string
    {
        $invoice = $this->gateway->invoice($invoiceId);
        $subId = $invoice['subscription'] ?? $invoice['parent']['subscription_details']['subscription'] ?? null;
        if (!$subId) return 'unrelated';
        $contract = MembershipCollection::where('stripe_subscription_id', $subId)->first();
        $observed = $this->observation();
        $subscription = $this->gateway->subscription($subId);
        if (($subscription['metadata']['source'] ?? null) !== 'member_subscription') return 'unrelated';
        $contract ??= MembershipCollection::where('reference', $subscription['metadata']['reference'])->firstOrFail();
        $contract = $this->sync($contract, $subscription, $observed);
        abort_unless($invoice['id'] === $invoiceId && strtoupper($invoice['currency']) === $contract->currency, 409, 'Subscription invoice currency mismatch.');
        if (($invoice['status'] ?? '') === 'void' && ($invoice['billing_reason'] ?? '') === 'subscription_create'
            && (!empty($contract->terms['promotion_snapshot']) || !empty($contract->terms['provider_reward']) || MembershipCreditPayments::amount($contract)>0) && !MembershipCollection::where('contract_id',$contract->id)->whereNotNull('payment_id')->exists()) {
            // Cancellation alone can leave a payable invoice: release only after Stripe confirms it is void.
            $contract->update(['status'=>'expired']);
            \App\Support\MembershipPromotion::releaseExpired($contract);
            app(MembershipCreditPayments::class)->release($contract);
        }
        $initialCredit=($invoice['billing_reason']??'')==='subscription_create' ? ($contract->terms['credit']??null) : null;
        $existingOrder=MembershipCollection::where('stripe_invoice_id',$invoiceId)->first();
        $credit=$existingOrder?->terms['credit']??$initialCredit;
        $creditMinor=(int)($credit['native_minor']??0);
        if (!$contract->member_id || ((int)$invoice['amount_due']===0 && !$creditMinor)) return $subscription['status'];
        if ($invoice['status']==='draft' && empty($contract->terms['use_credit_for_renewals'])) return 'draft';
        if (in_array($invoice['status'], ['void','uncollectible'], true)) {
            DB::transaction(function () use ($invoice, $contract) {
                $contract = MembershipCollection::whereKey($contract->id)->lockForUpdate()->firstOrFail();
                $state = $contract->billing_state;
                if (($state['latest_invoice'] ?? null) === $invoice['id']) {
                    unset($state['invoice_url'], $state['invoice_due']);
                    $contract->update(['billing_state' => $state]);
                }
                $order = MembershipCollection::where('stripe_invoice_id', $invoice['id'])->whereIn('status',['invoice_due','open','uncollectible'])->lockForUpdate()->first();
                if (!$order) return;
                $order->update(['status' => $invoice['status']]);
                // An uncollectible invoice can still be paid. Its credit remains committed until voided.
                if ($invoice['status'] === 'void') {
                    app(MembershipCreditPayments::class)->release($order);
                    ProviderMemberCharge::whereKey($order->charge_id)->whereDoesntHave('payments')->update(['amount' => 0]);
                }
            });
            return $invoice['status'];
        }
        $paid = $invoice['status'] === 'paid';
        $sum = (int) ($paid ? $invoice['amount_paid'] : $invoice['amount_due']);
        $applied=$invoice['status']!=='draft' || !empty($existingOrder?->terms['credit_applied_to_invoice']);
        if ($applied) $sum+=$creditMinor;
        if ($existingOrder && $invoice['status']==='draft') $sum=$existingOrder->amount_minor;
        if ($sum <= 0) return $subscription['status'];
        $period = collect($invoice['lines']['data'] ?? [])->first(fn ($l) => empty($l['proration']) && ($l['type'] ?? '') === 'subscription')['period'] ?? null;
        abort_unless($period && $sum <= Money::toMinor($contract->terms['sale_quote']['regular_amount'], $contract->currency), 409,
            'Check the Stripe invoice amount and service period against the accepted membership.');
        if (isset($contract->billing_state['package_end'])) {
            abort_unless($period['start'] < $contract->billing_state['package_end'] && $sum === $contract->amount_minor, 409,
                'This instalment differs from the accepted fixed-term package. Check its Stripe invoice.');
        }
        $promotion = $contract->terms['promotion_snapshot'] ?? null;
        $initialPromotion = $promotion && ($invoice['billing_reason'] ?? null) === 'subscription_create';
        if ($promotion) {
            abort_unless(!empty($invoice['billing_reason']) && $sum === ($initialPromotion ? (int)$promotion['customer_minor'] : Money::toMinor($contract->terms['sale_quote']['regular_amount'],$contract->currency)),
                409,'This invoice does not match the accepted first-payment discount.');
        }
        if (isset($contract->terms['provider_reward']) && ($invoice['billing_reason'] ?? null) === 'subscription_create') {
            abort_unless($sum === (int) $contract->amount_minor, 409, 'The first invoice does not match the accepted points discount.');
        }
        $order = DB::transaction(function () use ($contract, $invoice, $period, $sum, $paid, $initialPromotion, $initialCredit) {
            $contract = MembershipCollection::whereKey($contract->id)->lockForUpdate()->firstOrFail();
            $member = ProviderMember::whereKey($contract->member_id)->lockForUpdate()->firstOrFail();
            $zone = $contract->terms['sale_quote']['timezone'] ?? config('app.timezone');
            $start = self::date($period['start'], $zone);
            $finish = CarbonImmutable::createFromTimestamp($period['end'], $zone)->subDay()->toDateString();
            $charge = $member->charges()->firstOrCreate(['period_start' => $start], ['period_end' => $finish, 'due_on' => $start,
                'amount' => Money::toMajor($sum, $contract->currency), 'currency' => $contract->currency]);
            $owner = ($invoice['billing_reason'] ?? '') === 'subscription_create'
                ? ['business_id'=>$contract->business_id,'platform_fee'=>$contract->terms['platform_fee'] ?? null]
                : \App\Support\MembershipContractOwner::effective(\App\Support\MembershipContractOwner::capture($member));
            $invoiceTerms = \Illuminate\Support\Arr::only($contract->terms ?? [], $initialPromotion ? ['platform_fee','promotion_snapshot','contract_owner'] : ['platform_fee','contract_owner']);
            if ($tax = $contract->terms['sale_quote']['tax'] ?? null) {
                $invoiceTerms['tax'] = $sum === $tax['first']['total_minor'] ? $tax['first'] : $tax['regular'];
                abort_unless($sum === $invoiceTerms['tax']['total_minor'], 409, 'Invoice does not match the agreed tax-inclusive price.');
            }
            // Existing invoice orders keep their captured owner; only new invoices use a reviewed assignment.
            if (isset($contract->terms['service_terms'])) $invoiceTerms['service_terms'] = $contract->terms['service_terms'];
            $invoiceTerms['contract_owner'] = $owner;
            if ($initialCredit) $invoiceTerms['credit']=$initialCredit;
            $invoiceTerms['platform_fee'] = $owner['platform_fee'] ?? $invoiceTerms['platform_fee'];
            $order = MembershipCollection::firstOrCreate(['stripe_invoice_id' => $invoice['id']], [
                'reference' => (string) Str::uuid(), 'contract_id' => $contract->id, 'channel' => $contract->channel,
                'customer_id' => $contract->customer_id, 'business_id' => $owner['business_id'], 'program_id' => $contract->program_id,
                'member_id' => $member->id, 'charge_id' => $charge->id, 'plan_id' => $contract->plan_id, 'plan_name' => $contract->plan_name,
                'title' => $contract->title, 'currency' => $contract->currency, 'interval' => $contract->interval,
                'terms' => $invoiceTerms,
                'amount_minor' => $sum, 'status' => $paid ? 'settling' : ($invoice['status']==='draft'?'open':'invoice_due'),
            ]);
            abort_unless((int)$order->contract_id === $contract->id && (int)$order->amount_minor === $sum, 409, 'Subscription invoice amount changed.');
            if (($invoice['billing_reason'] ?? null) === 'subscription_create') {
                DB::table('provider_reward_sales')->where('kind', 'memberships')->where('source_id', $contract->id)
                    ->where('business_id', $order->business_id)->where('net_minor', $sum)
                    ->update(['items'=>json_encode([$order->id=>$sum])]);
            }
            if (!$paid && $invoice['status'] === 'open' && in_array($contract->billing_state['status'], ['past_due','unpaid','incomplete'], true)
                && ($contract->billing_state['latest_invoice'] ?? '') === $invoice['id']) {
                if ($url = $this->hostedInvoice($invoice)) {
                    $contract->update(['billing_state' => array_merge($contract->billing_state, ['invoice_url' => $url, 'invoice_due' => $sum])]);
                }
            }
            return $order;
        }, 3);
        if ($invoice['status']==='draft') {
            app(MembershipCreditPayments::class)->applyToRenewal($contract,$order,$invoice);
            return 'draft';
        }
        if (!$paid) return $invoice['status'];
        $cash=MembershipCreditPayments::cash($order);
        abort_unless(!$cash || (is_array($invoice['payment_intent'] ?? null) && !($invoice['paid_out_of_band'] ?? false)
            && is_array($invoice['payment_intent']['latest_charge'] ?? null)), 409, 'Waiting for Stripe to confirm the invoice card charge.');
        $result = app(MembershipCollections::class)->settle($order, $cash?$invoice['payment_intent']:null);
        if ($initialCredit && $result==='paid' && (int)($contract->terms['sale_quote']['offer_cycles']??0)>1) $this->gateway->restoreIntroductoryOffer($contract);
        $state = $contract->billing_state;
        if ($result === 'paid' && PrepaidMembershipAccess::fixed($contract->terms['sale_quote'])
            && empty($state['billing_complete']) && (!empty($state['package_completed']) || $state['period_end'] >= $state['package_end'])) {
            // The last invoice can settle before or after Stripe ends the billing agreement.
            $observed = $this->observation();
            $this->sync($contract, $this->gateway->subscription($subId), $observed);
        }
        if ($url = $this->hostedInvoice($invoice)) {
            \App\Models\Payment::whereKey($order->fresh()->payment_id)->whereNull('stripe_invoice_url')->update(['stripe_invoice_url' => $url]);
        }
        return $result;
    }

    private function hostedInvoice(array $invoice): ?string
    {
        $url = $invoice['hosted_invoice_url'] ?? '';
        return parse_url($url, PHP_URL_SCHEME) === 'https' && in_array(parse_url($url, PHP_URL_HOST), ['invoice.stripe.com', 'pay.stripe.com'], true) ? $url : null;
    }

    public function cancel(MembershipCollection $contract): void
    {
        $observed = $this->observation();
        $sub = $this->gateway->subscription($contract->stripe_subscription_id);
        $contract = $this->sync($contract, $sub, $observed);
        $state = $contract->billing_state;
        if (in_array($state['status'], ['canceled','incomplete_expired'], true)) return;
        if (isset($state['package_end'])) {
            if ($contract->terms['sale_quote']['package_cancel'] !== 'period_end' || $state['cancel_at'] <= $state['period_end']) return;
            $observed = $this->observation();
            $sub = $this->gateway->cancelSubscription($sub['id'], $state['period_end'], false, 'early-end-package:'.$contract->reference);
            $this->sync($contract, $sub, $observed);
            return;
        }
        if ($state['cancel_at']) return;
        $trial = $state['status'] === 'trialing';
        $current = !empty($sub['test_clock']) && empty($sub['livemode']) ? $this->gateway->testClockTime($sub['test_clock']) : now()->timestamp;
        $termEnd = !$trial && $state['term_end'] > $current ? $state['term_end'] : null;
        $periodEnd = !$trial && $contract->terms['sale_quote']['cancel_mode'] === 'period_end';
        $observed = $this->observation();
        $sub = $this->gateway->cancelSubscription($sub['id'], $termEnd, $periodEnd, 'cancel-membership:'.$contract->reference);
        $this->sync($contract, $sub, $observed);
    }

    /** Recover missed invoice events and walk all pages before advancing the cursor. */
    public function reconcile(MembershipCollection $contract): void
    {
        $checked = now()->timestamp;
        $since = (int) ($contract->billing_state['last_scan'] ?? $contract->created_at->timestamp);
        $months = (int) ($contract->terms['sale_quote']['package_months'] ?? 0);
        $finalScan = $months > 0 && ($contract->billing_state['status'] ?? '') === 'canceled';
        $invoiceCount = 0;
        $hasDraft = false;
        // A missed paid event can belong to an invoice created before the ordinary cursor.
        // A finite package has at most 24 monthly instalments. Walk its own history on closure.
        foreach ($this->gateway->recentInvoiceIds($contract->stripe_subscription_id, $finalScan ? 0 : $since - 86400) as $id) {
            $result = $this->invoice($id);
            $hasDraft = $hasDraft || $result === 'draft';
            ++$invoiceCount;
        }
        $observed = $this->observation();
        $contract = $this->sync($contract, $this->gateway->subscription($contract->stripe_subscription_id), $observed);
        $ended = in_array($contract->billing_state['status'], ['canceled','incomplete_expired'], true);
        $next = $ended ? null : $checked + 21600;
        $updates = ['billing_state->last_scan' => $checked];
        if ($months && $contract->billing_state['status'] === 'canceled') {
            if (!$finalScan) {
                $next = $checked; // The incremental scan just discovered closure.
            } elseif ($hasDraft || (!empty($contract->billing_state['package_completed']) && $invoiceCount < $months)) {
                $next = $checked + 21600;
            } else {
                $updates['billing_state->terminal_invoices_checked_at'] = $checked;
            }
        }
        MembershipCollection::whereKey($contract->id)->update($updates + ['billing_state->next_sync' => $next]);
    }

    public static function presentation(MembershipCollection $contract): array
    {
        $quote = $contract->terms['sale_quote'];
        $zone = $quote['timezone'] ?? config('app.timezone');
        $s = $contract->billing_state;
        $trial = $s['status'] === 'trialing';
        $action = !empty($s['invoice_url']) ? ['kind'=>'resolve_invoice','url'=>$s['invoice_url'],'currency'=>$contract->currency,
            'amount'=>Money::toMajor($s['invoice_due'], $contract->currency)] : null;
        $next = in_array($s['status'], ['active','trialing'], true) && (!$s['cancel_at'] || $s['cancel_at'] > $s['period_end']) ? self::date($s['period_end'], $zone) : null;
        $cycles = $quote['offer_cycles'] ?? 0;
        $discounted = $cycles && MembershipCollection::where('contract_id', $contract->id)->whereIn('status', ['paid','settling'])->count() < $cycles;
        $package = [];
        if (isset($quote['package_months'])) {
            $early = $s['cancel_at'] && $s['cancel_at'] < $s['package_end'] && $s['cancel_at'] !== ($s['package_cutoff'] ?? null);
            $package = \Illuminate\Support\Arr::only($quote, ['package_months','payment_option','package_total','package_cancel']) + [
                'package_ends_on' => self::date($s['package_end'], $zone), 'cancel_scheduled_for' => $early ? self::date($s['cancel_at'], $zone) : null,
                'can_cancel' => $quote['package_cancel'] === 'period_end' && !$early && $s['cancel_at'] > $s['period_end']
                    && in_array($s['status'], ['active','past_due','unpaid'], true),
            ];
            if (PrepaidMembershipAccess::fixed($quote)) {
                $package += Arr::only($quote, ['access_window','term_starts_on','term_ends_on','installment_dates','first_amount','timezone','schedule','dated_sessions']);
                $package['package_ends_on'] = $quote['package_ends_on'];
                $package['billing_complete'] = (bool) ($s['billing_complete'] ?? false);
            } elseif (!empty($s['package_completed'])) {
                $package['status'] = 'expired';
            }
        }
        $trialEnd = !empty($s['trial_end']) ? CarbonImmutable::createFromTimestamp($s['trial_end'], $zone) : null;
        $authorized = !empty($contract->terms['accepted_at']) && !empty($quote['start_trial']) && ($quote['trial_policy'] ?? null) === 'auto_charge';
        $trialTerms = $trialEnd ? ['trial_policy'=>'auto_charge', 'auto_charge_authorized'=>$authorized, 'timezone'=>$zone,
            'trial_ends_at'=>$trialEnd->toIso8601String(), 'trial_last_free_on'=>$trialEnd->subSecond()->toDateString()] : [];
        return $package + $trialTerms + ['billing_mode' => 'automatic', 'auto_status' => $s['status'], 'trial' => $trial, 'can_pause' => false,
            'can_change_payment_card' => $contract->status === 'subscribed' && !empty($s['stripe_customer']) && MembershipCardUpdates::eligible($s),
            'trial_ends_on' => self::date($s['trial_end'], $zone), 'commitment_ends_on' => self::date($s['term_end'], $zone),
            'cancel_scheduled_for' => self::date($s['cancel_at'], $zone), 'next_due_on' => $next,
            'next_amount' => $next ? ($discounted ? $quote['first_amount'] : $quote['regular_amount']) : null,
            'payment_action' => $action];
    }

    private static function date(?int $timestamp, string $zone): ?string
    {
        return $timestamp ? CarbonImmutable::createFromTimestamp($timestamp, $zone)->toDateString() : null;
    }

    private function observation(): int
    {
        return (int) (microtime(true) * 1000000);
    }

    public function webhook(Event $event): bool
    {
        if ($event->account ?? null) return false;
        $payload = $event->data->object->toArray();
        $type = $event->type;
        // A private database rehearsal can share this Stripe sandbox endpoint.
        // Only explicitly tagged, foreign test subscriptions may be acknowledged here.
        if (($event->livemode ?? null) === false && \App\Support\WorkspaceStripeSandbox::enabled()
            && (str_starts_with($type, 'customer.subscription.') || str_starts_with($type, 'invoice.'))) {
            $details = str_starts_with($type, 'customer.subscription.') ? $payload
                : ($payload['parent']['subscription_details'] ?? $payload['subscription_details'] ?? []);
            $metadata = $details['metadata'] ?? [];
            $subscription = str_starts_with($type, 'customer.subscription.') ? $payload['id']
                : ($details['subscription'] ?? $payload['subscription'] ?? null);
            if (($metadata['source'] ?? null) === 'member_subscription'
                && Str::isUuid($metadata['rehearsal'] ?? '') && Str::isUuid($metadata['reference'] ?? '')
                && is_string($subscription) && str_starts_with($subscription, 'sub_')
                && !MembershipCollection::where('reference', $metadata['reference'])
                    ->orWhere('stripe_subscription_id', $subscription)->exists()) {
                \Illuminate\Support\Facades\Log::info('Acknowledged isolated sandbox rehearsal', ['event'=>$event->id]);
                return true;
            }
        }
        if (in_array($type, ['checkout.session.completed','checkout.session.expired'], true) && ($payload['metadata']['source'] ?? null) === 'membership_card_setup') {
            app(MembershipCardUpdates::class)->webhook($payload['metadata']['reference'], $payload['id']);
            return true;
        }
        if (str_starts_with($type, 'checkout.session.') && ($payload['metadata']['source'] ?? null) === 'member_subscription') {
            $contract = MembershipCollection::where('reference', $payload['metadata']['reference'])->firstOrFail();
            if (!$contract->session_id) $contract->update(['session_id' => $payload['id'], 'url' => $payload['url'] ?? null]);
            app(MembershipCollections::class)->refresh($contract);
            return true;
        }
        if (str_starts_with($type, 'customer.subscription.') && ($payload['metadata']['source'] ?? null) === 'member_subscription') {
            $contract = MembershipCollection::where('reference', $payload['metadata']['reference'])->firstOrFail();
            $observed = $this->observation();
            $this->sync($contract, $this->gateway->subscription($payload['id']), $observed);
            return true;
        }
        if (in_array($type, ['invoice.created','invoice.finalized','invoice.paid','invoice.payment_succeeded','invoice.payment_failed','invoice.payment_action_required','invoice.voided','invoice.marked_uncollectible'], true)) {
            $details = $payload['parent']['subscription_details'] ?? $payload['subscription_details'] ?? [];
            $subId = $payload['subscription'] ?? $details['subscription'] ?? null;
            if (($details['metadata']['source'] ?? null) !== 'member_subscription' &&
                (!$subId || !MembershipCollection::where('stripe_subscription_id', $subId)->exists())) return false;
            $this->invoice($payload['id']);
            return true;
        }
        if ($type === 'invoice_payment.paid' && ($id = $payload['invoice'] ?? null)
            && MembershipCollection::where('stripe_invoice_id', $id)->exists()) {
            $this->invoice($id);
            return true;
        }
        if (in_array($type, ['charge.updated','charge.refunded'], true)) {
            $id = MembershipCollection::where('stripe_charge', $payload['id'])->value('stripe_invoice_id');
            if ($id) { $this->invoice($id); return true; }
        }
        return false;
    }
}
