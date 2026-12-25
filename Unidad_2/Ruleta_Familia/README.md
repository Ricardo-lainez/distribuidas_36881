# Ruleta Familiar — Aplicaciones Distribuidas

Copia de **Ruleta Club** (`../Proyecto_U2`, que queda como respaldo) adaptada para jugar en familia. Mantiene todo lo visto en clase: Laravel 12, PostgreSQL con transacciones ACID, servicios SOLID inyectados por el contenedor, excepciones propias, canal de logs `ruleta`, WebSocket con Reverb/Echo, Scheduler y autenticación JWT. Corre como un proyecto Docker independiente (`name: ruleta-familia`), así puede funcionar al mismo tiempo que el original:

| Proyecto | Web | WebSocket |
|---|---|---|
| Ruleta Club (original) | http://localhost:8001 | 8081 |
| **Ruleta Familiar (esta copia)** | **http://localhost:8002** | **8082** |

## Tipos de ruleta

Quien crea la sala elige el tipo:

| Tipo | Colores | Quién elige | Resultado |
|---|---|---|---|
| **Casino** | 10 normales + **Plateado** + **Dorado** (12) | Hasta **3 colores por persona** y **2 personas por color**, con saldo simulado | Quien acierta recupera lo apostado y **gana el mismo valor**. Plateado descuenta el **doble** y gana el doble; Dorado descuenta el **triple** y gana el triple. Ej.: $10 al dorado descuenta $30 y si sale gana $30 (recibe $60). |
| **Premios** | De 4 a 10, cada uno con un premio escrito por el creador | **Un color por persona** y un dueño por color, sin dinero | Quien tenga el color que sale gana ese premio: solo puede haber **un ganador**. |
| **Penitencias** | De 4 a 12: hasta 11 penitencias + **Dorado** | Un color por persona, **hasta 3 personas por color**, sin dinero | Todos los del color que sale reciben esa penitencia. Si sale Dorado, cada uno gana un **pase de venganza**. |

En casino, el creador elige el **saldo de los jugadores**: *cada quien pone su saldo* (cada persona lo escribe al unirse) o *todos empiezan con el mismo saldo* (el monto del creador se guarda en `salas.saldo_inicial_centavos` y se asigna a cada jugador nuevo, aunque envíe otro).

- Las penitencias vienen **sugeridas** (imitar a un animal, cantar un coro, contar un chiste, sentadillas, trabalenguas…) y el creador las edita antes de crear la sala. También hay premios sugeridos.
- **Pase de venganza**: entre rondas, quien tenga un pase puede **cobrar** una penitencia a otro jugador (eligiéndola o al azar) o **salvar** a alguien de su penitencia pendiente. Cada uso gasta un pase.
- El panel **Penitencias** de la sala lista quién debe hacer qué; el administrador o la persona castigada la marca como **cumplida**.
- El administrador puede **editar** premios o penitencias entre rondas (uno por línea).
- Todos los colores de una rueda tienen la misma probabilidad (`random_int`).

### Diseño (Strategy / abierto-cerrado)

`app/Services/Tipos/TipoRuleta.php` define la estrategia de cada tipo: colores, cargo por color, cupos por color, colores por persona y cómo se liquida el resultado. `RuletaCasino`, `RuletaPremios` y `RuletaPenitencias` la implementan; `ApuestaService` y `RondaService` solo preguntan a la estrategia, así que agregar un tipo nuevo no obliga a cambiarlos. `PenitenciaService` maneja el pase de venganza y las penitencias cumplidas, cada acción en su propia transacción.

Consistencia en la base: la columna `apuestas.cupo` (1, 2 o 3) con la restricción única `(ronda_id, color, cupo)` deja a la base impedir un segundo dueño del color en casino y premios, y más de 3 personas por color en penitencias. Tablas nuevas o ampliadas: `salas.tipo`, `salas.textos`, `jugadores.pases_venganza`, `rondas.resultado_texto` y `castigos` (penitencias asignadas, con origen ruleta/venganza y estado pendiente/salvado/cumplido).

