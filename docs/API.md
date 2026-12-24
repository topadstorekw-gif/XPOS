# XPOS API v1 — دليل المطوّر

هذا الدليل لمطوري **تطبيق الكاشير** و**تطبيق إدارة المتجر**.

- **Base URL:** `https://pos.example.com/api/v1`
- **الترويسات (Headers):**
  ```
  Accept: application/json
  Authorization: Bearer {token}
  ```
- **التاريخ:** صيغة `Y-m-d`.
- **المبالغ:** أرقام بثلاث خانات عشرية (KWD).

## 1. شكل الاستجابة

نجاح:
```json
{ "success": true, "message": "تم الإنشاء بنجاح", "data": { } }
```

قائمة مقسمة على صفحات (`?page=2&per_page=50`، والحد الأقصى 200):
```json
{ "success": true, "data": [ ], "meta": { "current_page": 1, "per_page": 25, "total": 120, "last_page": 5 } }
```

خطأ:
```json
{ "success": false, "error_code": "insufficient_stock", "message": "الكمية غير كافية...", "context": { } }
```

| HTTP | المعنى | ماذا يفعل التطبيق |
|---|---|---|
| 401 | `unauthenticated` | تسجيل الدخول من جديد |
| 423 | `LICENSE_LOCKED` | قفل كامل: الترخيص منتهٍ/موقوف/نطاق خاطئ/وحدة غير مرخصة/تلاعب. السبب في `reason` (`license_expired`، `license_suspended`، `license_domain`، `license_unverified`، `module_not_licensed`، `context_missing`، `context_invalid`، `integrity_failed`). اعرض شاشة الإيقاف. البيانات لا تُحذف أبدًا |
| 403 | `forbidden` / `branch_forbidden` | لا توجد صلاحية |
| 404 | `not_found` | العنصر غير موجود |
| 422 | `validation_error` (مع `errors`) أو خطأ منطقي (`error_code`) | اعرض الرسالة للمستخدم |
| 503 | `integrity_failed` | ملفات النظام عُدِّلت |

### أكواد الأخطاء الشائعة
- `insufficient_stock`: الكمية غير كافية
- `imei_unavailable` / `imei_not_found` / `imei_required` / `imei_exists`: مشاكل الـ IMEI
- `cash_session_required`: يجب فتح الصندوق أولًا
- `customer_required`: البيع الآجل يحتاج عميلًا
- `credit_limit_exceeded`: تجاوز الحد الائتماني للعميل
- `discount_limit` / `below_min_price`: الخصم أو السعر خارج المسموح
- `license_missing` / `license_suspended` / `license_expired` / `license_unverified` / `license_domain` / `license_branch_limit`: مشاكل الترخيص

### نطاق الفرع (`branch_id`)
- **المالك ومدير الشركة:** يرسلان `branch_id` لاختيار الفرع، ويحذفانه للحصول على تقارير الشركة كاملة.
- **رئيس الفرع والكاشير:** يُستخدم فرعهما تلقائيًا. إرسال فرع آخر يرجع `403`.

---

## 2. الترخيص (عام، بدون توكن)

| Method | Endpoint | الوصف |
|---|---|---|
| GET | `/license/status` | حالة الترخيص. يرجع 200 إذا كان فعالًا و423 `LICENSE_LOCKED` إذا كان موقوفًا. استدعه عند فتح التطبيق |
| POST | `/license/refresh` | المالك فقط: يجبر النظام على إعادة التحقق من خادم التراخيص |

## 3. تسجيل الشركة لأول مرة (عام، بدون توكن)

متاح فقط إذا لم يكن في النظام أي مستخدم. بعد التسجيل يرجع `409 setup_completed`.

### `GET /setup/status`
```json
{ "data": {
    "setup_required": true,
    "license": { "valid": false, "code": "license_missing", "message": "...", "requires_key": true },
    "defaults": { "timezone": "Asia/Kuwait", "currency": "KWD" },
    "currencies": [ { "code": "KWD", "decimals": 3 }, { "code": "SAR", "decimals": 2 } ]
} }
```
- `requires_key = true` يعني أن الترخيص غير موجود في `.env`، فيعرض التطبيق حقل **مفتاح الترخيص**.

### `POST /setup`
```json
{
  "company_name": "متجر النخبة", "phone": "+965 5000 1234", "email": "owner@elite.com",
  "address": "الكويت - حولي", "owner_name": "أحمد",
  "timezone": "Asia/Kuwait", "currency": "KWD",
  "password": "Secret@123", "password_confirmation": "Secret@123",
  "license_key": "XPOS-XXXXX-XXXXX-XXXXX-XXXXX"
}
```
- ينشئ: إعدادات الشركة (الاسم، الهاتف، البريد، العنوان، التوقيت، العملة)، والفرع الرئيسي `B01`، وحساب **المالك**.
- الرد `201`: نفس رد تسجيل الدخول (`token` + `user` + `role` + `permissions` + `modules`) مع `company`.
- **أخطاء متوقعة:**
  - `422 validation_error` مع `errors` لكل حقل.
  - `422 license_key_required`: الترخيص مطلوب ولم يُرسل.
  - `422 license_key_invalid`: المفتاح غير صالح أو موقوف (و`context.field = "license_key"`، و`context.reason` فيه السبب).
  - `409 setup_completed`: النظام مُهيأ مسبقاً.
- بعد التسجيل، المالك يسجل دخوله بالبريد الإلكتروني أو رقم الهاتف.

## 3.1 المصادقة

### `POST /auth/login`
```json
{ "username": "cashier1", "password": "******", "device_name": "iPad-1" }
```
`username` يقبل: اسم المستخدم أو البريد الإلكتروني أو رقم الهاتف.
الاستجابة:
```json
{
  "success": true,
  "data": {
    "token": "1|xxxx", "token_type": "Bearer",
    "user":   { "id": 3, "name": "كاشير 1", "username": "cashier1" },
    "role":   { "slug": "cashier", "name": "كاشير / بائع", "level": 20, "all_branches": false },
    "branch": { "id": 1, "code": "B01", "name": "الفرع الرئيسي" },
    "all_branches": false,
    "permissions": { "sales.create": true, "sales.void": false, "sales.update": false, "inventory.adjust": false },
    "modules": {
      "sales":     { "view": true, "create": true, "void": false, "update": false, "discount": true },
      "inventory": { "view": true, "adjust": false }
    }
  }
}
```
> استخدم `permissions` أو `modules` لإظهار الأزرار والأقسام في التطبيق أو إخفائها. الخادم يتحقق من كل صلاحية مرة ثانية، فإخفاء الزر وحده لا يكفي ولا يُعتمد عليه.

| Method | Endpoint | الوصف |
|---|---|---|
| GET | `/auth/me` | نفس بيانات تسجيل الدخول بدون التوكن. استخدمه لتحديث الصلاحيات |
| POST | `/auth/logout` | إلغاء التوكن الحالي |
| PUT | `/auth/password` | تغيير كلمة المرور: `{ current_password, password, password_confirmation }` |

## 4. كتالوج الصلاحيات

العلامة 🔒 تعني صلاحية **حساسة** لا تُمنح للكاشير أبدًا.

| المجموعة | المفاتيح |
|---|---|
| branches | `branches.view`، `branches.manage`🔒 |
| users | `users.view`، `users.manage`🔒 |
| products | `products.view`، `products.create`، `products.update`، `products.delete`🔒، `products.view_cost`، `categories.manage` |
| inventory | `inventory.view`، `inventory.adjust`🔒، `imei.view`، `transfers.view`، `transfers.create`، `transfers.process` |
| purchases | `suppliers.view`، `suppliers.manage`، `purchases.view`، `purchases.create`، `purchases.cancel`🔒 |
| sales | `sales.view`، `sales.create`، `sales.discount`، `sales.below_min_price`🔒، `sales.credit`، `sales.update`🔒، `sales.void`🔒، `sales.send_whatsapp` |
| cash | `cash.open_close`، `cash.view_all` |
| customers | `customers.view`، `customers.manage`، `customers.delete`🔒، `customers.statement`، `receipts.create` |
| reports | `reports.sales`، `reports.profit`🔒، `reports.capital`🔒، `reports.inventory` |
| settings | `settings.manage`🔒 |

