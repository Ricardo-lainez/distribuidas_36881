import Echo from 'laravel-echo';
import Pusher from 'pusher-js';
import {api, irAlLogin, pintarCabecera, renovarSiHaceFalta, SesionVencida, token} from './auth.js';

window.Pusher = Pusher;
const config = window.ruletaConfig;
// Sin JWT no hay identidad: se vuelve al login y luego a esta sala.
if (!token()) irAlLogin('Inicia sesión para entrar a la sala.');
pintarCabecera();
const el = (id) => document.getElementById(id);
const dinero = (c) => new Intl.NumberFormat('es-EC', {style: 'currency', currency: 'USD'}).format(c / 100);
let estado, seleccionado = null, consultando = false, repetir = false, ocupado = false;
let desfase = 0, giro = 0, rondaMostrada = null, animando = false, animationTimer;
const vistos = new Set();
let autoClave = null, autoHasta = 0, autoCancelado = false;
const wheel = el('ruleta');
// Los colores dependen del tipo de ruleta y de lo que configuró el creador.
const colores = () => estado?.sala.colores || [];
const colorDe = (id) => colores().find((c) => c.id === id) || {...(config.paleta.find((c) => c.id === id) || {nombre: id, hex: '#64748b'}), id, factor: 1};
const conDinero = () => estado?.sala.usa_dinero;
const sector = () => 360 / Math.max(colores().length, 1);
let ruedaPintada = '';
function pintarRueda() {
    const clave = colores().map((c) => c.id).join(',');
    if (clave === ruedaPintada) return;
    ruedaPintada = clave;
    const paso = sector();
    wheel.style.background = `conic-gradient(${colores().map((c, i) => `${c.hex} ${i * paso}deg ${(i + 1) * paso}deg`).join(',')})`;
    wheel.setAttribute('aria-label', `Ruleta de ${colores().length} colores con igual probabilidad`);
}
const nombres = (lista) => lista.length > 1 ? `${lista.slice(0, -1).join(', ')} y ${lista.at(-1)}` : lista[0];

function aviso(mensaje, error = false) {
    el('aviso').textContent = mensaje;
    el('aviso').classList.toggle('error', error);
    el('aviso').hidden = false;
}

// Todas las acciones van a /api/salas/{codigo}/... con Authorization: Bearer <token>.
async function peticion(ruta, datos) {
    try {
        return await api(`salas/${config.codigo}/${ruta}`, datos);
    } catch (error) {
        if (error instanceof SesionVencida) irAlLogin(error.message);
        throw error;
    }
}

let saliendo = false;
function salirAlInicio(parametros) {
    if (saliendo) return;
    saliendo = true;
    window.location.assign(`/?${new URLSearchParams(parametros)}`);
}

function pintarEspera() {
    const {solicitud, hay_administrador: hay} = estado;
    el('espera').hidden = !solicitud;
    el('mesa').hidden = Boolean(solicitud);
    el('salir').hidden = Boolean(solicitud);
    if (!solicitud) return;
    const denegada = solicitud === 'denegada';
    el('fuera-sala').hidden = true;
    el('espera-titulo').textContent = denegada ? 'No te dejaron entrar' : 'Esperando aprobación';
    el('espera-texto').textContent = denegada ? 'El dueño rechazó tu solicitud. Si fue un error, puedes volver a pedir la entrada.'
        : hay ? 'El dueño de la sala ya recibió tu solicitud. Entrarás automáticamente cuando te acepte.'
            : 'Ahora no hay nadie en la sala. Tu solicitud quedó guardada para cuando vuelva el dueño.';
    el('espera-cancelar').hidden = denegada;
    el('espera-repetir').hidden = !denegada;
}

