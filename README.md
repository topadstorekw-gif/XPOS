# XPOS — نظام نقاط البيع (API-First)

نظام نقاط بيع متعدد الأفرع، مع تتبع الـ IMEI والذمم المالية ونظام تراخيص تجاري. تطبيق واحد للإدارة والكاشير (ويب وجوال)، ويظهر لكل مستخدم ما تسمح به صلاحياته.

> **ابدأ من [HANDOFF.md](HANDOFF.md):** ملف المشروع الكامل، وفيه القواعد وكل الأقسام المنفّذة وطريقة الرفع والتحديث والـ IPA والمعلّق.

> **الحالة:** النظام كامل ويعمل على موقع حي: الـ API، والويب، وتطبيق الجوال، والتحديث من داخل النظام.

## هيكل المشروع
```
XPOS/
├── backend/                  نسخة العميل (Laravel 12 API)
│   ├── app/
│   │   ├── Http/Controllers/Api/V1/   نقاط الـ API (Auth, Home, Sales, Purchases, Repairs, Stocktakes...)
│   │   ├── Http/Middleware/           VerifyLicense, EnsurePermission, EnsureUserIsActive, ForceJson
│   │   ├── Services/                  منطق العمل:
│   │   │   ├── SaleService            البيع، الدفع المتعدد والجزئي والآجل، التعديل، الإلغاء
│   │   │   ├── PurchaseService        المشتريات، IMEI، متوسط التكلفة
│   │   │   ├── InventoryService       الحركة المخزنية والمتوسط المتحرك
│   │   │   ├── ImeiService            تتبع الأجهزة والسجل الكامل
│   │   │   ├── StockTransferService   النقل بين الأفرع (إرسال، استلام، رفض)
│   │   │   ├── CustomerAccountService الذمم، كشف الحساب، سندات القبض
│   │   │   ├── CashSessionService     الصندوق والورديات
│   │   │   ├── ReportService          الأرباح، رأس المال، طرق الدفع، المخزون
│   │   │   ├── WhatsApp/              بوابات الواتساب (webhook / UltraMsg / Meta / log)
│   │   │   └── License/               التحقق من الترخيص (Ed25519 + كاش مشفر)
│   │   └── Models/
│   ├── config/permissions.php         كتالوج الصلاحيات والأدوار
│   ├── config/xpos.php                إعدادات النظام
│   ├── database/migrations/           مخطط قاعدة البيانات كامل
│   └── tests/Feature/                 اختبارات دورة العمل والترخيص
├── frontend/                 التطبيق (React + Vite + TypeScript) — تطبيق واحد للإدارة والكاشير
│   └── src/
│       ├── api/          client.ts (fetch + أخطاء موحّدة)، auth.ts، setup.ts
│       ├── auth/         حفظ الجلسة (token + الصلاحيات)
│       ├── components/   ui/ (Button, TextField, PasswordField, SelectField, CurrencyPicker, Alert) + layout/
│       ├── data/         العملات والمناطق الزمنية
│       ├── pages/        صفحة لكل قسم (القائمة في HANDOFF.md)
│       ├── i18n/         العربي والإنجليزي
│       ├── lib/          الأقسام، الأيقونات، الوضع الليلي، الربط مع تطبيق الجوال
│       ├── styles/       theme.css (ألوان النهاري والليلي والخط)، وملف لكل قسم
│       ├── types/        أنواع الـ API
│       └── validation/   قواعد التحقق لكل نموذج
├── mobile/                   تطبيق الجوال (Flutter)
├── license-server/           خادم التراخيص المركزي (خاص بنا، لا يُسلَّم للعميل)
├── scripts/build-encrypted.sh  بناء نسخة العميل المشفرة بـ ionCube
└── docs/
    ├── API.md                  توثيق كامل لنقاط الاتصال
    ├── DATABASE.md             مخطط قاعدة البيانات
    ├── LICENSING.md            التراخيص والحماية
    └── DEPLOYMENT-aaPanel.md   النشر على aaPanel + OpenLiteSpeed
```

## التقنيات المستخدمة
- **Backend:** PHP 8.3 + Laravel 12 + Sanctum (Bearer tokens)
- **قاعدة البيانات:** MySQL 8 / MariaDB 10.6+
- **السيرفر:** aaPanel + OpenLiteSpeed (LSAPI)
- **الحماية:** ionCube Encoder، توقيع Ed25519، حارس سلامة الملفات
- **سبب الاختيار:** انظر [docs/LICENSING.md](docs/LICENSING.md)

## التثبيت على السيرفر
ملف تثبيت جاهز (API + تطبيق الويب في موقع واحد): `scripts/build-package.sh` ينتج `dist/xpos-<version>-install.zip`.
خطوات التثبيت والمتطلبات في [docs/INSTALL.md](docs/INSTALL.md)، ودليل التشغيل في [docs/OPERATIONS_RUNBOOK.md](docs/OPERATIONS_RUNBOOK.md).

## التشغيل محليًا
```bash
cd backend
composer install
cp .env.example .env            # للتطوير: DB_CONNECTION=sqlite و XPOS_LICENSE_ENFORCE=false
php artisan key:generate
php artisan migrate --seed      # XPOS_SEED_DEMO=true لبيانات تجريبية
php artisan serve
php artisan test

cd ../license-server
composer install && cp .env.example .env && php artisan key:generate
php artisan migrate && php artisan license:keygen && php artisan admin:create you@company.com
php artisan test
```

**التطبيق:**
```bash
cd frontend && npm install && npm run dev   # http://localhost:5173 (يحوّل /api إلى backend على :8000)
```
أول تشغيل يفتح صفحة **تسجيل شركة جديدة** لإنشاء الشركة وحساب المالك.
(للتطوير فقط: `XPOS_SEED_OWNER=true` ينشئ حساب `owner` / `ChangeMe@123` عند `db:seed`.)

## أهم المميزات
- **الأفرع:** مخزون وصندوق وتقارير مستقلة لكل فرع، ونقل مخزون بحالات (قيد الإرسال، تم الاستلام، مرفوض).
- **الـ IMEI:** إدخال عند الشراء، ومسح عند البيع، وسجل كامل (شراء، نقل، بيع، عميل).
- **الدفع:** كاش، كي نت، تحويل، ومض، رابط دفع، مختلط، آجل، جزئي، مع حساب الباقي للعميل والحد الائتماني.
- **الذمم:** كشف حساب، وسندات قبض توزَّع على الفواتير الأقدم، وفلترة العملاء المدينين والمسددين.
- **الصلاحيات:** 6 أدوار، واستثناءات لكل مستخدم. الحذف والتعديل وتعديل المخزون ممنوعة على الكاشير في كل الأحوال.
- **التقارير:** الأرباح وتكلفة البضاعة المباعة (COGS)، رأس المال بسعر الشراء وسعر البيع، طرق الدفع، حركة المخزون والـ IMEI.
- **الأقسام الأخرى:** المستعمل، الصيانة وقطع الغيار، الجرد، المرتجعات والكفالة، الورديات، سجل الرقابة.
- **الواتساب:** إرسال تلقائي عبر Queue، مع رابط عام للفاتورة.
- **التراخيص:** شهري أو دائم، وإيقاف فوري، وعمل بدون إنترنت لفترة محددة، وتشفير الكود.

## التوثيق
- [توثيق الـ API](docs/API.md)
- [قاعدة البيانات](docs/DATABASE.md)
- [التراخيص والحماية](docs/LICENSING.md)
- [النشر على aaPanel](docs/DEPLOYMENT-aaPanel.md)
