<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Product;
use App\Models\ProductImei;
use App\Models\Role;
use App\Models\SaleInvoice;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** IMEI lifecycle: only IN_STOCK in the same branch can be sold/transferred; every conflict is 409 and moves nothing. */
class ImeiLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;
    protected User $cashier;
    protected Branch $main;
    protected Branch $mall;
    protected Product $phone;

    protected function setUp(): void
    {
        parent::setUp();
        config(['xpos.require_cash_session' => false]);
        $this->seed(PermissionSeeder::class);
        $roles = Role::pluck('id', 'slug');
        $this->main = Branch::create(['code' => 'B01', 'name' => 'Main', 'is_main' => true]);
        $this->mall = Branch::create(['code' => 'B02', 'name' => 'Mall']);
        $this->owner = User::create(['name' => 'O', 'username' => 'o', 'password' => 'secret123', 'role_id' => $roles['owner'], 'branch_id' => $this->main->id]);
        $this->cashier = User::create(['name' => 'C', 'username' => 'c', 'password' => 'secret123', 'role_id' => $roles['cashier'], 'branch_id' => $this->main->id]);
        $this->phone = Product::create(['name' => 'Phone', 'sale_price' => 300, 'tracks_imei' => true]);

        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/purchases', ['supplier_id' => Supplier::create(['name' => 'S'])->id, 'branch_id' => $this->main->id, 'paid_amount' => 0,
            'items' => [['product_id' => $this->phone->id, 'quantity' => 4, 'unit_cost' => 200, 'imeis' => ['IM1', 'IM2', 'IM3', 'IM4']]]])->assertCreated();
    }

    protected function sell(string $imei, ?string $key = null, ?int $branch = null)
    {
        return $this->withHeaders($key ? ['Idempotency-Key' => $key] : [])->postJson('/api/v1/sales', [
            'branch_id' => $branch ?? $this->main->id,
            'items' => [['product_id' => $this->phone->id, 'imeis' => [$imei]]], 'payments' => [['method' => 'knet', 'amount' => 300]],
        ]);
    }

    protected function stock(): float
    {
        return (float) BranchStock::sum('quantity');
    }

    public function test_reserved_devices_cannot_be_sold_or_transferred_and_nothing_moves(): void
    {
        // RESERVED_TRANSFER
        $this->postJson('/api/v1/transfers', ['from_branch_id' => $this->main->id, 'to_branch_id' => $this->mall->id,
            'items' => [['product_id' => $this->phone->id, 'imeis' => ['IM1']]]])->assertCreated();
        $this->assertSame(ProductImei::RESERVED_TRANSFER, ProductImei::where('imei', 'IM1')->value('status'));

        // RESERVED_APP
        $this->postJson('/api/v1/app-orders', ['uuid' => (string) Str::uuid(), 'branch_id' => $this->main->id, 'order_type' => 'pickup',
            'customer_name' => 'S', 'customer_phone' => '55512345', 'items' => [['product_id' => $this->phone->id, 'imeis' => ['IM2']]]])->assertCreated();
        $this->assertSame(ProductImei::RESERVED_APP, ProductImei::where('imei', 'IM2')->value('status'));

        $before = $this->stock();
        foreach (['IM1', 'IM2'] as $imei) {
            $this->sell($imei)->assertStatus(409)->assertJsonPath('error_code', 'imei_unavailable');
            $this->postJson('/api/v1/transfers', ['from_branch_id' => $this->main->id, 'to_branch_id' => $this->mall->id,
                'items' => [['product_id' => $this->phone->id, 'imeis' => [$imei]]]])->assertStatus(409);
        }
        // a device of this branch cannot be sold from another branch
        $this->sell('IM3', null, $this->mall->id)->assertStatus(409)->assertJsonPath('error_code', 'imei_unavailable');
        $this->assertEquals($before, $this->stock());
        $this->assertSame(0, SaleInvoice::count());
    }

    public function test_same_device_twice_and_idempotent_retry(): void
    {
        $key = (string) Str::uuid();
        $first = $this->sell('IM3', $key)->assertCreated()->json('data.invoice.id');
        // retry of the same request (network drop) → same invoice, no second sale
        $this->sell('IM3', $key)->assertCreated()->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('data.invoice.id', $first);
        // another cashier tries the sold device → 409, stock unchanged
        $before = $this->stock();
        $this->sell('IM3', (string) Str::uuid())->assertStatus(409)->assertJsonPath('error_code', 'imei_unavailable');
        $this->assertEquals($before, $this->stock());
        $this->assertSame(1, SaleInvoice::count());
        $this->assertSame(ProductImei::SOLD, ProductImei::where('imei', 'IM3')->value('status'));
    }

    public function test_illegal_transitions_are_409(): void
    {
        $imei = ProductImei::where('imei', 'IM4')->first();
        $imei->update(['status' => ProductImei::SOLD]);

        try {
            $imei->update(['status' => ProductImei::RESERVED_TRANSFER]);
            $this->fail('sold → reserved_transfer must be rejected');
        } catch (\App\Exceptions\BusinessException $e) {
            $this->assertSame('imei_state_conflict', $e->errorCode);
        }
        $this->assertSame(ProductImei::SOLD, $imei->fresh()->status);

        // manual status change of a sold device
        $this->patchJson("/api/v1/imeis/{$imei->id}/status", ['status' => 'in_stock', 'notes' => 'x'])
            ->assertStatus(409)->assertJsonPath('error_code', 'imei_state_conflict');
        // unknown status
        $this->patchJson('/api/v1/imeis/'.ProductImei::where('imei', 'IM1')->value('id').'/status', ['status' => 'in_transit', 'notes' => 'x'])->assertStatus(422);
    }

    public function test_cashier_branch_isolation_and_rbac_are_403(): void
    {
        Sanctum::actingAs($this->cashier);
        $this->getJson('/api/v1/imeis?branch_id='.$this->mall->id)->assertStatus(403);
        $this->patchJson('/api/v1/imeis/'.ProductImei::where('imei', 'IM1')->value('id').'/status', ['status' => 'defective', 'notes' => 'x'])->assertStatus(403);
        $this->sell('IM1', null, $this->mall->id)->assertStatus(403);
        $this->getJson('/api/v1/imeis/statuses')->assertOk();
    }

    public function test_statuses_and_lineage(): void
    {
        $this->getJson('/api/v1/imeis/statuses')->assertOk()->assertJsonCount(8, 'data')
            ->assertJsonPath('data.0.key', 'in_stock');

        $t = $this->postJson('/api/v1/transfers', ['from_branch_id' => $this->main->id, 'to_branch_id' => $this->mall->id,
            'items' => [['product_id' => $this->phone->id, 'imeis' => ['IM1']]]])->json('data.id');
        $this->postJson("/api/v1/transfers/{$t}/receive")->assertOk();
        $this->sell('IM1', null, $this->mall->id)->assertCreated();

        $stages = collect($this->getJson('/api/v1/imeis/IM1/history')->assertOk()->json('data.lineage'))->pluck('stage')->all();
        $this->assertSame(['source', 'transfer', 'transfer', 'sale'], $stages);
    }
}
