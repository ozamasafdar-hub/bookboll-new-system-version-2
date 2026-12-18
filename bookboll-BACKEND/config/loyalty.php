<?php

return [
    // Cut over new bookings independently of existing balances and frozen awards.
    'stop_marketplace_earning' => env('STOP_MARKETPLACE_EARNING',
        env('PAYMENTS_PREVIEW', false) && env('BOOKBOLL_WORKSPACE', false)),
];
