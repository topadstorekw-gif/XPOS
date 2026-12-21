<?php

/*
|--------------------------------------------------------------------------
| XPOS Permission Catalogue
|--------------------------------------------------------------------------
| key => [group, name, sensitive]
| "sensitive" permissions can NEVER be granted to the cashier role
| (enforced in App\Models\User::hasPermission), even through user overrides.
*/

return [
    'catalogue' => [
        // Branches
        'branches.view'          => ['branches', 'عرض الأفرع', false],
        'branches.manage'        => ['branches', 'إدارة الأفرع', true],

        // Users & roles
        'users.view'             => ['users', 'عرض المستخدمين', false],
        'users.manage'           => ['users', 'إدارة المستخدمين والصلاحيات', true],

        // Catalogue
        'products.view'          => ['products', 'عرض المنتجات', false],
        'products.create'        => ['products', 'إضافة منتج', false],
        'products.update'        => ['products', 'تعديل منتج', false],
        'products.delete'        => ['products', 'حذف منتج', true],
        'products.view_cost'     => ['products', 'رؤية سعر الشراء', false],
        'products.status'        => ['products', 'تشغيل / إيقاف المنتج', false],
        'categories.manage'      => ['products', 'إدارة التصنيفات', false],

        // Inventory
        'inventory.view'         => ['inventory', 'عرض المخزون', false],
        'inventory.adjust'       => ['inventory', 'تعديل كميات المخزون يدوياً', true],
        'imei.view'              => ['inventory', 'عرض وتتبع IMEI', false],
        // Stocktake (الجرد): the count is blind — only stocktake.approve sees the system's quantities and differences
        'stocktake.view'         => ['inventory', 'عرض الجرد', false],
        'stocktake.count'        => ['inventory', 'إنشاء جرد وعدّ المخزون', false],
        'stocktake.approve'      => ['inventory', 'اعتماد الجرد وتعديل المخزون', true],
        // Used devices (قسم المستعمل)
        'used.view'              => ['used', 'عرض قسم المستعمل', false],
        'used.create'            => ['used', 'شراء جهاز مستعمل (صرف من الصندوق)', false],
        'used.update'            => ['used', 'تعديل بيانات وسعر الجهاز المستعمل', false],
        // Repairs & spare parts (قسم الصيانة)
        'repairs.view'           => ['repairs', 'عرض تذاكر الصيانة', false],
        'repairs.create'         => ['repairs', 'استلام جهاز وفتح تذكرة صيانة (مع العربون)', false],
        'repairs.manage'         => ['repairs', 'تحديث التذكرة: الحالة والفني والتشخيص والأجور', false],
        'repairs.parts'          => ['repairs', 'حجز / إزالة قطع غيار على التذكرة', false],
        'repairs.scrap'          => ['repairs', 'تسجيل قطعة تالفة أثناء الإصلاح', false],
        'repairs.scrap_approve'  => ['repairs', 'اعتماد أو رفض القطع التالفة', true],
        'repairs.price'          => ['repairs', 'تعديل أسعار القطع والخصم على التذكرة', true],
        'repairs.deliver'        => ['repairs', 'تسليم الجهاز وتحصيل فاتورة الصيانة', false],
        'repairs.cancel'         => ['repairs', 'إلغاء / رفض تذكرة صيانة', true],
        'transfers.view'         => ['inventory', 'عرض نقل المخزون', false],
        'transfers.create'       => ['inventory', 'إنشاء نقل مخزون', false],
        'transfers.process'      => ['inventory', 'استلام / رفض نقل مخزون', false],

        // Purchases
        'suppliers.view'         => ['purchases', 'عرض الموردين', false],
        'suppliers.manage'       => ['purchases', 'إدارة الموردين', false],
        'suppliers.delete'       => ['purchases', 'حذف مورد', true],
        'suppliers.payments'     => ['purchases', 'سندات صرف/قبض الموردين', true],
        'purchases.view'         => ['purchases', 'عرض فواتير المشتريات', false],
        'purchases.create'       => ['purchases', 'إنشاء فاتورة مشتريات', false],
        'purchases.cancel'       => ['purchases', 'إلغاء فاتورة مشتريات', true],

        // Sales / POS
        'sales.view'             => ['sales', 'عرض فواتير المبيعات', false],
        'sales.create'           => ['sales', 'إنشاء فاتورة بيع (نقطة البيع)', false],
        'sales.discount'         => ['sales', 'منح خصم', false],
        'sales.below_min_price'  => ['sales', 'البيع بأقل من الحد الأدنى للسعر', true],
        'sales.price_override'   => ['sales', 'موافقة المدير: تعديل السعر يدوياً / البيع بأقل من التكلفة', true],
        'sales.credit'           => ['sales', 'البيع الآجل / الجزئي', false],
        'sales.update'           => ['sales', 'تعديل الفاتورة بعد إصدارها', true],
        'sales.void'             => ['sales', 'إلغاء / حذف الفاتورة', true],
        'sales.send_whatsapp'    => ['sales', 'إرسال الفاتورة واتساب', false],
        'sales.hold'             => ['sales', 'تعليق الطلب واسترجاعه', false],

        // Cash register
        'cash.open_close'        => ['cash', 'فتح وإغلاق الصندوق', false],
        'cash.view_all'          => ['cash', 'عرض صناديق جميع المستخدمين', false],
        'cash.review'            => ['cash', 'مراجعة الورديات واعتماد العجز / الزيادة', true],

        // Returns & warranty
        'returns.view'           => ['returns', 'عرض المرتجعات وفحص الكفالة', false],
        'returns.sales'          => ['returns', 'تسجيل مرتجع مبيعات واسترداد', false],
        'returns.purchases'      => ['returns', 'إرجاع بضاعة للمورد', true],

        // App orders
        'orders.manage'          => ['sales', 'قبول / رفض طلبات التطبيق', false],

        // Customers
        'customers.view'         => ['customers', 'عرض العملاء', false],
        'customers.manage'       => ['customers', 'إضافة وتعديل العملاء', false],
        'customers.delete'       => ['customers', 'حذف العملاء', true],
        'customers.statement'    => ['customers', 'كشف حساب العميل', false],
        'receipts.create'        => ['customers', 'تسجيل سند قبض', false],

        // Reports
        'reports.sales'          => ['reports', 'تقارير المبيعات وطرق الدفع', false],
        'reports.profit'         => ['reports', 'تقارير الأرباح', true],
        'reports.capital'        => ['reports', 'تقارير رأس المال وتقييم المخزون', true],
        'reports.inventory'      => ['reports', 'تقارير حركة المخزون و IMEI', false],
        'expenses.view'          => ['reports', 'عرض المصاريف', false],
        'expenses.manage'        => ['reports', 'إضافة / حذف المصاريف', true],

        // Media library (folder picker for every image / attachment field)
        'media.view'             => ['media', 'عرض مكتبة الصور والملفات', false],
        'media.upload'           => ['media', 'رفع الصور والملفات وإنشاء المجلدات', false],
        'media.manage'           => ['media', 'إعادة تسمية / حذف الملفات والمجلدات', false],
        'media.shared'           => ['media', 'إدارة المكتبة المشتركة لكل الفروع', false],

        // Settings
        'settings.manage'        => ['settings', 'إعدادات النظام', true],
        'audit.view'             => ['settings', 'سجل الرقابة (العمليات الحساسة)', true],
        'licenses.manage'        => ['settings', 'لوحة التراخيص والتحكم المركزي (المالك فقط)', true],
    ],

    /*
    | Default permissions per role. Owner always has everything (implicit).
    */
    'roles' => [
        'owner' => [
            'name' => 'المالك', 'level' => 100, 'all_branches' => true, 'permissions' => ['*'],
        ],
        'company_manager' => [
            'name' => 'مدير الشركة', 'level' => 80, 'all_branches' => true, 'permissions' => ['*', '!licenses.manage'],
        ],
        'branch_manager' => [
            'name' => 'رئيس الفرع', 'level' => 60, 'all_branches' => false,
            'permissions' => ['*', '!branches.manage', '!settings.manage', '!reports.capital', '!licenses.manage', '!media.shared'],
        ],
        'accountant' => [
            'name' => 'محاسب / مخزون', 'level' => 40, 'all_branches' => false,
            'permissions' => [
                'products.view', 'products.view_cost', 'inventory.view', 'inventory.adjust', 'imei.view',
                'transfers.view', 'transfers.create', 'transfers.process',
                'suppliers.view', 'suppliers.manage', 'suppliers.payments', 'purchases.view', 'purchases.create',
                'sales.view', 'customers.view', 'customers.statement',
                'reports.sales', 'reports.profit', 'reports.inventory', 'expenses.view', 'expenses.manage',
                'returns.view', 'returns.purchases', 'cash.view_all',
                'used.view', 'used.create', 'used.update',
                'media.view', 'media.upload', 'media.manage',
                'repairs.view',
                'stocktake.view', 'stocktake.count',
            ],
        ],
        'cashier' => [
            'name' => 'كاشير / بائع', 'level' => 20, 'all_branches' => false,
            'permissions' => [
                'products.view', 'inventory.view', 'imei.view', 'used.view', 'media.view',
                'transfers.view',
                'sales.view', 'sales.create', 'sales.discount', 'sales.credit', 'sales.send_whatsapp', 'sales.hold',
                'cash.open_close', 'returns.view', 'orders.manage',
                'customers.view', 'customers.manage', 'customers.statement', 'receipts.create',
                'repairs.view', 'repairs.create', 'repairs.deliver',
                'stocktake.view', 'stocktake.count',
            ],
        ],
        'technician' => [
            'name' => 'فني صيانة', 'level' => 20, 'all_branches' => false,
            'permissions' => [
                'products.view', 'inventory.view', 'media.view', 'media.upload',
                'repairs.view', 'repairs.create', 'repairs.manage', 'repairs.parts', 'repairs.scrap',
            ],
        ],
    ],
];
