<?php

namespace App\Services;

use App\Support\WorkspaceStripeSandbox;
use Stripe\StripeClient;

/** Read-only processor facts. No estimated rates and no money movement. */
class StripeProcessingFeeGateway
{
    public function charge(string $id): array
    {
        abort_if(config('preview.enabled') && ! WorkspaceStripeSandbox::enabled(), 409, 'Stripe fee lookup requires the sandbox workspace.');
        $secret = trim((string) config('services.stripe.secret'));
        abort_unless($secret, 409, 'Stripe is not configured.');
        $charge = (new StripeClient($secret))->charges->retrieve($id, ['expand' => ['balance_transaction']])->toArray();
        abort_if(config('preview.workspace') && ($charge['livemode'] ?? false), 409, 'Live Stripe data is not accepted in this workspace.');

        return $charge;
    }
}