Rutas nuevas (con `Authorization: Bearer`): `POST /api/salas/{codigo}/configurar`, `POST /api/salas/{codigo}/venganza` y `POST /api/salas/{codigo}/castigos/{id}/cumplido`. `POST /api/salas` acepta `tipo` y `textos`.

## Iniciar o actualizar

Con Docker Desktop abierto, en PowerShell dentro del proyecto:

```powershell
.\iniciar.ps1
```

El script instala dependencias, genera `APP_KEY` y `JWT_SECRET` si faltan, aplica las migraciones pendientes, crea las cuentas de demostración y levanta los contenedores. La actualización conserva los jugadores, saldos y apuestas existentes. Abre **http://localhost:8002** y recarga las pestañas antiguas con Ctrl+F5 para obtener la interfaz nueva.

Si ya tienes el entorno instalado y solo quieres aplicar los cambios manualmente:

```powershell
docker compose run --rm app php artisan migrate --force
docker compose run --rm app php artisan db:seed --class=UserSeeder --force
docker compose up -d
docker compose restart scheduler reverb
```

Para detenerlo conservando los datos: `docker compose stop`. No borres los volúmenes si quieres conservar la información. El volumen `ruleta_db` guarda PostgreSQL y `ruleta_vendor` mantiene las dependencias PHP fuera del montaje lento de Windows/OneDrive.

## Cuentas y autenticación JWT

Cada jugador entra con **su cuenta** (correo y contraseña) o crea una en la pestaña **Crear cuenta**. El nombre de la cuenta es el nombre que se ve en la mesa y es único. Cuentas de demostración creadas por `UserSeeder`, todas con la contraseña `secreto123`:

| Nombre | Correo |
|---|---|
| Ana | ana@ruleta.test |
| Luis | luis@ruleta.test |
| Beto | beto@ruleta.test |
| Caro | caro@ruleta.test |
| Dani | dani@ruleta.test |

Se usa `tymon/jwt-auth` siguiendo la guía de la clase:

- `POST /api/login` y `POST /api/registro` devuelven `{access_token, token_type: "bearer", expires_in, usuario}`. El token es un JWT HS256 firmado con `JWT_SECRET`; su payload lleva `sub` (id del usuario), `exp` y el claim propio `name` (`User::getJWTCustomClaims`).
- El navegador guarda el token en `localStorage` (`jwt_token`, `jwt_usuario`) y lo envía en cada petición: `Authorization: Bearer <token>`. El servidor no guarda sesión: el guard `api` (driver `jwt`) valida la firma y el vencimiento en cada petición, así cualquier réplica de `app` puede atender a cualquier jugador.
- Todas las acciones del juego están en `routes/api.php` dentro de `auth:api`. Sin token, o con uno alterado o vencido, responden **401**; el cliente borra el token y vuelve al login, y después regresa a la sala donde estaba.
- La identidad en la sala sale del token: `jugadores.user_id = auth('api')->id()`. El cliente nunca envía un id de jugador.
- El token dura `JWT_TTL` minutos (240 por defecto) y la página lo renueva con `POST /api/refresh` antes de que venza. **Cerrar sesión** llama a `POST /api/logout`, que pone el token en la lista negra (guardada en la caché de base de datos, compartida por todas las réplicas).
- Las páginas `/` y `/salas/{codigo}` son públicas porque solo entregan la interfaz; los datos llegan por la API con el token. El canal de Reverb sigue siendo público porque solo avisa «hubo un cambio» sin datos privados.

Rutas de la API:

| Método | Ruta | Uso |
|---|---|---|
| POST | /api/registro, /api/login | Públicas: obtener token |
| GET | /api/me | Usuario del token |
| POST | /api/refresh, /api/logout | Renovar o invalidar el token |
| GET | /api/mis-salas | Salas donde la cuenta tiene un jugador |
| POST | /api/salas, /api/salas/unirse | Crear o unirse |
| GET | /api/salas/{codigo}/estado | Estado autorizado |
| POST | /api/salas/{codigo}/listo, volver, salir, iniciar, recargar | Acciones de sala |
| POST | /api/salas/{codigo}/recargas/{id}/responder | El administrador aprueba (`aprobar: true`) o deniega una recarga |
| POST | /api/salas/{codigo}/apuestas, apuestas/{id}/cancelar | Apostar y rollback |
| POST | /api/salas/{codigo}/jugadores/{id}/quitar | Expulsar (administrador) |

