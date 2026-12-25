#!/usr/bin/env bash
# Arranque en el hosting: prepara la base y levanta los tres procesos.
set -euo pipefail

# Render genera claves en base64 sin el prefijo que espera Laravel.
if [[ -n "${APP_KEY:-}" && "$APP_KEY" != base64:* ]]; then export APP_KEY="base64:$APP_KEY"; fi
: "${APP_KEY:?Falta APP_KEY}" "${JWT_SECRET:?Falta JWT_SECRET}" "${DB_URL:?Falta DB_URL}"
# Render informa la dirección pública del servicio.
export APP_URL="${APP_URL:-${RENDER_EXTERNAL_URL:-http://localhost}}"

php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan migrate --force

php artisan reverb:start --host=127.0.0.1 --port=8080 &
php artisan ruleta:vigilar &
frankenphp run --config docker/Caddyfile &

# Si uno se cae, el contenedor termina y el hosting lo reinicia completo.
wait -n
exit 1
