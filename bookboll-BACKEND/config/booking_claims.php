<?php
return [
    'url' => env('BOOKING_CLAIM_SITE_URL', env('FRONTEND_URL', 'https://bookboll.com')),
    // Meta-approved utility template: body variable 1 is the claim URL.
    'whatsapp_template' => env('BOOKING_CLAIM_WHATSAPP_TEMPLATE', 'booking_claim'),
    'whatsapp_language' => env('BOOKING_CLAIM_WHATSAPP_LANGUAGE', 'en'),
];
