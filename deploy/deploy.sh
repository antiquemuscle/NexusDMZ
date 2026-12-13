#!/bin/bash
# Runs on the server after the code is in place (deploy/push.sh from a
# workstation, until the server pulls from GitHub itself): dependencies,
# migrations, caches, then the long-running workers restart on the new code.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
C="$ROOT/deploy/compose"
cd "$ROOT"
"$C" build -q dmz_php
"$C" up -d
"$C" exec -T dmz_php composer install --no-dev --optimize-autoloader --no-interaction -q
"$C" exec -T dmz_php chown -R www-data:www-data storage bootstrap/cache
"$C" exec -T --user www-data dmz_php php artisan migrate --force
"$C" exec -T --user www-data dmz_php php artisan optimize
"$C" restart dmz_queue dmz_scheduler dmz_php
"$C" ps --format 'table {{.Service}}\t{{.Status}}'
PORT="$(grep -E '^DMZ_HTTP_PORT=' .env | cut -d= -f2 || true)"
for i in 1 2 3 4 5; do
  if curl -fsS "http://127.0.0.1:${PORT:-8090}/up" -o /dev/null; then echo "Health check: ok"; exit 0; fi
  sleep 2
done
echo "Health check: FAILED" >&2; exit 1
