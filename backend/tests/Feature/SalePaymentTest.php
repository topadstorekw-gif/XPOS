<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Sale details + "pay the due" of one invoice (receipt allocated to that invoice only). */
class SalePaymentTest extends TestCase
{
    use RefreshDatabase;

    protected Branch $b1;
    protected Branch $b2;
    protected User $owner;
    protected User $cashier;
    protected User $cashier2;
    protected User $other;
    protected User $accountant;
    protected Customer $customer;
    protected Product $charger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $roles = Role::pluck('id', 'slug');
        $this->b1 = Branch::create(['code' => 'B01', 'name' => 'Main']);
        $this->b2 = Branch::create(['code' => 'B02', 'name' => 'Hawally']);
        $this->owner = User::create(['name' => 'Owner', 'username' => 'owner', 'password' => 'secret123', 'role_id' => $roles['owner'], 'branch_id' => $this->b1->id]);
        $this->cashier = User::create(['name' => 'C1', 'username' => 'c1', 'password' => 'secret123', 'role_id' => $roles['cashier'], 'branch_id' => $this->b1->id]);
        $this->cashier2 = User::create(['name' => 'C2', 'username' => 'c2', 'password' => 'secret123', 'role_id' => $roles['cashier'], 'branch_id' => $this->b1->id]);
        $this->other = User::create(['name' => 'BM2', 'username' => 'bm2', 'password' => 'secret123', 'role_id' => $roles['branch_manager'], 'branch_id' => $this->b2->id]);
        $this->accountant = User::create(['name' => 'Acc', 'username' => 'acc', 'password' => 'secret123', 'role_id' => $roles['accountant'], 'branch_id' => $this->b1->id]);
        $this->customer = Customer::create(['name' => 'Ali', 'phone' => '55551234', 'address' => 'Salmiya, Block 10']);
        $this->charger = Product::create(['name' => 'Charger', 'barcode' => 'C1', 'sale_price' => 5]);

        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/purchases', ['supplier_id' => Supplier::create(['name' => 'S'])->id, 'branch_id' => $this->b1->id, 'paid_amount' => 0,
            'items' => [['product_id' => $this->charger->id, 'quantity' => 20, 'unit_cost' => 2]]])->assertCreated();

        Sanctum::actingAs($this->cashier);
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 0])->assertSuccessful();
    }

    /** Two credit sales for the same customer: 20 total / 5 paid each → 15 due each. */
    protected function creditSale(): array
    {
        Sanctum::actingAs($this->cashier);

        return $this->postJson('/api/v1/sales', ['send_whatsapp' => false, 'customer_id' => $this->customer->id,
            'items' => [['product_id' => $this->charger->id, 'quantity' => 4]], 'payments' => [['method' => 'cash', 'amount' => 5]]])
            ->assertCreated()->json('data.invoice');
    }

    public function test_details_carry_customer_address_and_whatsapp_number(): void
    {
        $sale = $this->creditSale();
        $d = $this->getJson("/api/v1/sales/{$sale['id']}")->assertOk()->json('data');

        $this->assertSame('Salmiya, Block 10', $d['customer']['address']);
        $this->assertSame('96555551234', $d['whatsapp_phone']);
        $this->assertSame('Main', $d['branch']['name']);
        $this->assertSame('C1', $d['user']['name']);
        $this->assertEquals(15, $d['due_amount']);
        $this->assertNotEmpty($d['public_url']);
    }

    public function test_paying_the_due_updates_this_invoice_only_and_is_idempotent(): void
    {
        $older = $this->creditSale();
        $sale = $this->creditSale();
        $headers = ['Idempotency-Key' => 'pay-1'];

        $r = $this->postJson("/api/v1/sales/{$sale['id']}/payments", ['amount' => 10, 'method' => 'cash'], $headers)->assertCreated();
        $this->assertEquals(5, $r->json('data.sale.due_amount'));
        $this->assertEquals(15, $r->json('data.sale.paid_amount'));
        $this->assertSame('partial', $r->json('data.sale.payment_status'));

        // retry with the same key: replayed, nothing runs twice
        $this->postJson("/api/v1/sales/{$sale['id']}/payments", ['amount' => 10, 'method' => 'cash'], $headers)
            ->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
        $this->assertEquals(5, $this->getJson("/api/v1/sales/{$sale['id']}")->json('data.due_amount'));
        // the older invoice is untouched (no FIFO here)
        $this->assertEquals(15, $this->getJson("/api/v1/sales/{$older['id']}")->json('data.due_amount'));
        $this->assertEquals(20, (float) $this->customer->fresh()->balance);

        // more than the remaining due → refused
        $this->postJson("/api/v1/sales/{$sale['id']}/payments", ['amount' => 6, 'method' => 'knet'], ['Idempotency-Key' => 'pay-2'])
            ->assertStatus(422)->assertJsonPath('error_code', 'amount_exceeds_due');

        $done = $this->postJson("/api/v1/sales/{$sale['id']}/payments", ['amount' => 5, 'method' => 'knet'], ['Idempotency-Key' => 'pay-3'])->assertCreated();
        $this->assertEquals(0, $done->json('data.sale.due_amount'));
        $this->assertSame('paid', $done->json('data.sale.payment_status'));
        $this->assertSame([10.0, 5.0], array_map('floatval', array_column($done->json('data.sale.collections'), 'amount')));
        $this->assertSame('knet', $done->json('data.sale.collections.1.method'));

        $this->postJson("/api/v1/sales/{$sale['id']}/payments", ['amount' => 1, 'method' => 'cash'], ['Idempotency-Key' => 'pay-4'])
            ->assertStatus(422)->assertJsonPath('error_code', 'nothing_due');
    }

    public function test_branch_isolation_cashier_ownership_and_permission(): void
    {
        $sale = $this->creditSale();
        $pay = fn () => $this->postJson("/api/v1/sales/{$sale['id']}/payments", ['amount' => 1, 'method' => 'knet']);

        Sanctum::actingAs($this->cashier2);   // another cashier's invoice
        $pay()->assertStatus(403);

        Sanctum::actingAs($this->other);      // manager of another branch
        $this->assertContains($pay()->status(), [403, 404]);

        Sanctum::actingAs($this->accountant); // no receipts.create
        $pay()->assertStatus(403);

        Sanctum::actingAs($this->owner);
        $pay()->assertCreated();
    }
}
