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
            <div><span class="step">02</span><p><strong>Reserva tus colores</strong><br>Puedes apostar a varios colores libres, cada uno con su monto. Mínimo $5 por color. Rollback disponible antes del cierre.</p></div>
            <div><span class="step">03</span><p><strong>Espera el resultado</strong><br>Los diez colores tienen 10 % de probabilidad. Si aciertas, recibes {{ config('ruleta.multiplicador') }} veces tu apuesta en total.</p></div>
        </div>
        <p class="muted small">Sin cobro adicional por giro. Puedes perder la cantidad apostada. No hay depósitos ni retiros reales.</p>
    </div>
    <section class="card entry-card" aria-labelledby="ingreso-titulo">
        <span class="eyebrow">QUE EMPIECE EL JUEGO</span>
        <h2 id="ingreso-titulo">Tu lugar en la mesa</h2>
        @if($salaActual)
            <a class="resume" href="{{ route('sala', $salaActual->codigo) }}">Volver a mi sala {{ $salaActual->codigo }} →</a>
            <p class="small muted">Puedes volver a las salas visitadas desde Mis salas recientes, conservando esta sesión.</p>
        @endif
        @if($errors->any())<div class="notice error" role="alert">{{ $errors->first() }}</div>@endif
        @if(session('aviso'))<div class="notice" role="status">{{ session('aviso') }}</div>@endif
        <a class="resume" href="#salas-publicas">Explorar salas públicas ↓</a>
        <div class="tabs" role="group" aria-label="Forma de ingresar"><button type="button" id="tab-crear" class="active" aria-pressed="true">Crear sala</button><button type="button" id="tab-unirse" aria-pressed="false">Unirme a una sala</button></div>
        <form id="ingreso" method="post" action="{{ route('salas.crear') }}">
            @csrf
            <label for="nombre">Tu nombre</label>
            <input id="nombre" name="nombre" minlength="2" maxlength="30" placeholder="¿Cómo te llamas?" value="{{ old('nombre') }}" required autocomplete="nickname">
            <label for="monto">Saldo inicial simulado (USD)</label>
            <input id="monto" name="monto" type="number" min="5" max="1000000" step="0.01" value="{{ old('monto', '100') }}" required>
            <div id="crear-opciones" class="two-fields">
                <div><label for="capacidad">Máximo de jugadores</label><select id="capacidad" name="capacidad">@for($i = 2; $i <= 10; $i++)<option value="{{ $i }}" @selected(old('capacidad', 4) == $i)>{{ $i }} jugadores</option>@endfor</select></div>
                <div><label for="duracion">Tiempo de apuestas</label><select id="duracion" name="duracion_segundos">@foreach([15,30,45,60] as $segundos)<option value="{{ $segundos }}" @selected(old('duracion_segundos', 30) == $segundos)>{{ $segundos }} segundos</option>@endforeach</select></div>
            </div>
            <div id="visibilidad"><label for="publica">Visibilidad de la sala</label><select id="publica" name="publica"><option value="0" @selected(!old('publica'))>Privada · solo con código</option><option value="1" @selected(old('publica'))>Pública · visible para todos</option></select><p class="small muted">Se puede empezar desde dos jugadores; la capacidad es el máximo.</p></div>
            <div id="unirse-opciones" hidden><label for="codigo">Código de sala</label><input id="codigo" name="codigo" minlength="6" maxlength="6" placeholder="Ej. AB12CD" value="{{ old('codigo') }}" autocomplete="off"></div>
            <button class="button primary full" id="ingresar" type="submit">Crear mi sala <span>→</span></button>
            <p id="ingreso-ayuda" class="small muted">Serás el administrador. Comparte el código y comienza cuando todos estén listos.</p>
        </form>
    </section>
</section>
<section id="salas-publicas" class="card lobby-section"><div class="panel-top"><h2>Salas públicas</h2><a class="button subtle" href="{{ route('inicio') }}#salas-publicas">Actualizar</a></div><p class="small muted">Salas entre rondas con lugares disponibles. El botón Unirme completa el código; tú eliges tu nombre y saldo.</p><div class="room-cards">
@forelse($publicas as $item)<article class="room-tile"><strong>{{ $item->codigo }}</strong><span>{{ $item->presentes }} / {{ $item->capacidad }} jugadores · {{ $item->duracion_segundos }} s</span><a class="button primary" href="{{ route('inicio', ['codigo' => $item->codigo]) }}#ingreso-titulo">Unirme</a></article>@empty<p class="muted">No hay salas públicas disponibles. Puedes crear una.</p>@endforelse
</div></section>
<section class="card lobby-section"><h2>Mis salas recientes</h2><p class="small muted">Se conservan en esta sesión del navegador. Volver a una sala no reinicia tu saldo.</p><div class="room-cards">@forelse($recientes as $item)<article class="room-tile"><strong>{{ $item->codigo }}</strong><span>{{ $item->publica ? 'Pública' : 'Privada' }} · máximo {{ $item->capacidad }}</span><a class="button secondary" href="{{ route('sala', $item->codigo) }}">Abrir sala</a></article>@empty<p class="muted">Las salas que visites aparecerán aquí.</p>@endforelse</div></section>
@endsection
@section('scripts')
<script>
    const form = document.getElementById('ingreso');
    function modo(unirse) {
        form.action = unirse ? @json(route('salas.unirse')) : @json(route('salas.crear'));
        document.getElementById('crear-opciones').hidden = unirse;
        document.getElementById('visibilidad').hidden = unirse;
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
    const codigoInvitado = @json(request('codigo'));
    if (typeof codigoInvitado === 'string') { modo(true); document.getElementById('codigo').value = codigoInvitado; }
    form.addEventListener('submit', async function enviar(event) {
        event.preventDefault();
        const boton = document.getElementById('ingresar'); boton.disabled = true;
        try {
            const r = await fetch('/sesion/csrf', {headers: {Accept: 'application/json'}, cache: 'no-store'});
            if (!r.ok) throw new Error('No se pudo actualizar la sesión.');
            form.querySelector('[name="_token"]').value = (await r.json()).token;
            HTMLFormElement.prototype.submit.call(form);
        } catch { boton.disabled = false; alert('No se pudo conectar. Conservamos tus datos, inténtalo otra vez.'); }
    });
</script>
@endsection
