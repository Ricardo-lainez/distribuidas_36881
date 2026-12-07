# Ruleta Club — Aplicaciones Distribuidas

Proyecto académico en PHP 8.4 y Laravel 12, con PostgreSQL, Reverb, Echo y Scheduler. Los dólares representan saldo simulado: no hay pagos ni retiros reales.

## Iniciar o actualizar

Con Docker Desktop abierto, en PowerShell dentro del proyecto:

```powershell
.\iniciar.ps1
```

El script instala dependencias, aplica las migraciones pendientes y levanta los contenedores. La actualización conserva los jugadores, saldos y apuestas existentes. Abre **http://localhost:8000** y recarga las pestañas antiguas con Ctrl+F5 para obtener la interfaz nueva.

Si ya tienes el entorno instalado y solo quieres aplicar los cambios manualmente:

```powershell
docker compose run --rm app php artisan migrate --force
docker compose up -d
docker compose restart scheduler reverb
```

Para detenerlo conservando los datos: `docker compose stop`. No borres los volúmenes si quieres conservar la información. El volumen `ruleta_db` guarda PostgreSQL y `ruleta_vendor` mantiene las dependencias PHP fuera del montaje lento de Windows/OneDrive.

## Reglas actuales

- Hay diez colores equiprobables: 10 % cada uno.
- Cada sala admite un máximo de 2 a 10 jugadores. Se puede iniciar desde **dos**, sin completar el máximo.
- El administrador inicia las rondas cuando todos los participantes presentes están conectados, listos y con al menos $5.
- El botón de listo activa una cuenta de **7 segundos** al entrar y después de cada ronda. Si no haces nada, te marca listo. Pulsarlo durante la cuenta cancela el auto check de esa ronda; después puedes marcarte listo manualmente. La cancelación se conserva al recargar la misma pestaña.
- Cada jugador puede reservar **varios colores libres**, con un monto diferente por color. Cada color sigue teniendo un único dueño por ronda.
- Cada apuesta cuesta al menos $5 y no puede superar el saldo disponible. No hay cobro adicional por giro.
- En la lista de apuestas se muestra el dueño y monto de cada color. Cada apuesta propia tiene un botón **Rollback**: cancela esa apuesta, devuelve exactamente su monto y libera el color. Solo funciona antes del cierre; no deshace rondas ya resueltas.
- Los plazos los valida el servidor. Scheduler resuelve las rondas vencidas y selecciona un solo color.
- El ganador recibe 10× el monto apostado al color ganador, incluida su devolución. Las otras apuestas pierden, incluso si son del mismo jugador. Si nadie eligió el color, no hay premio.
- Al quedarse con menos de $5, el jugador puede **recargar saldo simulado o salir**. El grupo no puede iniciar otra ronda mientras ese participante siga dentro sin saldo suficiente.
- La recarga mínima es $5 y no puede dejar el saldo por encima de $1.000.000. Los premios mantienen la regla del multiplicador configurado.

## Salas públicas, privadas y recientes

Al crear, selecciona la visibilidad. Las privadas no aparecen en el directorio público. Ambas conservan un código para unirse.

La sección **Salas públicas** muestra salas sin ronda activa y con plazas libres. El botón **Unirme** abre el formulario y completa el código; el jugador indica su nombre y saldo. Se permite entrar por código también cuando hay una ronda activa, sujeto al espacio disponible.

**Mis salas recientes** muestra las salas asociadas a esta sesión de navegador, incluidas las privadas propias. Cambiar de sala no borra su identidad ni su saldo anterior. Al regresar a una sala conocida se recupera el mismo jugador, sin crear un saldo inicial nuevo. Usa **Salir de la sala** para liberar inmediatamente tu plaza; cerrar la pestaña utiliza el retiro por inactividad.

## Desconexión, reingreso y administración

El navegador actualiza presencia cada cinco segundos. Tras **25 segundos sin actualización** se considera Sin conexión; si transcurren **30 segundos adicionales**, se libera la plaza (55 segundos desde la última actualización). Scheduler hace la limpieza incluso si ningún navegador está consultando. El plazo se comprueba también al consultar, entrar e iniciar.

El jugador permanece guardado como inactivo: no se borran su saldo ni sus apuestas. Al volver con la misma sesión, aparece **Volver a entrar**. Si la sala está llena se rechaza el reingreso sin modificar su saldo. Para volver debe tener al menos $5 y una plaza libre. Puede recargar desde la pantalla de sala aun estando fuera; vuelve con su identidad y saldo anterior. Las apuestas confirmadas siguen participando aunque su dueño salga o se desconecte.

