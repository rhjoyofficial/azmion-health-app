<?php

declare(strict_types=1);

return [

    /*
     * The SMS service (plan-WP-15 decision 4):
     *   off        nobody: every SMS ends as `no_service` (on a developer PC with sample mode on it is written down instead)
     *   practice   a service that behaves like a real one and sends nothing; only `local` and `testing`, the app does not start with it elsewhere
     *   <name>     a name of the list below
     */
    'gateway' => env('SMS_GATEWAY', 'off'),

    /*
     * The companies we know: name => class (App\Core\Notify\Sms\SmsGateway). After a change of the company the old line
     * stays for 30 days, so that its last messages can still be asked for.
     */
    'services' => [],

    'practice' => [
        /* Above this many SMS in one second the practice service says "later"; 0 = no limit. */
        'per_second' => (int) env('SMS_PRACTICE_PER_SECOND', 0),
    ],

];
