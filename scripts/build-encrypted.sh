#!/usr/bin/env bash
# =============================================================================
#  XPOS — customer build: inject license keys + ionCube encoding + packaging
# =============================================================================
#  Usage:
#    scripts/build-encrypted.sh \
#        --public-key "BASE64_ED25519_PUBLIC_KEY" \
#        --server-url "https://license.yourcompany.com" \
#        [--version 1.0.0] [--php 8.3] [--encoder /path/to/ioncube_encoder83] [--no-encode]
#
#  Output: dist/xpos-<version>.zip  (upload to the customer server / aaPanel)
#
#  Requirements on the build machine:
#    - PHP 8.2+, composer, tar, zip, sha256sum
#    - ionCube Encoder (commercial, https://www.ioncube.com) unless --no-encode
#  Requirements on the customer server:
#    - ionCube Loader enabled for the PHP version (aaPanel → PHP → Install extensions → ionCube)
# =============================================================================
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
SRC="$ROOT/backend"
VERSION="1.0.0"
PHP_TARGET="8.3"
PUBLIC_KEY=""
SERVER_URL=""
ENCODER="${IONCUBE_ENCODER:-}"
ENCODE=1

while [[ $# -gt 0 ]]; do
  case "$1" in
    --public-key) PUBLIC_KEY="$2"; shift 2 ;;
    --server-url) SERVER_URL="$2"; shift 2 ;;
    --version)    VERSION="$2"; shift 2 ;;
    --php)        PHP_TARGET="$2"; shift 2 ;;
    --encoder)    ENCODER="$2"; shift 2 ;;
    --no-encode)  ENCODE=0; shift ;;
    *) echo "Unknown option: $1"; exit 1 ;;
  esac
done

[[ -z "$PUBLIC_KEY" ]] && { echo "ERROR: --public-key is required (php artisan license:keygen on the license server)"; exit 1; }
[[ -z "$SERVER_URL" ]] && { echo "ERROR: --server-url is required"; exit 1; }
php -r 'exit(strlen(base64_decode($argv[1], true) ?: "") === 32 ? 0 : 1);' "$PUBLIC_KEY" \
  || { echo "ERROR: public key must be a base64 Ed25519 key (32 bytes)"; exit 1; }

if [[ $ENCODE -eq 1 ]]; then
  ENCODER="${ENCODER:-ioncube_encoder${PHP_TARGET//./}}"
  command -v "$ENCODER" >/dev/null 2>&1 || [[ -x "$ENCODER" ]] \
    || { echo "ERROR: ionCube encoder not found ($ENCODER). Use --encoder PATH or --no-encode for a test build."; exit 1; }
fi

BUILD="$ROOT/build/xpos-$VERSION"
PLAIN="$ROOT/build/plain-$VERSION"
DIST="$ROOT/dist"
rm -rf "$BUILD" "$PLAIN"; mkdir -p "$PLAIN" "$DIST"

# copy_tree SRC DST [tar --exclude args...]
copy_tree() { local from="$1" to="$2"; shift 2; mkdir -p "$to"; tar -C "$from" "$@" -cf - . | tar -C "$to" -xf -; }

echo "==> 1/6 Copy sources"
copy_tree "$SRC" "$PLAIN" \
  --exclude "./.env" --exclude "./vendor" --exclude "./node_modules" --exclude "./tests" \
  --exclude "./phpunit.xml" --exclude "./.phpunit.result.cache" --exclude "./database/database.sqlite" \
  --exclude "./storage/logs/*.log" --exclude "./storage/framework/cache/data/*" --exclude "./storage/framework/sessions/*" \
  --exclude "./storage/framework/views/*.php" --exclude "./storage/app/private/.license" --exclude "./storage/app/private/.instance" \
  --exclude "./bootstrap/cache/*.php"

echo "==> 2/6 Bake license trust anchor (public key, server URL, enforcement)"
KEYS="$PLAIN/app/Services/License/LicenseKeys.php"
php -r '
  $f = $argv[1]; $s = file_get_contents($f);
  $s = str_replace("__XPOS_LICENSE_PUBLIC_KEY__", $argv[2], $s);
  $s = str_replace("ENCODED_BUILD = false", "ENCODED_BUILD = true", $s);
  $s = preg_replace("/SERVER_URL = \x27\x27/", "SERVER_URL = " . var_export($argv[3], true), $s);
  $s = str_replace("__XPOS_BUILD_SECRET__", bin2hex(random_bytes(32)), $s);
  file_put_contents($f, $s);
' "$KEYS" "$PUBLIC_KEY" "$SERVER_URL"
grep -q "ENCODED_BUILD = true" "$KEYS" || { echo "ERROR: failed to patch LicenseKeys.php"; exit 1; }

echo "==> 2b/6 Verify mandatory License Guard binding points (build fails if any was removed)"
php "$ROOT/scripts/verify-license-guard.php" --root="$PLAIN" --built