El administrador tiene un botón **Quitar** para cada otro jugador. El retiro libera la plaza, pero no es un bloqueo permanente: el jugador puede volver si tiene al menos $5 y hay espacio. Si no tiene saldo, puede recargar mientras está fuera; recargar no reserva una plaza. No permite cancelar apuestas ajenas ni alterar resultados. Si el administrador sale o es retirado por inactividad, el rol pasa al primer jugador activo; cuando la sala queda vacía no hay administrador hasta que alguien vuelva a entrar.

## Página expirada (419)

Los formularios de entrada actualizan su token CSRF antes de enviarse. Las acciones del juego, ante un 419, obtienen el token vigente y reintentan una sola vez. El 419 se rechaza antes de ejecutar la operación, por lo que este reintento no duplica descuentos o recargas. No se reintentan automáticamente errores de red cuya operación pudiera haberse guardado.

Un formulario HTML vencido redirige a la bienvenida con un aviso y sus datos recuperables, en lugar de dejar una página de error genérica. La protección CSRF sigue activa. Una sesión realmente perdida por borrar cookies o cambiar de dirección/IP no permite recuperar identidad por nombre: vuelve a ingresar desde la bienvenida. Mantén la misma dirección durante la partida; no alternes `localhost` y la IP de la laptop.

## Jugar por LAN

1. Conecta las laptops al mismo router, sin aislamiento entre clientes.
2. Ejecuta el proyecto en una laptop; los clientes solo necesitan navegador.
3. En el servidor usa `ipconfig` y busca la IPv4 del adaptador Wi-Fi/Ethernet.
4. En los navegadores abre, por ejemplo, `http://192.168.100.101:8000`, usando la IP real del servidor. El puerto lleva **dos puntos**, no una barra.
5. Permite TCP 8000 y 8080 en la red privada del firewall del servidor si fuera necesario, manteniendo el firewall activo.
6. Crea una sala pública o privada y comparte el código o utiliza el directorio público.
7. Espera el auto check o marca listo manualmente; el administrador inicia desde dos jugadores.

Las bibliotecas están compiladas localmente en `public/js/sala.js`. Después de instalar dependencias e imágenes puede jugarse por LAN sin Internet. Si cambias puertos, ajusta `APP_PORT` y `REVERB_PUBLIC_PORT` en `.env`, recrea los contenedores y utiliza el nuevo puerto web.

## Código y consistencia

Se conservan exactamente dos clases en `app/Services`:

- **ApuestaService**: registrar apuestas, cancelar y devolver montos antes del cierre, y recargar saldo simulado.
- **RondaService**: iniciar y resolver rondas, y coordinar las plazas y el administrador de la partida.

Los controladores reciben HTTP; las vistas y JavaScript presentan las acciones; los modelos representan datos. Las transacciones bloquean primero la sala y luego los registros afectados para serializar apuestas, rollbacks, salidas y resoluciones. La restricción única `(ronda_id, color)` sigue activa; se retiró `(ronda_id, jugador_id)` para aceptar varios colores por persona.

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

Se comprueban saldos, apuestas múltiples, exclusividad de color, rollback propio y vencido, pagos únicos, mínimo de participantes, limpieza de inactivos, recuperación de plazas, capacidad, permisos, recargas, privacidad del directorio y salas recientes. También se verificó en navegadores el auto check cancelable, la recuperación de un CSRF vencido, las reservas con distintos montos, el reingreso, la expulsión y el diseño móvil.

Comandos útiles:

```powershell
docker compose ps
docker compose logs scheduler --tail 20
docker compose logs reverb --tail 20
docker compose exec app php artisan ruleta:resolver
```

## Límites del prototipo

La identidad depende de la sesión del navegador, sin cuentas ni contraseñas. Cada jugador debe usar un navegador/perfil independiente. Las salas recientes y la recuperación de identidad requieren conservar la sesión. No hay identificación personal para impedir que alguien con una sesión totalmente nueva utilice otro nombre.

La cuenta de auto check se ejecuta en el navegador: una pestaña suspendida puede retrasarla. El cierre y los montos siempre se validan en el servidor. La instalación tiene un único servidor físico; si se apaga, el juego se interrumpe hasta recuperarlo. La banca y las recargas son simuladas.
