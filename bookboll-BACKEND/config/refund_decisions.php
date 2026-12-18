<?php

return [
    // Production delivery requires a separate explicit rollout.
    'deliver_cards' => env('REFUND_CARD_DELIVERY_ENABLED',
        env('PAYMENTS_PREVIEW', false) && env('BOOKBOLL_WORKSPACE', false) && env('WORKSPACE_STRIPE_SANDBOX', false)),
    // Already reserved refunds keep their policy even if new offers are disabled.
    'enabled' => env('REFUND_DECISIONS_ENABLED',
        env('PAYMENTS_PREVIEW', false) && env('BOOKBOLL_WORKSPACE', false) && env('WORKSPACE_STRIPE_SANDBOX', false)),
];
