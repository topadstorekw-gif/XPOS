<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Store / home images: versioned URLs, never-cached manifest, publish = new version + cache purge. */
class MediaVersionTest extends TestCase
{
    use RefreshDatabase;

    protected string $dir;

    protected bool $created = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->dir = public_path('showcase');
        if (! is_dir($this->dir)) {
            File::ensureDirectoryExists($this->dir);
            $this->created = true;
        }
        file_put_contents($this->dir.'/showcase.json', json_encode([
            'version' => '1.0.20', 'generated_at' => '2026-12-20T10:00:00Z', 'media_version' => 'm1',
            'web' => [['id' => 'pos', 'title' => 'POS', 'desktop' => 'web/pos-d.0123456789ab.jpg', 'mobile' => 'web/pos-m.ba9876543210.jpg']],
            'app' => [['id' => 'home', 'title' => 'Home', 'image' => 'app/home.aaaaaaaaaaaa.jpg']],
            'app_icon' => 'app/icon.bbbbbbbbbbbb.png',
        ]));
    }

    protected function tearDown(): void
    {
        $this->created ? File::deleteDirectory($this->dir) : @unlink($this->dir.'/showcase.json');
        parent::tearDown();
    }

    protected function user(string $role): User
    {
        $b = Branch::firstOrCreate(['code' => 'B01'], ['name' => 'Main']);

        return User::create(['name' => $role, 'username' => $role, 'password' => 'secret123', 'role_id' => Role::where('slug', $role)->value('id'), 'branch_id' => $b->id]);
    }

    public function test_home_media_is_public_never_cached_and_versioned(): void
    {
        $r = $this->getJson('/api/v1/media/home')->assertOk();
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
        $this->assertSame('no-cache', $r->headers->get('X-LiteSpeed-Cache-Control'));
        $v = $r->json('data.media_version');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $v);
        $r->assertJsonPath('data.version', '1.0.20')
            ->assertJsonPath('data.web.0.desktop_url', "/showcase/web/pos-d.0123456789ab.jpg?v={$v}")
            ->assertJsonPath('data.app.0.image_url', "/showcase/app/home.aaaaaaaaaaaa.jpg?v={$v}")
            ->assertJsonPath('data.app_icon_url', "/showcase/app/icon.bbbbbbbbbbbb.png?v={$v}");
        $this->assertNotNull($r->json('data.updated_at'));

        // a new release (new manifest) = a new version
        file_put_contents($this->dir.'/showcase.json', json_encode(['version' => '1.0.21', 'web' => [['id' => 'pos', 'title' => 'POS', 'desktop' => 'web/pos-d.ffffffffffff.jpg']]]));
        $this->assertNotSame($v, $this->getJson('/api/v1/media/home')->json('data.media_version'));
    }

    public function test_publish_changes_the_version_purges_caches_and_is_owner_only(): void
    {
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true])]);
        $v1 = $this->getJson('/api/v1/media/home')->json('data.media_version');

        Sanctum::actingAs($this->user('cashier'));
        $this->postJson('/api/v1/system/media/publish', [], ['Idempotency-Key' => 'p0'])->assertForbidden();
        Sanctum::actingAs($this->user('branch_manager'));
        $this->postJson('/api/v1/system/media/publish', [], ['Idempotency-Key' => 'p1'])->assertForbidden();

        Sanctum::actingAs($this->user('owner'));
        $r = $this->postJson('/api/v1/system/media/publish', [], ['Idempotency-Key' => 'p2'])->assertOk()
            ->assertHeader('X-LiteSpeed-Purge', '*')->assertJsonPath('data.purged.cdn', 'not_configured');
        $v2 = $r->json('data.media_version');
        $this->assertNotSame($v1, $v2);
        $this->assertSame($v2, $this->getJson('/api/v1/media/home')->json('data.media_version'));
        $this->assertTrue(ActivityLog::where('action', 'system.media_published')->exists());
        Http::assertNothingSent();

        // replay of the same key: same answer, no second publish
        $this->postJson('/api/v1/system/media/publish', [], ['Idempotency-Key' => 'p2'])->assertOk()->assertJsonPath('data.media_version', $v2);
        $this->assertSame($v2, $this->getJson('/api/v1/media/home')->json('data.media_version'));

        // Cloudflare configured: purged too
        config(['xpos.cdn.cloudflare_zone' => 'z1', 'xpos.cdn.cloudflare_token' => 't1']);
        $this->postJson('/api/v1/system/media/publish', [], ['Idempotency-Key' => 'p3'])->assertOk()->assertJsonPath('data.purged.cdn', 'purged');
        Http::assertSent(fn ($req) => str_contains($req->url(), 'zones/z1/purge_cache') && $req['purge_everything'] === true);
    }

    public function test_product_image_url_changes_when_the_image_is_replaced(): void
    {
        $p = Product::create(['name' => 'Phone', 'sale_price' => 10, 'image_path' => 'products/a.jpg']);
        $first = $p->image_url;
        $this->assertStringContainsString('products/a.jpg?v=', $first);
        $this->travel(5)->seconds();
        $p->update(['image_path' => 'products/a.jpg']); // same path, replaced content
        $p->touch();
        $this->assertNotSame($first, $p->fresh()->image_url);
    }
}
