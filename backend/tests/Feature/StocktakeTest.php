<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Category;
use App\Models\ImeiHistory;
use App\Models\Product;
use App\Models\ProductImei;
use App\Models\Role;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\Stocktake;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * الجرد: snapshot, blind count, scans (barcode / IMEI1 / IMEI2 / serial), sales during the count, approval (differences,
 * lost devices), unexpected devices, scopes, permissions and branch isolation.
 *
 * Main branch stock: charger 47 @2 · cable 13 @1 · part (spare part) 6 @3 · phone 3 devices @100 · tablet 2 devices @200
 */
class StocktakeTest extends TestCase
{
    use RefreshDatabase;

    protected const P1 = '351000000000011';
    protected const P1B = '351000000000029'; // IMEI2 of P1
    protected const P2 = '352000000000010';
    protected const P3 = '353000000000019';
    protected const T1 = '361000000000019';
    protected const T2 = '362000000000018';

    /** What a blind user must never receive, at any depth of an answer. */
    protected const HIDDEN = ['expected_qty', 'system_qty', 'difference', 'moved', 'value', 'totals', 'missing_qty', 'extra_qty', 'missing_cost', 'extra_cost', 'net_cost',
        'uncounted', 'reserved_missing', 'missing_devices', 'expected', 'in_snapshot', 'result', 'unit_cost', 'cost'];

    protected Branch $b1;
    protected Branch $b2;
    protected User $owner;
    protected User $manager;
    protected User $manager2;
    protected User $accountant;
    protected User $cashier;
    protected User $cashier2;
    protected User $technician;
    protected Category $accessories;
    protected Supplier $supplier;
    protected Product $charger;
    protected Product $cable;
    protected Product $part;
    protected Product $phone;
    protected Product $tablet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $roles = Role::pluck('id', 'slug');
        $this->b1 = Branch::create(['code' => 'B01', 'name' => 'Main']);
        $this->b2 = Branch::create(['code' => 'B02', 'name' => 'Hawally']);
        $user = fn (string $u, string $role, Branch $b) => User::create(['name' => $u, 'username' => $u, 'password' => 'secret123', 'role_id' => $roles[$role], 'branch_id' => $b->id]);
        $this->owner = $user('owner', 'owner', $this->b1);
        $this->manager = $user('manager', 'branch_manager', $this->b1);
        $this->manager2 = $user('manager2', 'branch_manager', $this->b2);
        $this->accountant = $user('accountant', 'accountant', $this->b1);
        $this->cashier = $user('cashier', 'cashier', $this->b1);
        $this->cashier2 = $user('cashier2', 'cashier', $this->b2);
        $this->technician = $user('tech', 'technician', $this->b1);

