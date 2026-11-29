<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="application-name" content="10xScale ERP">
        <meta name="apple-mobile-web-app-title" content="10xScale ERP">
        <meta name="theme-color" content="#000000">
        <link rel="icon" href="/favicon.ico" sizes="any">
        <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png">
        <link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png">
        <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">
        <link rel="manifest" href="/site.webmanifest">
        {{-- Apply the saved theme before first paint to avoid a light/dark flash. --}}
        <script>
            try { if (localStorage.getItem('erp.theme') === 'dark') document.documentElement.dataset.theme = 'dark'; } catch (e) {}
        </script>

        {{-- Self-hosted Plus Jakarta Sans + IBM Plex Sans Arabic (laravel-vite-plugin fonts): @font-face + preloads. --}}
        @fonts

        @viteReactRefresh
        @vite('resources/js/app.tsx')
        @inertiaHead
    </head>
    <body>
        @inertia
    </body>
</html>