async function actualizar() {
    if (saliendo) return;
    if (consultando) { repetir = true; return; }
    consultando = true;
    try {
        const inicio = Date.now();
        estado = await peticion('estado');
        desfase = Date.parse(estado.servidor_ahora) - (inicio + Date.now()) / 2;
        // Solicitud sin aprobar: solo se muestra la espera, sin datos de la mesa.
        pintarEspera();
        if (!estado.solicitud) pintar(); else estado = null;
    } catch (error) {
        if (error.status === 404) { salirAlInicio({aviso: error.message}); return; }
        // Quien abre la invitación sin ser jugador va al formulario con el código ya puesto.
        if (error.status === 403) { salirAlInicio({codigo: config.codigo}); return; }
        aviso(error.name === 'TimeoutError' || error.name === 'TypeError' ? 'No podemos conectar con el servidor. Intentando recuperar la conexión…' : error.message, true);
    } finally {
        consultando = false;
        if (repetir) { repetir = false; actualizar(); }
    }
}

const miApuesta = () => estado?.ronda?.apuestas.find((a) => a.jugador_id === estado.yo.id);
const restante = () => estado?.ronda ? Math.max(0, Math.ceil((Date.parse(estado.ronda.cierra_en) - Date.now() - desfase) / 1000)) : 0;

function textoResultado(ronda) {
    const color = colorDe(ronda.color_ganador);
    const acertaron = ronda.apuestas.filter((a) => a.color === ronda.color_ganador).map((a) => a.nombre);
    const tipo = estado.sala.tipo;
    let texto;
    if (tipo === 'casino') {
        const ganadores = ronda.apuestas.filter((a) => a.color === ronda.color_ganador);
        texto = `Salió ${color.nombre}${color.factor > 1 ? ` (×${color.factor})` : ''}. ${ganadores.length
            ? ganadores.map((a) => `${a.nombre} gana ${dinero(a.premio_centavos)}`).join(' y ') + ' y recupera lo apostado.'
            : 'Nadie apostó por ese color. No hay ganador en esta ronda.'}`;
    } else if (tipo === 'premios') {
        texto = `Salió ${color.nombre}: «${ronda.resultado_texto}». ${acertaron.length ? `¡${acertaron[0]} gana el premio!` : 'Nadie eligió ese color; el premio queda para la próxima.'}`;
    } else if (ronda.color_ganador === 'dorado') {
        texto = `¡Salió Dorado! ${acertaron.length ? `${nombres(acertaron)} ${acertaron.length > 1 ? 'ganan' : 'gana'} un pase de venganza.` : 'Nadie lo eligió: no hay pase esta vez.'}`;
    } else {
        texto = `Salió ${color.nombre}: «${ronda.resultado_texto}». ${acertaron.length ? `Le toca a ${nombres(acertaron)}.` : 'Nadie eligió ese color. ¡Se salvaron todos!'}`;
    }
    el('resultado').textContent = texto;
    el('resultado').style.border = `1px solid ${color.hex}`;
    el('fase').textContent = 'RONDA FINALIZADA';
}

