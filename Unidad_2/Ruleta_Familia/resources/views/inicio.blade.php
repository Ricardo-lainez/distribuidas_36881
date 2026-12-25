@extends('layout')
@section('content')
<section class="welcome">
    <div>
        <p class="eyebrow">RULETA FAMILIAR · TRES FORMAS DE JUGAR</p>
        <h1>Elige tu color.<br><span>Juega en familia.</span></h1>
        <p class="intro">Casino con saldo simulado, ruleta de premios o ruleta de penitencias. Quien crea la sala elige el tipo, los premios o las penitencias.</p>
        <div class="swatches" aria-label="Colores de la ruleta">@foreach([...config('ruleta.colores'), config('ruleta.plateado'), config('ruleta.dorado')] as $color)<span style="--color: {{ $color['hex'] }}" title="{{ $color['nombre'] }}"></span>@endforeach</div>
        <div class="rules">
            <div><span class="step">01</span><p><strong>Ruleta casino</strong><br>Diez colores más Plateado (descuenta y paga el doble) y Dorado (el triple). Apuesta saldo simulado a varios colores.</p></div>
            <div><span class="step">02</span><p><strong>Ruleta de premios</strong><br>De 4 a 10 colores, cada uno con un premio que escribe el creador. Un color por persona: solo hay un ganador.</p></div>
            <div><span class="step">03</span><p><strong>Ruleta de penitencias</strong><br>Hasta 12 colores con penitencias familiares editables; hasta 3 personas por color. Dorado da un pase de venganza: cobrar una penitencia a alguien o salvar a alguien.</p></div>
        </div>
        <p class="muted small">Todo el dinero es simulado. No hay depósitos ni retiros reales.</p>
    </div>
    <section class="card entry-card" aria-labelledby="ingreso-titulo">
        <span class="eyebrow">QUE EMPIECE EL JUEGO</span>
        <h2 id="ingreso-titulo">Tu lugar en la mesa</h2>
        <div id="mensaje" class="notice" role="alert" hidden></div>
        @if(session('aviso'))<div class="notice" role="status">{{ session('aviso') }}</div>@endif

        {{-- Sin token: iniciar sesión o crear cuenta (POST /api/login o /api/registro). --}}
        <div id="acceso">
            <div class="tabs" role="group" aria-label="Acceso"><button type="button" id="tab-login" class="active" aria-pressed="true">Iniciar sesión</button><button type="button" id="tab-registro" aria-pressed="false">Crear cuenta</button></div>
            <form id="acceso-form">
                <div id="campo-nombre" hidden><label for="nombre">Nombre de jugador</label><input id="nombre" minlength="2" maxlength="30" placeholder="¿Cómo te verán en la mesa?" autocomplete="nickname"></div>
                <label for="email">Correo</label>
                <input id="email" type="email" maxlength="120" placeholder="tu@correo.com" required autocomplete="email">
                <label for="password">Contraseña</label>
                <input id="password" type="password" minlength="8" maxlength="72" required autocomplete="current-password">
                <button class="button primary full" id="acceder" type="submit">Entrar <span>→</span></button>
                <p id="acceso-ayuda" class="small muted">El servidor te entrega un token firmado (JWT) que se guarda en este navegador.</p>
            </form>
        </div>

        {{-- Con token: crear o unirse (POST /api/salas y /api/salas/unirse con Authorization: Bearer). --}}
        <div id="juego" hidden>
            <p class="small muted">Jugarás como <strong id="jugador-nombre"></strong>.</p>
            <a class="resume" href="#salas-publicas">Explorar salas públicas ↓</a>
            <div class="tabs" role="group" aria-label="Forma de ingresar"><button type="button" id="tab-crear" class="active" aria-pressed="true">Crear sala</button><button type="button" id="tab-unirse" aria-pressed="false">Unirme a una sala</button></div>
            <form id="ingreso">
                <div id="tipo-campo"><label>Tipo de ruleta</label><div class="type-grid" role="group" aria-label="Tipo de ruleta">
                    <button type="button" class="type-option selected" data-tipo="casino" aria-pressed="true"><strong>Casino</strong><span class="small muted">Saldo simulado</span></button>
                    <button type="button" class="type-option" data-tipo="premios" aria-pressed="false"><strong>Premios</strong><span class="small muted">4 a 10 colores</span></button>
                    <button type="button" class="type-option" data-tipo="penitencias" aria-pressed="false"><strong>Penitencias</strong><span class="small muted">4 a 12 colores</span></button>
                </div></div>
                <div id="saldo-modo-campo"><label for="saldo-modo">Saldo de los jugadores</label>
                <select id="saldo-modo"><option value="libre">Cada quien pone su saldo</option><option value="igual">Todos empiezan con el mismo saldo</option></select></div>
                <div id="monto-campo"><label id="monto-etiqueta" for="monto">Saldo inicial simulado (USD)</label>
                <input id="monto" type="number" min="5" max="1000000" step="0.01" value="100" required>
                <p id="monto-ayuda" class="small muted" hidden>Solo se usa si la sala es casino y cada quien pone su saldo.</p></div>
                <div id="textos-campo" hidden>
                    <label for="cantidad-colores" id="cantidad-label">Cantidad de colores</label>
                    <select id="cantidad-colores"></select>
                    <p id="textos-ayuda" class="small muted"></p>
                    <div id="textos-lista" class="text-list"></div>
                </div>
                <div id="crear-opciones" class="two-fields">
                    <div><label for="capacidad">Máximo de jugadores</label><select id="capacidad">@for($i = 2; $i <= config('ruleta.capacidad_maxima'); $i++)<option value="{{ $i }}" @selected($i === 4)>{{ $i }} jugadores</option>@endfor</select></div>
                    <div><label for="duracion">Tiempo de apuestas</label><select id="duracion">@foreach([15,30,45,60] as $segundos)<option value="{{ $segundos }}" @selected($segundos === 30)>{{ $segundos }} segundos</option>@endforeach</select></div>
                </div>
                <div id="visibilidad"><label for="publica">Visibilidad de la sala</label><select id="publica"><option value="0">Privada · con código y tu aprobación</option><option value="1">Pública · visible para todos</option></select><p class="small muted">En la privada apruebas a cada persona antes de que entre. Se puede empezar desde dos jugadores. La sala se elimina sola tras {{ config('ruleta.desuso_horas') }} horas sin nadie conectado.</p></div>
                <div id="unirse-opciones" hidden><label for="codigo">Código de sala</label><input id="codigo" minlength="6" maxlength="6" placeholder="Ej. AB12CD" autocomplete="off"></div>
                <button class="button primary full" id="ingresar" type="submit">Crear mi sala <span>→</span></button>
                <p id="ingreso-ayuda" class="small muted">Serás el administrador. Comparte el código y comienza cuando todos estén listos.</p>
            </form>
        </div>
    </section>
