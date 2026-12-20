<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\IdempotencyKey;
use App\Models\MediaFile;
use App\Models\MediaFolder;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Media picker upload follows the calling field: opened from an image field it sends accept=image and the
 * server refuses a PDF (by content, not by name) instead of storing a file that field hides and cannot take.
 * Folder-name errors come back as a message the picker shows under the name field.
 */
class MediaPickerUploadTest extends TestCase
{
    use RefreshDatabase;

    protected User $accountant;

    protected User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        $this->seed(PermissionSeeder::class);
        $r = Role::pluck('id', 'slug');
        $b = Branch::create(['code' => 'B01', 'name' => 'Main']);
        $this->accountant = User::create(['name' => 'acc', 'username' => 'acc', 'password' => 'secret123', 'role_id' => $r['accountant'], 'branch_id' => $b->id]);
        $this->cashier = User::create(['name' => 'c1', 'username' => 'c1', 'password' => 'secret123', 'role_id' => $r['cashier'], 'branch_id' => $b->id]);
    }

    protected function upload(UploadedFile $file, array $extra, string $key, array $headers = [])
    {
        return $this->post('/api/v1/media/files', ['file' => $file] + $extra, ['Accept' => 'application/json', 'Idempotency-Key' => $key] + $headers);
    }

    protected function pdf(string $name = 'invoice.pdf'): UploadedFile
    {
        return UploadedFile::fake()->create($name, 20, 'application/pdf');
    }

    public function test_image_field_refuses_pdf_and_stores_nothing(): void
    {
        Sanctum::actingAs($this->accountant);
        $folder = MediaFolder::create(['branch_id' => $this->accountant->branch_id, 'name' => 'Products', 'created_by' => $this->accountant->id]);

        $this->upload($this->pdf(), ['accept' => 'image', 'folder_id' => $folder->id], 'p1')
            ->assertStatus(422)->assertJsonPath('error_code', 'media_type')
            ->assertJsonPath('message', 'هذا الحقل لا يقبل هذا النوع من الملفات');
        // a PDF renamed to .jpg is still a PDF (checked by content); the message follows the app language
        $this->upload($this->pdf('photo.jpg'), ['accept' => 'image'], 'p2', ['Accept-Language' => 'en'])->assertStatus(422)
            ->assertJsonPath('error_code', 'media_type')->assertJsonPath('message', 'This field does not accept this file type');

        $this->assertSame(0, MediaFile::count());
        $this->assertEmpty(Storage::disk('local')->allFiles());
        $this->assertEmpty(Storage::disk('public')->allFiles());
        $this->assertSame(0, IdempotencyKey::count()); // a refused upload frees its key (the client may retry)

        // images still go in, into the open folder
        $img = $this->upload(UploadedFile::fake()->image('front.png', 30, 30), ['accept' => 'image', 'folder_id' => $folder->id], 'i1')
            ->assertCreated()->json('data');
        $this->assertSame('image/png', $img['mime']);
        $this->assertSame($folder->id, $img['folder_id']);
        $this->upload(UploadedFile::fake()->image('a.webp', 30, 30), ['accept' => 'image'], 'i2')->assertCreated();
        $this->upload(UploadedFile::fake()->image('b.jpg', 30, 30), ['accept' => 'image'], 'i3')->assertCreated();
        $this->assertSame(3, MediaFile::count());
    }

    public function test_attachment_field_and_old_clients_still_take_pdf(): void
    {
        Sanctum::actingAs($this->accountant);
        $this->upload($this->pdf(), ['accept' => 'any'], 'a1')->assertCreated()->assertJsonPath('data.kind', 'pdf');
        $this->upload($this->pdf('old.pdf'), [], 'a2')->assertCreated()->assertJsonPath('data.kind', 'pdf'); // no accept = as before
        $this->upload(UploadedFile::fake()->image('x.jpg', 20, 20), ['accept' => 'any'], 'a3')->assertCreated();
        $this->upload($this->pdf(), ['accept' => 'video'], 'a4')->assertStatus(422)->assertJsonValidationErrors('accept');
        // not an allowed type at all, whatever the field
        $this->upload(UploadedFile::fake()->create('virus.exe', 5, 'application/octet-stream'), ['accept' => 'any'], 'a5')->assertStatus(422);
        $this->assertSame(3, MediaFile::count());
    }

    public function test_rbac_and_shared_library_come_before_the_type_check(): void
    {
        Sanctum::actingAs($this->cashier); // no media.upload
        $this->upload($this->pdf(), ['accept' => 'image'], 'r1')->assertForbidden();

        Sanctum::actingAs($this->accountant); // no media.shared
        $this->upload($this->pdf(), ['accept' => 'image', 'scope' => 'shared'], 'r2')->assertForbidden();
        $this->assertSame(0, MediaFile::count());
    }

    public function test_folder_name_errors_come_back_as_a_message_for_the_name_box(): void
    {
        Sanctum::actingAs($this->accountant);
        $this->postJson('/api/v1/media/folders', ['name' => 'Invoices'])->assertCreated();
        $this->postJson('/api/v1/media/folders', ['name' => 'invoices'])->assertStatus(422)
            ->assertJsonPath('error_code', 'duplicate_name')->assertJsonPath('message', 'يوجد مجلد بنفس الاسم «invoices» هنا');
        $this->postJson('/api/v1/media/folders', ['name' => 'a/b'])->assertStatus(422)->assertJsonPath('error_code', 'invalid_name');
        $this->postJson('/api/v1/media/folders', ['name' => 'a:b'], ['Accept-Language' => 'en'])->assertStatus(422)
            ->assertJsonPath('message', 'Invalid name: 1 to 60 characters without the symbols \\ / : * ? " < > |');
        $this->postJson('/api/v1/media/folders', ['name' => str_repeat('x', 61)])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->assertSame(1, MediaFolder::count());
    }
}
