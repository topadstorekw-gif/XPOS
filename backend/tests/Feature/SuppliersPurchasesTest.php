<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Payment;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuppliersPurchasesTest extends TestCase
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

    protected function supplier(array $over = []): int
    {
        return $this->postJson('/api/v1/suppliers', array_merge(['name' => 'Gulf Mobile', 'phone' => '55500011', 'branch_id' => $this->b->id], $over))
            ->assertCreated()->json('data.id');
    }

    public function test_purchase_with_attachment_weighted_average_imeis_and_balance(): void
    {
        Storage::fake('local');
        $sid = $this->supplier(['opening_balance' => 100]);
        $phone = Product::create(['name' => 'Pixel', 'cost_price' => 200, 'sale_price' => 300, 'tracks_imei' => true]);
        $cable = Product::create(['name' => 'Cable', 'cost_price' => 1, 'sale_price' => 3]);
        BranchStock::create(['branch_id' => $this->b->id, 'product_id' => $cable->id, 'quantity' => 10, 'avg_cost' => 1]);

        $res = $this->post('/api/v1/purchases', [
            'supplier_id' => $sid, 'branch_id' => $this->b->id, 'paid_amount' => 50, 'payment_method' => 'knet', 'due_date' => '2027-01-30',
            'items' => json_encode([
                ['product_id' => $phone->id, 'quantity' => 2, 'unit_cost' => 210, 'imeis' => ['111111111111111', '111111111111112']],
                ['product_id' => $cable->id, 'quantity' => 10, 'unit_cost' => 2],
            ]),
            'attachment' => UploadedFile::fake()->create('inv.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data');

        $this->assertEquals(440, $res['total']);
        $this->assertSame('partial', $res['payment_status']);
        $this->assertTrue($res['has_attachment']);
        // WAC: (10×1 + 10×2) / 20 = 1.5
        $this->assertSame(1.5, (float) $cable->fresh()->cost_price);
        $this->assertSame(210.0, (float) $phone->fresh()->cost_price);
        $this->assertSame(490.0, (float) Supplier::find($sid)->balance); // 100 + 440 − 50
        $this->get("/api/v1/purchases/{$res['id']}/attachment")->assertOk();

        // supplier found by IMEI; statement running balance
        $this->getJson('/api/v1/suppliers?search=111111111111112')->assertJsonPath('meta.total', 1)->assertJsonPath('imei_match.supplier_id', $sid);
        $st = $this->getJson("/api/v1/suppliers/{$sid}/statement")->assertOk()->json('data');
        $this->assertSame([100.0, 540.0, 490.0], array_map(fn ($e) => (float) $e['balance_after'], $st['entries']));
        $this->getJson("/api/v1/suppliers/{$sid}/devices?search=1112")->assertJsonPath('meta.total', 1);
        $this->assertCount(2, $this->getJson("/api/v1/suppliers/{$sid}/products")->json('data'));
        $this->getJson("/api/v1/suppliers/{$sid}")->assertJsonPath('data.stats.total_purchases', 440)->assertJsonPath('data.payable', 490);
    }

    public function test_payment_voucher_allocates_fifo_and_cash_leaves_the_drawer(): void
    {
        $sid = $this->supplier();
        $p = Product::create(['name' => 'Case', 'cost_price' => 1, 'sale_price' => 3]);
        $inv = $this->postJson('/api/v1/purchases', ['supplier_id' => $sid, 'branch_id' => $this->b->id, 'paid_amount' => 0,
            'items' => [['product_id' => $p->id, 'quantity' => 100, 'unit_cost' => 1]]])->json('data');
        $this->assertSame('credit', $inv['payment_status']);

        $this->postJson('/api/v1/cash-sessions/open', ['branch_id' => $this->b->id, 'opening_cash' => 200])->assertSuccessful();
        $this->postJson("/api/v1/suppliers/{$sid}/payments", ['direction' => 'pay', 'amount' => 60, 'method' => 'cash'])->assertCreated();
        $this->assertSame(40.0, (float) PurchaseInvoice::find($inv['id'])->due_amount);
        $this->assertSame(-60.0, (float) Payment::whereNotNull('supplier_payment_id')->value('amount'));

        // overpay → supplier owes us; receive it back
        $this->postJson("/api/v1/suppliers/{$sid}/payments", ['direction' => 'pay', 'amount' => 50, 'method' => 'knet'])->assertCreated();
        $this->assertSame(-10.0, (float) Supplier::find($sid)->balance);
        $this->getJson('/api/v1/suppliers?balance=receivable')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.receivable', 10);
        $this->postJson("/api/v1/suppliers/{$sid}/payments", ['direction' => 'receive', 'amount' => 20, 'method' => 'cash'])->assertStatus(422);
        $this->postJson("/api/v1/suppliers/{$sid}/payments", ['direction' => 'receive', 'amount' => 10, 'method' => 'cash'])->assertCreated();
        $this->getJson('/api/v1/suppliers?balance=balanced')->assertJsonPath('meta.total', 1);
    }

    public function test_inactive_supplier_and_protected_delete(): void
    {
        $sid = $this->supplier();
        $p = Product::create(['name' => 'Case', 'cost_price' => 1, 'sale_price' => 3]);
        $this->patchJson("/api/v1/suppliers/{$sid}/status", ['is_active' => false])->assertOk();
        $this->postJson('/api/v1/purchases', ['supplier_id' => $sid, 'branch_id' => $this->b->id,
            'items' => [['product_id' => $p->id, 'quantity' => 1, 'unit_cost' => 1]]])->assertStatus(422)->assertJsonPath('error_code', 'supplier_inactive');
        $this->getJson('/api/v1/suppliers?status=inactive')->assertJsonPath('meta.total', 1);

        $withOpening = $this->supplier(['name' => 'Old', 'opening_balance' => -5]);
        $this->deleteJson("/api/v1/suppliers/{$withOpening}")->assertStatus(422)->assertJsonPath('error_code', 'supplier_has_movements');
        $this->deleteJson("/api/v1/suppliers/{$sid}")->assertOk();
        $this->assertSoftDeleted('suppliers', ['id' => $sid]);

        Sanctum::actingAs($this->cashier);
        $this->getJson('/api/v1/suppliers')->assertStatus(403);
    }
}