function mostrarResultado(ronda, conAnimacion) {
    const indice = colores().findIndex((c) => c.id === ronda.color_ganador);
    const destino = (360 - (indice * sector() + sector() / 2)) % 360;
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
    pintarRueda(); pintarTipo(); pintarSolicitudes();
    el('eliminar').hidden = !yo.propietario;
    el('eliminar').disabled = ocupado || ronda?.estado === 'apostando';
    el('fuera-sala').hidden = yo.activo;
    el('motivo-salida').textContent = `${yo.expulsado ? 'El administrador te retiró de la sala.' : 'Ya no ocupas una plaza.'} ${yo.expulsado ? 'No puedes volver a entrar a esta sala.' : sinSaldo() ? 'Recarga al menos $5 para poder volver.' : 'Puedes volver a entrar si hay una plaza libre.'}`;
    el('volver').hidden = yo.expulsado;
    el('volver').disabled = ocupado || sinSaldo();
    el('salir').disabled = !yo.activo || ocupado;
    el('recargar').disabled = ocupado;
    el('saldo-ayuda').textContent = yo.administrador ? 'Como administrador, tu recarga se aplica al instante. Solo es dinero simulado.'
        : yo.saldo_centavos < 500 ? 'Saldo insuficiente. Pide una recarga; el administrador debe aprobarla.' : 'Pide una recarga de dinero simulado; el administrador la aprueba o la deniega.';
    el('recargar').textContent = yo.administrador ? 'Recargar' : 'Pedir recarga';
    pintarRecargas();
    if (ronda?.id !== rondaMostrada) {
        seleccionado = null; animando = false; clearTimeout(animationTimer);
        el('resultado').style.border = '';
    }
    rondaMostrada = ronda?.id;
    el('mi-nombre').textContent = `${yo.nombre} · TU SALDO`;
    pintarTabla(); pintarPenitencias();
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
        if (j.pases_venganza) status.textContent += ` · ${j.pases_venganza} pase${j.pases_venganza > 1 ? 's' : ''}`;
        const acciones = document.createElement('span'); acciones.className = 'player-actions'; acciones.append(status);
        if (yo.administrador && yo.activo && j.id !== yo.id) {
            const quitar = document.createElement('button'); quitar.type = 'button'; quitar.className = 'button subtle'; quitar.textContent = 'Quitar'; quitar.disabled = ocupado;
            quitar.onclick = () => { if (confirm(`¿Retirar a ${j.nombre}? Sus apuestas confirmadas se conservan.`)) accion(`jugadores/${j.id}/quitar`, {}); };
            acciones.append(quitar);
        }
        item.append(info, acciones); return item;
    }));
    if (seleccionado && !libre(seleccionado)) seleccionado = null;
    pintarColores();
    el('numero-ronda').textContent = ronda ? `Ronda ${ronda.numero}` : 'Esperando jugadores';
    if (!ronda) {
        el('fase').textContent = 'SALA DE ESPERA';
        el('resultado').textContent = 'Comparte el código. Desde dos jugadores, el administrador puede iniciar cuando los presentes estén listos.';
    } else if (ronda.estado === 'apostando') {
        el('fase').textContent = 'APUESTAS ABIERTAS';
        el('resultado').textContent = sala.tipo === 'casino' ? `Elige hasta ${sala.colores_por_jugador} colores antes del cierre (hasta ${sala.max_por_color} personas por color). Puedes cancelar cada apuesta con Rollback mientras quede tiempo.`
            : `Elige tu color antes del cierre${sala.max_por_color > 1 ? ` (hasta ${sala.max_por_color} personas por color)` : ''}. Puedes cambiarlo con Rollback mientras quede tiempo.`;
        vistos.add(`activa-${ronda.id}`);
    } else if (!vistos.has(`resultado-${ronda.id}`)) {
        vistos.add(`resultado-${ronda.id}`); mostrarResultado(ronda, vistos.has(`activa-${ronda.id}`));
    } else if (!animando) textoResultado(ronda);
    const propias = ronda?.apuestas.filter(a => a.jugador_id === yo.id) || [];
    el('mi-apuesta').hidden = !propias.length;
    el('mi-apuesta').textContent = conDinero() ? `Tus colores: ${propias.length} de ${sala.colores_por_jugador} · Apostado: ${dinero(propias.reduce((s,a)=>s+a.monto_centavos,0))}`
        : `Tu color: ${propias.map((a) => colorDe(a.color).nombre).join(', ')}${propias[0] && colorDe(propias[0].color).texto ? ` · «${colorDe(propias[0].color).texto}»` : ''}`;
    el('reservas').replaceChildren(...(ronda?.apuestas || []).map(a => {
        const fila = document.createElement('div'); fila.className = 'reservation';
        const texto = document.createElement('span');
        texto.textContent = conDinero() ? `${colorDe(a.color).nombre}: ${a.nombre} · ${dinero(a.monto_centavos)}${a.premio_centavos ? ' · Ganó '+dinero(a.premio_centavos) : ''}` : `${colorDe(a.color).nombre}: ${a.nombre}`;
        fila.append(texto);
        if (a.jugador_id === yo.id && yo.activo && ronda.estado === 'apostando' && restante() > 0) {
            const cancelar = document.createElement('button'); cancelar.type='button'; cancelar.className='button subtle'; cancelar.textContent='Rollback'; cancelar.dataset.rollback='true'; cancelar.disabled=ocupado;
            cancelar.onclick=()=>accion(`apuestas/${a.id}/cancelar`,{}); fila.append(cancelar);
        }
        return fila;
    }));
    el('historial').replaceChildren(...estado.historial.map((item) => {
        const color = colorDe(item.color_ganador);
        const span = document.createElement('span'); span.className = 'history-item'; span.title = `Ronda ${item.numero}: ${color.nombre}${item.resultado_texto ? ' · ' + item.resultado_texto : ''}`;
        const dot = document.createElement('span'); dot.className = 'history-dot'; dot.style.setProperty('--color', color.hex);
        span.append(dot, document.createTextNode(`#${item.numero}`)); return span;
    }));
    if (!estado.historial.length) el('historial').textContent = 'Aún no hay resultados.';
    pintarAcciones(); reloj();
}