### الأدوار الافتراضية
- **المالك (owner):** كل الصلاحيات، وكل الأفرع.
- **مدير الشركة (company_manager):** كل الصلاحيات، وكل الأفرع.
- **رئيس الفرع (branch_manager):** كل الصلاحيات ما عدا `branches.manage` و`settings.manage` و`reports.capital`، ويرى فرعه فقط.
- **الكاشير (cashier):** البيع، والعملاء، وسندات القبض، والصندوق، والعرض. **لا يقدر** يحذف الفواتير أو يعدّلها أو يعدّل المخزون.

## 5. الأفرع والمستخدمون

| Method | Endpoint | الصلاحية | الوصف |
|---|---|---|---|
| GET | `/branches` | branches.view | قائمة الأفرع |
| GET | `/branches/{id}` | branches.view | |
| POST | `/branches` | branches.manage | `{ code, name, phone?, address?, is_active? }`. محدود بعدد الأفرع في الترخيص (`license_branch_limit`) |
| PUT | `/branches/{id}` | branches.manage | |
| DELETE | `/branches/{id}` | branches.manage | مرفوض إذا كان في الفرع مخزون |
| PATCH | `/branches/{id}/status` | branches.manage | `{ is_active }`. الفرع الموقوف يمنع البيع وفتح وردية جديدة (`branch_inactive`)، والبيانات تبقى. الفرع الرئيسي لا يمكن إيقافه |
| PATCH | `/branches/{id}/main` | branches.manage | يعيّن الفرع رئيسيًا (`is_main`) |

> `GET /branches` يرجع أيضًا: `users_count`، `stock_units`، `pending_in`، `pending_out`، `open_shifts`، `is_main`.

| GET | `/users?role=&search=` | users.view | |
| GET | `/users/{id}` | users.view | مع `permissions` و`overrides` |
| POST | `/users` | users.manage | `{ name, username, password, role_id, branch_id?, branch_ids?[], email?, phone?, is_active? }`. `branch_ids` أفرع إضافية يصل لها المستخدم. محدود بـ `max_users` في الترخيص |
| PUT | `/users/{id}` | users.manage | تعطيل المستخدم يلغي كل توكناته |
| DELETE | `/users/{id}` | users.manage | |
| PATCH | `/users/{id}/status` | users.manage | `{ is_active }`. التعطيل يلغي كل الجلسات. لا يمكنك تعطيل نفسك |
| POST | `/users/{id}/reset-password` | users.manage | `{ password }`. يلغي الجلسات الحالية |
| POST | `/users/{id}/revoke-sessions` | users.manage | تسجيل خروج من كل الأجهزة |
| PUT | `/users/{id}/permissions` | users.manage | `{ "overrides": { "sales.discount": false, "reports.sales": true, "x": null } }`. القيمة `null` ترجع الصلاحية لإعداد الدور |
| GET | `/roles` | users.manage | الأدوار مع صلاحياتها |
| PUT | `/roles/{id}/permissions` | المالك فقط | `{ "permissions": ["sales.view", ...] }` |
| GET | `/permissions` | users.manage | الكتالوج مجمّع حسب المجموعة |

> المدير لا يقدر يدير مستخدمًا بنفس مستواه أو أعلى، ورئيس الفرع يدير مستخدمي فرعه فقط.

## 6. المنتجات والتصنيفات

| Method | Endpoint | الصلاحية | الوصف |
|---|---|---|---|
| GET | `/categories?active_only=1` | products.view | |
| POST | `/categories` | categories.manage | `multipart`: `name`، `parent_id?`، `image?` |
| POST/PUT | `/categories/{id}` | categories.manage | استخدم POST عند رفع صورة |
| DELETE | `/categories/{id}` | categories.manage | |
| GET | `/brands` | products.view | الماركات |
| POST | `/brands` | categories.manage | `{ name }` إضافة سريعة من نموذج المنتج |
| GET | `/products` | products.view | فلاتر: `search` (الاسم، الباركود، SKU، **IMEI / سيريال**)، `barcode`، `category_id`، `brand_id`، `stock=in\|low\|out`، `status=active\|inactive`، `tracks_imei`، `in_stock=1`، `active_only=1`، `branch_id`. كل منتج مع `brand` و`cost_total` (= الكمية × سعر الشراء) |
| GET | `/products/summary` | products.view | نفس الفلاتر: أعداد `all/active/inactive/in/low/out` + `shown`، `total_quantity`، `total_cost` (مجموع الكمية × سعر الشراء، `null` بدون `products.view_cost`) |
| PATCH | `/products/{id}/status` | products.update | `{ is_active }` **شغال / موقوف**. الموقوف لا يظهر في نقطة البيع (`active_only=1`) ويُرفض في `POST /sales` بـ `product_inactive` حتى لو له كمية، ويبقى في القائمة والفواتير القديمة |
| GET | `/products/lookup/{code}` | products.view | **بحث سريع لنقطة البيع:** باركود أو SKU أو IMEI |
| GET | `/products/{id}` | products.view | مع مخزون كل الأفرع، وملخص الـ IMEI حسب الفرع والحالة |
| POST | `/products` | products.create | انظر الجسم تحت الجدول |
| POST/PUT | `/products/{id}` | products.update | نفس الحقول + `add_quantity?` (+ `imeis[]`) لإضافة مخزون. لا يمكن تغيير `tracks_imei` لمنتج له مخزون |
| PUT | `/products/{id}/branch-price` | products.update | سعر خاص بفرع: `{ branch_id, sale_price \| null }` |
| DELETE | `/products/{id}` | products.delete🔒 | |

جسم `POST /products` (multipart أو JSON):
```
name, cost_price, sale_price, quantity, barcode?, sku?, category_id?, brand_id?, min_sale_price?,
tracks_imei?, imeis[]? (رقم لكل قطعة), warranty_period? + warranty_unit (days|months) + warranty_type (local|agent|store),
is_active?, alert_quantity?, unit?, description?, image?, supplier_id?
```
- الكمية > 0 تدخل المخزون عبر **فاتورة شراء مدفوعة** على فرع المستخدم (المورد `supplier_id` أو «مخزون افتتاحي»)، فيرتبط كل IMEI بالفاتورة والمورد والفرع والتاريخ.
- منتجات IMEI: عدد `imeis` = الكمية، بدون تكرار وبدون أرقام موجودة مسبقاً (`imei_count_mismatch` / `duplicate_imei` / `imei_exists`). عند أي خطأ لا يُنشأ شيء.
- الصور على قرص `public`: نفّذ `php artisan storage:link` مرة واحدة على السيرفر.

كل منتج في القوائم يرجع معه:
- `quantity`: الكمية في الفرع المطلوب.
- `price`: سعر البيع الفعلي في الفرع.
- `cost_price` و`avg_cost`: **لا يظهران** إلا لمن يملك `products.view_cost`.

`GET /imeis/{imei}/history` (imei.view) يرجع `summary.came_from` (فاتورة الشراء، المورد، الفرع، التاريخ)، `summary.went_to` (فاتورة البيع، العميل، الفرع، التاريخ)، `summary.last_return`، `summary.warranty` (`until`، `active`)، و`history` (كل الحركات).

استجابة `lookup`:
```json
{ "type": "imei", "imei": { "id": 7, "imei": "356..." }, "product": { "id": 10, "name": "iPhone 16", "price": 380, "quantity": 4 } }
```

## 7. المخزون والـ IMEI والنقل