**Demostración para la defensa** (como en la guía):

1. Sin iniciar sesión, la API rechaza la petición:
   ```powershell
   curl.exe -i -X POST -H "Accept: application/json" http://localhost:8002/api/salas/unirse
   ```
   Responde `401` con el mensaje «Inicia sesión para continuar…».
2. Inicia sesión como Ana. En F12 → Application → Local Storage verás `jwt_token` (empieza con `eyJ`). Pega el token en jwt.io: el payload muestra `"name": "Ana"`, `sub` y `exp`. Cambia una letra del token en Local Storage y recarga: el servidor lo rechaza y la página vuelve al login.
3. Abre otra ventana de incógnito como Luis y únete a la sala con el código: cada acción se ve al instante en la otra ventana (Reverb). Si Ana expulsa a Luis, Luis no puede volver a esa sala aunque inicie sesión desde otro navegador.

## Reglas actuales

- Hay diez colores equiprobables: 10 % cada uno.
- Cada sala admite un máximo de 2 a 10 jugadores. Se puede iniciar desde **dos**, sin completar el máximo.
- El administrador inicia las rondas cuando todos los participantes presentes están conectados, listos y con al menos $5.
- El botón de listo activa una cuenta de **7 segundos** al entrar y después de cada ronda. Si no haces nada, te marca listo. Pulsarlo durante la cuenta cancela el auto check de esa ronda; después puedes marcarte listo manualmente. La cancelación se conserva al recargar la misma pestaña.
- Cada jugador puede reservar **varios colores libres**, con un monto diferente por color. Cada color sigue teniendo un único dueño por ronda.
- Cada apuesta cuesta al menos $5 y no puede superar el saldo disponible. No hay cobro adicional por giro.
- En la lista de apuestas se muestra el dueño y monto de cada color. Cada apuesta propia tiene un botón **Rollback**: cancela esa apuesta, devuelve exactamente su monto y libera el color. Solo funciona antes del cierre; no deshace rondas ya resueltas.
- Los plazos los valida el servidor. Scheduler resuelve las rondas vencidas y selecciona un solo color.
- Quien acierta recupera lo apostado y gana ese mismo valor (si 2 personas eligieron el color, ganan las dos). Las otras apuestas pierden, incluso si son del mismo jugador. Si nadie eligió el color, no hay premio.
- Al quedarse con menos de $5, el jugador puede **pedir una recarga de saldo simulado o salir**. El grupo no puede iniciar otra ronda mientras ese participante siga dentro sin saldo suficiente.
- **Las recargas las aprueba el administrador**: el jugador la pide, el administrador ve la solicitud con **Aprobar** o **Denegar**, y solo al aprobarla se suma el saldo (tabla `recargas`, `RecargaService`). La recarga del propio administrador se aplica directo. Mínimo $5, sin superar $1.000.000 de saldo, y una solicitud pendiente a la vez.

## Salas públicas, privadas y recientes

Al crear, selecciona la visibilidad. Las privadas no aparecen en el directorio público. Ambas conservan un código para unirse, y el botón **Copiar invitación** da el enlace `/salas/CODIGO`: quien lo abre inicia sesión y llega al formulario con el código puesto.

**Aprobación en salas privadas.** Unirse a una sala privada crea una solicitud (tabla `solicitudes_ingreso`, respuesta 202) y la persona ve «Esperando aprobación». El dueño o el administrador de turno ve **Quieren entrar** con *Aceptar* y *Rechazar*; al aceptar se crea el jugador en la misma transacción, si aún hay plaza. Quien ya fue aceptado puede volver sin pedir permiso otra vez. Rutas: `POST /api/salas/{codigo}/solicitudes/{id}/responder` y `POST /api/salas/{codigo}/solicitud/cancelar`.

