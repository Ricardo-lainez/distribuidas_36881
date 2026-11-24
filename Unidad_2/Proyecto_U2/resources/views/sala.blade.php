@extends('layout')
@section('title', 'Sala '.$sala->codigo.' · Ruleta Club')
@section('content')
<div class="room-header"><div><p class="eyebrow">TU MESA ESTÁ LISTA</p><h1>Sala <span>{{ $sala->codigo }}</span></h1></div><div class="room-meta"><button id="copiar" class="button subtle" type="button">Copiar código</button><span id="conexion" class="connection" role="status">Conectando…</span></div></div>
<div id="aviso" class="notice" role="status" hidden></div>
<div class="game-grid">
    <section class="card wheel-panel">
        <div class="panel-top"><span id="fase" class="eyebrow">SALA DE ESPERA</span><span id="numero-ronda" class="muted small">Esperando jugadores</span></div>
        <div class="wheel-wrap"><div class="wheel-pointer" aria-hidden="true"></div><div id="ruleta" class="wheel" role="img" aria-label="Ruleta de diez colores con igual probabilidad"><div class="wheel-hub">R<span>CLUB</span></div></div></div>
        <div class="clock"><strong id="temporizador">—</strong><span id="tiempo-texto">El administrador iniciará la ronda</span></div>
        <div id="resultado" class="result" aria-live="polite">Todos deben estar conectados y listos para comenzar.</div>
        <div class="history-block"><span class="eyebrow">ÚLTIMOS RESULTADOS</span><div id="historial" class="history"><span class="muted small">La primera ronda está por llegar.</span></div></div>
    </section>
    <div class="side-stack">
        <section class="card balance-card"><div><span class="eyebrow" id="mi-nombre">TU SALDO</span><strong id="saldo">—</strong></div><span class="balance-icon" aria-hidden="true">$</span></section>
        <section class="card bet-card">
            <div class="panel-top"><h2>Tu apuesta</h2><span class="chip">MÍN. $5</span></div>
            <p class="muted small">Elige un color libre. Cada color acepta un solo jugador por ronda.</p>
            <div id="colores" class="color-grid" role="group" aria-label="Colores disponibles"></div>
            <form id="apuesta-form"><label for="apuesta-monto">Cantidad a apostar (USD)</label><div class="amount-row"><input id="apuesta-monto" type="number" min="5" step="0.01" value="5" required><button id="maximo" class="button subtle" type="button">Mi saldo</button></div><button id="apostar" class="button primary full" type="submit" disabled>Esperando inicio de ronda</button></form>
            <p class="small muted">Si aciertas, recibes {{ config('ruleta.multiplicador') }}× en total, incluida tu apuesta. Todos los colores: 10 %.</p>
            <div id="mi-apuesta" class="bet-summary" hidden></div>
        </section>
        <section class="card players-card"><div class="panel-top"><h2>En la mesa</h2><span id="cantidad-jugadores" class="chip">0 / {{ $sala->capacidad }}</span></div><ul id="jugadores" class="players"></ul><button id="listo" class="button secondary full" type="button" disabled>Estoy listo</button><div id="admin-panel" hidden><button id="iniciar" class="button primary full" type="button" disabled>Iniciar ronda</button><p id="admin-ayuda" class="muted small">Espera a que todos estén conectados y listos.</p></div></section>
    </div>
</div>
@endsection
@section('scripts')
@php
    $clientConfig = [
        'codigo' => $sala->codigo,
        'base' => route('sala', $sala->codigo),
        'colores' => config('ruleta.colores'),
        'wsPort' => config('ruleta.ws_port'),
        'key' => config('broadcasting.connections.reverb.key'),
    ];
@endphp
<script>window.ruletaConfig = @json($clientConfig);</script>
<script src="{{ asset('js/sala.js') }}" defer></script>
@endsection
