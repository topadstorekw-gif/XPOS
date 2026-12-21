<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * In-app update: finish() runs with the cached config of the OLD release, so new permission keys must come from the file,
 * including the ones earlier updates missed; what the owner changed on a role stays.
 */
class PermissionUpgradeTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $branch = Branch::create(['code' => 'B01', 'name' => 'Main']);
        $this->owner = $this->user('owner', $branch);
    }

    protected function user(string $role, ?Branch $branch = null): User
    {
        return User::create(['name' => $role, 'username' => $role, 'password' => 'secret123', 'role_id' => Role::where('slug', $role)->value('id'), 'branch_id' => $branch?->id ?? $this->owner->branch_id]);
    }

    /** The database and the running config() as an installation where the updates never created these keys. */
    protected function makeStale(array $prefixes): array
    {
        $old = fn (string $key) => ! array_filter($prefixes, fn ($p) => str_starts_with($key, $p));
        $missing = array_keys(array_filter(config('permissions.catalogue'), fn ($k) => ! $old($k), ARRAY_FILTER_USE_KEY));
        Permission::whereIn('key', $missing)->get()->each(function (Permission $p) {
            $p->delete(); // permission_role cascades
        });
        $roles = array_map(fn ($r) => ['permissions' => array_values(array_filter($r['permissions'], $old))] + $r, config('permissions.roles'));
        config(['permissions.catalogue' => array_filter(config('permissions.catalogue'), $old, ARRAY_FILTER_USE_KEY), 'permissions.roles' => $roles]);
        $this->assertArrayNotHasKey('stocktake.view', config('permissions.catalogue'));
        $this->assertSame(0, Permission::whereIn('key', $missing)->count());

        return $missing;
    }

    protected function keys(string $role): array
    {
        return Role::where('slug', $role)->first()->permissions()->pluck('key')->all();
    }

    public function test_finish_creates_and_grants_the_keys_missed_by_this_and_earlier_updates(): void
    {
        $missing = $this->makeStale(['stocktake.', 'used.', 'media.', 'repairs.']);
        $this->assertContains('used.view', $missing);
        // the owner changed two roles before the update
        $detach = fn (string $role, string $key) => Role::where('slug', $role)->first()->permissions()->detach(Permission::where('key', $key)->value('id'));
        $detach('cashier', 'sales.discount');
        $detach('branch_manager', 'purchases.cancel');
        Role::where('slug', 'cashier')->first()->permissions()->attach(Permission::where('key', 'products.view_cost')->value('id'));

        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/system/update/finish')->assertOk();

        $this->assertSame(count($missing), Permission::whereIn('key', $missing)->count());
        $manager = $this->keys('branch_manager');
        foreach (['stocktake.view', 'stocktake.count', 'stocktake.approve', 'used.create', 'media.view', 'repairs.price'] as $key) {
            $this->assertContains($key, $manager);
            $this->assertTrue($this->owner->fresh()->hasPermission($key), $key);
        }
        $this->assertNotContains('media.shared', $manager); // not a default of the role
        $cashier = $this->keys('cashier');
        foreach (['stocktake.view', 'stocktake.count', 'used.view', 'repairs.create'] as $key) {
            $this->assertContains($key, $cashier);
        }
        $this->assertNotContains('stocktake.approve', $cashier);
        $this->assertNotContains('stocktake.view', $this->keys('technician'));
        // owner customisations stay
        $this->assertNotContains('sales.discount', $cashier);
        $this->assertNotContains('purchases.cancel', $manager);
        $this->assertContains('products.view_cost', $cashier);

        // and the section opens
        Sanctum::actingAs($this->user('branch_manager'));
        $this->getJson('/api/v1/stocktakes')->assertOk();
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.permissions', fn ($p) => ($p['stocktake.approve'] ?? false) === true && ($p['used.view'] ?? false) === true);
    }

    public function test_running_again_changes_nothing_the_owner_did(): void
    {
        $detach = fn (string $role, string $key) => Role::where('slug', $role)->first()->permissions()->detach(Permission::where('key', $key)->value('id'));
        $detach('cashier', 'stocktake.count');
        Role::where('slug', 'technician')->first()->permissions()->detach(); // emptied on purpose
        $before = \DB::table('permission_role')->orderBy('role_id')->orderBy('permission_id')->get(['role_id', 'permission_id'])->toArray();
        $catalogue = Permission::orderBy('id')->pluck('key', 'id')->all();

        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/system/update/finish')->assertOk();
        (new PermissionSeeder())->run();

        $this->assertEquals($before, \DB::table('permission_role')->orderBy('role_id')->orderBy('permission_id')->get(['role_id', 'permission_id'])->toArray());
        $this->assertSame($catalogue, Permission::orderBy('id')->pluck('key', 'id')->all());
        $this->assertNotContains('stocktake.count', $this->keys('cashier'));
        $this->assertSame([], $this->keys('technician'));
    }

    /** A role added by a missed update is created with its defaults. */
    public function test_a_missing_role_is_created_with_its_defaults(): void
    {
        Role::where('slug', 'technician')->delete();
        config(['permissions.roles' => array_diff_key(config('permissions.roles'), ['technician' => 1])]);
        (new PermissionSeeder())->run();
        $this->assertContains('repairs.manage', $this->keys('technician'));
    }

    /** The first-time setup (its own seeder call) still gives a working owner. */
    public function test_setup_on_an_empty_database(): void
    {
        User::query()->forceDelete();
        Role::query()->delete();
        Permission::query()->delete();
        config(['permissions' => []]);
        $token = $this->postJson('/api/v1/setup', ['company_name' => 'Shop', 'phone' => '+96599998888', 'email' => 'o@shop.test', 'owner_name' => 'Owner', 'timezone' => 'Asia/Kuwait',
            'currency' => 'KWD', 'password' => 'secret1234', 'password_confirmation' => 'secret1234'])->assertCreated()->json('data.token');
        $this->assertNotEmpty($token);
        $this->assertContains('stocktake.approve', $this->keys('company_manager'));
    }
}
