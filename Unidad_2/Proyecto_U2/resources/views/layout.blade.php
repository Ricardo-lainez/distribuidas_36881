<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#101b19">
    <title>@yield('title', 'Ruleta · Sala de casino')</title>
    <link rel="stylesheet" href="{{ asset('css/ruleta.css') }}">
    @yield('head')
</head>
<body>
    <header class="site-header"><a class="brand" href="{{ route('inicio') }}"><span class="brand-icon" aria-hidden="true">◈</span> RULETA <span class="brand-sub">CLUB</span></a><div class="header-right"><div id="sesion-usuario" class="session" aria-live="polite"></div><span class="simulation">SOLO SALDO SIMULADO</span></div></header>
    <main class="container">@yield('content')</main>
    <footer class="site-footer">Aplicaciones distribuidas <span>PHP · Laravel · Tiempo real</span></footer>
    @yield('scripts')
</body>
</html>