// Fila "texto + dos botones" para aprobar o denegar (recargas y solicitudes de entrada).
function filaDecision(texto, ruta, si, no) {
    const item = document.createElement('li');
    const etiqueta = document.createElement('span'); etiqueta.textContent = texto;
    const botones = document.createElement('span'); botones.className = 'player-actions';
    for (const [nombre, clase, aprobar] of [[si, 'primary', true], [no, 'subtle', false]]) {
        const boton = document.createElement('button'); boton.type = 'button'; boton.className = `button ${clase}`; boton.textContent = nombre; boton.disabled = ocupado;
        boton.onclick = () => accion(ruta, {aprobar});
        botones.append(boton);
    }
    item.append(etiqueta, botones); return item;
}

// Salas privadas: el dueño o el administrador decide quién entra.
function pintarSolicitudes() {
    const lista = estado.solicitudes || [];
    el('solicitudes-panel').hidden = !lista.length;
    el('solicitudes-lista').replaceChildren(...lista.map((s) => filaDecision(
        `${s.nombre}${conDinero() ? ` · empieza con ${dinero(s.centavos)}` : ''}`, `solicitudes/${s.id}/responder`, 'Aceptar', 'Rechazar')));
}

// Casino: el administrador aprueba o deniega las recargas; cada jugador ve el estado de la suya.
function pintarRecargas() {
    const {yo, recargas = [], mi_recarga: mia} = estado;
    const textos = {pendiente: 'espera la aprobación del administrador', denegada: 'fue denegada por el administrador', aprobada: 'fue aprobada'};
    el('recarga-estado').hidden = !mia || yo.administrador;
    if (mia) {
        el('recarga-estado').textContent = `Tu recarga de ${dinero(mia.centavos)} ${textos[mia.estado]}.`;
        el('recarga-estado').classList.toggle('error', mia.estado === 'denegada');
    }
    el('recargas-admin').hidden = !yo.administrador || !recargas.length;
    el('recargas-lista').replaceChildren(...recargas.map((r) => filaDecision(`${r.nombre} pide ${dinero(r.centavos)}`, `recargas/${r.id}/responder`, 'Aprobar', 'Denegar')));
}

function pintarColores() {
    el('colores').replaceChildren(...colores().map((color) => {
        const reservas = estado.ronda?.apuestas.filter((a) => a.color === color.id) || [];
        const lleno = reservas.length >= estado.sala.max_por_color;
        const boton = document.createElement('button'); boton.type = 'button';
        boton.className = `color-option ${seleccionado === color.id ? 'selected' : ''} ${lleno ? 'occupied' : ''}`;
        boton.style.setProperty('--color', color.hex);
        boton.disabled = ocupado || estado.ronda?.estado !== 'apostando' || restante() <= 0 || !libre(color.id) || !estado.yo.activo;
        const quienes = reservas.map((a) => a.nombre).join(', ');
        boton.title = `${color.nombre}${color.texto ? ` (${color.texto})` : ''}: ${reservas.length ? `${lleno ? 'completo' : 'elegido'} por ${quienes}` : 'libre'}`;
        boton.setAttribute('aria-pressed', String(seleccionado === color.id)); boton.setAttribute('aria-label', boton.title);
        const dot = document.createElement('span'); dot.className = 'dot';
        const texto = document.createElement('span'); texto.textContent = `${color.nombre}${lleno ? ' ✓' : ''}`;
        boton.append(dot, texto);
        const marcas = [...(color.factor > 1 ? [`×${color.factor}`] : []), ...(estado.sala.max_por_color > 1 ? [`${reservas.length}/${estado.sala.max_por_color}`] : [])];
        if (marcas.length) {
            const extra = document.createElement('small');
            extra.textContent = marcas.join(' · ');
            boton.append(extra);
        }
        boton.onclick = () => { seleccionado = color.id; pintarColores(); pintarAcciones(); };
        return boton;
    }));
}

