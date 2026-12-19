<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Brand;
use App\Models\Category;
use App\Models\License;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminModulesTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;
    protected Branch $main;
    protected Branch $b2;
    protected $roles;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->roles = Role::pluck('id', 'slug');
        $this->main = Branch::create(['code' => 'B01', 'name' => 'Main', 'is_main' => true]);
        $this->b2 = Branch::create(['code' => 'B02', 'name' => 'Mall']);
        $this->owner = User::create(['name' => 'Owner', 'username' => 'owner', 'password' => 'secret123', 'role_id' => $this->roles['owner'], 'branch_id' => $this->main->id]);
        Sanctum::actingAs($this->owner);
    }

    public function test_stopped_branch_cannot_sell_or_open_shift_and_main_branch_rules(): void
    {
        $this->patchJson("/api/v1/branches/{$this->main->id}/status", ['is_active' => false])->assertStatus(422)->assertJsonPath('error_code', 'main_branch');
        $this->patchJson("/api/v1/branches/{$this->b2->id}/status", ['is_active' => false])->assertOk();
        $this->postJson('/api/v1/cash-sessions/open', ['branch_id' => $this->b2->id, 'opening_cash' => 0])->assertStatus(422)->assertJsonPath('error_code', 'branch_inactive');
        $this->assertTrue(Branch::find($this->b2->id)->exists); // data kept

        $this->patchJson("/api/v1/branches/{$this->b2->id}/main")->assertStatus(422);
        $this->patchJson("/api/v1/branches/{$this->b2->id}/status", ['is_active' => true])->assertOk();
        $this->patchJson("/api/v1/branches/{$this->b2->id}/main")->assertOk();
        $this->assertFalse(Branch::find($this->main->id)->is_main);
        $rows = collect($this->getJson('/api/v1/branches')->assertOk()->json('data'));
        $this->assertSame($this->b2->id, $rows->first()['id']);
        $this->assertSame(1, $rows->firstWhere('id', $this->main->id)['users_count']);
    }

    public function test_users_extra_branches_reset_password_sessions_and_status(): void
    {
        $id = $this->postJson('/api/v1/users', ['name' => 'Ali', 'username' => 'ali', 'password' => 'password123', 'role_id' => $this->roles['cashier'],
            'branch_id' => $this->main->id, 'branch_ids' => [$this->b2->id]])->assertCreated()->json('data.id');
        $ali = User::find($id);
        $this->assertTrue($ali->canAccessBranch($this->b2->id));
        $ali->createToken('a');
        $ali->createToken('b');
        $this->getJson('/api/v1/users')->assertOk()->assertJsonPath('data.1.active_sessions', 2);

        $this->postJson("/api/v1/users/{$id}/reset-password", ['password' => 'newpass123'])->assertOk();
        $this->assertSame(0, $ali->tokens()->count());
        $this->assertTrue(\Hash::check('newpass123', $ali->fresh()->password));

        $ali->createToken('c');
        $this->postJson("/api/v1/users/{$id}/revoke-sessions")->assertOk()->assertJsonPath('data.revoked', 1);
        $this->patchJson("/api/v1/users/{$id}/status", ['is_active' => false])->assertOk();
        $this->assertFalse($ali->fresh()->is_active);
        $this->patchJson("/api/v1/users/{$this->owner->id}/status", ['is_active' => false])->assertStatus(422);

        // cashier extra branch works as branch_id
        Sanctum::actingAs($ali->fresh()->forceFill(['is_active' => true]));
        $this->postJson('/api/v1/cash-sessions/open', ['branch_id' => $this->b2->id, 'opening_cash' => 0])->assertCreated();
        // accountant role exists with cost + reports but no licenses
        $acc = Role::where('slug', 'accountant')->first();
        $this->assertTrue($acc->permissions->contains('key', 'reports.profit'));
        $this->assertFalse($acc->permissions->contains('key', 'licenses.manage'));
    }

    public function test_capital_breakdown_profit_and_expenses(): void
    {
        $cat = Category::create(['name' => 'Accessories']);
        $brand = Brand::create(['name' => 'Anker']);
        $p = Product::create(['name' => 'Cable', 'cost_price' => 2, 'sale_price' => 5, 'category_id' => $cat->id, 'brand_id' => $brand->id]);
        BranchStock::create(['branch_id' => $this->main->id, 'product_id' => $p->id, 'quantity' => 10, 'avg_cost' => 2]);
        BranchStock::create(['branch_id' => $this->b2->id, 'product_id' => $p->id, 'quantity' => 5, 'avg_cost' => 2]);

        $all = $this->getJson('/api/v1/reports/capital/breakdown')->assertOk()->json('data');
        $this->assertEquals(30, $all['total']);
        $this->assertSame('Accessories', $all['by_category'][0]['name']);
        $this->assertSame('Anker', $all['by_brand'][0]['name']);
        $this->assertEquals(10, $this->getJson("/api/v1/reports/capital/breakdown?branch_id={$this->b2->id}")->json('data.total'));

        $this->postJson('/api/v1/cash-sessions/open', ['branch_id' => $this->main->id, 'opening_cash' => 100])->assertCreated();
        $this->postJson('/api/v1/expenses', ['branch_id' => $this->main->id, 'title' => 'Electricity', 'category' => 'utilities', 'amount' => 12.5, 'expense_date' => now()->toDateString(), 'method' => 'cash'])->assertCreated();
        $sid = \App\Models\CashSession::value('id');
        $this->assertEquals(87.5, $this->getJson("/api/v1/cash-sessions/{$sid}")->json('data.expected_cash'));
        $this->getJson('/api/v1/expenses')->assertJsonPath('summary.total', 12.5)->assertJsonPath('summary.by_category.0.label', 'كهرباء وماء');
        $t = $this->getJson('/api/v1/reports/profit')->json('data.totals');
        $this->assertEquals(12.5, $t['expenses']);
        $this->assertEquals(-12.5, $t['net_profit']);
    }

    public function test_license_admin_kill_switch_signed_verify_and_audit(): void
    {
        $kp = sodium_crypto_sign_keypair();
        config(['xpos.license.server_mode' => true, 'xpos.license.private_key' => base64_encode(sodium_crypto_sign_secretkey($kp))]);
        $pub = sodium_crypto_sign_publickey($kp);

        $l = $this->postJson('/api/v1/license-admin/licenses', ['customer_name' => 'Gulf Phones', 'plan' => 'subscription', 'max_branches' => 3, 'max_users' => 10,
            'starts_at' => now()->toDateString(), 'expires_at' => now()->addYear()->toDateString()])->assertCreated()->json('data');
        $this->assertStringStartsWith('XPOS-', $l['key']);

        $verify = function (string $key) use ($pub) {
            $r = $this->postJson('/api/v1/licenses/verify', ['license_key' => $key, 'domain' => 'shop.example.com'])->assertOk()->json();
            $raw = base64_decode($r['payload']);
            $this->assertTrue(sodium_crypto_sign_verify_detached(base64_decode($r['signature']), $raw, $pub));

            return json_decode($raw, true);
        };
        $this->assertSame('active', $verify($l['key'])['status']);

        // Kill-switch: stop → suspended, restore → active. Nothing deleted.
        $this->patchJson("/api/v1/license-admin/licenses/{$l['id']}/status", ['active' => false])->assertStatus(422); // reason required
        $this->patchJson("/api/v1/license-admin/licenses/{$l['id']}/status", ['active' => false, 'reason' => 'unpaid'])->assertOk()->assertJsonPath('data.effective_status', 'suspended');
        $this->assertSame('suspended', $verify($l['key'])['status']);
        $this->patchJson("/api/v1/license-admin/licenses/{$l['id']}/status", ['active' => true])->assertOk();
        $this->assertSame('active', $verify($l['key'])['status']);

        $new = $this->postJson("/api/v1/license-admin/licenses/{$l['id']}/regenerate")->assertOk()->json('data.key');
        $this->assertSame('invalid', $verify($l['key'])['status']);
        $this->assertSame('active', $verify($new)['status']);
        $this->assertSame(1, License::count());
        $this->assertSame(['key_regenerated', 'restored', 'suspended', 'created'], array_column($this->getJson('/api/v1/license-admin/audit')->json('data'), 'action'));

        // owner only
        $mgr = User::create(['name' => 'M', 'username' => 'm', 'password' => 'secret123', 'role_id' => $this->roles['company_manager'], 'branch_id' => $this->main->id]);
        Sanctum::actingAs($mgr);
        $this->getJson('/api/v1/license-admin/licenses')->assertStatus(403);
    }
}
