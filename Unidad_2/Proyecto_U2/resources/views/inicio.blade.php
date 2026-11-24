@extends('layout')
@section('content')
<section class="welcome">
    <div>
        <p class="eyebrow">UNA SALA. DIEZ COLORES.</p>
        <h1>Elige tu color.<br><span>Comparte la emoción.</span></h1>
        <p class="intro">Bienvenido a la ruleta de casino. Reúne a tu grupo, reserva un color y descubre dónde cae la suerte.</p>
        <div class="swatches" aria-label="Diez colores con la misma probabilidad">@foreach(config('ruleta.colores') as $color)<span style="--color: {{ $color['hex'] }}" title="{{ $color['nombre'] }}"></span>@endforeach</div>
        <div class="rules">
            <div><span class="step">01</span><p><strong>Ingresa a una sala</strong><br>Elige tu nombre y tu saldo de juego.</p></div>
            <div><span class="step">02</span><p><strong>Reserva un color</strong><br>Una apuesta por jugador y un jugador por color en cada ronda. Mínimo $5.</p></div>
            <div><span class="step">03</span><p><strong>Espera el resultado</strong><br>Los diez colores tienen 10 % de probabilidad. Si aciertas, recibes {{ config('ruleta.multiplicador') }} veces tu apuesta en total.</p></div>
        </div>
        <p class="muted small">Sin cobro adicional por giro. Puedes perder la cantidad apostada. No hay depósitos ni retiros reales.</p>
    </div>
    <section class="card entry-card" aria-labelledby="ingreso-titulo">
        <span class="eyebrow">QUE EMPIECE EL JUEGO</span>
        <h2 id="ingreso-titulo">Tu lugar en la mesa</h2>
        @if($salaActual)
            <a class="resume" href="{{ route('sala', $salaActual->codigo) }}">Volver a mi sala {{ $salaActual->codigo }} →</a>
            <p class="small muted">Crear o unirte a otra sala reemplaza tu acceso actual en este navegador.</p>
        @endif
        @if($errors->any())<div class="notice error" role="alert">{{ $errors->first() }}</div>@endif
        <div class="tabs" role="group" aria-label="Forma de ingresar"><button type="button" id="tab-crear" class="active" aria-pressed="true">Crear sala</button><button type="button" id="tab-unirse" aria-pressed="false">Unirme a una sala</button></div>
        <form id="ingreso" method="post" action="{{ route('salas.crear') }}">
            @csrf
            <label for="nombre">Tu nombre</label>
            <input id="nombre" name="nombre" minlength="2" maxlength="30" placeholder="¿Cómo te llamas?" value="{{ old('nombre') }}" required autocomplete="nickname">
            <label for="monto">Saldo inicial simulado (USD)</label>
            <input id="monto" name="monto" type="number" min="5" max="1000000" step="0.01" value="{{ old('monto', '100') }}" required>
            <div id="crear-opciones" class="two-fields">
                <div><label for="capacidad">Jugadores esperados</label><select id="capacidad" name="capacidad">@for($i = 2; $i <= 10; $i++)<option value="{{ $i }}" @selected(old('capacidad', 4) == $i)>{{ $i }} jugadores</option>@endfor</select></div>
                <div><label for="duracion">Tiempo de apuestas</label><select id="duracion" name="duracion_segundos">@foreach([15,30,45,60] as $segundos)<option value="{{ $segundos }}" @selected(old('duracion_segundos', 30) == $segundos)>{{ $segundos }} segundos</option>@endforeach</select></div>
            </div>
            <div id="unirse-opciones" hidden><label for="codigo">Código de sala</label><input id="codigo" name="codigo" minlength="6" maxlength="6" placeholder="Ej. AB12CD" value="{{ old('codigo') }}" autocomplete="off"></div>
            <button class="button primary full" id="ingresar" type="submit">Crear mi sala <span>→</span></button>
            <p id="ingreso-ayuda" class="small muted">Serás el administrador. Comparte el código y comienza cuando todos estén listos.</p>
        </form>
    </section>
</section>
@endsection
@section('scripts')
<script>
    const form = document.getElementById('ingreso');
    function modo(unirse) {
        form.action = unirse ? @json(route('salas.unirse')) : @json(route('salas.crear'));
        document.getElementById('crear-opciones').hidden = unirse;
        document.getElementById('unirse-opciones').hidden = !unirse;
        document.getElementById('codigo').required = unirse;
        document.getElementById('tab-crear').classList.toggle('active', !unirse);
        document.getElementById('tab-unirse').classList.toggle('active', unirse);
        document.getElementById('tab-crear').setAttribute('aria-pressed', String(!unirse));
        document.getElementById('tab-unirse').setAttribute('aria-pressed', String(unirse));
        document.getElementById('ingresar').textContent = unirse ? 'Entrar a la sala →' : 'Crear mi sala →';
        document.getElementById('ingreso-ayuda').textContent = unirse ? 'Pide el código al administrador. Conserva este navegador para volver a tu partida.' : 'Serás el administrador. Comparte el código y comienza cuando todos estén listos.';
    }
    document.getElementById('tab-crear').onclick = () => modo(false);
    document.getElementById('tab-unirse').onclick = () => modo(true);
    @if(old('codigo'))modo(true);@endif
</script>
@endsection