echo "==> 3/6 Install production dependencies"
( cd "$PLAIN" && composer install --no-dev --prefer-dist --optimize-autoloader --classmap-authoritative --no-interaction --quiet )
# Strip VCS metadata / docs that bloat the package when composer falls back to source installs
find "$PLAIN/vendor" -type d \( -name ".git" -o -name ".github" \) -prune -exec rm -rf {} +

echo "==> 4/6 Encode application code"
mkdir -p "$BUILD"
ENC_DIRS=(app routes config database)
if [[ $ENCODE -eq 1 ]]; then
  copy_tree "$PLAIN" "$BUILD" --exclude "./app" --exclude "./routes" --exclude "./config" --exclude "./database" --exclude "./bootstrap/app.php"
  for d in "${ENC_DIRS[@]}"; do
    "$ENCODER" --php "$PHP_TARGET" --encode "*.php" \
      --obfuscate locals --obfuscation-key "xpos-$VERSION-$(date +%s)" \
      --add-comment "XPOS $VERSION - Licensed software. Unauthorized modification is prohibited." \
      "$PLAIN/$d" -o "$BUILD/$d"
  done
else
  echo "    (--no-encode) copying plain files — TEST BUILD ONLY, do not ship"
  copy_tree "$PLAIN" "$BUILD" --exclude "./bootstrap/app.php"
fi

echo "==> 5/6 Integrity guard (hashes of ALL encoded app files + routes + config, checked on every boot)"
# The guard lives inside the encoded bootstrap/app.php. It refuses to boot (423 LICENSE_LOCKED, no data
# touched) if any protected file was changed/removed or if Composer's classmap was redirected to a fake class.
GUARD=$(php -r '
  $base = $argv[1];
  $files = [];
  $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$base/app", FilesystemIterator::SKIP_DOTS));
  foreach ($it as $f) { if ($f->getExtension() === "php") { $files[] = substr($f->getPathname(), strlen($base) + 1); } }
  foreach (["routes/api.php", "routes/console.php", "config/xpos.php", "config/permissions.php"] as $r) { $files[] = $r; }
  sort($files);
  $map = [];
  foreach ($files as $rel) {
    $class = null;
    if (str_starts_with($rel, "app/")) { $class = "App\\" . str_replace("/", "\\", substr($rel, 4, -4)); }
    $map[$rel] = [$class, hash_file("sha256", "$base/$rel")];
  }
  $export = var_export($map, true);
  echo "(static function () { \$b = dirname(__DIR__); \$m = $export; \$l = \\Composer\\Autoload\\ClassLoader::getRegisteredLoaders(); \$l = reset(\$l); foreach (\$m as \$r => [\$c, \$h]) { \$p = \$b.\"/\".\$r; \$f = (\$c && \$l) ? \$l->findFile(\$c) : false; if (! is_file(\$p) || hash_file(\"sha256\", \$p) !== \$h || (\$f && realpath(\$f) !== realpath(\$p))) { http_response_code(423); header(\"Content-Type: application/json\"); exit(json_encode([\"success\" => false, \"error_code\" => \"LICENSE_LOCKED\", \"reason\" => \"integrity_failed\", \"message\" => \"XPOS: system files were modified. Reinstall the official build.\"])); } } })();";
' "$BUILD")
php -r '
  $f = $argv[1]; $s = file_get_contents($f);
  $s = str_replace("/*__XPOS_INTEGRITY__*/", $argv[2], $s);
  file_put_contents($argv[3], $s);
' "$PLAIN/bootstrap/app.php" "$GUARD" "$PLAIN/bootstrap/app.guarded.php"
mkdir -p "$BUILD/bootstrap"
if [[ $ENCODE -eq 1 ]]; then
  "$ENCODER" --php "$PHP_TARGET" --obfuscate locals --obfuscation-key "xpos-$VERSION-b" \
    "$PLAIN/bootstrap/app.guarded.php" -o "$BUILD/bootstrap/app.php"
else
  cp "$PLAIN/bootstrap/app.guarded.php" "$BUILD/bootstrap/app.php"
fi
php -l "$BUILD/bootstrap/app.php" >/dev/null 2>&1 || [[ $ENCODE -eq 1 ]] || { echo "ERROR: guarded bootstrap has a syntax error"; exit 1; }

echo "==> 6/6 Package"
cp "$SRC/.env.example" "$BUILD/.env.example"
( cd "$ROOT/build" && rm -f "$DIST/xpos-$VERSION.zip" && zip -qr "$DIST/xpos-$VERSION.zip" "xpos-$VERSION" )
rm -rf "$PLAIN"
( cd "$DIST" && sha256sum "xpos-$VERSION.zip" > "xpos-$VERSION.zip.sha256" )

echo
echo "Build ready: dist/xpos-$VERSION.zip"
[[ $ENCODE -eq 0 ]] && echo "WARNING: this is an UNENCODED test build."
exit 0
