<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Expense;
use App\Models\MediaFile;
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

/** Media library (folder picker): folders, upload, rename / delete, RBAC, branch isolation, fields take a copy. */
class MediaLibraryTest extends TestCase
{
    use RefreshDatabase;

    protected Branch $b1;

    protected Branch $b2;

    protected User $owner;

    protected User $manager;

    protected User $accountant;

    protected User $cashier;

    protected User $other;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        $this->seed(PermissionSeeder::class);
        $r = Role::pluck('id', 'slug');
        $this->b1 = Branch::create(['code' => 'B01', 'name' => 'Main']);
        $this->b2 = Branch::create(['code' => 'B02', 'name' => 'Hawally']);
        $mk = fn ($u, $role, $b) => User::create(['name' => $u, 'username' => $u, 'password' => 'secret123', 'role_id' => $r[$role], 'branch_id' => $b->id]);
        $this->owner = $mk('owner', 'owner', $this->b1);
        $this->manager = $mk('boss', 'branch_manager', $this->b1);
        $this->accountant = $mk('acc', 'accountant', $this->b1);
        $this->cashier = $mk('c1', 'cashier', $this->b1);
        $this->other = $mk('bm2', 'branch_manager', $this->b2);
    }

    protected function upload(array $extra = [], string $key = 'k1', ?UploadedFile $file = null)
    {
        return $this->post('/api/v1/media/files', ['file' => $file ?? UploadedFile::fake()->image('Front Shop.jpg', 40, 30)] + $extra,
            ['Accept' => 'application/json', 'Idempotency-Key' => $key]);
    }

    public function test_folders_upload_browse_rename_delete_with_rbac(): void
    {
        Sanctum::actingAs($this->accountant);
        $f = $this->postJson('/api/v1/media/folders', ['name' => 'فواتير الموردين'])->assertCreated()->json('data');
        // names: no duplicates (case-insensitive) and no forbidden characters
        $this->postJson('/api/v1/media/folders', ['name' => '  فواتير   الموردين '])->assertStatus(422)->assertJsonPath('error_code', 'duplicate_name');
        $this->postJson('/api/v1/media/folders', ['name' => 'a/b'])->assertStatus(422)->assertJsonPath('error_code', 'invalid_name');
        $sub = $this->postJson('/api/v1/media/folders', ['name' => '2026', 'parent_id' => $f['id']])->assertCreated()->json('data');
        $this->postJson('/api/v1/media/folders', ['name' => '2026'])->assertCreated(); // same name, other parent: fine

        // upload into the open folder (idempotent: the same key = one file)
        $img = $this->upload(['folder_id' => $sub['id']])->assertCreated()->json('data');
        $this->upload(['folder_id' => $sub['id']])->assertCreated();
        $this->assertSame(1, MediaFile::count());
        $this->assertSame('Front Shop.jpg', $img['name']);
        $this->assertSame('image', $img['kind']);
        $this->assertStringContainsString('?v=', $img['url']);
        $pdf = $this->upload(['folder_id' => $sub['id']], 'k2', UploadedFile::fake()->create('invoice.pdf', 20, 'application/pdf'))->assertCreated()->json('data');
        $this->assertNull($pdf['url']); // private: read through /raw
        $this->upload([], 'k3', UploadedFile::fake()->create('virus.exe', 5, 'application/octet-stream'))->assertStatus(422);

        // browse: icon grid data (count + thumbnails), breadcrumb, search, type filter
        $root = $this->getJson('/api/v1/media')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['فواتير الموردين', '2026'], array_column($root['folders'], 'name'));
        $folder = collect($root['folders'])->firstWhere('id', $f['id']);
        $this->assertSame(1, $folder['count']);
        $in = $this->getJson("/api/v1/media?folder_id={$sub['id']}")->assertOk()->json('data');
        $this->assertSame(['فواتير الموردين', '2026'], array_column($in['breadcrumb'], 'name'));
        $this->assertCount(2, $in['files']);
        $this->assertCount(1, $this->getJson("/api/v1/media?folder_id={$sub['id']}&type=image")->json('data.files'));
        $this->assertSame('invoice.pdf', $this->getJson('/api/v1/media?search=invoice')->json('data.files.0.name'));
        $this->assertCount(1, $this->getJson("/api/v1/media?folder_id={$f['id']}")->json('data.folders.0.thumbs'));
        $this->get("/api/v1/media/files/{$pdf['id']}/raw")->assertOk();

        // rename (extension kept) and delete; a non-empty folder cannot be deleted
        $this->patchJson("/api/v1/media/files/{$img['id']}", ['name' => 'واجهة المحل'])->assertOk()->assertJsonPath('data.name', 'واجهة المحل.jpg');
        $this->patchJson("/api/v1/media/folders/{$sub['id']}", ['name' => '2025'])->assertOk();
        $this->deleteJson("/api/v1/media/folders/{$f['id']}")->assertStatus(409)->assertJsonPath('error_code', 'folder_not_empty');
        $this->deleteJson("/api/v1/media/files/{$pdf['id']}")->assertOk();
        $this->assertTrue(ActivityLog::where('action', 'media.uploaded')->exists());
        $this->assertTrue(ActivityLog::where('action', 'media.folder_renamed')->exists());

        // cashier: can browse, cannot upload / create / rename / delete
        Sanctum::actingAs($this->cashier);
        $this->getJson('/api/v1/media')->assertOk()->assertJsonPath('data.can.upload', false);
        $this->postJson('/api/v1/media/folders', ['name' => 'x'])->assertForbidden();
        $this->upload([], 'k4')->assertForbidden();
        $this->patchJson("/api/v1/media/files/{$img['id']}", ['name' => 'x'])->assertForbidden();
        $this->deleteJson("/api/v1/media/files/{$img['id']}")->assertForbidden();
    }

    public function test_branch_isolation_and_shared_library(): void
    {
        Sanctum::actingAs($this->accountant);
        $f = $this->postJson('/api/v1/media/folders', ['name' => 'Main only'])->assertCreated()->json('data');
        $img = $this->upload(['folder_id' => $f['id']])->assertCreated()->json('data');
        // shared library: readable by all, writable only with media.shared
        $this->getJson('/api/v1/media?scope=shared')->assertOk()->assertJsonPath('data.can.upload', false);
        $this->postJson('/api/v1/media/folders', ['name' => 'Logos', 'scope' => 'shared'])->assertForbidden();
        $this->upload(['scope' => 'shared'], 'k5')->assertForbidden();

        // another branch sees nothing of branch 1
        Sanctum::actingAs($this->other);
        $this->assertSame([], $this->getJson('/api/v1/media')->json('data.folders'));
        $this->getJson("/api/v1/media?folder_id={$f['id']}")->assertNotFound();
        $this->getJson('/api/v1/media?branch_id='.$this->b1->id)->assertForbidden();
        $this->patchJson("/api/v1/media/files/{$img['id']}", ['name' => 'x'])->assertForbidden();
        $this->get("/api/v1/media/files/{$img['id']}/raw", ['Accept' => 'application/json'])->assertForbidden();
        $this->deleteJson("/api/v1/media/folders/{$f['id']}")->assertForbidden();
        $this->postJson('/api/v1/media/folders', ['name' => 'Logos', 'scope' => 'shared'])->assertForbidden(); // branch manager: no media.shared

        // owner manages the shared library; every branch reads it
        Sanctum::actingAs($this->owner);
        $logos = $this->postJson('/api/v1/media/folders', ['name' => 'Logos', 'scope' => 'shared'])->assertCreated()->json('data');
        $this->assertNull(\App\Models\MediaFolder::find($logos['id'])->branch_id);
        $shared = $this->upload(['scope' => 'shared', 'folder_id' => $logos['id']], 'k6')->assertCreated()->json('data');
        // a branch folder cannot be the parent of a shared upload
        $this->upload(['scope' => 'shared', 'folder_id' => $f['id']], 'k7')->assertNotFound();
        Sanctum::actingAs($this->other);
        $this->assertSame('Logos', $this->getJson('/api/v1/media?scope=shared')->json('data.folders.0.name'));
        $this->assertSame($shared['id'], $this->getJson("/api/v1/media?scope=shared&folder_id={$logos['id']}")->json('data.files.0.id'));
    }

    public function test_fields_take_a_copy_of_the_picked_file(): void
    {
        Sanctum::actingAs($this->accountant);
        $img = $this->upload()->assertCreated()->json('data');
        $pdf = $this->upload([], 'k2', UploadedFile::fake()->create('bill.pdf', 20, 'application/pdf'))->assertCreated()->json('data');

        // product image from the library
        Sanctum::actingAs($this->owner);
        $p = $this->postJson('/api/v1/products', ['name' => 'Case', 'sale_price' => 5, 'cost_price' => 1, 'quantity' => 0, 'media_file_id' => $img['id']])->assertCreated()->json('data.product');
        $product = Product::findOrFail($p['id']);
        $this->assertNotNull($product->image_path);
        Storage::disk('public')->assertExists($product->image_path);
        // a PDF is not a product image
        $this->postJson('/api/v1/products', ['name' => 'Case 2', 'sale_price' => 5, 'cost_price' => 1, 'quantity' => 0, 'media_file_id' => $pdf['id']])
            ->assertStatus(422)->assertJsonPath('error_code', 'media_type');

        // used device photos from the library (+ one from the device)
        $used = $this->post('/api/v1/used-devices', ['name' => 'iPhone 12', 'cost' => 50, 'sale_price' => 80, 'imei' => '359111111111111', 'seller_name' => 'Ali',
            'payment_method' => 'knet', 'media_ids' => [$img['id']], 'photos' => [UploadedFile::fake()->image('b.jpg')]], ['Accept' => 'application/json', 'Idempotency-Key' => 'u1'])
            ->assertCreated()->json('data');
        $this->assertCount(2, $used['photos']);

        // purchase invoice attachment + expense receipt from the library (private disk)
        $supplier = Supplier::create(['name' => 'S']);
        $pur = $this->postJson('/api/v1/purchases', ['supplier_id' => $supplier->id, 'branch_id' => $this->b1->id, 'paid_amount' => 0, 'attachment_media_id' => $pdf['id'],
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 1]]], ['Idempotency-Key' => 'p1'])->assertCreated()->json('data');
        $invoice = PurchaseInvoice::findOrFail($pur['id']);
        $this->assertSame('bill.pdf', $invoice->attachment_name);
        Storage::disk('local')->assertExists($invoice->attachment_path);
        $exp = $this->postJson('/api/v1/expenses', ['title' => 'Power', 'category' => 'other', 'amount' => 3, 'expense_date' => now()->toDateString(), 'method' => 'knet',
            'attachment_media_id' => $img['id']], ['Idempotency-Key' => 'e1'])->assertCreated()->assertJsonPath('data.has_attachment', true)->json('data');
        $this->get("/api/v1/expenses/{$exp['id']}/attachment")->assertOk();

        // deleting from the library never breaks the fields that used it
        Sanctum::actingAs($this->accountant);
        $this->deleteJson("/api/v1/media/files/{$img['id']}")->assertOk();
        $this->deleteJson("/api/v1/media/files/{$pdf['id']}")->assertOk();
        Storage::disk('public')->assertExists($product->image_path);
        Storage::disk('local')->assertExists($invoice->attachment_path);
        Storage::disk('local')->assertExists(Expense::findOrFail($exp['id'])->attachment_path);

        // another branch's file cannot be put into a field
        Sanctum::actingAs($this->accountant);
        $mine = $this->upload([], 'k9')->assertCreated()->json('data');
        Sanctum::actingAs($this->other);
        $this->postJson('/api/v1/products', ['name' => 'X', 'sale_price' => 5, 'cost_price' => 1, 'quantity' => 0, 'media_file_id' => $mine['id']])
            ->assertNotFound()->assertJsonPath('error_code', 'media_missing');
    }
}
