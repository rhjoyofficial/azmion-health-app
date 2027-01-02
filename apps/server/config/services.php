<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // Calls (LiveKit). Local: the `livekit` Docker service.
    'livekit' => [
        // Where our own server asks it, and where a browser reaches it: two addresses of one server.
        'url' => env('LIVEKIT_URL'),
        'public_url' => env('LIVEKIT_PUBLIC_URL', 'ws://127.0.0.1:57880'),
        // Its numbers, inside our network only: when it was started (plan-WP-16 decision 10).
        'metrics_url' => env('LIVEKIT_METRICS_URL', 'http://livekit:6789/metrics'),
        // Its name in `call_sessions.node` and `call_look_state`, for the day there are two of them.
        'node' => env('LIVEKIT_NODE', 'main'),
        'key' => env('LIVEKIT_API_KEY', ''),
        'secret' => env('LIVEKIT_API_SECRET', ''),
        // false: a practice machine without a recorder. PracticeLock lets that count nowhere else.
        'recorder' => (bool) env('LIVEKIT_RECORDER', true),
    ],

    // The live connection as a browser reaches it (Reverb): the call page may ask it and the call server, and nobody else.
    'live' => [
        'public_url' => (env('VITE_REVERB_SCHEME', 'https') === 'https' ? 'wss' : 'ws').'://'.env('VITE_REVERB_HOST', 'localhost').':'.env('VITE_REVERB_PORT', 443),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
