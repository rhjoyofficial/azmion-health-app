@php($ui = \App\Core\Ui\SharedUiProps::forView(request()))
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
        @vite(['resources/css/app.css', 'resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
        <x-inertia::head>
            <title>{{ $ui['title'] }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
    </body>
</html>