**Eliminar salas.** `salas.propietario_id` guarda quién creó la sala y no cambia aunque el rol de administrador pase a otro.
- *Manual*: solo el dueño, desde la sala o desde «Mis salas recientes», y nunca con una ronda abierta (`POST /api/salas/{codigo}/eliminar`).
- *Automática*: `ruleta:limpiar-salas` corre cada 5 minutos y borra las salas sin nadie conectado durante **3 horas** (`RULETA_DESUSO_HORAS`). Una sala con la página abierta cuenta como en uso.

En ambos casos se borran jugadores, saldos, rondas y apuestas de esa sala en una sola transacción; las cuentas se conservan.

La sección **Salas públicas** muestra salas con al menos un jugador presente, sin ronda activa y con plazas libres. El botón **Unirme** abre el formulario y completa el código; el jugador indica su saldo (su nombre es el de la cuenta). Se permite entrar por código también cuando hay una ronda activa, sujeto al espacio disponible.

**Mis salas recientes** (`GET /api/mis-salas`) muestra las salas donde tu cuenta tiene un jugador, incluidas las privadas propias, desde cualquier navegador donde inicies sesión. Cambiar de sala no borra tu identidad ni tu saldo anterior. Al regresar a una sala conocida se recupera el mismo jugador, sin crear un saldo inicial nuevo. Usa **Salir de la sala** para liberar inmediatamente tu plaza; cerrar la pestaña utiliza el retiro por inactividad.

## Desconexión, reingreso y administración

El navegador actualiza presencia cada cinco segundos. Tras **25 segundos sin actualización** se considera Sin conexión; si transcurren **30 segundos adicionales**, se libera la plaza (55 segundos desde la última actualización). Scheduler hace la limpieza incluso si ningún navegador está consultando. El plazo se comprueba también al consultar, entrar e iniciar.

El jugador permanece guardado como inactivo: no se borran su saldo ni sus apuestas. Al volver con la misma cuenta, aparece **Volver a entrar**. Si la sala está llena se rechaza el reingreso sin modificar su saldo. Para volver debe tener al menos $5 y una plaza libre. Puede recargar desde la pantalla de sala aun estando fuera; vuelve con su identidad y saldo anterior. Las apuestas confirmadas siguen participando aunque su dueño salga o se desconecte.

El administrador tiene un botón **Quitar** para cada otro jugador. El retiro libera la plaza y **bloquea el reingreso** de ese jugador a la sala (ni con «Volver a entrar» ni desde el formulario de unirse, aunque inicie sesión desde otro navegador, porque el bloqueo está ligado a su cuenta); conserva su saldo y sus apuestas ya confirmadas. Quien sale voluntariamente o es retirado por inactividad sí puede volver si tiene al menos $5 y hay espacio; si no tiene saldo, puede recargar mientras está fuera, y recargar no reserva una plaza. No permite cancelar apuestas ajenas ni alterar resultados. Si el administrador sale o es retirado por inactividad, el rol pasa al primer jugador activo; cuando la sala queda vacía no hay administrador hasta que alguien vuelva a entrar.

## Sesión vencida (401)

Las acciones del juego no usan cookies ni CSRF: viajan con el JWT en la cabecera `Authorization`, que un sitio ajeno no puede añadir. Si el token vence o se invalida, la API responde 401 y la página lleva al login con un aviso; al entrar de nuevo vuelve a la misma sala con el mismo jugador y saldo. Mantén la misma dirección durante la partida: `localStorage` es distinto para `localhost` y para la IP de la laptop, así que cambiar de dirección pide iniciar sesión otra vez.

## Jugar por LAN