function pintarAcciones() {
    if (!estado) return;
    el('recargar').disabled = ocupado;
    el('volver').disabled = ocupado || sinSaldo();
    const activa = estado.ronda?.estado === 'apostando';
    el('listo').disabled = ocupado || activa || animando || !estado.yo.activo || sinSaldo();
    el('listo').textContent = estado.yo.listo ? 'Listo ✓ · Cancelar' : 'Estoy listo';
    el('admin-panel').hidden = !estado.yo.administrador || !estado.yo.activo;
    const todos = estado.jugadores.length >= 2 && estado.jugadores.every((j) => j.listo && j.conectado && j.puede_apostar);
    el('iniciar').disabled = ocupado || activa || animando || !todos;
    el('iniciar').textContent = estado.ronda ? 'Iniciar siguiente ronda' : 'Iniciar primera ronda';
    el('admin-ayuda').textContent = activa ? 'La ronda se cierra automáticamente al vencer el tiempo.' : todos ? 'Todos están listos. Puedes iniciar.' : 'Mínimo dos jugadores; todos los presentes deben estar conectados, con saldo y listos.';
    const permite = activa && restante() > 0 && estado.yo.activo && !sinSaldo();
    // Sin dinero el monto no se envía; deshabilitado no bloquea la validación del formulario.
    el('apuesta-monto').disabled = !permite || ocupado || !conDinero();
    el('apuesta-monto').max = (estado.yo.saldo_centavos / 100).toFixed(2);
    el('maximo').disabled = !permite || ocupado;
    el('apostar').disabled = !permite || !seleccionado || ocupado;
    const elegido = seleccionado ? colorDe(seleccionado) : null;
    const cargo = elegido && conDinero() ? Math.round(Number(el('apuesta-monto').value || 0) * 100) * elegido.factor : 0;
    el('apostar').textContent = ocupado ? 'Procesando…' : !activa ? 'Esperando inicio de ronda' : restante() <= 0 ? 'Apuestas cerradas' : !elegido ? 'Selecciona un color'
        : !conDinero() ? `Elegir ${elegido.nombre}` : `Apostar ${dinero(cargo)} al ${elegido.nombre}`;
    pintarVenganza();
}

function reloj() {
    if (!estado) return;
    autoListo();
    const ronda = estado.ronda;
    if (!ronda || ronda.estado !== 'apostando') {
        el('temporizador').textContent = ronda ? '✓' : '—';
        el('tiempo-texto').textContent = ronda ? 'Marca «Estoy listo» para la próxima ronda' : 'El temporizador empieza cuando el administrador inicia'; return;
    }
    const segundos = restante();
    el('temporizador').textContent = `${String(Math.floor(segundos / 60)).padStart(2, '0')}:${String(segundos % 60).padStart(2, '0')}`;
    el('tiempo-texto').textContent = segundos > 0 ? 'Tiempo disponible para apostar' : 'Apuestas cerradas. Esperando el resultado del servidor…';
    if (!segundos) {
        pintarAcciones(); el('colores').querySelectorAll('button').forEach((b) => { b.disabled = true; }); document.querySelectorAll('[data-rollback]').forEach(b => { b.disabled = true; });
    }
}

