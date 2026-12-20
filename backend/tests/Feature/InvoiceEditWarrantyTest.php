<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Product;
use App\Models\Role;
use App\Models\SaleInvoice;
use App\Models\SaleItem;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Editing an invoice (PUT /sales/{id}) keeps the warranty chosen at sale — days, end date and terms —
 * on the lines that stay (used devices, serial-only devices, spare parts, other products)
 * unless the request sends new values for them; the receipt and the warranty lookup still show the terms.
 */
class InvoiceEditWarrantyTest extends TestCase
{
    use RefreshDatabase;

    protected Branch $b1;
    protected User $owner;
    protected User $cashier;
    protected Product $usedPhone;
    protected Product $usedTablet;
    protected Product $screen;
    protected Product $charger;
    protected Product $cable;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfDay()->addHours(10));
        $this->seed(PermissionSeeder::class);
        $roles = Role::pluck('id', 'slug');
        $this->b1 = Branch::create(['code' => 'B01', 'name' => 'Main']);
        $this->owner = User::create(['name' => 'Owner', 'username' => 'owner', 'password' => 'secret123', 'role_id' => $roles['owner'], 'branch_id' => $this->b1->id]);
        $this->cashier = User::create(['name' => 'Cash1', 'username' => 'c1', 'password' => 'secret123', 'role_id' => $roles['cashier'], 'branch_id' => $this->b1->id]);

        $this->screen = Product::create(['name' => 'شاشة iPhone 13', 'sale_price' => 40, 'is_spare_part' => true, 'part_grade' => 'original']);
        $this->charger = Product::create(['name' => 'Charger', 'sale_price' => 5]);
        $this->cable = Product::create(['name' => 'Cable', 'sale_price' => 3]);

        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 100])->assertSuccessful();
        $this->postJson('/api/v1/purchases', ['supplier_id' => Supplier::create(['name' => 'Parts Co'])->id, 'branch_id' => $this->b1->id, 'paid_amount' => 0, 'items' => [
            ['product_id' => $this->screen->id, 'quantity' => 5, 'unit_cost' => 25],
            ['product_id' => $this->charger->id, 'quantity' => 10, 'unit_cost' => 2],
            ['product_id' => $this->cable->id, 'quantity' => 10, 'unit_cost' => 1],
        ]])->assertCreated();

        // used devices: one with IMEI1 + IMEI2, one serial-only (stored with imei = serial)
        $buy = fn (array $p, string $key) => $this->post('/api/v1/used-devices', $p + ['cost' => 100, 'sale_price' => 150, 'seller_name' => 'Fahad', 'payment_method' => 'knet'],
            ['Accept' => 'application/json', 'Idempotency-Key' => $key])->assertCreated()->json('data');
        $this->usedPhone = Product::findOrFail($buy(['name' => 'iPhone 13 128GB', 'imei' => '359000000000016', 'imei2' => '359000000000024'], 'u1')['product_id']);
        $this->usedTablet = Product::findOrFail($buy(['name' => 'iPad 9', 'serial' => 'DMPXK1234567'], 'u2')['product_id']);
    }

    /** POS sale: used phone 30 days + terms, serial-only tablet 7 days, the spare part twice (with / without warranty), a charger. */
    protected function sell(): SaleInvoice
    {
        Sanctum::actingAs($this->owner);
        $id = $this->postJson('/api/v1/sales', ['send_whatsapp' => false, 'items' => [
            ['product_id' => $this->usedPhone->id, 'imeis' => ['359000000000016'], 'warranty_days' => 30, 'warranty_terms' => 'Used phone: no liquids or breakage'],
            ['product_id' => $this->usedTablet->id, 'imeis' => ['DMPXK1234567'], 'warranty_days' => 7],
            ['product_id' => $this->screen->id, 'quantity' => 1, 'warranty_days' => 14, 'warranty_terms' => 'Screen: excludes physical damage'],
            ['product_id' => $this->screen->id, 'quantity' => 1],
            ['product_id' => $this->charger->id, 'quantity' => 2],
        ], 'payments' => [['method' => 'cash', 'amount' => 400]]])->assertCreated()->json('data.invoice.id');

        return SaleInvoice::findOrFail($id);
    }

    /** sale line → [days, until, terms] */
    protected function warranty(SaleInvoice $invoice): array
    {
        return $invoice->items()->orderBy('id')->get()->map(fn (SaleItem $i) => [
            'product_id' => $i->product_id, 'days' => $i->warranty_days, 'until' => $i->warranty_until?->toDateString(), 'terms' => $i->warranty_terms,
        ])->all();
    }

    public function test_edit_without_warranty_fields_keeps_days_end_date_and_terms(): void
    {
        $invoice = $this->sell();
        $sold = $this->warranty($invoice);
        $soldOn = now()->toDateString();
        $this->assertSame([30, now()->addDays(30)->toDateString(), 'Used phone: no liquids or breakage'], [$sold[0]['days'], $sold[0]['until'], $sold[0]['terms']]);
        $this->assertSame([7, now()->addDays(7)->toDateString(), null], [$sold[1]['days'], $sold[1]['until'], $sold[1]['terms']]);
        $this->assertSame([14, now()->addDays(14)->toDateString(), 'Screen: excludes physical damage'], [$sold[2]['days'], $sold[2]['until'], $sold[2]['terms']]);
        $this->assertSame([null, null, null], [$sold[3]['days'], $sold[3]['until'], $sold[3]['terms']]);

        // a cashier cannot edit (sensitive permission)
        Sanctum::actingAs($this->cashier);
        $this->putJson("/api/v1/sales/{$invoice->id}", ['edit_reason' => 'x', 'items' => [['product_id' => $this->charger->id]], 'payments' => []])->assertForbidden();

        // days later: new prices, one more charger and a new line — no warranty field sent
        $this->travel(3)->days();
        Sanctum::actingAs($this->owner);
        $this->putJson("/api/v1/sales/{$invoice->id}", ['edit_reason' => 'price fix', 'items' => [
            ['product_id' => $this->usedPhone->id, 'imeis' => ['359000000000016'], 'unit_price' => 145],
            ['product_id' => $this->usedTablet->id, 'imeis' => ['DMPXK1234567']],
            ['product_id' => $this->screen->id, 'quantity' => 1, 'unit_price' => 38],
            ['product_id' => $this->screen->id, 'quantity' => 1],
            ['product_id' => $this->charger->id, 'quantity' => 3],
            ['product_id' => $this->cable->id, 'quantity' => 1],
        ], 'payments' => [['method' => 'cash', 'amount' => 391]]])->assertOk()->assertJsonPath('data.total', 391);

        $invoice->refresh();
        $after = $this->warranty($invoice);
        $this->assertCount(6, $after);
        $this->assertSame(array_slice($sold, 0, 5), array_slice($after, 0, 5)); // same days, end dates (not re-dated) and terms
        $this->assertSame(['product_id' => $this->cable->id, 'days' => null, 'until' => null, 'terms' => null], $after[5]); // new line: as sent
        $this->assertSame($soldOn, $invoice->created_at->toDateString());
        $this->assertEquals(145, $invoice->items()->orderBy('id')->first()->unit_price);

        // the receipt (80mm and A4) still prints the terms and the end dates
        foreach (['80mm', 'a4'] as $format) {
            $doc = $this->get("/api/v1/sales/{$invoice->id}/print?format={$format}")->assertOk()->getContent();
            $this->assertStringContainsString('Used phone: no liquids or breakage', $doc);
            $this->assertStringContainsString('Screen: excludes physical damage', $doc);
            $this->assertStringContainsString($sold[0]['until'], $doc);
        }

        // the warranty lookup (IMEI2 suffix / serial suffix) still shows them
        $w = $this->getJson('/api/v1/warranty?q=0024')->assertOk()->json('data.0.warranty');
        $this->assertSame([30, $sold[0]['until'], 'Used phone: no liquids or breakage'], [$w['period'], $w['until'], $w['terms']]);
        $w = $this->getJson('/api/v1/warranty?q=4567')->assertOk()->json('data.0.warranty');
        $this->assertSame([7, $sold[1]['until'], null], [$w['period'], $w['until'], $w['terms']]);

        // the invoice details (read by the web edit dialog) carry the terms and the end date as a plain date
        $items = $this->getJson("/api/v1/sales/{$invoice->id}")->assertOk()->json('data.items');
        $this->assertSame([30, $sold[0]['until'], 'Used phone: no liquids or breakage'], [$items[0]['warranty_days'], $items[0]['warranty_until'], $items[0]['warranty_terms']]);
        $this->assertSame([14, $sold[2]['until'], 'Screen: excludes physical damage'], [$items[2]['warranty_days'], $items[2]['warranty_until'], $items[2]['warranty_terms']]);

        // the web edit sends each line's current warranty back (as EditSaleDialog does): nothing changes either
        $this->travel(2)->days();
        $this->putJson("/api/v1/sales/{$invoice->id}", ['edit_reason' => 'again', 'items' => array_map(fn (array $i) => [
            'product_id' => $i['product_id'], ...($i['imei'] ? ['imeis' => [$i['imei']['imei']]] : ['quantity' => $i['quantity']]),
            'unit_price' => $i['unit_price'], 'warranty_days' => $i['warranty_days'], 'warranty_terms' => $i['warranty_terms'],
        ], $items), 'payments' => [['method' => 'cash', 'amount' => 391]]])->assertOk();
        $this->assertSame($after, $this->warranty($invoice->fresh()));
    }

    public function test_edit_with_explicit_warranty_values_replaces_them(): void
    {
        $invoice = $this->sell();
        $sold = $this->warranty($invoice);
        $saleDay = now()->copy();

        $this->travel(4)->days();
        Sanctum::actingAs($this->owner);
        $this->putJson("/api/v1/sales/{$invoice->id}", ['edit_reason' => 'warranty fix', 'items' => [
            ['product_id' => $this->usedPhone->id, 'imeis' => ['359000000000024'], 'warranty_terms' => ''],    // scanned by IMEI2; terms cleared, days kept
            ['product_id' => $this->usedTablet->id, 'imeis' => ['DMPXK1234567'], 'warranty_days' => 60],      // new period: from the sale date
            ['product_id' => $this->screen->id, 'quantity' => 1, 'warranty_terms' => '  New screen terms  '], // new terms, days kept
            ['product_id' => $this->screen->id, 'quantity' => 1, 'warranty_days' => 0, 'warranty_terms' => 'ignored'], // explicitly none
            ['product_id' => $this->charger->id, 'quantity' => 2, 'warranty_days' => 10, 'warranty_terms' => 'Charger terms'],
        ], 'payments' => [['method' => 'cash', 'amount' => 400]]])->assertOk();

        $after = $this->warranty($invoice->fresh());
        $this->assertSame([30, $sold[0]['until'], null], [$after[0]['days'], $after[0]['until'], $after[0]['terms']]);
        $this->assertSame([60, $saleDay->copy()->addDays(60)->toDateString(), null], [$after[1]['days'], $after[1]['until'], $after[1]['terms']]);
        $this->assertSame([14, $sold[2]['until'], 'New screen terms'], [$after[2]['days'], $after[2]['until'], $after[2]['terms']]);
        $this->assertSame([0, null, null], [$after[3]['days'], $after[3]['until'], $after[3]['terms']]);
        $this->assertSame([10, $saleDay->copy()->addDays(10)->toDateString(), 'Charger terms'], [$after[4]['days'], $after[4]['until'], $after[4]['terms']]);

        $doc = $this->get("/api/v1/sales/{$invoice->id}/print?format=a4")->assertOk()->getContent();
        $this->assertStringNotContainsString('Used phone: no liquids or breakage', $doc);
        $this->assertStringNotContainsString('Screen: excludes physical damage', $doc);
        $this->assertStringContainsString('New screen terms', $doc);
        $this->assertStringContainsString('Charger terms', $doc);

        // explicitly empty days on a kept line: back to the product's default warranty (as at checkout)
        $this->putJson("/api/v1/sales/{$invoice->id}", ['edit_reason' => 'no store warranty', 'items' => [
            ['product_id' => $this->charger->id, 'quantity' => 2, 'warranty_days' => null],
        ], 'payments' => [['method' => 'cash', 'amount' => 10]]])->assertOk();
        $this->assertSame([['product_id' => $this->charger->id, 'days' => null, 'until' => null, 'terms' => null]], $this->warranty($invoice->fresh()));
    }
}
