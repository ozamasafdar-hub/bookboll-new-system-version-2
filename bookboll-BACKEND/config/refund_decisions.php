<?php

return [
    // Enable only with the customer selection screen and automated card delivery.
    // Already reserved refunds keep their policy even if new offers are disabled.
    'enabled' => env('REFUND_DECISIONS_ENABLED', false),
];
