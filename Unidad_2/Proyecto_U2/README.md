# Ruleta Club — Proyecto de Aplicaciones Distribuidas

Aplicación académica en PHP 8.4 y Laravel 12. Usa PostgreSQL, Laravel Reverb, eventos, WebSockets y Laravel Scheduler, siguiendo la estructura de las prácticas de subastas. El saldo es **simulado**. No procesa pagos, depósitos ni retiros reales.

## Reglas implementadas

- Diez colores, todos con la misma probabilidad: 10 %.
- Saldo inicial por jugador entre $5 y $1.000.000, con dos decimales.
- Una apuesta por jugador en cada ronda. Apuesta mínima de $5, hasta su saldo disponible.
- Un color solo admite un jugador por ronda. Los colores se liberan en la siguiente.
- Sin cobro adicional por giro. Una apuesta confirmada no se cambia ni cancela.
- Sala de 2 a 10 personas; por defecto cuatro. El creador es administrador y también juega.
- Todos deben estar presentes y marcar «Estoy listo». El administrador inicia el temporizador de 15, 30, 45 o 60 segundos.
- Al terminar el plazo, el servidor rechaza nuevas apuestas y Scheduler resuelve la ronda.
- Puede haber un ganador o ninguno, porque también pueden salir colores que no fueron elegidos.
- **Decisión de implementación pendiente de validación del grupo:** al acertar se acredita 10× la apuesta en total (incluye devolver lo apostado). Ejemplo: saldo $100, apuesta $5 → saldo $95; si acierta, recibe $50 y queda con $145. Si pierde, conserva $95. Se configura en `config/ruleta.php`.
- Al finalizar, todos vuelven a marcarse listos y el administrador inicia la siguiente ronda.

## Iniciar en Windows

Necesitas Docker Desktop abierto y usando contenedores Linux. No hace falta instalar PHP o PostgreSQL en Windows. La primera instalación requiere Internet.

Desde PowerShell, en esta carpeta:

```powershell
.\iniciar.ps1
```

Si tu política local impide ejecutar scripts, puedes ejecutar estos pasos manualmente:

```powershell
Copy-Item .env.example .env # Solo la primera vez, si no existe .env
docker compose build app
docker compose run --rm --no-deps app composer install --no-interaction
docker compose run --rm --no-deps app php artisan key:generate # Solo la primera vez
docker compose run --rm app php artisan migrate --force
docker compose up -d --build
```

Abre **http://localhost:8000**. Las siguientes veces basta con `docker compose up -d`. Para detenerlo conservando los datos: `docker compose stop`. PostgreSQL conserva los datos en un volumen de Docker; no uses opciones para borrar volúmenes si quieres mantener las partidas.

Las dependencias PHP se instalan en un volumen `ruleta_vendor` compartido por los contenedores. Esto evita la demora de leer miles de archivos de Laravel desde una carpeta de Windows/OneDrive. El código del proyecto permanece editable en esta carpeta.

## Jugar en las cuatro laptops por LAN

1. Conecta todas al mismo router por Wi-Fi o cable. Debe permitir comunicación entre clientes; evita redes de invitados con aislamiento.
2. Ejecuta el proyecto en una sola laptop. Los cuatro pueden jugar, incluido el equipo servidor.
3. En el servidor ejecuta `ipconfig` y busca la IPv4 del adaptador Wi-Fi/Ethernet, por ejemplo `192.168.1.10`.
4. En los cuatro navegadores abre `http://192.168.1.10:8000`, usando la IP real. Usa la misma dirección durante toda la partida para conservar la sesión.
5. Si Windows lo solicita, permite los puertos TCP 8000 y 8080 en la red privada del servidor. Mantén activo el firewall; no hay que abrir puertos en Internet ni configurar el router para acceso externo.
6. Una persona crea la sala para cuatro jugadores y comparte su código. Los demás seleccionan «Unirme a una sala» e ingresan el código.
7. Todos marcan «Estoy listo». El administrador inicia. El indicador debe mostrar «En tiempo real».

Los clientes solo necesitan navegador. No copies la base de datos a cada laptop: todos deben usar el mismo servidor. `localhost` significa la propia laptop; `db` y `reverb` son nombres internos de Docker y no son direcciones para los navegadores.

La aplicación ya incluye el JavaScript compilado en `public/js/sala.js`. No utiliza CDN, fuentes remotas ni imágenes remotas: después de instalar las dependencias y construir las imágenes puede jugarse sin Internet en la LAN.

Si los puertos están ocupados, cambia `APP_PORT` y/o `REVERB_PUBLIC_PORT` en `.env` y vuelve a ejecutar `docker compose up -d --force-recreate`. Usa el nuevo puerto web en las direcciones. Al cambiar configuración PHP ejecuta `docker compose exec app php artisan config:clear`; reinicia `reverb` y `scheduler` si cambias reglas.

## Arquitectura y responsabilidad única

```text
Navegadores (4 laptops)
   | HTTP: entrar, consultar estado, apostar
   v
Laravel / controladores ----> PostgreSQL (estado persistente)
   | dos servicios
   | eventos después de confirmar los cambios
   v
Reverb ---- WebSocket ----> navegadores de la sala

Scheduler ----> RondaService ----> cierre, resultado y premios
```

Hay exactamente **dos clases en `app/Services`**:

| Clase | Responsabilidad |
|---|---|
| `ApuestaService` | Aceptar una apuesta válida y registrar su descuento. |
| `RondaService` | Gestionar el ciclo de una ronda: apertura, cierre, resultado y liquidación. |

Se aplica responsabilidad única: los controladores atienden HTTP; las vistas presentan; los modelos acceden a los datos; los servicios contienen reglas de apuestas y rondas. No se agregan microservicios, repositorios, interfaces propias ni otros patrones SOLID como parte del alcance. Los cuatro contenedores son procesos de infraestructura, no cuatro servicios de negocio.

`SalaActualizada` avisa que hubo un cambio. Cada navegador consulta el estado autorizado de su sala; no se transmiten saldos por el canal público. Echo mantiene la conexión con Reverb. Una consulta cada ocho segundos también actualiza presencia y recupera eventos perdidos. La presencia es aproximada: se considera desconectado después de 25 segundos sin actualizar.

## Consistencia y tiempo

- Los montos se guardan como centavos enteros, evitando errores de redondeo monetario.
- Registrar apuesta y descontar saldo ocurre dentro de una transacción.
- Todos los cambios de apuestas/rondas bloquean primero la fila de la sala con `lockForUpdate`, luego la ronda y los jugadores implicados. PostgreSQL serializa las operaciones de la misma sala.
- Restricciones únicas de base de datos protegen `(ronda, color)` y `(ronda, jugador)`.
- El plazo lo valida el servidor dentro de la transacción. No se confía en el contador del navegador.
- `random_int` selecciona uno de los diez colores. La animación representa el resultado del servidor.
- Cerrar, acreditar el premio y marcar la ronda resuelta es una sola transacción. Repetir el comando no paga otra vez.
- Los eventos se envían después de confirmar los cambios. Si Reverb falla, se conserva la operación; el navegador recupera el estado por HTTP.
- El navegador consulta la hora del servidor para ajustar su contador. La latencia puede producir pequeñas diferencias visuales, pero no modifica el plazo de aceptación.

## Desarrollo y pruebas

Para cambiar el JavaScript:

```powershell
npm.cmd ci
npm.cmd run build
```

Para ejecutar las pruebas del proyecto en una base SQLite temporal (no modifican las partidas de PostgreSQL):

```powershell
docker compose exec app php artisan test
```

Las pruebas cubren ingreso, saldo exacto, capacidad, nombres, autorización, presencia, mínimo, saldo insuficiente, color ocupado, apuesta repetida, vencimiento, resolución sin apuestas, premio y pago único.

Verificación realizada: 16 pruebas y 61 aserciones aprobadas tanto con SQLite como con una base PostgreSQL separada de las partidas. Se comprobó además una partida en cuatro contextos de navegador independientes: dos apuestas simultáneas por el mismo color producen una aceptación y un rechazo; los cuatro reciben el mismo resultado por WebSocket, conservan su sesión al recargar y ven los colores liberados en la siguiente ronda. Se revisó el diseño a 1440 px y 390 px sin errores de JavaScript ni desbordamiento horizontal. La conexión física desde las otras laptops debe verificarse en la LAN elegida.

Comandos útiles:

```powershell
docker compose ps
docker compose logs reverb --tail 20
docker compose logs scheduler --tail 20
docker compose exec app php artisan schedule:list
docker compose exec app php artisan ruleta:resolver
```

`ruleta:resolver` solo resuelve rondas vencidas; no sirve para forzar un giro anticipado.

El contenedor scheduler ejecuta una primera planificación inmediatamente y continúa con `schedule:work`. La protección contra pagos repetidos reside en la transacción de PostgreSQL, por lo que reiniciar el contenedor no deja un bloqueo de caché que impida cerrar las rondas.

## Límites de esta versión académica

- La identidad se conserva en la sesión del navegador. No hay cuentas con contraseña. Cada jugador debe usar su propia laptop, perfil o contexto de navegador; varias pestañas del mismo perfil comparten identidad.
- Puedes volver a una sala con «Volver a mi sala» mientras conserves esa sesión. Borrar cookies o cambiar de navegador no recupera al jugador por su nombre.
- El ingreso se cierra cuando comienza la primera ronda. No hay sustitución de participantes ni transferencia de administrador. Si se pierde una sesión definitivamente, creen una nueva sala.
- Si alguien se desconecta durante una ronda, su apuesta se conserva y puede ganar. Para iniciar la siguiente todos deben estar presentes. Una desconexión del administrador requiere su regreso.
- Si un jugador se queda con menos de $5, no se puede iniciar otra ronda con ese grupo. Pueden crear una sala nueva con otro saldo simulado.
- Un reinicio conserva apuestas y saldos en PostgreSQL. Scheduler resolverá las rondas vencidas al volver a funcionar. El servidor no está replicado: una caída de esa laptop interrumpe temporalmente el juego.
- El multiplicador es una regla de una simulación con banca virtual ilimitada. No se modela un fondo real de premios.
- La configuración de HTTP, origen WebSocket y credenciales locales está pensada para la demostración en LAN.

## Fuentes técnicas

- [Laravel: broadcasting](https://laravel.com/framework/docs/12.x/broadcasting)
- [Laravel Reverb](https://laravel.com/framework/docs/12.x/reverb)
- [Laravel Scheduler](https://laravel.com/framework/docs/12.x/scheduling)
- [Redes de Docker Compose](https://docs.docker.com/compose/how-tos/networking/)
