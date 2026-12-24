#!/usr/bin/env bash
# Demo system for scripts/qa/audit.cjs: fresh SQLite database + demo data, API on :8000, web app on :4173. Ctrl+C stops both.
# Logins: owner / Showcase@123, cashier1 / password123 (demo only)
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
export DB_CONNECTION=sqlite DB_DATABASE="${DB:-$ROOT/backend/database/qa.sqlite}" APP_ENV=local CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync \
  XPOS_LICENSE_ENFORCE=false XPOS_RATE_LOGIN=1000 XPOS_CORS_ORIGINS=http://127.0.0.1:8090 \
  XPOS_SEED_OWNER=true XPOS_SEED_DEMO=true XPOS_OWNER_USERNAME=owner XPOS_OWNER_PASSWORD=Showcase@123
cd "$ROOT/backend"
[ -d vendor ] || composer install --no-interaction --quiet
[ -f .env ] || { cp .env.example .env; php artisan key:generate --quiet; }
rm -f "$DB_DATABASE"; touch "$DB_DATABASE"
php artisan config:clear --quiet
php artisan migrate:fresh --seed --force --quiet
(cd public && exec php -S 127.0.0.1:8000 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php >/dev/null 2>&1) & API=$!
trap 'kill $API 2>/dev/null; rm -f "$DB_DATABASE"' EXIT
cd "$ROOT/frontend"
[ -d node_modules ] || npm ci --no-audit --no-fund --silent
VITE_DEV_API_PROXY=http://127.0.0.1:8000 npx vite --host 127.0.0.1 --port 4173 --strictPort
