# تثبيت XPOS على aaPanel + OpenLiteSpeed

الملف: `xpos-<version>-install.zip`. فيه نظام الـ API وتطبيق الويب (الإدارة والكاشير) في موقع واحد.

## المتطلبات

| | المطلوب |
|---|---|
| السيرفر | Linux (Ubuntu 22/24 أو Debian 12 أو AlmaLinux 9) مع aaPanel |
| الموارد | 2 CPU، 2GB RAM، 10GB مساحة (الحد الأدنى) |
| خادم الويب | OpenLiteSpeed |
| PHP | 8.3 (أو 8.2 / 8.4) |
| قاعدة البيانات | MySQL 8 أو MariaDB 10.6+ |
| دومين | مع شهادة SSL (Let's Encrypt من aaPanel) |

**إضافات PHP المطلوبة:**
- `pdo_mysql`، `mbstring`، `openssl`، `intl`، `fileinfo`
- `sodium`، `zip`، `curl`، `tokenizer`، `xml`، `ctype`، `json`

**دوال PHP:** `proc_open` و`putenv` و`symlink` لازم تكون غير معطّلة.

ما يلزم Composer ولا Node على السيرفر، لأن الملف جاهز ومبني.

## خطوات التثبيت

### 1. تجهيز aaPanel
1. **App Store:** ثبّت OpenLiteSpeed وMySQL 8.0 (أو MariaDB 10.6+) وPHP 8.3.
2. **PHP 8.3 ← Setting ← Install extensions:** فعّل `fileinfo` و`intl` (الباقي يكون مفعّلاً غالباً).
3. **PHP 8.3 ← Setting ← Disabled functions:** احذف من القائمة `proc_open` و`putenv` و`symlink`.

### 2. الموقع وقاعدة البيانات
1. **Website ← Add site:**
   - الدومين مثل `pos.mystore.com`، ونسخة PHP 8.3.
   - في نفس النافذة أنشئ قاعدة بيانات بترميز `utf8mb4`، واحفظ الاسم والمستخدم وكلمة المرور.
2. افتح إعدادات الموقع:
   - **SSL:** فعّل Let's Encrypt، ثم **Force HTTPS**.

### 3. رفع الملف وتشغيل المثبّت
1. **Files:** ادخل مجلد الموقع `/www/wwwroot/pos.mystore.com`، واحذف الملفات الافتراضية فيه.
2. ارفع `xpos-<version>-install.zip` وفكّه، ثم انقل محتويات مجلد `xpos-<version>` إلى مجلد الموقع نفسه.
3. إعدادات الموقع ← **Site directory** ← **Running directory:** اختر `/public` واحفظ.
4. **Terminal** في aaPanel:
   ```bash
   cd /www/wwwroot/pos.mystore.com
   bash install.sh
   ```
   المثبّت يسأل عن: رابط الموقع، بيانات قاعدة البيانات، ومفتاح الترخيص.
   - **للتجربة:** اترك مفتاح الترخيص فارغاً.
   - **للتشغيل الفعلي:** أدخل المفتاح ورابط خادم التراخيص والمفتاح العام.

   بعدها ينفّذ تلقائياً:
   1. فحص المتطلبات والاتصال بالقاعدة.
   2. إنشاء ملف `.env`.
   3. إنشاء الجداول والصلاحيات.
   4. التهيئة.
   5. صلاحيات الملفات.
   6. إضافة مهمة Cron (النسخ الاحتياطي اليومي وتحديث الترخيص).

### 4. أول تشغيل
1. افتح `https://pos.mystore.com`. تظهر صفحة **تسجيل شركة جديدة**.
2. أدخل بيانات الشركة والفرع الرئيسي وحساب المالك.
3. ادخل بحساب المالك، ثم أنشئ الفروع والمستخدمين من **الفروع** و**المستخدمون والصلاحيات**.

### 5. اختياري: إرسال الواتساب
- تُرسل في الخلفية. من App Store ثبّت **Supervisor** وأضف:
  ```
  Name:    xpos-queue
  Run dir: /www/wwwroot/pos.mystore.com
  Command: php artisan queue:work --sleep=3 --tries=3 --max-time=3600
  User:    www
  ```
- إعدادات بوابة الواتساب في `.env` (`WHATSAPP_*`). بعد أي تعديل شغّل `php artisan config:cache`.

## التحديث لنسخة جديدة

### من داخل النظام (الطريقة المعتادة)
**الإعدادات ← تحديث النظام ← تحديث الآن** (للمالك فقط).
- يقرأ آخر نسخة منشورة في GitHub Releases لريبو XPOS.
- يأخذ نسخة احتياطية أولاً، ويتحقق من بصمة الملف (sha256).
- يستبدل ملفات النظام فقط. ملف `.env` ومجلد `storage/` والبيانات لا تتغير.
- بعدها يحدّث الجداول والكاش تلقائياً.

من الطرفية بنفس الطريقة: `php artisan xpos:update` (أو `--check` لعرض آخر نسخة فقط).

إذا ظهر «ملفات النظام غير قابلة للكتابة» نفّذ مرة واحدة داخل مجلد النظام: `chown -R www:www .`

للريبو الخاص: أضف `XPOS_UPDATE_TOKEN=<GitHub token>` في `.env`.

### يدوياً
1. خذ نسخة احتياطية من **الإعدادات ← النسخ الاحتياطي**.
2. فك الملف الجديد فوق القديم. لا تحذف `.env` ولا مجلد `storage/`.
3. شغّل `bash install.sh` مرة ثانية. يحتفظ بالإعدادات ويحدّث الجداول فقط.

## التحقق بعد التثبيت
```bash
curl -s https://pos.mystore.com/api/v1/license/status   # 200 = يعمل
php artisan xpos:backup && php artisan xpos:backup --verify
```
- مجموعة الفحص `API.md` و`docs/postman/XPOS-QA.postman_collection.json` (في المستودع) تغطي حالات 409 / 403 / 423 وتكرار الطلبات.
- مشاكل التشغيل وحلولها في `OPERATIONS_RUNBOOK.md`.
