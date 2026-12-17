<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    {{-- Marca de un solo uso para la política de contenido. --}}
    <meta property="csp-nonce" nonce="{{ Vite::cspNonce() }}">
    <title inertia>{{ config('app.name') }}</title>
    {{-- El favicon sale de Configuración; `AppServiceProvider` lo resuelve y
         cae en el de la plantilla cuando no se ha subido ninguno. --}}
    <link rel="icon" type="image/png" href="{{ $panelFavicon }}">

    {{-- Evita el parpadeo de tema claro antes de que React monte. --}}
    <script nonce="{{ Vite::cspNonce() }}">
        (function () {
            try {
                var stored = localStorage.getItem('color-theme');
                var prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
                if (stored === 'dark' || (stored === null && prefersDark)) {
                    document.documentElement.classList.add('dark');
                }
            } catch (e) {}
        })();
    </script>

    @routes(nonce: Vite::cspNonce())
    @viteReactRefresh
    @vite(['resources/scss/app.scss', 'resources/js/app.tsx'])
    @inertiaHead
</head>

<body class="bg-neutral-100 font-sans dark:bg-neutral-800 dark:text-white">
    @inertia
</body>

</html>
