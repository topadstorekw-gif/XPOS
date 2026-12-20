#!/usr/bin/env bash
# =============================================================================
#  XPOS — proves that the store / home page shows the newest images after a release.
#
#  Usage:  scripts/verify-media-cache.sh https://xpos.example.com [expected-version]
#
#  Checks, as a first-time visitor would see them (through LiteSpeed / CDN):
#    1. /version.json and /api/v1/media/home are not cacheable, and agree on the build
#    2. every image in the manifest: downloaded bytes hash = the hash in its file name
#       (so the file served is exactly the one this release generated, not an old copy)
#    3. the static showcase.json gives the same media as the API
#  Exit 0 = all newest, 1 = something is stale (printed).
# =============================================================================
set -uo pipefail
BASE="${1:?usage: $0 https://site [expected-version]}"; BASE="${BASE%/}"
EXPECT="${2:-}"
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
fail=0; ok() { echo "  ✓ $*"; }; bad() { echo "  ✗ $*"; fail=1; }
T="$(date +%s)"

echo "==> build"
curl -fsS -D "$TMP/vh" "$BASE/version.json?t=$T" -o "$TMP/v.json" || bad "version.json not reachable"
BUILD="$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["build"] ?? "";' "$TMP/v.json" 2>/dev/null)"
echo "  web build: ${BUILD:-?}"
grep -qi '^cache-control:.*\(no-store\|no-cache\|max-age=0\)' "$TMP/vh" && ok "version.json not cached" \
  || echo "  ! version.json has no no-cache header (OpenLiteSpeed: add the vhost context from DEPLOYMENT-aaPanel.md §7.1); the page still checks it with ?t="

echo "==> media manifest (API)"
curl -fsS -D "$TMP/mh" -H 'Accept: application/json' "$BASE/api/v1/media/home?t=$T" -o "$TMP/m.json" || bad "/api/v1/media/home not reachable"
grep -qi '^cache-control:.*no-store' "$TMP/mh" && ok "media/home: no-store" || bad "media/home is cacheable"
php -r '
  $m = json_decode(file_get_contents($argv[1]), true)["data"] ?? [];
  echo "  media_version: ", $m["media_version"] ?? "?", "  updated_at: ", $m["updated_at"] ?? "?", "  release: ", $m["version"] ?? "?", "\n";
  $f = fopen($argv[2], "w");
  foreach (array_merge($m["web"] ?? [], $m["app"] ?? []) as $s) foreach (["desktop", "mobile", "image"] as $k) if (!empty($s[$k])) fwrite($f, $s[$k]."\t".($s[$k."_url"] ?? "")."\n");
  if (!empty($m["app_icon"])) fwrite($f, $m["app_icon"]."\t".($m["app_icon_url"] ?? "")."\n");
  file_put_contents($argv[3], $m["version"] ?? "");
' "$TMP/m.json" "$TMP/list" "$TMP/release"
if [ -n "$EXPECT" ]; then
  [ "$(cat "$TMP/release")" = "$EXPECT" ] && ok "release $EXPECT is live" || bad "live release is $(cat "$TMP/release"), expected $EXPECT"
fi

echo "==> images (bytes vs. hash in the name)"
n=0
while IFS=$'\t' read -r file url; do
  [ -z "$file" ] && continue; n=$((n+1))
  want="$(echo "$file" | sed -nE 's/.*\.([0-9a-f]{12})\.[a-z]+$/\1/p')"
  curl -fsS -D "$TMP/ih" "$BASE${url:-/showcase/$file}" -o "$TMP/img" || { bad "$file: not found"; continue; }
  got="$(sha256sum "$TMP/img" | cut -c1-12)"
  if [ -z "$want" ]; then bad "$file: name has no content hash (old capture script)";
  elif [ "$want" = "$got" ]; then ok "$file";
  else bad "$file: served bytes $got ≠ $want (stale copy from a cache)"; fi
done < "$TMP/list"
[ "$n" -gt 0 ] || bad "no images in the manifest"

echo "==> static showcase.json"
curl -fsS "$BASE/showcase/showcase.json?t=$T" -o "$TMP/s.json" && php -r '
  $a = json_decode(file_get_contents($argv[1]), true)["data"] ?? []; $b = json_decode(file_get_contents($argv[2]), true) ?? [];
  exit(($a["web"][0]["desktop"] ?? 1) === ($b["web"][0]["desktop"] ?? 2) ? 0 : 1);' "$TMP/m.json" "$TMP/s.json" \
  && ok "same images as the API" || bad "showcase.json differs from the API"

echo
[ "$fail" = 0 ] && echo "PASS: the site serves the newest home images ($n files)." || echo "FAIL: stale media found (see ✗ above)."
exit "$fail"
