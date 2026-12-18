<?php
namespace App\Services;

use Stripe\StripeClient;

/** Isolated processor adapter; integration tests replace this, never move real money. */
class StripeRefundGateway
{
    protected function client(): StripeClient
    {
        abort_if(config('preview.enabled') && !\App\Support\WorkspaceStripeSandbox::enabled(), 409, 'Stripe refunds require the isolated Stripe test-mode workspace. No money will be moved.');
        app(\App\Support\PaymentReleaseGate::class)->assertReady('refunds');
        $secret = trim((string) config('services.stripe.secret'));
        abort_if($secret === '', 409, 'Stripe is not connected to this environment.');
        return new StripeClient($secret);
    }

    public function charge(?string $chargeId, ?string $intentId, ?string $account = null): array
    {
        $client = $this->client();
        $options = $account ? ['stripe_account'=>$account] : [];
        if (!$chargeId) {
            $intent = $client->paymentIntents->retrieve($intentId, ['expand'=>['latest_charge']], $options);
            $chargeId = is_string($intent->latest_charge) ? $intent->latest_charge : $intent->latest_charge?->id;
        }
        abort_unless($chargeId, 422, 'Stripe has no captured charge for this payment.');
        $charge = $client->charges->retrieve($chargeId, ['expand'=>['refunds.data.balance_transaction','refunds.data.failure_balance_transaction']], $options)->toArray();
        if (!isset($charge['refunds']['data']) || !empty($charge['refunds']['has_more'])) {
            $charge['refunds']['data'] = [];
            foreach ($client->refunds->all(['charge' => $chargeId, 'limit' => 100, 'expand'=>['data.balance_transaction','data.failure_balance_transaction']], $options)->autoPagingIterator() as $refund) {
                $charge['refunds']['data'][] = $refund->toArray();
            }
            $charge['refunds']['has_more'] = false;
        }
        return $charge;
    }

    public function create(array $charge, string $reason, string $key, ?string $account): array
    {
        $params = ['charge'=>$charge['id'], 'amount'=>$charge['refund_amount'] ?? $charge['amount'], 'reason'=>$reason,
            'metadata'=>['bookboll_refund_key'=>$key], 'expand'=>['balance_transaction','failure_balance_transaction']];
        if ($reason === '') unset($params['reason']);
        // Destination charges must reverse the provider transfer as well as the fee.
        if (!empty($charge['transfer_data']['destination'])) $params['reverse_transfer'] = true;
        if (!empty($charge['application_fee'])) $params['refund_application_fee'] = true;
        return $this->client()->refunds->create($params,
            array_filter(['idempotency_key'=>$key, 'stripe_account'=>$account]))->toArray();
    }

    public function dispute(string $id, ?string $account = null): array
    {
        return $this->client()->disputes->retrieve($id, [], $account ? ['stripe_account'=>$account] : [])->toArray();
    }
}
