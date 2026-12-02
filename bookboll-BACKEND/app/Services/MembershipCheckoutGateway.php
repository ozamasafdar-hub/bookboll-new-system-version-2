<?php

namespace App\Services;

use App\Models\MembershipCollection;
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

        return $this->client()->checkout->sessions->create([
            'mode' => 'payment', 'payment_method_types' => ['card'],
            'line_items' => [['quantity' => 1, 'price_data' => ['currency' => strtolower($order->currency),
                'unit_amount' => $order->amount_minor, 'product_data' => ['name' => $order->title]]]],
            'metadata' => ['source' => 'member_dues', 'reference' => $order->reference],
            'payment_intent_data' => ['metadata' => ['source' => 'member_dues', 'reference' => $order->reference]],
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
}
