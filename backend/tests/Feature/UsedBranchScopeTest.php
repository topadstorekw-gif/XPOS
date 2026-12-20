<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Product;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Branch scope of the used devices section (قسم المستعمل) and of the POS product list:
 * owners / company managers read one branch with ?branch_id= (none = the whole company),
 * the POS used section (condition=used&in_stock=1&branch_id=) lists only the branch's devices still for sale,
 * branch users stay pinned to their own branch.
 */
class UsedBranchScopeTest extends TestCase
{
    use RefreshDatabase;

    protected Branch $b1;
    protected Branch $b2;
    protected Branch $b3;
    protected User $owner;
    protected User $companyManager;
    protected User $cashier;
    protected User $other;
    protected Product $charger;
    /** @var array<string, array> used devices by key: a (b1), b (b2), c (b1, sold), d (b1, serial only) */
    protected array $used = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $roles = Role::pluck('id', 'slug');
        $this->b1 = Branch::create(['code' => 'B01', 'name' => 'Main']);
        $this->b2 = Branch::create(['code' => 'B02', 'name' => 'Hawally']);
        $this->b3 = Branch::create(['code' => 'B03', 'name' => 'Salmiya']);
        $this->owner = User::create(['name' => 'Owner', 'username' => 'owner', 'password' => 'secret123', 'role_id' => $roles['owner'], 'branch_id' => $this->b1->id]);
        $this->companyManager = User::create(['name' => 'CM', 'username' => 'cm', 'password' => 'secret123', 'role_id' => $roles['company_manager'], 'branch_id' => $this->b2->id]);
        $this->cashier = User::create(['name' => 'Cash1', 'username' => 'c1', 'password' => 'secret123', 'role_id' => $roles['cashier'], 'branch_id' => $this->b1->id]);
        $this->other = User::create(['name' => 'BM2', 'username' => 'bm2', 'password' => 'other1234', 'role_id' => $roles['branch_manager'], 'branch_id' => $this->b2->id]);
        $this->charger = Product::create(['name' => 'Charger', 'barcode' => '6281000000017', 'sale_price' => 5]);
        $supplier = Supplier::create(['name' => 'Supplier']);

        // a new product in stock in two branches: 5 in Main, 3 in Hawally
        Sanctum::actingAs($this->owner);
        foreach ([[$this->b1, 5], [$this->b2, 3]] as [$branch, $qty]) {
            $this->postJson('/api/v1/purchases', ['supplier_id' => $supplier->id, 'branch_id' => $branch->id, 'paid_amount' => 0, 'items' => [
                ['product_id' => $this->charger->id, 'quantity' => $qty, 'unit_cost' => 2],
            ]])->assertCreated();
        }

        // used purchases: the owner's are booked to the owner's home branch (Main), bm2's to Hawally
        $this->used['a'] = $this->buy($this->owner, 'a', ['name' => 'iPhone 12 Used', 'cost' => 100, 'imei' => '359100000000011']);
        $this->used['b'] = $this->buy($this->other, 'b', ['name' => 'iPhone 11 Used', 'cost' => 70, 'imei' => '359200000000012']);
        $this->used['c'] = $this->buy($this->owner, 'c', ['name' => 'Galaxy S21 Used', 'cost' => 60, 'imei' => '359300000000013']);
        $this->used['d'] = $this->buy($this->owner, 'd', ['name' => 'iPad Air Used', 'cost' => 40, 'serial' => 'DMPXQ1234ABC']);

