<?php

namespace App\Services;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\ClassProgram;
use App\Models\MembershipCollection;
use App\Models\Payment;
use App\Models\ProviderMember;
use App\Models\ProviderMemberPlan;
use App\Models\User;
use App\Support\MembershipListingPolicy as Policy;
use App\Support\MembershipBillingQuote;
use App\Support\Money;
use App\Support\PrepaidMembershipAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Stripe\Exception\InvalidRequestException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class MembershipCollections
{
    public function __construct(private MembershipCheckoutGateway $gateway, private ProviderMemberLedger $dues, private BusinessWalletLedger $wallets) {}

    /** Refresh gateway evidence before offering another collection on a stale dashboard. */
    public function refreshMember(ProviderMember $member): void
    {
        foreach (MembershipCollection::where('member_id',$member->id)->whereIn('status',['open','settling'])->whereNotNull('session_id')->get() as $order) {
            $this->expireDue($order);
            $this->refresh($order);
        }
    }

    public function purchase(ClassProgram $program, User $customer, ?string $brand, string $reference, ?int $planId = null, array $consent = []): string
    {
        abort_unless(Policy::visible($program, $brand), 404);
        Policy::requireOnlineEnrolment($program);
        $reserve = function () use ($program, $customer, $brand, $reference, $planId, $consent, &$stale) {
            User::whereKey($customer->id)->lockForUpdate()->firstOrFail();
            $program = ClassProgram::whereKey($program->id)->lockForUpdate()->firstOrFail();
            abort_unless(Policy::visible($program, $brand), 404);
            Policy::requireOnlineEnrolment($program);
            $channel = $brand ? 'provider_site' : 'marketplace';
            $plan = $planId ? ProviderMemberPlan::where('program_id', $program->id)->where('active', true)->where('public_sale', true)->findOrFail($planId) : null;
            $terms = $program->listing_details ?? [];
            $quote = MembershipBillingQuote::for($program, $plan, (bool) ($consent['start_trial'] ?? false), $consent['payment_option'] ?? null);
            $quote = \App\Support\MembershipPromotion::quote($program,$quote,$customer,$consent['promocode'] ?? null,$channel,true);
            $quote = \App\Support\CheckoutTax::membership($program, $quote);
            abort_if($quote['sales_closed'] ?? false, 409, 'Online enrolment for these membership dates has closed.');
            if ($plan && PrepaidMembershipAccess::type($terms, $program->billing_interval)) {
                unset($terms['session_count'], $terms['duration_unit'], $terms['duration_count']);
            }
            if (isset($quote['package_months']) && $terms['package_payments'] === 'both' && count($quote['available_payment_options'] ?? ['monthly','upfront']) > 1) abort_unless(isset($consent['payment_option']), 422, 'Choose monthly instalments or a single upfront payment.');
            if (isset($quote['tax']) || isset($quote['promotion_snapshot']) || isset($terms['billing_mode']) || isset($consent['terms_fingerprint']) || $quote['automatic'] || isset($quote['package_months']) || isset($quote['access_type']) || (!$plan && ($terms['promotion'] ?? '') === 'trial')) {
                MembershipBillingQuote::verify($quote, $consent['terms_fingerprint'] ?? null, (bool) ($consent['accepted_terms'] ?? false));
            }
            if ($quote['start_trial']) abort_unless($quote['automatic'] && $quote['trial_policy'] === 'auto_charge', 422, 'Use the free trial sign-up for this plan.');
            $proof = $consent['provider_reward'] ?? null;
            $provider = !$quote['start_trial']
                ? app(ProviderRewards::class)->quote($customer, $program, $quote['currency'], $quote['tax']['first']['price_minor'] ?? Money::toMinor($quote['first_amount'], $quote['currency']), true)
                : null;
            if ($proof) {
                MembershipBillingQuote::verify($quote, $consent['terms_fingerprint'] ?? null, (bool) ($consent['accepted_terms'] ?? false));
                abort_unless($provider && !empty($consent['accepted_terms'])
                    && !isset($quote['promotion_snapshot']) && !isset($quote['package_months']) && empty($quote['offer_cycles'])
                    && $quote['first_amount'] == $quote['regular_amount'], 422, 'Points require a standard membership checkout.');
                $quote['fingerprint'] = hash('sha256', $quote['fingerprint'].'|'.$proof);
                $quote = \App\Support\CheckoutTax::redeem($quote, $provider['fee_base_minor']);
                if ($quote['automatic']) $quote['offer_cycles'] = 1;
                $terms['provider_reward'] = $proof;
            }
            if (!empty($consent['accepted_terms'])) {
                $terms['sale_quote'] = $quote;
                if (isset($quote['tax'])) $terms['tax'] = $quote['tax']['first'];
                $terms['accepted_at'] = now()->toIso8601String();
                $terms['stripe_terms_version'] = 1;
                $terms['use_credit_for_renewals'] = !empty($consent['use_credit_for_renewals']) && (!empty($quote['automatic']) || ($quote['payment_option']??'')==='monthly');
                if ($terms['use_credit_for_renewals']) $terms['credit_renewal_consent_at']=now()->toIso8601String();
                if (isset($quote['promotion_snapshot'])) $terms['promotion_snapshot'] = $quote['promotion_snapshot'];
            }
            $previous = MembershipCollection::where('customer_id', $customer->id)->where('program_id', $program->id)->where('plan_id', $planId);
            $retry = (clone $previous)->where('reference', $reference)->first();
            if ($retry) {
                $stale = $retry->status === 'open' && !$this->openTermsMatch($retry, $quote, $channel, isset($terms['sale_quote']));
                return $retry;
            }
            abort_if(MembershipCollection::where('reference', $reference)->exists(), 409, 'Start a new checkout for this plan.');
            $open = (clone $previous)->where('status', 'open')->latest('id')->first();
            if ($open) {
                $stale = !$this->openTermsMatch($open, $quote, $channel, isset($terms['sale_quote']));
                return $open;
            }
            abort_if($proof && (!$provider['points_used'] || !hash_equals($provider['proof'], $proof)), 409, 'Your points changed. Refresh the membership price.');
            abort_if((clone $previous)->where('status', 'subscribed')->whereNotIn('billing_state->status', ['canceled', 'incomplete_expired'])->exists(),
                409, 'This automatic membership already exists. Manage it in My memberships.');
            if ($quote['start_trial']) {
                $used = MembershipCollection::where('customer_id', $customer->id)->where('program_id', $program->id)
                    ->whereIn('status', ['trial', 'paid', 'settling', 'subscribed', 'open'])->exists();
                abort_if($used, 409, 'Free trials are available once before the first purchase.');
            }
            $last = (clone $previous)->whereIn('status', ['paid', 'settling'])->whereNotNull('member_id')->latest('id')->first();
            $member = $last ? ProviderMember::find($last->member_id) : null;
            $held = ProviderMember::whereIn('id', (clone $previous)->whereIn('status',['paid','settling','subscribed'])->select('member_id'))
                ->whereNotNull('access_terms')->whereIn('status',['active','paused'])
                ->withCount(['attendance as present_visits'=>fn ($q) => $q->where('status','present')])->get();
            abort_if($held->contains(fn ($pass) => in_array($pass->effectiveStatus(), ['active','upcoming','paused'], true)), 409,
                'You have a pass for this membership. Check your access dates and remaining visits in My memberships.');
            abort_if($member?->effectiveStatus() === 'active' && isset($last->terms['sale_quote']['package_months']), 409, 'Your package is already active. Check My memberships for its end date.');
            if ($member && $member->billing_interval !== 'once' && $member->effectiveStatus() === 'active') {
                abort_if($proof, 422, 'Points apply to a new membership only.');
                abort_if(isset($quote['promotion_snapshot']),422,'Promo codes apply to a new enrolment, not an existing renewal.');
                $member = $this->dues->sync($member);
                $due = $this->dues->firstDue($this->dues->summary($member));
                abort_unless($due, 409, 'Your membership is paid up for this period.');

                return $this->periodOrder($member, $due['id'], $customer->id, $channel, $reference);
            }

            abort_if($member?->effectiveStatus() === 'paused', 409, 'Resume your membership before paying for another period.');
            $order = $this->order($program, $quote['first_amount'], $quote['currency'], $quote['interval'],
                ['customer_id' => $customer->id, 'channel' => $channel, 'reference' => $reference, 'plan_id' => $planId, 'plan_name' => $plan?->name, 'terms' => $terms, 'title' => $plan ? Str::limit($program->name.' · '.$plan->name, 255, '') : $program->name]);
            \App\Support\MembershipPromotion::reserve($order);
            if ($provider) {
                abort_unless((int)$order->business_id === $provider['business_id'], 409, 'Membership provider changed.');
                app(ProviderRewards::class)->record($provider, [$order->id => $quote['tax']['first']['price_minor'] ?? $order->amount_minor], (bool)$proof);
            }
            return $order;
        };
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $stale = false;
            $order = DB::transaction($reserve, 3);
            if (!$stale) {
                if (!empty($consent['credit_quote_id'])) app(MembershipCreditPayments::class)->reserve($order,$customer,$consent['credit_quote_id']);
                return $this->link($order);
            }
            // Finish any interrupted session creation with its original idempotency key before expiring it.
            if (!$order->session_id && !$order->stripe_subscription_id) {
                try {
                    $this->link($order);
                } catch (HttpException $exception) {
                    // An obsolete, never-created session may already be marked expired.
                    // Propagate unknown outcomes instead of starting a second payment.
                    if ($order->refresh()->status !== 'expired') throw $exception;
                }
            }
            $status = $this->refresh($order->refresh());
            if ($order->stripe_subscription_id && in_array($status, ['canceled','incomplete_expired'], true)) $status = 'expired';
            if (in_array($status, ['open','incomplete'], true) && $order->stripe_subscription_id) {
                app(AutomaticMembershipBilling::class)->expireInitialInvoice($order);
                $status = $this->refresh($order);
                if (in_array($status, ['canceled','incomplete_expired'], true)) $status = 'expired';
            } elseif ($status === 'open') {
                try {
                    $this->gateway->expire($order->session_id);
                } catch (InvalidRequestException $e) {
                    if ($this->refresh($order) === 'open') throw $e;
                }
                $status = $this->refresh($order);
            }
            abort_unless($status === 'expired', 409, 'Your earlier checkout completed. Check My memberships before starting another.');
            abort_if($order->reference === $reference, 409, 'The old checkout has closed. Review the new terms to continue.');
        }
        abort(409, 'Your checkout changed. Review your membership and try again.');
    }

    private function openTermsMatch(MembershipCollection $order, array $quote, string $channel, bool $requiresSnapshot): bool
    {
        if ($order->charge_id) return true; // A due period keeps the member's originally agreed rate.
        if ($order->channel !== $channel) return false;
        $old = $order->terms['sale_quote'] ?? null;
        if ($old) return ($old['fingerprint'] ?? null) === $quote['fingerprint'];
        if ($requiresSnapshot) return false;
        return !$quote['automatic'] && !$quote['start_trial'] && $order->currency === $quote['currency']
            && $order->interval === $quote['interval'] && $order->amount_minor === Money::toMinor($quote['first_amount'], $quote['currency']);
    }

    public function renew(User $customer, int $memberId, int $chargeId, ?string $brand, string $reference, ?string $creditQuoteId = null): string
    {
        $order = DB::transaction(function () use ($customer, $memberId, $chargeId, $brand, $reference) {
            $member = ProviderMember::with('program.venue')->whereKey($memberId)->lockForUpdate()->firstOrFail();
            abort_unless(MembershipCollection::where('customer_id', $customer->id)->where('member_id', $memberId)
                ->whereIn('status', ['paid', 'settling'])->exists() && Policy::matchesBrand($member->program, $brand), 404);
            abort_unless($member->status === 'active' && $member->billing_interval !== 'once' && Policy::acceptsDues($member->program),
                409, 'This membership cannot currently accept a renewal payment.');

            $member = $this->dues->sync($member);
            $due = $this->dues->firstDue($this->dues->summary($member));
            abort_unless($due && (int) $due['id'] === $chargeId, 409, 'Your payment period has changed. Refresh your memberships to see the amount due.');
            $retry = MembershipCollection::where('reference', $reference)->first();
            if ($retry) {
                abort_unless((int) $retry->member_id === $memberId && (int) $retry->charge_id === $chargeId && $retry->status === 'open',
                    409, 'This checkout has closed. Refresh your membership and try again.');
                return $retry;
            }

            return $this->periodOrder($member, $chargeId, $customer->id, $brand === null ? 'marketplace' : 'provider_site', $reference);
        }, 3);

        if ($creditQuoteId) app(MembershipCreditPayments::class)->reserve($order,$customer,$creditQuoteId);
        return $this->link($order);
    }

    public function periodOrder(ProviderMember $member, int $chargeId, int $actor, string $channel = 'dashboard', ?string $reference = null, ?float $amount = null, ?float $expectedRate = null): MembershipCollection
    {
        $member = ProviderMember::whereKey($member->id)->lockForUpdate()->firstOrFail();
        abort_if($member->automatic_contract_id, 409, 'Stripe collects this automatic membership. Use the subscription invoice for any outstanding payment.');
        $charge = $member->charges()->findOrFail($chargeId);
        $balance = (float) $charge->amount - (float) $charge->payments()->whereNull('voided_at')->sum(DB::raw('amount - reversed_amount'));
        abort_unless($balance > 0, 409, 'This period is already paid.');
        $existing = MembershipCollection::forPeriod($charge->id)->where('status', 'open')->first();
        if ($existing) {
            abort_if($amount !== null && Money::toMinor($amount, $charge->currency) !== $existing->amount_minor,
                409, 'A link for a different amount is already open. Close that link before changing the amount.');
            return $existing;
        }
        $minor = Money::toMinor($amount ?? $balance, $charge->currency);
        abort_unless($minor > 0 && $minor <= Money::toMinor($balance, $charge->currency), 422, 'Enter an amount greater than zero and no more than this period’s outstanding balance.');
        $owner = \App\Support\MembershipContractOwner::effective(\App\Support\MembershipContractOwner::capture($member));
        if ($channel === 'dashboard') {
            $owner['platform_fee'] = \App\Support\CommissionPolicy::membershipRate($member->program, 'collection', !empty($owner['business_id']) ? Business::findOrFail($owner['business_id']) : null);
            abort_if($expectedRate !== null && abs($expectedRate - $owner['platform_fee']['rate']) > 0.001, 409, 'The online collection fee changed. Refresh the membership and review the current fee.');
        }
        return $this->order($member->program, Money::toMajor($minor, $charge->currency), $charge->currency, $member->billing_interval, [
            'reference' => $reference ?: (string) Str::uuid(), 'member_id' => $member->id, 'charge_id' => $charge->id,
            'terms' => $channel === 'dashboard' ? ['collection_fee' => true, 'dashboard_origin' => \App\Support\AccessScope::isPlatform(User::findOrFail($actor)) ? 'platform_dashboard' : 'provider_dashboard'] : [],
            'plan_id' => $member->plan_id, 'actor_id' => $channel === 'dashboard' ? $actor : null, 'customer_id' => $channel === 'dashboard' ? null : $actor, 'channel' => $channel,
        ], $owner);
    }

    private function order(ClassProgram $program, $amount, string $currency, string $interval, array $attributes, ?array $contractOwner = null): MembershipCollection
    {
        $business = $contractOwner !== null ? (!empty($contractOwner['business_id']) ? Business::findOrFail($contractOwner['business_id']) : null) : Policy::business($program);
        abort_if($business?->status === Business::STATUS_SUSPENDED, 403, 'This business cannot accept payments.');
        $minor = Money::toMinor($amount, $currency);
        abort_unless($minor > 0, 422, 'This membership is unavailable for online purchase.');
        $attributes['terms']['platform_fee'] = $contractOwner['platform_fee'] ?? \App\Support\CommissionPolicy::membershipRate($program, $attributes['channel'], $business);
        if ($contractOwner !== null) $attributes['terms']['contract_owner'] = $contractOwner;
        // A subsequent instalment keeps the enrolment rules. A new payment link
        // can have a separately agreed collection fee, recorded above.
        $original = !empty($contractOwner['source_order_id'])
            ? MembershipCollection::find($contractOwner['source_order_id']) : null;
        $attributes['terms']['service_terms'] = $original?->terms['service_terms']
            ?? \App\Support\TransactionTerms::membership($program, $business,
                $original?->terms['sale_quote']['timezone'] ?? $attributes['terms']['sale_quote']['timezone'] ?? null);

        return MembershipCollection::create($attributes + ['business_id' => $business?->id, 'program_id' => $program->id,
            'title' => $program->name, 'currency' => strtoupper($currency), 'amount_minor' => $minor, 'interval' => $interval, 'status' => 'open']);
    }

    public function combinedOrder(ProviderMember $member, array $items, int $actor, string $reference, ?float $expectedRate, int $timeout): MembershipCollection
    {
        return DB::transaction(function() use($member,$items,$actor,$reference,$expectedRate,$timeout) {
            $member=ProviderMember::whereKey($member->id)->lockForUpdate()->firstOrFail();
            abort_unless($member->status==='active' && !$member->automatic_contract_id,409,'This membership cannot accept manual online collections.');
            usort($items,fn($a,$b)=>(int)$a['charge_id']<=>(int)$b['charge_id']);
            $allocations=[];
            foreach($items as $item) {
                $charge=$member->charges()->findOrFail($item['charge_id']);
                $minor=Money::toMinor($item['amount'],$member->currency);
                $balance=Money::toMinor($charge->amount,$member->currency)-Money::toMinor($charge->payments()->whereNull('voided_at')->sum(DB::raw('amount - reversed_amount')),$member->currency);
                $allocations[]=['charge_id'=>$charge->id,'amount_minor'=>$minor,'period_start'=>$charge->period_start,'period_end'=>$charge->period_end];
            }
            $retry=MembershipCollection::where('reference',$reference)->first();
            if($retry) {
                abort_unless((int)$retry->member_id===$member->id && $retry->channel==='dashboard' && ($retry->terms['allocations'] ?? [])===$allocations && ($retry->terms['timeout_minutes'] ?? 0)===$timeout,409,'This link request was already used with different details.');
                return $retry;
            }
            foreach($allocations as $item) {
                $charge=$member->charges()->findOrFail($item['charge_id']);
                $balance=Money::toMinor($charge->amount,$member->currency)-Money::toMinor($charge->payments()->whereNull('voided_at')->sum(DB::raw('amount - reversed_amount')),$member->currency);
                abort_unless($item['amount_minor']>0 && $item['amount_minor']<=$balance,422,'One of the amounts exceeds its period’s outstanding balance. Refresh and review the selected periods.');
                abort_if(MembershipCollection::forPeriod($charge->id)->where('status','open')->exists(),409,'A selected period already has an open payment link. Close it before combining periods.');
            }
            $first=$allocations[0];
            $order=$this->periodOrder($member,$first['charge_id'],$actor,'dashboard',$reference,Money::toMajor($first['amount_minor'],$member->currency),$expectedRate);
            $order->update(['amount_minor'=>array_sum(array_column($allocations,'amount_minor')),
                'expires_at'=>$timeout?now()->addMinutes($timeout):null,
                'terms'=>array_merge($order->terms,['allocations'=>$allocations,'period_ids'=>array_column($allocations,'charge_id'),'timeout_minutes'=>$timeout,'durable_link'=>true])]);
            return $order;
        },3);
    }

    public function expireDue(MembershipCollection $order): void
    {
        if($order->status!=='open' || !$order->expires_at || $order->expires_at->isFuture()) return;
        // A complete or processing checkout must settle; a deadline never cancels paid access.
        if(!$order->session_id) { $this->link($order); $order->refresh(); }
        $session=$this->gateway->retrieve($order->session_id);
        if(($session['status']??'')==='open' && ($session['payment_status']??'')==='unpaid') {
            try { $this->gateway->expire($order->session_id); }
            catch(InvalidRequestException $e) { /* Completion can win the race. Refresh evidence below. */ }
        }
        $this->refresh($order);
    }

    public function shareUrl(MembershipCollection $order): string
    {
        return rtrim(config('app.url'),'/').'/api/membership-pay/'.$order->reference;
    }

    public function link(MembershipCollection $order): string
    {
        if($order->terms['durable_link'] ?? false) {
            // Commit a rejected checkout's expiry and released holds before reporting the error.
            $result = DB::transaction(function () use ($order) {
                try {
                    return $this->checkoutLink(MembershipCollection::whereKey($order->id)->lockForUpdate()->firstOrFail());
                } catch (InvalidRequestException|HttpException $e) {
                    if (MembershipCollection::find($order->id)?->status !== 'expired') throw $e;
                    return $e;
                }
            },3);
            if ($result instanceof \Throwable) throw $result;
            return $result;
        }
        return $this->checkoutLink($order);
    }

    private function checkoutLink(MembershipCollection $order): string
    {
        abort_unless($order->status === 'open', 409, 'This checkout is closed. Refresh the membership to continue.');
        if (MembershipCreditPayments::amount($order)>0 && MembershipCreditPayments::cash($order)===0 && empty($order->terms['sale_quote']['automatic']) && ($order->terms['sale_quote']['payment_option']??'')!=='monthly') {
            $this->settle($order,null);
            return '/my-memberships';
        }
        if (($order->terms['sale_quote']['payment_option'] ?? '') === 'monthly' && !MembershipCreditPayments::amount($order)) {
            return app(AutomaticMembershipBilling::class)->packageInvoice($order);
        }
        if ($order->session_id) {
            $session = $this->refresh($order);
            abort_unless($session === 'open', 409, $session === 'expired' ? 'The link expired. Request a new link.' : 'This payment was already received.');

            if(!($order->terms['session_expired'] ?? false)) return $order->url;
            $terms=$order->terms;
            unset($terms['session_expired']);
            $terms['checkout_attempt']=($terms['checkout_attempt']??0)+1;
            $order->update(['session_id'=>null,'url'=>null,'terms'=>$terms]);
        }
        try {
            $session = $this->gateway->create($order);
        } catch (InvalidRequestException|HttpException $e) {
            // A rejected request has no payable session. Transport failures retain the reservation for an idempotent retry.
            MembershipCollection::whereKey($order->id)->whereNull('session_id')->where('status', 'open')->update(['status' => 'expired']);
            \App\Support\MembershipPromotion::releaseExpired($order);
            app(MembershipCreditPayments::class)->release($order);
            throw $e;
        }
        $order->update(['session_id' => $session['id'], 'url' => $session['url']]);

        return $session['url'];
    }

    public function refresh(MembershipCollection $order): string
    {
        if ($order->stripe_invoice_id) return app(AutomaticMembershipBilling::class)->invoice($order->stripe_invoice_id);
        if (($order->terms['sale_quote']['payment_option'] ?? '') === 'monthly' && $order->stripe_subscription_id) {
            return app(AutomaticMembershipBilling::class)->refreshPackage($order);
        }
        if (! $order->session_id) {
            if ($order->status==='expired') app(MembershipCreditPayments::class)->release($order);
            return $order->status;
        }
        $session = $this->gateway->retrieve($order->session_id);
        if (!empty($order->terms['sale_quote']['automatic']) || ($order->terms['sale_quote']['payment_option']??'')==='monthly') {
            return app(AutomaticMembershipBilling::class)->checkout($order, $session);
        }
        abort_unless($session['id'] === $order->session_id && ($session['metadata']['reference'] ?? null) === $order->reference
            && ($session['metadata']['source'] ?? null) === 'member_dues', 409, 'Membership payment reference mismatch.');
        if (($session['payment_status'] ?? '') !== 'paid') {
            $failedComplete=($session['status']??'')==='complete' && in_array($session['payment_intent']['status']??'', ['canceled','requires_payment_method'],true);
            if (($session['status'] ?? '') === 'expired' || $failedComplete) {
                DB::transaction(function()use($order,$session){
                    $current=MembershipCollection::whereKey($order->id)->lockForUpdate()->firstOrFail();
                    // A card-to-credit switch may retire this session while Stripe is queried.
                    if ($current->session_id!==$session['id'] || !in_array($current->status,['open','expired'],true)) return;
                    if($current->status==='open' && ($current->terms['durable_link'] ?? false) && !$current->expires_at && !MembershipCreditPayments::amount($current) && empty($current->terms['link_reward'])) {
                        $current->update(['terms'=>array_merge($current->terms,['session_expired'=>true])]);
                    } else {
                        $current->update(['status'=>'expired']);
                        \App\Support\MembershipPromotion::releaseExpired($current);
                        app(MembershipCreditPayments::class)->release($current);
                    }
                },3);
            }

            return $order->refresh()->status;
        }
        $pi = $session['payment_intent'];
        if (($order->terms['stripe_terms_version'] ?? 0) >= 1) {
            $fingerprint = $order->terms['sale_quote']['fingerprint'];
            abort_unless(($session['metadata']['terms_fingerprint'] ?? null) === $fingerprint, 409, 'Stripe payment terms do not match this membership.');
        }
        abort_unless((int) $session['amount_total'] === MembershipCreditPayments::cash($order) && strtoupper($session['currency']) === $order->currency,
            409, 'Stripe checkout does not match this membership fee.');
        return $this->settle($order, $pi);
    }

    /** Single receipt and wallet ledger for upfront payments and each paid subscription invoice. */
    public function settle(MembershipCollection $order, ?array $pi): string
    {
        $cash=MembershipCreditPayments::cash($order);
        $charge = $pi['latest_charge'] ?? null;
        abort_if(!$cash && (MembershipCreditPayments::amount($order)!==$order->amount_minor || $order->amount_minor<=0),409,'A complete credit reservation is required.');
        abort_unless(!$cash || (($pi['status'] ?? '') === 'succeeded' && ($charge['paid'] ?? false) && ($charge['captured'] ?? false)
            && (int) $charge['amount_captured'] === $cash && strtoupper($charge['currency']) === $order->currency),
            409, 'Stripe payment does not match this membership fee.');

        // Checkout and invoice snapshots may include the refunded total but omit
        // the rows that identify returns of previously issued customer credit.
        if ($cash && (!empty($charge['refunds']['has_more']) ||
            (int)($charge['amount_refunded'] ?? 0) > collect($charge['refunds']['data'] ?? [])->sum('amount'))) {
            $full = app(StripeRefundGateway::class)->charge($charge['id'], null);
            abort_unless(($full['id'] ?? null) === $charge['id'] && ($full['currency'] ?? null) === $charge['currency']
                && (int)($full['amount_captured'] ?? 0) === $cash && isset($full['amount_refunded'], $full['refunds']['data']),
                409, 'Membership refund evidence does not match this charge.');
            // Keep the expanded balance transaction from checkout for fee allocation.
            $charge['refunds'] = $full['refunds'];
            $charge['amount_refunded'] = $full['amount_refunded'];
        }

        // Stripe can dispute a test or real charge before its payment webhook creates our receipt.
        // Fetch current dispute evidence before acquiring ledger locks or posting provider funds.
        $dispute = !empty($charge['disputed']) ? app(StripeWalletGateway::class)->dispute($charge['id']) : null;
        abort_if(!empty($charge['disputed']) && !$dispute, 409, 'Stripe dispute evidence is incomplete.');

        return DB::transaction(function () use ($order, $charge, $pi, $dispute, $cash) {
            if ($dispute || !empty($charge['refunds']['data'])) {
                $account=app(BookbollTreasury::class)->account('recorded');
                \App\Models\BookbollTreasuryAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
            }
            $business = $order->business_id ? Business::whereKey($order->business_id)->lockForUpdate()->firstOrFail() : null;
            $order = MembershipCollection::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $paidAt = $charge ? Carbon::createFromTimestamp((int) $charge['created'])->timezone(config('app.timezone')) : now();
            $creditId=$order->terms['credit']['payment_id']??null;
            $credit=$creditId?Payment::findOrFail($creditId):null;
            $creditMinor=MembershipCreditPayments::amount($order);
            // Checkouts created before configurable fees were sold at a flat 10%.
            $feeTerms = $order->terms['platform_fee'] ?? ['rate' => 10.0, 'source' => 'historical'];
            $promotion = $order->terms['promotion_snapshot'] ?? null;
            if ($promotion) abort_unless((int)$promotion['customer_minor'] === $order->amount_minor && $promotion['currency'] === $order->currency,409,'The membership discount does not match its payment.');
            $collectionFee = !empty($order->terms['collection_fee']);
            $totalFee = !$order->business_id && !$collectionFee ? 0 : ($promotion ? (int)$promotion['fee_minor'] : Money::percentOf($order->terms['tax']['net_minor'] ?? $order->amount_minor, $feeTerms['rate']));
            $creditFee=(int)($credit?->financial_context['net_fee_minor']??0);
            $fee=$collectionFee?Money::percentOf($cash,$feeTerms['rate']):$totalFee-$creditFee;
            if (! $order->payment_id) {
                $customer = $order->customer_id ? User::findOrFail($order->customer_id) : null;
                if ($customer && $order->member_id) app(ProviderRewards::class)->earnRenewal($order, $customer);
                $member = $order->member_id ? ProviderMember::whereKey($order->member_id)->lockForUpdate()->firstOrFail() : null;
                $amount = Money::toMajor($order->amount_minor, $order->currency);
                if (! $member) {
                    $access = PrepaidMembershipAccess::snapshot($order->terms['sale_quote'] ?? []);
                    $zone = $access['timezone'] ?? $order->terms['sale_quote']['timezone']
                    ?? $order->terms['service_terms']['timezone'] ?? (ClassProgram::findOrFail($order->program_id)->venue?->timezone_override ?: config('app.timezone'));
                    $start = $access['term_starts_on'] ?? $paidAt->copy()->timezone($zone)->toDateString();
                    $packageMonths = $order->terms['sale_quote']['package_months'] ?? null;
                    $duration = $packageMonths ?: ($order->terms['duration_count'] ?? null);
                    $end = $access['term_ends_on'] ?? PrepaidMembershipAccess::endOn($start, $packageMonths ? 'months' : ($order->terms['duration_unit'] ?? null), $duration, $zone);
                    $member = ProviderMember::create(['program_id' => $order->program_id, 'name' => $customer->name, 'email' => $customer->email,
                        'plan_id' => $order->plan_id, 'plan_name' => $order->plan_name, 'starts_on' => $start, 'ends_on' => $end, 'access_terms'=>$access, 'status' => 'active', 'created_by' => $customer->id,
                        'agreed_fee' => ($promotion || isset($order->terms['provider_reward'])) ? $order->terms['sale_quote']['regular_amount'] : $amount, 'currency' => $order->currency,
                        'package_terms' => $packageMonths ? \Illuminate\Support\Arr::only($order->terms['sale_quote'], ['package_months','payment_option','package_cancel','package_total','first_amount','first_charge_on']) +
                            ['package_ends_on' => Carbon::parse($end,$zone)->addDay()->toDateString()] : null,
                        'billing_interval' => in_array($order->interval, ['weekly', 'monthly', 'yearly'], true) ? $order->interval : 'once']);
                    $trial = MembershipCollection::where('program_id', $order->program_id)->where('customer_id', $customer->id)
                        ->where('status', 'trial')->lockForUpdate()->first();
                    if ($trial && empty($trial->terms['converted_member_id'])) {
                        ProviderMember::whereKey($trial->member_id)->where('status', 'active')->update(['status' => 'cancelled']);
                        $trial->update(['terms' => array_merge($trial->terms ?? [], ['converted_member_id' => $member->id])]);
                    }
                    $member = $this->dues->sync($member);
                    $order->member_id = $member->id;
                    $order->charge_id = $member->charges()->where('period_start', $start)->firstOrFail()->id;
                    if ($promotion || isset($order->terms['provider_reward'])) $member->charges()->whereKey($order->charge_id)->update(['amount'=>$amount]);
                }
                $allocations=$order->terms['allocations'] ?? [['charge_id'=>$order->charge_id,'amount_minor'=>$order->amount_minor]];
                $allocated=0; $allocatedFee=0; $allocatedCredit=0; $allocatedCreditFee=0;
                foreach($allocations as $index=>$allocation) {
                    // Only reduce the period debt once the discounted receipt settles.
                    if (!empty($allocation['reward_minor'])) {
                        $period = $member->charges()->whereKey($allocation['charge_id'])->lockForUpdate()->firstOrFail();
                        $newAmount = Money::toMinor($period->amount,$order->currency) - $allocation['reward_minor'];
                        abort_if($newAmount < $allocation['amount_minor'],409,'The membership balance changed. Review this payment.');
                        $period->update(['amount'=>Money::toMajor($newAmount,$order->currency)]);
                    }
                    $allocated+=$allocation['amount_minor'];
                    $creditThrough=intdiv($creditMinor*$allocated,$order->amount_minor);
                    $creditPart=$creditThrough-$allocatedCredit;
                    $cashPart=$allocation['amount_minor']-$creditPart;
                    $cashThrough=$allocated-$creditThrough;
                    $cashFee=$cash?(int)round($fee*$cashThrough/$cash):0;
                    $creditFeeThrough=$creditMinor?(int)round($creditFee*$creditThrough/$creditMinor):0;
                    foreach (['stripe'=>$cashPart,'account_credit'=>$creditPart] as $method=>$part) {
                        if (!$part) continue;
                        $member->payments()->create(['request_id'=>$index===0 && ($method==='stripe' || !$cash)?$order->reference:(string)Str::uuid(),
                            'collection_reference'=>$order->reference,'charge_id'=>$allocation['charge_id'],
                            'amount'=>Money::toMajor($part,$order->currency),'method'=>$method,'paid_on'=>$paidAt->toDateString(),
                            'reference'=>$method==='stripe'?$charge['id']:$credit->payment_id,'recorded_by'=>$order->actor_id ?: $customer->id,
                            'platform_fee_minor'=>$method==='stripe'?$cashFee-$allocatedFee:$creditFeeThrough-$allocatedCreditFee,
                            'platform_fee_rate'=>$collectionFee && $method==='account_credit'?0:$feeTerms['rate'],'platform_fee_source'=>$feeTerms['source']]);
                    }
                    $allocatedCredit=$creditThrough; $allocatedFee=$cashFee; $allocatedCreditFee=$creditFeeThrough;
                }
                $member->activateAfterInitialPayment();
                $venue = $member->program->venue;
                $payment = Payment::withoutEvents(fn () => Payment::updateOrCreate(['id'=>$order->terms['credit']['cash_payment_id']??null],['payment_id' => 'MEM-'.$order->id, 'source_type' => 'membership', 'type' => 'full',
                    'method' => 'online', 'status' => $cash?'paid':'cancelled', 'amount' => Money::toMajor($cash,$order->currency), 'currency' => $order->currency, 'date' => $paidAt, 'paid_at' => $paidAt,
                    'user_id' => $order->customer_id ?: $order->actor_id, 'charge_id' => $charge['id']??null, 'payment_intent_id' => $pi['id']??null,
                    'stripe_receipt_url' => $charge['receipt_url'] ?? null, 'financial_context' => ['business_id' => $order->business_id,
                        'operator' => $order->business_id ? 'provider' : 'bookboll', 'business_name' => $business?->name, 'member_name' => $member->name,
                        'collection_fee' => $collectionFee,
                    'membership_reference' => $order->reference,
                    'terms_version' => $order->terms['service_terms']['version'] ?? null,
                        'dashboard_origin' => $order->channel === 'dashboard' ? ($order->terms['dashboard_origin'] ?? null) : null,
                        'member_email' => $member->email, 'customer_id' => $order->customer_id,
                        'venue_id' => $venue?->id, 'venue_name' => $venue?->name, 'listing_name' => $order->title, 'membership_title' => $order->title,
                        'member_id' => $member->id, 'program_id' => $order->program_id, 'wallet_version' => 2, 'channel' => $order->channel === 'provider_site' ? 'site' : $order->channel,
                        'fee_rate' => $feeTerms['rate'], 'fee_source' => $feeTerms['source'], 'net_fee_minor' => $fee, 'fee_minor' => $fee, 'total_minor' => $cash, 'currency' => $order->currency,
                        ...($creditId?['booking_credit_tender_id'=>$creditId]:[]),
                        ...(isset($order->terms['tax']) ? ['tax' => $order->terms['tax'], 'fee_basis_minor' => $order->terms['tax']['net_minor']] : []),
                        ...($promotion ? ['promotion_snapshot'=>$promotion] : [])]]));
                \App\Support\MembershipPromotion::redeem($order,$cash?$payment->id:$creditId);
                $payment->ownedAllocations()->delete();
                if ($order->business_id || $collectionFee) {
                    foreach (['platform' => $fee, 'venue' => $cash - $fee] as $bucket => $value) {
                        $payment->ownedAllocations()->create(['bucket' => $bucket, 'amount_minor' => $value, 'currency' => $order->currency, 'fee_rate' => $feeTerms['rate'], 'basis' => 'membership_sale']);
                    }
                }
                $order->payment_id = $cash?$payment->id:$creditId;
                $order->stripe_charge = $charge['id']??null;
                if ($credit) {
                    $credit->update(['financial_context'=>array_merge($credit->financial_context,['member_id'=>$member->id,'membership_reference'=>$order->reference])]);
                    app(CustomerBookingCredit::class)->consumePayments([$creditId]);
                }
                if ($cash) app(DocumentDelivery::class)->capture('payment',$payment->id);
                $order->status = 'settling';
                $order->save();
            }
            if (!$cash) { $order->update(['status'=>'paid']); return 'paid'; }
            $bt = $charge['balance_transaction'] ?? null;
            if (! is_array($bt)) {
                return $order->status;
            }
            app(StripeWalletAvailability::class)->recordCharge($charge);
            $gross = (int) $bt['amount'];
            $gatewayFee = (int) $bt['fee'];
            $currency = strtoupper($bt['currency']);
            abort_unless($gross > 0 && $gatewayFee >= 0 && $gross - $gatewayFee === (int) $bt['net'], 409, 'Stripe settlement totals do not match.');
            $platformFee = (int) round($gross * $fee / $cash);
            $metadata = ['balance_transaction_id' => $bt['id'], 'charge_id' => $charge['id'], 'settlement_version' => 2, 'original_currency' => $order->currency,
                'original_amount_minor' => $cash, 'fee_minor' => $platformFee, 'processing_minor' => $gatewayFee, 'membership_reference' => $order->reference,
                ...($promotion ? ['promotion_snapshot'=>$promotion] : [])];
            if ($order->business_id) {
                $wallet = $this->wallets->wallet($order->business_id, $currency);
                BusinessWallet::whereKey($wallet->id)->lockForUpdate()->firstOrFail();
                $walletChannel = match ($order->channel) { 'provider_site' => 'site', 'dashboard' => 'admin', default => $order->channel };
                $extra = ['payment_id' => $order->payment_id, 'channel' => $walletChannel, 'metadata' => $metadata, 'description' => $order->title];
                foreach (['online_payment' => $gross, 'platform_fee' => -$platformFee, 'processing_fee' => -$gatewayFee] as $type => $value) {
                    $this->wallets->entry($wallet, 'membership:'.$order->id.':'.$type, $type, $value, $paidAt->copy(), $extra);
                }
                app(SettlementWalletLedger::class)->convertDebts($wallet, Payment::findOrFail($order->payment_id), [
                    'payment_recorded_at' => $paidAt->format('Y-m-d H:i:s'), 'balance_transaction_id' => $bt['id'],
                    'charge_amount_minor' => $cash, 'settlement_amount_minor' => $gross, 'exchange_rate' => $bt['exchange_rate'] ?? null]);
            }
            $payment = Payment::findOrFail($order->payment_id);
            $payment->forceFill(['processing_cost' => ['status' => 'confirmed', 'payer' => $order->business_id ? 'provider' : 'bookboll', 'amount_minor' => (int) round($gatewayFee * $cash / $gross), 'currency' => $order->currency, 'exchange_rate' => $bt['exchange_rate'] ?? null, 'settlement_currency' => $currency,
                'settlement_payment_minor' => $gross, 'settlement_fee_minor' => $gatewayFee, 'settlement_bookboll_fee_minor' => $platformFee,
                'source' => 'Stripe Balance Transaction API', 'verified_at' => now()->toIso8601String(), 'charge_amount_minor' => $cash,
                'payment_amount_minor' => $cash, 'settlement_amount_minor' => $gross, 'stripe_fee_minor' => $gatewayFee, 'stripe_net_minor' => (int) $bt['net'],
                'balance_transaction_id' => $bt['id'], 'charge_id' => $charge['id'], 'fee_details' => $bt['fee_details'] ?? []]])->saveQuietly();
            app(MembershipWalletLedger::class)->reconcile($payment->fresh(), $charge + ['amount'=>$charge['amount_captured']], $dispute);
            app(StripeDisputeFees::class)->reconcile($charge + ['amount'=>$charge['amount_captured']], $dispute);
            app(StripeReversalMovements::class)->reconcile($charge + ['amount'=>$charge['amount_captured']], $dispute);
            $order->update(['status' => 'paid']);

            return 'paid';
        }, 3);
    }
}
