<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Trusted proxies (plan-WP-07 R18)
|--------------------------------------------------------------------------
|
| The addresses (IP or CIDR, comma separated in TRUSTED_PROXIES) whose
| X-Forwarded-For, -Proto and -Host headers are believed. The framework's
| TrustProxies middleware reads `trustedproxy.proxies` at every request;
| bootstrap/app.php names the headers. An empty list trusts nobody (fail
| closed): the caller's own address keys the rate limits and is stored in
| auth_events. Local: the Docker network of the web container; production
| values come with the infra part of WP-25.
|
*/

return [
    'proxies' => array_values(array_filter(
        array_map(trim(...), explode(',', (string) env('TRUSTED_PROXIES', ''))),
        static fn (string $proxy): bool => $proxy !== '',
    )),
];
