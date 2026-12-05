<?php

/*
|--------------------------------------------------------------------------
| Booking payment states
|--------------------------------------------------------------------------
|
| How far a booking is from being paid, as the calendar and booking lists
| colour it. The KEY is decided by App\Support\BookingPaymentState from the
| booking's payments; this file only says what each key looks like.
|
| `tone` is for the mobile app, whose brand colour follows the theme the
| user picked: it maps `brand` to its own primary colour and the rest to its
| fixed palette. `color` is the hex for anything that cannot do that — the
| web dashboard, an export, an email.
|
| Three colours, by request: yellow for anything still owed (nothing paid, or
| a deposit with the balance due), the brand blue only once fully paid, red
| for cancelled. Unpaid and deposit-paid stay separate KEYS — their labels
| differ — but share the one yellow.
|
*/

return [

    'states' => [
        'cancelled' => [
            'label' => 'Cancelled',
            'tone'  => 'danger',
            'color' => '#E72828',
        ],
        'not_required' => [
            'label' => 'No payment needed',
            'tone'  => 'muted',
            'color' => '#9CA3AF',
        ],
        'unpaid' => [
            'label' => 'Nothing paid yet, due at the venue',
            'tone'  => 'warning',
            'color' => '#FACC15',
        ],
        'deposit_paid' => [
            'label' => 'Deposit paid, balance due at the venue',
            'tone'  => 'warning',
            'color' => '#FACC15',
        ],
        'paid' => [
            'label' => 'Fully paid',
            'tone'  => 'brand',
            'color' => '#2D9CDB',
        ],
    ],

];
