<?php

return [

    /*
    | Reverse proxies allowed to set X-Forwarded-* headers, as a comma-separated list of
    | IPs or CIDR ranges (e.g. "192.168.1.246" or "10.0.0.0/8"). Read by Laravel's
    | TrustProxies middleware. Leave empty when nothing sits in front of the app; set it
    | behind a proxy, or links come out as http:// and Twilio signatures fail.
    */
    'proxies' => env('TRUSTED_PROXIES') ?: null,

];