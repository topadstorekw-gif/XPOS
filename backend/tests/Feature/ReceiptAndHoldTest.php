<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\HeldOrder;
use App\Models\Product;
use App\Models\Role;
use App\Models\SaleInvoice;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WhatsappMessage;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReceiptAndHoldTest extends TestCase
{
    use RefreshDatabase;

    protected Branch $b1;
    protected Branch $b2;
    protected User $owner;
    protected User $cashier;
    protected User $cashier2;
    protected User $other;
    protected Product $charger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $roles = Role::pluck('id', 'slug');
        $this->b1 = Branch::create(['code' => 'B01', 'name' => 'Main']);
        $this->b2 = Branch::create(['code' => 'B02', 'name' => 'Hawally']);
        $this->owner = User::create(['name' => 'Owner', 'username' => 'owner', 'password' => 'secret123', 'role_id' => $roles['owner'], 'branch_id' => $this->b1->id]);
        $this->cashier = User::create(['name' => 'C1', 'username' => 'c1', 'password' => 'secret123', 'role_id' => $roles['cashier'], 'branch_id' => $this->b1->id]);
        $this->cashier2 = User::create(['name' => 'C2', 'username' => 'c2', 'password' => 'secret123', 'role_id' => $roles['cashier'], 'branch_id' => $this->b1->id]);
        $this->other = User::create(['name' => 'C3', 'username' => 'c3', 'password' => 'secret123', 'role_id' => $roles['cashier'], 'branch_id' => $this->b2->id]);
        $this->charger = Product::create(['name' => 'Charger', 'barcode' => 'C1', 'sale_price' => 5]);

        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/purchases', ['supplier_id' => Supplier::create(['name' => 'S'])->id, 'branch_id' => $this->b1->id, 'paid_amount' => 0,
            'items' => [['product_id' => $this->charger->id, 'quantity' => 10, 'unit_cost' => 2]]])->assertCreated();
    }

    protected function sale(): array
    {
        Sanctum::actingAs($this->cashier);
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 0]);

        return $this->postJson('/api/v1/sales', ['send_whatsapp' => false, 'order_type' => 'pickup',
            'items' => [['product_id' => $this->charger->id, 'quantity' => 2]], 'payments' => [['method' => 'cash', 'amount' => 10]]])
            ->assertCreated()->json('data');
    }

    public function test_invoice_prints_as_80mm_and_a4_html(): void
    {
        $id = $this->sale()['invoice']['id'];

        $r80 = $this->get("/api/v1/sales/{$id}/print?format=80mm")->assertOk();
        $this->assertStringContainsString('text/html', $r80->headers->get('Content-Type'));
        $this->assertStringContainsString('size: 80mm auto', $r80->getContent());
        $this->assertStringContainsString('استلام من الفرع', $r80->getContent());

        $a4 = $this->get("/api/v1/sales/{$id}/print?format=a4")->assertOk()->getContent();
        $this->assertStringContainsString('size: A4', $a4);
        $this->assertStringContainsString('فاتورة مبيعات', $a4);

        $this->getJson("/api/v1/sales/{$id}/print?format=pdf")->assertStatus(422);

        // A cashier cannot print another cashier's invoice
        Sanctum::actingAs($this->cashier2);
        $this->getJson("/api/v1/sales/{$id}/print?format=a4")->assertStatus(403);
    }

    public function test_whatsapp_link_carries_the_chosen_format_and_public_page_renders_it(): void
    {
        $id = $this->sale()['invoice']['id'];

        $this->postJson("/api/v1/sales/{$id}/whatsapp", ['phone' => '99998888', 'format' => '80mm'])->assertOk();
        $this->postJson("/api/v1/sales/{$id}/whatsapp", ['phone' => '99998888', 'format' => 'a4'])->assertOk();
        $this->postJson("/api/v1/sales/{$id}/whatsapp", ['format' => 'a4'])->assertStatus(422)->assertJsonPath('error_code', 'phone_required');

        $token = SaleInvoice::find($id)->public_token;
        $messages = WhatsappMessage::orderBy('id')->pluck('message');
        $this->assertStringContainsString("/i/{$token}?f=80mm", $messages[0]);
        $this->assertStringContainsString("/i/{$token}?f=a4", $messages[1]);

        $this->get("/i/{$token}?f=80mm")->assertOk()->assertSee('size: 80mm auto', false);
        $this->get("/i/{$token}?f=a4")->assertOk()->assertSee('size: A4', false);
        $this->get('/i/'.Str::uuid())->assertNotFound();
    }

    public function test_held_orders_are_shared_in_the_branch_and_resumed_once(): void
    {
        Sanctum::actingAs($this->cashier);
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 0]);
        $uuid = (string) Str::uuid();
        $payload = ['uuid' => $uuid, 'order_type' => 'delivery', 'delivery_address' => 'Salmiya', 'discount' => 1,
            'items' => [['product_id' => $this->charger->id, 'quantity' => 3]]];

        $created = $this->postJson('/api/v1/held-orders', $payload)->assertCreated()->json('data');
        $this->assertSame(14.0, (float) $created['total']);
        $this->assertNotNull($created['cash_session_id']);                       // bound to the current shift
        $this->assertSame(10.0, (float) $created['items'][0]['product']['quantity']); // branch stock for the cart

        // Offline re-sync with the same uuid is idempotent
        $this->postJson('/api/v1/held-orders', $payload)->assertCreated()->assertJsonPath('data.id', $created['id']);
        $this->assertSame(1, HeldOrder::count());

        // Another device / cashier of the same branch sees it; another branch does not
        Sanctum::actingAs($this->cashier2);
        $this->getJson('/api/v1/held-orders')->assertOk()->assertJsonCount(1, 'data');
        Sanctum::actingAs($this->other);
        $this->getJson('/api/v1/held-orders')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/held-orders/{$created['id']}/resume")->assertStatus(403);

        // Resume once only
        Sanctum::actingAs($this->cashier2);
        $this->postJson("/api/v1/held-orders/{$created['id']}/resume")->assertOk()->assertJsonPath('data.status', 'resumed');
        Sanctum::actingAs($this->cashier);
        $this->postJson("/api/v1/held-orders/{$created['id']}/resume")->assertStatus(409)->assertJsonPath('error_code', 'hold_unavailable');
        $this->getJson('/api/v1/held-orders')->assertJsonCount(0, 'data');
    }

    public function test_device_hold_time_is_converted_to_the_app_timezone(): void
    {
        config(['app.timezone' => 'Asia/Kuwait']);
        date_default_timezone_set('Asia/Kuwait');
        Sanctum::actingAs($this->cashier);
        $utc = now()->subMinutes(10)->utc()->startOfSecond();

        $held = $this->postJson('/api/v1/held-orders', ['uuid' => (string) Str::uuid(), 'held_at' => $utc->toIso8601ZuluString(),
            'items' => [['product_id' => $this->charger->id, 'quantity' => 1]]])->assertCreated()->json('data.held_at');

        $this->assertTrue(\Illuminate\Support\Carbon::parse($held)->equalTo($utc));
    }

    public function test_cancel_keeps_the_record(): void
    {
        Sanctum::actingAs($this->cashier);
        $id = $this->postJson('/api/v1/held-orders', ['uuid' => (string) Str::uuid(), 'items' => [['product_id' => $this->charger->id, 'quantity' => 1]]])
            ->assertCreated()->json('data.id');

        $this->postJson("/api/v1/held-orders/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->getJson('/api/v1/held-orders')->assertJsonCount(0, 'data');
        $this->assertDatabaseHas('held_orders', ['id' => $id, 'status' => 'cancelled', 'cancelled_by' => $this->cashier->id]);
        $this->postJson("/api/v1/held-orders/{$id}/resume")->assertStatus(409);
    }
}