function autoListo() {
    if (!estado || estado.ronda?.estado === 'apostando' || animando || !estado.yo.activo || sinSaldo()) return;
    const clave = `${estado.yo.id}-${estado.ronda?.id || 0}`;
    if (clave !== autoClave) { autoClave=clave; autoCancelado=sessionStorage.getItem('ruleta-auto-'+clave)==='cancelado'; autoHasta=Date.now()+7000; }
    if (estado.yo.listo || autoCancelado || ocupado) return;
    const segundos = Math.max(0, Math.ceil((autoHasta-Date.now())/1000));
    el('listo').textContent=`Auto listo en ${segundos} s · Cancelar`;
    if (!segundos) { autoCancelado=true; accion('listo',{listo:true}); }
}

const sinSaldo = () => conDinero() && estado.yo.saldo_centavos < 500;
// Un color está libre si no llegó a su cupo y el jugador aún puede elegir más colores.
function libre(id) {
    const apuestas = estado.ronda?.apuestas || [];
    const propias = apuestas.filter((a) => a.jugador_id === estado.yo.id);
    if (propias.some((a) => a.color === id)) return false;
    if (estado.sala.colores_por_jugador !== null && propias.length >= estado.sala.colores_por_jugador) return false;
    return apuestas.filter((a) => a.color === id).length < estado.sala.max_por_color;
}

// Textos y paneles que cambian según el tipo de ruleta.
function pintarTipo() {
    const {sala} = estado;
    el('tipo-nombre').textContent = sala.tipo_nombre.toUpperCase();
    el('saldo-card').hidden = !sala.usa_dinero;
    el('recarga-panel').hidden = !sala.usa_dinero;
    el('monto-campo').hidden = !sala.usa_dinero;
    el('minimo-chip').hidden = !sala.usa_dinero;
    el('apuesta-monto').required = sala.usa_dinero;
    el('apuesta-titulo').textContent = sala.usa_dinero ? 'Tu apuesta' : 'Tu color';
    el('apuesta-ayuda').textContent = {
        casino: `Puedes elegir hasta ${sala.colores_por_jugador} colores, cada uno con su monto; hasta ${sala.max_por_color} personas por color. Plateado descuenta el doble y Dorado el triple de tu apuesta.`,
        premios: 'Elige un solo color. Cada color tiene un único dueño, así que solo puede haber un ganador por ronda.',
        penitencias: `Elige un solo color. Hasta ${sala.max_por_color} personas pueden compartir un color. Dorado da un pase de venganza.`,
    }[sala.tipo];
    const probabilidad = `${Math.round(1000 / sala.colores.length) / 10} %`;
    el('regla-texto').textContent = sala.tipo === 'casino'
        ? `Si aciertas, recuperas lo apostado y ganas el mismo valor: $10 a un color normal gana $10, al Plateado gana $20 y al Dorado gana $30. Cada color: ${probabilidad}.`
            + (sala.saldo_igual ? ` Todos empezaron con ${dinero(sala.saldo_inicial_centavos)}.` : '')
        : `Cada color tiene la misma probabilidad: ${probabilidad}.`;
}

function pintarTabla() {
    const {sala, ronda, yo} = estado;
    el('tabla-panel').hidden = sala.tipo === 'casino';
    if (sala.tipo === 'casino') return;
    el('tabla-titulo').textContent = sala.tipo === 'premios' ? 'Premios de la ruleta' : 'Penitencias de la ruleta';
    const ganador = ronda?.estado === 'resuelta' && !animando ? ronda.color_ganador : null;
    el('tabla').replaceChildren(...sala.colores.map((color) => {
        const item = document.createElement('li'); item.classList.toggle('won', color.id === ganador);
        const dot = document.createElement('span'); dot.className = 'dot'; dot.style.setProperty('--color', color.hex);
        const texto = document.createElement('span'); texto.textContent = `${color.nombre}: ${color.texto}`;
        item.append(dot, texto); return item;
    }));
    const puedeEditar = yo.administrador && yo.activo && ronda?.estado !== 'apostando';
    el('editar-panel').hidden = !puedeEditar;
    el('editar-label').textContent = sala.tipo === 'premios' ? 'Editar premios (uno por línea, de 4 a 10)' : 'Editar penitencias (una por línea, de 3 a 11; el dorado se agrega solo)';
    const actuales = sala.colores.filter((c) => c.id !== 'dorado' || sala.tipo === 'premios').map((c) => c.texto).join('\n');
    if (!editando) el('editar-textos').value = actuales;
}

