<?php
/**
 * XPOS — Build-time License Guard verification.
 *
 * Fails (exit 1) if any mandatory license binding point was removed or weakened.
 * Runs automatically in scripts/build-encrypted.sh BEFORE encoding, and in the test-suite.
 *
 *   php scripts/verify-license-guard.php [--root=backend] [--built]
 *     --built : also require the baked build values (encoded customer build)
 */

$opts = getopt('', ['root::', 'built']);
$root = rtrim($opts['root'] ?? __DIR__.'/../backend', '/');
$built = array_key_exists('built', $opts);
$errors = [];

$read = function (string $rel) use ($root, &$errors): string {
    $path = "$root/$rel";
    if (! is_file($path)) {
        $errors[] = "missing file: $rel";

        return '';
    }

    return file_get_contents($path);
};

/** Returns the body of method $name in PHP source, or null. */
$methodBody = function (string $src, string $name): ?string {
    $tokens = token_get_all($src);
    $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        if (is_array($tokens[$i]) && $tokens[$i][0] === T_FUNCTION) {
            for ($j = $i + 1; $j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE; $j++);
            if (! (is_array($tokens[$j]) && $tokens[$j][1] === $name)) {
                continue;
            }
            for (; $j < $n && $tokens[$j] !== '{' && $tokens[$j] !== ';'; $j++);
            if ($j >= $n || $tokens[$j] === ';') {
                return null;
            }
            $depth = 0;
            $body = '';
            for (; $j < $n; $j++) {
                $t = is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
                if ($t === '{' || (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                    $depth++;
                } elseif ($t === '}') {
                    $depth--;
                }
                $body .= $t;
                if ($depth === 0) {
                    return $body;
                }
            }
        }
    }

    return null;
};

