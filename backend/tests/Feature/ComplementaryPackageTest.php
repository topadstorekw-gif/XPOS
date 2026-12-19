<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductImei;
use App\Models\Role;
use App\Models\SaleInvoice;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ComplementaryPackageTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;
    protected User $cashier;
    protected Branch $b;
    protected Product $phone;
    protected Product $cable;
    protected int $supplierId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $roles = Role::pluck('id', 'slug');
        $this->b = Branch::create(['code' => 'B01', 'name' => 'Main']);
        $this->owner = User::create(['name' => 'Owner', 'username' => 'owner', 'password' => 'secret123', 'role_id' => $roles['owner'], 'branch_id' => $this->b->id]);
        $this->cashier = User::create(['name' => 'Cashier', 'username' => 'c1', 'password' => 'secret123', 'role_id' => $roles['cashier'], 'branch_id' => $this->b->id]);
        Sanctum::actingAs($this->owner);

        $this->phone = Product::create(['name' => 'Pixel', 'cost_price' => 200, 'sale_price' => 300, 'tracks_imei' => true, 'warranty_period' => 12, 'warranty_unit' => 'months']);
        $this->cable = Product::create(['name' => 'Cable', 'cost_price' => 1, 'sale_price' => 5, 'alert_quantity' => 3]);
        $this->supplierId = $this->postJson('/api/v1/suppliers', ['name' => 'Gulf', 'phone' => '55500011', 'branch_id' => $this->b->id])->json('data.id');
        $this->postJson('/api/v1/purchases', ['supplier_id' => $this->supplierId, 'branch_id' => $this->b->id, 'paid_amount' => 0, 'due_date' => now()->addDay()->toDateString(),
            'items' => [
                ['product_id' => $this->phone->id, 'quantity' => 3, 'unit_cost' => 200, 'imeis' => ['350000000000001', '350000000000002', '350000000000003']],
                ['product_id' => $this->cable->id, 'quantity' => 10, 'unit_cost' => 1],
            ]])->assertCreated();
        $this->postJson('/api/v1/cash-sessions/open', ['branch_id' => $this->b->id, 'opening_cash' => 100])->assertSuccessful();
    }

    protected function sell(array $items, array $payments, ?int $customerId = null): array
    {
        return $this->postJson('/api/v1/sales', ['branch_id' => $this->b->id, 'customer_id' => $customerId, 'items' => $items, 'payments' => $payments])
            ->assertCreated()->json('data.invoice');
    }

    public function test_partial_sale_return_with_conditions_refund_and_warranty(): void
    {
        $inv = $this->sell([
            ['product_id' => $this->phone->id, 'imeis' => ['350000000000001', '350000000000002']],
            ['product_id' => $this->cable->id, 'quantity' => 4],
        ], [['method' => 'cash', 'amount' => 620]]);
        $items = collect($inv['items']);
        $imeiLine = $items->firstWhere('imei.imei', '350000000000001');
        $imeiLine2 = $items->firstWhere('imei.imei', '350000000000002');
        $cableLine = $items->firstWhere('product_id', $this->cable->id);

        // lookup by IMEI finds the invoice
        $this->getJson('/api/v1/returns/lookup?q=350000000000001')->assertOk()->assertJsonPath('data.0.id', $inv['id']);

        $ret = $this->postJson('/api/v1/returns/sales', [
            'sale_invoice_id' => $inv['id'], 'refund_method' => 'cash', 'reason' => 'لا يعمل',
            'items' => [
                ['sale_item_id' => $imeiLine['id'], 'condition' => 'resellable'],
                ['sale_item_id' => $imeiLine2['id'], 'condition' => 'inspection'],
                ['sale_item_id' => $cableLine['id'], 'quantity' => 2, 'condition' => 'defective'],
            ],
        ])->assertCreated()->json('data');
        $this->assertEquals(610, $ret['total']);           // 300 + 300 + 2×5
        $this->assertEquals(610, $ret['refund_amount']);

        $this->assertSame(ProductImei::IN_STOCK, ProductImei::where('imei', '350000000000001')->value('status'));
        $this->assertSame(ProductImei::RETURNED_INSPECT, ProductImei::where('imei', '350000000000002')->value('status'));
        // phone stock: 3 − 2 sold + 1 resellable = 2 ; cable: 10 − 4 (defective not restocked) = 6
        $this->assertEquals(2, BranchStock::where('product_id', $this->phone->id)->value('quantity'));
        $this->assertEquals(6, BranchStock::where('product_id', $this->cable->id)->value('quantity'));

        // cannot return more than sold, nor the same IMEI twice, nor void an invoice with returns
        $this->postJson('/api/v1/returns/sales', ['sale_invoice_id' => $inv['id'], 'refund_method' => 'cash', 'reason' => 'x',
            'items' => [['sale_item_id' => $cableLine['id'], 'quantity' => 3, 'condition' => 'resellable']]])->assertStatus(409)->assertJsonPath('error_code', 'return_exceeds_sold');
        $this->postJson('/api/v1/returns/sales', ['sale_invoice_id' => $inv['id'], 'refund_method' => 'cash', 'reason' => 'x',
            'items' => [['sale_item_id' => $imeiLine['id'], 'condition' => 'resellable']]])->assertStatus(409);
        $this->deleteJson("/api/v1/sales/{$inv['id']}", ['reason' => 'x'])->assertStatus(409)->assertJsonPath('error_code', 'invoice_has_returns');

        // shift summary: cash sales 620, cash returns −610 → expected 100 + 10
        $sid = $this->getJson('/api/v1/cash-sessions/current?branch_id='.$this->b->id)->json('data.session.id');
        $sum = $this->getJson("/api/v1/cash-sessions/{$sid}")->assertOk()->json('data');
        $this->assertEquals(620, $sum['breakdown']['sales_cash']);
        $this->assertEquals(-610, $sum['breakdown']['returns_cash']);
        $this->assertEquals(110, $sum['expected_cash']);

        // warranty card
        $w = $this->getJson('/api/v1/warranty/350000000000002')->assertOk()->json('data');
        $this->assertSame('maintenance', $w['service']);
        $this->assertCount(1, $w['returns']);
        $this->assertSame(1, ActivityLog::where('action', 'sale.returned')->count());

        // profit: returns leave sales; only the restocked phone gives its cost back
        $t = $this->getJson('/api/v1/reports/profit')->assertOk()->json('data.totals');
        $this->assertEquals(610, $t['returns']);
        $this->assertEquals(10, $t['net_sales']);
        $this->assertEquals(204, $t['cogs']);
    }

    public function test_return_on_credit_invoice_clears_debt_first_then_credit(): void
    {
        $c = Customer::create(['name' => 'Ali', 'phone' => '99990000', 'branch_id' => $this->b->id]);
        $inv = $this->sell([['product_id' => $this->cable->id, 'quantity' => 4]], [['method' => 'cash', 'amount' => 5]], $c->id); // total 20, due 15
        $line = $inv['items'][0];
        $ret = $this->postJson('/api/v1/returns/sales', ['sale_invoice_id' => $inv['id'], 'refund_method' => 'credit', 'reason' => 'x',
            'items' => [['sale_item_id' => $line['id'], 'quantity' => 4, 'condition' => 'resellable']]])->assertCreated()->json('data');
        $this->assertEquals(15, $ret['debt_reduced']);
        $this->assertEquals(5, $ret['refund_amount']);
        $this->assertEquals(-5, (float) $c->fresh()->balance); // customer now has 5 credit
        $this->assertEquals(0, (float) SaleInvoice::find($inv['id'])->due_amount);
    }

    public function test_cash_refund_cannot_exceed_the_cash_in_the_drawer(): void
    {
        $inv = $this->sell([['product_id' => $this->phone->id, 'imeis' => ['350000000000001']]], [['method' => 'knet', 'amount' => 300]]);
        $body = ['sale_invoice_id' => $inv['id'], 'reason' => 'x', 'items' => [['sale_item_id' => $inv['items'][0]['id'], 'condition' => 'resellable']]];
        // drawer has only the 100 opening cash
        $this->postJson('/api/v1/returns/sales', $body + ['refund_method' => 'cash'])->assertStatus(409)->assertJsonPath('error_code', 'insufficient_drawer_cash');
        $this->assertSame(ProductImei::SOLD, ProductImei::where('imei', '350000000000001')->value('status')); // nothing changed
        $this->postJson('/api/v1/returns/sales', $body + ['refund_method' => 'knet'])->assertCreated();
    }

    public function test_purchase_return_reduces_supplier_balance_and_stock(): void
    {
        $before = (float) Supplier::find($this->supplierId)->balance; // 610
        $this->postJson('/api/v1/returns/purchases', ['supplier_id' => $this->supplierId, 'branch_id' => $this->b->id, 'reason' => 'عيب مصنعي',
            'items' => [['product_id' => $this->phone->id, 'imeis' => ['350000000000003']], ['product_id' => $this->cable->id, 'quantity' => 2]]])
            ->assertCreated()->assertJsonPath('data.total', 202);
        $this->assertEquals($before - 202, (float) Supplier::find($this->supplierId)->balance);
        $this->assertSame(ProductImei::RETURNED_SUPPLIER, ProductImei::where('imei', '350000000000003')->value('status'));
        $this->assertEquals(2, BranchStock::where('product_id', $this->phone->id)->value('quantity'));
        // returned IMEI cannot be sold
        $this->postJson('/api/v1/sales', ['branch_id' => $this->b->id, 'items' => [['product_id' => $this->phone->id, 'imeis' => ['350000000000003']]],
            'payments' => [['method' => 'cash', 'amount' => 300]]])->assertStatus(409)->assertJsonPath('error_code', 'imei_unavailable');
    }

    public function test_shift_close_and_manager_review(): void
    {
        $this->sell([['product_id' => $this->cable->id, 'quantity' => 2]], [['method' => 'cash', 'amount' => 10]]);
        $sid = $this->getJson('/api/v1/cash-sessions/current?branch_id='.$this->b->id)->json('data.session.id');
        $this->postJson("/api/v1/cash-sessions/{$sid}/review")->assertStatus(409); // still open
        $closed = $this->postJson("/api/v1/cash-sessions/{$sid}/close", ['counted_cash' => 105])->assertOk()->json('data');
        $this->assertEquals(-5, $closed['difference']); // shortage
        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('data.counts.shifts', 1);
        $this->getJson('/api/v1/cash-sessions?review=pending')->assertJsonPath('meta.total', 1);
        $this->postJson("/api/v1/cash-sessions/{$sid}/review", ['notes' => 'خصم من الراتب'])->assertOk();
        $this->postJson("/api/v1/cash-sessions/{$sid}/review")->assertStatus(409);

        Sanctum::actingAs($this->cashier);
        $this->postJson("/api/v1/cash-sessions/{$sid}/review")->assertStatus(403);
    }

    public function test_app_order_reserves_then_accept_creates_invoice_and_reject_releases(): void
    {
        $uuid = (string) Str::uuid();
        $payload = ['uuid' => $uuid, 'branch_id' => $this->b->id, 'order_type' => 'pickup', 'customer_name' => 'Sara', 'customer_phone' => '55512345',
            'items' => [['product_id' => $this->cable->id, 'quantity' => 8], ['product_id' => $this->phone->id, 'imeis' => ['350000000000001']]]];
        $order = $this->postJson('/api/v1/app-orders', $payload)->assertCreated()->json('data');
        $this->assertSame($order['id'], $this->postJson('/api/v1/app-orders', $payload)->json('data.id')); // same uuid → same order

        $this->assertEquals(8, BranchStock::where('product_id', $this->cable->id)->value('reserved_quantity'));
        $this->assertSame(ProductImei::RESERVED_APP, ProductImei::where('imei', '350000000000001')->value('status'));
        // POS cannot sell reserved stock / IMEI
        $this->postJson('/api/v1/sales', ['branch_id' => $this->b->id, 'items' => [['product_id' => $this->cable->id, 'quantity' => 3]],
            'payments' => [['method' => 'cash', 'amount' => 15]]])->assertStatus(422)->assertJsonPath('error_code', 'insufficient_stock');
        $this->postJson('/api/v1/sales', ['branch_id' => $this->b->id, 'items' => [['product_id' => $this->phone->id, 'imeis' => ['350000000000001']]],
            'payments' => [['method' => 'cash', 'amount' => 300]]])->assertStatus(409)->assertJsonPath('error_code', 'imei_unavailable');
        $this->getJson('/api/v1/notifications')->assertJsonPath('data.counts.app_orders', 1);

        $acc = $this->postJson("/api/v1/app-orders/{$order['id']}/accept", ['payments' => [['method' => 'knet', 'amount' => 340]]])->assertOk()->json('data');
        $this->assertNotNull($acc['invoice']['number']);
        $this->assertEquals(0, BranchStock::where('product_id', $this->cable->id)->value('reserved_quantity'));
        $this->assertEquals(2, BranchStock::where('product_id', $this->cable->id)->value('quantity'));
        $this->assertSame(ProductImei::SOLD, ProductImei::where('imei', '350000000000001')->value('status'));
        $this->assertSame('app', SaleInvoice::find($acc['sale_invoice_id'])->source);
        $this->postJson("/api/v1/app-orders/{$order['id']}/reject", ['reason' => 'x'])->assertStatus(409);

        $o2 = $this->postJson('/api/v1/app-orders', ['uuid' => (string) Str::uuid(), 'branch_id' => $this->b->id, 'order_type' => 'pickup',
            'items' => [['product_id' => $this->phone->id, 'imeis' => ['350000000000002']]]])->json('data');
        $this->postJson("/api/v1/app-orders/{$o2['id']}/reject", ['reason' => 'غير متوفر'])->assertOk();
        $this->assertSame(ProductImei::IN_STOCK, ProductImei::where('imei', '350000000000002')->value('status'));
    }

    public function test_idempotency_key_replays_without_double_sale(): void
    {
        $body = ['branch_id' => $this->b->id, 'items' => [['product_id' => $this->cable->id, 'quantity' => 1]], 'payments' => [['method' => 'cash', 'amount' => 5]]];
        $h = ['Idempotency-Key' => 'k-123'];
        $first = $this->postJson('/api/v1/sales', $body, $h)->assertCreated()->json('data.invoice.id');
        $again = $this->postJson('/api/v1/sales', $body, $h)->assertCreated()->assertHeader('Idempotent-Replayed', 'true')->json('data.invoice.id');
        $this->assertSame($first, $again);
        $this->assertSame(1, SaleInvoice::count());
        $this->postJson('/api/v1/sales', array_merge($body, ['notes' => 'other']), $h)->assertStatus(422)->assertJsonPath('error_code', 'idempotency_key_reused');
        // a failed call frees its key
        $bad = ['branch_id' => $this->b->id, 'items' => [['product_id' => $this->cable->id, 'quantity' => 999]], 'payments' => [['method' => 'cash', 'amount' => 5000]]];
        $this->postJson('/api/v1/sales', $bad, ['Idempotency-Key' => 'k-bad'])->assertStatus(422);
        $this->postJson('/api/v1/sales', $bad, ['Idempotency-Key' => 'k-bad'])->assertStatus(422)->assertJsonPath('error_code', 'insufficient_stock');
    }

    public function test_held_cart_flags_unavailable_imeis_and_audit_is_immutable(): void
    {
        $this->postJson('/api/v1/held-orders', ['uuid' => (string) Str::uuid(), 'branch_id' => $this->b->id, 'order_type' => 'in_store',
            'items' => [['product_id' => $this->phone->id, 'imeis' => ['350000000000001', '350000000000002']]]])->assertCreated();
        $this->sell([['product_id' => $this->phone->id, 'imeis' => ['350000000000002']]], [['method' => 'cash', 'amount' => 300]]);
        $this->getJson('/api/v1/held-orders?branch_id='.$this->b->id)->assertJsonPath('data.0.items.0.unavailable_imeis', ['350000000000002']);

        $this->patchJson("/api/v1/products/{$this->cable->id}/status", ['is_active' => false])->assertOk();
        $log = ActivityLog::where('action', 'product.deactivated')->firstOrFail();
        $this->assertSame(['is_active' => true], $log->properties['before']);
        $this->assertFalse($log->update(['action' => 'x']));
        $this->assertFalse($log->delete());
        $this->assertSame('product.deactivated', $log->fresh()->action);
        $this->getJson('/api/v1/audit-logs?scope=sensitive')->assertOk()->assertJsonPath('data.0.action', 'product.deactivated');

        Sanctum::actingAs($this->cashier);
        $this->getJson('/api/v1/audit-logs')->assertStatus(403);
    }

    public function test_notifications_settings_and_backup_restore(): void
    {
        $this->sell([['product_id' => $this->cable->id, 'quantity' => 8]], [['method' => 'cash', 'amount' => 40]]);
        $n = $this->getJson('/api/v1/notifications')->assertOk()->json('data');
        $this->assertSame(1, $n['counts']['low_stock']);
        $this->assertSame(1, $n['counts']['supplier_due']);

        Sanctum::actingAs($this->cashier);
        $c = $this->getJson('/api/v1/notifications')->json('data.counts');
        $this->assertSame(0, $c['supplier_due']); // no purchases permission
        $this->putJson('/api/v1/settings', ['printer' => ['width' => '58']])->assertStatus(403);
        $this->getJson('/api/v1/backups')->assertStatus(403);

        Sanctum::actingAs($this->owner);
        $this->putJson('/api/v1/settings', ['printer' => ['width' => '58'], 'invoice' => ['footer' => 'Footer XPOS']])->assertOk();
        $this->assertSame('58', $this->getJson('/api/v1/settings')->json('data')['printer.width']);
        $sale = SaleInvoice::first();
        $html = $this->get("/api/v1/sales/{$sale->id}/print?format=80mm")->assertOk()->getContent();
        $this->assertStringContainsString('58mm', $html);
        $this->assertStringContainsString('Footer XPOS', $html);

        Storage::fake('local');
        $b = $this->postJson('/api/v1/backups')->assertCreated()->json('data');
        $this->assertGreaterThan(0, $b['rows']);
        Customer::create(['name' => 'After backup', 'phone' => '1']);
        $this->postJson('/api/v1/backups/restore', ['backup_id' => $b['id'], 'confirm' => 'RESTORE'])->assertOk();
        $this->assertSame(0, Customer::where('name', 'After backup')->count());
        $this->assertSame(1, SaleInvoice::count());
        $this->assertDatabaseHas('backups', ['type' => 'pre_restore', 'status' => 'success']);
    }
}
