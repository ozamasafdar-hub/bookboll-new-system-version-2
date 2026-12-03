<?php

namespace App\Services;

use App\Models\MembershipCollection;
use App\Models\User;
use App\Support\Money;
use App\Support\PaymentReleaseGate;
use App\Support\WorkspaceStripeSandbox;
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
        if (!empty($order->terms['sale_quote']['automatic'])) {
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
            $prior = MembershipCollection::where('customer_id', $user->id)->whereNotNull('stripe_subscription_id')
                ->whereNotNull('billing_state->stripe_customer')->latest('id')->first();
            if ($known = ($prior?->billing_state['stripe_customer'] ?? $user->stripe_id)) {
                try {
                    $customer = $client->customers->retrieve($known);
                    if (empty($customer->deleted) && ($prior || (string) ($customer->metadata['bookboll_user_id'] ?? '') === (string) $user->id)) {
                        $params['customer'] = $customer->id;
                    }
                } catch (\Stripe\Exception\InvalidRequestException $e) {
                    if ($e->getStripeCode() !== 'resource_missing') throw $e;
                }
            }
            if (!isset($params['customer'])) $params['customer_email'] = $user->email;
            if ($quote['start_trial']) {
                // Respect the date shown before consent even when a checkout is completed on a later day.
                $trialEnd = \Carbon\CarbonImmutable::parse($quote['trial_end'], $quote['timezone'])->startOfDay()->timestamp;
                if ($trialEnd > now()->addHours(48)->timestamp) {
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
            return $client->checkout->sessions->create($params, ['idempotency_key' => 'membership:'.$order->reference])->toArray();
        }

        $metadata = ['source' => 'member_dues', 'reference' => $order->reference];
        if (!empty($order->terms['sale_quote']['fingerprint'])) $metadata['terms_fingerprint'] = $order->terms['sale_quote']['fingerprint'];
        return $this->client()->checkout->sessions->create([
            'mode' => 'payment', 'payment_method_types' => ['card'],
            'line_items' => [['quantity' => 1, 'price_data' => ['currency' => strtolower($order->currency),
                'unit_amount' => $order->amount_minor, 'product_data' => ['name' => $order->title]]]],
            'metadata' => $metadata,
            'payment_intent_data' => ['metadata' => $metadata],
            'success_url' => $return, 'cancel_url' => $return.'?cancelled=1',
        ], ['idempotency_key' => 'membership:'.$order->reference])->toArray();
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