1. Conecta las laptops al mismo router, sin aislamiento entre clientes.
2. Ejecuta el proyecto en una laptop; los clientes solo necesitan navegador.
3. En el servidor usa `ipconfig` y busca la IPv4 del adaptador Wi-Fi/Ethernet.
4. En los navegadores abre, por ejemplo, `http://192.168.100.101:8002`, usando la IP real del servidor. El puerto lleva **dos puntos**, no una barra.
5. Permite TCP 8002 y 8082 en la red privada del firewall del servidor si fuera necesario, manteniendo el firewall activo.
6. Crea una sala pública o privada y comparte el código o utiliza el directorio público.
7. Cada compañero inicia sesión con su cuenta (o crea una) en su propio navegador.
8. Espera el auto check o marca listo manualmente; el administrador inicia desde dos jugadores.

Las bibliotecas están compiladas localmente en `public/js/sala.js` e `public/js/inicio.js`. Después de instalar dependencias e imágenes puede jugarse por LAN sin Internet. Si cambias puertos, ajusta `APP_PORT` y `REVERB_PUBLIC_PORT` en `.env`, recrea los contenedores y utiliza el nuevo puerto web.

## Publicar en Internet (gratis, sin tener la PC encendida)

La aplicación va en **Render** (plan Free) y la base en **Neon** (plan Free). Streamlit no sirve aquí porque solo ejecuta Python. `render.yaml` (raíz del repositorio) describe el servicio y `Dockerfile.nube` crea un contenedor con la web, el WebSocket y el cierre de rondas en un solo puerto HTTPS.

