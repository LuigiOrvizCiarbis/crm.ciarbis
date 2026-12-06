#!/usr/bin/env bash
# Hace que la app tome el .env actual: recrea los contenedores cuyo entorno
# cambió, regenera la caché de config y reinicia los workers.
# Lo usan el deploy y ops/prod-env.sh. Corre en el VPS.
set -euo pipefail
cd "$(dirname "$0")/.."

compose() { docker compose -f docker-compose.prod.yml "$@"; }

compose up -d
# -u www-data: como root deja archivos en storage que apache después no puede escribir
compose exec -T -u www-data app php artisan config:cache
compose exec -T -u www-data app php artisan queue:restart || true
