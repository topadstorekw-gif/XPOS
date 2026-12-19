#!/usr/bin/env bash
# =============================================================================
#  XPOS installer — run inside the unzipped package on the server:
#      bash install.sh
#  Safe to run again (update / repair): keeps .env, data and uploads.
#
#  Answers can be given as environment variables to skip the questions:
#    APP_URL DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD
#    XPOS_LICENSE_KEY XPOS_LICENSE_SERVER XPOS_LICENSE_PUBLIC_KEY   (all three, or none = trial)
#    PHP_BIN  WEB_USER (default www)  XPOS_CRON=yes|no
# =============================================================================
set -euo pipefail
cd "$(dirname "$0")"
DIR="$(pwd)"

red()   { printf '\033[1;31m%s\033[0m\n' "$*"; }
green() { printf '\033[1;32m%s\033[0m\n' "$*"; }
step()  { printf '\n\033[1;33m==> %s\033[0m\n' "$*"; }
ask()   { # ask VAR "question" "default"
  local var="$1" q="$2" def="${3:-}" val="${!1:-}"
  if [[ -z "$val" ]]; then
    if [[ -t 0 ]]; then read -r -p "$q${def:+ [$def]}: " val || true; fi
    val="${val:-$def}"
  fi
  printf -v "$var" '%s' "$val"
}
ask_secret() {
  local var="$1" q="$2" val="${!1:-}"
  if [[ -z "$val" && -t 0 ]]; then read -r -s -p "$q: " val || true; echo; fi
  printf -v "$var" '%s' "$val"
}

# ---------------------------------------------------------------- 1. PHP
step "1/7 فحص المتطلبات"
PHP="${PHP_BIN:-}"
if [[ -z "$PHP" ]]; then
  for p in php /www/server/php/84/bin/php /www/server/php/83/bin/php /www/server/php/82/bin/php; do
    if command -v "$p" >/dev/null 2>&1 && "$p" -r 'exit(PHP_VERSION_ID >= 80200 ? 0 : 1);' 2>/dev/null; then PHP="$p"; break; fi
  done
fi
[[ -n "$PHP" ]] || { red "PHP 8.2 أو أحدث غير موجود. ثبّت PHP 8.3 من aaPanel ← App Store، أو حدد المسار: PHP_BIN=/www/server/php/83/bin/php bash install.sh"; exit 1; }
echo "PHP: $PHP ($("$PHP" -r 'echo PHP_VERSION;'))"

