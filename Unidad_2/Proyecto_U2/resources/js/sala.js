import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

window.Pusher = Pusher;
const config = window.ruletaConfig;
const el = (id) => document.getElementById(id);
const dinero = (c) => new Intl.NumberFormat('es-EC', {style: 'currency', currency: 'USD'}).format(c / 100);
let estado, seleccionado = null, consultando = false, repetir = false, ocupado = false;
let desfase = 0, giro = 0, rondaMostrada = null, animando = false, animationTimer;
const vistos = new Set();
const wheel = el('ruleta');
wheel.style.background = `conic-gradient(${config.colores.map((c, i) => `${c.hex} ${i * 36}deg ${(i + 1) * 36}deg`).join(',')})`;

function aviso(mensaje, error = false) {
    el('aviso').textContent = mensaje;
    el('aviso').classList.toggle('error', error);
    el('aviso').hidden = false;
}

async function peticion(ruta, datos) {
    const response = await fetch(`${config.base}/${ruta}`, {
        method: datos === undefined ? 'GET' : 'POST',
        headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content},
        body: datos === undefined ? undefined : JSON.stringify(datos),
        signal: AbortSignal.timeout(10000),
    });
    const body = await response.json().catch(() => ({}));
    if (!response.ok) {
        if (response.status === 419) throw new Error('Tu sesión venció. Recarga la página.');
        throw new Error(Object.values(body.errors || {}).flat()[0] || body.message || 'No se pudo completar la operación.');
    }
    return body;
}

async function actualizar() {
    if (consultando) { repetir = true; return; }
    consultando = true;
    try {
        const inicio = Date.now();
        estado = await peticion('estado');
        desfase = Date.parse(estado.servidor_ahora) - (inicio + Date.now()) / 2;
        pintar();
    } catch (error) {
        aviso(error.name === 'TimeoutError' || error.name === 'TypeError' ? 'No podemos conectar con el servidor. Intentando recuperar la conexión…' : error.message, true);
    } finally {
        consultando = false;
        if (repetir) { repetir = false; actualizar(); }
    }
}

const miApuesta = () => estado?.ronda?.apuestas.find((a) => a.jugador_id === estado.yo.id);
const restante = () => estado?.ronda ? Math.max(0, Math.ceil((Date.parse(estado.ronda.cierra_en) - Date.now() - desfase) / 1000)) : 0;

function textoResultado(ronda) {
    const color = config.colores.find((c) => c.id === ronda.color_ganador);
    const ganador = ronda.apuestas.find((a) => a.color === ronda.color_ganador);
    el('resultado').textContent = `Salió ${color.nombre}. ${ganador ? `${ganador.nombre} recibe ${dinero(ganador.premio_centavos)}.` : 'Nadie apostó por ese color. No hay ganador en esta ronda.'}`;
    el('resultado').style.border = `1px solid ${color.hex}`;
    el('fase').textContent = 'RONDA FINALIZADA';
}

function mostrarResultado(ronda, conAnimacion) {
    const indice = config.colores.findIndex((c) => c.id === ronda.color_ganador);
    const destino = (360 - (indice * 36 + 18)) % 360;
    const previo = ((giro % 360) + 360) % 360;
    giro += (conAnimacion ? 1800 : 0) + (destino - previo + 360) % 360;
    if (!conAnimacion) wheel.style.transition = 'none';
    wheel.style.transform = `rotate(${giro}deg)`;
    if (!conAnimacion) {
        requestAnimationFrame(() => requestAnimationFrame(() => { wheel.style.transition = ''; }));
        textoResultado(ronda); return;
    }
    animando = true;
    el('fase').textContent = 'GIRANDO';
    el('resultado').textContent = 'La ruleta está girando…';
    clearTimeout(animationTimer);
    animationTimer = setTimeout(() => {
        animando = false;
        if (estado?.ronda?.id === ronda.id) { textoResultado(ronda); pintarAcciones(); }
    }, 3100);
}