| Method | Endpoint | الصلاحية | الوصف |
|---|---|---|---|
| GET | `/inventory?branch_id=&search=&low_stock=1` | inventory.view | الكميات حسب الفرع |
| GET | `/inventory/movements?product_id=&type=` | inventory.view | سجل الحركة |
| GET | `/inventory/adjustments` | inventory.view | |
| POST | `/inventory/adjust` | **inventory.adjust🔒** | `{ branch_id, product_id, new_quantity, reason }`. للمنتجات بدون IMEI فقط |
| GET | `/imeis?product_id=&status=in_stock&search=` | imei.view | مثلًا لعرض الأجهزة المتاحة للبيع |
| GET | `/imeis/statuses` | imei.view | الحالات وأسماؤها والانتقالات المسموحة (`next`) |
| GET | `/imeis/{imei}/history` | imei.view | **سجل التتبع الكامل** مع `lineage` (المصدر ← النقل ← البيع/الكفالة ← المرتجعات). انظر المثال تحت الجدول |
| PATCH | `/imeis/{id}/status` | inventory.adjust🔒 | `{ status: in_stock \| defective \| returned_inspect, notes }`. ممنوع للأجهزة المباعة أو المحجوزة أو المرتجعة للمورد (409) |
| GET | `/transfers?direction=incoming\|outgoing&status=pending` | transfers.view | |
| GET | `/transfers/{id}` | transfers.view | |
| POST | `/transfers` | transfers.create | انظر المثال تحت الجدول |
| POST | `/transfers/{id}/receive` | transfers.process | يستدعيه الفرع المستلم: يصير `received` |
| POST | `/transfers/{id}/reject` | transfers.process | `{ reason }`: يصير `rejected` وترجع البضاعة للفرع المرسل |

مثال `/imeis/{imei}/history`:
```json
{
  "summary": {
    "purchased_in": { "number": "PUR-B01-2026-000004", "invoice_date": "2026-12-01" },
    "supplier": { "name": "مورد الأجهزة" },
    "transfers": [ { "event": "transfer_out", "from": "الرئيسي", "to": "حولي" }, { "event": "transfer_in" } ],
    "sold_in": { "number": "SAL-B02-2026-000120" },
    "customer": { "name": "علي", "phone": "9999..." },
    "current_branch": { "name": "حولي" }, "status": "sold"
  },
  "history": [ { "event": "purchased" }, { "event": "transfer_out" }, { "event": "transfer_in" }, { "event": "sold" } ]
}
```

جسم `POST /transfers`:
```json
{ "from_branch_id": 1, "to_branch_id": 2, "notes": "",
  "items": [ { "product_id": 3, "quantity": 5 }, { "product_id": 10, "imeis": ["356..."] } ] }
```
عند الإنشاء تخرج البضاعة من الفرع المرسل فورًا، وتصير حالة الأجهزة `reserved_transfer` وحالة النقل `pending`.

### 7.1 دورة حياة الـ IMEI

| الحالة | المعنى | تنتقل إلى |
|---|---|---|
| `in_stock` | متوفر للبيع في فرعه | `reserved_transfer`، `reserved_app`، `sold`، `returned_inspect`، `defective`، `returned_supplier` |
| `reserved_transfer` | في أمر نقل لم يُستلم | `in_stock` (استلام أو رفض) |
| `reserved_app` | محجوز لطلب تطبيق | `in_stock` (قبول ثم بيع، أو رفض) |
| `sold` | مباع | `in_stock` (إلغاء أو مرتجع صالح)، `returned_inspect`، `defective` |
| `returned_inspect` | مرتجع تحت الفحص | `in_stock`، `defective`، `returned_supplier` |
| `defective` | تالف | `in_stock`، `returned_inspect`، `returned_supplier` |
| `returned_supplier` | أُرجع للمورد | نهائي |

- **القاعدة:** البيع والنقل يقبلان فقط جهازاً حالته `in_stock` وفي نفس الفرع، مع قفل الصف داخل transaction.
- **حارس مركزي:** أي انتقال غير موجود في الجدول يُرفض من الموديل نفسه، مهما كانت الخدمة التي طلبته.

| الحالة | الكود | متى |
|---|---|---|
| 409 | `imei_unavailable` | الجهاز محجوز أو مباع أو في فرع آخر. لا يتحرك أي مخزون |
| 409 | `imei_exists` / `duplicate_imei` | IMEI مسجل مسبقاً، أو مكرر في نفس الطلب |
| 409 | `imei_state_conflict` | انتقال حالة غير مسموح |
| 403 | | فرع غير مسموح للمستخدم، أو صلاحية ناقصة |
| 423 | `LICENSE_LOCKED` | الترخيص موقوف، والبيانات سليمة |

**نقاط الـ IMEI:**
- `GET /imeis`
- `GET /imeis/statuses`
- `GET /imeis/{imei}/history`
- `PATCH /imeis/{id}/status`
- `GET /warranty/{imei}`
- `GET /customers/{id}/imeis`
- `GET /reports/imeis`

الـ IMEI يُستخدم أيضاً داخل:
- `POST /purchases`
- `POST /sales`
- `POST /transfers`
- `POST /app-orders`
- `POST /returns/sales`
- `POST /returns/purchases`

**تعارضات تم توحيدها:**

| قبل | بعد |
|---|---|
| `in_transit` | `reserved_transfer` |
| `reserved` | `reserved_app` |
| `inspection` و `returned` | `returned_inspect` |
| أخطاء IMEI بحالة 422 | 409 |

القيم القديمة تُحوّل تلقائياً بالـ migration.

## 8. الموردون والمشتريات

رصيد المورد `balance`: القيمة الموجبة تعني أننا مدينون له (`payable`)، والقيمة السالبة تعني أنه مدين لنا (`receivable`).

| Method | Endpoint | الصلاحية |
|---|---|---|
| GET | `/suppliers?search=&status=active\|inactive&balance=payable\|receivable\|balanced` | suppliers.view |
| GET | `/suppliers/summary` | suppliers.view |
| GET | `/suppliers/{id}` | suppliers.view |
| GET | `/suppliers/{id}/statement?from=&to=` | suppliers.view |
| GET | `/suppliers/{id}/invoices` | suppliers.view |
| GET | `/suppliers/{id}/products?search=` | suppliers.view |
| GET | `/suppliers/{id}/devices?search=IMEI` | suppliers.view |
| POST | `/suppliers` | suppliers.manage |
| PUT | `/suppliers/{id}` | suppliers.manage |
| PATCH | `/suppliers/{id}/status` `{is_active}` | suppliers.manage |
| DELETE | `/suppliers/{id}` | suppliers.delete🔒 |
| POST | `/suppliers/{id}/payments` | suppliers.payments🔒 |
| GET | `/purchases?supplier_id=&status=&payment_status=paid\|partial\|credit&from=&to=&search=` | purchases.view |
| GET | `/purchases/{id}` | purchases.view |
| GET | `/purchases/{id}/attachment` | purchases.view |
| POST | `/purchases` | purchases.create |
| POST | `/purchases/{id}/cancel` `{ reason }` | purchases.cancel🔒 |

**قائمة الموردين وإضافتهم**
- `search` يبحث بالاسم والجوال والهاتف ورقم IMEI.
  - عند البحث برقم IMEI يرجع الرد أيضًا `imei_match`، وفيه الفاتورة والمورد الذي اشترينا منه الجهاز.
- عند الإنشاء: `opening_balance` اختياري، والقيمة الموجبة تعني أننا مدينون له. يُسجَّل في كشف الحساب.

**حذف المورد**
- مرفوض (`supplier_has_invoices` أو `supplier_has_movements`) إذا كان له أي فاتورة أو حركة مالية. البديل هو الإيقاف.
- المورد الموقوف لا يمكن الشراء منه (`supplier_inactive`).

**سندات الدفع: `POST /suppliers/{id}/payments`**
- الجسم: `{direction: pay|receive, amount, method: cash|knet|transfer|wamd, reference?, notes?}`.
- `pay` (سند صرف): يوزَّع المبلغ على الفواتير المفتوحة من الأقدم.
- `receive` (سند قبض): استرداد من المورد إذا كان مدينًا لنا.
- الدفع النقدي يُسجَّل على الصندوق المفتوح إن وُجد. الصرف يُسجَّل بقيمة سالبة.

