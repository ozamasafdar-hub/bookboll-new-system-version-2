<?php

return [
    // The isolated preview exercises the request step. Production stays opt-in
    // until the separate processor delivery worker is released.
    // Already reserved refunds keep their policy even if new offers are disabled.
    'enabled' => env('REFUND_DECISIONS_ENABLED',
        env('PAYMENTS_PREVIEW', false) && env('BOOKBOLL_WORKSPACE', false) && env('WORKSPACE_STRIPE_SANDBOX', false)),
];
