<?php

namespace App\Services;

use App\Support\WorkspaceStripeSandbox;
use Stripe\StripeClient;

/** Read-only platform-account clearing and automatic-payout evidence. */
class StripeWalletGateway
{
    private function client(): StripeClient
    {
        abort_if(config('preview.enabled') && ! WorkspaceStripeSandbox::enabled(), 409, 'Stripe reconciliation requires the sandbox workspace.');
        $secret = trim((string) config('services.stripe.secret'));
        abort_unless($secret, 409, 'Stripe is not configured.');
        return new StripeClient($secret);
    }

    private function checked(array $object): array
    {
        abort_if(config('preview.workspace') && ($object['livemode'] ?? false), 409, 'Live Stripe data is not accepted in this workspace.');
        return $object;
    }

    public function charge(string $id): array
    {
        $client = $this->client();
        $charge = $this->checked($client->charges->retrieve($id, ['expand'=>['balance_transaction','refunds.data.balance_transaction','refunds.data.failure_balance_transaction']])->toArray());
        if (!empty($charge['refunds']['has_more'])) {
            $charge['refunds']['data'] = [];
            foreach ($client->refunds->all(['charge'=>$id, 'limit'=>100, 'expand'=>['data.balance_transaction','data.failure_balance_transaction']])->autoPagingIterator() as $refund) {
                $charge['refunds']['data'][] = $refund->toArray();
            }
        }
        return $charge;
    }

    public function accountId(): string
    {
        return (string) $this->client()->accounts->retrieve()->id;
    }

    public function dispute(string $charge, ?string $id = null): ?array
    {
        if ($id) return $this->checked($this->client()->disputes->retrieve($id)->toArray());
        $items = $this->client()->disputes->all(['charge'=>$charge, 'limit'=>1])->data;
        return $items ? $this->checked($items[0]->toArray()) : null;
    }

    public function payout(string $id): array
    {
        return $this->checked($this->client()->payouts->retrieve($id)->toArray());
    }

    public function payouts(int $since): iterable
    {
        foreach ($this->client()->payouts->all(['created'=>['gte'=>$since], 'limit'=>100])->autoPagingIterator() as $payout) {
            yield $this->checked($payout->toArray());
        }
    }

    public function transactions(string $payout): iterable
    {
        // Stripe supports this relation for reconciled automatic payouts only.
        foreach ($this->client()->balanceTransactions->all(['payout'=>$payout, 'limit'=>100])->autoPagingIterator() as $transaction) {
            yield $transaction->toArray();
        }
    }
}