**كشف الحساب**
- حركاته: `opening` و`purchase` (له)، و`purchase_payment` و`payment` و`purchase_cancel` (عليه)، و`refund`.
- كل حركة معها الرصيد الجاري `balance_after`.

**إنشاء فاتورة: `POST /purchases`**
- الطلب يكون `multipart/form-data` لرفع الملف، أو JSON.
- `items` ممكن أن يُرسل كنص JSON.
```json
{
  "supplier_id": 1, "branch_id": 1, "invoice_date": "2026-12-19", "due_date": "2027-01-15", "supplier_reference": "INV-554",
  "discount": 0, "paid_amount": 200, "payment_method": "knet", "notes": "",
  "items": [
    { "product_id": 10, "quantity": 2, "unit_cost": 250, "imeis": ["356789012345601", "356789012345602"] },
    { "product_id": 11, "quantity": 30, "unit_cost": 1.5 }
  ],
  "attachment": "<file jpg|png|webp|pdf ≤ 8MB>"
}
```
- `payment_method`: `cash` أو `knet` أو `transfer` أو `wamd`.
- عند الحفظ والاعتماد:
  - يزيد المخزون.
  - تُثبَّت أرقام IMEI وتُربط بالفاتورة والسطر.
  - يُحدَّث متوسط التكلفة المرجّح: `(oldQty×oldCost + newQty×newCost) ÷ (oldQty+newQty)`، ويصبح هو `cost_price` الجديد للمنتج.
  - يُسجَّل في كشف حساب المورد الإجمالي (له) والمدفوع (عليه).
- يرجع الرد `payment_status` (`paid` أو `partial` أو `credit`) و`has_attachment`.
- منتجات الـ IMEI تحتاج رقم IMEI لكل قطعة، أي أن عدد الأرقام يساوي الكمية.
- الملف المرفق يُحفظ على قرص خاص غير عام، ولا يُقرأ إلا عبر `/purchases/{id}/attachment`. أضف `?download=1` لتحميله.

**الإلغاء (إرجاع الفاتورة للمورد)**
- مرفوض إذا بيع أي جهاز من الفاتورة أو نُقل.
- يعكس كامل قيمة الفاتورة في كشف الحساب. ما دُفع منها يصبح رصيدًا لنا عند المورد.

## 9. نقطة البيع والمبيعات

### طرق الدفع
| القيمة | الاسم | من العميل (بيع، تحصيل، عربون صيانة) | صرف (موردين، مشتريات، مصاريف، شراء مستعمل) | رد مرتجع البيع |
|---|---|---|---|---|
| `cash` | كاش / Cash | نعم | نعم | نعم |
| `knet` | كي نت / KNET | نعم | نعم | نعم |
| `transfer` | تحويل بنكي / Bank transfer | نعم | نعم | نعم |
| `wamd` | ومض / Wamd | نعم | نعم | نعم |
| `link` | رابط دفع / Payment link | نعم | لا | نعم |
| `credit` | رصيد للعميل | لا | لا | نعم |

- القوائم في `config/xpos.php`: `payment_methods` و`payout_methods` و`refund_methods`. أي قيمة أخرى ترجع 422.
- `link` يسجّل فقط أن العميل دفع عبر رابط دفع مع رقم العملية. النظام لا ينشئ روابط ولا يتصل ببوابة دفع.
- `reference` (رقم العملية) اختياري، حتى 100 حرف، في دفعات البيع والتحصيل وسندات الموردين وعربون الصيانة. دفعات الفاتورة تُطبع معه على A4، ويظهر مع السداد اللاحق في تفاصيل الفاتورة.
- عربون الصيانة: `POST /repairs` يقبل `deposit` و`deposit_method` و`deposit_reference`، و`POST /repairs/{id}/deposit` يقبل `{ amount, method, reference? }`.
- الكاش فقط يدخل درج الصندوق: `expected_cash` والباقي للعميل وشرط الوردية المفتوحة لا تتأثر بالطرق الأخرى.
- مجموع الطرق الإلكترونية الأكبر من قيمة الفاتورة مرفوض (`overpayment`).

### الصندوق (الوردية)
| Method | Endpoint | الصلاحية | الوصف |
|---|---|---|---|
| POST | `/cash-sessions/open` | cash.open_close | `{ opening_cash }` |
| GET | `/cash-sessions/current` | cash.open_close | الصندوق المفتوح مع مجموع كل طريقة دفع (`by_method`، `breakdown.methods`) و`expected_cash` |
| GET | `/cash-sessions?status=` | cash.open_close | الكاشير يرى صناديقه فقط إلا إذا كان عنده `cash.view_all` |
| GET | `/cash-sessions/{id}` | cash.open_close | |
| POST | `/cash-sessions/{id}/close` | cash.open_close | `{ counted_cash, notes? }`: يحسب الفرق |

> أي دفع **كاش** يحتاج صندوقًا مفتوحًا (`cash_session_required`). يمكن تعطيل هذا بالإعداد `XPOS_REQUIRE_CASH_SESSION=false`.

### إصدار فاتورة: `POST /sales` (sales.create)
```json
{
  "branch_id": 1,
  "customer_id": 5,
  "discount": 0,
  "notes": "",
  "send_whatsapp": true,
  "order_type": "delivery",
  "delivery_address": "السالمية، قطعة 10، شارع 5",
  "source": "pos",
  "items": [
    { "product_id": 10, "imeis": ["356789012345601"], "unit_price": 380 },
    { "product_id": 11, "quantity": 2, "discount": 0.250 }
  ],
  "payments": [
    { "method": "cash", "amount": 100 },
    { "method": "knet", "amount": 150, "reference": "AUTH-778899" }
  ]
}
```
- `order_type`: `in_store` (الافتراضي) أو `pickup` (استلام من الفرع) أو `delivery` (توصيل، ويحتاج `delivery_address`).

| الحالة | ماذا ترسل في `payments` |
|---|---|
| كاش بالكامل | `[{"method":"cash","amount": TOTAL}]`. إذا دفع العميل أكثر يرجع النظام `change_due` (الباقي له) |
| طريقة إلكترونية بالكامل | `[{"method":"knet","amount": TOTAL, "reference":"..."}]`، أو `transfer` أو `wamd` أو `link` |
| دفع مقسّم | سطر لكل طريقة (مثل كاش + كي نت + ومض) |
| **آجل بالكامل** | `[]` مع `customer_id`. يحتاج صلاحية `sales.credit` |
| **جزئي** | المدفوع أقل من الإجمالي، والباقي يضاف على حساب العميل. يحتاج `customer_id` |

- `unit_price` اختياري، والافتراضي سعر الفرع.
- السعر الأقل من سعر البيع يحتاج صلاحية `sales.discount`.
- السعر الأقل من `min_sale_price` يحتاج `sales.below_min_price`.
- نسبة الخصم محدودة بـ `XPOS_MAX_CASHIER_DISCOUNT`%.

الاستجابة `201`:
```json
{ "data": {
    "invoice": { "id": 120, "number": "SAL-B01-2026-000120", "total": 385.5, "paid_amount": 250, "due_amount": 135.5,
                 "payment_status": "partial", "items": [ ], "payments": [ ], "customer": { "balance": 135.5 } },
    "change_due": 0,
    "public_url": "https://pos.example.com/i/8f1c...-uuid"
} }
```

