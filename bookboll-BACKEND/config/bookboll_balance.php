<?php

return [
    // This release cannot send real money. There is deliberately no live-mode switch.
    'sandbox_token' => env('WISE_SANDBOX_TOKEN'),
    'sandbox_profile_id' => env('WISE_SANDBOX_PROFILE_ID'),
    'sandbox_balance_id' => env('WISE_SANDBOX_BALANCE_ID'),
    'sandbox_recipient_id' => env('WISE_SANDBOX_RECIPIENT_ID'),
];
