<?php

return [

    /*
    | Region assumed for phone numbers entered without a country code (ISO 3166 code).
    */
    'phone_region' => env('RSVP_PHONE_REGION', 'US'),

    /*
    | Households that still haven't replied get one reminder this many days before the
    | event's reply-by date. Events without a reply-by date get no automatic reminder.
    */
    'reminder_days_before' => (int) env('RSVP_REMINDER_DAYS', 3),

];