### باقي العمليات
| Method | Endpoint | الصلاحية | الوصف |
|---|---|---|---|
| GET | `/sales` | sales.view | فلاتر: `search` (رقم الفاتورة أو اسم/هاتف العميل)، `payment_status` (paid\|unpaid\|partial، للفواتير المكتملة فقط)، `status` (completed\|voided)، `source` (pos\|app)، `user_id` (يُتجاهل للكاشير)، `customer_id`، `from`، `to` (YYYY-MM-DD)، `page`، `per_page`. الكاشير يرى فواتيره فقط |
| GET | `/sales/counts` | sales.view | نفس الفلاتر. `{ all, paid, unpaid, partial, voided, totals: { total, paid, due } }` لبطاقات التبويب. الأعداد والمجاميع للفواتير المكتملة |
| GET | `/sales/sellers` | sales.view | الكاشيرية/البائعون الذين لهم فواتير (لفلتر البائع). الكاشير يرى نفسه فقط |
| GET | `/sales/{id}` | sales.view | التفاصيل كاملة. `payments`: دفعات البيع كما سُجّلت (المبلغ السالب = مسترد عند التعديل أو الإلغاء). `collections`: السداد اللاحق `[{ number, method, reference, amount, created_at }]`. `unit_cost` و`cost_total` لا يظهران إلا مع `products.view_cost` |
| PUT | `/sales/{id}` | **sales.update🔒** | تعديل بعد الإصدار: نفس جسم الإصدار + `edit_reason`. مرفوض إذا كان على الفاتورة سندات قبض |
| DELETE | `/sales/{id}` | **sales.void🔒** | انظر الشرح تحت الجدول |
| GET | `/sales/{id}/print?format=80mm\|a4` | sales.view | HTML جاهز للطباعة: إيصال حراري 80mm أو A4. الكاشير يطبع فواتيره فقط. تُطبع الدفعات الحالية فقط: ما استُرد بعد تعديل الفاتورة أو من عربون زائد يُخصم من طريقته |
| POST | `/sales/{id}/whatsapp` | sales.send_whatsapp | `{ phone?, format?: "80mm"\|"a4" }`: إرسال الفاتورة أو إعادة إرسالها. الرابط في الرسالة يفتح الصيغة المختارة: `/i/{token}?f=80mm` |
| GET | `/i/{token}?f=80mm\|a4` (web، عام) | — | صفحة الفاتورة للعميل من رابط واتساب. ترجع 423 إذا كان الترخيص موقوفاً |
| GET | `/whatsapp/messages?status=failed` | sales.send_whatsapp | سجل الرسائل |

### الطلبات المعلّقة (Hold) — مشتركة بين أجهزة الفرع
| الطريقة | المسار | الصلاحية | الوصف |
|---|---|---|---|
| GET | `/held-orders?cash_session_id=` | sales.create | الطلبات المعلّقة المفتوحة في الفرع (من كل الأجهزة)، مع بيانات المنتج وسعر ومخزون الفرع الحالي |
| POST | `/held-orders` | sales.create | `{ uuid, customer_id?, order_type?, delivery_address?, discount?, note?, held_at?, items: [{ product_id, quantity?, imeis? }] }`. تُربط بالفرع والوردية (الصندوق المفتوح). **Idempotent على `uuid`**: إعادة الإرسال من جهاز كان بدون إنترنت لا تُنشئ نسخة ثانية |
| POST | `/held-orders/{id}/resume` | sales.create | استرجاع الطلب لاستكماله. مرة واحدة فقط: إذا استرجعه جهاز آخر يرجع `409 hold_unavailable` |
| POST | `/held-orders/{id}/cancel` | sales.create | إلغاء الطلب. **لا يُحذف**، تتغير الحالة إلى `cancelled` ويبقى للسجل |

- التعليق لا يحجز المخزون. عند الاسترجاع تُعاد الأسعار والكميات المتوفرة الحالية.
- الواجهة تحفظ الطلب محلياً فقط عند انقطاع الإنترنت، وتزامنه تلقائياً عند عودة الاتصال (نفس `uuid`).
| POST | `/whatsapp/messages/{id}/retry` | sales.send_whatsapp | |

`DELETE /sales/{id}` يحتاج `{ reason }`، ويلغي الفاتورة كالتالي:
- يرجع المخزون والـ IMEI.
- يُسجَّل استرجاع لما دُفع عند الكاشير.
- يُعكس دين العميل.
- الفاتورة تبقى محفوظة للتدقيق بحالة `voided`.

### قوالب الفاتورة (80mm و A4)
- **A4**: ترويسة (الشعار/الاسم، الفرع، الهاتف، العنوان)، رقم الفاتورة مع باركود Code128 و QR لرابط الفاتورة العام، بيانات العميل والفاتورة (نوع الطلب، التاريخ والوقت، الكاشير، مصدر البيع)، جدول الأصناف مع IMEI، الملخص المالي وطريقة الدفع، وشروط الاستبدال والاسترجاع.
- **80mm**: عرض 80mm بالضبط، فواصل واضحة، الإجمالي وطريقة الدفع والـ IMEI بارزة، وباركود رقم الفاتورة في الأسفل.
- نص الشروط: من إعداد الشركة `invoice.terms`، وإلا من `XPOS_INVOICE_TERMS` في `.env`.

### رابط الفاتورة العام (بدون توكن)
`GET /public/invoices/{token}`: بيانات الفاتورة بدون أي تكاليف، لعرضها في رابط الواتساب.

## 10. العملاء والذمم

| Method | Endpoint | الصلاحية | الوصف |
|---|---|---|---|
| GET | `/customers` | customers.view | `search` (الاسم، الجوال، الهاتف، البريد، الرقم المدني)، `debt=with_debt\|settled\|overdue\|with_imei`، `min_balance`، `branch_id`، `sort=name\|balance_desc\|recent`. كل عميل مع `last_purchase_at` و`invoices_count` و`branch` |
| GET | `/customers/summary?search=` | customers.view | ملخص علوي وأعداد التبويبات: `{ total, with_debt, settled, with_imei, overdue, total_due, overdue_days }`. **المتأخر** = عليه فاتورة مستحقة أقدم من `XPOS_OVERDUE_DAYS` (افتراضي 30 يوم) |
| GET | `/customers/{id}` | customers.view | الملف الكامل: البيانات + الفرع + `stats` (المشتريات، المدفوع، المرتجعات، التحصيلات، الأجهزة، آخر شراء، `overdue`، `balance`) |
| GET | `/customers/{id}/invoices?payment_status=&status=` | customers.view | سجل المشتريات مع الفرع والكاشير ومصدر البيع |
| GET | `/customers/{id}/products` | customers.view | المنتجات المشتراة مجمّعة: الكمية، الإجمالي، آخر تاريخ شراء |
| GET | `/customers/{id}/imeis` | customers.view | الأجهزة (IMEI / سيريال): الجهاز، الفاتورة، تاريخ الشراء، الحالة `sold` أو `returned` |
| GET | `/customers/{id}/returns` | customers.view | المرتجعات (= الفواتير الملغاة): الفاتورة الأصلية، الأصناف مع IMEI، التاريخ، السبب، `refunded` (مسترد نقداً أو كي نت)، `debt_cleared` (مخصوم من الرصيد) |
| GET | `/customers/{id}/statement?from=&to=` | customers.statement | **كشف حساب:** `opening_balance`، `entries` (مدين ودائن مع رقم المرجع)، `closing_balance` |
| GET | `/customers/{id}/statement/print?from=&to=` | customers.statement | كشف الحساب HTML جاهز للطباعة A4 أو الحفظ PDF |
| POST | `/customers` | customers.manage | `{ name, phone? (الجوال), phone_alt? (الهاتف), email?, civil_id?, address?, credit_limit?, notes? }` |
| PUT | `/customers/{id}` | customers.manage | |
| DELETE | `/customers/{id}` | customers.delete🔒 | مرفوض إذا كان على العميل رصيد |
| POST | `/customers/{id}/receipts` | receipts.create | انظر الشرح تحت الجدول |
| GET | `/receipts?customer_id=&from=&to=` | customers.view | |
| GET | `/receipts/{id}` | customers.view | مع توزيع السند على الفواتير |

**سند القبض** `POST /customers/{id}/receipts`:
- الجسم: `{ amount, method: cash|knet|transfer|wamd|link, reference?, notes? }`.
- يوزّع المبلغ على الفواتير المفتوحة من الأقدم إلى الأحدث.
- يحدّث `due_amount` في كل فاتورة، ويحدّث رصيد العميل تلقائيًا.

## 11. التقارير

كل التقارير تقبل الفلاتر: `?from=Y-m-d&to=Y-m-d&branch_id=`. حذف `branch_id` يعطي تقرير الشركة كاملة، لمن يملك صلاحية كل الأفرع.

