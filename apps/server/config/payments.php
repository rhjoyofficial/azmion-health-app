<?php

declare(strict_types=1);

/*
 * Which payment company takes new payments (plan-WP-13 decision 2). Only names of environment variables stand here, never a value.
 *
 * gateway: off | practice | sslcommerz. `practice` is a bank page of our own that works only with APP_ENV local or testing AND sample
 * mode on (Payments\Gateway\GatewayBinding), so it is a safe default: on a real website it means "no new payment starts". An unknown
 * word means the same. The switch of the office is the setting `payments.enabled`.
 */
return [
    'gateway' => env('PAYMENTS_GATEWAY', 'practice'),

    'sslcommerz' => [
        'store_id' => env('SSLCOMMERZ_STORE_ID'),
        'store_password' => env('SSLCOMMERZ_STORE_PASSWORD'),
    ],
];
