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

class SalesModuleTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;
    protected User $c1;
    protected User $c2;
    protected User $bm;
    protected Customer $ali;
    protected Product $p;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $roles = Role::pluck('id', 'slug');
        $b1 = Branch::create(['code' => 'B01', 'name' => 'Main']);
        $this->owner = User::create(['name' => 'Owner', 'username' => 'owner', 'password' => 'secret123', 'role_id' => $roles['owner'], 'branch_id' => $b1->id]);
        $this->bm = User::create(['name' => 'BM', 'username' => 'bm', 'password' => 'secret123', 'role_id' => $roles['branch_manager'], 'branch_id' => $b1->id]);
        $this->c1 = User::create(['name' => 'Cashier One', 'username' => 'c1', 'password' => 'secret123', 'role_id' => $roles['cashier'], 'branch_id' => $b1->id]);
        $this->c2 = User::create(['name' => 'Cashier Two', 'username' => 'c2', 'password' => 'secret123', 'role_id' => $roles['cashier'], 'branch_id' => $b1->id]);
        $this->ali = Customer::create(['name' => 'Ali Salem', 'phone' => '55512345', 'credit_limit' => 1000]);
        $this->p = Product::create(['name' => 'Charger', 'barcode' => 'C1', 'sale_price' => 10]);

        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/purchases', ['supplier_id' => Supplier::create(['name' => 'S'])->id, 'branch_id' => $b1->id, 'paid_amount' => 0,
            'items' => [['product_id' => $this->p->id, 'quantity' => 50, 'unit_cost' => 2]]])->assertCreated();

        // c1: paid (pos), partial (app, Ali), unpaid (Ali) ; c2: paid (pos)
        $this->sell($this->c1, [['method' => 'cash', 'amount' => 10]]);
        $this->sell($this->c1, [['method' => 'knet', 'amount' => 4]], $this->ali->id, 'app');
        $this->sell($this->c1, [], $this->ali->id);
        $this->sell($this->c2, [['method' => 'cash', 'amount' => 10]]);
    }

    protected function sell(User $u, array $payments, ?int $customer = null, string $source = 'pos'): array
    {
        Sanctum::actingAs($u);
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 0]);

        return $this->postJson('/api/v1/sales', ['send_whatsapp' => false, 'customer_id' => $customer, 'source' => $source,
            'items' => [['product_id' => $this->p->id, 'quantity' => 1]], 'payments' => $payments])->assertCreated()->json('data');
    }

    public function test_status_tabs_counts_and_filters(): void
    {
        Sanctum::actingAs($this->owner);
        $this->getJson('/api/v1/sales/counts')->assertOk()
            ->assertJsonPath('data.all', 4)->assertJsonPath('data.paid', 2)->assertJsonPath('data.unpaid', 1)->assertJsonPath('data.partial', 1)
            ->assertJsonPath('data.totals.due', 16);

        $this->getJson('/api/v1/sales?payment_status=partial')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.source', 'app');
        $this->getJson('/api/v1/sales?source=app')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/sales?user_id='.$this->c2->id)->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/sales?search=Ali')->assertJsonPath('meta.total', 2);       // customer name
        $this->getJson('/api/v1/sales?search=5551')->assertJsonPath('meta.total', 2);      // customer phone
        $number = SaleInvoice::orderBy('id')->first()->number;
        $this->getJson('/api/v1/sales?search='.$number)->assertJsonPath('meta.total', 1); // invoice number
        $this->getJson('/api/v1/sales?from='.now()->addDay()->toDateString())->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/sales/sellers')->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/sales?payment_status=bogus')->assertStatus(422);
    }

    public function test_voided_invoice_is_kept_and_leaves_the_paid_tab(): void
    {
        $id = SaleInvoice::where('user_id', $this->c2->id)->value('id');
        Sanctum::actingAs($this->bm);
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 50]); // cash refund needs an open drawer
        $this->deleteJson("/api/v1/sales/{$id}", ['reason' => 'خطأ إدخال'])->assertOk();

        $this->assertDatabaseHas('sale_invoices', ['id' => $id, 'status' => 'voided']); // not deleted
        $this->getJson('/api/v1/sales/counts')->assertJsonPath('data.all', 4)->assertJsonPath('data.paid', 1)->assertJsonPath('data.voided', 1);
    }

    public function test_cashier_sees_only_own_invoices_and_cannot_edit_or_void(): void
    {
        Sanctum::actingAs($this->c2);
        $this->getJson('/api/v1/sales/counts')->assertJsonPath('data.all', 1);
        $this->getJson('/api/v1/sales?user_id='.$this->c1->id)->assertJsonPath('meta.total', 1); // user filter ignored for cashiers
        $this->getJson('/api/v1/sales/sellers')->assertJsonCount(1, 'data');

        $other = SaleInvoice::where('user_id', $this->c1->id)->value('id');
        $this->getJson("/api/v1/sales/{$other}")->assertStatus(403);
        $this->deleteJson("/api/v1/sales/{$other}", ['reason' => 'x'])->assertStatus(403);
        $this->putJson("/api/v1/sales/{$other}", [])->assertStatus(403);
    }
}
