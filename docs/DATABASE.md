# XPOS — مخطط قاعدة البيانات (Database Schema)

- محرك القاعدة: **MySQL 8 / MariaDB 10.6+** (utf8mb4).
- كل المبالغ `DECIMAL(14,3)`، لأن الدينار الكويتي فيه 3 خانات عشرية.
- الكميات `DECIMAL(14,3)` حتى تدعم البيع بالوزن. منتجات الـ IMEI كمياتها أعداد صحيحة دائمًا.
- ملفات الـ Migrations في `backend/database/migrations`.

## مخطط العلاقات (ERD مختصر)

```
branches ─┬─< users >── roles >──< permission_role >── permissions
          │                 └──< permission_user (overrides) >──┘
          ├─< branch_stocks >── products >── categories
          ├─< product_imeis ──< imei_histories
          ├─< purchase_invoices ──< purchase_items          (suppliers)
          ├─< sale_invoices ──< sale_items ── product_imeis (customers)
          │        └─< payments
          ├─< cash_sessions ──< payments
          ├─< customer_receipts ──< receipt_allocations >── sale_invoices
          ├─< stock_transfers ──< stock_transfer_items ──< stock_transfer_imeis
          ├─< stock_movements      (سجل كل حركة كمية)
          ├─< stock_adjustments    (تعديل يدوي — عملية حساسة)
          └─< stocktakes ──< stocktake_items ──< stocktake_devices >── product_imeis (الجرد)
customers ──< customer_ledger_entries  (كشف الحساب)
whatsapp_messages, activity_logs, sequences, settings
```

## الجداول

### الأفرع والمستخدمون والصلاحيات
| الجدول | الوصف | أهم الحقول |
|---|---|---|
| `branches` | الأفرع | `code` (فريد)، `name`، `phone`، `address`، `is_active` |
| `roles` | الأدوار | `slug`: owner / company_manager / branch_manager / cashier، `level`، `all_branches` |
| `permissions` | كتالوج الصلاحيات | `key` مثل `sales.void`، `group`، `is_sensitive` |
| `permission_role` | صلاحيات كل دور | `role_id`، `permission_id` |
| `users` | المستخدمون | `username`، `role_id`، `branch_id` (فارغ لمن يرى كل الأفرع)، `is_active` |
| `permission_user` | استثناءات لمستخدم معيّن | `allowed` = true للمنح، false للسحب |

> **قاعدة ثابتة:** الصلاحية الحساسة (`is_sensitive=1`) **لا تُمنح أبدًا للكاشير**. القاعدة مطبّقة في `User::hasPermission()`، فحتى لو أضافها أحد يدويًا في قاعدة البيانات ما تشتغل.

### المنتجات والمخزون
| الجدول | الوصف | أهم الحقول |
|---|---|---|
| `categories` | التصنيفات (شجرية) | `parent_id`، `name`، `image_path` |
| `products` | المنتجات | `name`، `barcode`، `sku`، `image_path`، `cost_price` (آخر سعر شراء)، `sale_price`، `min_sale_price`، `tracks_imei`، `alert_quantity` |
| `branch_stocks` | مخزون مستقل لكل فرع | `branch_id`، `product_id` (فريد معًا)، `quantity`، `avg_cost` (متوسط التكلفة المتحرك)، `sale_price` (سعر خاص بالفرع) |
| `stock_movements` | سجل كل حركة كمية | `type`، `quantity` (موجب أو سالب)، `balance_after`، `unit_cost`، `reference` (morph) |
| `stock_adjustments` | التعديل اليدوي للكميات | `old_quantity`، `new_quantity`، `difference`، `reason` |

أنواع الحركة `stock_movements.type`:
- `purchase`، `purchase_cancel`
- `sale`، `sale_void`، `sale_edit`
- `transfer_out`، `transfer_in`، `transfer_return`
- `adjustment`
- `stocktake` (فرق الجرد عند الاعتماد)

