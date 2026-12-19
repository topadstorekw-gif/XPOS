#!/usr/bin/env bash
# =============================================================================
#  Store page screenshots from a throw-away demo system (used by the release workflow).
#  Fresh SQLite database + demo data → Laravel API, web app (vite preview), Flutter web app
#  → scripts/showcase/capture.cjs → frontend/public/showcase/
#
#  Usage: scripts/showcase/run.sh [version]      (needs php, composer deps, node; flutter optional)
# =============================================================================
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
VERSION="${1:-dev}"
API_PORT="${API_PORT:-8000}"; WEB_PORT="${WEB_PORT:-4173}"; APP_PORT="${APP_PORT:-8090}"
DB="$ROOT/backend/database/showcase.sqlite"
PIDS=()
cleanup() { for p in "${PIDS[@]}"; do kill "$p" 2>/dev/null || true; done; rm -f "$DB"; }
trap cleanup EXIT

export DB_CONNECTION=sqlite DB_DATABASE="$DB" APP_ENV=local APP_DEBUG=false CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync \
  XPOS_LICENSE_ENFORCE=false XPOS_CORS_ORIGINS="http://127.0.0.1:$APP_PORT" XPOS_SEED_OWNER=true XPOS_SEED_DEMO=true \
  XPOS_OWNER_USERNAME=owner XPOS_OWNER_NAME="مالك المتجر" XPOS_OWNER_PASSWORD=Showcase@123 XPOS_RATE_LOGIN=1000

echo "==> demo API"
cd "$ROOT/backend"
[ -f .env ] || { cp .env.example .env; php artisan key:generate --quiet; }
rm -f "$DB"; touch "$DB"
php artisan config:clear --quiet
php artisan migrate:fresh --seed --force --quiet
# php -S directly: "artisan serve" would drop the DB_* variables above
(cd public && exec php -S "127.0.0.1:$API_PORT" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php >/dev/null 2>&1) & PIDS+=($!)

echo "==> web app"
cd "$ROOT/frontend"
[ -d node_modules ] || npm ci --no-audit --no-fund --silent
VITE_API_URL=/api/v1 npm run build --silent >/dev/null
VITE_DEV_API_PROXY="http://127.0.0.1:$API_PORT" npx vite preview --host 127.0.0.1 --port "$WEB_PORT" --strictPort >/dev/null 2>&1 & PIDS+=($!)

APP_URL=""
if command -v flutter >/dev/null 2>&1; then
  echo "==> Flutter app (web build)"
  cd "$ROOT/mobile"
  flutter pub get >/dev/null
  flutter build web --release --no-web-resources-cdn --dart-define=XPOS_URL="http://127.0.0.1:$API_PORT" >/dev/null
  python3 -m http.server "$APP_PORT" --bind 127.0.0.1 -d build/web >/dev/null 2>&1 & PIDS+=($!)
  APP_URL="http://127.0.0.1:$APP_PORT"
fi

cd "$ROOT/scripts/showcase"
if ! node -e "require('playwright')" 2>/dev/null; then
  echo "==> playwright"
  npm init -y >/dev/null && npm i --no-audit --no-fund --silent playwright@1
  npx playwright install --with-deps chromium >/dev/null
fi

for u in "http://127.0.0.1:$API_PORT/up" "http://127.0.0.1:$WEB_PORT/"; do
  for _ in $(seq 1 30); do curl -sf -o /dev/null "$u" && break; sleep 1; done
done

echo "==> screenshots"
WEB="http://127.0.0.1:$WEB_PORT" APP="$APP_URL" XPOS_USER=owner XPOS_PASS=Showcase@123 CASHIER_USER=cashier1 CASHIER_PASS=password123 \
  SEED_DEMO=1 VERSION="$VERSION" OUT="$ROOT/frontend/public/showcase" node capture.cjs
