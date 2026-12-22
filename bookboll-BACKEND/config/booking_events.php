<?php

// Independent preview controls. These never publish events or permit payments.
return [
    'review' => env('BOOKING_EVENTS_REVIEW', false),
    'capture' => env('BOOKING_EVENTS_CAPTURE', false),
    // This flag cannot open invitations outside an isolated preview workspace.
    'invitations' => env('BOOKING_EVENTS_INVITATIONS', true),
];
