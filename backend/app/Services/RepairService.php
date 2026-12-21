<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Product;
use App\Models\RepairScrap;
use App\Models\RepairTicket;
use App\Models\RepairTicketPart;
use App\Models\SaleInvoice;
use App\Models\User;
use App\Services\License\LicenseGuard;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * قسم الصيانة وقطع الغيار.
 *  - Parts added to an open ticket are reserved (branch_stocks.reserved_quantity): the POS cannot sell them.
 *  - Finishing the repair (status "ready") consumes them: stock out at the branch average cost, cost & price fixed on the ticket.
 *  - Removing a part / cancelling the ticket releases the reservation at once (consumed parts go back to stock).
 *  - A part damaged during the repair goes to the damaged log (pending → approved: stock out, linked to technician & ticket).
 *  - Delivery issues the final repair invoice (labor + consumed parts − discount − deposit) in one transaction.
 * Net profit = (labor + consumed parts price − discount) − (consumed parts cost + approved scrap cost).
 */
class RepairService
{
    public function __construct(
        protected LicenseGuard $guard,
        protected InventoryService $inventory,
        protected CashSessionService $cash,
        protected CustomerAccountService $accounts,
        protected SaleService $sales,
        protected NumberGenerator $numbers,
        protected ActivityLogger $logger,
    ) {}

    // ------------------------------------------------------------------ intake

