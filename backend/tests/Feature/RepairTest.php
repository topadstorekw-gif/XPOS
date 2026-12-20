<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Product;
use App\Models\RepairScrap;
use App\Models\RepairTicket;
use App\Models\Role;
use App\Models\SaleInvoice;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** قسم الصيانة وقطع الغيار: reservation, consumption, scrap, quote link, delivery invoice, warranty, reports, RBAC & branch isolation. */
class RepairTest extends TestCase
{
    use RefreshDatabase;

    protected Branch $b1;
    protected Branch $b2;
    protected User $owner;
    protected User $manager;
    protected User $cashier;
    protected User $tech;
    protected User $other;
    protected Product $screen;
    protected Product $battery;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->seed(PermissionSeeder::class);
        $roles = Role::pluck('id', 'slug');
        $this->b1 = Branch::create(['code' => 'B01', 'name' => 'Main']);
        $this->b2 = Branch::create(['code' => 'B02', 'name' => 'Hawally']);
        $this->owner = User::create(['name' => 'Owner', 'username' => 'owner', 'password' => 'secret123', 'role_id' => $roles['owner'], 'branch_id' => $this->b1->id]);
        $this->manager = User::create(['name' => 'Manager', 'username' => 'boss', 'password' => 'boss12345', 'role_id' => $roles['branch_manager'], 'branch_id' => $this->b1->id]);
        $this->cashier = User::create(['name' => 'Cash1', 'username' => 'c1', 'password' => 'secret123', 'role_id' => $roles['cashier'], 'branch_id' => $this->b1->id]);
        $this->tech = User::create(['name' => 'Tech1', 'username' => 't1', 'password' => 'secret123', 'role_id' => $roles['technician'], 'branch_id' => $this->b1->id]);
        $this->other = User::create(['name' => 'BM2', 'username' => 'bm2', 'password' => 'other1234', 'role_id' => $roles['branch_manager'], 'branch_id' => $this->b2->id]);