        // device c is sold in Main
        Sanctum::actingAs($this->cashier);
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 100])->assertSuccessful();
        $this->postJson('/api/v1/sales', ['send_whatsapp' => false, 'payments' => [['method' => 'cash', 'amount' => 1000]], 'items' => [
            ['product_id' => $this->used['c']['product_id'], 'imeis' => ['359300000000013'], 'warranty_days' => 0],
        ]])->assertCreated();
    }

    protected function buy(User $as, string $key, array $data): array
    {
        Sanctum::actingAs($as);

        return $this->withHeaders(['Idempotency-Key' => 'used-'.$key])->postJson('/api/v1/used-devices', $data + [
            'sale_price' => $data['cost'] + 50, 'seller_name' => 'Seller '.$key, 'payment_method' => 'knet',
        ])->assertCreated()->json('data');
    }

    protected function ids(string $url): array
    {
        return collect($this->getJson($url)->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
    }

    protected function productIds(string ...$keys): array
    {
        return collect($keys)->map(fn ($k) => $this->used[$k]['product_id'])->sort()->values()->all();
    }

    public function test_owner_used_list_and_counts_follow_branch_id(): void
    {
        $this->assertSame('Main', $this->used['a']['branch']); // owner purchase → owner home branch
        $this->assertSame('Hawally', $this->used['b']['branch']);
        $this->assertSame('DMPXQ1234ABC', $this->used['d']['imei']['imei']); // serial-only: stored with imei = serial
        $this->assertSame('DMPXQ1234ABC', $this->used['d']['imei']['serial']);

        Sanctum::actingAs($this->owner);
        // no branch_id: the whole company (API default kept)
        $this->assertCount(4, $this->getJson('/api/v1/used-devices')->assertOk()->json('data'));
        $all = $this->getJson('/api/v1/used-devices/counts')->assertOk()->json('data');
        $this->assertSame([4, 3, 1, 0], [$all['all'], $all['available'], $all['sold'], $all['returned']]);
        $this->assertEquals(100 + 70 + 40, $all['capital']);

        // one branch: list, status chips and capital follow it
        $main = $this->getJson('/api/v1/used-devices?branch_id='.$this->b1->id)->assertOk()->json('data');
        $this->assertCount(3, $main);
        $this->assertSame(['Main'], collect($main)->pluck('branch')->unique()->values()->all());
        $c1 = $this->getJson('/api/v1/used-devices/counts?branch_id='.$this->b1->id)->assertOk()->json('data');
        $this->assertSame([3, 2, 1], [$c1['all'], $c1['available'], $c1['sold']]);
        $this->assertEquals(100 + 40, $c1['capital']);
        $this->assertCount(2, $this->getJson('/api/v1/used-devices?status=available&branch_id='.$this->b1->id)->json('data'));

        $haw = $this->getJson('/api/v1/used-devices?branch_id='.$this->b2->id)->assertOk()->json('data');
        $this->assertSame([$this->used['b']['id']], collect($haw)->pluck('id')->all());
        $this->assertSame('Hawally', $haw[0]['branch']);
        $c2 = $this->getJson('/api/v1/used-devices/counts?branch_id='.$this->b2->id)->assertOk()->json('data');
        $this->assertSame([1, 1, 0], [$c2['all'], $c2['available'], $c2['sold']]);
        $this->assertEquals(70, $c2['capital']);

        $this->assertCount(0, $this->getJson('/api/v1/used-devices?branch_id='.$this->b3->id)->json('data'));
        $this->assertSame(0, $this->getJson('/api/v1/used-devices/counts?branch_id='.$this->b3->id)->json('data.all'));
        // search stays inside the branch
        $this->assertCount(0, $this->getJson('/api/v1/used-devices?search=iPhone 11&branch_id='.$this->b1->id)->json('data'));
        $this->assertCount(1, $this->getJson('/api/v1/used-devices?search=iPhone 11&branch_id='.$this->b2->id)->json('data'));

        // a company manager (home: Hawally) reads any branch the same way
        Sanctum::actingAs($this->companyManager);
        $this->assertCount(3, $this->getJson('/api/v1/used-devices?branch_id='.$this->b1->id)->assertOk()->json('data'));
        $this->assertSame(4, $this->getJson('/api/v1/used-devices/counts')->json('data.all'));
    }

    public function test_pos_used_section_lists_only_the_branch_devices_in_stock(): void
    {
        $pos = '/api/v1/products?active_only=1&pos=1&per_page=200';
        $usedSection = $pos.'&condition=used&in_stock=1';

        Sanctum::actingAs($this->owner);
        // the branch the owner sells from: its used devices still for sale only (not sold c, not Hawally's b, no new products)
        $this->assertSame($this->productIds('a', 'd'), $this->ids($usedSection.'&branch_id='.$this->b1->id));
        $this->assertSame($this->productIds('b'), $this->ids($usedSection.'&branch_id='.$this->b2->id));
        $this->assertSame([], $this->ids($usedSection.'&branch_id='.$this->b3->id));
        $row = collect($this->getJson($usedSection.'&branch_id='.$this->b1->id)->json('data'))->firstWhere('id', $this->used['a']['product_id']);
        $this->assertSame('used', $row['condition']);
        $this->assertEquals(1, $row['quantity']);
        $this->assertEquals(1, $row['available']);

        // chip check (per_page=1): the server says whether the branch has any used device for sale
        $one = $this->getJson('/api/v1/products?active_only=1&pos=1&condition=used&in_stock=1&per_page=1&branch_id='.$this->b1->id)->assertOk();
        $this->assertCount(1, $one->json('data'));
        $this->assertSame(2, $one->json('meta.total'));
        $this->assertCount(0, $this->getJson('/api/v1/products?active_only=1&pos=1&condition=used&in_stock=1&per_page=1&branch_id='.$this->b3->id)->json('data'));

        // search inside the section: name or exact IMEI / serial, still within the branch
        $this->assertSame($this->productIds('a'), $this->ids($usedSection.'&search=iPhone 12&branch_id='.$this->b1->id));
        $this->assertSame($this->productIds('d'), $this->ids($usedSection.'&search=DMPXQ1234ABC&branch_id='.$this->b1->id));
        $this->assertSame([], $this->ids($usedSection.'&search=359200000000012&branch_id='.$this->b1->id));
        $this->assertSame([], $this->ids($usedSection.'&search=Galaxy S21&branch_id='.$this->b1->id)); // sold

        // normal POS grid with branch_id: the branch's stock, other branches' used devices left out
        $grid = collect($this->getJson($pos.'&branch_id='.$this->b1->id)->assertOk()->json('data'));
        $this->assertEquals(5, $grid->firstWhere('id', $this->charger->id)['quantity']);
        $this->assertEquals(5, $grid->firstWhere('id', $this->charger->id)['available']);
        $this->assertNotNull($grid->firstWhere('id', $this->used['a']['product_id']));
        $this->assertNull($grid->firstWhere('id', $this->used['b']['product_id']));
        $this->assertNull($grid->firstWhere('id', $this->used['c']['product_id']));

        // without branch_id (whole company): quantities summed over the branches; sold used devices still left out
        $company = collect($this->getJson($pos)->assertOk()->json('data'));
        $this->assertEquals(8, $company->firstWhere('id', $this->charger->id)['quantity']);
        $this->assertNull($company->firstWhere('id', $this->used['c']['product_id']));
        $this->assertSame($this->productIds('a', 'b', 'd'), $this->ids($usedSection));

        // scan / IMEI picker in the branch the owner sells from
        $this->getJson('/api/v1/products/lookup/359200000000012?branch_id='.$this->b1->id)->assertStatus(409)->assertJsonPath('error_code', 'imei_unavailable');
        $this->getJson('/api/v1/products/lookup/359100000000011?branch_id='.$this->b1->id)->assertOk()->assertJsonPath('data.type', 'imei');
        $this->assertCount(0, $this->getJson('/api/v1/imeis?status=in_stock&product_id='.$this->used['b']['product_id'].'&branch_id='.$this->b1->id)->assertOk()->json('data'));
        $this->assertCount(1, $this->getJson('/api/v1/imeis?status=in_stock&product_id='.$this->used['b']['product_id'])->assertOk()->json('data'));

        // a branch user needs no branch_id: pinned to the own branch
        Sanctum::actingAs($this->cashier);
        $this->assertSame($this->productIds('a', 'd'), $this->ids($usedSection));
        $this->assertSame($this->productIds('a', 'd'), $this->ids($usedSection.'&branch_id='.$this->b1->id));
        Sanctum::actingAs($this->other);
        $this->assertSame($this->productIds('b'), $this->ids($usedSection));
    }

    public function test_branch_users_cannot_read_another_branch(): void
    {
        Sanctum::actingAs($this->cashier);
        $this->assertCount(3, $this->getJson('/api/v1/used-devices')->assertOk()->json('data'));
        $this->assertSame(3, $this->getJson('/api/v1/used-devices/counts')->assertOk()->json('data.all'));
        $this->assertCount(3, $this->getJson('/api/v1/used-devices?branch_id='.$this->b1->id)->assertOk()->json('data'));

        $b2 = '?branch_id='.$this->b2->id;
        $this->getJson('/api/v1/used-devices'.$b2)->assertForbidden()->assertJsonPath('error_code', 'branch_forbidden');
        $this->getJson('/api/v1/used-devices/counts'.$b2)->assertForbidden()->assertJsonPath('error_code', 'branch_forbidden');
        $this->getJson('/api/v1/products'.$b2.'&active_only=1&pos=1&condition=used&in_stock=1')->assertForbidden()->assertJsonPath('error_code', 'branch_forbidden');
        $this->getJson('/api/v1/products/lookup/359200000000012'.$b2)->assertForbidden()->assertJsonPath('error_code', 'branch_forbidden');
        $this->getJson('/api/v1/imeis'.$b2.'&status=in_stock')->assertForbidden();
        $this->getJson('/api/v1/used-devices/'.$this->used['b']['id'])->assertForbidden();

        Sanctum::actingAs($this->other);
        $this->assertSame([$this->used['b']['id']], collect($this->getJson('/api/v1/used-devices')->assertOk()->json('data'))->pluck('id')->all());
        $this->getJson('/api/v1/used-devices?branch_id='.$this->b1->id)->assertForbidden();
        $this->getJson('/api/v1/used-devices/counts?branch_id='.$this->b1->id)->assertForbidden();
        $this->getJson('/api/v1/used-devices/'.$this->used['a']['id'])->assertForbidden();
    }
}
