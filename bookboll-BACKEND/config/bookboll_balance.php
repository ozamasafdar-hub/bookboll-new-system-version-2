<?php

return [
    // This release cannot send real money. There is deliberately no live-mode switch.
    // Read-only bank statement access for matching recorded deposits.
    'stripe_deposit_destination' => env('WISE_STRIPE_DESTINATION_ID'),
    'statement_token' => env('WISE_STATEMENT_TOKEN'),
    'statement_profile_id' => env('WISE_STATEMENT_PROFILE_ID'),
    'statement_balance_id' => env('WISE_STATEMENT_BALANCE_ID'),
    'sandbox_token' => env('WISE_SANDBOX_TOKEN'),
    'sandbox_profile_id' => env('WISE_SANDBOX_PROFILE_ID'),
    'sandbox_balance_id' => env('WISE_SANDBOX_BALANCE_ID'),
    'sandbox_recipient_id' => env('WISE_SANDBOX_RECIPIENT_ID'),
];
