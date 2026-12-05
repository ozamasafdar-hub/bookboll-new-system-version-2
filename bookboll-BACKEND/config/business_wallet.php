<?php

return ['enabled' => env('BUSINESS_WALLET_ENABLED', true), 'settlement_currency' => true, 'stripe_payout_timezone' => env('STRIPE_PAYOUT_TIMEZONE', 'UTC'), 'offline_rate' => 3];