function pintarPenitencias() {
    const {sala, yo} = estado;
    el('penitencias-panel').hidden = sala.tipo !== 'penitencias';
    if (sala.tipo !== 'penitencias') return;
    el('pases').textContent = `${yo.pases_venganza} PASE${yo.pases_venganza === 1 ? '' : 'S'}`;
    const lista = estado.castigos.map((c) => {
        const item = document.createElement('li');
        const texto = document.createElement('span'); texto.className = `castigo-${c.estado}`;
        const origen = c.origen === 'venganza' ? `venganza de ${c.aplicado_por}` : `ronda ${c.ronda}`;
        texto.textContent = `${c.nombre}: ${c.texto} (${origen})`;
        const acciones = document.createElement('span'); acciones.className = 'player-actions';
        const etiqueta = document.createElement('span'); etiqueta.className = 'player-state';
        etiqueta.textContent = c.estado === 'salvado' ? `Salvado${c.aplicado_por ? ' por ' + c.aplicado_por : ''}` : c.estado === 'cumplido' ? 'Cumplida ✓' : 'Pendiente';
        acciones.append(etiqueta);
        if (c.estado === 'pendiente' && yo.activo && (yo.administrador || c.jugador_id === yo.id)) {
            const cumplir = document.createElement('button'); cumplir.type = 'button'; cumplir.className = 'button subtle'; cumplir.textContent = 'Cumplida'; cumplir.disabled = ocupado;
            cumplir.onclick = () => accion(`castigos/${c.id}/cumplido`, {}); acciones.append(cumplir);
        }
        item.append(texto, acciones); return item;
    });
    if (!lista.length) { const vacio = document.createElement('li'); vacio.className = 'muted small'; vacio.textContent = 'Aún no hay penitencias. ¡Que gire la ruleta!'; lista.push(vacio); }
    el('castigos').replaceChildren(...lista);
}

let venganzaClave = '', editando = false;
function pintarVenganza(forzar = false) {
    if (!estado || estado.sala.tipo !== 'penitencias') return;
    const {yo, jugadores} = estado;
    const visible = yo.activo && yo.pases_venganza > 0 && estado.ronda?.estado !== 'apostando';
    el('venganza-form').hidden = !visible;
    if (!visible) return;
    const cobrar = el('venganza-accion').value === 'cobrar';
    el('venganza-penitencia-campo').hidden = !cobrar;
    const pendientes = new Set(estado.castigos.filter((c) => c.estado === 'pendiente').map((c) => c.jugador_id));
    const objetivos = jugadores.filter((j) => cobrar ? j.id !== yo.id : pendientes.has(j.id));
    const clave = `${cobrar}-${objetivos.map((j) => j.id).join(',')}-${estado.sala.colores.length}`;
    if (clave !== venganzaClave || forzar) {
        venganzaClave = clave;
        const previo = el('venganza-jugador').value;
        el('venganza-jugador').replaceChildren(...objetivos.map((j) => new Option(j.nombre, j.id)));
        if (objetivos.some((j) => String(j.id) === previo)) el('venganza-jugador').value = previo;
        const textos = estado.sala.colores.filter((c) => c.id !== 'dorado').map((c) => c.texto);
        el('venganza-penitencia').replaceChildren(new Option('Al azar', ''), ...textos.map((t, i) => new Option(t, i)));
    }
    el('usar-pase').disabled = ocupado || !objetivos.length;
    el('usar-pase').textContent = !objetivos.length ? (cobrar ? 'No hay a quién cobrar' : 'Nadie tiene penitencias pendientes') : cobrar ? 'Cobrar penitencia' : 'Salvar';
}

