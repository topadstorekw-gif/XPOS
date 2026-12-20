<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductImei;
use App\Models\RepairTicket;
use App\Models\Role;
use App\Models\SaleInvoice;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A serial-only used device is stored with imei = serial (the scan / search code).
 * Printed documents label it once as "S/N …" — never "IMEI1 X · S/N X" — while a device with
 * its own IMEI1 / IMEI2 keeps every label. Barcodes still encode the scan code.
 */
class SerialLabelTest extends TestCase
{
    use RefreshDatabase;

    protected Branch $b1;
    protected User $owner;
    protected User $manager;
    protected User $cashier;
    protected Product $phone;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->seed(PermissionSeeder::class);
        $roles = Role::pluck('id', 'slug');
        $this->b1 = Branch::create(['code' => 'B01', 'name' => 'Main']);
        $this->owner = User::create(['name' => 'Owner', 'username' => 'owner', 'password' => 'secret123', 'role_id' => $roles['owner'], 'branch_id' => $this->b1->id]);
        $this->manager = User::create(['name' => 'Manager', 'username' => 'boss', 'password' => 'boss12345', 'role_id' => $roles['branch_manager'], 'branch_id' => $this->b1->id]);
        $this->cashier = User::create(['name' => 'Cash1', 'username' => 'c1', 'password' => 'secret123', 'role_id' => $roles['cashier'], 'branch_id' => $this->b1->id]);
        $this->phone = Product::create(['name' => 'Galaxy A55', 'sale_price' => 120, 'tracks_imei' => true]);

