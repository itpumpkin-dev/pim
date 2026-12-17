<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        <title inertia>{{ config('app.name', 'Laravel') }}</title>

        <link rel="icon" href="/favicon.png" type="image/png">

        {{-- the stylesheet goes over a plain connection, the font files over a CORS one: warm up both --}}
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link rel="preconnect" href="https://fonts.bunny.net" crossorigin>
        {{-- only the weights the UI uses (400/500/600/700); UI5's own "72" font is self-hosted (resources/css/ui5-fonts.css) --}}
        <link href="https://fonts.bunny.net/css?family=roboto:400,500,700|sarabun:400,500,600,700&amp;display=swap" rel="stylesheet" />

        {{-- UI5's starting language. Without it UI5 boots in English and
             ThemedPage's setLanguage() turns into a live language change while
             the page mounts; a Dialog/Popover connected during that change is
             rendered before UI5 adds its `popover` attribute, so every closed
             dialog showed up stacked at the top-left on load. --}}
        <script data-ui5-config type="application/json">{"language": @json(app()->getLocale())}</script>

        {{-- the one font every screen needs first (UI5's "72" Regular, self-hosted): fetched alongside the
             scripts instead of after UI5 has rendered — only this one, the other faces load on use --}}
        @php
            // a hint only: if the build has no such file (a UI5 upgrade moved it), skip it rather than fail the page
            try {
                $fontPreload = Vite::asset('node_modules/@sap-theming/theming-base-content/content/Base/baseLib/baseTheme/fonts/72-Regular.woff2');
            } catch (\Throwable) {
                $fontPreload = null;
            }
        @endphp
        @if ($fontPreload)
            <link rel="preload" href="{{ $fontPreload }}" as="font" type="font/woff2" crossorigin>
        @endif

        @routes
        @viteReactRefresh
        @vite(['resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>