MISSING=$("$PHP" -r '
  $need = ["pdo_mysql","mbstring","openssl","intl","fileinfo","sodium","zip","curl","tokenizer","xml","ctype","json"];
  echo implode(" ", array_filter($need, fn ($e) => ! extension_loaded($e)));')
[[ -z "$MISSING" ]] || { red "إضافات PHP ناقصة: $MISSING"; echo "aaPanel ← App Store ← PHP 8.3 ← Setting ← Install extensions"; exit 1; }
DISABLED=$("$PHP" -r 'echo implode(" ", array_intersect(["proc_open","putenv","symlink"], array_map("trim", explode(",", (string) ini_get("disable_functions")))));')
[[ -z "$DISABLED" ]] || { red "دوال معطّلة في PHP يجب تفعيلها: $DISABLED"; echo "aaPanel ← PHP 8.3 ← Setting ← Disabled functions"; exit 1; }
green "المتطلبات مكتملة"

# ---------------------------------------------------------------- 2. answers
step "2/7 الإعدادات"
FRESH=1
if [[ -f .env ]] && grep -q '^APP_KEY=base64:' .env; then
  FRESH=0
  echo "ملف .env موجود: سيتم الاحتفاظ به (تحديث / إصلاح)."
else
  ask APP_URL "رابط الموقع (مثال https://pos.mystore.com)" ""
  APP_URL="${APP_URL%/}"
  [[ "$APP_URL" =~ ^https?:// ]] || { red "الرابط يجب أن يبدأ بـ https://"; exit 1; }
  ask DB_HOST "خادم قاعدة البيانات" "127.0.0.1"
  ask DB_PORT "المنفذ" "3306"
  ask DB_DATABASE "اسم قاعدة البيانات" "xpos"
  ask DB_USERNAME "مستخدم قاعدة البيانات" "$DB_DATABASE"
  ask_secret DB_PASSWORD "كلمة مرور قاعدة البيانات"

  echo
  echo "الترخيص: اترك الحقول فارغة للتشغيل التجريبي (بدون خادم تراخيص)."
  ask XPOS_LICENSE_KEY "مفتاح الترخيص XPOS-..." ""
  if [[ -n "$XPOS_LICENSE_KEY" ]]; then
    ask XPOS_LICENSE_SERVER "رابط خادم التراخيص" ""
    ask XPOS_LICENSE_PUBLIC_KEY "المفتاح العام لخادم التراخيص (base64)" ""
    [[ -n "$XPOS_LICENSE_SERVER" && -n "$XPOS_LICENSE_PUBLIC_KEY" ]] || { red "مع مفتاح الترخيص يلزم رابط الخادم والمفتاح العام"; exit 1; }
  fi
fi

# ---------------------------------------------------------------- 3. database check
step "3/7 الاتصال بقاعدة البيانات"
if [[ $FRESH -eq 1 ]]; then
  DB_HOST="$DB_HOST" DB_PORT="$DB_PORT" DB_DATABASE="$DB_DATABASE" DB_USERNAME="$DB_USERNAME" DB_PASSWORD="$DB_PASSWORD" "$PHP" -r '
    try {
      $pdo = new PDO(sprintf("mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4", getenv("DB_HOST"), getenv("DB_PORT"), getenv("DB_DATABASE")), getenv("DB_USERNAME"), getenv("DB_PASSWORD"));
      $v = $pdo->query("select version()")->fetchColumn();
      echo "MySQL/MariaDB $v\n";
    } catch (Throwable $e) { fwrite(STDERR, $e->getMessage()."\n"); exit(1); }' \
    || { red "تعذر الاتصال. أنشئ القاعدة والمستخدم من aaPanel ← Databases، وتأكد من البيانات."; exit 1; }
fi
green "تم"

# ---------------------------------------------------------------- 4. .env
step "4/7 ملف الإعدادات .env"
if [[ $FRESH -eq 1 ]]; then
  cp .env.example .env
  TRIAL=true; [[ -n "$XPOS_LICENSE_KEY" ]] && TRIAL=false
  APP_URL="$APP_URL" DB_HOST="$DB_HOST" DB_PORT="$DB_PORT" DB_DATABASE="$DB_DATABASE" DB_USERNAME="$DB_USERNAME" DB_PASSWORD="$DB_PASSWORD" \
  LKEY="$XPOS_LICENSE_KEY" LSERVER="${XPOS_LICENSE_SERVER:-}" LPUB="${XPOS_LICENSE_PUBLIC_KEY:-}" TRIAL="$TRIAL" "$PHP" -r '
    $set = [
      "APP_URL" => getenv("APP_URL"), "XPOS_INVOICE_PUBLIC_URL" => getenv("APP_URL")."/i",
      "SESSION_SECURE_COOKIE" => str_starts_with(getenv("APP_URL"), "https://") ? "true" : "false",
      "DB_CONNECTION" => "mysql", "DB_HOST" => getenv("DB_HOST"), "DB_PORT" => getenv("DB_PORT"),
      "DB_DATABASE" => getenv("DB_DATABASE"), "DB_USERNAME" => getenv("DB_USERNAME"), "DB_PASSWORD" => getenv("DB_PASSWORD"),
      "XPOS_LICENSE_KEY" => getenv("LKEY"), "XPOS_LICENSE_SERVER" => getenv("LSERVER"), "XPOS_LICENSE_PUBLIC_KEY" => getenv("LPUB"),
      "XPOS_LICENSE_ENFORCE" => getenv("TRIAL") === "true" ? "false" : "true",
    ];
    $env = file_get_contents(".env");
    foreach ($set as $k => $v) {
      $v = (string) $v;
      $q = $v === "" || preg_match("/^[A-Za-z0-9_.:\/@+=-]+$/", $v) ? $v : "\"".addcslashes($v, "\"\\\$")."\"";
      $line = "$k=$q";
      $env = preg_match("/^".preg_quote($k, "/")."=.*$/m", $env)
        ? preg_replace_callback("/^".preg_quote($k, "/")."=.*$/m", fn () => $line, $env)
        : rtrim($env)."\n$line\n";
    }
    file_put_contents(".env", $env);'
  chmod 640 .env
  "$PHP" artisan key:generate --force --no-interaction >/dev/null
  [[ "$TRIAL" == "true" ]] && echo "وضع تجريبي: التحقق من الترخيص متوقف. لتفعيله لاحقاً عدّل XPOS_LICENSE_* في .env."
fi
green "تم"

# ---------------------------------------------------------------- 5. database
step "5/7 إنشاء الجداول والصلاحيات"
"$PHP" artisan config:clear --no-interaction >/dev/null
"$PHP" artisan migrate --force --no-interaction
"$PHP" artisan db:seed --force --no-interaction   # roles + permissions only
[[ -L public/storage ]] || "$PHP" artisan storage:link --no-interaction >/dev/null
green "تم"

# ---------------------------------------------------------------- 6. cache + permissions
step "6/7 التهيئة والصلاحيات على الملفات"
"$PHP" artisan config:cache --no-interaction >/dev/null
"$PHP" artisan route:cache --no-interaction >/dev/null
"$PHP" artisan view:cache --no-interaction >/dev/null
WEB_USER="${WEB_USER:-www}"
if id "$WEB_USER" >/dev/null 2>&1; then
  # aaPanel locks public/.user.ini (chattr +i): skip what cannot change, never stop the install for it
  chown -R "$WEB_USER:$WEB_USER" "$DIR" 2>/dev/null || true
fi
chmod -R ug+rwX storage bootstrap/cache
green "تم"

# ---------------------------------------------------------------- 7. cron
step "7/7 المهام المجدولة (النسخ الاحتياطي اليومي وتحديث الترخيص)"
CRON_LINE="* * * * * cd $DIR && $PHP artisan schedule:run >> /dev/null 2>&1"
CRON_USER="$WEB_USER"; id "$CRON_USER" >/dev/null 2>&1 || CRON_USER="$(id -un)"
if command -v crontab >/dev/null 2>&1; then
  if crontab -u "$CRON_USER" -l 2>/dev/null | grep -qF "$DIR && "; then
    echo "موجودة مسبقاً."
  else
    ans="${XPOS_CRON:-}"; [[ -z "$ans" && -t 0 ]] && read -r -p "إضافة المهمة تلقائياً للمستخدم $CRON_USER؟ [Y/n]: " ans
    if [[ "${ans:-y}" =~ ^([Yy]|yes)$ ]]; then
      ( crontab -u "$CRON_USER" -l 2>/dev/null || true; echo "$CRON_LINE" ) | crontab -u "$CRON_USER" -
      echo "تمت الإضافة."
    else
      echo "أضفها يدوياً من aaPanel ← Cron (كل دقيقة):"; echo "  $CRON_LINE"
    fi
  fi
else
  echo "أضفها من aaPanel ← Cron (كل دقيقة):"; echo "  $CRON_LINE"
fi

echo
green "=============================================="
green " تم التثبيت"
green "=============================================="
URL=$(grep '^APP_URL=' .env | cut -d= -f2- | tr -d '"')
echo "افتح: $URL"
echo "أول مرة تظهر صفحة «تسجيل شركة جديدة» لإنشاء الشركة وحساب المالك."
echo "دليل التشغيل: OPERATIONS_RUNBOOK.md"