// ---------------------------------------------------------------- 1. guard calls in every core module
$bindings = [
    'app/Services/SaleService.php' => ['sales', ['checkout', 'update', 'void']],
    'app/Services/HeldOrderService.php' => ['sales', ['hold', 'resume', 'cancel']],
    'app/Http/Controllers/Api/V1/SaleController.php' => ['sales', ['index', 'counts', 'sellers', 'show', 'print', 'pay']],
    'app/Services/PurchaseService.php' => ['purchases', ['create', 'cancel']],
    'app/Services/SupplierAccountService.php' => ['purchases', ['credit', 'debit', 'opening', 'voucher', 'statement']],
    'app/Http/Controllers/Api/V1/SupplierController.php' => ['purchases', ['index', 'summary', 'show', 'store', 'update', 'status', 'destroy', 'statement', 'invoices', 'products', 'devices', 'payment']],
    'app/Http/Controllers/Api/V1/PurchaseController.php' => ['purchases', ['index', 'show', 'attachment', 'store', 'cancel']],
    'app/Services/InventoryService.php' => ['inventory', ['lockStock', 'increase', 'decrease', 'adjust', 'stocktake']],
    'app/Services/StocktakeService.php' => ['inventory', ['start', 'scan', 'setCount', 'unscan', 'submit', 'reopen', 'approve', 'cancel', 'progress', 'totals', 'items', 'devices']],
    'app/Http/Controllers/Api/V1/StocktakeController.php' => ['inventory', ['index', 'categories', 'store', 'show', 'items', 'devices', 'scan', 'updateItem', 'destroyDevice', 'submit', 'reopen', 'approve', 'cancel', 'print']],
    'app/Services/ImeiService.php' => ['imei', ['assertNew', 'lockAvailable', 'log', 'trace']],
    'app/Services/StockTransferService.php' => ['transfers', ['create', 'receive', 'reject']],
    'app/Services/CustomerAccountService.php' => ['customers', ['debit', 'credit', 'assertCreditAllowed', 'receive', 'statement']],
    'app/Services/CustomerProfileService.php' => ['customers', ['query', 'list', 'summary', 'profile', 'products', 'devices', 'returns']],
    'app/Http/Controllers/Api/V1/CustomerController.php' => ['customers', ['index', 'summary', 'show', 'store', 'update', 'destroy', 'invoices', 'products', 'imeis', 'returns', 'statement', 'statementPrint']],
    'app/Http/Controllers/Api/V1/CustomerReceiptController.php' => ['customers', ['index', 'show', 'store']],
    'app/Services/ProductService.php' => ['inventory', ['create', 'update', 'setActive', 'receive']],
    'app/Http/Controllers/Api/V1/ProductController.php' => ['inventory', ['index', 'summary', 'lookup', 'show', 'store', 'update', 'status', 'branchPrice', 'destroy']],
    'app/Http/Controllers/Api/V1/BrandController.php' => ['inventory', ['index', 'store']],
    'app/Http/Controllers/Api/V1/CategoryController.php' => ['inventory', ['index', 'store', 'update', 'destroy']],
    'app/Http/Controllers/Api/V1/ImeiController.php' => ['imei', ['index', 'statuses', 'history', 'updateStatus']],
    'app/Services/CashSessionService.php' => ['cash', ['current', 'sessionFor', 'open', 'summary', 'review', 'close']],
    'app/Services/ReportService.php' => ['reports', ['profit', 'productSales', 'cashiers', 'capital', 'capitalBreakdown', 'paymentMethods', 'stockMovements', 'imeiReport', 'dashboard', 'repairs']],
    'app/Services/RepairService.php' => ['repairs', ['create', 'update', 'setStatus', 'quote', 'customerDecision', 'addPart', 'updatePart', 'removePart', 'reportScrap', 'decideScrap', 'addDeposit', 'deliver', 'cancel']],
    'app/Http/Controllers/Api/V1/RepairController.php' => ['repairs', ['index', 'meta', 'show', 'store', 'update', 'status', 'quote', 'deposit', 'addPart', 'updatePart', 'removePart', 'scrap', 'scraps', 'decideScrap', 'deliver', 'cancel', 'print']],
    'app/Http/Controllers/Api/V1/AuthController.php' => ['auth', ['login', 'me']],
    'app/Http/Controllers/Api/V1/LicenseController.php' => ['settings', ['refresh']],
    'app/Support/CompanySettings.php' => ['settings', ['put', 'forget']],
    'app/Http/Controllers/Controller.php' => ['api', ['ok']],
    'app/Http/Controllers/Api/V1/BranchController.php' => ['settings', ['index', 'show', 'store', 'update', 'status', 'main', 'destroy']],
    'app/Http/Controllers/Api/V1/UserController.php' => ['settings', ['index', 'show', 'store', 'update', 'status', 'resetPassword', 'revokeSessions', 'updatePermissions', 'destroy']],
    'app/Http/Controllers/Api/V1/RoleController.php' => ['settings', ['index', 'permissions', 'syncPermissions']],
    'app/Http/Controllers/Api/V1/ExpenseController.php' => ['reports', ['index', 'store', 'destroy']],
    'app/Services/License/LicenseAdminService.php' => ['settings', ['create', 'update', 'setStatus', 'renew', 'regenerate']],
    'app/Services/System/UpdateService.php' => ['settings', ['check', 'apply', 'finish']],
    'app/Http/Controllers/Api/V1/SystemUpdateController.php' => ['settings', ['owner']],
    'app/Http/Controllers/Api/V1/LicenseAdminController.php' => ['settings', ['owner']],
    'app/Services/ReturnService.php' => ['sales', ['saleReturn']],
    'app/Http/Controllers/Api/V1/ReturnController.php' => ['sales', ['lookup', 'invoice', 'sales', 'storeSale']],
    'app/Services/AppOrderService.php' => ['sales', ['create', 'accept', 'reject']],
    'app/Http/Controllers/Api/V1/AppOrderController.php' => ['sales', ['index', 'store', 'accept', 'reject']],
    'app/Services/NotificationService.php' => ['reports', ['feed']],
    'app/Services/HomeService.php' => ['reports', ['summary']],
    'app/Http/Controllers/Api/V1/AuditLogController.php' => ['settings', ['index', 'actions']],
    'app/Http/Controllers/Api/V1/SettingsController.php' => ['settings', ['show', 'update']],
    'app/Services/BackupService.php' => ['settings', ['create', 'path', 'restore']],
    'app/Http/Controllers/Api/V1/BackupController.php' => ['settings', ['owner']],
];

foreach ($bindings as $file => [$module, $methods]) {
    $src = $read($file);
    foreach ($methods as $m) {
        $body = $methodBody($src, $m);
        if ($body === null) {
            $errors[] = "$file: method $m() not found";
        } elseif (! preg_match("/(guard->require|LicenseGuard::class\\)->require)\\('".preg_quote($module, '/')."'\\)/", $body)) {
            $errors[] = "$file: $m() must call the License Guard require('$module')";
        }
    }
}

