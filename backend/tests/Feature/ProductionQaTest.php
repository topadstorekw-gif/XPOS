<?php

namespace Tests\Feature;

use App\Models\Backup;
use App\Models\Branch;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\BackupService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Production hardening: rate limits, CORS, upload validation, verified backups. */
class ProductionQaTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;
    protected Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->branch = Branch::create(['code' => 'B01', 'name' => 'Main', 'is_main' => true]);
        $this->owner = User::create(['name' => 'O', 'username' => 'owner', 'password' => 'secret123',
            'role_id' => Role::where('slug', 'owner')->value('id'), 'branch_id' => $this->branch->id]);
    }

    public function test_login_is_rate_limited(): void
    {
        for ($i = 0; $i < config('xpos.rate_limits.login'); $i++) {
            $this->postJson('/api/v1/auth/login', ['username' => 'owner', 'password' => 'wrong'])->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/login', ['username' => 'owner', 'password' => 'wrong'])->assertStatus(429);
    }

    public function test_cors_allows_only_the_system_origin(): void
    {
        $allowed = rtrim(config('app.url'), '/');
        $this->call('OPTIONS', '/api/v1/auth/login', [], [], [], ['HTTP_ORIGIN' => $allowed, 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST'])
            ->assertHeader('Access-Control-Allow-Origin', $allowed);
        $other = $this->call('OPTIONS', '/api/v1/auth/login', [], [], [], ['HTTP_ORIGIN' => 'https://evil.example', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST']);
        $this->assertNotSame('https://evil.example', $other->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_uploads_reject_scripts_and_wrong_types(): void
    {
        Storage::fake('public');
        Sanctum::actingAs($this->owner);
        // real files so the type is sniffed from the content, not taken from the name
        $real = function (string $name, string $content) {
            $tmp = tempnam(sys_get_temp_dir(), 'up');
            file_put_contents($tmp, $content);

            return new UploadedFile($tmp, $name, null, null, true);
        };
        $base = ['name' => 'X', 'sale_price' => 1, 'cost_price' => 1, 'quantity' => 1];
        $php = $real('shell.php.jpg', '<?php system($_GET["c"]); ?>');
        $this->post('/api/v1/products', $base + ['image' => $php], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('image');
        $svg = $real('a.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $this->post('/api/v1/products', $base + ['image' => $svg], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('image');
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_backup_contains_attachments_is_verified_and_tampering_blocks_restore(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Sanctum::actingAs($this->owner);
        Storage::disk('local')->put('purchase-invoices/inv.pdf', '%PDF-1.4 supplier invoice');
        Storage::disk('public')->put('products/p.png', 'png-bytes');
        Product::create(['name' => 'Kept', 'sale_price' => 1]);

        $b = $this->postJson('/api/v1/backups')->assertCreated()->json('data');
        $service = app(BackupService::class);
        $path = $service->path(Backup::find($b['id']));
        $check = $service->verify($path);
        $this->assertTrue($check['ok'], implode(';', $check['errors']));
        $this->assertSame(2, $check['files']);
        $this->artisan('xpos:backup', ['--verify' => true])->assertSuccessful();

        // attachments come back after restore
        Storage::disk('local')->delete('purchase-invoices/inv.pdf');
        Storage::disk('public')->delete('products/p.png');
        $this->postJson('/api/v1/backups/restore', ['backup_id' => $b['id'], 'confirm' => 'RESTORE'])->assertOk();
        Storage::disk('local')->assertExists('purchase-invoices/inv.pdf');
        Storage::disk('public')->assertExists('products/p.png');

        // tampered copy: rejected, nothing changed
        $zip = new \ZipArchive();
        $zip->open($path);
        $zip->addFromString('db/products.jsonl', '{"id":1,"name":"HACKED"}');
        $zip->close();
        $this->postJson('/api/v1/backups/restore', ['backup_id' => $b['id'], 'confirm' => 'RESTORE'])
            ->assertStatus(422)->assertJsonPath('error_code', 'backup_corrupt');
        $this->assertSame('Kept', Product::first()->name);
    }
}
