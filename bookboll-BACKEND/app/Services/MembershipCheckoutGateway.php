<?php

namespace App\Services;

use App\Models\MembershipCollection;
use App\Models\User;
use App\Support\DatedMembershipPayments;
use App\Support\Money;
use App\Support\PrepaidMembershipAccess;
use App\Support\PaymentReleaseGate;
use App\Support\WorkspaceStripeSandbox;
use Illuminate\Support\Facades\DB;
use Stripe\StripeClient;

class MembershipCheckoutGateway
{
    private function client(): StripeClient
    {
        if (config('preview.enabled') || config('preview.workspace')) {
            abort_unless(WorkspaceStripeSandbox::enabled(), 409, 'Membership checkout is unavailable in this workspace.');
        } else {
            app(PaymentReleaseGate::class)->assertReady();
        }
        $key = config('services.stripe.secret');
        abort_unless($key, 409, 'Online membership payments are unavailable.');

        return new StripeClient($key);
    }

    public function create(MembershipCollection $order): array
    {
        $return = rtrim(config('app.url'), '/').'/api/membership-receipts/'.$order->reference;
        if (!empty($order->terms['sale_quote']['automatic']) || ($order->terms['sale_quote']['payment_option']??'')==='monthly') {
            $quote = $order->terms['sale_quote'];
            $client = $this->client();
            $metadata = ['source' => 'member_subscription', 'reference' => $order->reference, 'terms_fingerprint' => $quote['fingerprint']];
            $interval = ['weekly' => 'week', 'monthly' => 'month', 'yearly' => 'year'][$order->interval];
            $regular = Money::toMinor($quote['regular_amount'], $order->currency);
            $params = [
                'mode' => 'subscription', 'payment_method_types' => ['card'], 'payment_method_collection' => 'always',
                'line_items' => [['quantity' => 1, 'price_data' => ['currency' => strtolower($order->currency),
                    'unit_amount' => $regular, 'product_data' => ['name' => $order->title], 'recurring' => ['interval' => $interval]]]],
                'metadata' => $metadata, 'subscription_data' => ['metadata' => $metadata],
                'success_url' => $return, 'cancel_url' => $return.'?cancelled=1',
            ];
            $user = User::findOrFail($order->customer_id);
            $customer = $this->knownCustomer($client, $user);
            if ($customer) $params['customer'] = $customer->id;
            else $params['customer_email'] = $user->email;
            if ($quote['start_trial']) {
                // Respect the date shown before consent even when a checkout is completed on a later day.
                $trialEnd = \Carbon\CarbonImmutable::parse($quote['trial_end'], $quote['timezone'])->startOfDay()->timestamp;
                $fixed = isset($quote['trial_timing']) ? $quote['trial_timing'] === 'fixed' : $trialEnd > now()->addHours(48)->timestamp;
                if ($fixed) {
                    abort_unless($trialEnd > now()->addHours(48)->timestamp, 409, 'The trial dates have changed. Review your payment schedule again.');
                    $params['subscription_data']['trial_end'] = $trialEnd;
                } else {
                    // Stripe permits a one-day trial with a relative duration; absolute ends require 48 hours.
                    $params['subscription_data']['trial_period_days'] = $quote['trial_days'];
                }
                $params['subscription_data']['trial_settings'] = ['end_behavior' => ['missing_payment_method' => 'cancel']];
            }
            if ($quote['offer_cycles']) {
                $count = $quote['offer_cycles'];
                $coupon = ['currency' => strtolower($order->currency), 'amount_off' => $regular - $order->amount_minor,
                    'duration' => $count === 1 ? 'once' : 'repeating', 'name' => 'Introductory membership price'];
                if ($count > 1) $coupon['duration_in_months'] = $count * ($interval === 'year' ? 12 : 1);
                $discount = $client->coupons->create($coupon, ['idempotency_key' => 'member-offer:'.$order->reference]);
                $params['discounts'] = [['coupon' => $discount->id]];
            }
            if ($credit=MembershipCreditPayments::amount($order)) {
                $offset=$regular-MembershipCreditPayments::cash($order);
                abort_unless($offset>0 && $offset<=$regular,409,'Review the membership credit amount.');
                $coupon=$client->coupons->create(['currency'=>strtolower($order->currency),'amount_off'=>$offset,'duration'=>'once',
                    'name'=>'Bookboll credit'.($offset>$credit?' and introductory price':'')],['idempotency_key'=>'member-credit:'.$order->reference]);
                $params['discounts']=[['coupon'=>$coupon->id]];
                $params['subscription_data']['metadata']['bookboll_credit_payment']=(string)$order->terms['credit']['payment_id'];
            }
            return $client->checkout->sessions->create($params, ['idempotency_key' => 'membership:'.$order->reference])->toArray();
        }

        $metadata = ['source' => 'member_dues', 'reference' => $order->reference];
        if (!empty($order->terms['sale_quote']['fingerprint'])) $metadata['terms_fingerprint'] = $order->terms['sale_quote']['fingerprint'];
        $expiry = [];
        $quote = $order->terms['sale_quote'] ?? [];
        if (\App\Support\PrepaidMembershipAccess::fixed($quote)) {
            $cutoff = \Carbon\CarbonImmutable::parse($quote['sales_close_at']);
            abort_if(now()->gte($cutoff), 409, 'Online enrolment for these membership dates has closed.');
            // Use a stable expiry for Stripe idempotency and cap an open session at local midnight.
            $expiry['expires_at'] = min($cutoff->addMinutes(31)->timestamp, $order->created_at->timestamp + 86400);
        }
        return $this->client()->checkout->sessions->create([
            ...$expiry,
            'mode' => 'payment',
            'line_items' => [['quantity' => 1, 'price_data' => ['currency' => strtolower($order->currency),
                'unit_amount' => MembershipCreditPayments::cash($order), 'product_data' => ['name' => $order->title]]]],
            'metadata' => $metadata,
            'payment_intent_data' => ['metadata' => $metadata],
            'success_url' => $return, 'cancel_url' => $return.'?cancelled=1',
        ], ['idempotency_key' => 'membership:'.$order->reference.(isset($order->terms['checkout_attempt']) ? ':'.$order->terms['checkout_attempt'] : '')])->toArray();
    }

