import {api, guardarSesion, pintarCabecera, renovarSiHaceFalta, SesionVencida, token, usuario} from './auth.js';

const el = (id) => document.getElementById(id);
const parametros = new URLSearchParams(window.location.search);
let registro = false;
let unirse = false;

function mensaje(texto, error = true) {
    el('mensaje').textContent = texto;
    el('mensaje').classList.toggle('error', error);
    el('mensaje').hidden = !texto;
}

// Solo se aceptan rutas internas para volver después del login.
function destinoSeguro() {
    const volver = parametros.get('volver');
    return volver && /^\/salas\/[A-Za-z0-9]{6}$/.test(volver) ? volver : null;
}

function modoAcceso(esRegistro) {
    registro = esRegistro;
    el('campo-nombre').hidden = !esRegistro;
    el('nombre').required = esRegistro;
    el('password').autocomplete = esRegistro ? 'new-password' : 'current-password';
    el('tab-login').classList.toggle('active', !esRegistro);
    el('tab-registro').classList.toggle('active', esRegistro);
    el('tab-login').setAttribute('aria-pressed', String(!esRegistro));
    el('tab-registro').setAttribute('aria-pressed', String(esRegistro));
    el('acceder').textContent = esRegistro ? 'Crear cuenta y entrar →' : 'Entrar →';
}

// Versión familiar: tipo de ruleta y textos por color (premios o penitencias).
const familia = window.familiaConfig;
let tipo = 'casino';
const borradores = {premios: [...familia.premios], penitencias: [...familia.penitencias]};
const rangos = {premios: [4, 10], penitencias: [4, 12]};

function elegirTipo(nuevo) {
    guardarBorrador();
    tipo = nuevo;
    document.querySelectorAll('.type-option').forEach((b) => {
        b.classList.toggle('selected', b.dataset.tipo === tipo);
        b.setAttribute('aria-pressed', String(b.dataset.tipo === tipo));
    });
    pintarFormulario();
}

function guardarBorrador() {
    if (tipo === 'casino') return;
    el('textos-lista').querySelectorAll('input').forEach((input, i) => { borradores[tipo][i] = input.value; });
}

function pintarFormulario() {
    const conTextos = !unirse && tipo !== 'casino';
    el('tipo-campo').hidden = unirse;
    el('textos-campo').hidden = !conTextos;
    el('monto-campo').hidden = !unirse && tipo !== 'casino';
    el('monto').required = !unirse && tipo === 'casino';
    el('monto-ayuda').hidden = !unirse;
    // Saldo igual: el monto del creador será el saldo inicial de todos.
    el('saldo-modo-campo').hidden = unirse || tipo !== 'casino';
    el('monto-etiqueta').textContent = !unirse && tipo === 'casino' && el('saldo-modo').value === 'igual'
        ? 'Saldo inicial para todos (USD)' : 'Tu saldo inicial simulado (USD)';
    if (!conTextos) return;
    const [min, max] = rangos[tipo];
    const previo = Number(el('cantidad-colores').value) || (tipo === 'premios' ? 6 : 8);
    el('cantidad-colores').replaceChildren(...Array.from({length: max - min + 1}, (_, i) => new Option(`${min + i} colores`, min + i)));
    el('cantidad-colores').value = String(Math.min(max, Math.max(min, previo)));
    pintarTextos();
}

function pintarTextos() {
    guardarBorrador();
    const cantidad = Number(el('cantidad-colores').value);
    const normales = tipo === 'penitencias' ? cantidad - 1 : cantidad;
    el('textos-ayuda').textContent = tipo === 'premios'
        ? 'Escribe el premio de cada color. Cada persona elige un color; solo hay un ganador por ronda.'
        : 'Te sugerimos penitencias familiares; puedes editarlas. El dorado es el pase de venganza. Hasta 3 personas por color.';
    const filas = familia.colores.slice(0, normales).map((color, i) => {
        const fila = document.createElement('div'); fila.className = 'text-row';
        const dot = document.createElement('span'); dot.className = 'dot'; dot.style.setProperty('--color', color.hex);
        const input = document.createElement('input');
        input.maxLength = tipo === 'premios' ? 60 : 80; input.required = true;
        input.value = borradores[tipo][i] || ''; input.placeholder = `${tipo === 'premios' ? 'Premio' : 'Penitencia'} del ${color.nombre.toLowerCase()}`;
        input.setAttribute('aria-label', `${tipo === 'premios' ? 'Premio' : 'Penitencia'} del color ${color.nombre}`);
        fila.append(dot, input); return fila;
    });
    if (tipo === 'penitencias') {
        const fila = document.createElement('div'); fila.className = 'text-row';
        const dot = document.createElement('span'); dot.className = 'dot'; dot.style.setProperty('--color', familia.dorado.hex);
        const texto = document.createElement('span'); texto.className = 'small'; texto.textContent = 'Dorado: pase de venganza (cobrar o salvar)';
        fila.append(dot, texto); filas.push(fila);
    }
    el('textos-lista').replaceChildren(...filas);
}

document.querySelectorAll('.type-option').forEach((b) => { b.onclick = () => elegirTipo(b.dataset.tipo); });
el('cantidad-colores').onchange = () => pintarTextos();
el('saldo-modo').onchange = () => pintarFormulario();

