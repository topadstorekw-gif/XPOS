# النشر على aaPanel + OpenLiteSpeed

هذه الخطوات تنطبق على الطرفين:
- **نسخة العميل** (`backend`)
- **خادم التراخيص** (`license-server`): خاص بنا فقط، ونسوي له موقعًا منفصلًا على دومين مثل `license.yourcompany.com`.

## 1. تجهيز السيرفر من aaPanel
1. **App Store:** ثبّت **OpenLiteSpeed** و**MySQL 8.0** (أو MariaDB 10.6+) و**PHP 8.3** (أو 8.2).
2. **إضافات PHP** (App Store ← PHP 8.3 ← Setting ← Install extensions):
   - مطلوبة: `fileinfo`، `opcache`، `redis` (اختياري)، `intl`.
   - **ionCube Loader:** مطلوب لنسخة العميل المشفرة.
   - تأكد أن `sodium`، `pdo_mysql`، `mbstring`، `openssl`، `bcmath` مفعّلة.
3. **Disabled functions** (PHP ← Setting ← Disabled functions): احذف من القائمة `proc_open` و`putenv` و`symlink`.
4. **Composer:** من App Store، أو بالأمر:
   ```bash
   curl -sS https://getcomposer.org/installer | php && mv composer.phar /usr/local/bin/composer
   ```

## 2. إنشاء الموقع
1. **Website ← Add site:** الدومين مثل `pos.customer.com`، ونسخة PHP 8.3.
2. **Database ← Add database:** اسم القاعدة `xpos`، مع مستخدم وكلمة مرور قوية، والترميز `utf8mb4`.
3. افتح إعدادات الموقع وعدّل التالي:
   - **Site directory:** المسار مثل `/www/wwwroot/pos.customer.com`.
   - **Running directory:** اختر `/public`.
   - **SSL:** فعّل Let's Encrypt ثم Force HTTPS.
   - **Rewrite:** اختر `laravel5`. ملف `public/.htaccess` يشتغل مع OpenLiteSpeed مباشرة.

## 3. رفع الملفات
**نسخة العميل (مشفرة):** ارفع `dist/xpos-<version>.zip` وفكّه داخل مجلد الموقع.

**نسخة التطوير أو خادم التراخيص (من GitHub):**
```bash
cd /www/wwwroot/pos.customer.com
git clone https://github.com/<org>/XPOS.git .   # أو license-server فقط
cd backend          # أو license-server
composer install --no-dev --optimize-autoloader
```
> عند الاستنساخ من GitHub، اجعل **Running directory** يساوي `/backend/public`، أو `/license-server/public` لخادم التراخيص.

## 4. الإعداد
```bash
cp .env.example .env
nano .env                    # DB_*, APP_URL, XPOS_LICENSE_KEY, XPOS_LICENSE_SERVER ...
php artisan key:generate
php artisan migrate --force
php artisan db:seed --force  # الأدوار والصلاحيات فقط — الشركة والمالك تُسجَّل من شاشة "تسجيل شركة جديدة" في التطبيق
php artisan storage:link
php artisan config:cache && php artisan route:cache
chown -R www:www storage bootstrap/cache
chmod -R 775 storage bootstrap/cache
```

**خادم التراخيص فقط:**
```bash
php artisan license:keygen        # يطبع المفتاح العام PUBLIC KEY: احتفظ به لبناء نسخ العملاء
php artisan admin:create admin@yourcompany.com --name="XPOS Admin"
```

## 4.1 التطبيق (الواجهة)
```bash
cd frontend
npm ci && npm run build          # الناتج: frontend/dist
```
- أنشئ موقعاً منفصلاً في aaPanel مثل `app.customer.com`، واجعل مجلده `frontend/dist` مع SSL.
- قبل البناء ضع في `frontend/.env`:
  ```
  VITE_API_URL=https://pos.customer.com/api/v1
  ```
- ملف `.htaccess` داخل `dist` يحوّل كل المسارات إلى `index.html`.
- الـ API يسمح بطلبات من دومين آخر (CORS) على `api/*` افتراضياً.
- أول فتح للتطبيق على نظام جديد يحوّل تلقائياً لصفحة **تسجيل شركة جديدة**.

## 5. المهام المجدولة والطوابير (Cron + Queue)