    public function expire(string $session): void
    {
        $this->client()->checkout->sessions->expire($session, []);
    }

    public function retrieve(string $session): array
    {
        return $this->client()->checkout->sessions->retrieve($session, [
            'expand' => ['payment_intent.latest_charge.balance_transaction'],
        ])->toArray();
    }

    public function subscription(string $id): array
    {
        return $this->client()->subscriptions->retrieve($id)->toArray();
    }

    public function createCardSetup(string $customer, string $currency, array $metadata, string $return): array
    {
        return $this->client()->checkout->sessions->create([
            'mode'=>'setup', 'customer'=>$customer, 'currency'=>strtolower($currency), 'payment_method_types'=>['card'],
            'metadata'=>$metadata, 'setup_intent_data'=>['metadata'=>$metadata],
            'success_url'=>$return, 'cancel_url'=>$return.'&card_setup_cancelled=1',
        ], ['idempotency_key'=>'membership-card-setup:'.$metadata['reference']])->toArray();
    }

    public function cardSetup(string $session): array
    {
        return $this->client()->checkout->sessions->retrieve($session, ['expand'=>['setup_intent.payment_method']])->toArray();
    }

    public function updateSubscriptionCard(string $subscription, string $method, string $reference): array
    {
        return $this->client()->subscriptions->update($subscription, ['default_payment_method'=>$method],
            ['idempotency_key'=>'membership-card-apply:'.$reference])->toArray();
    }

    private function knownCustomer(StripeClient $client, User $user): ?\Stripe\Customer
    {
        $prior = MembershipCollection::where('customer_id', $user->id)->whereNotNull('stripe_subscription_id')
            ->whereNotNull('billing_state->stripe_customer')->latest('id')->first();
        $known = $prior?->billing_state['stripe_customer'] ?? $user->stripe_id;
        if (!$known) return null;
        try {
            $customer = $client->customers->retrieve($known);
            if (empty($customer->deleted) && ($prior || (string) ($customer->metadata['bookboll_user_id'] ?? '') === (string) $user->id)) return $customer;
        } catch (\Stripe\Exception\InvalidRequestException $e) {
            if ($e->getStripeCode() !== 'resource_missing') throw $e;
        }
        return null;
    }