</section>
<section id="salas-publicas" class="card lobby-section"><div class="panel-top"><h2>Salas públicas</h2><a class="button subtle" href="{{ route('inicio') }}#salas-publicas">Actualizar</a></div><p class="small muted">Salas entre rondas con lugares disponibles. El botón Unirme completa el código; tú eliges tu saldo.</p><div class="room-cards">
@forelse($publicas as $item)<article class="room-tile"><strong>{{ $item->codigo }}</strong><span>{{ $item->ruleta()->nombre() }} · {{ $item->presentes }} / {{ $item->capacidad }} jugadores · {{ $item->duracion_segundos }} s</span><a class="button primary" href="{{ route('inicio', ['codigo' => $item->codigo]) }}#ingreso-titulo">Unirme</a></article>@empty<p class="muted">No hay salas públicas disponibles. Puedes crear una.</p>@endforelse
</div></section>
<section id="recientes-seccion" class="card lobby-section" hidden><h2>Mis salas recientes</h2><p class="small muted">Salas donde tu cuenta tiene un jugador. Volver a una sala no reinicia tu saldo.</p><div id="recientes" class="room-cards"></div></section>
@endsection
@section('scripts')
@php
    $familia = [
        'colores' => [...config('ruleta.colores'), config('ruleta.plateado')],
        'dorado' => config('ruleta.dorado'),
        'premios' => config('ruleta.premios_sugeridos'),
        'penitencias' => config('ruleta.penitencias_sugeridas'),
    ];
@endphp
<script>window.familiaConfig = @json($familia);</script>
<script src="{{ asset('js/inicio.js') }}" defer></script>
@endsection
