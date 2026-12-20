<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductImei;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PosFlowTest extends TestCase
{
    use RefreshDatabase;

    protected Branch $b1;
    protected Branch $b2;
    protected User $owner;
    protected User $cashier;
    protected User $manager2;
    protected Product $phone;
    protected Product $charger;
    protected Supplier $supplier;
    protected Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);

        $roles = Role::pluck('id', 'slug');
        $this->b1 = Branch::create(['code' => 'B01', 'name' => 'Main']);
        $this->b2 = Branch::create(['code' => 'B02', 'name' => 'Hawally']);
        $this->owner = User::create(['name' => 'Owner', 'username' => 'owner', 'password' => 'secret123', 'role_id' => $roles['owner'], 'branch_id' => $this->b1->id]);
        $this->cashier = User::create(['name' => 'Cashier', 'username' => 'cashier', 'password' => 'secret123', 'role_id' => $roles['cashier'], 'branch_id' => $this->b1->id]);
        $this->manager2 = User::create(['name' => 'BM2', 'username' => 'bm2', 'password' => 'secret123', 'role_id' => $roles['branch_manager'], 'branch_id' => $this->b2->id]);

        $this->phone = Product::create(['name' => 'iPhone', 'barcode' => 'P1', 'sale_price' => 300, 'tracks_imei' => true]);
        $this->charger = Product::create(['name' => 'Charger', 'barcode' => 'C1', 'sale_price' => 5]);
        $this->supplier = Supplier::create(['name' => 'Supplier']);
        $this->customer = Customer::create(['name' => 'Ali', 'phone' => '99999999', 'credit_limit' => 1000]);
    }

    protected function purchase(): array
    {
        Sanctum::actingAs($this->owner);

        return $this->postJson('/api/v1/purchases', [
            'supplier_id' => $this->supplier->id, 'branch_id' => $this->b1->id, 'paid_amount' => 400,
            'items' => [
                ['product_id' => $this->phone->id, 'quantity' => 2, 'unit_cost' => 250, 'imeis' => ['IMEI-A', 'IMEI-B']],
                ['product_id' => $this->charger->id, 'quantity' => 10, 'unit_cost' => 2],
            ],
        ])->assertCreated()->json('data');
    }

    public function test_login_returns_permission_object_and_cashier_has_no_sensitive_permissions(): void
    {
        $res = $this->postJson('/api/v1/auth/login', ['username' => 'cashier', 'password' => 'secret123', 'app' => 'cashier'])
            ->assertOk()->json('data');

        $this->assertNotEmpty($res['token']);
        $this->assertTrue($res['permissions']['sales.create']);
        $this->assertFalse($res['permissions']['sales.void']);
        $this->assertFalse($res['permissions']['sales.update']);
        $this->assertFalse($res['permissions']['inventory.adjust']);
        $this->assertFalse($res['modules']['sales']['void']);
    }

    public function test_sensitive_permission_cannot_be_granted_to_cashier(): void
    {
        Sanctum::actingAs($this->owner);
        $this->putJson("/api/v1/users/{$this->cashier->id}/permissions", ['overrides' => ['sales.void' => true]])
            ->assertStatus(422)->assertJsonPath('error_code', 'sensitive_permission');

        // even if forced in DB, hasPermission() still refuses
        $this->cashier->permissionOverrides()->attach(\App\Models\Permission::where('key', 'sales.void')->value('id'), ['allowed' => true]);
        $this->assertFalse($this->cashier->fresh()->hasPermission('sales.void'));
    }

    public function test_full_cycle_purchase_sale_partial_payment_receipt_void_and_imei_history(): void
    {
        $this->purchase();
        $this->assertEquals(120, (float) $this->supplier->fresh()->balance); // 520 - 400
        $this->assertEquals(2, ProductImei::where('status', 'in_stock')->count());

        // ---- cashier sells: 1 phone + 2 chargers, pays 110 cash, rest deferred ------------
        Sanctum::actingAs($this->cashier);
        $this->postJson('/api/v1/sales', ['items' => [['product_id' => $this->charger->id]], 'payments' => [['method' => 'cash', 'amount' => 5]]])
            ->assertStatus(422)->assertJsonPath('error_code', 'cash_session_required');

        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 20])->assertCreated();

        $sale = $this->postJson('/api/v1/sales', [
            'customer_id' => $this->customer->id,
            'items' => [
                ['product_id' => $this->phone->id, 'imeis' => ['imei-a']],
                ['product_id' => $this->charger->id, 'quantity' => 2],
            ],
            'payments' => [['method' => 'cash', 'amount' => 100], ['method' => 'knet', 'amount' => 10]],
        ])->assertCreated()->json('data');

        $inv = $sale['invoice'];
        $this->assertSame('100001', $inv['number']); // short numeric invoice number (6 → 8 digits), one counter for all branches
        $this->assertEquals(310, $inv['total']);
        $this->assertEquals(110, $inv['paid_amount']);
        $this->assertEquals(200, $inv['due_amount']);
        $this->assertEquals('partial', $inv['payment_status']);
        $this->assertEquals(254, $inv['cost_total']); // 250 phone + 2 x 2
        $this->assertEquals(200, (float) $this->customer->fresh()->balance);
        $this->assertEquals('sold', ProductImei::where('imei', 'IMEI-A')->value('status'));

        // Sold IMEI cannot be sold again
        $this->postJson('/api/v1/sales', ['items' => [['product_id' => $this->phone->id, 'imeis' => ['IMEI-A']]], 'payments' => [['method' => 'knet', 'amount' => 300]]])
            ->assertStatus(409)->assertJsonPath('error_code', 'imei_unavailable');

        // Cashier cannot delete or edit invoices
        $this->deleteJson("/api/v1/sales/{$inv['id']}", ['reason' => 'x'])->assertForbidden();
        $this->putJson("/api/v1/sales/{$inv['id']}", ['items' => [], 'payments' => []])->assertForbidden();
        $this->postJson('/api/v1/inventory/adjust', [])->assertForbidden();

        // ---- receipt voucher: customer pays 150 --------------------------------------------
        $this->postJson("/api/v1/customers/{$this->customer->id}/receipts", ['amount' => 150, 'method' => 'cash'])
            ->assertCreated()->assertJsonPath('data.customer_balance', 50);
        $this->assertEquals(50, (float) \App\Models\SaleInvoice::find($inv['id'])->due_amount);

        // Debt filter
        $this->getJson('/api/v1/customers?debt=with_debt')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/customers?debt=settled')->assertJsonPath('meta.total', 0);

        // Statement: sale 310 debit, 110 + 150 credit
        $st = $this->getJson("/api/v1/customers/{$this->customer->id}/statement")->assertOk()->json('data');
        $this->assertEquals(310, $st['total_debit']);
        $this->assertEquals(260, $st['total_credit']);
        $this->assertEquals(50, $st['closing_balance']);

        // ---- IMEI history -----------------------------------------------------------------
        $h = $this->getJson('/api/v1/imeis/IMEI-A/history')->assertOk()->json('data');
        $this->assertEquals(['purchased', 'sold'], array_column($h['history'], 'event'));
        $this->assertEquals('Ali', $h['summary']['customer']['name']);
        $this->assertNotNull($h['summary']['purchased_in']['number']);

        // ---- reports ------------------------------------------------------------------------
        Sanctum::actingAs($this->owner);
        $profit = $this->getJson('/api/v1/reports/profit')->assertOk()->json('data.totals');
        $this->assertEquals(310, $profit['net_sales']);
        $this->assertEquals(254, $profit['cogs']);
        $this->assertEquals(56, $profit['gross_profit']);

        $pm = $this->getJson('/api/v1/reports/payment-methods')->assertOk()->json('data');
        $this->assertEquals(250, $pm['total_cash']);     // 100 at counter + 150 receipt
        $this->assertEquals(10, $pm['total_knet']);
        $this->assertEquals(200, $pm['deferred_sales']);
        $this->assertEquals(50, $pm['deferred_still_due']);

        $cap = $this->getJson('/api/v1/reports/capital')->assertOk()->json('data.totals');
        $this->assertEquals(250 + 8 * 2, $cap['value_at_cost']);     // 1 phone + 8 chargers
        $this->assertEquals(300 + 8 * 5, $cap['value_at_retail']);

        // ---- owner voids the invoice -------------------------------------------------------
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 0])->assertCreated();
        $this->deleteJson("/api/v1/sales/{$inv['id']}", ['reason' => 'customer returned'])->assertOk();

        $this->assertEquals('in_stock', ProductImei::where('imei', 'IMEI-A')->value('status'));
        $this->assertEquals(10, (float) \App\Models\BranchStock::where('product_id', $this->charger->id)->value('quantity'));
        // customer had paid 150 by receipt → now has 150 credit in his favour
        $this->assertEquals(-150, (float) $this->customer->fresh()->balance);
        $this->assertEquals(['purchased', 'sold', 'sale_voided'], ProductImei::where('imei', 'IMEI-A')->first()->histories->pluck('event')->all());
    }

    public function test_stock_transfer_between_branches_with_imei(): void
    {
        $this->purchase();
        Sanctum::actingAs($this->owner);

        $t = $this->postJson('/api/v1/transfers', [
            'from_branch_id' => $this->b1->id, 'to_branch_id' => $this->b2->id,
            'items' => [['product_id' => $this->phone->id, 'imeis' => ['IMEI-B']], ['product_id' => $this->charger->id, 'quantity' => 4]],
        ])->assertCreated()->json('data');

        $this->assertEquals('pending', $t['status']);
        $this->assertEquals('reserved_transfer', ProductImei::where('imei', 'IMEI-B')->value('status'));
        $this->assertEquals(6, (float) \App\Models\BranchStock::where(['branch_id' => $this->b1->id, 'product_id' => $this->charger->id])->value('quantity'));

        // Branch 1 cashier cannot receive into branch 2
        Sanctum::actingAs($this->cashier);
        $this->postJson("/api/v1/transfers/{$t['id']}/receive")->assertForbidden();

        Sanctum::actingAs($this->manager2);
        $this->postJson("/api/v1/transfers/{$t['id']}/receive")->assertOk()->assertJsonPath('data.status', 'received');
        $this->postJson("/api/v1/transfers/{$t['id']}/receive")->assertStatus(422);

        $imei = ProductImei::where('imei', 'IMEI-B')->first();
        $this->assertEquals($this->b2->id, $imei->branch_id);
        $this->assertEquals('in_stock', $imei->status);
        $this->assertEquals(['purchased', 'transfer_out', 'transfer_in'], $imei->histories->pluck('event')->all());

        $stock = \App\Models\BranchStock::where(['branch_id' => $this->b2->id, 'product_id' => $this->charger->id])->first();
        $this->assertEquals(4, (float) $stock->quantity);
        $this->assertEquals(2, (float) $stock->avg_cost);
    }

    public function test_rejected_transfer_returns_stock_to_source(): void
    {
        $this->purchase();
        Sanctum::actingAs($this->owner);
        $t = $this->postJson('/api/v1/transfers', [
            'from_branch_id' => $this->b1->id, 'to_branch_id' => $this->b2->id,
            'items' => [['product_id' => $this->charger->id, 'quantity' => 3]],
        ])->json('data');

        Sanctum::actingAs($this->manager2);
        $this->postJson("/api/v1/transfers/{$t['id']}/reject", ['reason' => 'damaged'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertEquals(10, (float) \App\Models\BranchStock::where(['branch_id' => $this->b1->id, 'product_id' => $this->charger->id])->value('quantity'));
    }

    public function test_credit_sale_requires_customer_and_respects_credit_limit(): void
    {
        $this->purchase();
        Sanctum::actingAs($this->cashier);

        $this->postJson('/api/v1/sales', ['items' => [['product_id' => $this->charger->id]], 'payments' => []])
            ->assertStatus(422)->assertJsonPath('error_code', 'customer_required');

        $this->customer->update(['credit_limit' => 100]);
        $this->postJson('/api/v1/sales', ['customer_id' => $this->customer->id, 'items' => [['product_id' => $this->phone->id, 'imeis' => ['IMEI-A']]], 'payments' => []])
            ->assertStatus(422)->assertJsonPath('error_code', 'credit_limit_exceeded');

        // fully deferred within limit
        $this->postJson('/api/v1/sales', ['customer_id' => $this->customer->id, 'items' => [['product_id' => $this->charger->id, 'quantity' => 2]], 'payments' => []])
            ->assertCreated()->assertJsonPath('data.invoice.payment_status', 'unpaid');
        $this->assertEquals(10, (float) $this->customer->fresh()->balance);
    }

    public function test_cash_change_and_discount_limit(): void
    {
        $this->purchase();
        Sanctum::actingAs($this->cashier);
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 0]);

        $r = $this->postJson('/api/v1/sales', ['items' => [['product_id' => $this->charger->id]], 'payments' => [['method' => 'cash', 'amount' => 20]]])
            ->assertCreated()->json('data');
        $this->assertEquals(15, $r['change_due']);
        $this->assertEquals(5, $r['invoice']['payments'][0]['amount']);

        // 50% discount > 10% cashier limit
        $this->postJson('/api/v1/sales', ['items' => [['product_id' => $this->charger->id, 'discount' => 2.5]], 'payments' => [['method' => 'cash', 'amount' => 5]]])
            ->assertStatus(403)->assertJsonPath('error_code', 'discount_limit');
    }

    public function test_owner_edits_invoice_after_issue(): void
    {
        $this->purchase();
        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 0]);
        $inv = $this->postJson('/api/v1/sales', ['branch_id' => $this->b1->id, 'items' => [['product_id' => $this->charger->id, 'quantity' => 2]], 'payments' => [['method' => 'cash', 'amount' => 10]]])->json('data.invoice');

        $this->putJson("/api/v1/sales/{$inv['id']}", [
            'edit_reason' => 'wrong qty', 'items' => [['product_id' => $this->charger->id, 'quantity' => 3]], 'payments' => [['method' => 'knet', 'amount' => 15]],
        ])->assertOk()->assertJsonPath('data.total', 15);

        $this->assertEquals(7, (float) \App\Models\BranchStock::where(['branch_id' => $this->b1->id, 'product_id' => $this->charger->id])->value('quantity'));
        $this->assertEquals(15, (float) \App\Models\Payment::where('sale_invoice_id', $inv['id'])->sum('amount'));
    }

    public function test_branch_scoping_for_branch_users(): void
    {
        Sanctum::actingAs($this->cashier);
        $this->getJson("/api/v1/sales?branch_id={$this->b2->id}")->assertForbidden();
        $this->getJson('/api/v1/reports/profit')->assertForbidden(); // cashier has no reports.profit
    }

    public function test_checkout_records_order_type_and_requires_address_for_delivery(): void
    {
        $this->purchase();
        Sanctum::actingAs($this->cashier);
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 0])->assertCreated();

        $base = ['items' => [['product_id' => $this->charger->id, 'quantity' => 1]], 'payments' => [['method' => 'cash', 'amount' => 5]]];

        $this->postJson('/api/v1/sales', $base + ['order_type' => 'delivery'])->assertStatus(422);

        $this->postJson('/api/v1/sales', $base + ['order_type' => 'delivery', 'delivery_address' => 'Salmiya, Block 10'])
            ->assertCreated()->assertJsonPath('data.invoice.order_type', 'delivery')
            ->assertJsonPath('data.invoice.delivery_address', 'Salmiya, Block 10');

        $this->postJson('/api/v1/sales', $base)->assertCreated()->assertJsonPath('data.invoice.order_type', 'in_store');
    }
}