async function accion(ruta, datos, alConfirmar = null) {
    if (ocupado) return;
    ocupado = true; pintarAcciones(); pintarColores();
    try { const respuesta = await peticion(ruta, datos); aviso(respuesta.mensaje); alConfirmar?.(); }
    catch (error) { aviso(error.name === 'TimeoutError' || error.name === 'TypeError' ? 'Conexión interrumpida. Actualizaremos el estado para comprobar si se guardó tu operación.' : error.message, true); }
    finally { ocupado = false; await actualizar(); pintarAcciones(); pintarColores(); }
}
el('listo').onclick = () => {
    if (!estado.yo.listo && !autoCancelado) { autoCancelado=true; sessionStorage.setItem('ruleta-auto-'+autoClave,'cancelado'); pintarAcciones(); return; }
    autoCancelado=true; sessionStorage.setItem('ruleta-auto-'+autoClave,'cancelado'); accion('listo', {listo: !estado.yo.listo});
};
el('volver').onclick = () => { autoClave=null; accion('volver', {}); };
el('salir').onclick = () => { if (confirm('¿Salir de la sala? Tus apuestas confirmadas siguen participando.')) accion('salir', {}); };
el('recarga-form').onsubmit = event => { event.preventDefault(); accion('recargar', {monto:el('recarga-monto').value}); };
el('iniciar').onclick = () => accion('iniciar', {});
el('maximo').onclick = () => { el('apuesta-monto').value = (estado.yo.saldo_centavos / 100).toFixed(2); };
el('apuesta-form').onsubmit = (event) => {
    event.preventDefault();
    if (!seleccionado || !estado?.ronda) return;
    const monto = el('apuesta-monto').value;
    // Apostar todo el saldo se confirma: evita perderlo por tocar "Apostar todo" sin querer.
    if (conDinero() && Math.round(Number(monto) * 100) * colorDe(seleccionado).factor >= estado.yo.saldo_centavos
        && !confirm(`Vas a apostar todo tu saldo (${dinero(estado.yo.saldo_centavos)}). ¿Continuar?`)) return;
    accion('apuestas', {ronda_id: estado.ronda.id, color: seleccionado, ...(conDinero() ? {monto} : {})}, () => { el('apuesta-monto').value = '5'; });
};
el('apuesta-monto').oninput = () => pintarAcciones();
el('venganza-accion').onchange = () => pintarVenganza(true);
el('venganza-form').onsubmit = (event) => {
    event.preventDefault();
    const datos = {accion: el('venganza-accion').value, jugador_id: Number(el('venganza-jugador').value)};
    if (datos.accion === 'cobrar' && el('venganza-penitencia').value !== '') datos.penitencia = Number(el('venganza-penitencia').value);
    accion('venganza', datos);
};
el('guardar-textos').onclick = () => {
    const textos = el('editar-textos').value.split('\n').map((t) => t.trim()).filter(Boolean);
    editando = false; accion('configurar', {textos});
};
el('editar-textos').oninput = () => { editando = true; };
el('eliminar').onclick = async () => {
    if (!confirm('¿Eliminar esta sala para todos? Se borran los jugadores, saldos y resultados. No se puede deshacer.')) return;
    try { await peticion('eliminar', {}); salirAlInicio({aviso: `Eliminaste la sala ${config.codigo}.`}); }
    catch (error) { aviso(error.message, true); actualizar(); }
};
el('espera-cancelar').onclick = async () => {
    try { await peticion('solicitud/cancelar', {}); salirAlInicio({aviso: 'Cancelaste tu solicitud.'}); }
    catch (error) { aviso(error.message, true); actualizar(); }
};
el('espera-repetir').onclick = () => salirAlInicio({codigo: config.codigo});
el('copiar').onclick = async () => {
    const enlace = `${window.location.origin}/salas/${config.codigo}`;
    try { await navigator.clipboard.writeText(enlace); aviso(`Invitación copiada: ${enlace}`); }
    catch { aviso(`Comparte este enlace: ${enlace} (código ${config.codigo})`); }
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
setInterval(actualizar, 5000); setInterval(reloj, 200);
// El JWT vence (JWT_TTL); se renueva antes de que eso interrumpa la partida.
renovarSiHaceFalta(); setInterval(renovarSiHaceFalta, 5 * 60 * 1000);
document.addEventListener('visibilitychange', () => { if (!document.hidden) actualizar(); });
