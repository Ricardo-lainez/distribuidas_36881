@extends('layout')
@section('title', 'Sala '.$sala->codigo.' · Ruleta Familiar')
@section('content')
<div class="room-header"><div><p class="eyebrow" id="tipo-nombre">TU MESA ESTÁ LISTA</p><h1>Sala <span>{{ $sala->codigo }}</span></h1></div><div class="room-meta"><button id="copiar" class="button subtle" type="button">Copiar invitación</button><span id="conexion" class="connection" role="status">Conectando…</span></div></div>
<div id="aviso" class="notice" role="status" hidden></div>
<div class="room-toolbar"><a class="button subtle" href="{{ route('inicio') }}">Salas públicas y recientes</a><button class="button subtle" id="salir" type="button">Salir de la sala</button><button class="button subtle danger" id="eliminar" type="button" hidden>Eliminar sala</button></div>
<section id="espera" class="card waiting-card" hidden><span class="eyebrow">SALA PRIVADA</span><h2 id="espera-titulo">Esperando aprobación</h2><p id="espera-texto" class="muted" role="status"></p><button id="espera-cancelar" class="button subtle" type="button">Cancelar solicitud</button><button id="espera-repetir" class="button primary" type="button" hidden>Pedir de nuevo</button></section>
<section id="fuera-sala" class="notice" hidden><p id="motivo-salida"></p><button id="volver" class="button primary" type="button">Volver a entrar</button><p class="small">Tu saldo y las apuestas ya confirmadas se conservan. Reingreso sujeto a plazas disponibles.</p></section>
<section id="solicitudes-panel" class="card requests" aria-live="polite" hidden><h2>Quieren entrar</h2><ul id="solicitudes-lista" class="recharge-list"></ul></section>
<div class="game-grid" id="mesa">
    <section class="card wheel-panel">
        <div class="panel-top"><span id="fase" class="eyebrow">SALA DE ESPERA</span><span id="numero-ronda" class="muted small">Esperando jugadores</span></div>
        <div class="wheel-wrap"><div class="wheel-pointer" aria-hidden="true"></div><div id="ruleta" class="wheel" role="img" aria-label="Ruleta de colores con igual probabilidad"><div class="wheel-hub">R<span>FAMILIA</span></div></div></div>
        <div class="clock"><strong id="temporizador">—</strong><span id="tiempo-texto">El administrador iniciará la ronda</span></div>
        <div id="resultado" class="result" aria-live="polite">Todos deben estar conectados y listos para comenzar.</div>
        <div class="history-block"><span class="eyebrow">ÚLTIMOS RESULTADOS</span><div id="historial" class="history"><span class="muted small">La primera ronda está por llegar.</span></div></div>
    </section>
    <div class="side-stack">
        <section id="saldo-card" class="card balance-card"><div><span class="eyebrow" id="mi-nombre">TU SALDO</span><strong id="saldo">—</strong></div><span class="balance-icon" aria-hidden="true">$</span></section>
        <section class="card bet-card">
            <div class="panel-top"><h2 id="apuesta-titulo">Tu apuesta</h2><span id="minimo-chip" class="chip">MÍN. $5</span></div>
            <p id="apuesta-ayuda" class="muted small">Puedes reservar varios colores. Cada color tiene su propio monto y un único dueño.</p>
            <div id="colores" class="color-grid" role="group" aria-label="Colores disponibles"></div>
            <form id="apuesta-form"><div id="monto-campo"><label for="apuesta-monto">Cantidad a apostar (USD)</label><div class="amount-row"><input id="apuesta-monto" type="number" min="5" step="0.01" value="5" required><button id="maximo" class="button subtle" type="button">Apostar todo</button></div></div><button id="apostar" class="button primary full" type="submit" disabled>Esperando inicio de ronda</button></form>
            <p id="regla-texto" class="small muted"></p>
            <div id="mi-apuesta" class="bet-summary" hidden></div>
            <div id="reservas" class="reservations"></div>
        </section>
        <section id="tabla-panel" class="card" hidden><h2 id="tabla-titulo">Premios de la ruleta</h2><ul id="tabla" class="prize-list"></ul>
            <div id="editar-panel" hidden><label for="editar-textos" id="editar-label">Editar (uno por línea)</label><textarea id="editar-textos" rows="6"></textarea><button id="guardar-textos" class="button secondary full" type="button">Guardar cambios</button><p class="small muted">Solo el administrador, entre rondas.</p></div></section>
        <section id="penitencias-panel" class="card" hidden><div class="panel-top"><h2>Penitencias</h2><span id="pases" class="chip">0 PASES</span></div><ul id="castigos" class="players"></ul>
            <form id="venganza-form" hidden><p class="small"><strong>Tienes un pase de venganza.</strong> Cóbrale una penitencia a alguien o salva a quien tenga una pendiente.</p><label for="venganza-accion">Acción</label><select id="venganza-accion"><option value="cobrar">Cobrar una penitencia</option><option value="salvar">Salvar a alguien</option></select><label for="venganza-jugador">Jugador</label><select id="venganza-jugador"></select><div id="venganza-penitencia-campo"><label for="venganza-penitencia">Penitencia</label><select id="venganza-penitencia"></select></div><button class="button primary full" id="usar-pase" type="submit">Usar pase de venganza</button></form></section>
        <section id="recarga-panel" class="card"><h2>Recargar saldo simulado</h2><p id="saldo-ayuda" class="small muted">Si te quedas sin saldo, recarga o sal de la sala para que los demás continúen.</p><form id="recarga-form"><label for="recarga-monto">Monto de recarga (USD)</label><input id="recarga-monto" type="number" min="5" max="1000000" step="0.01" value="100" required><button class="button secondary full" id="recargar" type="submit">Pedir recarga</button></form><p id="recarga-estado" class="small" hidden></p></section>
        <section class="card players-card"><div class="panel-top"><h2>En la mesa</h2><span id="cantidad-jugadores" class="chip">0 / {{ $sala->capacidad }}</span></div><ul id="jugadores" class="players"></ul><button id="listo" class="button secondary full" type="button" disabled>Estoy listo</button><div id="admin-panel" hidden><button id="iniciar" class="button primary full" type="button" disabled>Iniciar ronda</button><p id="admin-ayuda" class="muted small">Espera a que todos estén conectados y listos.</p><div id="recargas-admin" hidden><h3 class="small">Recargas por aprobar</h3><ul id="recargas-lista" class="recharge-list"></ul></div></div></section>
    </div>
</div>
@endsection
@section('scripts')
@php
    $clientConfig = [
        'codigo' => $sala->codigo,
        'base' => route('sala', $sala->codigo),
        // Respaldo para mostrar resultados viejos si el creador cambió los colores.
        'paleta' => [...config('ruleta.colores'), config('ruleta.plateado'), config('ruleta.dorado')],
        'wsPort' => config('ruleta.ws_port'),
        'key' => config('broadcasting.connections.reverb.key'),
    ];
@endphp
<script>window.ruletaConfig = @json($clientConfig);</script>
<script src="{{ asset('js/sala.js') }}" defer></script>
@endsection
