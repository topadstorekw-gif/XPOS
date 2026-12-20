<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductImei;
use App\Models\ProductPriceHistory;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * IMEI1/IMEI2 + labels, quick search / last invoice, warranty lookup, price history + cost alert,
 * anti-fraud (manager override, no-sale drawer, cart removals, consecutive voids) and the used devices section.
 */
class ControlsAndUsedTest extends TestCase
{
    use RefreshDatabase;

    protected Branch $b1;
    protected Branch $b2;
    protected User $owner;
    protected User $manager;
    protected User $cashier;
    protected User $other;
    protected Product $phone;
    protected Product $charger;
    protected Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $roles = Role::pluck('id', 'slug');
        $this->b1 = Branch::create(['code' => 'B01', 'name' => 'Main']);
        $this->b2 = Branch::create(['code' => 'B02', 'name' => 'Hawally']);
        $this->owner = User::create(['name' => 'Owner', 'username' => 'owner', 'password' => 'secret123', 'role_id' => $roles['owner'], 'branch_id' => $this->b1->id]);
        $this->manager = User::create(['name' => 'Manager', 'username' => 'boss', 'password' => 'boss12345', 'role_id' => $roles['branch_manager'], 'branch_id' => $this->b1->id]);
        $this->cashier = User::create(['name' => 'Cash1', 'username' => 'c1', 'password' => 'secret123', 'role_id' => $roles['cashier'], 'branch_id' => $this->b1->id]);
        $this->other = User::create(['name' => 'BM2', 'username' => 'bm2', 'password' => 'other1234', 'role_id' => $roles['branch_manager'], 'branch_id' => $this->b2->id]);
        $this->phone = Product::create(['name' => 'Galaxy A55', 'sale_price' => 120, 'tracks_imei' => true]);
        $this->charger = Product::create(['name' => 'Charger', 'barcode' => '6281000000017', 'sale_price' => 5]);
        $this->supplier = Supplier::create(['name' => 'Supplier']);

        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/purchases', ['supplier_id' => $this->supplier->id, 'branch_id' => $this->b1->id, 'paid_amount' => 0, 'items' => [
            ['product_id' => $this->phone->id, 'quantity' => 2, 'unit_cost' => 90, 'imeis' => ['356000000000011', '356000000000029'], 'imeis2' => ['356000000000037', '356000000000045']],
            ['product_id' => $this->charger->id, 'quantity' => 20, 'unit_cost' => 2],
        ]])->assertCreated();

        Sanctum::actingAs($this->cashier);
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 100])->assertSuccessful();
    }

    protected function sell(array $items, array $extra = [], ?User $as = null)
    {
        Sanctum::actingAs($as ?? $this->cashier);

        return $this->postJson('/api/v1/sales', ['send_whatsapp' => false, 'items' => $items, 'payments' => [['method' => 'cash', 'amount' => 1000]]] + $extra);
    }

    public function test_imei2_is_stored_unique_sellable_and_printed_with_labels(): void
    {
        $this->assertSame('356000000000037', ProductImei::where('imei', '356000000000011')->value('imei2'));

        // IMEI2 of an existing device cannot come in again (as IMEI1 or IMEI2)
        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/purchases', ['supplier_id' => $this->supplier->id, 'branch_id' => $this->b1->id, 'paid_amount' => 0, 'items' => [
            ['product_id' => $this->phone->id, 'quantity' => 1, 'unit_cost' => 90, 'imeis' => ['356000000000045']],
        ]])->assertStatus(409)->assertJsonPath('error_code', 'imei_exists');
        $this->postJson('/api/v1/purchases', ['supplier_id' => $this->supplier->id, 'branch_id' => $this->b1->id, 'paid_amount' => 0, 'items' => [
            ['product_id' => $this->phone->id, 'quantity' => 1, 'unit_cost' => 90, 'imeis' => ['356000000000099'], 'imeis2' => ['356000000000037']],
        ]])->assertStatus(409)->assertJsonPath('error_code', 'imei_exists');

        // labels: 50x30 and A4, branch-scoped
        $html = $this->get('/api/v1/imeis/labels?size=50x30&imei=356000000000011')->assertOk()->getContent();
        $this->assertStringContainsString('IMEI2', $html);
        $this->assertStringContainsString('356000000000037', $html);
        $this->assertStringContainsString('<svg', $html);
        $this->get('/api/v1/imeis/labels?size=a4&purchase_id=1')->assertOk();
        Sanctum::actingAs($this->other);
        $this->getJson('/api/v1/imeis/labels?imei=356000000000011')->assertNotFound();

        // selling by scanning IMEI2 sells the device; the invoice shows both numbers
        $sale = $this->sell([['product_id' => $this->phone->id, 'imeis' => ['356000000000037']]])->assertCreated()->json('data.invoice');
        $this->assertSame('sold', ProductImei::where('imei', '356000000000011')->value('status'));
        $doc = $this->get("/api/v1/sales/{$sale['id']}/print?format=80mm")->assertOk()->getContent();
        $this->assertStringContainsString('IMEI1 356000000000011', $doc);
        $this->assertStringContainsString('IMEI2 356000000000037', $doc);

        // not available any more
        $this->sell([['product_id' => $this->phone->id, 'imeis' => ['356000000000011']]])->assertStatus(409);
    }

    public function test_quick_lookup_by_suffix_sales_search_and_last_invoice(): void
    {
        Sanctum::actingAs($this->cashier);
        $one = $this->getJson('/api/v1/products/lookup/0029')->assertOk()->json('data');
        $this->assertSame('imei', $one['type']);
        $this->assertSame('356000000000029', $one['imei']['imei']);
        ProductImei::create(['product_id' => $this->phone->id, 'imei' => '356000000990029', 'branch_id' => $this->b1->id, 'status' => ProductImei::IN_STOCK, 'cost' => 90]);
        ProductImei::create(['product_id' => $this->phone->id, 'imei' => '356000000880029', 'branch_id' => $this->b2->id, 'status' => ProductImei::IN_STOCK, 'cost' => 90]);
        $many = $this->getJson('/api/v1/products/lookup/0029')->assertOk()->json('data');
        $this->assertSame('imei_matches', $many['type']);
        $this->assertCount(2, $many['matches']);
        $this->getJson('/api/v1/products/lookup/6281000000017')->assertOk()->assertJsonPath('data.type', 'product');

        $this->sell([['product_id' => $this->charger->id, 'quantity' => 1]])->assertCreated();
        $sale = $this->sell([['product_id' => $this->phone->id, 'imeis' => ['356000000000029']]])->assertCreated()->json('data.invoice');

        $this->assertSame($sale['number'], $this->getJson('/api/v1/sales?search=0029')->assertOk()->json('data.0.number'));
        $this->assertCount(1, $this->getJson('/api/v1/sales?search=6281000000017')->json('data'));
        $this->assertSame($sale['id'], $this->getJson('/api/v1/sales/last')->assertOk()->json('data.id'));

        Sanctum::actingAs($this->other);
        $this->getJson('/api/v1/sales/last')->assertNotFound();
    }

    public function test_warranty_lookup_by_phone_and_imei_suffix(): void
    {
        $this->phone->update(['warranty_period' => 12, 'warranty_unit' => 'months', 'warranty_type' => 'agent']);
        $c = Customer::create(['name' => 'Ali', 'phone' => '55551234']);
        $this->sell([['product_id' => $this->phone->id, 'imeis' => ['356000000000011']]], ['customer_id' => $c->id])->assertCreated();

        Sanctum::actingAs($this->cashier);
        $rows = $this->getJson('/api/v1/warranty?q=55551234')->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertTrue($rows[0]['warranty']['active']);
        $this->assertSame('Main', $rows[0]['branch']);
        $this->assertSame('Cash1', $rows[0]['cashier']);
        $this->assertSame(12, $rows[0]['warranty']['period']);
        $this->assertSame('356000000000011', $this->getJson('/api/v1/warranty?q=0037')->json('data.0.imei.imei'));
        $this->getJson('/api/v1/warranty?q=12')->assertStatus(422);

        Sanctum::actingAs($this->other); // branch isolation
        $this->assertCount(0, $this->getJson('/api/v1/warranty?q=55551234')->json('data'));
    }

    public function test_price_history_and_cost_change_alert_with_suggested_price(): void
    {
        Sanctum::actingAs($this->owner);
        $this->putJson('/api/v1/settings', ['pricing' => ['target_margin' => 50]])->assertOk();
        $this->postJson('/api/v1/purchases', ['supplier_id' => $this->supplier->id, 'branch_id' => $this->b1->id, 'paid_amount' => 0, 'items' => [
            ['product_id' => $this->charger->id, 'quantity' => 10, 'unit_cost' => 3],
        ]])->assertCreated();

        $alert = Alert::where('type', 'cost_change')->firstOrFail();
        $this->assertEquals(2, $alert->data['old_cost']);
        $this->assertEquals(3, $alert->data['new_cost']);
        $this->assertEquals(6, $alert->data['suggested_price']); // 3 ÷ (1 − 50%)
        $this->assertTrue(ProductPriceHistory::where('product_id', $this->charger->id)->where('field', 'purchase_cost')->where('new_value', 3)->exists());

        $this->putJson("/api/v1/products/{$this->charger->id}", ['sale_price' => 6])->assertOk();
        $hist = $this->getJson("/api/v1/products/{$this->charger->id}/price-history")->assertOk()->json('data.history');
        $this->assertSame('sale_price', $hist[0]['field']);
        $this->assertEquals(6, $hist[0]['new_value']);
        $this->assertSame('Owner', $hist[0]['user']);
        $this->assertContains('cost', array_column($hist, 'field'));

        $feed = $this->getJson('/api/v1/notifications')->assertOk()->json('data');
        $this->assertContains('cost_change', array_column($feed['items'], 'type'));

        Sanctum::actingAs($this->cashier); // no products.view_cost
        $this->getJson("/api/v1/products/{$this->charger->id}/price-history")->assertForbidden();
    }

    public function test_manual_price_and_below_cost_need_a_one_time_manager_override(): void
    {
        // manual price below the list price (cashier has sales.discount, but not the override)
        $r = $this->sell([['product_id' => $this->charger->id, 'quantity' => 1, 'unit_price' => 4]])->assertStatus(403)
            ->assertJsonPath('error_code', 'manager_override_required');
        $this->assertTrue($r->json('context.lines.0.manual'));
        $this->assertArrayNotHasKey('cost', $r->json('context.lines.0')); // cashier never sees the cost

        // wrong password / no permission
        $this->postJson('/api/v1/auth/manager-override', ['username' => 'boss', 'password' => 'nope', 'reason' => 'customer deal'])->assertStatus(422);
        $this->postJson('/api/v1/auth/manager-override', ['username' => 'c1', 'password' => 'secret123', 'reason' => 'self'])->assertForbidden();
        $this->postJson('/api/v1/auth/manager-override', ['username' => 'bm2', 'password' => 'other1234', 'reason' => 'other branch'])->assertForbidden();

        $token = $this->postJson('/api/v1/auth/manager-override', ['username' => 'boss', 'password' => 'boss12345', 'reason' => 'customer deal'])
            ->assertOk()->json('data.token');
        $sale = $this->sell([['product_id' => $this->charger->id, 'quantity' => 1, 'unit_price' => 4]], ['override_token' => $token])->assertCreated()->json('data.invoice');
        $this->assertEquals(4, $sale['total']);
        $this->assertTrue(ActivityLog::where('action', 'sales.override_granted')->exists());
        $this->assertTrue(Alert::where('type', 'manager_override')->exists());

        // the token works once
        $this->sell([['product_id' => $this->charger->id, 'quantity' => 1, 'unit_price' => 4]], ['override_token' => $token])->assertStatus(403);

        config(['xpos.max_cashier_discount_percent' => 50]);
        // below cost through the invoice discount (cost 90, price 120, discount 10 is fine; 35 is below cost)
        $this->sell([['product_id' => $this->phone->id, 'imeis' => ['356000000000011']]], ['discount' => 35])->assertStatus(403)
            ->assertJsonPath('context.lines.0.below_cost', true);

        // the manager has the permission: no token needed, still audited
        Sanctum::actingAs($this->manager);
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 0])->assertSuccessful();
        $this->sell([['product_id' => $this->charger->id, 'quantity' => 1, 'unit_price' => 1]], [], $this->manager)->assertCreated();
        $this->assertTrue(ActivityLog::where('action', 'sales.price_override')->where('user_id', $this->manager->id)->exists());
    }

    public function test_no_sale_drawer_cart_removals_and_consecutive_voids_are_logged_and_alerted(): void
    {
        Sanctum::actingAs($this->cashier);
        $this->postJson('/api/v1/cash-sessions/drawer-open', [])->assertStatus(422);
        $this->postJson('/api/v1/cash-sessions/drawer-open', ['reason' => 'صرف فكة'], ['Idempotency-Key' => 'd1'])->assertCreated();
        $this->assertSame(1, $this->getJson('/api/v1/cash-sessions/current')->json('data.breakdown.drawer_opens'));
        $this->assertTrue(ActivityLog::where('action', 'cash.drawer_opened')->exists());

        foreach ([1, 2] as $i) {
            $this->postJson('/api/v1/pos/events', ['type' => 'scanned_item_removed', 'product' => 'Charger', 'quantity' => 1])->assertOk()->assertJsonPath('data.alerted', false);
        }
        $this->postJson('/api/v1/pos/events', ['type' => 'scanned_item_removed', 'product' => 'Galaxy', 'imei' => '356000000000011'])->assertOk()->assertJsonPath('data.alerted', true);
        $this->assertSame(1, Alert::where('type', 'fraud_cart_removals')->count());

        $a = $this->sell([['product_id' => $this->charger->id, 'quantity' => 1]])->json('data.invoice.id');
        $b = $this->sell([['product_id' => $this->charger->id, 'quantity' => 1]])->json('data.invoice.id');
        Sanctum::actingAs($this->manager);
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 50]);
        $this->deleteJson("/api/v1/sales/{$a}", ['reason' => 'خطأ'])->assertOk();
        $this->assertSame(0, Alert::where('type', 'fraud_voids')->count());
        $this->deleteJson("/api/v1/sales/{$b}", ['reason' => 'خطأ'])->assertOk();
        $this->assertSame(1, Alert::where('type', 'fraud_voids')->count());

        $types = array_column($this->getJson('/api/v1/notifications')->json('data.items'), 'type');
        $this->assertContains('fraud_voids', $types);
        $this->assertContains('fraud_cart_removals', $types);
    }

    public function test_used_device_purchase_pos_sale_with_warranty_reports_and_capital(): void
    {
        Storage::fake('public');
        Sanctum::actingAs($this->cashier); // cashier: view only by default
        $this->postJson('/api/v1/used-devices', [])->assertForbidden();
        $this->getJson('/api/v1/used-devices')->assertOk();

        Sanctum::actingAs($this->manager);
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 50])->assertSuccessful();
        $payload = ['name' => 'iPhone 13 128GB', 'cost' => 120, 'sale_price' => 165, 'imei' => '359000000000016', 'imei2' => '359000000000024',
            'ram' => '4GB', 'source' => 'عميل (زبون)', 'seller_name' => 'Fahad', 'seller_phone' => '99887766', 'payment_method' => 'cash',
            'photos' => [UploadedFile::fake()->image('front.jpg'), UploadedFile::fake()->image('back.jpg')]];
        // the drawer has only 50 in cash
        $this->post('/api/v1/used-devices', $payload, ['Accept' => 'application/json', 'Idempotency-Key' => 'u0'])->assertStatus(409)->assertJsonPath('error_code', 'insufficient_drawer_cash');

        $payload['payment_method'] = 'knet';
        $used = $this->post('/api/v1/used-devices', $payload, ['Accept' => 'application/json', 'Idempotency-Key' => 'u1'])->assertCreated()->json('data');
        $this->assertSame('available', $used['state']);
        $this->assertCount(2, $used['photos']);
        $this->assertEquals(-120, Payment::whereNotNull('used_purchase_id')->value('amount'));
        // replay with the same key: one purchase only
        $this->post('/api/v1/used-devices', $payload, ['Accept' => 'application/json', 'Idempotency-Key' => 'u1'])->assertCreated();
        $this->assertSame(1, \App\Models\UsedPurchase::count());
        // duplicate IMEI
        $payload['imei2'] = null;
        $this->post('/api/v1/used-devices', $payload, ['Accept' => 'application/json', 'Idempotency-Key' => 'u2'])->assertStatus(409)->assertJsonPath('error_code', 'imei_exists');

        $product = Product::findOrFail($used['product_id']);
        $this->assertSame('used', $product->condition);
        $this->assertSame('قسم المستعمل', $product->category->name);

        // capital
        Sanctum::actingAs($this->owner);
        $cap = $this->getJson('/api/v1/reports/capital?branch_id='.$this->b1->id)->assertOk()->json('data.totals');
        $this->assertEquals(120, $cap['used_value_at_cost']);
        $this->assertEquals(120, $this->getJson('/api/v1/used-devices/counts')->json('data.capital'));

        // POS: shows in the grid, sold with a 30-day warranty
        Sanctum::actingAs($this->cashier);
        $grid = collect($this->getJson('/api/v1/products?active_only=1&pos=1&per_page=200')->json('data'));
        $this->assertSame('used', $grid->firstWhere('id', $product->id)['condition']);
        $sale = $this->sell([['product_id' => $product->id, 'imeis' => ['359000000000024'], 'warranty_days' => 30]])->assertCreated()->json('data.invoice');
        $this->assertSame(30, $sale['items'][0]['warranty_days']);
        $doc = $this->get("/api/v1/sales/{$sale['id']}/print?format=a4")->getContent();
        $this->assertStringContainsString('الضمان 30 يوم', $doc);
        $this->assertStringContainsString('جهاز مستعمل', $doc);

        // sold devices leave the POS grid; the used list shows it as sold with profit for those who see costs
        $this->assertNull(collect($this->getJson('/api/v1/products?active_only=1&pos=1&per_page=200')->json('data'))->firstWhere('id', $product->id));
        $w = $this->getJson('/api/v1/warranty?q=0016')->json('data.0.warranty');
        $this->assertTrue($w['active']);
        $this->assertSame(30, $w['period']);
        $this->assertSame(now()->addDays(30)->toDateString(), $w['until']);

        Sanctum::actingAs($this->owner);
        $row = $this->getJson('/api/v1/used-devices?status=sold')->assertOk()->json('data.0');
        $this->assertEquals(45, $row['sale']['profit']);
        $this->assertSame(30, $row['sale']['warranty']['period']);
        $this->assertCount(0, $this->getJson('/api/v1/used-devices?status=available')->json('data'));
        $this->assertCount(1, $this->getJson('/api/v1/used-devices?search=Fahad')->json('data'));
        $sold = $this->getJson('/api/v1/reports/profit/products?branch_id='.$this->b1->id)->assertOk()->json('data');
        $this->assertEquals(45, $sold['used']['profit']);

        // branch isolation
        Sanctum::actingAs($this->other);
        $this->assertCount(0, $this->getJson('/api/v1/used-devices')->json('data'));
        $this->getJson("/api/v1/used-devices/{$used['id']}")->assertForbidden();
    }
}