1. Sube los cambios a GitHub. Si el repositorio es de otra persona, haz un **Fork** a tu cuenta para poder conectarlo a Render.
2. En [neon.com](https://neon.com) crea una cuenta y un proyecto en una región del este de EE. UU. En **Connect**, desactiva *Connection pooling* y copia la cadena `postgresql://…`.
3. En [render.com](https://render.com) entra con GitHub → **New → Blueprint** → elige el repositorio. Pega la cadena de Neon en `DB_URL` y confirma. Las demás claves se generan solas.
4. Al terminar, Render muestra la dirección `https://….onrender.com`: ese es el enlace para compartir.

La base empieza vacía: cada persona crea su cuenta. No cargues ahí `UserSeeder`, porque sus contraseñas son públicas en este repositorio. No pongas la cadena de Neon en ningún archivo: contiene la contraseña.

Límites del plan gratis: tras 15 minutos sin uso el servicio se duerme y la primera visita tarda cerca de un minuto. La bitácora `ruleta` se ve en **Logs** de Render, porque el disco es temporal.

## Código y consistencia

`app/Services` tiene estas clases, cada una con una sola responsabilidad:

- **ApuestaService**: registrar apuestas (límite de colores por persona y de personas por color) y cancelar con devolución antes del cierre.
- **RecargaService**: pedir recargas y aprobarlas o denegarlas (solo el administrador), cada una en su transacción.
- **RondaService**: iniciar y resolver rondas.
- **PresenciaService**: plazas de la sala (inactividad, salida, expulsión, reingreso) y reasignación del administrador.
- **IngresoService**: entrada de jugadores nuevos: directa en salas públicas y con solicitud aprobada en las privadas.
- **EliminacionService**: borrado de salas por su dueño y por desuso.
- **SalaService**: crear la sala con su administrador (transacción), unirse, identificar al participante a partir del token, marcar "listo", y la edición de premios/penitencias del administrador. Los controladores solo validan el formato de la petición y responden.

Laravel crea los servicios desde su contenedor y los inyecta por constructor en los controladores y como parámetros en el comando `ruleta:resolver`; `RondaService` recibe `PresenciaService` de la misma forma. Nadie usa `new` para crear un servicio.

**Excepciones propias.** Las reglas del juego que se rechazan lanzan clases de `app/Exceptions` que heredan de `RuletaException` (por ejemplo `ColorOcupadoException`, `SaldoInsuficienteException`, `SalaNoEncontradaException`, `AccesoDenegadoException`). Cada una sabe registrarse (`report`, con la ruta y el usuario del token) y responder (`render`): 422 con el mensaje en español para JSON (403 en `AccesoDenegadoException`, cuando falta permiso), o volver al formulario con el error en HTML. Al lanzarse dentro de una transacción, PostgreSQL deshace todo lo hecho.

**Logs.** El canal `ruleta` (`config/logging.php`) escribe a diario en `storage/logs/ruleta-AAAA-MM-DD.log`: rondas iniciadas y resueltas, apuestas, rollbacks, recargas, salidas, expulsiones, retiros por inactividad, reglas rechazadas y fallos al avisar por WebSocket. Las pruebas escriben en `testing-ruleta-*.log` para no mezclarse. Para verlo en vivo:

```powershell
docker compose exec app sh -c "tail -f storage/logs/ruleta-*.log"
```

**ACID.** Atomicidad: cada operación de dinero o plazas es un `DB::transaction`; si algo falla, se deshace completa. Consistencia: restricciones únicas, claves foráneas y validaciones antes de escribir. Aislamiento: `lockForUpdate` sobre la sala serializa las operaciones concurrentes de esa sala. Durabilidad: PostgreSQL confirma en disco y el volumen `ruleta_db` conserva los datos entre reinicios.

`AuthController` emite, renueva e invalida tokens. Los controladores reciben HTTP; las vistas y JavaScript presentan las acciones; los modelos representan datos. Las transacciones bloquean primero la sala y luego los registros afectados para serializar apuestas, rollbacks, salidas y resoluciones. La restricción única `(ronda_id, color)` sigue activa; se retiró `(ronda_id, jugador_id)` para aceptar varios colores por persona.

Los saldos son centavos enteros. Resolver y pagar es una transacción: repetir el comando no vuelve a pagar. Cancelar una apuesta la elimina y la segunda cancelación no vuelve a devolver dinero. El historial de jugadores y apuestas confirmadas no se borra al liberar una plaza.

El evento `SalaActualizada` notifica por Reverb después de confirmar los cambios. Los clientes consultan el estado autorizado, sin difundir saldos privados por el canal público. Las consultas periódicas también recuperan eventos perdidos. Si Reverb cae se conservan las operaciones; si Scheduler cae se rechazan apuestas vencidas y las rondas quedan pendientes hasta recuperarlo.

## Desarrollo y pruebas

```powershell
npm.cmd ci
npm.cmd run build
docker compose exec app php artisan test
docker compose exec app vendor/bin/pint --test
```

Las pruebas normales usan SQLite temporal. Para probar con PostgreSQL utiliza una base separada, nunca la de partidas:

```powershell
# Crear solo una vez, si aún no existe:
docker compose exec db psql -U ruleta -d ruleta -c "CREATE DATABASE ruleta_pruebas;"
docker compose exec -e DB_CONNECTION=pgsql -e DB_DATABASE=ruleta_pruebas app php artisan test
```

Se comprueban saldos, apuestas múltiples, exclusividad de color, rollback propio y vencido, pagos únicos, mínimo de participantes, limpieza de inactivos, recuperación de plazas, capacidad, permisos, recargas, privacidad del directorio, salas recientes por cuenta, excepciones propias con rollback de la transacción, registro en el log, inyección de servicios y JWT (401 sin token, login con claim `name`, token alterado, registro con nombre único, logout que invalida el token, identidad tomada del token). También se verificó en navegadores el login, el regreso a la sala tras un token inválido, el auto check cancelable, las reservas con distintos montos, el reingreso, la expulsión y el diseño móvil.

Comandos útiles:

```powershell
docker compose ps
docker compose logs scheduler --tail 20
docker compose logs reverb --tail 20
docker compose exec app php artisan ruleta:resolver
```

## Límites del prototipo

La identidad es la cuenta del jugador (JWT). Las cuentas no verifican el correo ni permiten recuperar contraseñas, y el token en `localStorage` podría leerlo un script inyectado en la página (la interfaz no inserta HTML ajeno para evitarlo). En la LAN de clase no hay HTTPS; al publicar en Render sí. El inicio de sesión admite 10 intentos por minuto para cada correo.

La cuenta de auto check se ejecuta en el navegador: una pestaña suspendida puede retrasarla. El cierre y los montos siempre se validan en el servidor. La instalación tiene un único servidor físico; si se apaga, el juego se interrumpe hasta recuperarlo. La banca y las recargas son simuladas.