    /** $data: customer_id?, customer_name, customer_phone?, device_type, device_model, imei?, imei2?, serial?, passcode?, issue, checklist?, accessories?,
     *  technician_id?, labor?, promised_at?, notes?, deposit?, deposit_method?, deposit_reference?; $photos: stored paths */
    public function create(array $data, array $photos, User $user, int $branchId): RepairTicket
    {
        $this->guard->require('repairs');

        return DB::transaction(function () use ($data, $photos, $user, $branchId) {
            $branch = Branch::query()->where('is_active', true)->find($branchId)
                ?? throw new BusinessException(__('الفرع موقوف أو غير موجود'), 'branch_inactive', 409);

            $customer = $this->resolveCustomer($data);
            $this->assertTechnician($data['technician_id'] ?? null, $branchId);

            $ticket = RepairTicket::create([
                'number' => $this->numbers->next('REP', $branch),
                'branch_id' => $branchId,
                'customer_id' => $customer?->id,
                'customer_name' => trim($data['customer_name'] ?? '') ?: ($customer?->name ?? ''),
                'customer_phone' => trim($data['customer_phone'] ?? '') ?: $customer?->phone,
                'device_type' => $data['device_type'] ?? 'phone',
                'device_model' => trim($data['device_model']),
                'imei' => $this->code($data['imei'] ?? null),
                'imei2' => $this->code($data['imei2'] ?? null),
                'serial' => $this->code($data['serial'] ?? null),
                'passcode' => $data['passcode'] ?? null,
                'issue' => trim($data['issue']),
                'checklist' => $this->checklist($data['checklist'] ?? []),
                'accessories' => $data['accessories'] ?? null,
                'photos' => $photos ?: null,
                'technician_id' => $data['technician_id'] ?? null,
                'user_id' => $user->id,
                'status' => RepairTicket::RECEIVED,
                'labor' => Money::round($data['labor'] ?? 0),
                'promised_at' => $data['promised_at'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);
            if ($ticket->customer_name === '') {
                throw new BusinessException(__('اسم العميل مطلوب'), 'customer_required', 422);
            }

            $deposit = Money::round($data['deposit'] ?? 0);
            if ($deposit > 0) {
                $this->takeDeposit($ticket, $deposit, $data['deposit_method'] ?? Payment::CASH, $user, $data['deposit_reference'] ?? null);
            }

            $this->logger->log('repair.created', $ticket, ['number' => $ticket->number, 'device' => $ticket->device_model, 'deposit' => $deposit]);

            return $ticket->refresh();
        });
    }

    /** Intake / diagnosis fields, technician, labor, discount. Discount & labor changes are audited. */
    public function update(RepairTicket $ticket, array $data, User $user): RepairTicket
    {
        $this->guard->require('repairs');

        return DB::transaction(function () use ($ticket, $data, $user) {
            $ticket = $this->lockOpen($ticket);
            if (array_key_exists('technician_id', $data)) {
                $this->assertTechnician($data['technician_id'], $ticket->branch_id);
            }
            if (array_key_exists('discount', $data) && abs(Money::round($data['discount']) - (float) $ticket->discount) > 0.0005 && ! $user->hasPermission('repairs.price')) {
                throw new BusinessException(__('ليس لديك صلاحية منح خصم على التذكرة'), 'forbidden', 403);
            }
            if (array_key_exists('customer_id', $data) || array_key_exists('customer_phone', $data)) {
                $customer = $this->resolveCustomer($data + ['customer_phone' => $ticket->customer_phone]);
                $data['customer_id'] = $customer?->id;
            }
            foreach (['imei', 'imei2', 'serial'] as $k) {
                if (array_key_exists($k, $data)) {
                    $data[$k] = $this->code($data[$k]);
                }
            }
            if (array_key_exists('checklist', $data)) {
                $data['checklist'] = $this->checklist($data['checklist'] ?? []);
            }
            foreach (['labor', 'discount'] as $k) {
                if (array_key_exists($k, $data)) {
                    $data[$k] = Money::round($data[$k] ?? 0);
                }
            }

            $watched = ['technician_id', 'labor', 'discount', 'diagnosis', 'device_model', 'imei', 'imei2', 'serial', 'customer_name', 'customer_phone'];
            $before = $ticket->only($watched);
            $ticket->fill(array_intersect_key($data, array_flip([
                'customer_id', 'customer_name', 'customer_phone', 'device_type', 'device_model', 'imei', 'imei2', 'serial', 'passcode', 'issue',
                'checklist', 'accessories', 'diagnosis', 'technician_id', 'labor', 'discount', 'promised_at', 'notes',
            ])));
            $this->assertTotals($ticket);
            $dirty = array_intersect_key($ticket->getDirty(), array_flip($watched));
            $ticket->save();
            if ($dirty) {
                $this->logger->change('repair.updated', $ticket, array_intersect_key($before, $dirty), $dirty, ['number' => $ticket->number]);
            }

            return $ticket;
        });
    }

    /** received → awaiting_approval → in_repair → ready (consumes the reserved parts); ready → in_repair to reopen. */
    public function setStatus(RepairTicket $ticket, string $to, User $user, ?string $note = null): RepairTicket
    {
        $this->guard->require('repairs');

        return DB::transaction(function () use ($ticket, $to, $user, $note) {
            $ticket = $this->lockOpen($ticket);
            $from = $ticket->status;
            if (! in_array($to, RepairTicket::FLOW[$from] ?? [], true)) {
                throw new BusinessException(__('لا يمكن نقل التذكرة من «:from» إلى «:to»', ['from' => RepairTicket::statusLabel($from), 'to' => RepairTicket::statusLabel($to)]), 'invalid_status', 409);
            }
            if ($to === RepairTicket::READY && $ticket->scraps()->where('status', RepairScrap::PENDING)->exists()) {
                throw new BusinessException(__('يوجد قطع تالفة بانتظار الاعتماد على هذه التذكرة'), 'scrap_pending', 409);
            }

            $changes = ['status' => $to];
            if ($to === RepairTicket::AWAITING) {
                $changes += ['quote_sent_at' => $ticket->quote_sent_at ?? now(), 'customer_decision' => null, 'customer_decided_at' => null];
            }
            if ($to === RepairTicket::IN_REPAIR && ! $ticket->approved_at) {
                $changes += ['approved_at' => now(), 'approved_via' => 'staff'];
            }
            if ($to === RepairTicket::READY) {
                $this->consumeParts($ticket, $user);
            }
            $ticket->update($changes);
            $this->logger->change('repair.status', $ticket, ['status' => $from], ['status' => $to], array_filter(['number' => $ticket->number, 'note' => $note]));

            return $ticket;
        });
    }

    /** Inspection summary + quote for WhatsApp / link; moves the ticket to "awaiting approval". */
    public function quote(RepairTicket $ticket, User $user, ?string $lang = null): array
    {
        $this->guard->require('repairs');

        return DB::transaction(function () use ($ticket, $user, $lang) {
            $ticket = $this->lockOpen($ticket);
            if (! in_array($ticket->status, [RepairTicket::RECEIVED, RepairTicket::AWAITING, RepairTicket::IN_REPAIR], true)) {
                throw new BusinessException(__('لا يمكن إرسال عرض سعر لتذكرة جاهزة للتسليم'), 'invalid_status', 409);
            }
            if ($ticket->status !== RepairTicket::AWAITING) {
                $from = $ticket->status;
                $ticket->update(['status' => RepairTicket::AWAITING, 'customer_decision' => null, 'customer_decided_at' => null]);
                $this->logger->change('repair.status', $ticket, ['status' => $from], ['status' => RepairTicket::AWAITING], ['number' => $ticket->number, 'note' => 'quote']);
            }
            $ticket->update(['quote_sent_at' => now()]);
            $this->logger->log('repair.quote_sent', $ticket, ['number' => $ticket->number, 'total' => $this->totals($ticket)['total']]);

            return $this->quoteMessage($ticket, $lang);
        });
    }

    /** The WhatsApp text: device, inspection, parts + labor, total, deposit and the approval link. */
    public function quoteMessage(RepairTicket $ticket, ?string $lang = null): array
    {
        $current = app()->getLocale();
        if ($lang && $lang !== $current) {
            app()->setLocale($lang);
            try {
                return $this->quoteMessage($ticket, null);
            } finally {
                app()->setLocale($current);
            }
        }
        $t = $this->totals($ticket);
        $fmt = fn ($v) => number_format((float) $v, 3).' '.config('xpos.currency');
        $lines = [__('مرحباً :name', ['name' => $ticket->customer_name]), __('عرض سعر صيانة — تذكرة :number', ['number' => $ticket->number]), __('الجهاز: :device', ['device' => $ticket->device_model])];
        if ($ticket->diagnosis) {
            $lines[] = __('نتيجة الفحص: :text', ['text' => $ticket->diagnosis]);
        }
        foreach ($ticket->parts()->with('product:id,name,name_en')->whereIn('status', [RepairTicketPart::RESERVED, RepairTicketPart::CONSUMED])->get() as $p) {
            $lines[] = '• '.$p->product->name.' × '.rtrim(rtrim(number_format($p->quantity, 3), '0'), '.').' — '.$fmt($p->quantity * $p->unit_price);
        }
        if ($t['labor'] > 0) {
            $lines[] = '• '.__('أجور الصيانة').' — '.$fmt($t['labor']);
        }
        if ($t['discount'] > 0) {
            $lines[] = __('الخصم: :amount', ['amount' => $fmt($t['discount'])]);
        }
        $lines[] = __('الإجمالي: :amount', ['amount' => $fmt($t['total'])]);
        if ($t['deposit'] > 0) {
            $lines[] = __('العربون المدفوع: :amount', ['amount' => $fmt($t['deposit'])]);
        }
        $url = $ticket->publicUrl($lang);
        $lines[] = __('للموافقة أو الرفض: :url', ['url' => $url]);
        $message = implode("\n", $lines);
        $phone = preg_replace('/\D+/', '', (string) $ticket->customer_phone);

        return ['url' => $url, 'message' => $message, 'whatsapp_url' => 'https://wa.me/'.$phone.'?text='.rawurlencode($message), 'phone' => $ticket->customer_phone];
    }

    /** Customer decision from the public link (no login): approve → in repair; reject → flagged for the staff. */
    public function customerDecision(RepairTicket $ticket, bool $approve): RepairTicket
    {
        $this->guard->require('repairs');

        return DB::transaction(function () use ($ticket, $approve) {
            $ticket = RepairTicket::query()->lockForUpdate()->findOrFail($ticket->id);
            if ($ticket->status !== RepairTicket::AWAITING || $ticket->customer_decision) {
                return $ticket;
            }
            $changes = ['customer_decision' => $approve ? 'approved' : 'rejected', 'customer_decided_at' => now()];
            if ($approve) {
                $changes += ['status' => RepairTicket::IN_REPAIR, 'approved_at' => now(), 'approved_via' => 'link'];
            }
            $ticket->update($changes);
            $this->logger->change('repair.customer_decision', $ticket, ['status' => RepairTicket::AWAITING], ['status' => $ticket->status, 'decision' => $changes['customer_decision']], ['number' => $ticket->number]);
            app(AlertService::class)->raise('repair_decision', $approve
                    ? __('العميل وافق على عرض سعر الصيانة — :number', ['number' => $ticket->number])
                    : __('العميل رفض عرض سعر الصيانة — :number', ['number' => $ticket->number]),
                $ticket->customer_name.' · '.$ticket->device_model, $ticket->branch_id, null, ['ticket' => $ticket->number],
                '/repairs?search='.$ticket->number, $approve ? 'info' : 'warning', $ticket);

            return $ticket;
        });
    }

    // ------------------------------------------------------------------ parts

    /** Reserve a spare part on the ticket: available → reserved (the POS can no longer sell it). */
    public function addPart(RepairTicket $ticket, array $data, User $user): RepairTicketPart
    {
        $this->guard->require('repairs');

        return DB::transaction(function () use ($ticket, $data, $user) {
            $ticket = $this->lockEditable($ticket);
            $product = Product::query()->find($data['product_id']) ?? throw new BusinessException(__('منتج غير موجود'), 'product_not_found', 404);
            if (! $product->is_active) {
                throw new BusinessException(__('المنتج :name غير مفعل', ['name' => $product->name]), 'product_inactive', 409);
            }
            if (! $product->usable_in_repair) {
                throw new BusinessException(__('القطعة :name غير مخصصة للاستخدام في الصيانة', ['name' => $product->name]), 'not_for_repair', 409);
            }
            if ($product->tracks_imei) {
                throw new BusinessException(__('الأجهزة ذات IMEI لا تُضاف كقطع غيار'), 'imei_not_supported', 422);
            }
            $qty = round((float) ($data['quantity'] ?? 1), 3);
            if ($qty <= 0) {
                throw new BusinessException(__('الكمية يجب أن تكون أكبر من صفر'), 'invalid_quantity');
            }

            $stock = $this->inventory->lockStock($ticket->branch_id, $product->id);
            $available = (float) $stock->quantity - (float) $stock->reserved_quantity;
            if ($available + 0.0005 < $qty) {
                throw new BusinessException(__('الكمية غير كافية للمنتج :name (المتاح :available)', ['name' => $product->name, 'available' => $available]), 'insufficient_stock', 409,
                    ['product_id' => $product->id, 'available' => $available, 'reserved' => (float) $stock->reserved_quantity]);
            }

            $list = $this->listPrice($product, $stock);
            $price = isset($data['unit_price']) && $data['unit_price'] !== '' ? Money::round($data['unit_price']) : $list;
            if (abs($price - $list) > 0.0005 && ! $user->hasPermission('repairs.price')) {
                throw new BusinessException(__('ليس لديك صلاحية تعديل سعر القطعة'), 'forbidden', 403);
            }
            $cost = (float) $stock->avg_cost ?: (float) $product->cost_price;
            $this->assertMargin($ticket, $product, $price, $cost, $data['override_token'] ?? null, $user);

            $stock->reserved_quantity = Money::round((float) $stock->reserved_quantity + $qty);
            $stock->save();

            $part = $ticket->parts()->create([
                'product_id' => $product->id, 'branch_id' => $ticket->branch_id, 'quantity' => $qty, 'unit_price' => $price, 'unit_cost' => Money::round($cost),
                'status' => RepairTicketPart::RESERVED, 'user_id' => $user->id, 'technician_id' => $ticket->technician_id ?? ($user->hasPermission('repairs.parts') ? $user->id : null),
            ]);
            $this->logger->log('repair.part_reserved', $ticket, ['number' => $ticket->number, 'product_id' => $product->id, 'product' => $product->name, 'quantity' => $qty, 'price' => $price]);

            return $part;
        });
    }

    /** Price edit (repairs.price): audited with before / after; below cost needs a manager approval. */
    public function updatePart(RepairTicketPart $part, float $price, User $user, ?string $overrideToken = null): RepairTicketPart
    {
        $this->guard->require('repairs');

        return DB::transaction(function () use ($part, $price, $user, $overrideToken) {
            $ticket = $this->lockEditable($part->ticket);
            $part = RepairTicketPart::query()->lockForUpdate()->findOrFail($part->id);
            if ($part->status !== RepairTicketPart::RESERVED) {
                throw new BusinessException(__('لا يمكن تعديل هذه القطعة'), 'part_locked', 409);
            }
            $price = Money::round($price);
            $this->assertMargin($ticket, $part->product, $price, (float) $part->unit_cost, $overrideToken, $user);
            $old = (float) $part->unit_price;
            $part->update(['unit_price' => $price]);
            $this->assertTotals($ticket);
            $this->logger->change('repair.part_price', $ticket, ['unit_price' => $old], ['unit_price' => $price], ['number' => $ticket->number, 'product' => $part->product->name, 'part_id' => $part->id]);

            return $part;
        });
    }

    /** Remove a reserved part: the reservation goes back to sellable stock at once. */
    public function removePart(RepairTicketPart $part, User $user): RepairTicketPart
    {
        $this->guard->require('repairs');

        return DB::transaction(function () use ($part, $user) {
            $ticket = $this->lockEditable($part->ticket);
            $part = RepairTicketPart::query()->lockForUpdate()->findOrFail($part->id);
            if ($part->status !== RepairTicketPart::RESERVED) {
                throw new BusinessException(__('لا يمكن إزالة هذه القطعة'), 'part_locked', 409);
            }
            $this->unreserve($ticket->branch_id, $part->product_id, (float) $part->quantity);
            $part->update(['status' => RepairTicketPart::RELEASED, 'released_at' => now()]);
            $this->assertTotals($ticket);
            $this->logger->log('repair.part_released', $ticket, ['number' => $ticket->number, 'product' => $part->product->name, 'quantity' => (float) $part->quantity]);

            return $part;
        });
    }

    // ------------------------------------------------------------------ scrap (damaged log)

    /** A reserved part damaged during the repair. Pending until approved (auto-approved with repairs.scrap_approve). */
    public function reportScrap(RepairTicketPart $part, float $qty, string $reason, User $user): RepairScrap
    {
        $this->guard->require('repairs');

        return DB::transaction(function () use ($part, $qty, $reason, $user) {
            $ticket = $this->lockEditable($part->ticket);
            $part = RepairTicketPart::query()->lockForUpdate()->findOrFail($part->id);
            $qty = round($qty, 3);
            if ($part->status !== RepairTicketPart::RESERVED || $qty <= 0 || $qty > (float) $part->quantity + 0.0005) {
                throw new BusinessException(__('كمية التالف غير صحيحة'), 'invalid_quantity', 422);
            }
            $left = round((float) $part->quantity - $qty, 3);
            $part->update($left > 0 ? ['quantity' => $left] : ['status' => RepairTicketPart::SCRAPPED, 'released_at' => now()]);

            $scrap = RepairScrap::create([
                'repair_ticket_id' => $ticket->id, 'repair_ticket_part_id' => $part->id, 'branch_id' => $ticket->branch_id, 'product_id' => $part->product_id,
                'quantity' => $qty, 'unit_cost' => $part->unit_cost, 'status' => RepairScrap::PENDING, 'reason' => $reason,
                'technician_id' => $ticket->technician_id ?? $part->technician_id, 'user_id' => $user->id,
            ]);
            $this->logger->log('repair.scrap_reported', $ticket, ['number' => $ticket->number, 'product' => $part->product->name, 'quantity' => $qty, 'reason' => $reason]);

            if ($user->hasPermission('repairs.scrap_approve')) {
                return $this->applyScrapDecision($scrap, true, null, $user);
            }
            app(AlertService::class)->raise('repair_scrap', __('قطعة تالفة بانتظار الاعتماد — :number', ['number' => $ticket->number]),
                $part->product->name.' × '.$qty.' · '.$reason, $ticket->branch_id, $user, ['ticket' => $ticket->number], '/repairs?search='.$ticket->number, 'warning', $ticket);

            return $scrap;
        });
    }

    public function decideScrap(RepairScrap $scrap, bool $approve, ?string $notes, User $user): RepairScrap
    {
        $this->guard->require('repairs');

        return DB::transaction(fn () => $this->applyScrapDecision($scrap, $approve, $notes, $user));
    }

    /** approved: stock out (type repair_scrap) at the branch average cost; rejected: the part goes back to the ticket (or to stock). */
    protected function applyScrapDecision(RepairScrap $scrap, bool $approve, ?string $notes, User $user): RepairScrap
    {
        $scrap = RepairScrap::query()->lockForUpdate()->findOrFail($scrap->id);
        if ($scrap->status !== RepairScrap::PENDING) {
            throw new BusinessException(__('تم البت في هذا التالف مسبقاً'), 'scrap_decided', 409);
        }
        $ticket = RepairTicket::query()->lockForUpdate()->findOrFail($scrap->repair_ticket_id);

        if ($approve) {
            $this->unreserve($scrap->branch_id, $scrap->product_id, (float) $scrap->quantity);
            $unitCost = $this->inventory->decrease($scrap->branch_id, $scrap->product, (float) $scrap->quantity, 'repair_scrap', $scrap, $user,
                mb_substr($ticket->number.' — '.$scrap->reason, 0, 255), false);
            $scrap->update(['status' => RepairScrap::APPROVED, 'unit_cost' => Money::round($unitCost), 'decided_by' => $user->id, 'decided_at' => now(), 'decision_notes' => $notes]);
        } else {
            $part = $scrap->part;
            if ($part && $ticket->partsEditable()) {
                $part->update($part->status === RepairTicketPart::SCRAPPED
                    ? ['status' => RepairTicketPart::RESERVED, 'quantity' => $scrap->quantity, 'released_at' => null]
                    : ['quantity' => round((float) $part->quantity + (float) $scrap->quantity, 3)]);
            } else {
                $this->unreserve($scrap->branch_id, $scrap->product_id, (float) $scrap->quantity);
            }
            $scrap->update(['status' => RepairScrap::REJECTED, 'decided_by' => $user->id, 'decided_at' => now(), 'decision_notes' => $notes]);
        }
        $this->logger->change($approve ? 'repair.scrap_approved' : 'repair.scrap_rejected', $ticket, ['status' => RepairScrap::PENDING], ['status' => $scrap->status],
            ['number' => $ticket->number, 'product' => $scrap->product->name, 'quantity' => (float) $scrap->quantity, 'cost' => Money::round($scrap->quantity * $scrap->unit_cost), 'technician_id' => $scrap->technician_id]);

        return $scrap;
    }

    // ------------------------------------------------------------------ money

    /** Extra deposit while the ticket is open (Idempotency-Key on the route). */
    public function addDeposit(RepairTicket $ticket, float $amount, string $method, User $user, ?string $reference = null): RepairTicket
    {
        $this->guard->require('repairs');

        return DB::transaction(function () use ($ticket, $amount, $method, $user, $reference) {
            $ticket = $this->lockOpen($ticket);
            $this->takeDeposit($ticket, Money::round($amount), $method, $user, $reference);
            $this->logger->log('repair.deposit', $ticket, ['number' => $ticket->number, 'amount' => Money::round($amount), 'method' => $method]);

            return $ticket->refresh();
        });
    }

    /**
     * Delivery: issues the final repair invoice (source = repair): consumed parts + labor − discount.
     * The deposit is applied first, then $payments; the rest goes on the customer's account (sales.credit).
     * Recorded in the branch, the cashier (who delivers) and the technician's sales & profit.
     */
    public function deliver(RepairTicket $ticket, array $data, User $user): RepairTicket
    {
        $this->guard->require('repairs');

        return DB::transaction(function () use ($ticket, $data, $user) {
            $ticket = RepairTicket::query()->lockForUpdate()->findOrFail($ticket->id);
            if ($ticket->status !== RepairTicket::READY) {
                throw new BusinessException(__('يجب أن تكون التذكرة «جاهز للتسليم» أولاً'), 'invalid_status', 409);
            }
            if ($ticket->scraps()->where('status', RepairScrap::PENDING)->exists()) {
                throw new BusinessException(__('يوجد قطع تالفة بانتظار الاعتماد على هذه التذكرة'), 'scrap_pending', 409);
            }
            $branch = Branch::query()->where('is_active', true)->find($ticket->branch_id)
                ?? throw new BusinessException(__('الفرع موقوف أو غير موجود'), 'branch_inactive', 409);

            $parts = $ticket->parts()->with('product')->where('status', RepairTicketPart::CONSUMED)->get();
            $t = $this->totals($ticket);
            $total = $t['total'];
            $customer = $ticket->customer_id ? Customer::query()->lockForUpdate()->find($ticket->customer_id) : null;

            // deposit first; any excess is refunded at the counter
            $deposit = $t['deposit'];
            $applied = Money::round(min($deposit, $total));
            [$payments, $paidNow, $change] = $this->sales->normalizePayments($data['payments'] ?? [], Money::round($total - $applied));
            $paid = Money::round($applied + $paidNow);
            $due = Money::round($total - $paid);
            if ($due > 0) {
                if (! $customer) {
                    throw new BusinessException(__('البيع الآجل / الجزئي يتطلب اختيار عميل'), 'customer_required');
                }
                if (! $user->hasPermission('sales.credit')) {
                    throw new BusinessException(__('ليس لديك صلاحية البيع الآجل'), 'forbidden', 403);
                }
                $this->accounts->assertCreditAllowed($customer, $due);
            }
            // the excess goes back by the method(s) it was taken (cash first): only cash needs the drawer
            $cashBack = $deposit - $applied > 0.0005 && $ticket->payments()->whereNull('sale_invoice_id')->where('method', Payment::CASH)->exists();
            $hasCash = $cashBack || collect($payments)->contains(fn ($p) => $p['method'] === Payment::CASH);
            $session = $this->cash->sessionFor($user, $branch->id, $hasCash);

            $warrantyDays = isset($data['warranty_days']) && $data['warranty_days'] !== '' && $data['warranty_days'] !== null ? max(min((int) $data['warranty_days'], 3650), 0) : null;
            $warrantyDays = $warrantyDays ?: null;
            $terms = $warrantyDays ? (trim((string) ($data['warranty_terms'] ?? '')) ?: null) : null;
            $today = now();

            $invoice = SaleInvoice::create([
                'number' => $this->numbers->invoice(), 'branch_id' => $branch->id, 'user_id' => $user->id, 'customer_id' => $customer?->id,
                'cash_session_id' => $session?->id, 'status' => SaleInvoice::COMPLETED, 'order_type' => 'in_store', 'source' => 'repair',
                'repair_ticket_id' => $ticket->id, 'subtotal' => Money::round($t['parts_total'] + $t['labor']), 'service_total' => $t['labor'],
                'discount' => $t['discount'], 'total' => $total, 'paid_amount' => $paid, 'due_amount' => $due,
                'payment_status' => Money::isZero($due) ? SaleInvoice::PAID : (Money::isZero($paid) ? SaleInvoice::UNPAID : SaleInvoice::PARTIAL),
                'cost_total' => Money::round($t['parts_cost'] + $t['scrap_cost']),
                'notes' => trim(__('صيانة :number — :device', ['number' => $ticket->number, 'device' => $ticket->device_model]).' '.($data['notes'] ?? '')),
            ]);

            foreach ($parts as $p) {
                $invoice->items()->create([
                    'product_id' => $p->product_id, 'quantity' => $p->quantity, 'unit_price' => $p->unit_price, 'unit_cost' => $p->unit_cost, 'discount' => 0,
                    'line_total' => Money::round($p->quantity * $p->unit_price),
                    'warranty_days' => $warrantyDays ?? 0, 'warranty_until' => $warrantyDays ? $today->copy()->addDays($warrantyDays)->toDateString() : null,
                    'warranty_terms' => $terms,
                ]);
            }

            // the deposit becomes payment of this invoice; the excess is given back
            $ticket->payments()->whereNull('sale_invoice_id')->update(['sale_invoice_id' => $invoice->id]);
            $excess = Money::round($deposit - $applied);
            if ($excess > 0) {
                $this->refundDeposit($ticket, $excess, $user, $session, $invoice->id, __('فرق العربون'));
            }
            foreach ($payments as $p) {
                $invoice->payments()->create([
                    'branch_id' => $branch->id, 'user_id' => $user->id, 'cash_session_id' => $session?->id, 'customer_id' => $customer?->id,
                    'repair_ticket_id' => $ticket->id, 'method' => $p['method'], 'amount' => $p['amount'], 'reference' => $p['reference'] ?? $ticket->number,
                ]);
            }
            if ($customer) {
                $this->accounts->debit($customer, $total, 'sale', $invoice, $user, $branch->id, $invoice->number);
                if ($paid > 0) {
                    $this->accounts->credit($customer, $paid, 'sale_payment', $invoice, $user, $branch->id, $invoice->number);
                }
            }

            $ticket->update([
                'status' => RepairTicket::DELIVERED, 'sale_invoice_id' => $invoice->id, 'delivered_at' => $today, 'delivered_by' => $user->id, 'deposit' => $applied,
                'warranty_days' => $warrantyDays, 'warranty_terms' => $terms,
                'warranty_start' => $warrantyDays ? $today->toDateString() : null, 'warranty_end' => $warrantyDays ? $today->copy()->addDays($warrantyDays)->toDateString() : null,
            ]);
            $this->logger->change('repair.delivered', $ticket, ['status' => RepairTicket::READY], ['status' => RepairTicket::DELIVERED],
                ['number' => $ticket->number, 'invoice' => $invoice->number, 'total' => $total, 'deposit' => $applied, 'profit' => $t['profit'], 'change' => $change]);

            $ticket->setAttribute('change_due', $change);

            return $ticket;
        });
    }

    /** Cancel / reject: reserved parts released, consumed parts back to stock, the deposit refunded. Pending scraps stay for a decision. */
    public function cancel(RepairTicket $ticket, string $reason, User $user, bool $refund = true): RepairTicket
    {
        $this->guard->require('repairs');

        return DB::transaction(function () use ($ticket, $reason, $user, $refund) {
            $ticket = $this->lockOpen($ticket);
            $from = $ticket->status;
            foreach ($ticket->parts()->with('product')->whereIn('status', [RepairTicketPart::RESERVED, RepairTicketPart::CONSUMED])->get() as $part) {
                if ($part->status === RepairTicketPart::RESERVED) {
                    $this->unreserve($ticket->branch_id, $part->product_id, (float) $part->quantity);
                } else {
                    $this->inventory->increase($ticket->branch_id, $part->product, (float) $part->quantity, (float) $part->unit_cost, 'repair_return', $ticket, $user, mb_substr($ticket->number.' — '.$reason, 0, 255));
                }
                $part->update(['status' => RepairTicketPart::RELEASED, 'released_at' => now()]);
            }
            $deposit = Money::round((float) $ticket->deposit);
            if ($deposit > 0 && $refund) {
                $session = $this->cash->sessionFor($user, $ticket->branch_id, $ticket->payments()->whereNull('sale_invoice_id')->where('method', Payment::CASH)->exists());
                $this->refundDeposit($ticket, $deposit, $user, $session, null, $reason);
            }
            $ticket->update(['status' => RepairTicket::CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => $user->id, 'cancel_reason' => $reason, 'deposit' => $refund ? 0 : $deposit]);
            $this->logger->change('repair.cancelled', $ticket, ['status' => $from], ['status' => RepairTicket::CANCELLED], ['number' => $ticket->number, 'reason' => $reason, 'refunded' => $refund ? $deposit : 0]);

            return $ticket;
        });
    }

    // ------------------------------------------------------------------ figures

    /** parts_total / parts_cost: reserved + consumed lines; scrap_cost: approved damaged parts. */
    public function totals(RepairTicket $ticket): array
    {
        $parts = $ticket->relationLoaded('parts') ? $ticket->parts : $ticket->parts()->get();
        $live = $parts->whereIn('status', [RepairTicketPart::RESERVED, RepairTicketPart::CONSUMED]);
        $scraps = $ticket->relationLoaded('scraps') ? $ticket->scraps : $ticket->scraps()->get();

        $partsTotal = Money::round($live->sum(fn ($p) => $p->quantity * $p->unit_price));
        $partsCost = Money::round($live->sum(fn ($p) => $p->quantity * $p->unit_cost));
        $scrapCost = Money::round($scraps->where('status', RepairScrap::APPROVED)->sum(fn ($s) => $s->quantity * $s->unit_cost));
        $labor = Money::round((float) $ticket->labor);
        $discount = Money::round((float) $ticket->discount);
        $total = Money::round($labor + $partsTotal - $discount);
        $deposit = Money::round((float) $ticket->deposit);

        return [
            'parts_total' => $partsTotal, 'parts_cost' => $partsCost, 'scrap_cost' => $scrapCost, 'labor' => $labor, 'discount' => $discount,
            'total' => $total, 'deposit' => $deposit, 'remaining' => Money::round(max($total - $deposit, 0)),
            'profit' => Money::round($total - $partsCost - $scrapCost),
        ];
    }

    // ------------------------------------------------------------------ internals

    protected function consumeParts(RepairTicket $ticket, User $user): void
    {
        foreach ($ticket->parts()->with('product')->where('status', RepairTicketPart::RESERVED)->lockForUpdate()->get() as $part) {
            $this->unreserve($ticket->branch_id, $part->product_id, (float) $part->quantity);
            $unitCost = $this->inventory->decrease($ticket->branch_id, $part->product, (float) $part->quantity, 'repair', $ticket, $user, $ticket->number, false);
            $part->update(['status' => RepairTicketPart::CONSUMED, 'unit_cost' => Money::round($unitCost), 'consumed_at' => now()]);
        }
        $this->logger->log('repair.parts_consumed', $ticket, ['number' => $ticket->number]);
    }

    protected function unreserve(int $branchId, int $productId, float $qty): void
    {
        $stock = $this->inventory->lockStock($branchId, $productId);
        $stock->reserved_quantity = Money::round(max((float) $stock->reserved_quantity - $qty, 0));
        $stock->save();
    }

    protected function takeDeposit(RepairTicket $ticket, float $amount, string $method, User $user, ?string $reference = null): void
    {
        if ($amount <= 0) {
            throw new BusinessException(__('المبلغ يجب أن يكون أكبر من صفر'), 'invalid_amount', 422);
        }
        if (! in_array($method, config('xpos.payment_methods'), true)) {
            throw new BusinessException(__('طريقة دفع غير مدعومة: ').$method, 'invalid_payment_method');
        }
        $session = $this->cash->sessionFor($user, $ticket->branch_id, $method === Payment::CASH);
        $ticket->payments()->create([
            'branch_id' => $ticket->branch_id, 'user_id' => $user->id, 'cash_session_id' => $session?->id, 'customer_id' => $ticket->customer_id,
            'method' => $method, 'amount' => $amount, 'reference' => $reference,
        ]);
        $ticket->update(['deposit' => Money::round((float) $ticket->deposit + $amount)]);
    }

    /** Gives back $amount of the deposit, cash first (negative payments on the ticket). */
    protected function refundDeposit(RepairTicket $ticket, float $amount, User $user, $session, ?int $invoiceId, string $reason): void
    {
        $byMethod = $ticket->payments()->get()->groupBy('method')->map(fn ($g) => Money::round($g->sum('amount')))->sortByDesc(fn ($v, $m) => $m === Payment::CASH ? 1 : 0);
        $left = $amount;
        foreach ($byMethod as $method => $held) {
            $cut = Money::round(min($held, $left));
            if ($cut <= 0) {
                continue;
            }
            $ticket->payments()->create([
                'branch_id' => $ticket->branch_id, 'user_id' => $user->id, 'cash_session_id' => $session?->id, 'customer_id' => $ticket->customer_id,
                'sale_invoice_id' => $invoiceId, 'method' => $method, 'amount' => -$cut, 'reference' => Payment::refundReference($reason),
            ]);
            $left = Money::round($left - $cut);
        }
    }

    /** Below cost needs sales.price_override or a one-time manager approval (same flow as the POS). */
    protected function assertMargin(RepairTicket $ticket, Product $product, float $price, float $cost, ?string $token, User $user): void
    {
        if ($cost <= 0 || $price >= $cost - 0.0005 || $user->hasPermission('sales.price_override')) {
            return;
        }
        $control = app(ControlService::class);
        $line = ['product_id' => $product->id, 'product' => $product->name, 'imei' => null, 'list_price' => $price, 'price' => $price, 'net' => $price, 'cost' => Money::round($cost), 'manual' => true, 'below_cost' => true];
        $override = $control->findOverride($token, $user, $ticket->branch_id);
        if (! $override) {
            throw new BusinessException(__('البيع بأقل من التكلفة يحتاج موافقة المدير'), 'manager_override_required', 403,
                ['lines' => [$user->hasPermission('products.view_cost') ? $line : array_diff_key($line, ['cost' => 1, 'net' => 1])]]);
        }
        $control->consumeOverride($override, $ticket, $user, [$line], '/repairs?search='.$ticket->number);
    }

    protected function listPrice(Product $product, BranchStock $stock): float
    {
        return Money::round((float) ($stock->sale_price ?? $product->sale_price));
    }

    protected function assertTotals(RepairTicket $ticket): void
    {
        $ticket->unsetRelation('parts');
        $t = $this->totals($ticket);
        if ($t['labor'] < 0 || $t['discount'] < 0 || $t['total'] < 0) {
            throw new BusinessException(__('الخصم أكبر من قيمة الفاتورة'), 'invalid_discount');
        }
    }

    protected function lockOpen(RepairTicket $ticket): RepairTicket
    {
        $ticket = RepairTicket::query()->lockForUpdate()->findOrFail($ticket->id);
        if (! $ticket->isOpen()) {
            throw new BusinessException(__('التذكرة مغلقة (:status)', ['status' => RepairTicket::statusLabel($ticket->status)]), 'ticket_closed', 409);
        }

        return $ticket;
    }

    protected function lockEditable(RepairTicket $ticket): RepairTicket
    {
        $ticket = $this->lockOpen($ticket);
        if (! $ticket->partsEditable()) {
            throw new BusinessException(__('لا يمكن تعديل القطع بعد اكتمال الإصلاح، أعد التذكرة إلى «قيد الإصلاح» أولاً'), 'parts_locked', 409);
        }

        return $ticket;
    }

    protected function resolveCustomer(array $data): ?Customer
    {
        if (! empty($data['customer_id'])) {
            return Customer::query()->find($data['customer_id']) ?? throw new BusinessException(__('العميل غير موجود'), 'customer_not_found', 404);
        }
        $phone = trim((string) ($data['customer_phone'] ?? ''));

        return $phone !== '' ? Customer::query()->where('phone', $phone)->orWhere('phone_alt', $phone)->first() : null;
    }

    protected function assertTechnician(?int $id, int $branchId): void
    {
        if (! $id) {
            return;
        }
        $tech = User::query()->where('is_active', true)->find($id);
        if (! $tech || ! $tech->canAccessBranch($branchId) || ! ($tech->hasPermission('repairs.parts') || $tech->hasPermission('repairs.manage'))) {
            throw new BusinessException(__('الفني غير صالح لهذا الفرع'), 'invalid_technician', 422);
        }
    }

    protected function code(?string $v): ?string
    {
        $v = strtoupper(preg_replace('/\s+/', '', (string) $v));

        return $v !== '' ? $v : null;
    }

    /** Only known checks, each ok | fault | na. */
    protected function checklist(array $in): ?array
    {
        $out = [];
        foreach (RepairTicket::CHECKS as $k) {
            if (isset($in[$k]) && in_array($in[$k], ['ok', 'fault', 'na'], true)) {
                $out[$k] = $in[$k];
            }
        }

        return $out ?: null;
    }

    /** For the warranty lookup. */
    public static function warrantyState(RepairTicket $t): ?array
    {
        if (! $t->warranty_end) {
            return null;
        }
        $end = Carbon::parse($t->warranty_end)->endOfDay();

        return ['days' => $t->warranty_days, 'start' => $t->warranty_start?->toDateString(), 'until' => $t->warranty_end->toDateString(),
            'active' => $end->isFuture(), 'days_left' => max((int) ceil(now()->diffInDays($end, false)), 0), 'terms' => $t->warranty_terms];
    }
}