        $this->accessories = Category::create(['name' => 'اكسسوارات', 'name_en' => 'Accessories']);
        $this->supplier = Supplier::create(['name' => 'S']);
        $this->charger = Product::create(['name' => 'Charger', 'barcode' => 'CH-1', 'sku' => 'SKU-CH', 'sale_price' => 5, 'category_id' => $this->accessories->id]);
        $this->cable = Product::create(['name' => 'Cable', 'barcode' => 'CB-1', 'sale_price' => 3, 'category_id' => $this->accessories->id]);
        $this->part = Product::create(['name' => 'Screen part', 'barcode' => 'PT-1', 'sale_price' => 9, 'is_spare_part' => true]);
        $this->phone = Product::create(['name' => 'Phone', 'barcode' => 'PH-1', 'sale_price' => 150, 'tracks_imei' => true]);
        $this->tablet = Product::create(['name' => 'Tablet', 'barcode' => 'TB-1', 'sale_price' => 250, 'tracks_imei' => true]);
        $this->purchase($this->b1, [
            ['product_id' => $this->charger->id, 'quantity' => 47, 'unit_cost' => 2],
            ['product_id' => $this->cable->id, 'quantity' => 13, 'unit_cost' => 1],
            ['product_id' => $this->part->id, 'quantity' => 6, 'unit_cost' => 3],
            ['product_id' => $this->phone->id, 'quantity' => 3, 'unit_cost' => 100, 'imeis' => [self::P1, self::P2, self::P3]],
            ['product_id' => $this->tablet->id, 'quantity' => 2, 'unit_cost' => 200, 'imeis' => [self::T1, self::T2]],
        ]);
        ProductImei::where('imei', self::P1)->update(['imei2' => self::P1B]);
        ProductImei::where('imei', self::P2)->update(['serial' => 'SNPHONE2']);
        Sanctum::actingAs($this->cashier);
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 0])->assertSuccessful();
    }

    // ------------------------------------------------------------------ helpers

    protected function purchase(Branch $b, array $items): void
    {
        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/purchases', ['supplier_id' => $this->supplier->id, 'branch_id' => $b->id, 'paid_amount' => 0, 'items' => $items])->assertCreated();
    }

    protected function sell(array $item): void
    {
        Sanctum::actingAs($this->cashier);
        $this->postJson('/api/v1/sales', ['send_whatsapp' => false, 'items' => [$item], 'payments' => [['method' => 'cash', 'amount' => 1000]]])->assertCreated();
    }

    protected function start(?User $as = null, array $body = []): int
    {
        Sanctum::actingAs($as ?? $this->cashier);

        return $this->postJson('/api/v1/stocktakes', $body + ['scope' => 'all'])->assertCreated()->json('data.id');
    }

    protected function scan(int $id, string $code, ?float $qty = null)
    {
        return $this->postJson("/api/v1/stocktakes/{$id}/scan", ['code' => $code] + ($qty === null ? [] : ['quantity' => $qty]), ['Idempotency-Key' => (string) Str::uuid()]);
    }

    protected function item(int $id, Product $p): object
    {
        return Stocktake::find($id)->items()->where('product_id', $p->id)->firstOrFail();
    }

    protected function total(int $id, Product $p, ?float $counted)
    {
        return $this->putJson("/api/v1/stocktakes/{$id}/items/{$this->item($id, $p)->id}", ['counted_qty' => $counted]);
    }

    protected function submit(int $id): void
    {
        $this->postJson("/api/v1/stocktakes/{$id}/submit")->assertOk()->assertJsonPath('data.status', 'submitted');
    }

    protected function approve(int $id, array $body = [], ?string $key = null)
    {
        Sanctum::actingAs($this->manager);

        return $this->postJson("/api/v1/stocktakes/{$id}/approve", $body, ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }

    protected function qty(Product $p, ?Branch $b = null): float
    {
        return (float) BranchStock::where('branch_id', ($b ?? $this->b1)->id)->where('product_id', $p->id)->value('quantity');
    }

    protected function device(string $imei): ProductImei
    {
        return ProductImei::where('imei', $imei)->firstOrFail();
    }

    protected function assertNoKeys(array $keys, mixed $data, string $where): void
    {
        array_walk_recursive($data, function ($v, $k) use ($keys, $where) {
            $this->assertNotContains($k, $keys, "{$where}: {$k}");
        });
        $walk = function (array $a) use (&$walk, $keys, $where) {
            foreach ($a as $k => $v) {
                if (is_string($k)) {
                    $this->assertNotContains($k, $keys, "{$where}: {$k}");
                }
                if (is_array($v)) {
                    $walk($v);
                }
            }
        };
        $walk($data);
    }

    // ------------------------------------------------------------------ tests

    public function test_permissions_and_start_form(): void
    {
        $this->assertTrue($this->manager->hasPermission('stocktake.approve'));
        foreach ([$this->accountant, $this->cashier] as $u) {
            $this->assertTrue($u->hasPermission('stocktake.view') && $u->hasPermission('stocktake.count'));
            $this->assertFalse($u->hasPermission('stocktake.approve'));
        }
        Sanctum::actingAs($this->technician);
        $this->getJson('/api/v1/stocktakes')->assertStatus(403);
        $this->postJson('/api/v1/stocktakes', ['scope' => 'all'])->assertStatus(403);

        Sanctum::actingAs($this->cashier);
        $this->assertSame([['id' => $this->accessories->id, 'name' => 'اكسسوارات']], $this->getJson('/api/v1/stocktakes/categories')->assertOk()->json('data'));
        $this->postJson('/api/v1/stocktakes', ['scope' => 'category'])->assertStatus(422)->assertJsonValidationErrors('category_id');
        $this->postJson('/api/v1/stocktakes', ['scope' => 'everything'])->assertStatus(422);
    }

    public function test_start_takes_a_snapshot_and_only_one_is_open_per_branch(): void
    {
        ProductImei::where('imei', self::P3)->update(['status' => ProductImei::DEFECTIVE]);
        ProductImei::where('imei', self::P2)->update(['status' => ProductImei::RESERVED_APP]);
        $data = $this->postJson('/api/v1/stocktakes', ['scope' => 'all', 'notes' => 'Monthly'], ['Idempotency-Key' => 'start-1'])->assertCreated()->json('data');
        $this->assertStringStartsWith('CNT-B01-', $data['number']);
        $this->assertSame(['counting', 'all', null, true, 'Main', 'cashier', 'Monthly'], [$data['status'], $data['scope'], $data['category'], $data['blind'], $data['branch']['name'], $data['user']['name'], $data['notes']]);
        $this->assertSame(['items' => 5, 'counted_items' => 0, 'devices_scanned' => 0, 'unexpected' => 0], $data['progress']);
        // same key: the same stocktake, nothing new
        $this->postJson('/api/v1/stocktakes', ['scope' => 'all', 'notes' => 'Monthly'], ['Idempotency-Key' => 'start-1'])->assertCreated()->assertJsonPath('data.id', $data['id']);

        $s = Stocktake::find($data['id']);
        $this->assertEquals([47.0, 2.0, null], [$this->item($s->id, $this->charger)->expected_qty, $this->item($s->id, $this->charger)->unit_cost, $this->item($s->id, $this->charger)->counted_qty]);
        $this->assertEquals([2.0, 100.0], [$this->item($s->id, $this->phone)->expected_qty, $this->item($s->id, $this->phone)->unit_cost]); // in stock + reserved for an app order, not the defective one
        $this->assertEqualsCanonicalizing([self::P1, self::P2, self::T1, self::T2], $s->devices()->pluck('code')->all());

        $this->postJson('/api/v1/stocktakes', ['scope' => 'used'])->assertStatus(409)->assertJsonPath('error_code', 'stocktake_open')->assertJsonPath('context.id', $s->id);
        $this->submit($s->id); // submitted = still open
        $this->postJson('/api/v1/stocktakes', ['scope' => 'all'])->assertStatus(409);
        $this->start($this->cashier2); // another branch has its own
        Sanctum::actingAs($this->manager);
        $this->postJson("/api/v1/stocktakes/{$s->id}/cancel", ['reason' => 'x'])->assertOk();
        $this->start();
        $this->assertSame(3, Stocktake::count());
        $this->assertSame(1, ActivityLog::where('action', 'stocktake.cancelled')->count());
    }

    /** A clerk (and an accountant, who may see costs) never receives anything the system expects. */
    public function test_blind_answers_hold_nothing_of_the_system(): void
    {
        $id = $this->start();
        $this->assertNoKeys(self::HIDDEN, $this->scan($id, 'CH-1', 40)->assertOk()->json(), 'scan product');
        $this->assertNoKeys(self::HIDDEN, $this->scan($id, self::P1)->assertOk()->json(), 'scan device');
        $this->assertNoKeys(self::HIDDEN, $this->scan($id, self::P1)->assertOk()->json(), 'already');
        $this->assertNoKeys(self::HIDDEN, $this->scan($id, 'NOBODY-1')->assertOk()->json(), 'unexpected');
        $this->sell(['product_id' => $this->charger->id, 'quantity' => 1]);
        $this->assertNoKeys(self::HIDDEN, $this->scan($id, 'CH-1')->assertOk()->json(), 'scan after a sale (moved)');
        $this->assertNoKeys(self::HIDDEN, $this->total($id, $this->cable, 9)->assertOk()->json(), 'manual total');

        foreach ([$this->cashier, $this->accountant] as $u) {
            Sanctum::actingAs($u);
            $costs = $u->hasPermission('products.view_cost') ? ['unit_cost', 'cost'] : [];
            $hidden = array_values(array_diff(self::HIDDEN, $costs));
            foreach (['', "/{$id}", "/{$id}/items", "/{$id}/items?filter=counted", "/{$id}/items?filter=uncounted", "/{$id}/items?search=Phone",
                "/{$id}/devices", "/{$id}/devices?filter=unexpected"] as $url) {
                $json = $this->getJson('/api/v1/stocktakes'.$url)->assertOk()->json();
                $this->assertNotEmpty($json['data']);
                $this->assertNoKeys($hidden, $json, $u->username.' '.$url);
                $this->assertStringNotContainsString(self::P2, json_encode($json)); // a device not scanned
            }
            $this->getJson("/api/v1/stocktakes/{$id}/items?filter=diff")->assertStatus(403)->assertJsonMissingPath('data');
            $this->getJson("/api/v1/stocktakes/{$id}/devices?filter=missing")->assertStatus(403)->assertJsonMissingPath('data');
            $html = $this->get("/api/v1/stocktakes/{$id}/print")->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')->getContent();
            $this->assertStringContainsString('ورقة عدّ المخزون', $html);
            $this->assertStringContainsString('Charger', $html);
            $this->assertStringContainsString('<b>41</b>', $html); // the clerk's own count
            foreach (['>47<', '>46<', '>13<', '-4', '-5', self::P2, self::T1, 'الفروقات', 'النقص', 'في النظام وقت', 'في النظام عند'] as $leak) {
                $this->assertStringNotContainsString($leak, $html, $u->username);
            }
        }
        $this->assertNoKeys(self::HIDDEN, $this->actingSubmit($id), 'submit');
    }

    protected function actingSubmit(int $id): array
    {
        Sanctum::actingAs($this->cashier);

        return $this->postJson("/api/v1/stocktakes/{$id}/submit")->assertOk()->json();
    }

    public function test_costs_need_view_cost_even_for_an_approver(): void
    {
        $this->manager->role->permissions()->detach(\App\Models\Permission::where('key', 'products.view_cost')->value('id'));
        $id = $this->start();
        $this->scan($id, 'CH-1', 40)->assertOk();
        $this->scan($id, self::P1)->assertOk();
        Sanctum::actingAs($this->manager->fresh());
        $costs = ['missing_cost', 'extra_cost', 'net_cost', 'unit_cost', 'value', 'cost'];
        $this->assertNoKeys($costs, $show = $this->getJson("/api/v1/stocktakes/{$id}")->json(), 'show');
        $this->assertEquals([9, 0, false], [$show['data']['totals']['missing_qty'], $show['data']['totals']['extra_qty'], $show['data']['blind']]);
        $this->assertNoKeys($costs, $this->getJson("/api/v1/stocktakes/{$id}/items?filter=diff")->assertJsonCount(2, 'data')->json(), 'diff');
        $this->assertNoKeys($costs, $this->getJson("/api/v1/stocktakes/{$id}/devices?filter=missing")->assertJsonCount(2, 'data')->json(), 'missing');
        $this->get("/api/v1/stocktakes/{$id}/print")->assertOk()->assertDontSee('التكلفة');
    }

    public function test_scan_products_devices_and_undo(): void
    {
        $id = $this->start();
        // barcode, SKU, quantity; the same request twice counts once
        $this->scan($id, 'CH-1')->assertOk()->assertJsonPath('data.kind', 'product')->assertJsonPath('data.item.counted_qty', 1)->assertJsonPath('data.item.product.barcode', 'CH-1');
        $this->scan($id, ' SKU-CH ', 4)->assertJsonPath('data.item.counted_qty', 5)->assertJsonPath('data.item.counted_by.name', 'cashier');
        foreach ([1, 2] as $_) {
            $this->postJson("/api/v1/stocktakes/{$id}/scan", ['code' => 'CH-1'], ['Idempotency-Key' => 'same'])->assertOk()->assertJsonPath('data.item.counted_qty', 6);
        }
        $this->scan($id, 'PH-1')->assertStatus(422)->assertJsonPath('error_code', 'stocktake_scan_device');
        $this->scan($id, 'CH-1', 0)->assertStatus(422);
        $this->scan($id, '   ')->assertStatus(422);

        // IMEI1, then its IMEI2: one device; serial of another
        $d = $this->scan($id, '35100000000 0011')->assertOk()->assertJsonPath('data.kind', 'device')->assertJsonPath('data.device.state', 'found')
            ->assertJsonPath('data.device.imei2', self::P1B)->assertJsonPath('data.item.scanned_devices', 1)->assertJsonPath('data.item.counted_qty', 1)->json('data');
        $this->assertSame(['items' => 5, 'counted_items' => 2, 'devices_scanned' => 1, 'unexpected' => 0], $d['progress']);
        $this->scan($id, self::P1B)->assertJsonPath('data.kind', 'already')->assertJsonPath('data.progress.devices_scanned', 1)->assertJsonPath('data.device.id', $d['device']['id']);
        $this->scan($id, 'snphone2')->assertJsonPath('data.kind', 'device')->assertJsonPath('data.device.serial', 'SNPHONE2')->assertJsonPath('data.item.scanned_devices', 2);

        // marks
        $this->total($id, $this->phone, 2)->assertStatus(422);
        $this->total($id, $this->phone, 0)->assertStatus(409)->assertJsonPath('error_code', 'stocktake_has_scans');
        $this->total($id, $this->tablet, 0)->assertOk()->assertJsonPath('data.item.counted_qty', 0)->assertJsonPath('data.progress.counted_items', 3);
        $this->scan($id, self::T1)->assertJsonPath('data.item.counted_qty', 1); // found after all
        $this->total($id, $this->cable, null)->assertOk()->assertJsonPath('data.item.counted_qty', null);

        // undo: an expected device goes back to "not scanned", an unexpected row disappears
        $this->deleteJson("/api/v1/stocktakes/{$id}/devices/{$d['device']['id']}")->assertOk()->assertJsonPath('data.item.scanned_devices', 1)->assertJsonPath('data.progress.devices_scanned', 2);
        $this->deleteJson("/api/v1/stocktakes/{$id}/devices/{$d['device']['id']}")->assertStatus(409);
        $x = $this->scan($id, 'XX-404')->assertJsonPath('data.kind', 'unexpected')->assertJsonPath('data.device.reason', 'unknown')->json('data.device.id');
        $this->scan($id, 'xx-404')->assertJsonPath('data.kind', 'already')->assertJsonPath('data.progress.unexpected', 1);
        $this->deleteJson("/api/v1/stocktakes/{$id}/devices/{$x}")->assertOk()->assertJsonPath('data.progress.unexpected', 0);
        $this->assertDatabaseMissing('stocktake_devices', ['id' => $x]);
        $this->assertSame([self::T1, self::P2], array_column($this->getJson("/api/v1/stocktakes/{$id}/devices")->json('data'), 'code'));
        $this->assertCount(1, $this->getJson("/api/v1/stocktakes/{$id}/devices?search=NPHONE")->json('data'));
        $this->assertSame(['Cable', 'Screen part'], array_column(array_column($this->getJson("/api/v1/stocktakes/{$id}/items?filter=uncounted")->json('data'), 'product'), 'name'));

        // a row of another stocktake
        $other = $this->start($this->cashier2);
        $this->scan($other, 'CH-1', 1)->assertOk();
        Sanctum::actingAs($this->cashier);
        $this->putJson("/api/v1/stocktakes/{$id}/items/{$this->item($other, $this->charger)->id}", ['counted_qty' => 1])->assertNotFound();
    }

    public function test_quantities_apply_the_difference_so_sales_made_meanwhile_stay_right(): void
    {
        $id = $this->start();
        $this->total($id, $this->charger, 40)->assertOk();              // system 47 → −7
        $this->sell(['product_id' => $this->charger->id, 'quantity' => 5]); // after the count: 42
        $this->sell(['product_id' => $this->cable->id, 'quantity' => 3]);   // before the count: 10
        $this->scan($id, 'CB-1', 12)->assertOk();                     // system 10 → +2
        $this->total($id, $this->part, 6)->assertOk();                  // equal
        $this->submit($id);
        $this->scan($id, 'CB-1')->assertStatus(409)->assertJsonPath('error_code', 'stocktake_not_counting');
        $this->total($id, $this->cable, 1)->assertStatus(409);
        $this->sell(['product_id' => $this->charger->id, 'quantity' => 1]); // between submit and approve: 41

        Sanctum::actingAs($this->manager);
        $diff = collect($this->getJson("/api/v1/stocktakes/{$id}/items?filter=diff")->assertOk()->json('data'))->keyBy('product.name');
        $this->assertSame(['Cable', 'Charger'], $diff->keys()->sort()->values()->all());
        $this->assertEquals([47, 47, 40, -7, -14, false], [$diff['Charger']['expected_qty'], $diff['Charger']['system_qty'], $diff['Charger']['counted_qty'], $diff['Charger']['difference'], $diff['Charger']['value'], $diff['Charger']['moved']]);
        $this->assertEquals([13, 10, 2], [$diff['Cable']['expected_qty'], $diff['Cable']['system_qty'], $diff['Cable']['difference']]);
        $live = $this->getJson("/api/v1/stocktakes/{$id}")->json('data.totals');
        $this->assertEquals(['missing_qty' => 7, 'extra_qty' => 2, 'uncounted' => 2, 'reserved_missing' => 0, 'moved' => 0, 'missing_cost' => 14, 'extra_cost' => 2, 'net_cost' => -12], $live);

        $done = $this->approve($id, ['notes' => 'ok'])->assertOk()->json('data');
        $this->assertSame(['approved', 'manager', 'cashier'], [$done['status'], $done['approved_by']['name'], $done['submitted_by']['name']]);
        $this->assertEquals($live, $done['totals']);
        $this->assertSame(34.0, $this->qty($this->charger)); // 41 − 7, not 40
        $this->assertSame(12.0, $this->qty($this->cable));
        $this->assertSame(6.0, $this->qty($this->part));
        $this->assertSame(3.0, $this->qty($this->phone));      // not counted: untouched
        $this->assertSame(3, ProductImei::where('product_id', $this->phone->id)->where('status', 'in_stock')->count());
        $this->assertSame(2.0, (float) BranchStock::where('branch_id', $this->b1->id)->where('product_id', $this->charger->id)->value('avg_cost'));

        $moves = StockMovement::where('type', 'stocktake')->orderBy('product_id')->get();
        $this->assertEquals([[-7.0, 34.0], [2.0, 12.0]], $moves->map(fn ($m) => [$m->quantity, $m->balance_after])->all());
        $this->assertSame($done['number'], $moves[0]->reference->number);
        $this->assertEquals([[41.0, 34.0, -7.0], [10.0, 12.0, 2.0]], StockAdjustment::orderBy('product_id')->get()->map(fn ($a) => [$a->old_quantity, $a->new_quantity, $a->difference])->all());
        // stored totals: later sales do not change them
        $this->sell(['product_id' => $this->charger->id, 'quantity' => 1]);
        Sanctum::actingAs($this->manager);
        $this->assertEquals($live, $this->getJson('/api/v1/stocktakes?status=approved')->json('data.0.totals'));
        $this->assertSame(['stocktake.created', 'stocktake.submitted', 'stocktake.approved'], ActivityLog::where('action', 'like', 'stocktake.%')->orderBy('id')->pluck('action')->all());
        $html = $this->get("/api/v1/stocktakes/{$id}/print")->assertOk()->getContent();
        foreach (['تقرير الجرد', '-7', '+2', '-12.000', 'Phone'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    public function test_double_approve_applies_once(): void
    {
        $id = $this->start();
        $this->total($id, $this->charger, 46)->assertOk();
        $this->approve($id)->assertStatus(409)->assertJsonPath('error_code', 'stocktake_not_submitted');
        Sanctum::actingAs($this->cashier);
        $this->submit($id);
        $this->postJson("/api/v1/stocktakes/{$id}/submit")->assertStatus(409);
        $this->postJson("/api/v1/stocktakes/{$id}/approve")->assertStatus(403);
        $this->approve($id, [], 'k1')->assertOk();
        $this->approve($id, [], 'k1')->assertOk()->assertHeader('Idempotent-Replayed', 'true');
        $this->approve($id, [], 'k2')->assertStatus(409)->assertJsonPath('error_code', 'stocktake_processed');
        $this->approve($id)->assertStatus(409);
        $this->assertSame(46.0, $this->qty($this->charger));
        $this->assertSame(1, StockMovement::where('type', 'stocktake')->count());
        foreach (['reopen' => [], 'cancel' => ['reason' => 'x'], 'scan' => ['code' => 'CH-1']] as $action => $body) {
            $this->postJson("/api/v1/stocktakes/{$id}/{$action}", $body)->assertStatus(409)->assertJsonPath('error_code', 'stocktake_processed');
        }
    }

    public function test_missing_device_is_lost_unsellable_and_comes_back_when_found(): void
    {
        $id = $this->start();
        $this->scan($id, self::P1)->assertOk();
        $this->sell(['product_id' => $this->phone->id, 'imeis' => [self::P2]]); // sold during the count: not missing
        $this->submit($id);

        Sanctum::actingAs($this->manager);
        $missing = $this->getJson("/api/v1/stocktakes/{$id}/devices?filter=missing")->assertOk()->json('data');
        $this->assertSame([[self::P3, 'missing', null, 100]], array_map(fn ($d) => [$d['code'], $d['state'], $d['reason'], $d['cost']], $missing));
        $row = $this->getJson("/api/v1/stocktakes/{$id}/items?filter=diff")->assertJsonCount(1, 'data')->json('data.0');
        $this->assertEquals([3, 2, 1, -1, -100], [$row['expected_qty'], $row['system_qty'], $row['counted_qty'], $row['difference'], $row['value']]);
        $capital = $this->capital();

        $totals = $this->approve($id)->assertOk()->json('data.totals');
        $this->assertEquals([1, 100, -100, 4], [$totals['missing_qty'], $totals['missing_cost'], $totals['net_cost'], $totals['uncounted']]);
        $lost = $this->device(self::P3);
        $this->assertSame([ProductImei::LOST, ProductImei::SOLD, ProductImei::IN_STOCK, ProductImei::IN_STOCK], [$lost->status, $this->device(self::P2)->status, $this->device(self::P1)->status, $this->device(self::T1)->status]);
        $this->assertSame(1.0, $this->qty($this->phone));
        $this->assertSame(1, ImeiHistory::where('product_imei_id', $lost->id)->where('event', 'stocktake_lost')->count());
        $this->assertDatabaseHas('stock_movements', ['type' => 'stocktake', 'product_id' => $this->phone->id, 'quantity' => -1, 'balance_after' => 1]);
        $this->assertSame(0, StockAdjustment::count()); // devices have their own history
        $this->assertEquals($capital - 100, $this->capital()); // a lost device is not capital
        // fixed on approval
        $this->assertSame([self::P3], array_column($this->getJson("/api/v1/stocktakes/{$id}/devices?filter=missing")->json('data'), 'code'));
        $this->assertEquals(-1, $this->getJson("/api/v1/stocktakes/{$id}/items?filter=diff")->json('data.0.difference'));

        // not sellable, not transferable
        Sanctum::actingAs($this->cashier);
        $this->postJson('/api/v1/sales', ['send_whatsapp' => false, 'items' => [['product_id' => $this->phone->id, 'imeis' => [self::P3]]], 'payments' => [['method' => 'cash', 'amount' => 1000]]])
            ->assertStatus(409)->assertJsonPath('error_code', 'imei_unavailable');
        $this->getJson('/api/v1/products/lookup/'.self::P3)->assertStatus(409);

        // found again
        Sanctum::actingAs($this->manager);
        $this->patchJson("/api/v1/imeis/{$lost->id}/status", ['status' => 'defective', 'notes' => 'x'])->assertStatus(409)->assertJsonPath('error_code', 'imei_state_conflict');
        $this->patchJson("/api/v1/imeis/{$lost->id}/status", ['status' => 'in_stock', 'notes' => 'Found in the drawer'])->assertOk()->assertJsonPath('data.status', 'in_stock');
        $this->assertSame(2.0, $this->qty($this->phone));
        $trace = $this->getJson('/api/v1/imeis/'.self::P3.'/history')->assertOk()->json('data');
        $this->assertSame(['source', 'adjustment', 'adjustment'], array_column($trace['lineage'], 'stage'));
        $this->assertStringStartsWith('CNT-B01-', $trace['lineage'][1]['reference']);
        $this->assertSame('مفقود في الجرد', $trace['statuses']['lost']);
        $this->sell(['product_id' => $this->phone->id, 'imeis' => [self::P3]]);
    }

    protected function capital(): float
    {
        Sanctum::actingAs($this->owner);
        $v = (float) $this->getJson('/api/v1/reports/capital?branch_id='.$this->b1->id)->assertOk()->json('data.totals.value_at_cost');
        $this->assertEquals($v, $this->getJson('/api/v1/reports/capital/breakdown?branch_id='.$this->b1->id)->json('data.total'));
        Sanctum::actingAs($this->manager);

        return $v;
    }

    public function test_device_lost_before_is_reported_when_scanned_again(): void
    {
        $id = $this->start();
        $this->scan($id, self::P1);
        $this->scan($id, self::P2);
        $this->submit($id);
        $this->approve($id)->assertOk();
        $this->assertSame('lost', $this->device(self::P3)->status);
        $next = $this->start();
        $this->scan($next, self::P3)->assertOk()->assertJsonPath('data.kind', 'unexpected')->assertJsonPath('data.device.reason', 'status')->assertJsonPath('data.device.reason_label', 'مفقود في الجرد');
        // the manager brings it back, the clerk scans it again: now it is stock
        Sanctum::actingAs($this->manager);
        $this->patchJson("/api/v1/imeis/{$this->device(self::P3)->id}/status", ['status' => 'in_stock', 'notes' => 'found'])->assertOk();
        Sanctum::actingAs($this->cashier);
        $this->scan($next, self::P3)->assertJsonPath('data.kind', 'device')->assertJsonPath('data.progress.unexpected', 0);
    }

    public function test_unexpected_devices_are_listed_never_corrected(): void
    {
        $this->purchase($this->b2, [['product_id' => $this->phone->id, 'quantity' => 1, 'unit_cost' => 100, 'imeis' => ['371000000000018']]]);
        $id = $this->start();
        $this->sell(['product_id' => $this->phone->id, 'imeis' => [self::P2]]);
        Sanctum::actingAs($this->manager);
        $this->patchJson("/api/v1/imeis/{$this->device(self::P3)->id}/status", ['status' => 'defective', 'notes' => 'broken'])->assertOk();

        Sanctum::actingAs($this->cashier);
        $expect = [self::P2 => ['sold', 'مباع'], '371000000000018' => ['other_branch', 'مسجل في فرع آخر: Hawally'], self::P3 => ['status', 'تالف'], '999' => ['unknown', 'غير مسجل في النظام']];
        foreach ($expect as $code => [$reason, $label]) {
            $this->scan($id, (string) $code)->assertOk()->assertJsonPath('data.kind', 'unexpected')->assertJsonPath('data.device.state', 'unexpected')
                ->assertJsonPath('data.device.reason', $reason)->assertJsonPath('data.device.reason_label', $label);
        }
        $this->scan($id, self::P1)->assertJsonPath('data.kind', 'device');
        $this->assertCount(4, $list = $this->getJson("/api/v1/stocktakes/{$id}/devices?filter=unexpected")->assertOk()->json('data'));
        // undoing the scan of a snapshot device: back to its place, still not missing (it was sold)
        $sold = collect($list)->firstWhere('code', self::P2)['id'];
        $this->deleteJson("/api/v1/stocktakes/{$id}/devices/{$sold}")->assertOk();
        $this->assertDatabaseHas('stocktake_devices', ['id' => $sold, 'state' => 'expected', 'reason' => null]);
        $this->scan($id, self::P2)->assertJsonPath('data.kind', 'unexpected');

        $this->submit($id);
        $this->approve($id)->assertOk()->assertJsonPath('data.totals.missing_qty', 0)->assertJsonPath('data.totals.extra_qty', 0)->assertJsonPath('data.progress.unexpected', 4);
        $this->assertSame(['sold', 'defective', 'in_stock'], [$this->device(self::P2)->status, $this->device(self::P3)->status, $this->device('371000000000018')->status]);
        $this->assertSame(0, StockMovement::where('type', 'stocktake')->count());
        $this->assertDatabaseMissing('product_imeis', ['imei' => '999']);
    }

    public function test_device_received_after_the_start_is_found(): void
    {
        $id = $this->start();
        $this->scan($id, 'IMEI-NEW-2')->assertJsonPath('data.kind', 'unexpected'); // not registered yet
        $this->scan($id, 'IMEI-NEW-1')->assertJsonPath('data.kind', 'unexpected');
        $new = Product::create(['name' => 'New phone', 'sale_price' => 90, 'tracks_imei' => true]);
        $this->purchase($this->b1, [['product_id' => $new->id, 'quantity' => 1, 'unit_cost' => 50, 'imeis' => ['IMEI-NEW-1']]]);
        ProductImei::where('imei', 'IMEI-NEW-1')->update(['imei2' => 'IMEI-NEW-2']);
        Sanctum::actingAs($this->cashier);
        $this->scan($id, 'IMEI-NEW-1')->assertOk()->assertJsonPath('data.kind', 'device')->assertJsonPath('data.item.scanned_devices', 1)
            ->assertJsonPath('data.progress.unexpected', 0)->assertJsonPath('data.progress.items', 6);
        $this->submit($id);
        $this->approve($id)->assertOk()->assertJsonPath('data.totals.missing_qty', 0);
        $this->assertSame(1.0, $this->qty($new));
    }

    public function test_uncounted_is_untouched_unless_the_approver_treats_it_as_zero(): void
    {
        $id = $this->start();
        $this->total($id, $this->charger, 47)->assertOk();
        $this->scan($id, self::P1)->assertOk();
        $this->scan($id, self::P2)->assertOk();
        $this->scan($id, self::P3)->assertOk();
        $this->total($id, $this->tablet, 0)->assertOk(); // "none found": its devices are missing without the checkbox
        $this->submit($id);
        Sanctum::actingAs($this->manager);
        $this->assertEquals(['missing_qty' => 2, 'missing_cost' => 400, 'uncounted' => 2], array_intersect_key($this->getJson("/api/v1/stocktakes/{$id}")->json('data.totals'), array_flip(['missing_qty', 'missing_cost', 'uncounted'])));
        $this->sell(['product_id' => $this->cable->id, 'quantity' => 3]);
        $done = $this->approve($id, ['uncounted_as_zero' => true])->assertOk()->json('data');
        $this->assertTrue($done['uncounted_as_zero']);
        $this->assertEquals([2 + 10 + 6, 0, 0, 400 + 10 + 18], [$done['totals']['missing_qty'], $done['totals']['extra_qty'], $done['totals']['uncounted'], $done['totals']['missing_cost']]);
        $this->assertSame([47.0, 0.0, 0.0, 3.0, 0.0], array_map(fn ($p) => $this->qty($p), [$this->charger, $this->cable, $this->part, $this->phone, $this->tablet]));
        $this->assertSame(2, ProductImei::where('status', 'lost')->count());
        $this->assertSame(2, ActivityLog::where('action', 'stocktake.approved')->first()->properties['uncounted_as_zero']);
    }

    public function test_uncounted_devices_as_zero_and_an_app_order_device_stays_reserved(): void
    {
        Sanctum::actingAs($this->cashier);
        $this->postJson('/api/v1/app-orders', ['uuid' => (string) Str::uuid(), 'branch_id' => $this->b1->id, 'order_type' => 'pickup', 'items' => [['product_id' => $this->phone->id, 'imeis' => [self::P2]]]])->assertCreated();
        $id = $this->start();
        $this->scan($id, self::P1)->assertOk();
        $this->submit($id);
        Sanctum::actingAs($this->manager);
        $missing = collect($this->getJson("/api/v1/stocktakes/{$id}/devices?filter=missing")->json('data'))->keyBy('code');
        $this->assertSame([self::P2, self::P3], $missing->keys()->map(fn ($k) => (string) $k)->sort()->values()->all());
        $this->assertSame(['reserved', 'محجوز لطلب تطبيق'], [$missing[self::P2]['reason'], $missing[self::P2]['reason_label']]);
        $this->getJson("/api/v1/stocktakes/{$id}")->assertJsonPath('data.totals.missing_qty', 1)->assertJsonPath('data.totals.reserved_missing', 1);

        $this->approve($id, ['uncounted_as_zero' => true])->assertOk()->assertJsonPath('data.totals.reserved_missing', 1);
        $this->assertSame([ProductImei::RESERVED_APP, ProductImei::LOST, ProductImei::LOST, ProductImei::LOST],
            [$this->device(self::P2)->status, $this->device(self::P3)->status, $this->device(self::T1)->status, $this->device(self::T2)->status]);
        $this->assertSame([2.0, 0.0, 0.0], [$this->qty($this->phone), $this->qty($this->tablet), $this->qty($this->charger)]); // phone: P1 + the reserved one
        $this->assertSame('reserved', collect($this->getJson("/api/v1/stocktakes/{$id}/devices?filter=missing")->json('data'))->firstWhere('code', self::P2)['reason']);
    }

    public function test_moved_flag_warns_when_stock_moves_while_counting(): void
    {
        $id = $this->start();
        $this->scan($id, 'CH-1', 20);
        $this->scan($id, 'CB-1', 13);
        $this->sell(['product_id' => $this->charger->id, 'quantity' => 2]);
        $this->scan($id, 'CH-1', 27); // baseline stays 47
        $moved = function () use ($id) {
            Sanctum::actingAs($this->manager);
            $r = collect($this->getJson("/api/v1/stocktakes/{$id}/items?filter=counted")->json('data'))->mapWithKeys(fn ($i) => [$i['product']['name'] => [$i['system_qty'], $i['counted_qty'], $i['moved']]])->sortKeys()->all();
            $total = $this->getJson("/api/v1/stocktakes/{$id}")->json('data.totals.moved');
            Sanctum::actingAs($this->cashier);

            return [$r, $total];
        };
        $this->assertEquals([['Cable' => [13, 13, false], 'Charger' => [47, 47, true]], 1], $moved());
        // a recount starts from the quantity of now
        $this->total($id, $this->charger, 45)->assertOk();
        $this->assertEquals([['Cable' => [13, 13, false], 'Charger' => [45, 45, false]], 0], $moved());
    }

    /** What the approver sees of one product: [system, counted, difference, moved]. */
    protected function seen(int $id, Product $p, string $filter = 'counted'): array
    {
        Sanctum::actingAs($this->manager);
        $i = collect($this->getJson("/api/v1/stocktakes/{$id}/items?filter={$filter}")->assertOk()->json('data'))->firstWhere('product.id', $p->id);
        Sanctum::actingAs($this->cashier);

        return $i ? [$i['system_qty'], $i['counted_qty'], $i['difference'], $i['moved']] : [];
    }

    /** «−» and undo lower a running count: a sale made meanwhile must not turn into a surplus. */
    public function test_a_correction_of_a_running_count_keeps_its_baseline(): void
    {
        $id = $this->start();
        for ($n = 1; $n <= 13; $n++) {
            $this->scan($id, 'CB-1')->assertOk();
        }
        $this->sell(['product_id' => $this->cable->id, 'quantity' => 1]); // 12 left
        $this->scan($id, 'CB-1')->assertJsonPath('data.item.counted_qty', 14); // one scan too many
        $url = "/api/v1/stocktakes/{$id}/items/{$this->item($id, $this->cable)->id}";
        $this->assertNoKeys(self::HIDDEN, $this->putJson($url, ['counted_qty' => 13, 'relative' => true])->assertOk()->json(), 'relative');
        $this->assertEquals([13, 13, 0, true], $this->seen($id, $this->cable));
        $this->assertEquals([13, 13, 0, true], $this->seen($id, $this->cable, 'diff')); // no difference, still listed: it has to be counted again
        $this->assertSame([], $this->seen($id, $this->charger, 'diff'));

        // the sale comes first, then the correction itself (no scan in between)
        $this->scan($id, 'CH-1', 48)->assertOk();
        $this->sell(['product_id' => $this->charger->id, 'quantity' => 1]);
        $charger = "/api/v1/stocktakes/{$id}/items/{$this->item($id, $this->charger)->id}";
        $this->putJson($charger, ['counted_qty' => 47, 'relative' => true])->assertOk();
        $this->assertEquals([47, 47, 0, true], $this->seen($id, $this->charger));
        // a total counted afresh starts from the quantity of now, and so does a relative step on a product not counted yet
        $this->putJson($charger, ['counted_qty' => 46])->assertOk();
        $this->assertEquals([46, 46, 0, false], $this->seen($id, $this->charger));
        $this->putJson($charger, ['counted_qty' => null, 'relative' => true])->assertOk();
        $this->assertSame([null, null, false], [$this->item($id, $this->charger)->system_qty, $this->item($id, $this->charger)->counted_qty, $this->item($id, $this->charger)->moved]);
        $this->putJson($charger, ['counted_qty' => 1, 'relative' => true])->assertOk();
        $this->assertEquals([46, 1, -45, false], $this->seen($id, $this->charger));
        $this->putJson($charger, ['counted_qty' => 46])->assertOk();

        $this->submit($id);
        $this->approve($id)->assertOk()->assertJsonPath('data.totals.moved', 1);
        $this->assertSame([12.0, 46.0], [$this->qty($this->cable), $this->qty($this->charger)]);
        $this->assertSame([], $this->seen($id, $this->cable, 'diff')); // approved: the real differences only
    }

    /** Steps kept on the phone (no connection) say when they were counted: compared with the quantity of that moment. */
    public function test_a_count_sent_late_is_compared_with_the_quantity_of_its_moment(): void
    {
        $id = $this->start();
        $this->travel(10)->minutes();
        $at = now()->toJSON();                                             // UTC, as the browser writes it
        $kuwait = now()->setTimezone('Asia/Kuwait')->toIso8601String();
        $this->travel(5)->minutes();
        $this->sell(['product_id' => $this->cable->id, 'quantity' => 1]);  // 12 left
        $this->sell(['product_id' => $this->charger->id, 'quantity' => 2]);
        $this->purchase($this->b1, [['product_id' => $this->part->id, 'quantity' => 4, 'unit_cost' => 3]]); // 10 now
        $this->travel(5)->minutes();
        Sanctum::actingAs($this->cashier);

        $late = ['code' => 'CB-1', 'quantity' => 13, 'counted_at' => $at];
        foreach ([1, 2] as $_) { // sent again after a lost answer: the body is the same, it counts once
            $this->assertNoKeys(self::HIDDEN, $this->postJson("/api/v1/stocktakes/{$id}/scan", $late, ['Idempotency-Key' => 'late'])->assertOk()->json(), 'late scan');
        }
        $this->assertEquals([13, 13, 0, true], $this->seen($id, $this->cable));
        $put = fn (Product $p, float $n, ?string $at) => $this->putJson("/api/v1/stocktakes/{$id}/items/{$this->item($id, $p)->id}", ['counted_qty' => $n, 'counted_at' => $at])->assertOk();
        $put($this->charger, 47, $kuwait);
        $this->assertEquals([47, 47, 0, true], $this->seen($id, $this->charger));
        $put($this->part, 6, $at);
        $this->assertEquals([6, 6, 0, true], $this->seen($id, $this->part));

        // counted now (or by a phone whose clock runs ahead): the quantity of now, nothing to doubt
        foreach ([now()->toJSON(), now()->subSeconds(2)->toJSON(), now()->addHour()->toJSON(), null] as $now) {
            $put($this->charger, 45, $now);
            $this->assertEquals([45, 45, 0, false], $this->seen($id, $this->charger));
        }
        // counted late but nothing moved since; before the start = the start
        $put($this->charger, 45, now()->subMinute()->toJSON());
        $this->assertEquals([45, 45, 0, false], $this->seen($id, $this->charger));
        $put($this->part, 6, now()->subYear()->toJSON());
        $this->assertEquals([6, 6, 0, true], $this->seen($id, $this->part));
        // another clerk counted some after the sale, the late scan was made before it
        $this->travel(1)->minutes();
        $before = now()->toJSON();
        $this->travel(1)->minutes();
        $this->sell(['product_id' => $this->charger->id, 'quantity' => 1]);
        $put($this->charger, 40, null);
        $this->assertFalse($this->seen($id, $this->charger)[3]);
        $this->postJson("/api/v1/stocktakes/{$id}/scan", ['code' => 'CH-1', 'quantity' => 5, 'counted_at' => $before])->assertOk();
        $this->assertEquals([44, 45, 1, true], $this->seen($id, $this->charger));
        $put($this->charger, 44, null);
        $this->postJson("/api/v1/stocktakes/{$id}/scan", ['code' => 'CH-1', 'counted_at' => 'yesterday-ish'])->assertStatus(422);

        $this->submit($id);
        $this->approve($id)->assertOk()->assertJsonPath('data.totals.moved', 2);
        $this->assertSame([12.0, 44.0, 10.0], [$this->qty($this->cable), $this->qty($this->charger), $this->qty($this->part)]);
        $this->assertSame(0, StockMovement::where('type', 'stocktake')->count());
    }

    public function test_never_goes_below_zero(): void
    {
        $id = $this->start();
        $this->total($id, $this->cable, 5)->assertOk(); // system 13 → −8
        $this->total($id, $this->charger, 40)->assertOk();
        $this->sell(['product_id' => $this->cable->id, 'quantity' => 9]); // 4 left
        $this->submit($id);
        $this->approve($id)->assertStatus(409)->assertJsonPath('error_code', 'stocktake_below_zero')->assertJsonPath('context.products.0.name', 'Cable')
            ->assertJsonPath('context.products.0.current', 4)->assertJsonPath('context.products.0.difference', -8)->assertJsonCount(1, 'context.products');
        // all or nothing
        $this->assertSame([4.0, 47.0], [$this->qty($this->cable), $this->qty($this->charger)]);
        $this->assertSame('submitted', Stocktake::find($id)->status);
        $this->assertSame(0, StockMovement::where('type', 'stocktake')->count());
        // reopen, recount, approve
        $this->postJson("/api/v1/stocktakes/{$id}/reopen")->assertOk()->assertJsonPath('data.status', 'counting')->assertJsonPath('data.submitted_at', null);
        Sanctum::actingAs($this->cashier);
        $this->postJson("/api/v1/stocktakes/{$id}/reopen")->assertStatus(403);
        $this->total($id, $this->cable, 4)->assertOk();
        $this->submit($id);
        $this->approve($id)->assertOk();
        $this->assertSame([4.0, 40.0], [$this->qty($this->cable), $this->qty($this->charger)]);
    }

    public function test_cancel_rules(): void
    {
        $id = $this->start();
        $this->scan($id, self::P1);
        $this->total($id, $this->charger, 1);
        $this->postJson("/api/v1/stocktakes/{$id}/cancel", [])->assertStatus(422);
        $this->submit($id);
        $this->postJson("/api/v1/stocktakes/{$id}/cancel", ['reason' => 'no'])->assertStatus(403);
        Sanctum::actingAs($this->manager);
        $this->postJson("/api/v1/stocktakes/{$id}/cancel", ['reason' => 'Wrong day'])->assertOk()->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.cancel_reason', 'Wrong day')->assertJsonPath('data.totals.missing_qty', 48); // what the count had found
        $this->assertSame(47.0, $this->qty($this->charger));
        $this->assertSame(3, ProductImei::where('product_id', $this->phone->id)->where('status', 'in_stock')->count());
        $this->getJson("/api/v1/stocktakes/{$id}/devices?filter=missing")->assertJsonCount(2, 'data');
        // counting: the clerk may cancel
        $id = $this->start();
        $this->postJson("/api/v1/stocktakes/{$id}/cancel", ['reason' => 'again'])->assertOk();
    }

    public function test_branch_isolation(): void
    {
        $id = $this->start();
        $this->scan($id, self::P1);
        $item = $this->item($id, $this->charger)->id;
        $device = Stocktake::find($id)->devices()->where('state', 'found')->value('id');
        Sanctum::actingAs($this->manager2);
        foreach (["/{$id}", "/{$id}/items", "/{$id}/devices", "/{$id}/devices?filter=missing", "/{$id}/print"] as $url) {
            $this->getJson('/api/v1/stocktakes'.$url)->assertStatus(403)->assertJsonPath('error_code', 'branch_forbidden');
        }
        foreach (['scan' => ['code' => 'CH-1'], 'submit' => [], 'reopen' => [], 'approve' => [], 'cancel' => ['reason' => 'x']] as $action => $body) {
            $this->postJson("/api/v1/stocktakes/{$id}/{$action}", $body)->assertStatus(403)->assertJsonPath('error_code', 'branch_forbidden');
        }
        $this->putJson("/api/v1/stocktakes/{$id}/items/{$item}", ['counted_qty' => 1])->assertStatus(403);
        $this->deleteJson("/api/v1/stocktakes/{$id}/devices/{$device}")->assertStatus(403);
        $this->getJson('/api/v1/stocktakes')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/stocktakes?branch_id='.$this->b1->id)->assertStatus(403);
        $this->postJson('/api/v1/stocktakes', ['scope' => 'all', 'branch_id' => $this->b1->id])->assertStatus(403);

        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/stocktakes', ['scope' => 'all', 'branch_id' => $this->b2->id])->assertCreated()->assertJsonPath('data.branch.name', 'Hawally')->assertJsonPath('data.progress.items', 0);
        $this->getJson('/api/v1/stocktakes')->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/stocktakes?branch_id='.$this->b1->id)->assertJsonCount(1, 'data');
    }

    public function test_scopes(): void
    {
        $used = Product::create(['name' => 'Used phone', 'sale_price' => 80, 'tracks_imei' => true, 'condition' => 'used']);
        $this->purchase($this->b1, [['product_id' => $used->id, 'quantity' => 1, 'unit_cost' => 40, 'imeis' => ['381000000000017']]]);
        $names = fn (int $id) => array_column(array_column($this->getJson("/api/v1/stocktakes/{$id}/items")->json('data'), 'product'), 'name');
        $cancel = fn (int $id) => $this->postJson("/api/v1/stocktakes/{$id}/cancel", ['reason' => 'next'])->assertOk();

        $id = $this->start(null, ['scope' => 'category', 'category_id' => $this->accessories->id]);
        $this->assertSame(['Cable', 'Charger'], $names($id));
        $this->getJson("/api/v1/stocktakes/{$id}")->assertJsonPath('data.category.name', 'اكسسوارات')->assertJsonPath('data.scope', 'category');
        foreach (['PT-1', 'PH-1', self::P1] as $code) {
            $this->scan($id, $code)->assertStatus(422)->assertJsonPath('error_code', 'stocktake_out_of_scope');
        }
        // in the scope, not in stock at the start: a new row, expected 0
        Product::create(['name' => 'Adapter', 'barcode' => 'AD-1', 'sale_price' => 2, 'category_id' => $this->accessories->id]);
        $this->scan($id, 'AD-1', 3)->assertOk()->assertJsonPath('data.progress.items', 3);
        $this->submit($id);
        Sanctum::actingAs($this->manager);
        $row = $this->getJson("/api/v1/stocktakes/{$id}/items?filter=diff")->assertJsonCount(1, 'data')->json('data.0');
        $this->assertEquals([0, 0, 3, 3], [$row['expected_qty'], $row['system_qty'], $row['counted_qty'], $row['difference']]);
        $this->approve($id)->assertOk()->assertJsonPath('data.totals.extra_qty', 3);
        $this->assertSame(3.0, $this->qty(Product::where('barcode', 'AD-1')->first()));

        $id = $this->start(null, ['scope' => 'used']);
        $this->assertSame(['Used phone'], $names($id));
        $this->scan($id, self::P1)->assertStatus(422);
        $this->scan($id, '381000000000017')->assertOk()->assertJsonPath('data.kind', 'device');
        $cancel($id);

        $id = $this->start(null, ['scope' => 'parts']);
        $this->assertSame(['Screen part'], $names($id));
        $this->scan($id, 'CH-1')->assertStatus(422);
        $this->scan($id, 'PT-1', 6)->assertOk();
        $cancel($id);
    }

    public function test_english_answers_and_print(): void
    {
        $id = $this->start();
        $this->withHeaders(['Accept-Language' => 'en']);
        $this->getJson("/api/v1/stocktakes/{$id}")->assertOk()->assertJsonPath('data.status', 'counting');
        $this->get("/api/v1/stocktakes/{$id}/print")->assertOk()->assertSee('dir="ltr"', false);
    }
}