| Method | Endpoint | الصلاحية | المحتوى |
|---|---|---|---|
| GET | `/reports/dashboard` | reports.sales | ملخص اليوم والشهر، والأصناف الناقصة، والنقل المعلّق، والذمم |
| GET | `/reports/profit` | reports.profit🔒 | لكل فرع وللإجمالي: `gross_sales`، `discounts`، `net_sales`، `cogs`، `gross_profit`، `margin_percent`، `net_profit` |
| GET | `/reports/capital` | reports.capital🔒 | قيمة المخزون لكل فرع وللشركة: `value_at_cost` (بسعر الشراء)، `value_at_retail` (بسعر البيع المتوقع)، `expected_profit`، `imei_in_transit_cost`، `receivables` |
| GET | `/reports/payment-methods` | reports.sales | `sales_payments` و`collections` و`repair_deposits` (لكل طريقة دفع)، `methods`، `total_cash`، `total_knet`، `deferred_sales`، `deferred_still_due`، `total_collected` |
| GET | `/reports/stock-movements?product_id=&type=` | reports.inventory | |
| GET | `/reports/imeis?status=&product_id=` | reports.inventory | أعداد الأجهزة وتكلفتها حسب الحالة، مع القائمة |
| GET | `/reports/capital/breakdown?branch_id=&search=` | reports.capital🔒 | رأس المال لكل منتج (`qty`، `unit_cost`، `total`، وأجهزة IMEI بتكلفتها الفعلية) مع `by_category` و`by_brand` و`total` |

> `methods` في تقرير طرق الدفع = `[{ method, label, sales, collections, repair_deposits, total }]` لكل طرق دفع العملاء بالترتيب، ومجموع `total` فيها يساوي `total_collected`.

> `net_profit` في تقرير الأرباح = `gross_profit` − المصاريف المسجلة في الفترة (`expenses`).

## 11.1 المصاريف

| Method | Endpoint | الصلاحية | الوصف |
|---|---|---|---|
| GET | `/expenses?from=&to=&branch_id=&category=` | expenses.view | القائمة مع `summary` (`total`، `by_category`) و`categories` |
| POST | `/expenses` | expenses.manage🔒 | `{ title, category, amount, expense_date, method: cash\|knet\|transfer\|wamd, branch_id?, notes? }`. الدفع كاش يُخصم من الوردية المفتوحة |
| DELETE | `/expenses/{id}` | expenses.manage🔒 | حذف ناعم ويعكس حركة الصندوق. مرفوض إذا كانت الوردية مقفلة |

التصنيفات: `rent`، `salaries`، `utilities`، `internet`، `maintenance`، `marketing`، `transport`، `supplies`، `other`.

## 11.2 لوحة التراخيص (المالك فقط)

كلها تحت `permission:licenses.manage`، وهذه الصلاحية لا تُمنح لأي دور غير المالك.

| Method | Endpoint | الوصف |
|---|---|---|
| GET | `/license-admin/overview` | ترخيص هذا النظام والإحصائيات (نشط، منتهي، موقوف) |
| GET | `/license-admin/licenses?search=&status=` | مفاتيح التفعيل |
| POST | `/license-admin/licenses` | `{ customer_name, contact?, plan: subscription\|one_time, max_branches?, max_users?, starts_at, expires_at?, domain?, notes? }`. يولّد مفتاح `XPOS-XXXXX-…` |
| PUT | `/license-admin/licenses/{id}` | تعديل البيانات |
| PATCH | `/license-admin/licenses/{id}/status` | Kill-switch: `{ status: active\|suspended, reason }` (السبب إلزامي للإيقاف). لا يحذف أي بيانات، والنظام المرتبط يرجع 423 عند الفحص التالي |
| POST | `/license-admin/licenses/{id}/renew` | `{ expires_at }` |
| POST | `/license-admin/licenses/{id}/regenerate` | مفتاح جديد، والقديم يتوقف |
| GET | `/license-admin/audit?license_id=` | سجل تدقيق غير قابل للحذف |

### خادم التراخيص المركزي

| Method | Endpoint | الوصف |
|---|---|---|
| POST | `/licenses/verify` | `{ key, domain, version? }`. يعمل فقط مع `XPOS_LICENSE_SERVER_MODE=true`. يرجع `{ payload, signature }` موقّع بـ Ed25519. الحالة: `active` أو `suspended` أو `expired` أو `invalid_domain` أو `invalid` |

## 11.3 المرتجعات والكفالة

| Method | Endpoint | الصلاحية | الوصف |
|---|---|---|---|
| GET | `/returns/lookup?q=` | returns.view | بحث عن فاتورة برقمها أو IMEI |
| GET | `/returns/invoice/{sale}` | returns.view | بنود الفاتورة مع الكمية المتبقية للإرجاع |
| GET | `/returns/sales?from=&to=&branch_id=` | returns.view | سجل مرتجعات البيع، و`meta` فيه count و sum و refunded |
| POST | `/returns/sales` | returns.sales | `{ sale_invoice_id, items:[{sale_item_id, quantity, imei?, condition: resellable\|inspection\|defective}], refund_method: cash\|knet\|transfer\|wamd\|link\|credit, reason? }` |
| GET | `/returns/purchases` | returns.view | سجل مرتجعات الشراء |
| POST | `/returns/purchases` | returns.purchases🔒 | `{ supplier_id, branch_id, purchase_invoice_id?, items:[{product_id, quantity?, imeis?[], unit_cost?}], notes? }` |
| GET | `/warranty/{imei}` | returns.view | `sold_at`، `until`، `days_left`، `active`، والسجل |

- المرتجع يخصم أولاً من المبلغ المتبقي على الفاتورة، والباقي يُرد للعميل كاش أو بطريقة إلكترونية (`knet`، `transfer`، `wamd`، `link`) أو رصيد.
- الحالة `resellable` ترجع البضاعة للمخزون. الحالة `inspection` تضع الجهاز للفحص، و`defective` تسجله معطوباً بدون إرجاعه للمخزون.
- رموز الأخطاء (409):
  - `return_exceeds_sold`: الكمية أكثر من المتبقي.
  - `imei_state_conflict`: الجهاز ليس مباعاً على هذه الفاتورة.
  - `insufficient_drawer_cash`: كاش الصندوق لا يكفي للرد.
- الفاتورة التي عليها مرتجع لا يمكن تعديلها أو إلغاؤها (409 `invoice_has_returns`).
- تقرير الأرباح يخصم المرتجعات، ويُرجع الحقل `returns` لكل فرع وللإجمالي.

## 11.4 الورديات

| Method | Endpoint | الصلاحية | الوصف |
|---|---|---|---|
| GET | `/cash-sessions?user_id=&from=&to=&review=pending\|diff` | cash.open_close / cash.view_all | |
| GET | `/cash-sessions/{id}` | | الملخص مع `breakdown` (بيع كاش، كي نت، آجل، تحصيلات، مرتجعات، مصاريف، دفعات موردين) و`breakdown.methods` |
| POST | `/cash-sessions/{id}/review` | cash.review🔒 | `{ notes? }`. يرجع 409 إذا كانت الوردية مفتوحة أو تمت مراجعتها |

`breakdown.methods` = `[{ method, label, sales, receipts, returns, voids, repair_deposits, repair_refunds, expenses, suppliers, used, total }]` لكل طريقة غير الكاش لها حركة في الوردية. المبالغ الخارجة سالبة. المصاريف ودفعات الموردين غير النقدية لا تُربط بالوردية، فتظهر فيها 0.

## 11.5 طلبات التطبيق

| Method | Endpoint | الصلاحية | الوصف |
|---|---|---|---|
| POST | `/app-orders` | sales.create | `{ uuid, branch_id, customer_id?, items:[{product_id, quantity, imeis?[]}] }`. يحجز الكمية والأجهزة. الـ uuid يمنع تكرار الطلب |
| GET | `/app-orders?status=` | orders.manage | |
| POST | `/app-orders/{id}/accept` | orders.manage | يفك الحجز ويحوّل الطلب إلى فاتورة. يقبل نفس بيانات الدفع في البيع |
| POST | `/app-orders/{id}/reject` | orders.manage | `{ reason? }`. يفك الحجز |

