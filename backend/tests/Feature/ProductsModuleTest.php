<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductImei;
use App\Models\PurchaseInvoice;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductsModuleTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;
    protected User $cashier;
    protected Branch $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $roles = Role::pluck('id', 'slug');
        $this->b = Branch::create(['code' => 'B01', 'name' => 'Main']);
        $this->owner = User::create(['name' => 'Owner', 'username' => 'owner', 'password' => 'secret123', 'role_id' => $roles['owner'], 'branch_id' => $this->b->id]);
        $this->cashier = User::create(['name' => 'Cashier', 'username' => 'c1', 'password' => 'secret123', 'role_id' => $roles['cashier'], 'branch_id' => $this->b->id]);
        Sanctum::actingAs($this->owner);
    }

    protected function phone(array $over = []): array
    {
        $brand = $this->postJson('/api/v1/brands', ['name' => 'Apple'])->json('data.id') ?? \App\Models\Brand::where('name', 'Apple')->value('id');

        return $this->post('/api/v1/products', array_merge([
            'name' => 'iPhone 16', 'barcode' => '2000000000011', 'cost_price' => 250, 'sale_price' => 320, 'quantity' => 2,
            'category_id' => Category::create(['name' => 'Phones'])->id, 'brand_id' => $brand, 'tracks_imei' => '1',
            'warranty_period' => 12, 'warranty_unit' => 'months', 'warranty_type' => 'agent',
            'imeis' => ['356000000000001', '356000000000002'], 'image' => UploadedFile::fake()->image('p.jpg', 400, 400),
        ], $over), ['Accept' => 'application/json'])->json();
    }

    public function test_create_with_image_opening_stock_and_imeis_linked_to_a_purchase(): void
    {
        Storage::fake('public');
        $res = $this->phone();
        $this->assertTrue($res['success'], json_encode($res));
        $id = $res['data']['product']['id'];
        $this->assertNotNull($res['data']['purchase']['number']);
        Storage::disk('public')->assertExists(Product::find($id)->image_path);

        $p = $this->getJson('/api/v1/products?search=356000000000002')->assertOk()->assertJsonPath('meta.total', 1)->json('data.0');
        $this->assertSame(2.0, (float) $p['quantity']);
        $this->assertSame('Apple', $p['brand']['name']);
        $this->assertSame(12, $p['warranty_period']);
        $imei = ProductImei::where('imei', '356000000000001')->first();
        $this->assertSame(PurchaseInvoice::where('number', $res['data']['purchase']['number'])->value('id'), $imei->purchase_invoice_id);
        $this->assertSame($this->b->id, $imei->branch_id);
    }

    public function test_imei_validation_count_duplicates_and_existing(): void
    {
        $this->phone(['imeis' => ['356000000000001']])['error_code'] === 'imei_count_mismatch' || $this->fail('count');
        $this->assertSame('duplicate_imei', $this->phone(['imeis' => ['356000000000001', '356000000000001']])['error_code']);
        $this->assertSame(0, Product::count()); // nothing half-created
        $this->assertTrue($this->phone()['success']);
        $this->assertSame('imei_exists', $this->phone(['barcode' => '2000000000028', 'name' => 'iPhone B'])['error_code']);
        $this->postJson('/api/v1/products', ['name' => 'X', 'cost_price' => 1, 'sale_price' => 2])->assertStatus(422)->assertJsonValidationErrors('quantity');
    }

    public function test_inactive_product_cannot_be_sold_even_with_stock_and_stays_listed(): void
    {
        $id = $this->post('/api/v1/products', ['name' => 'Case', 'cost_price' => 1, 'sale_price' => 5, 'quantity' => 10], ['Accept' => 'application/json'])->json('data.product.id');
        Sanctum::actingAs($this->cashier);
        $this->patchJson("/api/v1/products/{$id}/status", ['is_active' => false])->assertStatus(403);

        Sanctum::actingAs($this->owner);
        $this->patchJson("/api/v1/products/{$id}/status", ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 0]);
        $this->postJson('/api/v1/sales', ['items' => [['product_id' => $id, 'quantity' => 1]], 'payments' => [['method' => 'cash', 'amount' => 5]]])
            ->assertStatus(422)->assertJsonPath('error_code', 'product_inactive');
        $this->getJson('/api/v1/products?active_only=1')->assertJsonPath('meta.total', 0);           // POS grid
        $this->getJson('/api/v1/products?status=inactive')->assertJsonPath('meta.total', 1);         // still listed
        $this->getJson('/api/v1/products/summary')->assertJsonPath('data.inactive', 1)->assertJsonPath('data.in', 1);

        $this->patchJson("/api/v1/products/{$id}/status", ['is_active' => true])->assertOk();
        $this->postJson('/api/v1/sales', ['items' => [['product_id' => $id, 'quantity' => 1]], 'payments' => [['method' => 'cash', 'amount' => 5]]])->assertCreated();
    }

    public function test_stock_filters_and_add_quantity_on_edit(): void
    {
        $mk = fn ($n, $q, $alert) => $this->post('/api/v1/products', ['name' => $n, 'cost_price' => 1, 'sale_price' => 2, 'quantity' => $q, 'alert_quantity' => $alert], ['Accept' => 'application/json'])->json('data.product.id');
        $a = $mk('A', 10, 2); $mk('B', 2, 3); $mk('C', 0, 0);
        $this->getJson('/api/v1/products/summary')->assertJsonPath('data.in', 1)->assertJsonPath('data.low', 1)->assertJsonPath('data.out', 1);
        $this->getJson('/api/v1/products?stock=low')->assertJsonPath('data.0.name', 'B');
        // totals of shown results: 10×1 + 2×1 + 0×1
        $this->getJson('/api/v1/products/summary')->assertJsonPath('data.total_quantity', 12)->assertJsonPath('data.total_cost', 12);
        $this->getJson('/api/v1/products/summary?search=A')->assertJsonPath('data.total_quantity', 10)->assertJsonPath('data.shown', 1);
        $this->getJson('/api/v1/products?search=A')->assertJsonPath('data.0.cost_total', 10);
        Sanctum::actingAs($this->cashier);
        $this->getJson('/api/v1/products/summary')->assertJsonPath('data.total_cost', null)->assertJsonPath('data.total_quantity', 12);
        $this->assertArrayNotHasKey('cost_total', $this->getJson('/api/v1/products?search=A')->json('data.0'));
        Sanctum::actingAs($this->owner);

        $this->postJson("/api/v1/products/{$a}", ['sale_price' => 3, 'add_quantity' => 5])->assertOk()->assertJsonPath('data.product.sale_price', 3);
        $this->getJson('/api/v1/products?search=A')->assertJsonPath('data.0.quantity', 15);
        $this->postJson("/api/v1/products/{$a}", ['quantity' => 1])->assertStatus(422);
    }

    public function test_imei_trace_from_purchase_to_customer_with_warranty_and_return(): void
    {
        $id = $this->phone()['data']['product']['id'];
        $cust = Customer::create(['name' => 'Ali', 'phone' => '55512345']);
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 0]);
        $sale = $this->postJson('/api/v1/sales', ['customer_id' => $cust->id, 'send_whatsapp' => false, 'items' => [['product_id' => $id, 'imeis' => ['356000000000001']]], 'payments' => [['method' => 'knet', 'amount' => 320]]])
            ->assertCreated()->json('data.invoice');

        $t = $this->getJson('/api/v1/imeis/356000000000001/history')->assertOk()->json('data.summary');
        $this->assertSame('مخزون افتتاحي', $t['came_from']['supplier']);
        $this->assertSame('Main', $t['came_from']['branch']);
        $this->assertSame($sale['number'], $t['went_to']['sale']['number']);
        $this->assertSame('Ali', $t['went_to']['customer']['name']);
        $this->assertTrue($t['warranty']['active']);
        $this->assertSame(now()->addMonthsNoOverflow(12)->toDateString(), $t['warranty']['until']);
        $this->getJson("/api/v1/customers/{$cust->id}/imeis")->assertJsonPath('data.0.warranty_type', 'agent');

        $this->deleteJson('/api/v1/sales/'.$sale['id'], ['reason' => 'Defect'])->assertOk();
        $t = $this->getJson('/api/v1/imeis/356000000000001/history')->json('data.summary');
        $this->assertNull($t['went_to']);
        $this->assertSame('sale_voided', $t['last_return']['event']);
        $this->assertSame('in_stock', $t['status']);
    }
}
