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
    el('ingreso-ayuda').textContent = esUnirse
        ? 'Si ya estuviste en esa sala, recuperas tu jugador y tu saldo.'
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
        const datos = {monto: el('monto').value};
        if (unirse) {
            datos.codigo = el('codigo').value;
        } else {
            Object.assign(datos, {capacidad: Number(el('capacidad').value), duracion_segundos: Number(el('duracion').value), publica: el('publica').value === '1'});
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
renovarSiHaceFalta();
pintar(parametros.get('aviso'));