    /** Create an already-bounded subscription. The hosted first invoice collects and saves the card. */
    public function fixedSubscription(MembershipCollection $order): array
    {
        if ($order->stripe_subscription_id) return $this->subscription($order->stripe_subscription_id);
        $client = $this->client();
        $state = $order->billing_state ?? [];
        $quote = $order->terms['sale_quote'];
        if (empty($state['package_customer'])) {
            $user = User::findOrFail($order->customer_id);
            $customer = $this->knownCustomer($client, $user) ?? $client->customers->create([
                'email' => $user->email, 'metadata' => ['bookboll_user_id' => $user->id],
            ], ['idempotency_key' => 'package-customer:'.$order->reference]);
            $anchor = !empty($customer->test_clock) ? $this->testClockTime($customer->test_clock) : now()->timestamp;
            $cutoff = \Carbon\CarbonImmutable::createFromTimestamp($anchor, 'UTC')->addMonthsNoOverflow($quote['package_months'])->timestamp;
            // Start with a conservative cap before Stripe confirms its actual billing anchor. The first paid
            // invoice sync aligns the exact end. An interrupted write can never leave a fourth period open.
            if (empty($customer->test_clock)) $cutoff -= 300;
            // Keep the parameters repeatable across connection errors and concurrent buyer requests.
            MembershipCollection::whereKey($order->id)->whereNull('billing_state->package_customer')
                ->update(['billing_state' => json_encode($state + ['package_customer' => $customer->id, 'package_cutoff' => $cutoff, 'package_clock' => $customer->test_clock ?? null], JSON_THROW_ON_ERROR)]);
            $state = $order->fresh()->billing_state;
        }
        $customerId = $state['package_customer'];
        foreach ($client->subscriptions->all(['customer' => $customerId, 'status' => 'all', 'limit' => 100])->autoPagingIterator() as $existing) {
            if (($existing->metadata['reference'] ?? '') === $order->reference) return $existing->toArray();
        }
        $metadata = ['reference' => $order->reference, 'source' => 'member_subscription', 'terms_fingerprint' => $quote['fingerprint']];
        $price = $client->prices->create(['currency' => strtolower($order->currency), 'unit_amount' => $order->amount_minor,
            'recurring' => ['interval' => 'month'], 'product_data' => ['name' => $order->title]], ['idempotency_key' => 'package-price:'.$order->reference]);
        $params = [
            'customer' => $customerId, 'items' => [['price' => $price->id, 'quantity' => 1]],
            'cancel_at' => (int) $state['package_cutoff'], 'proration_behavior' => 'none', 'payment_behavior' => 'default_incomplete',
            'payment_settings' => ['payment_method_types' => ['card'], 'save_default_payment_method' => 'on_subscription'],
            'metadata' => $metadata, 'description' => $order->title.' · '.$quote['package_months'].' monthly instalments',
        ];
        $key = ['idempotency_key' => 'fixed-membership:'.$order->reference];
        if (!PrepaidMembershipAccess::fixed($quote)) return $client->subscriptions->create($params, $key)->toArray();

        // Serialize first-invoice creation with expiry at the date boundary. A retry recovers the
        // original Stripe subscription if the response was lost after Stripe created it.
        $subscription = DB::transaction(function () use ($order, $client, $quote, $state, $params, $key) {
            $locked = MembershipCollection::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->stripe_subscription_id) return $this->subscription($locked->stripe_subscription_id);
            if ($locked->status !== 'open') return null;
            $timestamp = !empty($state['package_clock']) ? $this->testClockTime($state['package_clock']) : now()->timestamp;
            $dates = DatedMembershipPayments::installmentDates($timestamp, $quote['package_months'], $quote['timezone']);
            if ($dates !== $quote['installment_dates'] || end($dates) > $quote['term_ends_on']) {
                foreach ($client->subscriptions->all(['customer' => $params['customer'], 'status' => 'all', 'limit' => 100])->autoPagingIterator() as $existing) {
                    if (($existing->metadata['reference'] ?? '') === $order->reference) return $existing->toArray();
                }
                $locked->update(['status'=>'expired']);
                return null;
            }
            $created = $client->subscriptions->create($params, $key);
            $locked->update(['stripe_subscription_id'=>$created->id]);
            return $created->toArray();
        });
        abort_unless($subscription, 409, 'The monthly payment dates have changed. Review the available term prices again.');
        return $subscription;
    }

    public function voidInvoice(string $id): void
    {
        $this->client()->invoices->voidInvoice($id, []);
    }

    /** Invoice-specific tender offset; never put wallet funds in a shared Stripe customer balance. */
    public function applyInvoiceCredit(array $invoice, MembershipCollection $order): void
    {
        $amount=MembershipCreditPayments::amount($order);
        abort_unless($amount>0 && $invoice['status']==='draft' && $order->stripe_invoice_id===$invoice['id'],409,'Credit requires this membership draft invoice.');
        foreach ($this->client()->invoiceItems->all(['customer'=>$invoice['customer'],'limit'=>100])->autoPagingIterator() as $item) {
            if (($item->invoice??null)===$invoice['id'] && ($item->metadata['credit_payment_id']??'')===(string)$order->terms['credit']['payment_id']) {
                abort_unless((int)$item->amount===-$amount && strtoupper($item->currency)===$order->currency,409,'The saved invoice credit amount changed.');
                return;
            }
        }
        $this->client()->invoiceItems->create(['customer'=>$invoice['customer'],'invoice'=>$invoice['id'],
            'currency'=>strtolower($order->currency),'amount'=>-$amount,'discountable'=>false,
            'description'=>'Paid with Bookboll credit','metadata'=>['source'=>'bookboll_credit','reference'=>$order->reference,
                'credit_payment_id'=>(string)$order->terms['credit']['payment_id']]], ['idempotency_key'=>'member-invoice-credit:'.$invoice['id']]);
    }

    public function restoreIntroductoryOffer(MembershipCollection $contract): void
    {
        $quote=$contract->terms['sale_quote'];
        $remaining=(int)($quote['offer_cycles']??0)-1;
        if ($remaining<=0 || !MembershipCreditPayments::amount($contract)) return;
        $subscription=$this->subscription($contract->stripe_subscription_id);
        if (($subscription['metadata']['credit_offer_restored']??'')===$contract->reference) return;
        $regular=Money::toMinor($quote['regular_amount'],$contract->currency);
        $discount=$regular-$contract->amount_minor;
        if ($discount<=0) return;
        $coupon=['currency'=>strtolower($contract->currency),'amount_off'=>$discount,'duration'=>$remaining===1?'once':'repeating','name'=>'Remaining introductory membership price'];
        if ($remaining>1) $coupon['duration_in_months']=$remaining*($contract->interval==='yearly'?12:1);
        $created=$this->client()->coupons->create($coupon,['idempotency_key'=>'member-remaining-offer:'.$contract->reference]);
        $this->client()->subscriptions->update($contract->stripe_subscription_id,['discounts'=>[['coupon'=>$created->id]],'proration_behavior'=>'none',
            'metadata'=>['credit_offer_restored'=>$contract->reference]],
            ['idempotency_key'=>'member-remaining-offer-apply:'.$contract->reference]);
    }

    public function invoice(string $id): array
    {
        // The installed SDK pins Acacia. Retrieve a canonical invoice independently of the webhook's version.
        return $this->client()->invoices->retrieve($id, ['expand' => ['payment_intent.latest_charge.balance_transaction']],
            ['stripe_version' => '2025-02-24.acacia'])->toArray();
    }

    public function recentInvoiceIds(string $subscription, int $since): iterable
    {
        $invoices = $this->client()->invoices->all(['subscription' => $subscription, 'created' => ['gte' => $since], 'limit' => 100]);
        foreach ($invoices->autoPagingIterator() as $invoice) yield $invoice->id;
    }

    public function testClockTime(string $clock): int
    {
        return (int) $this->client()->testHelpers->testClocks->retrieve($clock)->frozen_time;
    }

    public function cancelSubscription(string $id, ?int $cancelAt, bool $periodEnd, string $key): array
    {
        $client = $this->client();
        if (!$cancelAt && !$periodEnd) {
            return $client->subscriptions->cancel($id, ['invoice_now' => false, 'prorate' => false])->toArray();
        }
        $params = $cancelAt ? ['cancel_at' => $cancelAt, 'proration_behavior' => 'none'] : ['cancel_at_period_end' => true];
        return $client->subscriptions->update($id, $params, ['idempotency_key' => $key])->toArray();
    }
}
