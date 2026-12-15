#!/bin/sh
set -eu
# Ejecuta de inmediato las tareas de este minuto. schedule:work se encarga
# de los minutos siguientes, evitando esperar al siguiente minuto al arrancar.
php artisan schedule:run &
exec php artisan schedule:work