// ---------------------------------------------------------------- 2. the gate itself
$bootstrap = $read('bootstrap/app.php');
if (! preg_match('/->api\(prepend:\s*\[[^\]]*VerifyLicense::class/s', $bootstrap)) {
    $errors[] = 'bootstrap/app.php: VerifyLicense must be prepended to the global "api" middleware group';
}
if (! str_contains($bootstrap, 'LicenseException $e')) {
    $errors[] = 'bootstrap/app.php: LicenseException renderer (423 LICENSE_LOCKED) is missing';
}
if (! $built && ! str_contains($bootstrap, '/*__XPOS_INTEGRITY__*/')) {
    $errors[] = 'bootstrap/app.php: integrity guard placeholder is missing';
}

$mw = $read('app/Http/Middleware/VerifyLicense.php');
if ($methodBody($mw, 'handle') === null || ! str_contains($methodBody($mw, 'handle'), '->establish(')) {
    $errors[] = 'VerifyLicense::handle() must call LicenseGuard::establish()';
}

$guard = $read('app/Services/License/LicenseGuard.php');
$expectedPublic = ['api/v1/license/status', 'api/v1/setup/status', 'api/v1/setup', 'api/v1/public/invoices/*', 'api/v1/whatsapp/webhook/status'];
if (preg_match('/PUBLIC_PATHS\s*=\s*\[(.*?)\];/s', $guard, $m)) {
    preg_match_all("/'([^']+)'/", $m[1], $paths);
    if ($paths[1] !== $expectedPublic) {
        $errors[] = 'LicenseGuard::PUBLIC_PATHS was changed (whitelist widening is not allowed)';
    }
} else {
    $errors[] = 'LicenseGuard::PUBLIC_PATHS not found';
}
foreach (['establish', 'require', 'verifyContext', 'mac'] as $fn) {
    if ($methodBody($guard, $fn) === null) {
        $errors[] = "LicenseGuard::$fn() is missing";
    }
}
if (! str_contains((string) $methodBody($guard, 'require'), 'domainMatchesHost') || ! str_contains((string) $methodBody($guard, 'require'), 'verifyContext')) {
    $errors[] = 'LicenseGuard::require() must verify the context signature and the licensed domain';
}

// routes: everything except the public endpoints lives inside the "license" group
$routes = $read('routes/api.php');
$gatePos = strpos($routes, "Route::middleware('license')->group(");
if ($gatePos === false) {
    $errors[] = 'routes/api.php: Route::middleware(\'license\') group is missing';
} else {
    preg_match_all("/Route::(get|post|put|patch|delete)\\('([^']+)'/", substr($routes, 0, $gatePos), $pre);
    $allowed = ['license/status', 'setup/status', 'setup', 'public/invoices/{token}', 'whatsapp/webhook/status'];
    foreach ($pre[2] as $p) {
        if (! in_array($p, $allowed, true)) {
            $errors[] = "routes/api.php: route '$p' is outside the license group";
        }
    }
}

// ---------------------------------------------------------------- 3. kill-switch policy: no data destruction
foreach (glob("$root/app/Services/License/*.php") ?: [] as $f) {
    // scan code only (comments may legitimately say "never deletes")
    $src = '';
    foreach (token_get_all(file_get_contents($f)) as $t) {
        if (! is_array($t) || ! in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            $src .= is_array($t) ? $t[1] : $t;
        }
    }
    foreach (['truncate', 'Schema::', 'DB::', 'dropIfExists', 'forceDelete', '->delete()', 'unlink(', 'rmdir(', 'exec(', 'shell_exec', 'system('] as $bad) {
        if (str_contains($src, $bad)) {
            $errors[] = basename($f).": forbidden destructive call '$bad' (kill-switch must only lock)";
        }
    }
}

// ---------------------------------------------------------------- 4. baked values (customer build)
if ($built) {
    $keys = $read('app/Services/License/LicenseKeys.php');
    if (str_contains($keys, '__XPOS_') || ! str_contains($keys, 'ENCODED_BUILD = true')) {
        $errors[] = 'LicenseKeys.php: build values were not injected';
    }
}

if ($errors) {
    fwrite(STDERR, "✗ License Guard verification FAILED:\n  - ".implode("\n  - ", $errors)."\n");
    exit(1);
}

echo "✓ License Guard verification passed (".count($bindings)." modules, gate, routes, kill-switch policy".($built ? ', build values' : '').")\n";
exit(0);
