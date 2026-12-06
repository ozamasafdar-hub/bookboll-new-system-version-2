<?php

return [
    // This release is a shadow journal only. No value here enables a money dispatcher.
    'shadow_enabled' => env('ACCOUNTING_SHADOW_ENABLED', false),
    'policy_version' => 'bookboll-accounting-2026-12-06-v1',
    'policy_approved_on' => '2026-12-06',
    'settlement_currency' => 'AUD',
    'refund_floor_minor' => 0,
    'provider_minimum_minor' => 5000,
    'provider_cycle_limit_minor' => 100000,
    'company_request_limit_minor' => 250000,
    'pool_rolling_day_limit_minor' => 500000,
    'verification_max_age_seconds' => 900,
    'reconciliation_max_age_seconds' => 86400,
    'minimum_shadow_days' => 30,
    'automatic_company_withdrawals' => false,
];