**Cron** (aaPanel ← Cron ← Add task ← Shell script ← كل دقيقة):
```bash
cd /www/wwwroot/pos.customer.com && php artisan schedule:run >> /dev/null 2>&1
```
- في نسخة العميل: يحدّث الترخيص كل 10 دقائق في الخلفية.
- في خادم التراخيص: ينهي الاشتراكات المنتهية كل ساعة.

**Queue** لرسائل الواتساب: من App Store ثبّت **Supervisor** وأضف Daemon:
```
Name:    xpos-queue
Run dir: /www/wwwroot/pos.customer.com
Command: php artisan queue:work --sleep=3 --tries=3 --max-time=3600
User:    www
```

## 6. التحقق
```bash
php artisan xpos:license --refresh    # يجب أن يظهر valid = yes
curl https://pos.customer.com/api/v1/license/status
```

## 7. التحديث
- **نسخة مشفرة:** ارفع الـ zip الجديد فوق القديم، مع الاحتفاظ بملف `.env` ومجلد `storage/`.
- **من Git:** `git pull`.

بعدها شغّل:
```bash
php artisan migrate --force && php artisan config:cache && php artisan route:cache && php artisan queue:restart
```

## 7.1 الكاش وصور الواجهة الرئيسية
كل إصدار يغيّر روابط الصور نفسها، فلا تبقى نسخة قديمة في المتصفح أو التطبيق أو LiteSpeed أو الـ CDN:
- **أسماء الصور فيها بصمة محتواها:** مثل `web/pos-d.3f9a1c2b7e10.jpg`. وكل رابط يحمل أيضاً `?v=<media_version>`.
- **`GET /api/v1/media/home`** يرجع `media_version` و`updated_at` و`build` وروابط الصور، ولا يُخزَّن أبداً (`no-store`).
- **`/version.json`** يحمل رقم بناء الويب:
  - الصفحة المفتوحة على نسخة أقدم تحدّث نفسها تلقائياً في المتجر وشاشة الدخول والتطبيقات.
  - في باقي الشاشات يظهر شريط «تحديث الآن».
  - وتُمسح أي Service Worker أو Cache Storage قديمة.
- **عند «إنهاء التحديث» أو زر «تحديث صور الواجهة»** في الإعدادات → النظام:
  - يتغيّر `media_version`.
  - يُرسل `X-LiteSpeed-Purge: *` لمسح كاش LiteSpeed.
  - يُمسح كاش Cloudflare إذا ضُبط `XPOS_CDN_CLOUDFLARE_ZONE` و`XPOS_CDN_CLOUDFLARE_TOKEN` في `.env`.
- **التطبيق (Flutter):** عند تغيّر `media_version` أو `build`، يمسح كاش الصور وكاش الـ WebView.

**OpenLiteSpeed:** لا يقرأ تعليمات `Header` من `.htaccess`. لذلك أضف من aaPanel ← الموقع ← **Config** هذين الـ context:
```
context exp:^/(index\.html|version\.json|showcase/showcase\.json)?$ {
  location                $DOC_ROOT/$0
  allowBrowse             1
  extraHeaders            Cache-Control: no-cache, no-store, must-revalidate, max-age=0
}
context exp:\.[0-9a-f]{12}\.(jpg|jpeg|png|webp)$ {
  allowBrowse             1
  extraHeaders            Cache-Control: public, max-age=31536000, immutable
}
```
بدون هذه الإضافة يبقى التحديث صحيحاً، لأن الصفحة تطلب الملفين برابط فريد في كل مرة. هذه الإضافة لتسريع التحميل فقط.

**التحقق بعد كل نشر:**
```bash
bash scripts/verify-media-cache.sh https://xpos.example.com 1.0.15
```
- يقارن بصمة كل صورة كما يستلمها الزائر من الموقع (عبر الكاش/الـ CDN) بالبصمة الموجودة في اسمها.
- يتأكد أن `media/home` و`version.json` غير مخزّنين في الكاش، وأن الإصدار المنشور هو المتوقع.
- النتيجة `PASS` تعني أن الصور المعروضة هي الأحدث فعلاً.
- وفي ذيل صفحة المتجر يظهر وقت آخر تحديث للصور ورقم `media_version`.
