<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Product;
use App\Models\Role;
use App\Models\SaleInvoice;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WhatsappMessage;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Arabic (default) / English: API messages, labels, dynamic product names, invoices and share links. */
class LocalizationTest extends TestCase
{
    use RefreshDatabase;

    protected Branch $b;

    protected User $owner;

    protected Product $phone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $roles = Role::pluck('id', 'slug');
        $this->b = Branch::create(['code' => 'B01', 'name' => 'Main']);
        $this->owner = User::create(['name' => 'Owner', 'username' => 'owner', 'password' => 'secret123', 'role_id' => $roles['owner'], 'branch_id' => $this->b->id]);
        $cat = Category::create(['name' => 'هواتف', 'name_en' => 'Phones']);
        $this->phone = Product::create(['name' => 'شاحن سريع', 'name_en' => 'Fast charger', 'description' => 'وصف', 'description_en' => 'Description',
            'category_id' => $cat->id, 'barcode' => 'FC1', 'sale_price' => 5]);
        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/purchases', ['supplier_id' => Supplier::create(['name' => 'S'])->id, 'branch_id' => $this->b->id, 'paid_amount' => 0,
            'items' => [['product_id' => $this->phone->id, 'quantity' => 10, 'unit_cost' => 2]]])->assertCreated();
    }

    /** Every Arabic text in the backend has an English entry with the same :placeholders. */
    public function test_english_catalogue_covers_every_arabic_text(): void
    {
        $en = json_decode(file_get_contents(base_path('lang/en.json')), true);
        $files = [base_path('bootstrap/app.php')];
        foreach (['app', 'config', 'resources/views'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($dir)));
            foreach ($it as $f) {
                if ($f->isFile() && str_ends_with($f->getFilename(), '.php')) {
                    $files[] = $f->getPathname();
                }
            }
        }
        $missing = [];
        $placeholders = fn (string $s) => (preg_match_all('/:[a-z_][a-z0-9_]*/', $s, $m) ? array_count_values($m[0]) : []);
        foreach ($files as $file) {
            $src = file_get_contents($file);
            if (str_ends_with($file, '.blade.php')) {
                preg_match_all("/__\\('((?:\\\\\\\\.|[^'\\\\\\\\])*)'/u", $src, $m);
                $keys = array_map('stripslashes', $m[1]);
            } else {
                $keys = [];
                foreach (token_get_all($src) as $t) {
                    if (is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING && preg_match('/[\x{0600}-\x{06FF}]/u', $t[1])) {
                        $keys[] = $t[1][0] === "'" ? str_replace(["\\'", '\\\\'], ["'", '\\'], substr($t[1], 1, -1)) : stripcslashes(substr($t[1], 1, -1));
                    }
                    if (is_array($t) && $t[0] === T_ENCAPSED_AND_WHITESPACE && preg_match('/[\x{0600}-\x{06FF}]/u', $t[1])) {
                        $missing[] = basename($file).': interpolated Arabic text, use __() with :placeholders — '.$t[1];
                    }
                }
            }
            foreach ($keys as $k) {
                if (! preg_match('/[\x{0600}-\x{06FF}]/u', $k)) {
                    continue;
                }
                if (! isset($en[$k]) || trim($en[$k]) === '') {
                    $missing[] = basename($file).': '.$k;
                } elseif ($placeholders($k) != $placeholders($en[$k])) {
                    $missing[] = basename($file).': placeholders differ — '.$k;
                }
            }
        }
        $this->assertSame([], array_values(array_unique($missing)), 'lang/en.json is missing English texts');
    }

    public function test_messages_follow_the_request_language(): void
    {
        $this->getJson('/api/v1/products/999999')->assertNotFound()->assertJsonPath('message', 'Product غير موجود');
        $this->getJson('/api/v1/products/999999', ['Accept-Language' => 'en'])->assertNotFound()->assertJsonPath('message', 'Product not found')
            ->assertHeader('Content-Language', 'en');
        $this->getJson('/api/v1/products/999999?lang=en')->assertJsonPath('message', 'Product not found');
        // a browser's language list is not a choice: Arabic stays the default
        $this->getJson('/api/v1/products/999999', ['Accept-Language' => 'en-US,en;q=0.9'])->assertJsonPath('message', 'Product غير موجود');

        // business error + role / permission labels
        $this->getJson('/api/v1/roles', ['Accept-Language' => 'en'])->assertOk()->assertJsonFragment(['name' => 'Owner']);
        $this->getJson('/api/v1/roles')->assertOk()->assertJsonFragment(['name' => 'المالك']);
        $this->getJson('/api/v1/permissions', ['Accept-Language' => 'en'])->assertOk()->assertJsonFragment(['name' => 'View products']);

        // the web app's cookie (last: it stays on the following test requests)
        $this->withCredentials()->withUnencryptedCookie('xpos_lang', 'en')->getJson('/api/v1/products/999999')->assertJsonPath('message', 'Product not found');
    }

    public function test_product_and_category_names_have_an_english_version_with_arabic_fallback(): void
    {
        $id = $this->phone->id;
        $en = $this->getJson("/api/v1/products/{$id}", ['Accept-Language' => 'en'])->assertOk()->json('data');
        $this->assertSame('Fast charger', $en['name']);
        $this->assertSame('شاحن سريع', $en['name_ar']);
        $this->assertSame('Fast charger', $en['name_en']);
        $this->assertSame('Description', $en['description']);
        $this->assertSame('Phones', $en['category']['name']);

        $ar = $this->getJson("/api/v1/products/{$id}")->json('data');
        $this->assertSame('شاحن سريع', $ar['name']);
        $this->assertSame('هواتف', $ar['category']['name']);

        // no English name → Arabic is shown; English search finds the product
        $plain = Product::create(['name' => 'كفر', 'sale_price' => 1]);
        $this->assertSame('كفر', $this->getJson("/api/v1/products/{$plain->id}", ['Accept-Language' => 'en'])->json('data.name'));
        $this->assertContains($id, collect($this->getJson('/api/v1/products?search=charger')->json('data'))->pluck('id')->all());

        // an edit in English keeps the stored Arabic name (form sends name = name_ar)
        $this->putJson("/api/v1/products/{$id}", ['name' => 'شاحن سريع 2', 'name_en' => 'Fast charger 2'], ['Accept-Language' => 'en'])->assertOk();
        $this->assertSame('شاحن سريع 2', $this->phone->fresh()->getRawOriginal('name'));
        $this->assertSame('Fast charger 2', $this->phone->fresh()->name_en);
    }

    public function test_invoice_page_whatsapp_and_share_link_in_english(): void
    {
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 0]);
        $sale = $this->postJson('/api/v1/sales', ['send_whatsapp' => false, 'items' => [['product_id' => $this->phone->id, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 5]]], ['Accept-Language' => 'en'])->assertCreated()->json('data');
        $id = $sale['invoice']['id'];
        $token = SaleInvoice::find($id)->public_token;
        $this->assertStringEndsWith("/i/{$token}?lang=en", $sale['public_url']);

        $html = $this->get("/api/v1/sales/{$id}/print?format=a4", ['Accept-Language' => 'en'])->assertOk()->getContent();
        $this->assertStringContainsString('dir="ltr"', $html);
        $this->assertStringContainsString('Sales invoice', $html);
        $this->assertStringContainsString('Fast charger', $html);
        $this->assertStringNotContainsString('فاتورة مبيعات', $html);

        $ar = $this->get("/api/v1/sales/{$id}/print?format=a4")->getContent();
        $this->assertStringContainsString('dir="rtl"', $ar);
        $this->assertStringContainsString('فاتورة مبيعات', $ar);
        $this->assertStringContainsString('شاحن سريع', $ar);

        $this->get("/i/{$token}?f=80mm&lang=en")->assertOk()->assertSee('dir="ltr"', false)->assertSee('Thank you for shopping with us');
        $this->get("/i/{$token}?f=80mm")->assertOk()->assertSee('dir="rtl"', false)->assertSee('شكراً لتسوقكم معنا');

        $this->postJson("/api/v1/sales/{$id}/whatsapp", ['phone' => '99998888', 'format' => 'a4'], ['Accept-Language' => 'en'])->assertOk();
        $this->postJson("/api/v1/sales/{$id}/whatsapp", ['phone' => '99998888', 'format' => 'a4'])->assertOk();
        [$en, $ar] = WhatsappMessage::orderBy('id')->pluck('message')->all();
        $this->assertStringContainsString('Invoice no.:', $en);
        $this->assertStringContainsString('• Fast charger', $en);
        $this->assertStringContainsString("/i/{$token}?f=a4&lang=en", $en);
        $this->assertStringContainsString('فاتورة رقم:', $ar);
        $this->assertStringContainsString("/i/{$token}?f=a4", $ar);
        $this->assertStringNotContainsString('lang=en', $ar);
    }
}