function pintar() {
    const {yo, jugadores, ronda, sala} = estado;
    if (ronda?.id !== rondaMostrada) {
        seleccionado = null; animando = false; clearTimeout(animationTimer);
        el('resultado').style.border = '';
    }
    rondaMostrada = ronda?.id;
    el('mi-nombre').textContent = `${yo.nombre} · TU SALDO`;
    el('saldo').textContent = dinero(yo.saldo_centavos);
    el('cantidad-jugadores').textContent = `${jugadores.length} / ${sala.capacidad}`;
    el('jugadores').replaceChildren(...jugadores.map((j) => {
        const item = document.createElement('li');
        const info = document.createElement('span'); info.className = 'player-info';
        const dot = document.createElement('span'); dot.className = `player-dot ${j.conectado ? 'connected' : ''}`;
        const nombre = document.createElement('span'); nombre.textContent = `${j.nombre}${j.id === yo.id ? ' (tú)' : ''}${j.administrador ? ' · admin' : ''}`;
        info.append(dot, nombre);
        const status = document.createElement('span'); status.className = `player-state ${j.listo && j.conectado ? 'ready' : ''}`;
        status.textContent = !j.conectado ? 'Sin conexión' : !j.puede_apostar ? 'Sin saldo' : ronda?.estado === 'apostando' ? 'En juego' : j.listo ? 'Listo ✓' : 'Esperando';
        item.append(info, status); return item;
    }));
    if (seleccionado && ronda?.apuestas.some((a) => a.color === seleccionado)) seleccionado = null;
    pintarColores();
    el('numero-ronda').textContent = ronda ? `Ronda ${ronda.numero}` : 'Esperando jugadores';
    if (!ronda) {
        el('fase').textContent = 'SALA DE ESPERA';
        el('resultado').textContent = 'Comparte el código. Cuando todos estén listos, el administrador podrá iniciar.';
    } else if (ronda.estado === 'apostando') {
        el('fase').textContent = 'APUESTAS ABIERTAS';
        el('resultado').textContent = 'Selecciona tu color antes de que termine el tiempo. Tu apuesta no se puede cambiar.';
        vistos.add(`activa-${ronda.id}`);
    } else if (!vistos.has(`resultado-${ronda.id}`)) {
        vistos.add(`resultado-${ronda.id}`); mostrarResultado(ronda, vistos.has(`activa-${ronda.id}`));
    } else if (!animando) textoResultado(ronda);
    const apuesta = miApuesta(); el('mi-apuesta').hidden = !apuesta;
    if (apuesta) {
        const color = config.colores.find((c) => c.id === apuesta.color);
        el('mi-apuesta').textContent = `Tu apuesta: ${dinero(apuesta.monto_centavos)} al ${color.nombre}.${ronda.estado === 'resuelta' ? apuesta.premio_centavos ? ` Recibiste ${dinero(apuesta.premio_centavos)}.` : ' No acertaste en esta ronda.' : ' Confirmada.'}`;
    }
    el('historial').replaceChildren(...estado.historial.map((item) => {
        const color = config.colores.find((c) => c.id === item.color_ganador);
        const span = document.createElement('span'); span.className = 'history-item'; span.title = `Ronda ${item.numero}: ${color.nombre}`;
        const dot = document.createElement('span'); dot.className = 'history-dot'; dot.style.setProperty('--color', color.hex);
        span.append(dot, document.createTextNode(`#${item.numero}`)); return span;
    }));
    if (!estado.historial.length) el('historial').textContent = 'Aún no hay resultados.';
    pintarAcciones(); reloj();
}

function pintarColores() {
    el('colores').replaceChildren(...config.colores.map((color) => {
        const reserva = estado.ronda?.apuestas.find((a) => a.color === color.id);
        const boton = document.createElement('button'); boton.type = 'button';
        boton.className = `color-option ${seleccionado === color.id ? 'selected' : ''} ${reserva ? 'occupied' : ''}`;
        boton.style.setProperty('--color', color.hex);
        boton.disabled = ocupado || estado.ronda?.estado !== 'apostando' || restante() <= 0 || !!reserva || !!miApuesta();
        boton.title = reserva ? `${color.nombre}: reservado por ${reserva.nombre}` : `${color.nombre}: libre`;
        boton.setAttribute('aria-pressed', String(seleccionado === color.id)); boton.setAttribute('aria-label', boton.title);
        const dot = document.createElement('span'); dot.className = 'dot';
        const texto = document.createElement('span'); texto.textContent = `${color.nombre}${reserva ? ' ✓' : ''}`;
        boton.append(dot, texto);
        boton.onclick = () => { seleccionado = color.id; pintarColores(); pintarAcciones(); };
        return boton;
    }));
}

