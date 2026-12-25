// Autenticación JWT en el navegador: el token vive en localStorage y viaja
// en cada petición como "Authorization: Bearer <token>". El servidor no guarda sesión.
const CLAVE_TOKEN = 'jwt_token';
const CLAVE_USUARIO = 'jwt_usuario';

export const token = () => localStorage.getItem(CLAVE_TOKEN);
export const usuario = () => localStorage.getItem(CLAVE_USUARIO);

export function guardarSesion(datos) {
    localStorage.setItem(CLAVE_TOKEN, datos.access_token);
    localStorage.setItem(CLAVE_USUARIO, datos.usuario);
}

export function borrarSesion() {
    localStorage.removeItem(CLAVE_TOKEN);
    localStorage.removeItem(CLAVE_USUARIO);
}

// Lee el payload (Base64Url, no cifrado) solo para mostrar el vencimiento; la validez la decide el servidor.
export function vencimiento() {
    try {
        const payload = JSON.parse(atob(token().split('.')[1].replace(/-/g, '+').replace(/_/g, '/')));
        return payload.exp * 1000;
    } catch {
        return 0;
    }
}

export class SesionVencida extends Error {}

export async function api(ruta, datos) {
    const headers = {Accept: 'application/json', 'Content-Type': 'application/json'};
    if (token()) headers.Authorization = `Bearer ${token()}`;
    const response = await fetch(`/api/${ruta}`, {
        method: datos === undefined ? 'GET' : 'POST',
        headers,
        body: datos === undefined ? undefined : JSON.stringify(datos),
        signal: AbortSignal.timeout(10000),
    });
    const body = await response.json().catch(() => ({}));
    if (response.status === 401 && !ruta.startsWith('login')) {
        borrarSesion();
        throw new SesionVencida(body.message || 'Inicia sesión para continuar.');
    }
    if (!response.ok) {
        const error = new Error(Object.values(body.errors || {}).flat()[0] || body.message || body.error || 'No se pudo completar la operación.');
        error.status = response.status;
        throw error;
    }
    return body;
}

// Renueva el token si le queda menos de media hora (POST /api/refresh).
export async function renovarSiHaceFalta() {
    if (token() && vencimiento() - Date.now() < 30 * 60 * 1000) {
        try { guardarSesion(await api('refresh', {})); } catch { /* el siguiente 401 lleva al login */ }
    }
}

export function irAlLogin(mensaje) {
    const volver = encodeURIComponent(window.location.pathname);
    const aviso = mensaje ? `&aviso=${encodeURIComponent(mensaje)}` : '';
    window.location.href = `/?volver=${volver}${aviso}#acceso`;
}

// Cabecera común: "Conectado como X · Cerrar sesión".
export function pintarCabecera(alSalir) {
    const zona = document.getElementById('sesion-usuario');
    if (!zona) return;
    zona.replaceChildren();
    if (!token()) return;
    const nombre = document.createElement('span');
    nombre.textContent = `Conectado como ${usuario()}`;
    const salir = document.createElement('button');
    salir.type = 'button';
    salir.className = 'button subtle';
    salir.textContent = 'Cerrar sesión';
    salir.onclick = async () => {
        try { await api('logout', {}); } catch { /* el token ya no sirve */ }
        borrarSesion();
        alSalir ? alSalir() : window.location.assign('/');
    };
    zona.append(nombre, salir);
}
