<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use ZipArchive;

/** Settings → System update: GitHub release → backup → verified copy (keeps .env/storage) → finish. */
class SystemUpdateTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;
    protected string $root;
    protected string $zip;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $branch = Branch::create(['code' => 'B01', 'name' => 'Main', 'is_main' => true]);
        $this->owner = User::create(['name' => 'O', 'username' => 'owner', 'password' => 'secret123',
            'role_id' => Role::where('slug', 'owner')->value('id'), 'branch_id' => $branch->id]);

        // installed app 1.0.0
        $this->root = sys_get_temp_dir().'/xpos-upd-'.uniqid();
        File::ensureDirectoryExists($this->root.'/public/assets');
        File::ensureDirectoryExists($this->root.'/storage/app');
        file_put_contents($this->root.'/VERSION', "1.0.0\n");
        file_put_contents($this->root.'/.env', 'APP_KEY=keep-me');
        file_put_contents($this->root.'/storage/app/data.txt', 'customer data');
        file_put_contents($this->root.'/public/assets/old-abc.js', 'old');
        File::ensureDirectoryExists($this->root.'/public/showcase/web');
        file_put_contents($this->root.'/public/showcase/web/pos-d.aaaaaaaaaaaa.jpg', 'old picture');
        file_put_contents($this->root.'/public/index.php', 'old index');
        config(['xpos.update.root' => $this->root, 'xpos.update.repo' => 'acme/xpos']);

        // release 1.0.7 package
        $this->zip = sys_get_temp_dir().'/pkg-'.uniqid().'.zip';
        $z = new ZipArchive();
        $z->open($this->zip, ZipArchive::CREATE);
        $p = 'xpos-1.0.7/';
        foreach (['artisan' => 'php', 'VERSION' => "1.0.7\n", 'vendor/autoload.php' => '<?php', 'public/index.php' => 'new index',
            'public/assets/new-def.js' => 'new', 'public/showcase/web/pos-d.bbbbbbbbbbbb.jpg' => 'new picture', '.env' => 'APP_KEY=WRONG', 'storage/app/data.txt' => 'WIPED', 'app/New.php' => '<?php'] as $f => $c) {
            $z->addFromString($p.$f, $c);
        }
        $z->close();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        @unlink($this->zip);
        File::deleteDirectory(storage_path('app/updates'));
        parent::tearDown();
    }

    protected function fakeGithub(?string $sha = null): void
    {
        $sha ??= hash_file('sha256', $this->zip);
        $body = file_get_contents($this->zip);
        Http::fake([
            'github.com/acme/xpos/releases/latest/download/latest.json' => Http::response(['version' => '1.0.7', 'notes' => 'إصلاحات',
                'published_at' => '2026-12-19T00:00:00Z', 'zip' => 'xpos-1.0.7-install.zip', 'sha256' => $sha, 'size' => strlen($body)]),
            'github.com/acme/xpos/releases/download/v1.0.7/xpos-1.0.7-install.zip' => Http::response($body),
            'api.github.com/repos/acme/xpos/releases/latest' => Http::response(['tag_name' => 'v1.0.7', 'body' => 'إصلاحات', 'published_at' => '2026-12-19T00:00:00Z', 'assets' => [
                ['name' => 'xpos-1.0.7-install.zip', 'size' => strlen($body), 'url' => 'https://api.github.com/repos/acme/xpos/releases/assets/1'],
                ['name' => 'xpos-1.0.7-install.zip.sha256', 'size' => 80, 'url' => 'https://api.github.com/repos/acme/xpos/releases/assets/2'],
            ]]),
            'api.github.com/repos/acme/xpos/releases/assets/1' => Http::response($body),
            'api.github.com/repos/acme/xpos/releases/assets/2' => Http::response("$sha  xpos-1.0.7-install.zip\n"),
        ]);
    }

    public function test_check_and_update_keep_env_and_data(): void
    {
        $this->fakeGithub();
        Sanctum::actingAs($this->owner);

        $this->getJson('/api/v1/system/update')->assertOk()
            ->assertJsonPath('data.current', '1.0.0')->assertJsonPath('data.latest', '1.0.7')->assertJsonPath('data.available', true);

        $this->postJson('/api/v1/system/update', ['confirm' => 'UPDATE'])->assertOk()
            ->assertJsonPath('data.to', '1.0.7')->assertJsonPath('data.pending_finish', true);

        $this->assertSame("1.0.7\n", file_get_contents($this->root.'/VERSION'));
        $this->assertSame('new index', file_get_contents($this->root.'/public/index.php'));
        $this->assertFileExists($this->root.'/app/New.php');
        $this->assertFileExists($this->root.'/public/assets/new-def.js');
        $this->assertFileDoesNotExist($this->root.'/public/assets/old-abc.js');
        // store images of the old release are gone: only the new (content-hashed) files are served
        $this->assertFileExists($this->root.'/public/showcase/web/pos-d.bbbbbbbbbbbb.jpg');
        $this->assertFileDoesNotExist($this->root.'/public/showcase/web/pos-d.aaaaaaaaaaaa.jpg');
        $this->assertSame('APP_KEY=keep-me', file_get_contents($this->root.'/.env'));
        $this->assertSame('customer data', file_get_contents($this->root.'/storage/app/data.txt'));
        $this->assertDatabaseHas('backups', ['type' => 'pre_update', 'status' => 'success']);

        $this->getJson('/api/v1/system/update')->assertJsonPath('data.pending_finish', true)->assertJsonPath('data.available', false);
        $before = $this->getJson('/api/v1/media/home')->json('data.media_version');
        $finish = $this->postJson('/api/v1/system/update/finish')->assertOk()->assertJsonPath('data.version', '1.0.7')
            ->assertHeader('X-LiteSpeed-Purge', '*');
        // a release = a new media version for every browser and app
        $this->assertNotSame($before, $finish->json('data.media.media_version'));
        $this->assertSame($finish->json('data.media.media_version'), $this->getJson('/api/v1/media/home')->json('data.media_version'));
        $this->getJson('/api/v1/system/update')->assertJsonPath('data.pending_finish', false);
        $this->postJson('/api/v1/system/update', ['confirm' => 'UPDATE'])->assertStatus(409)->assertJsonPath('error_code', 'already_latest');
    }

    public function test_private_repository_uses_the_api_with_token(): void
    {
        config(['xpos.update.token' => 'ghp_test']);
        $this->fakeGithub();
        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/system/update', ['confirm' => 'UPDATE'])->assertOk()->assertJsonPath('data.to', '1.0.7');
        Http::assertSent(fn ($r) => str_contains($r->url(), 'api.github.com') && $r->hasHeader('Authorization', 'Bearer ghp_test'));
        $this->assertSame("1.0.7\n", file_get_contents($this->root.'/VERSION'));
    }

    public function test_corrupt_package_changes_nothing(): void
    {
        $this->fakeGithub(str_repeat('0', 64));
        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/system/update', ['confirm' => 'UPDATE'])->assertStatus(422)->assertJsonPath('error_code', 'update_corrupt');
        $this->assertSame("1.0.0\n", file_get_contents($this->root.'/VERSION'));
        $this->assertSame('old index', file_get_contents($this->root.'/public/index.php'));
    }

    public function test_owner_only_and_confirm_required(): void
    {
        $this->fakeGithub();
        $mgr = User::create(['name' => 'M', 'username' => 'mgr', 'password' => 'secret123',
            'role_id' => Role::where('slug', '!=', 'owner')->value('id'), 'branch_id' => $this->owner->branch_id]);
        Sanctum::actingAs($mgr);
        $this->getJson('/api/v1/system/update')->assertStatus(403);
        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/system/update', [])->assertStatus(422);
    }
}
