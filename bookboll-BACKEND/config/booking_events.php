<?php

// Independent, opt-in preview controls. Neither switch publishes an event,
// makes an invitation, changes a reservation or permits payments.
return [
    'review' => env('BOOKING_EVENTS_REVIEW', false),
    'capture' => env('BOOKING_EVENTS_CAPTURE', false),
];