        $this->screen = Product::create(['name' => 'شاشة iPhone 13', 'name_en' => 'iPhone 13 screen', 'sale_price' => 40, 'technician_price' => 32,
            'is_spare_part' => true, 'compatible_models' => 'iPhone 13, iPhone 13 Pro', 'part_grade' => 'original']);
        $this->battery = Product::create(['name' => 'بطارية A55', 'sale_price' => 12, 'is_spare_part' => true, 'part_grade' => 'aftermarket', 'sellable_in_pos' => false]);

        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/purchases', ['supplier_id' => Supplier::create(['name' => 'Parts Co'])->id, 'branch_id' => $this->b1->id, 'paid_amount' => 0, 'items' => [
            ['product_id' => $this->screen->id, 'quantity' => 3, 'unit_cost' => 25],
            ['product_id' => $this->battery->id, 'quantity' => 5, 'unit_cost' => 4],
        ]])->assertCreated();

        Sanctum::actingAs($this->cashier);
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 50])->assertSuccessful();
    }

    protected function stock(Product $p): BranchStock
    {
        return BranchStock::where('branch_id', $this->b1->id)->where('product_id', $p->id)->firstOrFail();
    }

    protected function openTicket(array $extra = []): array
    {
        Sanctum::actingAs($this->cashier);

        return $this->post('/api/v1/repairs', [
            'customer_name' => 'Ali', 'customer_phone' => '99887766', 'device_type' => 'phone', 'device_model' => 'iPhone 13',
            'imei' => '356111111111111', 'issue' => 'Broken screen', 'checklist' => ['screen' => 'fault', 'touch' => 'fault', 'battery' => 'ok', 'bogus' => 'ok'],
            'technician_id' => null, 'labor' => 15, 'deposit' => 10, 'deposit_method' => 'cash',
            'photos' => [UploadedFile::fake()->image('front.jpg')],
        ] + $extra, ['Accept' => 'application/json', 'Idempotency-Key' => 'open-'.uniqid()])->assertCreated()->json('data');
    }

    public function test_full_repair_flow_reserves_consumes_and_delivers_one_invoice(): void
    {
        $t = $this->openTicket();
        $this->assertSame('received', $t['status']);
        $this->assertSame(10.0, (float) $t['totals']['deposit']);
        $this->assertCount(1, $t['photo_urls']);
        $ticket = RepairTicket::findOrFail($t['id']);
        $this->assertSame(['screen' => 'fault', 'touch' => 'fault', 'battery' => 'ok'], $ticket->checklist);
        $this->assertSame(10.0, (float) Payment::where('repair_ticket_id', $ticket->id)->sum('amount'));

        // technician takes the ticket and reserves a part: the POS can no longer sell it
        Sanctum::actingAs($this->tech);
        $this->putJson("/api/v1/repairs/{$ticket->id}", ['technician_id' => $this->tech->id, 'diagnosis' => 'Screen + touch IC'])->assertOk();
        $this->postJson("/api/v1/repairs/{$ticket->id}/parts", ['product_id' => $this->screen->id, 'quantity' => 1])->assertOk()
            ->assertJsonPath('data.parts.0.status', 'reserved')->assertJsonPath('data.parts.0.unit_price', 40);
        $this->assertSame(1.0, $this->stock($this->screen)->reserved_quantity);
        $this->assertSame(3.0, $this->stock($this->screen)->quantity);
        // price edit needs repairs.price (sensitive)
        $part = $ticket->parts()->first();
        $this->putJson("/api/v1/repairs/{$ticket->id}/parts/{$part->id}", ['unit_price' => 35])->assertForbidden();
        $this->postJson("/api/v1/repairs/{$ticket->id}/parts", ['product_id' => $this->screen->id, 'quantity' => 1, 'unit_price' => 30])->assertForbidden();

        Sanctum::actingAs($this->cashier);
        $this->postJson('/api/v1/sales', ['send_whatsapp' => false, 'items' => [['product_id' => $this->screen->id, 'quantity' => 3]], 'payments' => [['method' => 'cash', 'amount' => 120]]])
            ->assertStatus(422)->assertJsonPath('error_code', 'insufficient_stock');
        $this->getJson("/api/v1/products?pos=1&search=iPhone 13")->assertOk()->assertJsonPath('data.0.available', 2)->assertJsonPath('data.0.reserved', 1);

        // quote → link + WhatsApp text; the customer approves from the link (no login)
        Sanctum::actingAs($this->manager);
        $q = $this->postJson("/api/v1/repairs/{$ticket->id}/quote")->assertOk()->json('data');
        $this->assertStringStartsWith('https://wa.me/99887766?text=', $q['whatsapp_url']);
        $this->assertStringContainsString($ticket->number, $q['message']);
        $this->assertStringContainsString('55.000', $q['message']); // 40 part + 15 labor
        $this->assertSame('awaiting_approval', $ticket->fresh()->status);
        $path = parse_url($q['url'], PHP_URL_PATH);
        $page = $this->get($path)->assertOk()->getContent();
        $this->assertStringContainsString('Broken screen', $page);
        $this->assertStringNotContainsString('25.000', $page); // never the cost
        $this->post($path, ['decision' => 'approve'])->assertRedirect();
        $this->assertSame('in_repair', $ticket->fresh()->status);
        $this->assertSame('link', $ticket->fresh()->approved_via);
        $this->post($path, ['decision' => 'reject'])->assertRedirect(); // too late: nothing changes
        $this->assertSame('approved', $ticket->fresh()->customer_decision);

        // discount needs repairs.price; repair done → parts consumed (stock out at average cost)
        $this->putJson("/api/v1/repairs/{$ticket->id}", ['discount' => 5])->assertOk();
        Sanctum::actingAs($this->tech);
        $this->putJson("/api/v1/repairs/{$ticket->id}", ['discount' => 0])->assertForbidden();
        $this->postJson("/api/v1/repairs/{$ticket->id}/status", ['status' => 'delivered'])->assertStatus(422);
        $this->postJson("/api/v1/repairs/{$ticket->id}/status", ['status' => 'ready'])->assertOk()->assertJsonPath('data.parts.0.status', 'consumed');
        $this->assertSame(0.0, $this->stock($this->screen)->reserved_quantity);
        $this->assertSame(2.0, $this->stock($this->screen)->quantity);
        $this->assertSame(1, StockMovement::where('type', 'repair')->where('product_id', $this->screen->id)->count());
        $this->postJson("/api/v1/repairs/{$ticket->id}/parts", ['product_id' => $this->battery->id])->assertStatus(409)->assertJsonPath('error_code', 'parts_locked');

        // delivery: one invoice — 40 + 15 − 5 = 50; deposit 10 + cash 40; warranty 30 days with terms
        Sanctum::actingAs($this->cashier);
        $key = ['Idempotency-Key' => 'deliver-1'];
        $body = ['payments' => [['method' => 'cash', 'amount' => 50]], 'warranty_days' => 30, 'warranty_terms' => 'Excludes breakage and liquids'];
        $d = $this->postJson("/api/v1/repairs/{$ticket->id}/deliver", $body, $key)->assertOk()->json('data');
        $this->postJson("/api/v1/repairs/{$ticket->id}/deliver", $body, $key)->assertOk()->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame(1, SaleInvoice::where('repair_ticket_id', $ticket->id)->count());
        $this->assertSame('delivered', $d['status']);
        $this->assertSame(10.0, (float) $d['change_due']);
        $invoice = SaleInvoice::where('repair_ticket_id', $ticket->id)->firstOrFail();
        $this->assertSame('repair', $invoice->source);
        $this->assertEquals([55.0, 15.0, 5.0, 50.0, 50.0, 0.0, 25.0], [$invoice->subtotal, $invoice->service_total, $invoice->discount, $invoice->total, $invoice->paid_amount, $invoice->due_amount, $invoice->cost_total]);
        $this->assertSame(50.0, (float) $invoice->payments()->sum('amount')); // deposit 10 + 40 at delivery
        $this->assertSame(1, $invoice->items()->count());
        $this->assertSame(30, $invoice->items()->first()->warranty_days);
        $this->assertSame(now()->addDays(30)->toDateString(), $ticket->fresh()->warranty_end->toDateString());
        $this->assertSame($this->cashier->id, $invoice->user_id);

        // shift: deposit counted once (now a sale payment), drawer = 50 + 50
        $summary = $this->getJson('/api/v1/cash-sessions/current')->assertOk()->json('data');
        $this->assertEquals(100.0, $summary['expected_cash']);

        // receipt shows the labor line, the device and the warranty terms
        $doc = $this->get("/api/v1/sales/{$invoice->id}/print?format=80mm")->assertOk()->getContent();
        $this->assertStringContainsString('فاتورة صيانة', $doc);
        $this->assertStringContainsString('أجور الصيانة', $doc);
        $this->assertStringContainsString('356111111111111', $doc);
        $this->assertStringContainsString('Excludes breakage and liquids', $doc);

        // repair invoices are managed from the repairs section only
        Sanctum::actingAs($this->owner);
        $this->deleteJson("/api/v1/sales/{$invoice->id}", ['reason' => 'x'])->assertStatus(409)->assertJsonPath('error_code', 'repair_invoice');

        // warranty lookup by IMEI suffix / phone finds the repair warranty
        $rows = $this->getJson('/api/v1/warranty?q=1111')->assertOk()->json('data');
        $repair = collect($rows)->firstWhere('kind', 'repair');
        $this->assertNotNull($repair);
        $this->assertTrue($repair['warranty']['active']);
        $this->assertSame('Excludes breakage and liquids', $repair['warranty']['terms']);
        $this->assertNotNull(collect($this->getJson('/api/v1/warranty?q=99887766')->json('data'))->firstWhere('kind', 'repair'));

        // reports: tickets, profit = 50 − 25, per technician; profit report includes the repair invoice
        $r = $this->getJson('/api/v1/reports/repairs?branch_id='.$this->b1->id)->assertOk()->json('data');
        $this->assertSame(1, $r['tickets']['tickets']);
        $this->assertEquals(50, $r['tickets']['revenue']);
        $this->assertEquals(15, $r['tickets']['labor']);
        $this->assertEquals(25, $r['tickets']['profit']);
        $this->assertSame('Tech1', $r['by_technician'][0]['name']);
        $this->assertSame(0, $this->getJson('/api/v1/reports/repairs?technician_id='.$this->manager->id)->json('data.tickets.tickets'));
        $this->assertEquals(25, $this->getJson('/api/v1/reports/profit?branch_id='.$this->b1->id)->json('data.totals.gross_profit'));

        $actions = ActivityLog::where('subject_type', $ticket->getMorphClass())->where('subject_id', $ticket->id)->pluck('action')->all();
        foreach (['repair.created', 'repair.part_reserved', 'repair.status', 'repair.customer_decision', 'repair.updated', 'repair.delivered'] as $a) {
            $this->assertContains($a, $actions);
        }
    }

    public function test_scrap_needs_approval_and_counts_in_the_ticket_profit(): void
    {
        $t = $this->openTicket(['deposit' => 0]);
        $ticket = RepairTicket::findOrFail($t['id']);
        Sanctum::actingAs($this->tech);
        $this->postJson("/api/v1/repairs/{$ticket->id}/parts", ['product_id' => $this->screen->id, 'quantity' => 2])->assertOk();
        $part = $ticket->parts()->first();

        // the technician breaks one screen: pending, still reserved
        $this->postJson("/api/v1/repairs/{$ticket->id}/parts/{$part->id}/scrap", ['quantity' => 1, 'reason' => 'Cracked while fitting'])->assertOk()
            ->assertJsonPath('data.scraps_pending', 1)->assertJsonPath('data.parts.0.quantity', 1);
        $this->assertSame(2.0, $this->stock($this->screen)->reserved_quantity);
        $scrap = RepairScrap::firstOrFail();
        $this->assertSame($this->tech->id, $scrap->user_id);
        $this->postJson("/api/v1/repairs/scraps/{$scrap->id}/decide", ['approve' => true])->assertForbidden();
        $this->postJson("/api/v1/repairs/{$ticket->id}/status", ['status' => 'in_repair'])->assertOk();
        $this->postJson("/api/v1/repairs/{$ticket->id}/status", ['status' => 'ready'])->assertStatus(409)->assertJsonPath('error_code', 'scrap_pending');

        // the branch manager approves: stock out (repair_scrap), out of the reservation
        Sanctum::actingAs($this->manager);
        $this->postJson("/api/v1/repairs/scraps/{$scrap->id}/decide", ['approve' => true])->assertOk();
        $this->assertSame(1.0, $this->stock($this->screen)->reserved_quantity);
        $this->assertSame(2.0, $this->stock($this->screen)->quantity);
        $this->assertSame(1, StockMovement::where('type', 'repair_scrap')->count());
        $this->postJson("/api/v1/repairs/scraps/{$scrap->id}/decide", ['approve' => false])->assertStatus(409);
        $this->assertSame(1, $this->getJson('/api/v1/repairs/scraps?status=approved')->json('meta.total'));

        // a rejected scrap goes back to the ticket
        $this->postJson("/api/v1/repairs/{$ticket->id}/parts/{$part->id}/scrap", ['quantity' => 1, 'reason' => 'test'], ['Idempotency-Key' => 's2'])->assertOk();
        $this->assertSame('approved', RepairScrap::latest('id')->first()->status); // manager: auto-approved
        $this->assertSame('scrapped', $part->fresh()->status);
        $this->assertSame(0.0, $this->stock($this->screen)->reserved_quantity);

        // profit = labor 15 + parts 0 − (scrap 2 × 25)
        $show = $this->getJson("/api/v1/repairs/{$ticket->id}")->assertOk()->json('data');
        $this->assertEquals(50, $show['totals']['scrap_cost']);
        $this->assertEquals(-35, $show['totals']['profit']);
        Sanctum::actingAs($this->cashier);
        $this->assertArrayNotHasKey('profit', $this->getJson("/api/v1/repairs/{$ticket->id}")->json('data.totals'));
    }

    public function test_cancel_releases_reservation_returns_consumed_parts_and_refunds_deposit(): void
    {
        $t = $this->openTicket();
        $ticket = RepairTicket::findOrFail($t['id']);
        Sanctum::actingAs($this->manager);
        $this->postJson("/api/v1/repairs/{$ticket->id}/parts", ['product_id' => $this->screen->id])->assertOk();
        $this->postJson("/api/v1/repairs/{$ticket->id}/status", ['status' => 'in_repair'])->assertOk();
        $this->postJson("/api/v1/repairs/{$ticket->id}/status", ['status' => 'ready'])->assertOk();
        $this->postJson("/api/v1/repairs/{$ticket->id}/status", ['status' => 'in_repair'])->assertOk(); // reopen
        $this->postJson("/api/v1/repairs/{$ticket->id}/parts", ['product_id' => $this->battery->id, 'quantity' => 2])->assertOk();
        $this->assertSame(2.0, $this->stock($this->screen)->quantity);
        $this->assertSame(2.0, $this->stock($this->battery)->reserved_quantity);

        // the cashier cannot cancel (sensitive)
        Sanctum::actingAs($this->cashier);
        $this->postJson("/api/v1/repairs/{$ticket->id}/cancel", ['reason' => 'Customer refused'])->assertForbidden();

        Sanctum::actingAs($this->manager);
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 0])->assertSuccessful();
        $this->postJson("/api/v1/repairs/{$ticket->id}/cancel", ['reason' => 'Customer refused'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(3.0, $this->stock($this->screen)->quantity);           // consumed → back to stock
        $this->assertSame(0.0, $this->stock($this->battery)->reserved_quantity); // reserved → released
        $this->assertSame(0.0, (float) Payment::where('repair_ticket_id', $ticket->id)->sum('amount')); // deposit refunded
        $this->assertSame(-10.0, (float) Payment::where('repair_ticket_id', $ticket->id)->where('amount', '<', 0)->sum('amount'));
        $this->postJson("/api/v1/repairs/{$ticket->id}/parts", ['product_id' => $this->screen->id])->assertStatus(409)->assertJsonPath('error_code', 'ticket_closed');
    }

    public function test_rbac_branch_isolation_and_pricing_rules(): void
    {
        $t = $this->openTicket(['deposit' => 0]);
        $ticket = RepairTicket::findOrFail($t['id']);

        // another branch cannot see or touch the ticket
        Sanctum::actingAs($this->other);
        $this->getJson("/api/v1/repairs/{$ticket->id}")->assertForbidden();
        $this->assertSame(0, $this->getJson('/api/v1/repairs')->json('meta.total'));
        $this->postJson("/api/v1/repairs/{$ticket->id}/parts", ['product_id' => $this->screen->id])->assertForbidden();

        // the cashier opens / delivers but does not reserve parts
        Sanctum::actingAs($this->cashier);
        $this->postJson("/api/v1/repairs/{$ticket->id}/parts", ['product_id' => $this->screen->id])->assertForbidden();
        $this->assertSame(1, $this->getJson('/api/v1/repairs?status=open')->json('meta.counts.open'));
        $meta = $this->getJson('/api/v1/repairs/meta')->assertOk()->json('data');
        $this->assertContains('Tech1', array_column($meta['technicians'], 'name'));
        $this->assertNotContains('Cash1', array_column($meta['technicians'], 'name'));

        // a part kept for repairs is not sold at the POS; the technician price is a tier (no override)
        $this->postJson('/api/v1/sales', ['send_whatsapp' => false, 'items' => [['product_id' => $this->battery->id]], 'payments' => [['method' => 'cash', 'amount' => 12]]])
            ->assertStatus(422)->assertJsonPath('error_code', 'not_sellable_in_pos');
        $this->assertSame(0, $this->getJson('/api/v1/products?pos=1&spare_part=1&search=A55')->json('meta.total'));
        $this->assertSame(1, $this->getJson('/api/v1/products?repair=1&search=A55')->json('meta.total'));
        $this->assertSame(1, $this->getJson('/api/v1/products?spare_part=1&search=13 Pro')->json('meta.total')); // compatible models
        $sale = $this->postJson('/api/v1/sales', ['send_whatsapp' => false, 'items' => [['product_id' => $this->screen->id, 'unit_price' => 32, 'warranty_days' => 14, 'warranty_terms' => 'No liquids']],
            'payments' => [['method' => 'cash', 'amount' => 32]]])->assertCreated()->json('data.invoice');
        $this->assertSame('No liquids', SaleInvoice::find($sale['id'])->items()->first()->warranty_terms);
        $this->getJson('/api/v1/reports/repairs')->assertForbidden(); // cashier: no reports.profit

        // below cost on a ticket needs a manager approval (same flow as the POS)
        Sanctum::actingAs($this->tech);
        $this->postJson("/api/v1/repairs/{$ticket->id}/parts", ['product_id' => $this->screen->id])->assertOk();
        $part = $ticket->parts()->first();
        $techRole = Role::where('slug', 'technician')->first();
        $techRole->permissions()->syncWithoutDetaching(\App\Models\Permission::where('key', 'repairs.price')->pluck('id'));
        Sanctum::actingAs($this->tech->fresh());
        $this->putJson("/api/v1/repairs/{$ticket->id}/parts/{$part->id}", ['unit_price' => 20])->assertStatus(403)->assertJsonPath('error_code', 'manager_override_required');
        $token = $this->postJson('/api/v1/auth/manager-override', ['username' => 'boss', 'password' => 'boss12345', 'reason' => 'Loyal customer'])->json('data.token');
        $this->assertNotNull($token);
        $this->putJson("/api/v1/repairs/{$ticket->id}/parts/{$part->id}", ['unit_price' => 20, 'override_token' => $token])->assertOk()->assertJsonPath('data.parts.0.unit_price', 20);
        $this->putJson("/api/v1/repairs/{$ticket->id}/parts/{$part->id}", ['unit_price' => 19, 'override_token' => $token])->assertStatus(403); // one-time

        // spare-part sales show in the repairs report
        Sanctum::actingAs($this->owner);
        $r = $this->getJson('/api/v1/reports/repairs?branch_id='.$this->b1->id)->assertOk()->json('data');
        $this->assertEquals(32, $r['parts_sales']['sales']);
        $this->assertEquals(7, $r['parts_sales']['profit']);
        $this->assertSame(1, $r['open']['received']);
    }

    public function test_quote_and_public_page_in_english(): void
    {
        $t = $this->openTicket();
        Sanctum::actingAs($this->manager);
        $q = $this->postJson("/api/v1/repairs/{$t['id']}/quote", ['lang' => 'en'])->assertOk()->json('data');
        $this->assertStringContainsString('Repair quote', $q['message']);
        $this->assertStringEndsWith('?lang=en', $q['url']);
        $html = $this->get(parse_url($q['url'], PHP_URL_PATH).'?lang=en')->assertOk()->getContent();
        $this->assertStringContainsString('dir="ltr"', $html);
        $this->assertStringContainsString('Approve the repair', $html);
        $this->get('/api/v1/repairs/'.$t['id'].'/print', ['Accept-Language' => 'en'])->assertOk()->assertSee('Repair intake receipt');
    }
}