### الـ IMEI والسيريال
| الجدول | الوصف | أهم الحقول |
|---|---|---|
| `product_imeis` | جهاز واحد في كل سطر | `imei` (فريد)، `imei2`، `serial`، `branch_id` (موقعه الحالي)، `status`، `cost`، `purchase_invoice_id`، `purchase_item_id`، `sale_invoice_id`، `sale_item_id`، `customer_id`، `sold_at` |
| `imei_histories` | دورة حياة الجهاز كاملة | `event`، `branch_id`، `from_branch_id`، `to_branch_id`، `reference` (فاتورة شراء أو نقل أو فاتورة بيع)، `customer_id`، `user_id` |

- حالات الجهاز `status`: `in_stock`، `reserved_transfer`، `reserved_app`، `sold`، `returned_inspect`، `defective`، `returned_supplier`، `lost` (مفقود في الجرد: خارج المخزون ورأس المال، ولا يُباع ولا يُنقل حتى يُعثر عليه).
- أحداث الجهاز `event`: `purchased`، `transfer_out`، `transfer_in`، `transfer_rejected`، `sold`، `sale_voided`، `sale_edited`، `adjusted`، `stocktake_lost`.
- `serial` عليه فهرس `xp_product_imeis_serial_idx` لأن الجرد يمسح السيريال أيضًا.

### المشتريات
| الجدول | أهم الحقول |
|---|---|
| `suppliers` | `name`، `phone`، `balance` (المستحق للمورد) |
| `purchase_invoices` | `number`، `supplier_id`، `branch_id`، `invoice_date`، `subtotal`، `discount`، `total`، `paid_amount`، `due_amount`، `status` (posted أو cancelled) |
| `purchase_items` | `product_id`، `quantity`، `unit_cost`، `line_total` |

### المبيعات ونقطة البيع
| الجدول | أهم الحقول |
|---|---|
| `cash_sessions` | صندوق أو وردية: `opening_cash`، `expected_cash`، `counted_cash`، `difference`، `status` |
| `sale_invoices` | `number`، `branch_id`، `user_id`، `customer_id`، `subtotal`، `discount`، `total`، `cost_total` (تكلفة البضاعة المباعة COGS)، `paid_amount`، `due_amount`، `payment_status` (paid / partial / unpaid)، `status` (completed / voided)، `voided_*`، `edited_*`، `public_token` (رابط الواتساب) |
| `sale_items` | `product_id`، `product_imei_id`، `quantity`، `unit_price`، `unit_cost`، `discount`، `line_total` |
| `payments` | كل حركة نقدية: `method` (cash / knet / transfer / wamd / link)، `amount` (بالسالب في حالة الاسترجاع)، `sale_invoice_id` أو `customer_receipt_id`، `cash_session_id` |

**طرق الدفع:**
- **كاش أو كي نت أو تحويل بنكي أو ومض أو رابط دفع:** سطر أو أكثر في جدول `payments`.
- **الدفع المختلط:** أكثر من سطر في `payments` لنفس الفاتورة.
- **الآجل أو الجزئي:** المبلغ غير المدفوع يُحفظ في `due_amount` ويضاف على رصيد العميل في `customers.balance`.

### العملاء والذمم
| الجدول | أهم الحقول |
|---|---|
| `customers` | `name`، `phone` (فريد)، `civil_id`، `balance` (موجب = عليه مبلغ لنا)، `credit_limit` |
| `customer_ledger_entries` | كشف الحساب: `type`، `debit`، `credit`، `balance_after`، `reference` |
| `customer_receipts` | سندات القبض: `number`، `amount`، `method` |
| `receipt_allocations` | توزيع السند على الفواتير المفتوحة (الأقدم أولًا) |

