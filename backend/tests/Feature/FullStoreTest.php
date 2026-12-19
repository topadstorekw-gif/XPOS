<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\CashSession;
use App\Models\Customer;
use App\Models\CustomerLedgerEntry;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductImei;
use App\Models\Role;
use App\Models\SaleInvoice;
use App\Models\SaleReturn;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Whole-store scenario across every module, then cross-checks that all the books agree:
 * stock = movements, IMEI count = stock, supplier / customer balances = ledgers,
 * drawer = payments, profit report = invoices − returns.
 */
class FullStoreTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;
    protected User $cashier;
    protected Branch $main;
    protected Branch $mall;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $roles = Role::pluck('id', 'slug');
        $this->main = Branch::create(['code' => 'B01', 'name' => 'Main', 'is_main' => true]);
        $this->mall = Branch::create(['code' => 'B02', 'name' => 'Mall']);
        $this->owner = User::create(['name' => 'Owner', 'username' => 'owner', 'password' => 'secret123', 'role_id' => $roles['owner'], 'branch_id' => $this->main->id]);
        $this->cashier = User::create(['name' => 'Cashier', 'username' => 'c1', 'password' => 'secret123', 'role_id' => $roles['cashier'], 'branch_id' => $this->main->id]);
    }

    public function test_whole_store_flow_and_books_agree(): void
    {
        Sanctum::actingAs($this->owner);
        $phone = Product::create(['name' => 'iPhone', 'cost_price' => 0, 'sale_price' => 350, 'tracks_imei' => true, 'warranty_period' => 12, 'warranty_unit' => 'months']);
        $case = Product::create(['name' => 'Case', 'cost_price' => 0, 'sale_price' => 5, 'alert_quantity' => 5]);
        $sid = $this->postJson('/api/v1/suppliers', ['name' => 'Gulf', 'phone' => '55500011', 'opening_balance' => 50])->assertCreated()->json('data.id');

        // ---------- purchases + weighted average cost
        $imeis = ['351000000000001', '351000000000002', '351000000000003', '351000000000004'];
        $this->postJson('/api/v1/purchases', ['supplier_id' => $sid, 'branch_id' => $this->main->id, 'paid_amount' => 100,
            'items' => [['product_id' => $phone->id, 'quantity' => 4, 'unit_cost' => 250, 'imeis' => $imeis], ['product_id' => $case->id, 'quantity' => 10, 'unit_cost' => 1]]])->assertCreated();
        $this->postJson('/api/v1/purchases', ['supplier_id' => $sid, 'branch_id' => $this->main->id, 'paid_amount' => 0,
            'items' => [['product_id' => $case->id, 'quantity' => 10, 'unit_cost' => 2]]])->assertCreated();
        $this->assertEquals(1.5, $case->fresh()->cost_price); // (10×1 + 10×2) / 20
        // duplicate IMEI is rejected and nothing moves
        $stockBefore = BranchStock::sum('quantity');
        $this->postJson('/api/v1/purchases', ['supplier_id' => $sid, 'branch_id' => $this->main->id, 'paid_amount' => 0,
            'items' => [['product_id' => $phone->id, 'quantity' => 1, 'unit_cost' => 250, 'imeis' => ['351000000000001']]]])->assertStatus(409)->assertJsonPath('error_code', 'imei_exists');
        $this->assertEquals($stockBefore, BranchStock::sum('quantity'));

        // ---------- transfer main → mall (IMEI + quantity), received at source cost
        $t = $this->postJson('/api/v1/transfers', ['from_branch_id' => $this->main->id, 'to_branch_id' => $this->mall->id,
            'items' => [['product_id' => $phone->id, 'imeis' => ['351000000000004']], ['product_id' => $case->id, 'quantity' => 4]]])->assertCreated()->json('data.id');
        $this->assertSame(ProductImei::RESERVED_TRANSFER, ProductImei::where('imei', '351000000000004')->value('status'));
        $this->postJson("/api/v1/transfers/{$t}/receive")->assertOk();
        $this->assertEquals(1.5, BranchStock::where('branch_id', $this->mall->id)->where('product_id', $case->id)->value('avg_cost'));

        // ---------- cashier: shift + sales, RBAC & branch isolation
        Sanctum::actingAs($this->cashier);
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 20])->assertCreated();
        $cust = $this->postJson('/api/v1/customers', ['name' => 'Ali', 'phone' => '99991111'])->assertCreated()->json('data.id');
        $cash = $this->postJson('/api/v1/sales', ['items' => [['product_id' => $phone->id, 'imeis' => ['351000000000001']], ['product_id' => $case->id, 'quantity' => 2]],
            'payments' => [['method' => 'cash', 'amount' => 400]]], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data');
        $this->assertEquals(40, $cash['change_due']);
        $credit = $this->postJson('/api/v1/sales', ['customer_id' => $cust, 'items' => [['product_id' => $phone->id, 'imeis' => ['351000000000002']]],
            'payments' => [['method' => 'knet', 'amount' => 100]]])->assertCreated()->json('data.invoice');
        $this->assertEquals(250, $credit['due_amount']);
        // same IMEI twice → refused, nothing sold
        $this->postJson('/api/v1/sales', ['items' => [['product_id' => $phone->id, 'imeis' => ['351000000000001']]], 'payments' => [['method' => 'cash', 'amount' => 350]]])
            ->assertStatus(409)->assertJsonPath('error_code', 'imei_unavailable');
        // the cashier never sees cost / profit / sensitive screens, and cannot work in another branch
        $this->assertArrayNotHasKey('cost_price', $this->getJson('/api/v1/products')->json('data.0'));
        foreach (['/api/v1/reports/profit', '/api/v1/reports/capital', '/api/v1/audit-logs', '/api/v1/backups', '/api/v1/license-admin/licenses', '/api/v1/users', '/api/v1/expenses'] as $url) {
            $this->getJson($url)->assertStatus(403);
        }
        $this->postJson('/api/v1/sales', ['branch_id' => $this->mall->id, 'items' => [['product_id' => $case->id, 'quantity' => 1]], 'payments' => [['method' => 'cash', 'amount' => 5]]])
            ->assertStatus(403)->assertJsonPath('error_code', 'branch_forbidden');
        $this->deleteJson("/api/v1/sales/{$credit['id']}", ['reason' => 'x'])->assertStatus(403);
        $this->postJson('/api/v1/inventory/adjust', ['branch_id' => $this->main->id, 'product_id' => $case->id, 'new_quantity' => 99, 'reason' => 'x'])->assertStatus(403);
        $this->postJson('/api/v1/returns/sales', [])->assertStatus(403); // returns.sales not granted by default

        // ---------- owner: return, expense, inactive product, stopped branch
        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/cash-sessions/open', ['branch_id' => $this->main->id, 'opening_cash' => 50])->assertCreated();
        $caseLine = collect($cash['invoice']['items'])->firstWhere('product_id', $case->id);
        $this->postJson('/api/v1/returns/sales', ['sale_invoice_id' => $cash['invoice']['id'], 'refund_method' => 'cash', 'reason' => 'لون',
            'items' => [['sale_item_id' => $caseLine['id'], 'quantity' => 1, 'condition' => 'resellable']]])->assertCreated();
        $this->postJson('/api/v1/expenses', ['title' => 'Rent', 'category' => 'rent', 'amount' => 30, 'expense_date' => now()->toDateString(), 'method' => 'knet', 'branch_id' => $this->main->id])->assertCreated();

        $this->patchJson("/api/v1/products/{$case->id}/status", ['is_active' => false])->assertOk();
        $this->postJson('/api/v1/sales', ['branch_id' => $this->main->id, 'items' => [['product_id' => $case->id, 'quantity' => 1]], 'payments' => [['method' => 'cash', 'amount' => 5]]])
            ->assertStatus(422)->assertJsonPath('error_code', 'product_inactive');
        $this->getJson('/api/v1/products?status=inactive')->assertJsonPath('meta.total', 1); // still listed
        $this->patchJson("/api/v1/products/{$case->id}/status", ['is_active' => true])->assertOk();

        $this->patchJson("/api/v1/branches/{$this->mall->id}/status", ['is_active' => false])->assertOk();
        $this->postJson('/api/v1/sales', ['branch_id' => $this->mall->id, 'items' => [['product_id' => $case->id, 'quantity' => 1]], 'payments' => [['method' => 'cash', 'amount' => 5]]])
            ->assertStatus(409)->assertJsonPath('error_code', 'branch_inactive');
        $this->postJson('/api/v1/transfers', ['from_branch_id' => $this->main->id, 'to_branch_id' => $this->mall->id, 'items' => [['product_id' => $case->id, 'quantity' => 1]]])
            ->assertStatus(409)->assertJsonPath('error_code', 'branch_inactive');
        $this->assertEquals(4, BranchStock::where('branch_id', $this->mall->id)->where('product_id', $case->id)->value('quantity')); // data kept
        $this->patchJson("/api/v1/branches/{$this->mall->id}/status", ['is_active' => true])->assertOk();

        // ---------- supplier payment + customer receipt
        $this->postJson("/api/v1/suppliers/{$sid}/payments", ['direction' => 'pay', 'amount' => 200, 'method' => 'knet'])->assertCreated();
        $this->postJson("/api/v1/customers/{$cust}/receipts", ['amount' => 50, 'method' => 'cash', 'branch_id' => $this->main->id])->assertCreated();

        // ---------- cashier closes the shift; manager sees the shortage and reviews
        Sanctum::actingAs($this->cashier);
        $shift = CashSession::where('user_id', $this->cashier->id)->firstOrFail();
        $expected = $this->getJson("/api/v1/cash-sessions/{$shift->id}")->json('data.expected_cash');
        $this->assertEquals(380, $expected); // 20 opening + 360 net cash sale
        $this->postJson("/api/v1/cash-sessions/{$shift->id}/close", ['counted_cash' => 379])->assertOk()->assertJsonPath('data.difference', -1);
        Sanctum::actingAs($this->owner);
        $this->getJson('/api/v1/notifications')->assertJsonPath('data.counts.shifts', 1);
        $this->postJson("/api/v1/cash-sessions/{$shift->id}/review", ['notes' => 'ok'])->assertOk();

        // ---------- reports
        $profit = $this->getJson('/api/v1/reports/profit')->assertOk()->json('data.totals');
        $sold = (float) SaleInvoice::where('status', 'completed')->sum('total');
        $returned = (float) SaleReturn::sum('total');
        $this->assertEquals(round($sold - $returned, 3), $profit['net_sales']);
        $this->assertEquals(30, $profit['expenses']);
        $this->assertEquals(round($profit['gross_profit'] - 30, 3), $profit['net_profit']);
        $this->capitalCheck();

        $this->assertBooksAgree();
    }

    /** Capital at cost: in-stock IMEIs at own cost + regular stock at branch average. */
    protected function capitalCheck(): void
    {
        $capital = $this->getJson('/api/v1/reports/capital/breakdown')->assertOk()->json('data.total');
        $imei = (float) ProductImei::where('status', ProductImei::IN_STOCK)->sum('cost');
        $regular = (float) BranchStock::query()->join('products', 'products.id', '=', 'branch_stocks.product_id')
            ->where('products.tracks_imei', false)->where('branch_stocks.quantity', '>', 0)->selectRaw('SUM(branch_stocks.quantity * branch_stocks.avg_cost) v')->value('v');
        $this->assertEquals(round($imei + $regular, 3), $capital);
    }

    protected function assertBooksAgree(): void
    {
        // stock = sum of movements, per branch / product
        foreach (BranchStock::all() as $s) {
            $moves = (float) StockMovement::where('branch_id', $s->branch_id)->where('product_id', $s->product_id)->sum('quantity');
            $this->assertEquals(round($moves, 3), round((float) $s->quantity, 3), "stock vs movements: branch {$s->branch_id} product {$s->product_id}");
            $product = Product::find($s->product_id);
            if ($product->tracks_imei) {
                $devices = ProductImei::where('branch_id', $s->branch_id)->where('product_id', $s->product_id)->whereIn('status', [ProductImei::IN_STOCK, ProductImei::RESERVED_APP])->count();
                $this->assertEquals($devices, (float) $s->quantity, "IMEI count vs stock: branch {$s->branch_id}");
            }
        }
        // supplier & customer balances = their ledgers
        foreach (Supplier::all() as $sup) {
            $this->assertEquals(round((float) SupplierLedgerEntry::where('supplier_id', $sup->id)->selectRaw('SUM(credit - debit) b')->value('b'), 3), (float) $sup->balance);
        }
        foreach (Customer::all() as $c) {
            $this->assertEquals(round((float) CustomerLedgerEntry::where('customer_id', $c->id)->selectRaw('SUM(debit - credit) b')->value('b'), 3), (float) $c->balance);
        }
        // drawer = opening + cash payments for every closed shift
        foreach (CashSession::where('status', 'closed')->get() as $sh) {
            $cash = (float) Payment::where('cash_session_id', $sh->id)->where('method', 'cash')->sum('amount');
            $this->assertEquals(round((float) $sh->opening_cash + $cash, 3), (float) $sh->expected_cash);
        }
        // invoice due = total − paid − returned-against-debt, never negative
        foreach (SaleInvoice::all() as $inv) {
            $this->assertGreaterThanOrEqual(0, (float) $inv->due_amount);
            $this->assertLessThanOrEqual((float) $inv->total + 0.0005, (float) $inv->returned_total);
        }
    }
}