function pintarAcciones() {
    if (!estado) return;
    const activa = estado.ronda?.estado === 'apostando';
    el('listo').disabled = ocupado || activa || animando || estado.yo.saldo_centavos < 500;
    el('listo').textContent = estado.yo.listo ? 'Listo ✓ · Cancelar' : 'Estoy listo';
    el('admin-panel').hidden = !estado.yo.administrador;
    const todos = estado.jugadores.length === estado.sala.capacidad && estado.jugadores.every((j) => j.listo && j.conectado && j.puede_apostar);
    el('iniciar').disabled = ocupado || activa || animando || !todos;
    el('iniciar').textContent = estado.ronda ? 'Iniciar siguiente ronda' : 'Iniciar primera ronda';
    el('admin-ayuda').textContent = activa ? 'La ronda se cierra automáticamente al vencer el tiempo.' : todos ? 'Todos están listos. Puedes iniciar.' : 'Espera a que la sala esté completa y todos estén conectados, con saldo y listos.';
    const permite = activa && restante() > 0 && !miApuesta();
    el('apuesta-monto').disabled = !permite || ocupado;
    el('apuesta-monto').max = (estado.yo.saldo_centavos / 100).toFixed(2);
    el('maximo').disabled = !permite || ocupado;
    el('apostar').disabled = !permite || !seleccionado || ocupado;
    el('apostar').textContent = ocupado ? 'Procesando…' : miApuesta() && activa ? 'Apuesta confirmada ✓' : !activa ? 'Esperando inicio de ronda' : restante() <= 0 ? 'Apuestas cerradas' : seleccionado ? `Apostar al ${config.colores.find((c) => c.id === seleccionado).nombre}` : 'Selecciona un color';
}

function reloj() {
    if (!estado) return;
    const ronda = estado.ronda;
    if (!ronda || ronda.estado !== 'apostando') {
        el('temporizador').textContent = ronda ? '✓' : '—';
        el('tiempo-texto').textContent = ronda ? 'Marca «Estoy listo» para la próxima ronda' : 'El temporizador empieza cuando el administrador inicia'; return;
    }
    const segundos = restante();
    el('temporizador').textContent = `${String(Math.floor(segundos / 60)).padStart(2, '0')}:${String(segundos % 60).padStart(2, '0')}`;
    el('tiempo-texto').textContent = segundos > 0 ? 'Tiempo disponible para apostar' : 'Apuestas cerradas. Esperando el resultado del servidor…';
    if (!segundos) {
        pintarAcciones(); el('colores').querySelectorAll('button').forEach((b) => { b.disabled = true; });
    }
}

async function accion(ruta, datos) {
    if (ocupado) return;
    ocupado = true; pintarAcciones(); pintarColores();
    try { const respuesta = await peticion(ruta, datos); aviso(respuesta.mensaje); }
    catch (error) { aviso(error.name === 'TimeoutError' || error.name === 'TypeError' ? 'Conexión interrumpida. Actualizaremos el estado para comprobar si se guardó tu operación.' : error.message, true); }
    finally { ocupado = false; await actualizar(); pintarAcciones(); pintarColores(); }
}
el('listo').onclick = () => accion('listo', {listo: !estado.yo.listo});
el('iniciar').onclick = () => accion('iniciar', {});
el('maximo').onclick = () => { el('apuesta-monto').value = (estado.yo.saldo_centavos / 100).toFixed(2); };
el('apuesta-form').onsubmit = (event) => {
    event.preventDefault();
    if (seleccionado && estado?.ronda) accion('apuestas', {ronda_id: estado.ronda.id, color: seleccionado, monto: el('apuesta-monto').value});
};
el('copiar').onclick = async () => {
    try { await navigator.clipboard.writeText(config.codigo); aviso('Código copiado: ' + config.codigo); }
    catch { aviso('Comparte este código: ' + config.codigo); }
};
const echo = new Echo({broadcaster: 'reverb', key: config.key, wsHost: window.location.hostname, wsPort: config.wsPort, wssPort: config.wsPort, forceTLS: window.location.protocol === 'https:', enabledTransports: ['ws', 'wss']});
echo.channel(`sala.${config.codigo}`).listen('SalaActualizada', () => actualizar());
echo.connector.pusher.connection.bind('state_change', ({current}) => {
    const conectado = current === 'connected';
    el('conexion').textContent = conectado ? '● En tiempo real' : '○ Reconectando · actualización periódica';
    el('conexion').classList.toggle('online', conectado);
    if (conectado) actualizar();
});
actualizar();
// Presencia y recuperación de eventos perdidos al desconectarse.
setInterval(actualizar, 8000); setInterval(reloj, 200);
document.addEventListener('visibilitychange', () => { if (!document.hidden) actualizar(); });