        // a dual-SIM device with its own IMEI1 / IMEI2 (no serial)
        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/purchases', ['supplier_id' => Supplier::create(['name' => 'Supplier'])->id, 'branch_id' => $this->b1->id, 'paid_amount' => 0, 'items' => [
            ['product_id' => $this->phone->id, 'quantity' => 1, 'unit_cost' => 90, 'imeis' => ['356000000000011'], 'imeis2' => ['356000000000037']],
        ]])->assertCreated();

        Sanctum::actingAs($this->cashier);
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 100])->assertSuccessful();
    }

    /** Buy a used device (paid by KNET, so no drawer cash is needed). */
    protected function buyUsed(array $numbers, string $key): array
    {
        Sanctum::actingAs($this->manager);

        return $this->post('/api/v1/used-devices', ['name' => 'iPhone 8 64GB', 'cost' => 50, 'sale_price' => 80, 'seller_name' => 'Fahad', 'payment_method' => 'knet'] + $numbers,
            ['Accept' => 'application/json', 'Idempotency-Key' => $key])->assertCreated()->json('data');
    }

    protected function sell(int $productId, string $code): array
    {
        Sanctum::actingAs($this->cashier);

        return $this->postJson('/api/v1/sales', ['send_whatsapp' => false, 'items' => [['product_id' => $productId, 'imeis' => [$code], 'warranty_days' => 30]],
            'payments' => [['method' => 'cash', 'amount' => 1000]]])->assertCreated()->json('data.invoice');
    }

    public function test_serial_only_used_device_prints_its_serial_once_on_thermal_a4_and_public_invoice(): void
    {
        $used = $this->buyUsed(['serial' => ' abc123 '], 'sl-1');
        // stored with imei = serial: the device number used to scan / search
        $device = ProductImei::findOrFail($used['imei']['id']);
        $this->assertSame('ABC123', $device->imei);
        $this->assertSame('ABC123', $device->serial);

        $sale = $this->sell($used['product_id'], 'ABC123');
        $this->assertSame('sold', $device->fresh()->status);

        foreach (['80mm', 'a4'] as $format) {
            $doc = $this->get("/api/v1/sales/{$sale['id']}/print?format={$format}")->assertOk()->getContent();
            $this->assertSame(1, substr_count($doc, 'S/N ABC123'), "$format: the serial is printed once");
            $this->assertStringNotContainsString('IMEI1 ABC123', $doc, $format);
            $this->assertStringNotContainsString('IMEI1', $doc, $format);
            $this->assertSame(1, substr_count($doc, 'ABC123'), "$format: no duplicate of the number");
        }

        // the public link (WhatsApp) renders the same document
        $token = SaleInvoice::findOrFail($sale['id'])->public_token;
        $page = $this->get("/i/{$token}?f=80mm")->assertOk()->getContent();
        $this->assertSame(1, substr_count($page, 'S/N ABC123'));
        $this->assertStringNotContainsString('IMEI1', $page);
    }

    public function test_dual_number_devices_keep_imei1_imei2_and_serial_labels(): void
    {
        // a new device: IMEI1 + IMEI2
        $sale = $this->sell($this->phone->id, '356000000000011');
        $doc = $this->get("/api/v1/sales/{$sale['id']}/print?format=80mm")->assertOk()->getContent();
        $this->assertStringContainsString('IMEI1 356000000000011', $doc);
        $this->assertStringContainsString('IMEI2 356000000000037', $doc);
        $this->assertStringNotContainsString('S/N', $doc);

        // a used device with an IMEI1 and a different serial: both labels stay
        $used = $this->buyUsed(['imei' => '359000000000016', 'imei2' => '359000000000024', 'serial' => 'F2LXK0QJHG7F'], 'sl-2');
        $sale = $this->sell($used['product_id'], '359000000000016');
        foreach (['80mm', 'a4'] as $format) {
            $doc = $this->get("/api/v1/sales/{$sale['id']}/print?format={$format}")->assertOk()->getContent();
            $this->assertStringContainsString('IMEI1 359000000000016', $doc, $format);
            $this->assertStringContainsString('IMEI2 359000000000024', $doc, $format);
            $this->assertSame(1, substr_count($doc, 'S/N F2LXK0QJHG7F'), $format);
        }
    }

    public function test_printable_label_of_a_serial_only_device_is_labelled_sn_once_and_barcode_keeps_the_code(): void
    {
        $this->buyUsed(['serial' => 'ABC123'], 'sl-3');
        Sanctum::actingAs($this->owner);

        $html = $this->get('/api/v1/imeis/labels?size=50x30&imei=ABC123')->assertOk()->getContent();
        $this->assertStringContainsString('<small>S/N</small>ABC123', $html);
        $this->assertStringNotContainsString('<small>IMEI1</small>', $html);
        $this->assertStringNotContainsString('<div class="sn">', $html);
        // the barcode still encodes the scan code (imei column); the human-readable number is printed once
        $this->assertStringContainsString('<desc>ABC123</desc>', $html);
        $this->assertSame(1, substr_count(preg_replace('#<svg.*?</svg>#s', '', $html), 'ABC123'), 'human-readable number once');

        // a device with its own IMEI1 keeps IMEI1 / IMEI2
        $html = $this->get('/api/v1/imeis/labels?size=a4&imei=356000000000011')->assertOk()->getContent();
        $this->assertStringContainsString('<small>IMEI1</small>356000000000011', $html);
        $this->assertStringContainsString('<small>IMEI2</small>356000000000037', $html);
    }

    public function test_repair_ticket_with_the_same_number_as_imei1_and_serial_prints_it_once(): void
    {
        Sanctum::actingAs($this->owner);
        $t = $this->post('/api/v1/repairs', [
            'customer_name' => 'Ali', 'customer_phone' => '99887766', 'device_type' => 'phone', 'device_model' => 'iPad 9',
            'imei' => 'dmpxk123', 'serial' => 'DMPXK123', 'issue' => 'Battery', 'labor' => 5,
        ], ['Accept' => 'application/json', 'Idempotency-Key' => 'rep-1'])->assertCreated()->json('data');

        $html = $this->get("/api/v1/repairs/{$t['id']}/print")->assertOk()->getContent();
        $this->assertStringNotContainsString('<span>IMEI1</span>', $html);
        $this->assertSame(1, substr_count(strtoupper($html), 'DMPXK123'));

        $token = RepairTicket::findOrFail($t['id'])->public_token;
        $page = $this->get("/r/{$token}")->assertOk()->getContent();
        $this->assertSame(1, substr_count(strtoupper($page), 'DMPXK123'));

        // delivered → the repair invoice (thermal + A4) shows the device once, as S/N
        $this->postJson("/api/v1/repairs/{$t['id']}/status", ['status' => 'in_repair'])->assertOk();
        $this->postJson("/api/v1/repairs/{$t['id']}/status", ['status' => 'ready'])->assertOk();
        Sanctum::actingAs($this->cashier);
        $this->postJson("/api/v1/repairs/{$t['id']}/deliver", ['payments' => [['method' => 'cash', 'amount' => 5]]], ['Idempotency-Key' => 'rep-deliver-1'])->assertOk();
        $invoice = SaleInvoice::where('repair_ticket_id', $t['id'])->firstOrFail();
        Sanctum::actingAs($this->owner);
        foreach (['80mm', 'a4'] as $format) {
            $doc = $this->get("/api/v1/sales/{$invoice->id}/print?format={$format}")->assertOk()->getContent();
            $this->assertSame(1, substr_count($doc, 'S/N DMPXK123'), $format);
            $this->assertStringNotContainsString('IMEI1', $doc, $format);
        }
    }
}