## 11.6 التنبيهات وسجل الرقابة والإعدادات والنسخ الاحتياطي

| Method | Endpoint | الصلاحية | الوصف |
|---|---|---|---|
| GET | `/notifications` | مسجّل الدخول | أصناف ناقصة، وفواتير موردين مستحقة، ونقل معلّق، وطلبات التطبيق، وورديات فيها فرق. تُفلتر حسب الصلاحية والفرع |
| GET | `/audit-logs?action=&scope=sensitive&user_id=&from=&to=&search=` | audit.view🔒 | سجل غير قابل للتعديل أو الحذف (قبل/بعد) |
| GET | `/audit-logs/actions` | audit.view🔒 | أسماء العمليات |
| GET | `/settings` | مسجّل الدخول | العملة، والتقريب، وعرض الطابعة 58/80، ورأس الفاتورة وتذييلها، و QR |
| PUT | `/settings` | settings.manage🔒 | |
| GET/POST | `/backups` | المالك | القائمة، أو إنشاء نسخة zip |
| GET | `/backups/{id}/download` | المالك | |
| POST | `/backups/{id}/restore` | المالك | `{ confirm: "RESTORE" }`. يأخذ نسخة `pre_restore` قبل الاستعادة |

النسخ الاحتياطي التلقائي يعمل يومياً الساعة 03:10 عبر `php artisan xpos:backup --keep=14`، ويحتاج cron الخاص بـ `schedule:run`.

### الشاشة الرئيسية: `GET /home`
لكل مستخدم مسجّل. `branch_id` اختياري لمن يرى كل الفروع. يستخدمها الويب وتطبيق الجوال.

| الحقل | المحتوى |
|---|---|
| `date` | تاريخ اليوم بتوقيت الكويت |
| `today` | `null` بدون صلاحية `reports.sales`، وإلا: `net_sales` و`returns` و`invoices` و`yesterday_same_time` و`hour` و`hours[{hour, today, yesterday}]` و`methods[{method, label, total}]` |
| `shift` | وردية المستخدم `{open, opened_at}`، أو `null` إذا لا يفتح صندوقاً |
| `attention` | ما يحتاج انتباهاً: `[{key, icon, count, severity, title, body, link}]` حسب الصلاحية والفرع |

## 11.7 منع التكرار (Idempotency)

عمليات POST الحساسة (البيع، النقل، المشتريات، دفعات الموردين، التحصيل، المصاريف، المرتجعات، طلبات التطبيق) تقبل الهيدر `Idempotency-Key`.

- تكرار نفس المفتاح يرجع نفس الرد مع الهيدر `Idempotent-Replayed: true`.
- إذا كان الطلب الأول ما زال قيد التنفيذ: 409 `request_in_progress`.
- إذا استُخدم نفس المفتاح مع بيانات مختلفة: 422 `idempotency_key_reused`.
- الرد الفاشل لا يُحفظ، فيمكن إعادة المحاولة بنفس المفتاح.

## 12. الواتساب (للمطوّر)

يُفعَّل من `.env`:
```
WHATSAPP_ENABLED=true
WHATSAPP_DRIVER=webhook|ultramsg|meta|log
WHATSAPP_AUTO_SEND=true
```

- بعد كل بيع لعميل عنده رقم هاتف، تُضاف رسالة إلى الـ Queue (جدول `jobs`)، ويحاول النظام إرسالها 3 مرات.
- **webhook:** النظام يرسل `POST` إلى `WHATSAPP_WEBHOOK_URL` مع الترويسة `Authorization: Bearer WHATSAPP_WEBHOOK_TOKEN`، والجسم:
  ```json
  { "event": "invoice.created", "phone": "96599999999", "message": "...",
    "invoice": { "id": 1, "number": "...", "total": 10.5, "paid": 10.5, "due": 0, "customer_name": "...", "url": "..." } }
  ```
- **تحديث حالة الرسالة من البوابة:** `POST /whatsapp/webhook/status` مع الترويسة `X-Webhook-Token`، والجسم `{ message_id, status, response? }`.
- لإضافة بوابة جديدة: أنشئ كلاسًا يطبّق `App\Services\WhatsApp\WhatsAppGateway` وسجّله في `WhatsAppService::gateway()`.

## صور الواجهة الرئيسية (Cache Busting)
| الطريقة | المسار | الصلاحية | ملاحظات |
|---|---|---|---|
| GET | `/media/home` | عام (بدون دخول) | يرجع `media_version` و`updated_at` و`build` و`version`، والصور مع روابط `*_url` (`?v=media_version`). الترويسة `Cache-Control: no-store`، ولا يُخزَّن في LiteSpeed. |
| POST | `/system/media/publish` | المالك + `settings.manage` + `Idempotency-Key` | ينشئ `media_version` جديداً، ويرسل `X-LiteSpeed-Purge: *`، ويمسح كاش Cloudflare إن كان مضبوطاً. يُسجَّل في سجل الرقابة `system.media_published`. |

- **`POST /system/update/finish`** ينشر نسخة صور جديدة تلقائياً. نتيجته داخل `data.media`.
- **التحقق:** `scripts/verify-media-cache.sh https://site [version]`.

## مكتبة المجلدات (الصور والملفات)
النطاق `scope=branch` هو ملفات فرع المستخدم (ومعه `branch_id` لمن يملك أكثر من فرع)، و`scope=shared` هو المكتبة المشتركة لكل الفروع.

| الطريقة | المسار | الصلاحية | ملاحظات |
|---|---|---|---|
| GET | `/media?scope=&folder_id=&search=&type=all\|image\|pdf` | `media.view` | يرجع المجلدات مع عدد العناصر وحتى 3 صور مصغّرة، والملفات، ومسار التنقّل `breadcrumb`، و`can.upload` و`can.manage`. |
| POST | `/media/folders` `{name, parent_id?, scope?}` | `media.upload` | الاسم لا يتكرر في نفس المكان (لا يفرّق بين الأحرف الكبيرة والصغيرة) وبدون `\ / : * ? " < > \|`. |
| POST | `/media/files` (multipart `file`, `folder_id?`, `scope?`) | `media.upload` + `Idempotency-Key` | JPG / PNG / WEBP / PDF حتى 10MB. |
| PATCH / DELETE | `/media/folders/{id}` | `media.manage` | لا يُحذف المجلد إلا إذا كان فارغاً (409 `folder_not_empty`). |
| PATCH / DELETE | `/media/files/{id}` | `media.manage` | |
| GET | `/media/files/{id}/raw` | `media.view` | الملف نفسه. ملفات PDF خاصة وتحتاج تسجيل الدخول وصلاحية الفرع. |

- **الكتابة في المكتبة المشتركة** تحتاج `media.shared`.
- **حقول تقبل ملفاً من المكتبة:**
  - `products.media_file_id`
  - `used-devices.media_ids[]`
  - `purchases.attachment_media_id`
  - `expenses.attachment_media_id`
- **كل حقل يأخذ نسخته الخاصة من الملف،** لذلك حذف الملف أو إعادة تسميته في المكتبة لا يؤثر على الحقول التي استخدمته.
- **إيصال المصروف:** `GET /expenses/{id}/attachment`.

## الجرد (Stocktake)
عدّ المخزون الفعلي في الفرع، ثم اعتماد المدير الذي يصحّح الكميات. جرد مفتوح واحد فقط لكل فرع، والبيع يستمر أثناء العدّ.

`counting` (قيد العدّ) ← `submitted` (بانتظار الاعتماد) ← `approved` (معتمد). المدير يقدر يعيده للعدّ، والإلغاء `cancelled` ممكن قبل الاعتماد.

