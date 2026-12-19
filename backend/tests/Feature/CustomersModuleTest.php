<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Role;
use App\Models\SaleInvoice;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CustomersModuleTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;
    protected User $cashier;
    protected Customer $ali;
    protected Customer $sara;
    protected Customer $omar;
    protected Product $phone;
    protected Product $case;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $roles = Role::pluck('id', 'slug');
        $b = Branch::create(['code' => 'B01', 'name' => 'Main']);
        $this->owner = User::create(['name' => 'Owner', 'username' => 'owner', 'password' => 'secret123', 'role_id' => $roles['owner'], 'branch_id' => $b->id]);
        $this->cashier = User::create(['name' => 'Cashier', 'username' => 'c1', 'password' => 'secret123', 'role_id' => $roles['cashier'], 'branch_id' => $b->id]);
        $this->phone = Product::create(['name' => 'iPhone', 'barcode' => 'P1', 'sale_price' => 300, 'tracks_imei' => true]);
        $this->case = Product::create(['name' => 'Case', 'barcode' => 'C1', 'sale_price' => 5]);

        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/purchases', ['supplier_id' => Supplier::create(['name' => 'S'])->id, 'branch_id' => $b->id, 'paid_amount' => 0, 'items' => [
            ['product_id' => $this->phone->id, 'quantity' => 3, 'unit_cost' => 250, 'imeis' => ['IMEI-1', 'IMEI-2', 'IMEI-3']],
            ['product_id' => $this->case->id, 'quantity' => 20, 'unit_cost' => 1],
        ]])->assertCreated();
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 0]);

        $this->postJson('/api/v1/customers', ['name' => 'Ali Salem', 'phone' => '55510001', 'phone_alt' => '22220001', 'email' => 'ali@example.com', 'credit_limit' => 1000, 'notes' => 'VIP'])
            ->assertCreated()->assertJsonPath('data.branch.code', 'B01');
        $this->ali = Customer::where('phone', '55510001')->first();
        $this->sara = Customer::create(['name' => 'Sara', 'phone' => '55510002']);
        $this->omar = Customer::create(['name' => 'Omar', 'phone' => '55510003']);

        // Ali: phone (IMEI-1) 300 partly paid 100 + 2 cases paid ; Sara: case paid ; Omar: phone IMEI-2 then returned
        $this->sell($this->ali, [['product_id' => $this->phone->id, 'imeis' => ['IMEI-1']]], [['method' => 'knet', 'amount' => 100]]);
        $this->sell($this->ali, [['product_id' => $this->case->id, 'quantity' => 2]], [['method' => 'cash', 'amount' => 10]]);
        $this->sell($this->sara, [['product_id' => $this->case->id, 'quantity' => 1]], [['method' => 'cash', 'amount' => 5]]);
        $omarSale = $this->sell($this->omar, [['product_id' => $this->phone->id, 'imeis' => ['IMEI-2']]], [['method' => 'cash', 'amount' => 100]]);
        $this->deleteJson('/api/v1/sales/'.$omarSale['invoice']['id'], ['reason' => 'Customer changed mind'])->assertOk();
    }

    protected function sell(Customer $c, array $items, array $payments): array
    {
        return $this->postJson('/api/v1/sales', ['send_whatsapp' => false, 'customer_id' => $c->id, 'items' => $items, 'payments' => $payments])->assertCreated()->json('data');
    }

    public function test_list_search_tabs_and_kpis(): void
    {
        $this->getJson('/api/v1/customers/summary')->assertOk()
            ->assertJsonPath('data.total', 3)->assertJsonPath('data.with_debt', 1)->assertJsonPath('data.settled', 2)
            ->assertJsonPath('data.with_imei', 2)->assertJsonPath('data.overdue', 0)->assertJsonPath('data.total_due', 200);

        $this->getJson('/api/v1/customers?debt=with_debt')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.name', 'Ali Salem')
            ->assertJsonPath('data.0.invoices_count', 2)->assertJsonPath('data.0.branch.code', 'B01');
        $this->assertNotNull($this->getJson('/api/v1/customers?debt=with_debt')->json('data.0.last_purchase_at'));
        $this->getJson('/api/v1/customers?debt=settled')->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/customers?debt=with_imei')->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/customers?search=ali@example')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/customers?search=22220001')->assertJsonPath('meta.total', 1);   // landline
        $this->getJson('/api/v1/customers?search=5551')->assertJsonPath('meta.total', 3);       // mobile
        $this->getJson('/api/v1/customers/summary?search=Sara')->assertJsonPath('data.total', 1)->assertJsonPath('data.total_due', 0);
        $this->getJson('/api/v1/customers?debt=bogus')->assertStatus(422);

        // overdue: Ali's due invoice older than the limit
        SaleInvoice::where('customer_id', $this->ali->id)->update(['created_at' => now()->subDays(45)]);
        $this->getJson('/api/v1/customers/summary')->assertJsonPath('data.overdue', 1);
        $this->getJson('/api/v1/customers?debt=overdue')->assertJsonPath('data.0.name', 'Ali Salem');
    }

    public function test_profile_products_devices_returns_and_statement(): void
    {
        $this->getJson('/api/v1/customers/'.$this->ali->id)->assertOk()
            ->assertJsonPath('data.customer.phone_alt', '22220001')->assertJsonPath('data.customer.notes', 'VIP')
            ->assertJsonPath('data.stats.invoices', 2)->assertJsonPath('data.stats.total_purchases', 310)
            ->assertJsonPath('data.stats.balance', 200)->assertJsonPath('data.stats.devices', 1)->assertJsonPath('data.stats.returns', 0);

        $this->getJson('/api/v1/customers/'.$this->ali->id.'/products')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/customers/'.$this->ali->id.'/imeis')->assertJsonPath('data.0.imei', 'IMEI-1')->assertJsonPath('data.0.status', 'sold');
        $this->getJson('/api/v1/customers/'.$this->ali->id.'/invoices')->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.source', 'pos');

        // Omar: return kept with IMEI, refunded money, device marked returned
        $this->getJson('/api/v1/customers/'.$this->omar->id)->assertJsonPath('data.stats.returns', 1)->assertJsonPath('data.stats.total_returns', 300)->assertJsonPath('data.stats.balance', 0);
        $this->getJson('/api/v1/customers/'.$this->omar->id.'/returns')->assertOk()
            ->assertJsonPath('data.0.items.0.imei', 'IMEI-2')->assertJsonPath('data.0.refunded', 100)->assertJsonPath('data.0.debt_cleared', 200)
            ->assertJsonPath('data.0.reason', 'Customer changed mind');
        $this->getJson('/api/v1/customers/'.$this->omar->id.'/imeis')->assertJsonPath('data.0.status', 'returned');

        // collect payment updates balance + statement
        $this->postJson('/api/v1/customers/'.$this->ali->id.'/receipts', ['amount' => 150, 'method' => 'cash'])->assertCreated()->assertJsonPath('data.customer_balance', 50);
        $this->postJson('/api/v1/customers/'.$this->ali->id.'/receipts', ['amount' => 60, 'method' => 'cash'])->assertStatus(422)->assertJsonPath('error_code', 'amount_exceeds_balance');
        $st = $this->getJson('/api/v1/customers/'.$this->ali->id.'/statement')->assertOk();
        $this->assertSame(50, (int) $st->json('data.closing_balance'));
        $html = $this->get('/api/v1/customers/'.$this->ali->id.'/statement/print')->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')->getContent();
        $this->assertStringContainsString('كشف حساب عميل', $html);
        $this->assertStringContainsString('سند قبض', $html);
        $this->assertStringContainsString('50.000', $html);
    }

    public function test_cashier_can_view_and_collect_but_not_delete(): void
    {
        Sanctum::actingAs($this->cashier);
        $this->getJson('/api/v1/customers/summary')->assertOk();
        $this->getJson('/api/v1/customers/'.$this->ali->id.'/returns')->assertOk();
        $this->deleteJson('/api/v1/customers/'.$this->sara->id)->assertStatus(403);
        $this->assertSame(3, Customer::count());
    }
}
