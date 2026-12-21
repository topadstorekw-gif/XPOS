<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Product;
use App\Models\RepairTicket;
use App\Models\Role;
use App\Models\SaleInvoice;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** cash / knet / transfer / wamd / link: accepted per operation, only cash in the drawer, shift & report totals per method, printed labels. */
class PaymentMethodsTest extends TestCase
{
    use RefreshDatabase;

    protected const CUSTOMER = ['cash', 'knet', 'transfer', 'wamd', 'link'];

    protected Branch $b;
    protected User $owner;
    protected User $cashier;
    protected Customer $customer;
    protected Supplier $supplier;
    protected Product $charger;
    protected int $devices = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $roles = Role::pluck('id', 'slug');
        $this->b = Branch::create(['code' => 'B01', 'name' => 'Main']);
        $this->owner = User::create(['name' => 'Owner', 'username' => 'owner', 'password' => 'secret123', 'role_id' => $roles['owner'], 'branch_id' => $this->b->id]);
        $this->cashier = User::create(['name' => 'C1', 'username' => 'c1', 'password' => 'secret123', 'role_id' => $roles['cashier'], 'branch_id' => $this->b->id]);
        $this->customer = Customer::create(['name' => 'Ali', 'phone' => '55551234']);
        $this->supplier = Supplier::create(['name' => 'S']);
        $this->charger = Product::create(['name' => 'Charger', 'barcode' => 'C1', 'sale_price' => 5]);

        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/purchases', ['supplier_id' => $this->supplier->id, 'branch_id' => $this->b->id, 'paid_amount' => 0,
            'items' => [['product_id' => $this->charger->id, 'quantity' => 100, 'unit_cost' => 2]]])->assertCreated();
    }

    protected function openShift(float $cash = 100): void
    {
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => $cash])->assertCreated();
    }

    /** $qty chargers (5 each) paid by [method, amount, reference?] rows. */
    protected function checkout(int $qty, array $payments, array $extra = [])
    {
        return $this->postJson('/api/v1/sales', $extra + ['send_whatsapp' => false, 'items' => [['product_id' => $this->charger->id, 'quantity' => $qty]],
            'payments' => array_map(fn ($p) => ['method' => $p[0], 'amount' => $p[1], 'reference' => $p[2] ?? null], $payments)]);
    }

    protected function shift(): array
    {
        return $this->getJson('/api/v1/cash-sessions/current')->assertOk()->json('data');
    }

    /** [method, amount, reference] of each stored payment, oldest first. */
    protected function rows($query): array
    {
        return $query->orderBy('id')->get()->map(fn (Payment $p) => [$p->method, (float) $p->amount, $p->reference])->all();
    }

    public function test_every_customer_method_is_accepted_at_checkout_and_for_later_payments(): void
    {
        Sanctum::actingAs($this->cashier);
        $this->openShift();
        foreach (self::CUSTOMER as $m) {
            $inv = $this->checkout(1, [[$m, 5, 'REF-'.$m]])->assertCreated()->assertJsonPath('data.invoice.payment_status', 'paid')->json('data.invoice');
            $this->assertSame([[$m, 5.0, 'REF-'.$m]], $this->rows(SaleInvoice::find($inv['id'])->payments()));
            // the reference is part of the invoice details
            $this->assertSame('REF-'.$m, $this->getJson("/api/v1/sales/{$inv['id']}")->json('data.payments.0.reference'));
        }
        $this->checkout(1, [['card', 5]])->assertStatus(422)->assertJsonValidationErrors('payments.0.method');

        // a credit invoice paid later: 1 by each method on the invoice, then 1 by each method as a receipt voucher
        $sale = $this->checkout(3, [], ['customer_id' => $this->customer->id])->assertCreated()->json('data.invoice');
        foreach (self::CUSTOMER as $m) {
            $this->postJson("/api/v1/sales/{$sale['id']}/payments", ['amount' => 1, 'method' => $m, 'reference' => 'P-'.$m])->assertCreated();
            $this->postJson("/api/v1/customers/{$this->customer->id}/receipts", ['amount' => 1, 'method' => $m, 'reference' => 'R-'.$m])
                ->assertCreated()->assertJsonPath('data.receipt.method', $m)->assertJsonPath('data.receipt.reference', 'R-'.$m);
        }
        $collections = $this->getJson("/api/v1/sales/{$sale['id']}")->json('data.collections');
        $this->assertSame(self::CUSTOMER, array_values(array_unique(array_column($collections, 'method'))));
        // the invoice details carry the reference of both kinds of later payment
        $this->assertSame(['P-cash', 'R-cash', 'P-knet', 'R-knet', 'P-transfer', 'R-transfer', 'P-wamd', 'R-wamd', 'P-link', 'R-link'], array_column($collections, 'reference'));
        $this->assertEquals(5, (float) $this->customer->fresh()->balance);
        $this->postJson("/api/v1/sales/{$sale['id']}/payments", ['amount' => 1, 'method' => 'card'])->assertStatus(422);
        $this->postJson("/api/v1/sales/{$sale['id']}/payments", ['amount' => 1, 'method' => 'wamd', 'reference' => str_repeat('x', 101)])->assertStatus(422);

        // the drawer: opening 100 + sale 5 + collection 1 + receipt 1
        $this->assertEquals(107, $this->shift()['expected_cash']);
    }

    public function test_split_between_three_methods_and_a_remainder_on_the_customer(): void
    {
        Sanctum::actingAs($this->cashier);
        $this->openShift();
        // 20 covered exactly: no customer needed
        $this->checkout(4, [['cash', 5], ['wamd', 10, 'W1'], ['link', 5, 'L1']])->assertCreated()
            ->assertJsonPath('data.invoice.payment_status', 'paid')->assertJsonPath('data.invoice.customer_id', null)->assertJsonPath('data.change_due', 0);

        // 10 of 20: the rest goes on the customer's account
        $part = [['transfer', 5, 'T1'], ['wamd', 4], ['link', 1]];
        $this->checkout(4, $part)->assertStatus(422)->assertJsonPath('error_code', 'customer_required');
        $inv = $this->checkout(4, $part, ['customer_id' => $this->customer->id])->assertCreated()->json('data.invoice');
        $this->assertSame('partial', $inv['payment_status']);
        $this->assertEquals([10, 10], [$inv['paid_amount'], $inv['due_amount']]);
        $this->assertEquals(10, (float) $this->customer->fresh()->balance);
        $this->assertSame([['transfer', 5.0, 'T1'], ['wamd', 4.0, null], ['link', 1.0, null]], $this->rows(SaleInvoice::find($inv['id'])->payments()));
    }

    public function test_only_cash_gives_change_and_needs_an_open_shift(): void
    {
        Sanctum::actingAs($this->cashier);
        // no open shift: electronic methods go through, cash does not
        foreach (['knet', 'transfer', 'wamd', 'link'] as $m) {
            $this->checkout(1, [[$m, 5]])->assertCreated();
        }
        $this->checkout(1, [['cash', 5]])->assertStatus(422)->assertJsonPath('error_code', 'cash_session_required');

        $this->openShift();
        foreach (['transfer', 'wamd', 'link'] as $m) {
            $this->checkout(4, [[$m, 20.001]])->assertStatus(422)->assertJsonPath('error_code', 'overpayment');
        }
        // change comes out of the cash only: 10 cash + 15 transfer on 20 → 5 back, 5 stay in the drawer
        $inv = $this->checkout(4, [['cash', 10], ['transfer', 15, 'T9']])->assertCreated()->assertJsonPath('data.change_due', 5)->json('data.invoice');
        $this->assertSame([['cash', 5.0, null], ['transfer', 15.0, 'T9']], $this->rows(SaleInvoice::find($inv['id'])->payments()));
        $this->checkout(4, [['cash', 2], ['transfer', 25]])->assertStatus(422)->assertJsonPath('error_code', 'overpayment');
        $this->assertEquals(105, $this->shift()['expected_cash']);
    }

    public function test_shift_and_report_totals_by_method(): void
    {
        $this->openShift();
        $this->assertSame([], $this->shift()['breakdown']['methods']);

        $this->checkout(4, [['cash', 20]])->assertCreated();
        $this->checkout(2, [['knet', 10]])->assertCreated();
        $before = $this->shift();

        $this->checkout(4, [['transfer', 20]])->assertCreated();
        $this->checkout(4, [['cash', 5], ['wamd', 10], ['link', 5]])->assertCreated();
        $this->checkout(2, [], ['customer_id' => $this->customer->id])->assertCreated();
        $this->postJson("/api/v1/customers/{$this->customer->id}/receipts", ['amount' => 6, 'method' => 'link'])->assertCreated();
        // refund of 5 by wamd, a voided transfer sale, repair deposits (one of them given back), a used device
        $sale = $this->checkout(1, [['cash', 5]])->json('data.invoice');
        $this->postJson('/api/v1/returns/sales', ['sale_invoice_id' => $sale['id'], 'refund_method' => 'wamd', 'reason' => 'x',
            'items' => [['sale_item_id' => $sale['items'][0]['id'], 'quantity' => 1, 'condition' => 'resellable']]])->assertCreated();
        $void = $this->checkout(1, [['transfer', 5]])->json('data.invoice');
        $this->deleteJson("/api/v1/sales/{$void['id']}", ['reason' => 'x'])->assertOk();
        $this->ticket(['deposit' => 8, 'deposit_method' => 'link']);
        $this->postJson('/api/v1/repairs/'.$this->ticket(['deposit' => 3, 'deposit_method' => 'link'])->id.'/cancel', ['reason' => 'x'])->assertOk();
        $this->usedDevice('transfer', 30)->assertCreated();

        $s = $this->shift();
        // drawer: 100 + 20 + 5 + 5, nothing electronic in it
        $this->assertEquals(130, $s['expected_cash']);
        // cash and knet keys read as before (the later cash sales only add to the cash)
        $this->assertEquals([20, 10], [$before['breakdown']['sales_cash'], $before['breakdown']['sales_knet']]);
        $this->assertEquals([30, 10], [$s['breakdown']['sales_cash'], $s['breakdown']['sales_knet']]);
        $this->assertEquals([0, 0, 0, 0], [$s['breakdown']['receipts_knet'], $s['breakdown']['returns_knet'], $s['breakdown']['repair_deposits'], $s['breakdown']['repair_deposits_knet']]);
        $this->assertEquals([-5, -30], [$s['breakdown']['voids'], $s['breakdown']['used_purchases']]);
        $this->assertSame(['knet'], array_column($before['breakdown']['methods'], 'method'));

        $zero = ['sales' => 0, 'receipts' => 0, 'returns' => 0, 'voids' => 0, 'repair_deposits' => 0, 'repair_refunds' => 0, 'expenses' => 0, 'suppliers' => 0, 'used' => 0];
        $this->assertEquals([
            ['method' => 'knet', 'label' => 'كي نت', 'total' => 10] + ['sales' => 10] + $zero,
            ['method' => 'transfer', 'label' => 'تحويل بنكي', 'total' => -10] + ['sales' => 25, 'voids' => -5, 'used' => -30] + $zero,
            ['method' => 'wamd', 'label' => 'ومض', 'total' => 5] + ['sales' => 10, 'returns' => -5] + $zero,
            ['method' => 'link', 'label' => 'رابط دفع', 'total' => 19] + ['sales' => 5, 'receipts' => 6, 'repair_deposits' => 11, 'repair_refunds' => -3] + $zero,
        ], $s['breakdown']['methods']);
        foreach ($s['breakdown']['methods'] as $m) {
            $this->assertEquals($s['by_method'][$m['method']]['total'], $m['total']);
        }

        $r = $this->getJson('/api/v1/reports/payment-methods')->assertOk()->json('data');
        $this->assertSame(self::CUSTOMER, array_column($r['methods'], 'method'));
        $this->assertEquals([
            ['method' => 'cash', 'label' => 'كاش', 'sales' => 30, 'collections' => 0, 'repair_deposits' => 0, 'total' => 30],
            ['method' => 'knet', 'label' => 'كي نت', 'sales' => 10, 'collections' => 0, 'repair_deposits' => 0, 'total' => 10],
            ['method' => 'transfer', 'label' => 'تحويل بنكي', 'sales' => 20, 'collections' => 0, 'repair_deposits' => 0, 'total' => 20],
            ['method' => 'wamd', 'label' => 'ومض', 'sales' => 10, 'collections' => 0, 'repair_deposits' => 0, 'total' => 10],
            ['method' => 'link', 'label' => 'رابط دفع', 'sales' => 5, 'collections' => 6, 'repair_deposits' => 8, 'total' => 19],
        ], $r['methods']);
        $this->assertEquals(89, $r['total_collected']);
        $this->assertEquals($r['total_collected'], array_sum(array_column($r['methods'], 'total')));
        $this->assertEquals([30, 10], [$r['total_cash'], $r['total_knet']]);
        $this->assertEquals([30, 10], [$r['sales_payments']['cash'], $r['sales_payments']['knet']]);
        $this->assertEquals([0, 0], [$r['collections']['cash'], $r['collections']['knet']]);
    }

    public function test_report_keeps_the_money_of_a_method_that_is_no_longer_accepted(): void
    {
        $this->checkout(1, [['transfer', 5]])->assertCreated();
        config(['xpos.payment_methods' => ['cash', 'knet']]);
        $r = $this->getJson('/api/v1/reports/payment-methods')->assertOk()->json('data');
        $this->assertSame(['cash', 'knet', 'transfer'], array_column($r['methods'], 'method'));
        $this->assertEquals(5, $r['total_collected']);
        $this->assertEquals(5, array_sum(array_column($r['methods'], 'total')));
    }

    public function test_refund_by_each_electronic_method_leaves_the_drawer_alone(): void
    {
        $sale = $this->checkout(5, [['transfer', 25]])->assertCreated()->json('data.invoice');
        $body = fn (string $m) => ['sale_invoice_id' => $sale['id'], 'refund_method' => $m, 'reason' => 'x',
            'items' => [['sale_item_id' => $sale['items'][0]['id'], 'quantity' => 1, 'condition' => 'resellable']]];
        foreach (['knet', 'transfer', 'wamd', 'link'] as $m) { // no open shift needed
            $ret = $this->postJson('/api/v1/returns/sales', $body($m))->assertCreated()->assertJsonPath('data.refund_method', $m)->json('data');
            $this->assertSame([[$m, -5.0, $ret['number']]], $this->rows(Payment::where('sale_return_id', $ret['id'])));
        }
        $this->postJson('/api/v1/returns/sales', $body('card'))->assertStatus(422)->assertJsonValidationErrors('refund_method');
        $this->postJson('/api/v1/returns/sales', $body('cash'))->assertStatus(422)->assertJsonPath('error_code', 'cash_session_required');
        $this->postJson('/api/v1/returns/sales', $body('credit'))->assertStatus(422)->assertJsonPath('error_code', 'customer_required');
    }

    public function test_paying_out_accepts_transfer_and_wamd_but_never_link(): void
    {
        $this->openShift(10);
        $this->usedDevice('link', 50)->assertStatus(422)->assertJsonValidationErrors('payment_method');
        $this->usedDevice('cash', 50)->assertStatus(409)->assertJsonPath('error_code', 'insufficient_drawer_cash');
        foreach (['transfer', 'wamd'] as $m) {
            $u = $this->usedDevice($m, 50)->assertCreated()->assertJsonPath('data.payment_method', $m)->json('data');
            $this->assertSame([[$m, -50.0, $u['number']]], $this->rows(Payment::where('used_purchase_id', $u['id'])));
        }

        $voucher = fn (string $m) => $this->postJson("/api/v1/suppliers/{$this->supplier->id}/payments", ['direction' => 'pay', 'amount' => 5, 'method' => $m, 'reference' => 'S-'.$m]);
        $expense = fn (string $m) => $this->postJson('/api/v1/expenses', ['title' => 'Rent', 'category' => 'rent', 'amount' => 3, 'expense_date' => now()->toDateString(), 'method' => $m]);
        $purchase = fn (string $m) => $this->postJson('/api/v1/purchases', ['supplier_id' => $this->supplier->id, 'branch_id' => $this->b->id, 'payment_method' => $m,
            'items' => [['product_id' => $this->charger->id, 'quantity' => 1, 'unit_cost' => 2]]]);
        foreach (['knet', 'transfer', 'wamd'] as $m) {
            $voucher($m)->assertCreated();
            $expense($m)->assertCreated();
            $purchase($m)->assertCreated()->assertJsonPath('data.payment_method', $m);
        }
        $voucher('link')->assertStatus(422)->assertJsonValidationErrors('method');
        $expense('link')->assertStatus(422)->assertJsonValidationErrors('method');
        $purchase('link')->assertStatus(422)->assertJsonValidationErrors('payment_method');
        $this->assertEquals(10, $this->shift()['expected_cash']);
    }

    public function test_repair_deposit_by_link_then_delivery_and_refunds(): void
    {
        Sanctum::actingAs($this->owner); // no open shift anywhere in this test: nothing here is cash
        $t = $this->ticket(['labor' => 30, 'deposit' => 10, 'deposit_method' => 'link', 'deposit_reference' => 'LNK-1']);
        $this->postJson("/api/v1/repairs/{$t->id}/deposit", ['amount' => 5, 'method' => 'wamd', 'reference' => 'WMD-1'])->assertOk()->assertJsonPath('data.totals.deposit', 15);
        $this->postJson("/api/v1/repairs/{$t->id}/deposit", ['amount' => 5, 'method' => 'card'])->assertStatus(422);
        $this->makeReady($t);
        $this->postJson("/api/v1/repairs/{$t->id}/deliver", ['payments' => [['method' => 'transfer', 'amount' => 16]]])->assertStatus(422)->assertJsonPath('error_code', 'overpayment');
        $this->postJson("/api/v1/repairs/{$t->id}/deliver", ['payments' => [['method' => 'transfer', 'amount' => 15, 'reference' => 'TRX-1']]])->assertOk()->assertJsonPath('data.status', 'delivered');
        $invoice = SaleInvoice::where('repair_ticket_id', $t->id)->firstOrFail();
        $this->assertEquals([30, 30, 0], [$invoice->total, $invoice->paid_amount, $invoice->due_amount]);
        $this->assertSame([['link', 10.0, 'LNK-1'], ['wamd', 5.0, 'WMD-1'], ['transfer', 15.0, 'TRX-1']], $this->rows($invoice->payments()));

        // deposit above the final total: the difference goes back by the same method
        $t = $this->ticket(['labor' => 6, 'deposit' => 10, 'deposit_method' => 'link']);
        $this->makeReady($t);
        $this->postJson("/api/v1/repairs/{$t->id}/deliver", [])->assertOk();
        $this->assertSame([['link', 10.0], ['link', -4.0]], array_map(fn ($r) => array_slice($r, 0, 2), $this->rows(SaleInvoice::where('repair_ticket_id', $t->id)->firstOrFail()->payments())));

        // cancelled: every method gets its own part back
        $t = $this->ticket(['labor' => 6, 'deposit' => 2, 'deposit_method' => 'link']);
        $this->postJson("/api/v1/repairs/{$t->id}/deposit", ['amount' => 3, 'method' => 'transfer'])->assertOk();
        $this->postJson("/api/v1/repairs/{$t->id}/cancel", ['reason' => 'x'])->assertOk();
        $this->assertEquals(['link' => 0.0, 'transfer' => 0.0], $t->payments()->get()->groupBy('method')->map(fn ($g) => (float) $g->sum('amount'))->all());
        $this->assertSame(4, $t->payments()->count());
    }

    public function test_edit_and_void_of_a_sale_paid_by_transfer(): void
    {
        $this->openShift();
        $inv = $this->checkout(1, [['transfer', 5, 'TRX-1']])->assertCreated()->json('data.invoice');
        $sale = SaleInvoice::find($inv['id']);

        $edited = $this->putJson("/api/v1/sales/{$sale->id}", ['edit_reason' => 'x', 'items' => [['product_id' => $this->charger->id, 'quantity' => 2]],
            'payments' => [['method' => 'transfer', 'amount' => 10, 'reference' => 'TRX-2']]])->assertOk()->json('data');
        $this->assertSame('paid', $edited['payment_status']);
        $rows = $this->rows($sale->payments());
        $this->assertSame([['transfer', 5.0, 'TRX-1'], ['transfer', -5.0], ['transfer', 10.0, 'TRX-2']], [$rows[0], array_slice($rows[1], 0, 2), $rows[2]]);
        $this->assertStringStartsWith('REFUND: ', $rows[1][2]);

        $this->deleteJson("/api/v1/sales/{$sale->id}", ['reason' => 'x'])->assertOk();
        $this->assertSame(['transfer'], $sale->payments()->distinct()->pluck('method')->all());
        $this->assertEquals(0, (float) $sale->payments()->sum('amount'));
        $this->assertSame(['TRX-1', 'TRX-2'], $sale->payments()->where('amount', '>', 0)->orderBy('id')->pluck('reference')->all());
        $this->assertEquals(100, (float) BranchStock::where('product_id', $this->charger->id)->value('quantity'));
        $this->assertEquals(100, $this->shift()['expected_cash']);
        $this->assertEquals(0, $this->shift()['breakdown']['methods'][0]['total']); // still listed: it moved in this shift
    }

    public function test_app_order_accepted_by_wamd_with_its_reference(): void
    {
        $order = $this->postJson('/api/v1/app-orders', ['uuid' => (string) Str::uuid(), 'order_type' => 'pickup', 'items' => [['product_id' => $this->charger->id, 'quantity' => 2]]])->assertCreated()->json('data');
        $this->postJson("/api/v1/app-orders/{$order['id']}/accept", ['payments' => [['method' => 'card', 'amount' => 10]]])->assertStatus(422);
        $acc = $this->postJson("/api/v1/app-orders/{$order['id']}/accept", ['payments' => [['method' => 'wamd', 'amount' => 10, 'reference' => 'W-7']]])->assertOk()->json('data');
        $this->assertSame([['wamd', 10.0, 'W-7']], $this->rows(SaleInvoice::find($acc['sale_invoice_id'])->payments()));
    }

    public function test_printed_invoice_shows_the_method_label_in_arabic_and_english(): void
    {
        $id = $this->checkout(4, [['knet', 5], ['transfer', 5, 'TRX-55'], ['wamd', 5, 'WMD-66'], ['link', 5, 'LNK-77']])->assertCreated()->json('data.invoice.id');
        foreach (['80mm', 'a4'] as $format) {
            $ar = $this->get("/api/v1/sales/{$id}/print?format={$format}")->assertOk()->getContent();
            $en = $this->get("/api/v1/sales/{$id}/print?format={$format}", ['Accept-Language' => 'en'])->assertOk()->getContent();
            foreach (['كي نت', 'تحويل بنكي', 'ومض', 'رابط دفع'] as $label) {
                $this->assertStringContainsString('<span>'.$label, $ar);
                $this->assertStringContainsString('<span>'.__($label, [], 'en'), $en); // lang/en.json: covered by LocalizationTest
            }
            foreach (['>transfer', '>wamd', '>link'] as $raw) {
                $this->assertStringNotContainsString($raw, $ar.$en);
            }
        }
        $this->assertStringContainsString('(TRX-55)', $ar); // the A4 page prints the reference, as for KNET
        $this->assertStringContainsString('(LNK-77)', $en);
    }

    public function test_printed_invoice_shows_only_the_payments_held_after_an_edit(): void
    {
        $this->openShift();
        $id = $this->checkout(1, [['cash', 5]])->assertCreated()->json('data.invoice.id');
        $edit = fn (int $qty, array $payments) => $this->putJson("/api/v1/sales/{$id}", ['edit_reason' => 'x',
            'items' => [['product_id' => $this->charger->id, 'quantity' => $qty]], 'payments' => $payments])->assertOk();

        $edit(1, [['method' => 'wamd', 'amount' => 5, 'reference' => 'WMD-1']]);
        $this->assertPrinted($id, ['ومض' => '5.000'], ['كاش']);
        $this->assertStringContainsString('(WMD-1)', $this->get("/api/v1/sales/{$id}/print?format=a4")->getContent());

        // the same method again with another amount, next to a second one
        $edit(2, [['method' => 'wamd', 'amount' => 7, 'reference' => 'WMD-2'], ['method' => 'link', 'amount' => 3]]);
        $this->assertPrinted($id, ['ومض' => '7.000', 'رابط دفع' => '3.000'], ['كاش']);
        $a4 = $this->get("/api/v1/sales/{$id}/print?format=a4")->getContent();
        $this->assertStringContainsString('(WMD-2)', $a4);
        $this->assertStringNotContainsString('WMD-1', $a4);

        // printing changes nothing: the invoice details still list every movement
        $this->assertSame([5.0, -5.0, 5.0, -5.0, 7.0, 3.0], array_map('floatval', array_column($this->getJson("/api/v1/sales/{$id}")->json('data.payments'), 'amount')));

        // the link sent by WhatsApp reads the same payments
        $this->assertEquals([['method' => 'wamd', 'amount' => 7], ['method' => 'link', 'amount' => 3]],
            $this->getJson('/api/v1/public/invoices/'.SaleInvoice::find($id)->public_token)->assertOk()->json('data.payments'));

        // a voided invoice still prints what had been paid
        $paid = $this->checkout(1, [['transfer', 5]])->json('data.invoice.id');
        $this->deleteJson("/api/v1/sales/{$paid}", ['reason' => 'x'])->assertOk();
        $this->assertPrinted($paid, ['تحويل بنكي' => '5.000'], ['كاش']);
    }

    public function test_printed_repair_invoice_leaves_out_the_part_of_the_deposit_given_back(): void
    {
        $t = $this->ticket(['labor' => 6, 'deposit' => 10, 'deposit_method' => 'link', 'deposit_reference' => 'LNK-1']);
        $this->makeReady($t);
        $this->postJson("/api/v1/repairs/{$t->id}/deliver", [])->assertOk();
        $id = SaleInvoice::where('repair_ticket_id', $t->id)->value('id');
        $this->assertPrinted($id, ['رابط دفع' => '6.000'], ['كاش']);
        $this->assertStringContainsString('(LNK-1)', $this->get("/api/v1/sales/{$id}/print?format=a4")->getContent());
    }

    public function test_current_payments_take_the_refund_off_the_same_method_oldest_first(): void
    {
        $rows = collect([[1, 'cash', 4], [2, 'link', 5], [3, 'cash', 6], [4, 'cash', -7], [5, 'cash', 2], [6, 'link', -5]])
            ->map(fn ($r) => (new Payment(['method' => $r[1], 'amount' => $r[2]]))->forceFill(['id' => $r[0]]));
        $this->assertSame([[3, 'cash', 3.0], [5, 'cash', 2.0]], Payment::current($rows->reverse())->map(fn (Payment $p) => [$p->id, $p->method, $p->amount])->all());
        $this->assertSame([4.0, 5.0, 6.0, -7.0, 2.0, -5.0], $rows->pluck('amount')->all()); // the given rows stay as they were
    }

    public function test_a_long_reason_fits_the_reference_of_the_money_given_back(): void
    {
        $reason = trim(str_repeat('سبب طويل ', 22)); // 197 characters: more than payments.reference holds (100; MariaDB refuses a longer one)
        $sale = SaleInvoice::find($this->checkout(1, [['link', 5]])->assertCreated()->json('data.invoice.id'));
        $this->deleteJson("/api/v1/sales/{$sale->id}", ['reason' => $reason])->assertOk();
        $this->assertSame($reason, $sale->fresh()->void_reason);

        $t = $this->ticket(['deposit' => 3, 'deposit_method' => 'link']);
        $this->postJson("/api/v1/repairs/{$t->id}/cancel", ['reason' => $reason])->assertOk();
        $this->assertSame($reason, $t->fresh()->cancel_reason);

        foreach ([$sale->payments(), $t->payments()] as $payments) {
            $this->assertSame(mb_substr('REFUND: '.$reason, 0, 100), $payments->where('amount', '<', 0)->value('reference'));
        }
    }

    // ------------------------------------------------------------------

    /** Both formats print exactly these payments (label => amount) and none of $not. */
    protected function assertPrinted(int $sale, array $payments, array $not): void
    {
        foreach (['80mm', 'a4'] as $format) {
            $html = $this->get("/api/v1/sales/{$sale}/print?format={$format}")->assertOk()->getContent();
            preg_match($format === 'a4' ? '~class="paybox">(.*?)class="sum"~s' : '~class="pay">(.*?)المدفوع~s', $html, $m);
            $box = $m[1];
            foreach ($payments as $label => $amount) {
                $this->assertSame(1, substr_count($box, '<span>'.$label), "{$format}: {$label}");
                $this->assertMatchesRegularExpression('~<span>'.$label.'(?:(?!<div).)*'.preg_quote($amount).'~s', $box);
            }
            foreach ($not as $label) {
                $this->assertStringNotContainsString('<span>'.$label, $box);
            }
        }
    }

    protected function ticket(array $data): RepairTicket
    {
        return RepairTicket::findOrFail($this->postJson('/api/v1/repairs', $data + ['customer_name' => 'Ali', 'device_type' => 'phone', 'device_model' => 'A55', 'issue' => 'x', 'labor' => 15])
            ->assertCreated()->json('data.id'));
    }

    protected function makeReady(RepairTicket $t): void
    {
        foreach (['in_repair', 'ready'] as $s) {
            $this->postJson("/api/v1/repairs/{$t->id}/status", ['status' => $s])->assertOk();
        }
    }

    protected function usedDevice(string $method, float $cost)
    {
        return $this->postJson('/api/v1/used-devices', ['name' => 'iPhone 12', 'cost' => $cost, 'sale_price' => $cost + 20, 'imei' => '3591000000'.str_pad((string) ++$this->devices, 5, '0', STR_PAD_LEFT),
            'seller_name' => 'Sam', 'payment_method' => $method]);
    }
}