| الصلاحية | لمن افتراضياً | المعنى |
|---|---|---|
| `stocktake.view` | الكل ما عدا الفني | يرى الجرد وتقدّم العدّ |
| `stocktake.count` | الكل ما عدا الفني | يبدأ الجرد ويعدّ ويرسله للاعتماد |
| `stocktake.approve`🔒 | المالك ومدير الشركة ورئيس الفرع | يرى كميات النظام والفروقات، ويعتمد أو يعيد للعدّ |

| الطريقة | المسار | الصلاحية | ملاحظات |
|---|---|---|---|
| GET | `/stocktakes?branch_id=&status=` | `stocktake.view` | القائمة، الأحدث أولاً. |
| GET | `/stocktakes/categories` | `stocktake.count` | التصنيفات لنموذج البدء (`id`، `name`). |
| POST | `/stocktakes` | `stocktake.count` + `Idempotency-Key` | `{ branch_id?, scope: all\|category\|used\|parts, category_id?, notes? }`. |
| GET | `/stocktakes/{id}` | `stocktake.view` | |
| GET | `/stocktakes/{id}/items?filter=all\|counted\|uncounted\|diff&search=` | `stocktake.view` | `diff` يحتاج `stocktake.approve`. |
| GET | `/stocktakes/{id}/devices?filter=found\|missing\|unexpected&search=` | `stocktake.view` | `missing` يحتاج `stocktake.approve`. |
| POST | `/stocktakes/{id}/scan` | `stocktake.count` + `Idempotency-Key` | `{ code, quantity?, counted_at? }`. الرمز: IMEI1 أو IMEI2 أو السيريال أو باركود المنتج أو SKU. `quantity` للمنتجات بدون IMEI (الافتراضي 1) وتُجمع على ما سبق. |
| PUT | `/stocktakes/{id}/items/{item}` | `stocktake.count` | `{ counted_qty, relative?, counted_at? }`. العدد الكامل، أو `null` ليرجع «لم يُعد». منتجات IMEI تقبل فقط `0` (لا يوجد أي جهاز) أو `null`. `relative = true` إذا كان العدد تصحيحاً لعدّ مستمر (زر − أو + أو التراجع عن مسح) وليس عدّاً جديداً للمنتج. |
| DELETE | `/stocktakes/{id}/devices/{device}` | `stocktake.count` | التراجع عن مسح جهاز. |
| POST | `/stocktakes/{id}/submit` | `stocktake.count` + `Idempotency-Key` | إرسال للاعتماد، وبعده لا يتغيّر العدّ. |
| POST | `/stocktakes/{id}/reopen` | `stocktake.approve` | يرجع للعدّ. |
| POST | `/stocktakes/{id}/approve` | `stocktake.approve` + `Idempotency-Key` | `{ uncounted_as_zero?, notes? }`. يصحّح المخزون كله أو لا شيء. |
| POST | `/stocktakes/{id}/cancel` | `stocktake.count` | `{ reason }`. الجرد المُرسل يحتاج `stocktake.approve`. |
| GET | `/stocktakes/{id}/print` | `stocktake.view` | HTML بمقاس A4: ورقة عدّ، أو تقرير الفروقات لمن يعتمد. |

**العدّ أعمى:** بدون `stocktake.approve` لا يرجع أي من الجواب أو الطباعة كميات النظام (`expected_qty`، `system_qty`) ولا الفروقات ولا الأجهزة الناقصة ولا `totals`، ويكون `blind = true`. التكاليف (`unit_cost`، `cost`، `value`، `missing_cost`، `extra_cost`، `net_cost`) تحتاج أيضاً `products.view_cost`.

جواب المسح:
```json
{
  "kind": "device|product|unexpected|already", "message": "تم عدّ الجهاز",
  "item": { "id": 7, "product": { "id": 3, "name": "..." }, "tracks_imei": true, "counted_qty": 2, "scanned_devices": 2 },
  "device": { "id": 41, "code": "351000000000011", "state": "found", "reason": null, "reason_label": null },
  "progress": { "items": 120, "counted_items": 38, "devices_scanned": 61, "unexpected": 1 }
}
```
`PUT items` و`DELETE devices` يرجعان `{ item, progress }`.

**العدّ المُرسل متأخراً (`counted_at`):** إذا انقطع الاتصال وأُرسل المسح لاحقاً، أرسل معه وقت العدّ الفعلي (ISO 8601) بساعة الخادم: `server_time` في جواب `GET /stocktakes/{id}` يعطي الفرق عن ساعة الجهاز. ثبّت القيمة لحظة المسح ولا تغيّرها عند إعادة الإرسال، لأن نفس `Idempotency-Key` مع محتوى مختلف يُرفض بـ 422. بدون `counted_at` يُعتبر العدّ الآن.

**كيف تُحسب الفروقات:**
- **منتج بدون IMEI:** `system_qty` هي كمية الفرع لحظة العدّ، و`difference = counted_qty − system_qty`. الاعتماد يطبّق **الفرق** على الكمية الحالية، فالبيع بعد العدّ لا يخرّب النتيجة.
- **أساس المقارنة:** أول مسحة أو عدد كامل جديد يقرأ `system_qty`. المسحات التالية و`relative = true` تُبقيه كما هو. العدّ الذي وصل متأخراً (أكثر من 5 ثوانٍ) يُقارن بكمية الفرع وقت `counted_at`.
- **`moved = true`:** المنتج بيع أو استُلم بين مسحة وأخرى، أو بين العدّ ووصوله للخادم، والأفضل إعادة عدّه (`PUT` بالعدد الكامل بدون `relative` يبدأ عدّه من جديد). يظهر مع `filter=diff` حتى لو كان فرقه صفراً، إلى أن يُغلق الجرد.
- **منتج IMEI:** الناقص هو كل جهاز كان في الفرع عند بدء الجرد ولم يُمسح وما زال `in_stock` في نفس الفرع. الجهاز المحجوز لطلب تطبيق يظهر في القائمة بسبب `reserved` ولا يتغيّر.
- **ما لم يُعد:** لا يتغيّر، إلا مع `uncounted_as_zero = true`.
- **`totals`:** `missing_qty` و`extra_qty` موجبان، و`net_cost = extra_cost − missing_cost` (السالب خسارة).

**عند الاعتماد:**
- كل فرق يسجّل حركة مخزون من نوع `stocktake`.
- الجهاز الناقص يصير `lost` مع الحدث `stocktake_lost` في سجل تتبعه. لا يُباع ولا يُنقل ولا يدخل في رأس المال. إذا وُجد لاحقاً: `PATCH /imeis/{id}/status` مع `in_stock` يرجعه للمخزون.
- **الجهاز غير المتوقع** (`unknown` غير مسجل، `sold` مباع، `other_branch` في فرع آخر، `status` تالف أو تحت الفحص أو مفقود) يظهر في القائمة فقط ولا يغيّر المخزون. يُصحَّح بفاتورة شراء أو مرتجع أو نقل.

| الحالة | الكود | متى |
|---|---|---|
| 409 | `stocktake_open` | يوجد جرد مفتوح في الفرع. `context` فيه `id` و`number` |
| 409 | `stocktake_not_counting` / `stocktake_not_submitted` | الخطوة لا تناسب حالة الجرد |
| 409 | `stocktake_processed` | معتمد أو ملغى من قبل، ولا يُطبَّق مرتين |
| 409 | `stocktake_below_zero` | النقص أكبر من الكمية الحالية. `context.products` فيه المنتجات التي تحتاج إعادة عدّ، ولم يتغيّر أي شيء |
| 409 | `stocktake_has_scans` / `stocktake_not_scanned` | تعديل يدوي لمنتج له أجهزة ممسوحة، أو تراجع عن جهاز غير ممسوح |
| 422 | `stocktake_out_of_scope` / `stocktake_scan_device` | المنتج خارج نطاق الجرد، أو منتج IMEI يُعد بمسح أجهزته |

**الصلاحيات بعد التحديث:** `POST /system/update/finish` يضيف مفاتيح الصلاحيات الجديدة ويمنحها لأدوارها الافتراضية، ولا يغيّر ما عدّله المالك على المفاتيح الموجودة.
