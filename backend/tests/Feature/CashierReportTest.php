<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CashSession;
use App\Models\Expense;
use App\Models\Product;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Profit & expenses report filtered by cashier: summary, products sold, expenses; RBAC + branch isolation. */
class CashierReportTest extends TestCase
{
    use RefreshDatabase;

    protected Branch $b1;
    protected Branch $b2;
    protected User $owner;
    protected User $c1;
    protected User $c2;
    protected User $c3;
    protected User $bm2;
    protected User $accountant;
    protected Product $charger;
    protected Product $cable;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $roles = Role::pluck('id', 'slug');
        $this->b1 = Branch::create(['code' => 'B01', 'name' => 'Main']);
        $this->b2 = Branch::create(['code' => 'B02', 'name' => 'Hawally']);
        $mk = fn ($n, $role, $b) => User::create(['name' => $n, 'username' => strtolower($n), 'password' => 'secret123', 'role_id' => $roles[$role], 'branch_id' => $b->id]);
        $this->owner = $mk('Owner', 'owner', $this->b1);
        $this->c1 = $mk('Ali', 'cashier', $this->b1);
        $this->c2 = $mk('Badr', 'cashier', $this->b1);
        $this->c3 = $mk('Fahad', 'cashier', $this->b2);
        $this->bm2 = $mk('Manager2', 'branch_manager', $this->b2);
        $this->accountant = $mk('Acc', 'accountant', $this->b1);
        $this->charger = Product::create(['name' => 'Charger', 'barcode' => 'C1', 'sale_price' => 10]);
        $this->cable = Product::create(['name' => 'Cable', 'barcode' => 'C2', 'sale_price' => 4]);

        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/purchases', ['supplier_id' => Supplier::create(['name' => 'S'])->id, 'branch_id' => $this->b1->id, 'paid_amount' => 0,
            'items' => [['product_id' => $this->charger->id, 'quantity' => 20, 'unit_cost' => 6], ['product_id' => $this->cable->id, 'quantity' => 20, 'unit_cost' => 1]]])->assertCreated();

        // Ali: 2 chargers (20, cost 12) + 1 cable (4, cost 1) with an invoice discount of 2 → net 22
        $this->sell($this->c1, [['product_id' => $this->charger->id, 'quantity' => 2], ['product_id' => $this->cable->id, 'quantity' => 1]], 2);
        // Badr: 3 cables (12, cost 3)
        $this->sell($this->c2, [['product_id' => $this->cable->id, 'quantity' => 3]]);

        // expenses: recorded by Ali, taken from Ali's shift by someone else, and the owner's own one
        $shift = CashSession::query()->where('user_id', $this->c1->id)->first();
        Expense::create(['title' => 'Tea', 'category' => 'other', 'amount' => 1.5, 'expense_date' => now()->toDateString(), 'method' => 'cash', 'branch_id' => $this->b1->id, 'user_id' => $this->c1->id]);
        Expense::create(['title' => 'Bags', 'category' => 'other', 'amount' => 0.5, 'expense_date' => now()->toDateString(), 'method' => 'cash', 'branch_id' => $this->b1->id, 'user_id' => $this->owner->id, 'cash_session_id' => $shift->id]);
        Expense::create(['title' => 'Rent', 'category' => 'other', 'amount' => 100, 'expense_date' => now()->toDateString(), 'method' => 'transfer', 'branch_id' => $this->b1->id, 'user_id' => $this->owner->id]);
    }

    protected function sell(User $user, array $items, float $discount = 0): void
    {
        Sanctum::actingAs($user);
        if (! CashSession::query()->where('user_id', $user->id)->where('status', 'open')->exists()) {
            $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 0])->assertSuccessful();
        }
        $total = collect($items)->sum(fn ($i) => $i['quantity'] * ($i['product_id'] === $this->charger->id ? 10 : 4)) - $discount;
        $this->postJson('/api/v1/sales', ['send_whatsapp' => false, 'discount' => $discount, 'items' => $items, 'payments' => [['method' => 'cash', 'amount' => $total]]])->assertCreated();
    }

    public function test_cashier_options_follow_the_branch(): void
    {
        Sanctum::actingAs($this->owner);
        $names = collect($this->getJson('/api/v1/reports/cashiers?branch_id='.$this->b1->id)->assertOk()->json('data'))->pluck('name');
        $this->assertContains('Ali', $names);
        $this->assertContains('Badr', $names);
        $this->assertNotContains('Fahad', $names);

        $names2 = collect($this->getJson('/api/v1/reports/cashiers?branch_id='.$this->b2->id)->json('data'))->pluck('name');
        $this->assertContains('Fahad', $names2);
        $this->assertNotContains('Ali', $names2);
    }

    public function test_summary_products_and_expenses_of_one_cashier(): void
    {
        Sanctum::actingAs($this->owner);
        $q = 'from='.now()->toDateString().'&to='.now()->toDateString().'&branch_id='.$this->b1->id;

        $t = $this->getJson("/api/v1/reports/profit?$q&user_id={$this->c1->id}")->assertOk()->json('data');
        $this->assertSame('Ali', $t['cashier']['name']);
        $this->assertEquals(22, $t['totals']['net_sales']);
        $this->assertEquals(13, $t['totals']['cogs']);
        $this->assertEquals(9, $t['totals']['gross_profit']);
        $this->assertEquals(2, $t['totals']['expenses']);      // his own + the one from his shift, not the rent
        $this->assertEquals(7, $t['totals']['net_profit']);

        $p = $this->getJson("/api/v1/reports/profit/products?$q&user_id={$this->c1->id}")->assertOk()->json('data');
        $rows = collect($p['products'])->keyBy('product.name');
        $this->assertEquals(2, $rows['Charger']['quantity']);
        $this->assertEqualsWithDelta(20 * 22 / 24, $rows['Charger']['sales'], 0.001); // invoice discount spread over the lines
        $this->assertEquals(22, $p['totals']['sales']);
        $this->assertEquals(9, $p['totals']['profit']);
        $this->assertEquals(1, $rows['Cable']['quantity']);

        $e = $this->getJson("/api/v1/expenses?$q&user_id={$this->c1->id}")->assertOk()->json();
        $this->assertEqualsCanonicalizing(['Tea', 'Bags'], array_column($e['data'], 'title'));
        $this->assertEquals(2, $e['summary']['total']);

        // all cashiers
        $all = $this->getJson("/api/v1/reports/profit?$q")->json('data.totals');
        $this->assertEquals(34, $all['net_sales']);
        $this->assertEquals(102, $all['expenses']);
        $this->assertEquals(34, $this->getJson("/api/v1/reports/profit/products?$q")->json('data.totals.sales'));
        $this->assertEquals(12, $this->getJson("/api/v1/reports/payment-methods?$q&user_id={$this->c2->id}")->json('data.total_cash'));
    }

    public function test_rbac_and_branch_isolation(): void
    {
        Sanctum::actingAs($this->c1); // a cashier sees no cost / profit
        $this->getJson('/api/v1/reports/profit/products')->assertStatus(403);
        $this->getJson('/api/v1/reports/cashiers')->assertStatus(403);
        $this->getJson('/api/v1/reports/profit?user_id='.$this->c1->id)->assertStatus(403);

        Sanctum::actingAs($this->bm2); // manager of another branch
        $this->getJson('/api/v1/reports/cashiers?branch_id='.$this->b1->id)->assertStatus(403);
        $this->getJson('/api/v1/reports/profit/products?branch_id='.$this->b1->id)->assertStatus(403);
        // his own branch only, even when naming a cashier of branch 1
        $this->assertEquals(0, $this->getJson('/api/v1/reports/profit/products?user_id='.$this->c1->id)->json('data.totals.sales'));
        $this->assertNotContains('Ali', collect($this->getJson('/api/v1/reports/cashiers')->json('data'))->pluck('name'));

        Sanctum::actingAs($this->accountant); // accounting role: allowed in its branch
        $this->getJson('/api/v1/reports/profit/products?user_id='.$this->c2->id)->assertOk()->assertJsonPath('data.totals.sales', 12);
    }
}
