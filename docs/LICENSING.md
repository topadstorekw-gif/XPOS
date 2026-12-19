# التراخيص وحماية الكود

## لماذا هذه التقنيات (Tech Stack)
| الجزء | الاختيار | السبب |
|---|---|---|
| اللغة والإطار | **PHP 8.3 + Laravel 12** | يعمل على OpenLiteSpeed مع LSAPI، وهو الأسرع لـ PHP، وبدون Reverse Proxy. نظام صلاحيات ناضج، وتطوير API سريع |
| قاعدة البيانات | **MySQL 8 / MariaDB** | مدمجة في aaPanel، مع نسخ احتياطي تلقائي |
| حماية الكود | **ionCube Encoder 13+** | يحوّل الكود إلى bytecode مشفر لا يُقرأ ولا يُعدَّل. الـ Loader مجاني ويُثبَّت بضغطة من aaPanel. أقوى وأكثر استقرارًا من بدائل JavaScript مثل Obfuscator وBytenode التي يمكن فكها |
| توقيع الترخيص | **Ed25519 (libsodium)** | مدمج في PHP. نسخة العميل تحمل المفتاح العام فقط، فلا يستطيع أحد تزوير رد الخادم |

## المعمارية
```
 ┌──────────────── نسخة العميل (مشفرة) ────────────────┐         ┌──── خادم التراخيص (عندنا) ────┐
 │ VerifyLicense middleware  ─┐                           │  HTTPS  │ POST /api/v1/licenses/verify   │
 │ SaleService::checkout()   ─┼─► LicenseService ─────────┼────────►│  ↳ يتحقق: المفتاح، النطاق،     │
 │ schedule: every 10 min    ─┘     │   ▲                 │         │    الحالة، الانتهاء، التثبيتات │
 │                                   ▼   │ verify Ed25519 │◄────────┤  ↳ يرد بـ payload موقّع       │
 │        storage/app/private/.license (مشفر)            │         │ Admin API: إصدار، تجديد، إيقاف │
 └───────────────────────────────────────────────────────┘         └────────────────────────────────┘
```

## سلوك التحقق
1. النظام يتصل بالخادم كل `XPOS_LICENSE_CHECK_INTERVAL` دقيقة (الافتراضي 15)، ومهمة الـ Cron تحدّثه في الخلفية.
2. الخادم يرد دائمًا بـ payload **موقّع** يحتوي:
   `status`، `plan`، `expires_at`، `max_branches`، `domain`، `valid_until`.
3. الرد يُحفظ مشفرًا. إذا انقطع الإنترنت يستمر النظام إلى وقت `valid_until`، وهي مدة يحددها الخادم (الافتراضي 120 دقيقة، وتُضبط بـ `LICENSE_GRACE_MINUTES`).
4. **الإيقاف من لوحتنا:** النظام يتوقف عند أول تحقق بعده، أي خلال `check_interval` كحد أقصى. أثناء الإيقاف يعيد النظام الفحص كل دقيقة، فإعادة التفعيل تظهر بسرعة.
5. **انتهاء الاشتراك الشهري:** النظام يتوقف تلقائيًا حتى بدون إنترنت، لأن `expires_at` و`valid_until` موقّعان.
6. **الأفرع:** إضافة فرع جديد مرفوضة إذا وصل العدد إلى `max_branches`.
7. **التثبيتات:** كل نسخة لها `instance_id`، والخادم يرفض أي تثبيت يزيد عن `max_instances`.

## طبقات الحماية ضد التلاعب
| الهجوم | الحماية |
|---|---|
| حذف الـ middleware من الملفات | `bootstrap/app.php` و`routes/` مشفرة. وحتى لو حُذف الـ middleware، يتحقق `SaleService` من الترخيص قبل كل بيع |
| تعطيل التحقق من `.env` | `LicenseKeys::ENCODED_BUILD = true` مثبّت في الكود المشفر، فإعداد `XPOS_LICENSE_ENFORCE` يُتجاهل |
| خادم تراخيص مزيف | الرد يجب أن يكون موقّعًا بالمفتاح الخاص، والمفتاح العام ورابط الخادم مثبّتان في الكود المشفر |
| تعديل ملف الكاش | التوقيع لا يطابق، فيُرفض الكاش |
| استبدال كلاس الترخيص عبر Composer classmap | حارس سلامة داخل `bootstrap/app.php` المشفر يتحقق من بصمة SHA-256 ومسار الملفات الحساسة، ويرد بـ 503 إذا تغيّر أي شيء |
| نسخ النظام لدومين آخر | النطاق موقّع ويُقارن بـ `APP_URL`، مع حد لعدد التثبيتات |

## بناء نسخة العميل
```bash
# على جهاز البناء (عليه ionCube Encoder)
scripts/build-encrypted.sh \
  --public-key "$(grep LICENSE_PUBLIC_KEY license-server/.env | cut -d= -f2-)" \
  --server-url "https://license.yourcompany.com" \
  --version 1.0.0 --php 8.3 --encoder /opt/ioncube/ioncube_encoder83
# الناتج: dist/xpos-1.0.0.zip + sha256
```
- `--no-encode` يبني نسخة تجريبية بدون تشفير، لاختبار خطوات البناء فقط. **لا تُسلَّم للعميل.**
- ionCube Encoder برنامج تجاري (ترخيص لمرة واحدة) من ioncube.com. على سيرفر العميل يكفي **ionCube Loader** المجاني.
- **بديل:** SourceGuardian يعمل بنفس الطريقة، واستبدال سطر `"$ENCODER"` في السكريبت يكفي.

## Admin API لخادم التراخيص
- **Base URL:** `https://license.yourcompany.com/api/v1`
- **المصادقة:** `POST /admin/login { email, password }`، ثم `Bearer token` في كل طلب.

| Method | Endpoint | الوصف |
|---|---|---|
| GET | `/admin/stats` | الإجمالي، الفعالة، الموقوفة، المنتهية، اللي تنتهي خلال 7 أيام |
| GET | `/admin/licenses?status=&plan=&search=&expiring_days=` | |
| POST | `/admin/licenses` | انظر الجسم تحت الجدول. يرجع `key` مثل `XPOS-ABCDE-...` |
| GET | `/admin/licenses/{id}` | مع التثبيتات وآخر 50 حدث |
| PUT | `/admin/licenses/{id}` | تعديل الحدود أو النطاق |
| POST | `/admin/licenses/{id}/renew` | `{ months? , expires_at? }`: التمديد من تاريخ الانتهاء الحالي |
| POST | `/admin/licenses/{id}/suspend` | `{ reason? }`: إيقاف فوري |
| POST | `/admin/licenses/{id}/activate` | إعادة التفعيل |
| DELETE | `/admin/licenses/{id}/activations/{activationId}` | تحرير مكان تثبيت، مثلًا عند نقل العميل لسيرفر جديد |
| POST | `/admin/licenses/{id}/activations/{activationId}/block` | حظر تثبيت معيّن أو فكّ حظره |
| DELETE | `/admin/licenses/{id}` | |

جسم `POST /admin/licenses`:
```json
{ "customer_name": "...", "domain": "shop.com", "plan": "monthly|yearly|lifetime",
  "months": 1, "max_branches": 3, "max_instances": 1, "price": 25, "customer_phone": "..." }
```

**نقطة التحقق** (تستدعيها نسخ العملاء): `POST /licenses/verify`
- الطلب: `{ license_key, domain, instance_id, app_version, branches_count }`
- الرد: `{ payload, signature }`
