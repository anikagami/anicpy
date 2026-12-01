<?php

$setting = trim((string) env('TRUSTED_PROXIES'));

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | The reverse proxies whose X-Forwarded-* headers the application believes
    | when it works out a visitor's address and the scheme and host of a
    | request. Laravel's TrustProxies middleware reads this setting on every
    | request, so it can come from the environment of a container.
    |
    | TRUSTED_PROXIES takes one of these values, and a blank value counts as
    | not set:
    |
    | *     Every sender is trusted. This is the default, and it suits a
    |       container behind a proxy whose address is not known in advance. It
    |       also lets anything that reaches the container directly forge those
    |       headers, including the address that the login throttle counts.
    | none  No proxy is trusted, so the headers are ignored. Use it when
    |       visitors reach the container without a proxy in front of it.
    | list  Addresses or networks (CIDR) separated by commas, such as
    |       "172.18.0.0/16,10.0.0.5", for a proxy at a known address.
    |
    */

    'proxies' => match (strtolower($setting)) {
        '' => '*',
        'none' => [],
        default => $setting,
    },

];