### نقل المخزون
| الجدول | أهم الحقول |
|---|---|
| `stock_transfers` | `number`، `from_branch_id`، `to_branch_id`، `status` (pending = قيد الإرسال، received = تم الاستلام، rejected = مرفوض)، `processed_by`، `reject_reason` |
| `stock_transfer_items` | `product_id`، `quantity`، `unit_cost` (متوسط التكلفة في الفرع المرسل) |
| `stock_transfer_imeis` | الأجهزة المنقولة |

### الجرد
| الجدول | الوصف | أهم الحقول |
|---|---|---|
| `stocktakes` | جرد فرع | `number` (مثل `CNT-B01-2026-000001`)، `branch_id`، `open_branch_id` (فريد، يساوي الفرع ما دام الجرد مفتوحًا ثم يصير فارغًا، فلا يوجد جردان مفتوحان في فرع واحد)، `scope` (all / category / used / parts)، `category_id`، `status` (counting / submitted / approved / cancelled)، `submitted_*`، `approved_*`، `uncounted_as_zero`، `cancel_reason`، والمجاميع النهائية `missing_qty`، `extra_qty`، `missing_cost`، `extra_cost`، `net_cost` (تُحفظ عند الإغلاق فقط) |
| `stocktake_items` | سطر لكل منتج (فريد في الجرد) | `expected_qty` (الكمية عند بدء الجرد)، `counted_qty` (فارغ = لم يُعد)، `system_qty` (كمية الفرع لحظة العدّ)، `baseline_movement_id` (آخر حركة مخزون لحظة العدّ)، `moved` (تحرّك مخزونه أثناء العدّ)، `scanned_devices`، `unit_cost` |
| `stocktake_devices` | سطر لكل جهاز | `code` (فريد في الجرد)، `product_imei_id`، `in_snapshot`، `state` (expected / found / unexpected)، `reason` (unknown / sold / other_branch / status)، `result` (missing / reserved، يُثبَّت عند الإغلاق)، `cost` |

### أخرى
| الجدول | الوصف |
|---|---|
| `whatsapp_messages` | سجل رسائل الواتساب: `status` (queued / sent / failed)، `attempts`، `response` |
| `activity_logs` | سجل تدقيق للعمليات الحساسة (إلغاء، تعديل، تعديل مخزون) |
| `sequences` | ترقيم متسلسل بدون فجوات لكل نوع مستند وفرع وسنة، مثل `SAL-B01-2026-000123` |
| `settings` | إعدادات عامة (مفتاح وقيمة) |

## قواعد حسابية
- **متوسط التكلفة المتحرك (لكل فرع):** `avg = (old_qty × old_avg + qty × cost) ÷ (old_qty + qty)`.
- **خصم فاتورة الشراء:** يُوزَّع على السطور بالنسبة، حتى تكون التكلفة في المخزون صافية.
- **تكلفة البضاعة المباعة (COGS):** للمنتج العادي هي `avg_cost` في الفرع وقت البيع، ولجهاز الـ IMEI هي تكلفة الجهاز نفسه.
- **النقل بين الأفرع:** البضاعة تدخل الفرع المستلم بتكلفة الفرع المرسل.
- **الجرد:** البيع يستمر أثناء العدّ، لذلك يُطبَّق **الفرق** وليس العدد نفسه.
  - المنتج العادي: `difference = counted_qty − system_qty` يُضاف على الكمية الحالية وقت الاعتماد. متوسط التكلفة لا يتغير.
  - الجهاز الناقص (كان في الفرع عند بدء الجرد، ولم يُمسح، وما زال متوفرًا في الفرع): يصير `lost` وتنقص الكمية 1.
  - ما لم يُعد لا يتغير، إلا إذا اختار من يعتمد «اعتبار غير المعدود صفرًا».
- **إلغاء الفاتورة:**
  - يرجع المخزون والـ IMEI.
  - يُسجَّل استرجاع لما دُفع عند الكاشير.
  - يُعكس دين العميل.
  - ما سدده العميل بسندات قبض يبقى رصيدًا دائنًا له.
