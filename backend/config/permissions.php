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
        'categories.manage'      => ['products', 'إدارة التصنيفات', false],

        // Inventory
        'inventory.view'         => ['inventory', 'عرض المخزون', false],
        'inventory.adjust'       => ['inventory', 'تعديل كميات المخزون يدوياً', true],
        'imei.view'              => ['inventory', 'عرض وتتبع IMEI', false],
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
        'sales.credit'           => ['sales', 'البيع الآجل / الجزئي', false],
        'sales.update'           => ['sales', 'تعديل الفاتورة بعد إصدارها', true],
        'sales.void'             => ['sales', 'إلغاء / حذف الفاتورة', true],
        'sales.send_whatsapp'    => ['sales', 'إرسال الفاتورة واتساب', false],

        // Cash register
        'cash.open_close'        => ['cash', 'فتح وإغلاق الصندوق', false],
        'cash.view_all'          => ['cash', 'عرض صناديق جميع المستخدمين', false],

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

        // Settings
        'settings.manage'        => ['settings', 'إعدادات النظام', true],
    ],

    /*
    | Default permissions per role. Owner always has everything (implicit).
    */
    'roles' => [
        'owner' => [
            'name' => 'المالك', 'level' => 100, 'all_branches' => true, 'permissions' => ['*'],
        ],
        'company_manager' => [
            'name' => 'مدير الشركة', 'level' => 80, 'all_branches' => true, 'permissions' => ['*'],
        ],
        'branch_manager' => [
            'name' => 'رئيس الفرع', 'level' => 60, 'all_branches' => false,
            'permissions' => ['*', '!branches.manage', '!settings.manage', '!reports.capital'],
        ],
        'cashier' => [
            'name' => 'كاشير / بائع', 'level' => 20, 'all_branches' => false,
            'permissions' => [
                'products.view', 'inventory.view', 'imei.view',
                'transfers.view',
                'sales.view', 'sales.create', 'sales.discount', 'sales.credit', 'sales.send_whatsapp',
                'cash.open_close',
                'customers.view', 'customers.manage', 'customers.statement', 'receipts.create',
            ],
        ],
    ],
];
