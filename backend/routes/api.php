<?php

use App\Http\Controllers\Api\V1;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| XPOS API v1  —  base: /api/v1
|--------------------------------------------------------------------------
| Every authenticated route passes through:
|   license  → central license validation (HTTP 423 LICENSE_LOCKED when blocked)
|   auth     → Sanctum bearer token
|   active   → user / branch not disabled
|   permission:<key> → fine-grained RBAC (HTTP 403)
*/

Route::prefix('v1')->group(function () {

    // ---------------------------------------------------------------- public
    Route::get('license/status', [V1\LicenseController::class, 'status']);

    // First-time setup (company registration) — only while no user exists
    Route::get('setup/status', [V1\SetupController::class, 'status']);
    Route::post('setup', [V1\SetupController::class, 'store'])->middleware('throttle:10,1');
    Route::get('public/invoices/{token}', [V1\PublicInvoiceController::class, 'show'])->middleware('throttle:60,1');
    Route::post('whatsapp/webhook/status', [V1\WhatsappController::class, 'statusCallback'])->middleware('throttle:120,1');

    Route::middleware('license')->group(function () {
        // Central license server answer (vendor installation only, server mode)
        Route::post('licenses/verify', [V1\LicenseServerController::class, 'verify'])->middleware('throttle:120,1');
        Route::post('auth/login', [V1\AuthController::class, 'login'])->middleware('throttle:login');
        // Store / home page images + media_version (no login, never cached)
        Route::get('media/home', [V1\MediaController::class, 'home'])->middleware('throttle:120,1');

        Route::middleware(['auth:sanctum', 'active', 'throttle:api'])->group(function () {

            // ---------------------------------------------------------- auth
            Route::get('auth/me', [V1\AuthController::class, 'me']);
            Route::post('auth/logout', [V1\AuthController::class, 'logout']);
            Route::put('auth/password', [V1\AuthController::class, 'changePassword']);
            Route::post('auth/manager-override', [V1\ControlController::class, 'override'])->middleware(['permission:sales.create|repairs.parts', 'throttle:login']);
            Route::post('license/refresh', [V1\LicenseController::class, 'refresh']);

            // ------------------------------------------------------ branches
            Route::get('branches', [V1\BranchController::class, 'index'])->middleware('permission:branches.view');
            Route::get('branches/{branch}', [V1\BranchController::class, 'show'])->middleware('permission:branches.view');
            Route::middleware('permission:branches.manage')->group(function () {
                Route::post('branches', [V1\BranchController::class, 'store']);
                Route::put('branches/{branch}', [V1\BranchController::class, 'update']);
                Route::patch('branches/{branch}/status', [V1\BranchController::class, 'status']);
                Route::patch('branches/{branch}/main', [V1\BranchController::class, 'main']);
                Route::delete('branches/{branch}', [V1\BranchController::class, 'destroy']);
            });

            // ------------------------------------------------- users & roles
            Route::get('users', [V1\UserController::class, 'index'])->middleware('permission:users.view');
            Route::get('users/{user}', [V1\UserController::class, 'show'])->middleware('permission:users.view');
            Route::middleware('permission:users.manage')->group(function () {
                Route::post('users', [V1\UserController::class, 'store']);
                Route::put('users/{user}', [V1\UserController::class, 'update']);
                Route::delete('users/{user}', [V1\UserController::class, 'destroy']);
                Route::put('users/{user}/permissions', [V1\UserController::class, 'updatePermissions']);
                Route::patch('users/{user}/status', [V1\UserController::class, 'status']);
                Route::post('users/{user}/reset-password', [V1\UserController::class, 'resetPassword']);
                Route::post('users/{user}/revoke-sessions', [V1\UserController::class, 'revokeSessions']);
                Route::get('roles', [V1\RoleController::class, 'index']);
                Route::put('roles/{role}/permissions', [V1\RoleController::class, 'syncPermissions']);
                Route::get('permissions', [V1\RoleController::class, 'permissions']);
            });

            // ---------------------------------------------- catalogue
            Route::get('categories', [V1\CategoryController::class, 'index'])->middleware('permission:products.view');
            Route::middleware('permission:categories.manage')->group(function () {
                Route::post('categories', [V1\CategoryController::class, 'store']);
                Route::post('categories/{category}', [V1\CategoryController::class, 'update']); // POST for multipart image
                Route::put('categories/{category}', [V1\CategoryController::class, 'update']);
                Route::delete('categories/{category}', [V1\CategoryController::class, 'destroy']);
            });

            Route::get('products', [V1\ProductController::class, 'index'])->middleware('permission:products.view');
            Route::get('products/summary', [V1\ProductController::class, 'summary'])->middleware('permission:products.view');
            Route::get('brands', [V1\BrandController::class, 'index'])->middleware('permission:products.view');
            Route::post('brands', [V1\BrandController::class, 'store'])->middleware('permission:categories.manage');
            Route::patch('products/{product}/status', [V1\ProductController::class, 'status'])->middleware('permission:products.status');
            Route::get('products/lookup/{code}', [V1\ProductController::class, 'lookup'])->middleware('permission:products.view');
            Route::get('products/{product}', [V1\ProductController::class, 'show'])->middleware('permission:products.view');
            Route::post('products', [V1\ProductController::class, 'store'])->middleware('permission:products.create');
            Route::post('products/{product}', [V1\ProductController::class, 'update'])->middleware('permission:products.update'); // multipart
            Route::put('products/{product}', [V1\ProductController::class, 'update'])->middleware('permission:products.update');
            Route::put('products/{product}/branch-price', [V1\ProductController::class, 'branchPrice'])->middleware('permission:products.update');
            Route::get('products/{product}/price-history', [V1\ProductController::class, 'priceHistory'])->middleware('permission:products.view_cost');
            Route::delete('products/{product}', [V1\ProductController::class, 'destroy'])->middleware('permission:products.delete');

            // ---------------------------------------------- inventory & IMEI
            Route::get('inventory', [V1\InventoryController::class, 'index'])->middleware('permission:inventory.view');
            Route::get('inventory/movements', [V1\InventoryController::class, 'movements'])->middleware('permission:inventory.view');
            Route::get('inventory/adjustments', [V1\InventoryController::class, 'adjustments'])->middleware('permission:inventory.view');
            Route::post('inventory/adjust', [V1\InventoryController::class, 'adjust'])->middleware('permission:inventory.adjust');

            // ---------------------------------------------- used devices (قسم المستعمل)
            Route::get('used-devices', [V1\UsedDeviceController::class, 'index'])->middleware(['permission:used.view', 'throttle:search']);
            Route::get('used-devices/counts', [V1\UsedDeviceController::class, 'counts'])->middleware('permission:used.view');
            Route::get('used-devices/{usedDevice}', [V1\UsedDeviceController::class, 'show'])->middleware('permission:used.view');
            // ---------------------------------------------------------- media library (folder picker)
            Route::get('media', [V1\MediaLibraryController::class, 'index'])->middleware('permission:media.view');
            Route::get('media/files/{file}/raw', [V1\MediaLibraryController::class, 'raw'])->middleware('permission:media.view');
            Route::post('media/folders', [V1\MediaLibraryController::class, 'storeFolder'])->middleware(['permission:media.upload', 'throttle:sensitive']);
            Route::post('media/files', [V1\MediaLibraryController::class, 'storeFile'])->middleware(['permission:media.upload', 'idempotent', 'throttle:sensitive']);
            Route::patch('media/folders/{folder}', [V1\MediaLibraryController::class, 'updateFolder'])->middleware('permission:media.manage');
            Route::delete('media/folders/{folder}', [V1\MediaLibraryController::class, 'destroyFolder'])->middleware('permission:media.manage');
            Route::patch('media/files/{file}', [V1\MediaLibraryController::class, 'updateFile'])->middleware('permission:media.manage');
            Route::delete('media/files/{file}', [V1\MediaLibraryController::class, 'destroyFile'])->middleware('permission:media.manage');

            Route::post('used-devices', [V1\UsedDeviceController::class, 'store'])->middleware(['permission:used.create', 'idempotent', 'throttle:sensitive']);
            Route::put('used-devices/{usedDevice}', [V1\UsedDeviceController::class, 'update'])->middleware('permission:used.update');

            // ---------------------------------------------- repairs & spare parts (قسم الصيانة)
            Route::get('repairs', [V1\RepairController::class, 'index'])->middleware(['permission:repairs.view', 'throttle:search']);
            Route::get('repairs/meta', [V1\RepairController::class, 'meta'])->middleware('permission:repairs.view');
            Route::get('repairs/scraps', [V1\RepairController::class, 'scraps'])->middleware('permission:repairs.view');
            Route::post('repairs/scraps/{scrap}/decide', [V1\RepairController::class, 'decideScrap'])->middleware(['permission:repairs.scrap_approve', 'idempotent', 'throttle:sensitive']);
            Route::get('repairs/{repair}', [V1\RepairController::class, 'show'])->middleware('permission:repairs.view');
            Route::get('repairs/{repair}/print', [V1\RepairController::class, 'print'])->middleware('permission:repairs.view');
            Route::post('repairs', [V1\RepairController::class, 'store'])->middleware(['permission:repairs.create', 'idempotent', 'throttle:sensitive']);
            Route::post('repairs/{repair}', [V1\RepairController::class, 'update'])->middleware('permission:repairs.manage'); // multipart photos
            Route::put('repairs/{repair}', [V1\RepairController::class, 'update'])->middleware('permission:repairs.manage');
            Route::post('repairs/{repair}/status', [V1\RepairController::class, 'status'])->middleware('permission:repairs.manage');
            Route::post('repairs/{repair}/quote', [V1\RepairController::class, 'quote'])->middleware('permission:repairs.manage');
            Route::post('repairs/{repair}/deposit', [V1\RepairController::class, 'deposit'])->middleware(['permission:repairs.create', 'idempotent', 'throttle:sensitive']);
            Route::post('repairs/{repair}/parts', [V1\RepairController::class, 'addPart'])->middleware(['permission:repairs.parts', 'idempotent', 'throttle:sensitive']);
            Route::put('repairs/{repair}/parts/{part}', [V1\RepairController::class, 'updatePart'])->middleware('permission:repairs.price');
            Route::delete('repairs/{repair}/parts/{part}', [V1\RepairController::class, 'removePart'])->middleware('permission:repairs.parts');
            Route::post('repairs/{repair}/parts/{part}/scrap', [V1\RepairController::class, 'scrap'])->middleware(['permission:repairs.scrap', 'idempotent', 'throttle:sensitive']);
            Route::post('repairs/{repair}/deliver', [V1\RepairController::class, 'deliver'])->middleware(['permission:repairs.deliver', 'idempotent', 'throttle:sensitive']);
            Route::post('repairs/{repair}/cancel', [V1\RepairController::class, 'cancel'])->middleware(['permission:repairs.cancel', 'idempotent', 'throttle:sensitive']);

            Route::get('imeis', [V1\ImeiController::class, 'index'])->middleware(['permission:imei.view', 'throttle:search']);
            Route::get('imeis/statuses', [V1\ImeiController::class, 'statuses'])->middleware('permission:imei.view');
            Route::get('imeis/labels', [V1\ImeiController::class, 'labels'])->middleware('permission:imei.view');
            Route::get('imeis/{imei}/history', [V1\ImeiController::class, 'history'])->middleware(['permission:imei.view', 'throttle:search']);
            Route::patch('imeis/{productImei}/status', [V1\ImeiController::class, 'updateStatus'])->middleware('permission:inventory.adjust');

            Route::get('transfers', [V1\StockTransferController::class, 'index'])->middleware('permission:transfers.view');
            Route::get('transfers/{transfer}', [V1\StockTransferController::class, 'show'])->middleware('permission:transfers.view');
            Route::post('transfers', [V1\StockTransferController::class, 'store'])->middleware(['permission:transfers.create', 'idempotent', 'throttle:sensitive']);
            Route::post('transfers/{transfer}/receive', [V1\StockTransferController::class, 'receive'])->middleware('permission:transfers.process');
            Route::post('transfers/{transfer}/reject', [V1\StockTransferController::class, 'reject'])->middleware('permission:transfers.process');

            // ---------------------------------------------- stocktake (الجرد): blind count, approved by a manager
            Route::get('stocktakes', [V1\StocktakeController::class, 'index'])->middleware('permission:stocktake.view');
            Route::get('stocktakes/categories', [V1\StocktakeController::class, 'categories'])->middleware('permission:stocktake.count');
            Route::post('stocktakes', [V1\StocktakeController::class, 'store'])->middleware(['permission:stocktake.count', 'idempotent', 'throttle:sensitive']);
            Route::get('stocktakes/{stocktake}', [V1\StocktakeController::class, 'show'])->middleware('permission:stocktake.view');
            Route::get('stocktakes/{stocktake}/items', [V1\StocktakeController::class, 'items'])->middleware('permission:stocktake.view');
            Route::get('stocktakes/{stocktake}/devices', [V1\StocktakeController::class, 'devices'])->middleware('permission:stocktake.view');
            Route::get('stocktakes/{stocktake}/print', [V1\StocktakeController::class, 'print'])->middleware('permission:stocktake.view');
            // no "sensitive" throttle on scan: a scanner reads more than one code a second
            Route::post('stocktakes/{stocktake}/scan', [V1\StocktakeController::class, 'scan'])->middleware(['permission:stocktake.count', 'idempotent']);
            Route::put('stocktakes/{stocktake}/items/{item}', [V1\StocktakeController::class, 'updateItem'])->middleware('permission:stocktake.count');
            Route::delete('stocktakes/{stocktake}/devices/{device}', [V1\StocktakeController::class, 'destroyDevice'])->middleware('permission:stocktake.count');
            Route::post('stocktakes/{stocktake}/submit', [V1\StocktakeController::class, 'submit'])->middleware(['permission:stocktake.count', 'idempotent', 'throttle:sensitive']);
            Route::post('stocktakes/{stocktake}/cancel', [V1\StocktakeController::class, 'cancel'])->middleware('permission:stocktake.count'); // submitted: stocktake.approve too
            Route::post('stocktakes/{stocktake}/reopen', [V1\StocktakeController::class, 'reopen'])->middleware('permission:stocktake.approve');
            Route::post('stocktakes/{stocktake}/approve', [V1\StocktakeController::class, 'approve'])->middleware(['permission:stocktake.approve', 'idempotent', 'throttle:sensitive']); // SENSITIVE

            // ---------------------------------------------- purchases
            Route::middleware('permission:suppliers.view')->group(function () {
                Route::get('suppliers', [V1\SupplierController::class, 'index']);
                Route::get('suppliers/summary', [V1\SupplierController::class, 'summary']);
                Route::get('suppliers/{supplier}', [V1\SupplierController::class, 'show']);
                Route::get('suppliers/{supplier}/statement', [V1\SupplierController::class, 'statement']);
                Route::get('suppliers/{supplier}/invoices', [V1\SupplierController::class, 'invoices']);
                Route::get('suppliers/{supplier}/products', [V1\SupplierController::class, 'products']);
                Route::get('suppliers/{supplier}/devices', [V1\SupplierController::class, 'devices']);
            });
            Route::middleware('permission:suppliers.manage')->group(function () {
                Route::post('suppliers', [V1\SupplierController::class, 'store']);
                Route::put('suppliers/{supplier}', [V1\SupplierController::class, 'update']);
                Route::patch('suppliers/{supplier}/status', [V1\SupplierController::class, 'status']);
            });
            Route::delete('suppliers/{supplier}', [V1\SupplierController::class, 'destroy'])->middleware('permission:suppliers.delete');
            Route::post('suppliers/{supplier}/payments', [V1\SupplierController::class, 'payment'])->middleware(['permission:suppliers.payments', 'idempotent', 'throttle:sensitive']);

            Route::get('purchases', [V1\PurchaseController::class, 'index'])->middleware('permission:purchases.view');
            Route::get('purchases/{purchase}', [V1\PurchaseController::class, 'show'])->middleware('permission:purchases.view');
            Route::get('purchases/{purchase}/attachment', [V1\PurchaseController::class, 'attachment'])->middleware('permission:purchases.view');
            Route::post('purchases', [V1\PurchaseController::class, 'store'])->middleware(['permission:purchases.create', 'idempotent', 'throttle:sensitive']);
            Route::post('purchases/{purchase}/cancel', [V1\PurchaseController::class, 'cancel'])->middleware('permission:purchases.cancel');

            // ---------------------------------------------- POS / sales
            Route::get('sales', [V1\SaleController::class, 'index'])->middleware('permission:sales.view');
            Route::get('sales/counts', [V1\SaleController::class, 'counts'])->middleware('permission:sales.view');
            Route::get('sales/sellers', [V1\SaleController::class, 'sellers'])->middleware('permission:sales.view');
            Route::get('sales/last', [V1\SaleController::class, 'last'])->middleware('permission:sales.view');
            Route::get('sales/{sale}', [V1\SaleController::class, 'show'])->middleware('permission:sales.view');
            Route::post('sales', [V1\SaleController::class, 'store'])->middleware(['permission:sales.create', 'idempotent', 'throttle:sensitive']);
            Route::put('sales/{sale}', [V1\SaleController::class, 'update'])->middleware('permission:sales.update');   // SENSITIVE
            Route::delete('sales/{sale}', [V1\SaleController::class, 'destroy'])->middleware('permission:sales.void'); // SENSITIVE
            Route::get('sales/{sale}/print', [V1\SaleController::class, 'print'])->middleware('permission:sales.view');
            Route::post('sales/{sale}/payments', [V1\SaleController::class, 'pay'])->middleware(['permission:receipts.create', 'idempotent', 'throttle:sensitive']);
            Route::post('sales/{sale}/whatsapp', [V1\SaleController::class, 'sendWhatsapp'])->middleware('permission:sales.send_whatsapp');

            // Parked (held) orders — shared by all devices of the branch
            Route::middleware('permission:sales.hold')->group(function () {
                Route::get('held-orders', [V1\HeldOrderController::class, 'index']);
                Route::post('held-orders', [V1\HeldOrderController::class, 'store']);
                Route::post('held-orders/{heldOrder}/resume', [V1\HeldOrderController::class, 'resume']);
                Route::post('held-orders/{heldOrder}/cancel', [V1\HeldOrderController::class, 'cancel']);
            });

            Route::middleware('permission:cash.open_close')->group(function () {
                Route::get('cash-sessions', [V1\CashSessionController::class, 'index']);
                Route::get('cash-sessions/current', [V1\CashSessionController::class, 'current']);
                Route::post('cash-sessions/open', [V1\CashSessionController::class, 'open']);
                Route::get('cash-sessions/{cashSession}', [V1\CashSessionController::class, 'show']);
                Route::post('cash-sessions/{cashSession}/close', [V1\CashSessionController::class, 'close']);
            });
            Route::post('cash-sessions/{cashSession}/review', [V1\CashSessionController::class, 'review'])->middleware('permission:cash.review');
            Route::post('cash-sessions/drawer-open', [V1\ControlController::class, 'drawerOpen'])->middleware(['permission:cash.open_close', 'idempotent', 'throttle:sensitive']);
            Route::post('pos/events', [V1\ControlController::class, 'posEvent'])->middleware(['permission:sales.create', 'throttle:search']);

            // ---------------------------------------------- returns & warranty
            Route::middleware('permission:returns.view')->group(function () {
                Route::get('returns/lookup', [V1\ReturnController::class, 'lookup'])->middleware('throttle:search');
                Route::get('returns/invoice/{sale}', [V1\ReturnController::class, 'invoice']);
                Route::get('returns/sales', [V1\ReturnController::class, 'sales']);
                Route::get('returns/purchases', [V1\ReturnController::class, 'purchases']);
                Route::get('warranty', [V1\ReturnController::class, 'warrantySearch'])->middleware('throttle:search');
                Route::get('warranty/{imei}', [V1\ReturnController::class, 'warranty'])->middleware('throttle:search');
            });
            Route::post('returns/sales', [V1\ReturnController::class, 'storeSale'])->middleware(['permission:returns.sales', 'idempotent', 'throttle:sensitive']);
            Route::post('returns/purchases', [V1\ReturnController::class, 'storePurchase'])->middleware(['permission:returns.purchases', 'idempotent', 'throttle:sensitive']);

            // ---------------------------------------------- app orders (store app)
            Route::post('app-orders', [V1\AppOrderController::class, 'store'])->middleware(['permission:sales.create', 'idempotent', 'throttle:sensitive']);
            Route::middleware('permission:orders.manage')->group(function () {
                Route::get('app-orders', [V1\AppOrderController::class, 'index']);
                Route::post('app-orders/{appOrder}/accept', [V1\AppOrderController::class, 'accept'])->middleware(['idempotent', 'throttle:sensitive']);
                Route::post('app-orders/{appOrder}/reject', [V1\AppOrderController::class, 'reject']);
            });

            // ---------------------------------------------- home, notifications, audit, settings, backups
            Route::get('home', [V1\HomeController::class, 'index']); // each block follows the user's permissions
            Route::get('notifications', [V1\NotificationController::class, 'index']);
            Route::get('audit-logs', [V1\AuditLogController::class, 'index'])->middleware('permission:audit.view');
            Route::get('audit-logs/actions', [V1\AuditLogController::class, 'actions'])->middleware('permission:audit.view');
            Route::get('settings', [V1\SettingsController::class, 'show']);
            Route::put('settings', [V1\SettingsController::class, 'update'])->middleware('permission:settings.manage');
            Route::middleware('permission:settings.manage')->group(function () {
                Route::get('backups', [V1\BackupController::class, 'index']);
                Route::post('backups', [V1\BackupController::class, 'store']);
                Route::get('backups/{backup}/download', [V1\BackupController::class, 'download']);
                Route::post('backups/restore', [V1\BackupController::class, 'restore']);
                Route::get('system/update', [V1\SystemUpdateController::class, 'check']);
                Route::post('system/update', [V1\SystemUpdateController::class, 'apply'])->middleware('throttle:sensitive');
                Route::post('system/update/finish', [V1\SystemUpdateController::class, 'finish']);
                Route::post('system/media/publish', [V1\MediaController::class, 'publish'])->middleware(['idempotent', 'throttle:sensitive']);
            });

            Route::get('whatsapp/messages', [V1\WhatsappController::class, 'index'])->middleware('permission:sales.send_whatsapp');
            Route::post('whatsapp/messages/{message}/retry', [V1\WhatsappController::class, 'retry'])->middleware('permission:sales.send_whatsapp');

            // ---------------------------------------------- customers & receivables
            Route::get('customers', [V1\CustomerController::class, 'index'])->middleware('permission:customers.view');
            Route::get('customers/summary', [V1\CustomerController::class, 'summary'])->middleware('permission:customers.view');
            Route::get('customers/{customer}', [V1\CustomerController::class, 'show'])->middleware('permission:customers.view');
            Route::get('customers/{customer}/invoices', [V1\CustomerController::class, 'invoices'])->middleware('permission:customers.view');
            Route::get('customers/{customer}/imeis', [V1\CustomerController::class, 'imeis'])->middleware('permission:customers.view');
            Route::get('customers/{customer}/products', [V1\CustomerController::class, 'products'])->middleware('permission:customers.view');
            Route::get('customers/{customer}/returns', [V1\CustomerController::class, 'returns'])->middleware('permission:customers.view');
            Route::get('customers/{customer}/statement/print', [V1\CustomerController::class, 'statementPrint'])->middleware('permission:customers.statement');
            Route::get('customers/{customer}/statement', [V1\CustomerController::class, 'statement'])->middleware('permission:customers.statement');
            Route::post('customers', [V1\CustomerController::class, 'store'])->middleware('permission:customers.manage');
            Route::put('customers/{customer}', [V1\CustomerController::class, 'update'])->middleware('permission:customers.manage');
            Route::delete('customers/{customer}', [V1\CustomerController::class, 'destroy'])->middleware('permission:customers.delete');

            Route::post('customers/{customer}/receipts', [V1\CustomerReceiptController::class, 'store'])->middleware(['permission:receipts.create', 'idempotent', 'throttle:sensitive']);
            Route::get('receipts', [V1\CustomerReceiptController::class, 'index'])->middleware('permission:customers.view');
            Route::get('receipts/{receipt}', [V1\CustomerReceiptController::class, 'show'])->middleware('permission:customers.view');

            // ---------------------------------------------- reports
            Route::prefix('reports')->group(function () {
                Route::get('dashboard', [V1\ReportController::class, 'dashboard'])->middleware('permission:reports.sales');
                Route::get('profit', [V1\ReportController::class, 'profit'])->middleware('permission:reports.profit');
                Route::get('profit/products', [V1\ReportController::class, 'productSales'])->middleware('permission:reports.profit');
                Route::get('cashiers', [V1\ReportController::class, 'cashiers'])->middleware('permission:reports.profit');
                Route::get('capital', [V1\ReportController::class, 'capital'])->middleware('permission:reports.capital');
                Route::get('capital/breakdown', [V1\ReportController::class, 'capitalBreakdown'])->middleware('permission:reports.capital');
                Route::get('payment-methods', [V1\ReportController::class, 'paymentMethods'])->middleware('permission:reports.sales');
                Route::get('stock-movements', [V1\ReportController::class, 'stockMovements'])->middleware('permission:reports.inventory');
                Route::get('imeis', [V1\ReportController::class, 'imeis'])->middleware('permission:reports.inventory');
                Route::get('repairs', [V1\ReportController::class, 'repairs'])->middleware('permission:reports.profit');
            });

            // ---------------------------------------------- expenses
            Route::get('expenses', [V1\ExpenseController::class, 'index'])->middleware('permission:expenses.view');
            Route::post('expenses', [V1\ExpenseController::class, 'store'])->middleware(['permission:expenses.manage', 'idempotent', 'throttle:sensitive']);
            Route::delete('expenses/{expense}', [V1\ExpenseController::class, 'destroy'])->middleware('permission:expenses.manage');
            Route::get('expenses/{expense}/attachment', [V1\ExpenseController::class, 'attachment'])->middleware('permission:expenses.view');

            // ---------------------------------------------- license admin (owner only)
            Route::prefix('license-admin')->middleware('permission:licenses.manage')->group(function () {
                Route::get('overview', [V1\LicenseAdminController::class, 'overview']);
                Route::get('licenses', [V1\LicenseAdminController::class, 'index']);
                Route::post('licenses', [V1\LicenseAdminController::class, 'store']);
                Route::put('licenses/{license}', [V1\LicenseAdminController::class, 'update']);
                Route::patch('licenses/{license}/status', [V1\LicenseAdminController::class, 'status']);
                Route::post('licenses/{license}/renew', [V1\LicenseAdminController::class, 'renew']);
                Route::post('licenses/{license}/regenerate', [V1\LicenseAdminController::class, 'regenerate']);
                Route::get('audit', [V1\LicenseAdminController::class, 'audit']);
            });
        });
    });
});
