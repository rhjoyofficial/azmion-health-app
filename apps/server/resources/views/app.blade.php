@php($ui = \App\Core\Ui\SharedUiProps::forView(request()))
@php($isWebsite = str_starts_with($page['component'], 'website/'))
<!DOCTYPE html>
<html lang="{{ $ui['locale'] }}" @class(['dark' => $ui['theme'] === 'dark', 'large-text' => $ui['large_text']]){{ $ui['low_data'] ? ' data-low-data' : '' }}>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        {{-- "System" theme follows the device; the value is allow-listed (light, dark, system) on the server. --}}
        <script>
            (function() {
                const appearance = @json($ui['theme']);

                if (appearance === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches) {
                    document.documentElement.classList.add('dark');
                }
            })();
        </script>

        {{-- First-paint background: Figma surface/page, Light bg/50 and Night night/900 (tokens.css). --}}
        <style>
            html {
                background-color: #F7F9FA;
            }

            html.dark {
                background-color: #0B1220;
            }
        </style>

        {{-- Brand colours from settings (CR-12): fixed names, server-checked #RRGGBB values, Light only.
             The CSP nonce of the infra WP goes on this element and on Inertia's script. --}}
        <style id="brand-theme">
{{ $ui['brand_style'] }}
        </style>

        <link rel="icon" href="/favicon.ico" sizes="any">
        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png">

        @viteReactRefresh
        {{-- The website has a stylesheet of its own; it names the whole one for a visit into another area (js/lib/area-styles.ts). --}}
        @if ($isWebsite)
            <meta name="app-styles" content="{{ Vite::asset('resources/css/app.css') }}">
        @endif
        @vite([$isWebsite ? 'resources/css/site.css' : 'resources/css/app.css', 'resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
        @isset($page['props']['seo'])
            {{-- The words and fonts of a website page come with its scripts, not after them (NFR-03). --}}
            @foreach (\App\Core\Ui\EarlyFiles::words($ui['locale']) as $words)
                <link rel="modulepreload" as="script" href="{{ $words }}"@if (Vite::cspNonce()) nonce="{{ Vite::cspNonce() }}"@endif>
            @endforeach
            @foreach (\App\Core\Ui\EarlyFiles::fonts($ui['locale'], $ui['low_data']) as $font)
                <link rel="preload" as="font" type="font/woff2" crossorigin fetchpriority="low" href="{{ $font }}"@if (Vite::cspNonce()) nonce="{{ Vite::cspNonce() }}"@endif>
            @endforeach
        @elseif (($otherAreas = \App\Core\Ui\EarlyFiles::otherAreas($page['component'])) !== '')
            {{-- What app.tsx asks for as soon as it runs on such a page: with its scripts, not after them. --}}
            <link rel="modulepreload" as="script" href="{{ $otherAreas }}"@if (Vite::cspNonce()) nonce="{{ Vite::cspNonce() }}"@endif>
            @if (($listOfArea = \App\Core\Ui\EarlyFiles::listOfArea($page['component'])) !== '')
                <link rel="modulepreload" as="script" href="{{ $listOfArea }}"@if (Vite::cspNonce()) nonce="{{ Vite::cspNonce() }}"@endif>
            @endif
        @endisset
        <x-inertia::head>
            @isset($page['props']['seo'])
                @include('site.head', ['seo' => $page['props']['seo'], 'brand' => $ui['title']])
            @else
                <title>{{ $ui['title'] }}</title>
            @endisset
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
        @isset($page['props']['seo'])
            {{-- A website page for a reader without JavaScript (plan-WP-10 decision 11). 999 is the national emergency number. --}}
            <noscript>
                <p>{{ $ui['title'] }}</p>
                <p><a href="tel:999">{{ __('nav.footer.emergency') }}</a></p>
                <p><a href="{{ $page['props']['site']['signInHref'] }}">{{ __('nav.website.sign_in') }}</a></p>
            </noscript>
        @endisset
        {{-- For a page whose script files never came: it would stay white. css/app.css shows this after eight seconds, only while
             the app is empty; without the stylesheet it simply stands here. The empty address is this very page, loaded again.
             Behind the noscript block, which speaks first where there is one. --}}
        <div id="not-loaded" role="alert" data-nosnippet class="mx-auto max-w-md p-4">
            <p>{{ __('common.state.error.message') }}</p>
            <p><a href="" class="inline-flex min-h-touch items-center text-text-link underline">{{ __('feedback.error_page.reload') }}</a></p>
            <p><a href="tel:999" class="inline-flex min-h-touch items-center text-text-link underline">{{ __('nav.footer.emergency') }}</a></p>
        </div>
    </body>
</html>
