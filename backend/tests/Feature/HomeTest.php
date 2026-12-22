<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CashSession;
use App\Models\Payment;
use App\Models\Product;
use App\Models\RepairTicket;
use App\Models\Role;
use App\Models\SaleInvoice;
use App\Models\Stocktake;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** GET /home: today against yesterday at the same time, by hour and method; each block by permission and branch. */
class HomeTest extends TestCase
{
    use RefreshDatabase;

    protected Branch $b1;
    protected Branch $b2;
    protected array $users = [];
    protected Product $cable;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-03-10 09:00:00');
        $this->seed(PermissionSeeder::class);
        $roles = Role::pluck('id', 'slug');
        $this->b1 = Branch::create(['code' => 'B01', 'name' => 'Main']);
        $this->b2 = Branch::create(['code' => 'B02', 'name' => 'Hawally']);
        foreach ([['owner', 'owner', $this->b1], ['c1', 'cashier', $this->b1], ['c2', 'cashier', $this->b2], ['bm2', 'branch_manager', $this->b2]] as [$n, $role, $b]) {
            $this->users[$n] = User::create(['name' => $n, 'username' => $n, 'password' => 'secret123', 'role_id' => $roles[$role], 'branch_id' => $b->id]);
        }
        $this->cable = Product::create(['name' => 'Cable', 'barcode' => 'C2', 'sale_price' => 4, 'alert_quantity' => 2]);
        Sanctum::actingAs($this->users['owner']);
        foreach ([$this->b1, $this->b2] as $b) {
            $this->postJson('/api/v1/purchases', ['supplier_id' => Supplier::create(['name' => 'S'.$b->code])->id, 'branch_id' => $b->id, 'paid_amount' => 0,
                'items' => [['product_id' => $this->cable->id, 'quantity' => 30, 'unit_cost' => 1]]])->assertCreated();
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function sell(string $user, int $qty, string $at, string $method = 'cash'): void
    {
        Carbon::setTestNow($at);
        Sanctum::actingAs($this->users[$user]);
        if (! CashSession::query()->where('user_id', $this->users[$user]->id)->where('status', 'open')->exists()) {
            $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 0])->assertSuccessful();
        }
        $this->postJson('/api/v1/sales', ['send_whatsapp' => false, 'items' => [['product_id' => $this->cable->id, 'quantity' => $qty]],
            'payments' => [['method' => $method, 'amount' => $qty * 4]]])->assertCreated();
    }

    protected function home(string $user, string $query = ''): array
    {
        Sanctum::actingAs($this->users[$user]);

        return $this->getJson('/api/v1/home'.$query)->assertOk()->json('data');
    }

    public function test_today_is_compared_with_yesterday_at_the_same_time(): void
    {
        $this->sell('c1', 2, '2026-03-10 11:15:00');           // yesterday, before the time of now: 8
        $this->sell('c1', 5, '2026-03-10 20:00:00');           // yesterday, later in the day: 20
        $this->sell('c1', 3, '2026-03-11 11:40:00', 'knet');   // today: 12
        $this->sell('c2', 1, '2026-03-11 14:05:00');           // today, the other branch: 4
        Carbon::setTestNow('2026-03-11 15:00:00');

        $all = $this->home('owner')['today'];
        $this->assertEquals(16, $all['net_sales']);
        $this->assertEquals(2, $all['invoices']);
        $this->assertEquals(8, $all['yesterday_same_time']);
        $hours = collect($all['hours'])->keyBy('hour');
        $this->assertEquals([12, 8], [$hours[11]['today'], $hours[11]['yesterday']]);
        $this->assertEquals([4, 0], [$hours[14]['today'], $hours[14]['yesterday']]);
        $this->assertEquals([0, 20], [$hours[20]['today'], $hours[20]['yesterday']]);
        $this->assertEquals([10, 21], [$hours->keys()->first(), $hours->keys()->last()]);
        $this->assertSame(['cash', 'knet'], array_column($all['methods'], 'method'));
        $this->assertEquals([4, 12], array_column($all['methods'], 'total'));

        $this->assertEquals(12, $this->home('owner', '?branch_id='.$this->b1->id)['today']['net_sales']);

        // a cancelled invoice leaves the day
        SaleInvoice::query()->where('total', 12)->update(['status' => 'void']);
        $this->assertEquals(4, $this->home('owner')['today']['net_sales']);
        $this->assertSame(2, Payment::query()->whereDate('created_at', '2026-03-11')->count());
    }

    public function test_blocks_follow_permission_and_branch(): void
    {
        $this->sell('c1', 28, '2026-03-11 11:00:00'); // 2 left in branch 1 → low stock there only
        $ticket = fn (Branch $b, string $n) => RepairTicket::query()->forceCreate(['number' => $n, 'branch_id' => $b->id, 'user_id' => $this->users['owner']->id, 'customer_name' => 'A', 'customer_phone' => '50000001',
            'device_type' => 'phone', 'device_model' => 'iPhone 13', 'issue' => 'Screen', 'status' => RepairTicket::READY]);
        $ticket($this->b1, 'R1');
        $ticket($this->b1, 'R2');
        $ticket($this->b2, 'R3');
        Stocktake::query()->forceCreate(['number' => 'ST1', 'branch_id' => $this->b2->id, 'user_id' => $this->users['c2']->id, 'status' => Stocktake::SUBMITTED]);

        $cashier = $this->home('c1');
        $this->assertNull($cashier['today']);                    // reports.sales is not a cashier's permission
        $this->assertTrue($cashier['shift']['open']);
        $rows = collect($cashier['attention'])->keyBy('icon');
        $this->assertSame(2, $rows['repairs']['count']);
        $this->assertSame(1, $rows['products']['count']);
        $this->assertArrayNotHasKey('stocktake', $rows->all());

        $manager = $this->home('bm2');
        $this->assertEquals(0, $manager['today']['net_sales']);  // branch 1's sales never show in branch 2
        $this->assertFalse($manager['shift']['open']);
        $rows = collect($manager['attention'])->keyBy('icon');
        $this->assertSame(1, $rows['repairs']['count']);
        $this->assertSame(1, $rows['stocktake']['count']);
        $this->assertArrayNotHasKey('products', $rows->all());

        Sanctum::actingAs($this->users['bm2']);
        $this->getJson('/api/v1/home?branch_id='.$this->b1->id)->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/home')->assertUnauthorized();
    }
}