function modoIngreso(esUnirse) {
    unirse = esUnirse;
    el('crear-opciones').hidden = esUnirse;
    el('visibilidad').hidden = esUnirse;
    el('unirse-opciones').hidden = !esUnirse;
    el('codigo').required = esUnirse;
    el('tab-crear').classList.toggle('active', !esUnirse);
    el('tab-unirse').classList.toggle('active', esUnirse);
    el('tab-crear').setAttribute('aria-pressed', String(!esUnirse));
    el('tab-unirse').setAttribute('aria-pressed', String(esUnirse));
    el('ingresar').textContent = esUnirse ? 'Entrar a la sala →' : 'Crear mi sala →';
    pintarFormulario();
    el('ingreso-ayuda').textContent = esUnirse
        ? 'Si la sala es privada, su dueño debe aceptarte. Si ya estuviste en ella, recuperas tu jugador y tu saldo.'
        : 'Serás el administrador. Comparte el código y comienza cuando todos estén listos.';
}

async function cargarRecientes() {
    try {
        const {salas} = await api('mis-salas');
        const lista = el('recientes');
        lista.replaceChildren();
        for (const sala of salas) {
            const tarjeta = document.createElement('article');
            tarjeta.className = 'room-tile';
            const codigo = document.createElement('strong');
            codigo.textContent = sala.codigo;
            const datos = document.createElement('span');
            datos.textContent = `${sala.publica ? 'Pública' : 'Privada'} · máximo ${sala.capacidad}`;
            const abrir = document.createElement('a');
            abrir.className = 'button secondary';
            abrir.href = `/salas/${encodeURIComponent(sala.codigo)}`;
            abrir.textContent = 'Abrir sala';
            tarjeta.append(codigo, datos, abrir);
            // Solo quien creó la sala puede eliminarla.
            if (sala.propia) {
                const eliminar = document.createElement('button');
                eliminar.type = 'button';
                eliminar.className = 'button subtle danger';
                eliminar.textContent = 'Eliminar';
                eliminar.onclick = async () => {
                    if (!confirm(`¿Eliminar la sala ${sala.codigo} para todos? Se borran los jugadores, saldos y resultados. No se puede deshacer.`)) return;
                    eliminar.disabled = true;
                    try { mensaje((await api(`salas/${sala.codigo}/eliminar`, {})).mensaje, false); } catch (error) { mensaje(error.message); }
                    cargarRecientes();
                };
                tarjeta.append(eliminar);
            }
            lista.append(tarjeta);
        }
        if (!salas.length) {
            const vacio = document.createElement('p');
            vacio.className = 'muted';
            vacio.textContent = 'Las salas que visites aparecerán aquí.';
            lista.append(vacio);
        }
        el('recientes-seccion').hidden = false;
    } catch (error) {
        if (error instanceof SesionVencida) pintar(error.message);
    }
}

function pintar(aviso) {
    const conectado = Boolean(token());
    el('acceso').hidden = conectado;
    el('juego').hidden = !conectado;
    el('recientes-seccion').hidden = true;
    el('jugador-nombre').textContent = usuario() || '';
    pintarCabecera(() => pintar());
    if (aviso) mensaje(aviso);
    if (conectado) cargarRecientes();
}

el('tab-login').onclick = () => modoAcceso(false);
el('tab-registro').onclick = () => modoAcceso(true);
el('tab-crear').onclick = () => modoIngreso(false);
el('tab-unirse').onclick = () => modoIngreso(true);

el('acceso-form').addEventListener('submit', async (event) => {
    event.preventDefault();
    el('acceder').disabled = true;
    try {
        const datos = {email: el('email').value, password: el('password').value};
        if (registro) datos.name = el('nombre').value;
        guardarSesion(await api(registro ? 'registro' : 'login', datos));
        el('password').value = '';
        mensaje('');
        const destino = destinoSeguro();
        if (destino) { window.location.assign(destino); return; }
        pintar();
    } catch (error) {
        mensaje(error.name === 'TimeoutError' || error.name === 'TypeError' ? 'No se pudo conectar con el servidor.' : error.message);
    } finally {
        el('acceder').disabled = false;
    }
});

el('ingreso').addEventListener('submit', async (event) => {
    event.preventDefault();
    el('ingresar').disabled = true;
    try {
        const datos = {};
        if (unirse || tipo === 'casino') datos.monto = el('monto').value;
        if (unirse) {
            datos.codigo = el('codigo').value;
        } else {
            Object.assign(datos, {tipo, capacidad: Number(el('capacidad').value), duracion_segundos: Number(el('duracion').value), publica: el('publica').value === '1'});
            if (tipo === 'casino') datos.saldo_igual = el('saldo-modo').value === 'igual';
            if (tipo !== 'casino') datos.textos = [...el('textos-lista').querySelectorAll('input')].map((input) => input.value.trim());
        }
        const respuesta = await api(unirse ? 'salas/unirse' : 'salas', datos);
        window.location.assign(`/salas/${encodeURIComponent(respuesta.codigo)}`);
    } catch (error) {
        if (error instanceof SesionVencida) { pintar(error.message); return; }
        mensaje(error.name === 'TimeoutError' || error.name === 'TypeError' ? 'No se pudo conectar con el servidor.' : error.message);
    } finally {
        el('ingresar').disabled = false;
    }
});

const codigoInvitado = parametros.get('codigo');
if (codigoInvitado) { modoIngreso(true); el('codigo').value = codigoInvitado; }
const volver = destinoSeguro();
if (volver && token()) window.location.assign(volver);
pintarFormulario();
renovarSiHaceFalta();
pintar(parametros.get('aviso'));
