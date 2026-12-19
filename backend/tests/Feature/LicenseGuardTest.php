<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Role;
use App\Models\SaleInvoice;
use App\Models\Supplier;
use App\Models\User;
use App\Services\License\LicenseContext;
use App\Services\License\LicenseException;
use App\Services\License\LicenseGuard;
use App\Services\ReportService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** System-wide License Guard: every module requires the signed context; lock never destroys data. */
class LicenseGuardTest extends TestCase
{
    use RefreshDatabase;

    protected string $secret;
    protected array $answer = [];
    protected User $owner;
    protected Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $pair = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($pair);

        config([
            'app.url' => 'https://pos.shop.com',
            'xpos.license.enforce' => true,
            'xpos.license.key' => 'XPOS-GUARD',
            'xpos.license.server_url' => 'https://license.test',
            'xpos.license.public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
            'xpos.license.cache_path' => storage_path('framework/testing/.license-'.uniqid()),
            'xpos.require_cash_session' => false,
        ]);
        URL::forceRootUrl('https://pos.shop.com');

        $this->answer = ['status' => 'active'];
        Http::fake(['license.test/*' => fn () => Http::response($this->signed($this->answer))]);

        $this->seed(PermissionSeeder::class);
        $this->branch = Branch::create(['code' => 'B01', 'name' => 'Main']);
        $this->owner = User::create(['name' => 'O', 'username' => 'o', 'password' => 'secret123', 'role_id' => Role::where('slug', 'owner')->value('id'), 'branch_id' => $this->branch->id]);
    }

    protected function signed(array $override): array
    {
        $json = json_encode(array_merge([
            'license_key' => 'XPOS-GUARD', 'domain' => 'shop.com', 'status' => 'active', 'plan' => 'monthly',
            'expires_at' => now()->addMonth()->toIso8601String(), 'valid_until' => now()->addHours(2)->toIso8601String(),
            'issued_at' => now()->toIso8601String(), 'features' => [],
        ], $override));

        return ['payload' => base64_encode($json), 'signature' => base64_encode(sodium_crypto_sign_detached($json, $this->secret))];
    }

    protected function refreshLicense(): void
    {
        app(\App\Services\License\LicenseService::class)->forgetCache(); // next request asks the server again
        $this->app->forgetInstance(\App\Services\License\LicenseService::class);
        $this->app->forgetInstance(LicenseGuard::class);
    }

    protected function sell(): \Illuminate\Testing\TestResponse
    {
        $product = Product::firstOrCreate(['barcode' => 'C1'], ['name' => 'Charger', 'sale_price' => 5]);
        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/purchases', [
            'supplier_id' => Supplier::firstOrCreate(['name' => 'S'])->id, 'branch_id' => $this->branch->id,
            'items' => [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 2]],
        ])->assertCreated();

        return $this->postJson('/api/v1/sales', [
            'branch_id' => $this->branch->id,
            'customer_id' => Customer::firstOrCreate(['name' => 'C'])->id,
            'items' => [['product_id' => $product->id, 'quantity' => 2]], 'payments' => [['method' => 'knet', 'amount' => 10]],
        ]);
    }

    public function test_every_module_works_with_a_valid_signed_context(): void
    {
        $this->sell()->assertCreated();
        $this->getJson('/api/v1/reports/profit')->assertOk();
        $this->getJson('/api/v1/customers')->assertOk();
        $this->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_core_service_called_without_the_gate_is_locked(): void
    {
        // A route that bypasses the API group (as if someone removed the middleware / moved the route)
        Route::get('/_bypass/report', fn (ReportService $r) => response()->json($r->dashboard(null)));
        $this->getJson('/_bypass/report')->assertStatus(423)
            ->assertJsonPath('error_code', 'LICENSE_LOCKED')->assertJsonPath('reason', 'context_missing');

        // Same from the console (tinker / custom script)
        $this->app->instance('request', \Illuminate\Http\Request::create('/'));
        $this->expectException(LicenseException::class);
        app(ReportService::class)->capital(null);
    }

    public function test_forged_or_replayed_context_is_rejected(): void
    {
        Route::get('/_bypass/forged', function (ReportService $r) {
            request()->attributes->set(LicenseGuard::ATTRIBUTE, new LicenseContext('x', time(), 'h', '*', null, now()->addYear()->toIso8601String(), [], str_repeat('0', 64)));

            return response()->json($r->dashboard(null));
        });
        $this->getJson('/_bypass/forged')->assertStatus(423)->assertJsonPath('reason', 'context_invalid');
    }

    public function test_suspension_locks_everything_and_keeps_all_data(): void
    {
        $this->sell()->assertCreated();
        $before = [SaleInvoice::count(), Customer::count(), Product::count(), \App\Models\BranchStock::sum('quantity')];

        $this->answer = ['status' => 'suspended'];
        $this->refreshLicense();

        foreach ([['postJson', '/api/v1/sales'], ['getJson', '/api/v1/sales'], ['getJson', '/api/v1/customers'], ['postJson', '/api/v1/auth/login'], ['getJson', '/api/v1/reports/capital'], ['getJson', '/api/v1/held-orders'], ['postJson', '/api/v1/held-orders'], ['getJson', '/api/v1/sales/1/print?format=80mm'], ['getJson', '/api/v1/customers/summary'], ['getJson', '/api/v1/customers/1/returns'], ['getJson', '/api/v1/customers/1/statement/print'], ['postJson', '/api/v1/customers/1/receipts'], ['getJson', '/api/v1/products/summary'], ['patchJson', '/api/v1/products/1/status'], ['postJson', '/api/v1/products'], ['getJson', '/api/v1/brands'], ['getJson', '/api/v1/imeis/X/history'], ['getJson', '/api/v1/imeis'], ['getJson', '/api/v1/imeis/statuses'], ['patchJson', '/api/v1/imeis/1/status'], ['postJson', '/api/v1/transfers'], ['getJson', '/api/v1/suppliers'], ['getJson', '/api/v1/suppliers/summary'], ['getJson', '/api/v1/suppliers/1/statement'], ['postJson', '/api/v1/suppliers/1/payments'], ['patchJson', '/api/v1/suppliers/1/status'], ['getJson', '/api/v1/purchases/1/attachment'], ['getJson', '/api/v1/branches'], ['patchJson', '/api/v1/branches/1/status'], ['getJson', '/api/v1/users'], ['postJson', '/api/v1/users/1/reset-password'], ['getJson', '/api/v1/expenses'], ['getJson', '/api/v1/reports/capital/breakdown'], ['getJson', '/api/v1/license-admin/licenses'], ['getJson', '/api/v1/license-admin/audit'], ['getJson', '/api/v1/returns/lookup?q=SAL'], ['postJson', '/api/v1/returns/sales'], ['postJson', '/api/v1/returns/purchases'], ['getJson', '/api/v1/warranty/X'], ['getJson', '/api/v1/cash-sessions'], ['postJson', '/api/v1/cash-sessions/1/review'], ['getJson', '/api/v1/app-orders'], ['postJson', '/api/v1/app-orders'], ['getJson', '/api/v1/notifications'], ['getJson', '/api/v1/audit-logs'], ['getJson', '/api/v1/settings'], ['putJson', '/api/v1/settings'], ['getJson', '/api/v1/backups'], ['postJson', '/api/v1/backups']] as [$m, $url]) {
            $this->refreshLicense();
            $this->{$m}($url, [])->assertStatus(423)->assertJsonPath('error_code', 'LICENSE_LOCKED')->assertJsonPath('reason', 'license_suspended');
        }
        $this->getJson('/api/v1/license/status')->assertStatus(423)->assertJsonPath('reason', 'license_suspended');
        $this->refreshLicense();
        $this->get('/i/'.SaleInvoice::first()->public_token)->assertStatus(423); // public invoice page too

        // Kill-switch only: nothing deleted or changed
        $this->assertSame($before, [SaleInvoice::count(), Customer::count(), Product::count(), \App\Models\BranchStock::sum('quantity')]);

        // Renewal unlocks with all data intact
        $this->answer = ['status' => 'active'];
        $this->refreshLicense();
        $this->getJson('/api/v1/sales')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_module_can_be_disabled_by_the_license(): void
    {
        $this->answer = ['features' => ['disabled_modules' => ['reports']]];
        $this->sell()->assertCreated();
        $this->getJson('/api/v1/reports/profit')->assertStatus(423)->assertJsonPath('reason', 'module_not_licensed');
        $this->answer = ['features' => ['disabled_modules' => ['customers']]];
        foreach (['/api/v1/customers', '/api/v1/customers/summary', '/api/v1/customers/1', '/api/v1/customers/1/imeis', '/api/v1/customers/1/products', '/api/v1/customers/1/returns', '/api/v1/customers/1/statement/print'] as $url) {
            $this->refreshLicense();
            $this->getJson($url)->assertStatus(423)->assertJsonPath('reason', 'module_not_licensed');
        }
    }

    public function test_request_on_a_foreign_host_is_locked(): void
    {
        URL::forceRootUrl('https://copied-system.com');
        Sanctum::actingAs($this->owner);
        $this->getJson('/api/v1/customers')->assertStatus(423)->assertJsonPath('reason', 'license_domain');
    }
}
