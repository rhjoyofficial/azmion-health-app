<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Server Side Rendering
    |--------------------------------------------------------------------------
    |
    | These options configures if and how Inertia uses Server Side Rendering
    | to pre-render each initial request made to your application's pages
    | so that server rendered HTML is delivered for the user's browser.
    |
    | See: https://inertiajs.com/server-side-rendering
    |
    */

    'ssr' => [
        // Off unless asked for (plan-WP-10 decision 3): no render server runs, and with this on Inertia calls the Vite
        // dev server for every page while public/hot exists.
        'enabled' => (bool) env('INERTIA_SSR_ENABLED', false),
        'url' => 'http://127.0.0.1:13714',
        // 'bundle' => base_path('bootstrap/ssr/ssr.mjs'),

    ],

    /*
    |--------------------------------------------------------------------------
    | Browser history
    |--------------------------------------------------------------------------
    |
    | Inertia keeps the props of every page in the history of the browser. They
    | are stored encrypted, and a sign-out or the sign-in page throws the key
    | away, so the Back button on a shared PC shows nothing (WP-08, RW8E2 H3).
    | The browser can only do this over https or on localhost.
    |
    */

    'history' => [
        'encrypt' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | DevTools
    |--------------------------------------------------------------------------
    |
    | Off. Left alone, Inertia turns them on where APP_ENV is local: every page
    | then holds a new id, so its ETag never matches and nothing answers 304
    | (plan-WP-10 decision 7), and the props of every request are written into
    | storage/inertia-devtools. No env switch: this array replaces the one of
    | the package, the list of keys it hides included.
    |
    */

    'devtools' => [
        'enabled' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Pages
    |--------------------------------------------------------------------------
    |
    | These options configure how Inertia discovers page components on the
    | filesystem. The paths and extensions are used to locate components
    | when rendering responses and during testing assertions.
    |
    */

    'pages' => [

        'paths' => [
            resource_path('js/pages'),
        ],

        'extensions' => [
            'js',
            'jsx',
            'svelte',
            'ts',
            'tsx',
            'vue',
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Testing
    |--------------------------------------------------------------------------
    |
    | The values described here are used to locate Inertia components on the
    | filesystem. For instance, when using `assertInertia`, the assertion
    | attempts to locate the component as a file relative to the paths.
    |
    */

    'testing' => [

        'ensure_pages_exist' => true,

    ],

];
