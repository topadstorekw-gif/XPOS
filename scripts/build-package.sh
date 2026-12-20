#!/usr/bin/env bash
# =============================================================================
#  XPOS — install package (API + web app in one site) for aaPanel + OpenLiteSpeed
# =============================================================================
#  Usage:  scripts/build-package.sh [--version 1.0.0] [--dir xpos-1.0.0]
#          --dir: folder name inside the zip (default xpos-<version>)
#  Output: dist/xpos-<version>-install.zip (+ .sha256)
#
#  The package is ready to unzip on the server and run:  bash install.sh
#  It is NOT ionCube-encoded. For a protected customer build use build-encrypted.sh.
#
#  Build machine: PHP 8.2+, composer, Node 20+, npm, zip
# =============================================================================
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
VERSION="1.0.0"
DIRNAME=""
while [[ $# -gt 0 ]]; do
  case "$1" in
    --version) VERSION="$2"; shift 2 ;;
    --dir) DIRNAME="$2"; shift 2 ;;
    *) echo "Unknown option: $1"; exit 1 ;;
  esac
done

NAME="xpos-$VERSION"
OUT="$ROOT/build/package"
APP="$OUT/${DIRNAME:-$NAME}"
DIST="$ROOT/dist"
rm -rf "$OUT"
mkdir -p "$APP" "$DIST"

echo "==> 1/6 License Guard check"
php "$ROOT/scripts/verify-license-guard.php"

echo "==> 2/6 Build the web app"
# build id (in the JS + /version.json): open pages see a new release and refresh themselves
BUILD_ID="$VERSION-$(date -u +%Y%m%d%H%M%S)"
( cd "$ROOT/frontend" && npm ci --no-audit --no-fund --silent && VITE_API_URL=/api/v1 VITE_BUILD_ID="$BUILD_ID" XPOS_VERSION="$VERSION" npm run build --silent )

echo "==> 3/6 Copy the backend"
tar -C "$ROOT/backend" \
  --exclude "./.env" --exclude "./vendor" --exclude "./node_modules" --exclude "./tests" \
  --exclude "./phpunit.xml" --exclude "./.phpunit.result.cache" --exclude "./database/*.sqlite" \
  --exclude "./storage/logs/*" --exclude "./storage/framework/cache/data/*" --exclude "./storage/framework/sessions/*" \
  --exclude "./storage/framework/views/*" --exclude "./storage/framework/testing" --exclude "./storage/app/private/*" \
  --exclude "./storage/app/public/*" --exclude "./bootstrap/cache/*.php" --exclude "./public/storage" \
  -cf - . | tar -C "$APP" -xf -
mkdir -p "$APP/storage/app/private" "$APP/storage/app/public" "$APP/storage/logs" \
  "$APP/storage/framework/cache/data" "$APP/storage/framework/sessions" "$APP/storage/framework/views" "$APP/bootstrap/cache"

echo "==> 4/6 Production dependencies"
( cd "$APP" && composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --quiet )
find "$APP/vendor" -type d \( -name ".git" -o -name ".github" \) -prune -exec rm -rf {} +

echo "==> 5/6 Web app into public/ (same domain as the API: no CORS needed)"
( cd "$ROOT/frontend/dist" && tar --exclude "./.htaccess" -cf - . ) | tar -C "$APP/public" -xf -
cat > "$APP/public/.htaccess" <<'HTACCESS'
<IfModule mod_rewrite.c>
    <IfModule mod_negotiation.c>
        Options -MultiViews -Indexes
    </IfModule>

    RewriteEngine On

    # Uploaded files are data only: never run scripts from the storage link
    RewriteRule ^storage/.*\.(php[0-9]?|phtml|phar|pl|py|cgi|sh|htaccess)$ - [F,L,NC]

    # LiteSpeed cache (LSCache): never keep the page, its build version or the store manifest
    RewriteRule ^(index\.html|version\.json|showcase/showcase\.json)?$ - [E=Cache-Control:no-cache]

    # Handle Authorization Header
    RewriteCond %{HTTP:Authorization} .
    RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]

    # Real files (app assets, images) are served as they are
    RewriteCond %{REQUEST_FILENAME} -f
    RewriteRule ^ - [L]

    # API, public invoice links and storage go to Laravel
    RewriteRule ^(api|i|storage|up)(/.*)?$ index.php [L]

    # Everything else is a page of the web app
    RewriteRule ^ index.html [L]
</IfModule>

DirectoryIndex index.html index.php

# Cache rules (Apache / LiteSpeed Enterprise; OpenLiteSpeed: same rules in the vhost, see DEPLOYMENT-aaPanel.md)
<IfModule mod_headers.c>
    # the page, the build version and the store manifest: always checked with the server
    <FilesMatch "^(index\.html|version\.json|showcase\.json)$">
        Header set Cache-Control "no-cache, no-store, must-revalidate, max-age=0"
        Header unset ETag
    </FilesMatch>
    # content-hashed files (web app assets, store images): a new version is a new name
    <FilesMatch "(-[A-Za-z0-9_-]{8}\.(js|css)|\.[0-9a-f]{12}\.(jpg|jpeg|png|webp))$">
        Header set Cache-Control "public, max-age=31536000, immutable"
    </FilesMatch>
</IfModule>
HTACCESS

echo "==> 6/6 Installer + docs, then zip"
cp "$ROOT/scripts/install.sh" "$APP/install.sh"
chmod +x "$APP/install.sh"
cp "$ROOT/docs/INSTALL.md" "$APP/INSTALL.md"
cp "$ROOT/docs/OPERATIONS_RUNBOOK.md" "$APP/OPERATIONS_RUNBOOK.md"
cp "$ROOT/docs/API.md" "$APP/API.md"
echo "$VERSION" > "$APP/VERSION"
( cd "$OUT" && rm -f "$DIST/$NAME-install.zip" && zip -qr "$DIST/$NAME-install.zip" "${DIRNAME:-$NAME}" )
( cd "$DIST" && sha256sum "$NAME-install.zip" > "$NAME-install.zip.sha256" )
rm -rf "$OUT"

echo
echo "Package ready: dist/$NAME-install.zip ($(du -h "$DIST/$NAME-install.zip" | cut -f1))"
