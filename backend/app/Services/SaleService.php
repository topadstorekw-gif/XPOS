<?php

namespace App\Services;

use App\Services\License\LicenseGuard;
use App\Events\SaleCompleted;
use App\Exceptions\BusinessException;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductImei;
use App\Models\ReceiptAllocation;
use App\Models\SaleInvoice;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Point of sale: checkout, void (delete) and edit-after-issue.
 *
 * Checkout payload:
 * [
 *   branch_id, customer_id?, discount? (invoice level), notes?, send_whatsapp? (bool),
 *   order_type? (in_store|pickup|delivery), delivery_address? (required for delivery),
 *   items:    [ { product_id, quantity?, unit_price?, discount?, imeis?: [...], warranty_days? (0 = none; used devices: 7 / 30 / 60 / custom), warranty_terms? } ],
 *   override_token? — one-time manager approval (POST /auth/manager-override) for a manual price or selling below cost,
 *   payments: [ { method: cash|knet|transfer|wamd|link, amount, reference? } ]   // empty = fully deferred (credit)
 * ]
 * Any unpaid remainder is posted to the customer's account (partial / deferred payment).
 */
class SaleService
{
    public function __construct(
        protected LicenseGuard $guard,
        protected InventoryService $inventory,
        protected ImeiService $imeis,
        protected CustomerAccountService $accounts,
        protected CashSessionService $cash,
        protected NumberGenerator $numbers,
        protected ActivityLogger $logger,
    ) {}

    public function checkout(array $data, User $user): array
    {
        $this->guard->require('sales');
        $result = DB::transaction(function () use ($data, $user) {
            $branch = Branch::query()->findOrFail($data['branch_id']);
            if (! $branch->is_active) {
                throw new BusinessException(__('الفرع موقوف — لا يمكن البيع حالياً، والبيانات محفوظة'), 'branch_inactive', 409);
            }

            $invoice = new SaleInvoice([
                'number' => $this->numbers->invoice(),
                'branch_id' => $branch->id,
                'user_id' => $user->id,
                'status' => SaleInvoice::COMPLETED,
                'notes' => $data['notes'] ?? null,
                'order_type' => $data['order_type'] ?? 'in_store',
                'source' => $data['source'] ?? 'pos',
                'delivery_address' => ($data['order_type'] ?? null) === 'delivery' ? ($data['delivery_address'] ?? null) : null,
            ]);

            $change = $this->apply($invoice, $data, $user);

            return ['invoice' => $invoice, 'change' => $change];
        });

        event(new SaleCompleted($result['invoice'], (bool) ($data['send_whatsapp'] ?? config('xpos.whatsapp.auto_send'))));

        return [
            'invoice' => $result['invoice']->fresh(['items.product:id,name,name_en,barcode', 'items.imei:id,imei,imei2,serial', 'payments', 'customer:id,name,phone,balance', 'user:id,name', 'branch:id,code,name']),
            'change_due' => $result['change'],
            'public_url' => $result['invoice']->publicUrl(),
        ];
    }

    /**
     * Edit an issued invoice (sensitive permission): reverses its effects, then re-applies the new payload.
     * Lines that stay (same device / product) keep the warranty chosen at sale — days, end date and terms —
     * unless the request sends warranty_days / warranty_terms for them.
     */
    public function update(SaleInvoice $invoice, array $data, User $user): SaleInvoice
    {
        $this->guard->require('sales');
        return DB::transaction(function () use ($invoice, $data, $user) {
            $invoice = SaleInvoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $this->assertEditable($invoice);

            $before = $invoice->load('items', 'payments')->toArray();
            // the warranty chosen at sale (days, end date, terms) of the lines already on the invoice:
            // a line that stays (same device / product) keeps it unless the request sends new values (see keptWarranty)
            $previous = $invoice->items->sortBy('id')->map(fn ($it) => [
                'product_id' => (int) $it->product_id,
                'product_imei_id' => $it->product_imei_id ? (int) $it->product_imei_id : null,
                'warranty_days' => $it->warranty_days,
                'warranty_until' => $it->warranty_until?->toDateString(),
                'warranty_terms' => $it->warranty_terms,
            ])->values()->all();
            $this->reverse($invoice, $user, 'sale_edit', __('تعديل الفاتورة'));
            $invoice->items()->delete();

            $data['branch_id'] = $invoice->branch_id; // branch cannot change
            $invoice->fill(['notes' => $data['notes'] ?? $invoice->notes, 'edited_at' => now(), 'edited_by' => $user->id]);
            $this->apply($invoice, $data, $user, $previous);

            $after = $invoice->fresh(['items', 'payments'])->toArray();
            $this->logger->change('sale.updated', $invoice, $before, $after, ['reason' => $data['edit_reason'] ?? null]);

            return $invoice->fresh(['items.product:id,name,name_en', 'items.imei:id,imei,imei2,serial', 'payments', 'customer:id,name,balance']);
        });
    }

    /** Void (= delete) an invoice: stock and IMEIs back, payments refunded, customer debt reversed. */
    public function void(SaleInvoice $invoice, User $user, string $reason): SaleInvoice
    {
        $this->guard->require('sales');
        return DB::transaction(function () use ($invoice, $user, $reason) {
            $invoice = SaleInvoice::query()->lockForUpdate()->findOrFail($invoice->id);
            if ($invoice->status === SaleInvoice::VOIDED) {
                throw new BusinessException(__('الفاتورة ملغاة بالفعل'), 'already_voided');
            }
            if ($invoice->repair_ticket_id) {
                throw new BusinessException(__('فاتورة الصيانة لا تُعدّل أو تُلغى من المبيعات'), 'repair_invoice', 409);
            }
            if ((float) $invoice->returned_total > 0) {
                throw new BusinessException(__('لا يمكن إلغاء فاتورة عليها مرتجعات'), 'invoice_has_returns', 409);
            }

            $this->reverse($invoice, $user, 'sale_void', $reason);

            $invoice->update([
                'status' => SaleInvoice::VOIDED, 'voided_at' => now(), 'voided_by' => $user->id,
                'void_reason' => $reason, 'due_amount' => 0, 'payment_status' => SaleInvoice::PAID,
            ]);
            $this->logger->change('sale.voided', $invoice, ['status' => SaleInvoice::COMPLETED, 'total' => (float) $invoice->total], ['status' => SaleInvoice::VOIDED], ['reason' => $reason]);
            app(ControlService::class)->afterVoid($invoice, $user);

            return $invoice;
        });
    }

    // ---------------------------------------------------------------------
    // Internals
    // ---------------------------------------------------------------------

    /**
     * Builds lines, moves stock & IMEIs, records payments and customer debt. Returns change due.
     * $previous (edit only): the lines the invoice had before, for the warranty they keep.
     */
    protected function apply(SaleInvoice $invoice, array $data, User $user, ?array $previous = null): float
    {
        $branchId = (int) $invoice->branch_id;
        $customer = ! empty($data['customer_id']) ? Customer::query()->lockForUpdate()->findOrFail($data['customer_id']) : null;

        $lines = $this->buildLines($data['items'] ?? [], $branchId, $user, $previous);
        if (empty($lines)) {
            throw new BusinessException(__('الفاتورة لا تحتوي على أصناف'), 'empty_invoice');
        }

        $gross = Money::round(array_sum(array_map(fn ($l) => $l['quantity'] * $l['unit_price'], $lines)));
        $lineDiscounts = Money::round(array_sum(array_column($lines, 'discount')));
        $invoiceDiscount = Money::round($data['discount'] ?? 0);

        if ($invoiceDiscount > 0) {
            $this->assertDiscountAllowed($user, $invoiceDiscount, $gross - $lineDiscounts);
        }

        $total = Money::round($gross - $lineDiscounts - $invoiceDiscount);
        if ($total < 0) {
            throw new BusinessException(__('الخصم أكبر من قيمة الفاتورة'), 'invalid_discount');
        }

        // ---- anti-fraud: manual price / below cost needs the permission or a one-time manager approval
        // (accepted app orders keep the catalogue prices of the order: set internally, never from a request)
        $exceptions = ! empty($data['system_prices']) ? [] : $this->priceExceptions($lines, $invoiceDiscount, $gross - $lineDiscounts, $branchId);
        $override = null;
        if ($exceptions && ! $user->hasPermission('sales.price_override')) {
            $override = app(ControlService::class)->findOverride($data['override_token'] ?? null, $user, $branchId);
            if (! $override) {
                $below = collect($exceptions)->contains('below_cost', true);
                throw new BusinessException($below ? __('البيع بأقل من التكلفة يحتاج موافقة المدير') : __('تعديل السعر يدوياً يحتاج موافقة المدير'),
                    'manager_override_required', 403, ['lines' => $user->hasPermission('products.view_cost') ? $exceptions
                        : array_map(fn ($l) => array_diff_key($l, ['cost' => 1, 'net' => 1]), $exceptions)]);
            }
        }

        // ---- payments -------------------------------------------------------
        [$payments, $paid, $change] = $this->normalizePayments($data['payments'] ?? [], $total);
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

        $hasCash = collect($payments)->contains(fn ($p) => $p['method'] === Payment::CASH);
        $session = $this->cash->sessionFor($user, $branchId, $hasCash);

        $invoice->fill([
            'customer_id' => $customer?->id,
            'cash_session_id' => $session?->id ?? $invoice->cash_session_id,
            'subtotal' => $gross,
            'discount' => Money::round($lineDiscounts + $invoiceDiscount),
            'total' => $total,
            'paid_amount' => $paid,
            'due_amount' => $due,
            'payment_status' => Money::isZero($due) ? SaleInvoice::PAID : (Money::isZero($paid) ? SaleInvoice::UNPAID : SaleInvoice::PARTIAL),
            'cost_total' => 0,
        ]);
        $invoice->save();

        // ---- items, stock, IMEIs ---------------------------------------------
        $costTotal = 0.0;
        foreach ($lines as $line) {
            /** @var Product $product */
            $product = $line['product'];

            if ($line['imei']) {
                /** @var ProductImei $imei */
                $imei = $line['imei'];
                $this->inventory->decrease($branchId, $product, 1, 'sale', $invoice, $user, $imei->imei, false);
                $unitCost = (float) $imei->cost;
            } else {
                $unitCost = $this->inventory->decrease($branchId, $product, (float) $line['quantity'], 'sale', $invoice, $user);
            }

            $item = $invoice->items()->create([
                'product_id' => $product->id,
                'product_imei_id' => $line['imei']?->id,
                'quantity' => $line['quantity'],
                'unit_price' => $line['unit_price'],
                'unit_cost' => $unitCost,
                'discount' => $line['discount'],
                'line_total' => Money::round($line['quantity'] * $line['unit_price'] - $line['discount']),
                'warranty_days' => $line['warranty_days'],
                // a kept line keeps its end date; otherwise: sale date + days (an edit keeps the original sale date)
                'warranty_until' => $line['warranty_days'] ? ($line['warranty_until'] ?? ($invoice->created_at ?? now())->copy()->addDays($line['warranty_days'])->toDateString()) : null,
                'warranty_terms' => $line['warranty_terms'] ?? null,
            ]);
            $costTotal += $unitCost * $line['quantity'];

            if ($line['imei']) {
                $line['imei']->update([
                    'status' => ProductImei::SOLD, 'sale_invoice_id' => $invoice->id, 'sale_item_id' => $item->id,
                    'customer_id' => $customer?->id, 'sold_at' => now(),
                ]);
                $this->imeis->log($line['imei'], 'sold', $invoice, $user);
            }
        }
        $invoice->update(['cost_total' => Money::round($costTotal)]);

        if ($exceptions) {
            if ($override) {
                app(ControlService::class)->consumeOverride($override, $invoice, $user, $exceptions);
            } else {
                $this->logger->log('sales.price_override', $invoice, ['lines' => $exceptions, 'by_permission' => true]);
            }
        }

        foreach ($payments as $p) {
            $invoice->payments()->create([
                'branch_id' => $branchId, 'user_id' => $user->id, 'cash_session_id' => $session?->id,
                'customer_id' => $customer?->id, 'method' => $p['method'], 'amount' => $p['amount'], 'reference' => $p['reference'] ?? null,
            ]);
        }

        // ---- customer statement ---------------------------------------------
        if ($customer) {
            $this->accounts->debit($customer, $total, 'sale', $invoice, $user, $branchId, $invoice->number);
            if ($paid > 0) {
                $this->accounts->credit($customer, $paid, 'sale_payment', $invoice, $user, $branchId, $invoice->number);
            }
        }

        return $change;
    }

    /**
     * Turns request items into validated lines (one line per IMEI for serialized products).
     * $previous (edit only): the invoice's lines before the edit — a device matches its own IMEI row,
     * another product the same product's earlier lines in order (then its first one), for keptWarranty().
     */
    protected function buildLines(array $items, int $branchId, User $user, ?array $previous = null): array
    {
        $products = Product::query()->whereIn('id', array_column($items, 'product_id'))->get()->keyBy('id');
        $branchPrices = \App\Models\BranchStock::query()->where('branch_id', $branchId)
            ->whereIn('product_id', $products->keys())->pluck('sale_price', 'product_id');

        $prevDevices = [];
        $prevProducts = [];
        foreach ($previous ?? [] as $p) {
            if ($p['product_imei_id']) {
                $prevDevices[$p['product_imei_id']] = $p;
            } else {
                $prevProducts[$p['product_id']][] = $p;
            }
        }
        $taken = [];

        $lines = [];
        foreach ($items as $idx => $item) {
            $product = $products[$item['product_id']] ?? throw new BusinessException(__('منتج غير موجود'), 'product_not_found', 422, ['item' => $idx]);
            if (! $product->is_active) {
                throw new BusinessException(__('المنتج :name غير مفعل', ['name' => $product->name]), 'product_inactive');
            }

            if ($product->is_spare_part && ! $product->sellable_in_pos) {
                throw new BusinessException(__('القطعة :name مخصصة للصيانة فقط ولا تُباع في نقطة البيع', ['name' => $product->name]), 'not_sellable_in_pos', 422, ['item' => $idx]);
            }
            $listPrice = (float) ($branchPrices[$product->id] ?? $product->sale_price);
            $price = Money::round($item['unit_price'] ?? $listPrice);
            // technician / wholesale price of a spare part: a price tier of its own (needs the discount permission, not a manual price)
            if ($product->is_spare_part && $product->technician_price !== null && abs($price - (float) $product->technician_price) < 0.0005 && $price < $listPrice) {
                if (! $user->hasPermission('sales.discount')) {
                    throw new BusinessException(__('ليس لديك صلاحية تخفيض السعر'), 'forbidden', 403);
                }
                $listPrice = (float) $product->technician_price;
            }
            $discount = Money::round($item['discount'] ?? 0);
            $warranty = isset($item['warranty_days']) && $item['warranty_days'] !== '' ? max(min((int) $item['warranty_days'], 3650), 0) : null;
            $terms = $warranty ? (trim((string) ($item['warranty_terms'] ?? '')) ?: null) : null;

            if ($price < $listPrice - 0.0005 && ! $user->hasPermission('sales.discount')) {
                throw new BusinessException(__('ليس لديك صلاحية تخفيض السعر'), 'forbidden', 403);
            }
            if ($product->min_sale_price !== null && $price < (float) $product->min_sale_price - 0.0005 && ! $user->hasPermission('sales.below_min_price')) {
                throw new BusinessException(__('سعر :name أقل من الحد الأدنى المسموح', ['name' => $product->name]), 'below_min_price', 403);
            }

            if ($product->tracks_imei) {
                $list = $item['imeis'] ?? [];
                if (empty($list)) {
                    throw new BusinessException(__('يجب مسح / اختيار IMEI للمنتج :name', ['name' => $product->name]), 'imei_required', 422, ['item' => $idx]);
                }
                $rows = $this->imeis->lockAvailable($product->id, $branchId, $list);
                $qty = count($rows);
                if ($discount > 0) {
                    $this->assertDiscountAllowed($user, $discount, $price * $qty);
                }
                $perUnit = Money::round($discount / $qty);
                foreach ($rows->values() as $n => $imei) {
                    $lineDiscount = $n === $qty - 1 ? Money::round($discount - $perUnit * ($qty - 1)) : $perUnit;
                    $w = $this->keptWarranty($prevDevices[$imei->id] ?? null, $item, $warranty, $terms);
                    $lines[] = ['product' => $product, 'imei' => $imei, 'quantity' => 1, 'unit_price' => $price, 'discount' => $lineDiscount, 'list_price' => $listPrice,
                        'warranty_days' => $w['days'], 'warranty_until' => $w['until'], 'warranty_terms' => $w['terms']];
                }
            } else {
                $qty = (float) ($item['quantity'] ?? 1);
                if ($qty <= 0) {
                    throw new BusinessException(__('الكمية يجب أن تكون أكبر من صفر'), 'invalid_quantity');
                }
                if ($discount > 0) {
                    $this->assertDiscountAllowed($user, $discount, $price * $qty);
                }
                $old = null;
                if (! empty($prevProducts[$product->id])) {
                    $n = $taken[$product->id] ?? 0;
                    $old = $prevProducts[$product->id][$n] ?? $prevProducts[$product->id][0];
                    $taken[$product->id] = $n + 1;
                }
                $w = $this->keptWarranty($old, $item, $warranty, $terms);
                $lines[] = ['product' => $product, 'imei' => null, 'quantity' => $qty, 'unit_price' => $price, 'discount' => $discount, 'list_price' => $listPrice,
                    'warranty_days' => $w['days'], 'warranty_until' => $w['until'], 'warranty_terms' => $w['terms']];
            }
        }

        return $lines;
    }

    /**
     * Warranty of one line. A new line (checkout, or a line added by an edit): as sent.
     * A line already on the invoice (edit): keeps the warranty chosen at sale — days, end date and terms —
     * for each key the request leaves out; a key sent (even empty) replaces it as at checkout
     * (warranty_days null = the product's default warranty, 0 = none; warranty_terms '' / null = no terms).
     * Terms exist only with a warranty. The same period keeps the same end date (not re-dated by the edit).
     *
     * @return array{days: ?int, until: ?string, terms: ?string}
     */
    protected function keptWarranty(?array $old, array $item, ?int $days, ?string $terms): array
    {
        if ($old === null) {
            return ['days' => $days, 'until' => null, 'terms' => $terms];
        }
        if (! array_key_exists('warranty_days', $item)) {
            $days = $old['warranty_days'];
        }
        $terms = array_key_exists('warranty_terms', $item)
            ? (trim((string) ($item['warranty_terms'] ?? '')) ?: null)
            : $old['warranty_terms'];

        return [
            'days' => $days,
            'until' => $days && $days === $old['warranty_days'] ? $old['warranty_until'] : null,
            'terms' => $days ? $terms : null,
        ];
    }

    /**
     * Lines sold at a manually changed price, or whose net price (after line + invoice discount) is below cost.
     * Cost = the device's purchase cost (IMEI) or the branch average cost.
     */
    protected function priceExceptions(array $lines, float $invoiceDiscount, float $netBeforeInvoiceDiscount, int $branchId): array
    {
        $avg = \App\Models\BranchStock::query()->where('branch_id', $branchId)
            ->whereIn('product_id', array_map(fn ($l) => $l['product']->id, $lines))->pluck('avg_cost', 'product_id');
        $out = [];
        foreach ($lines as $l) {
            $lineNet = $l['quantity'] * $l['unit_price'] - $l['discount'];
            $share = $netBeforeInvoiceDiscount > 0 ? $invoiceDiscount * ($lineNet / $netBeforeInvoiceDiscount) : 0;
            $net = $l['quantity'] > 0 ? ($lineNet - $share) / $l['quantity'] : 0;
            $cost = $l['imei'] ? (float) $l['imei']->cost : (float) ($avg[$l['product']->id] ?? $l['product']->cost_price);
            $manual = abs($l['unit_price'] - $l['list_price']) > 0.0005;
            $below = $cost > 0 && $net < $cost - 0.0005;
            if ($manual || $below) {
                $out[] = [
                    'product_id' => $l['product']->id, 'product' => $l['product']->name, 'imei' => $l['imei']?->imei,
                    'list_price' => Money::round($l['list_price']), 'price' => Money::round($l['unit_price']), 'net' => Money::round($net),
                    'cost' => Money::round($cost), 'manual' => $manual, 'below_cost' => $below,
                ];
            }
        }

        return $out;
    }

    protected function assertDiscountAllowed(User $user, float $discount, float $base): void
    {
        if (! $user->hasPermission('sales.discount')) {
            throw new BusinessException(__('ليس لديك صلاحية منح خصم'), 'forbidden', 403);
        }
        if ($discount > $base + 0.0005) {
            throw new BusinessException(__('الخصم أكبر من القيمة'), 'invalid_discount');
        }

        $max = (float) config('xpos.max_cashier_discount_percent');
        if (! $user->hasPermission('sales.below_min_price') && $base > 0 && ($discount / $base) * 100 > $max + 0.0001) {
            throw new BusinessException(__('الحد الأقصى للخصم المسموح لك :max%', ['max' => $max]), 'discount_limit', 403);
        }
    }

    /** @return array{0: array, 1: float, 2: float} [payments, paid, change] */
    public function normalizePayments(array $payments, float $total): array
    {
        $allowed = config('xpos.payment_methods');
        $clean = [];
        foreach ($payments as $p) {
            if (! in_array($p['method'] ?? null, $allowed, true)) {
                throw new BusinessException(__('طريقة دفع غير مدعومة: ').($p['method'] ?? ''), 'invalid_payment_method');
            }
            $amount = Money::round($p['amount'] ?? 0);
            if ($amount <= 0) {
                continue;
            }
            $clean[] = ['method' => $p['method'], 'amount' => $amount, 'reference' => $p['reference'] ?? null];
        }

        $tendered = Money::round(array_sum(array_column($clean, 'amount')));
        $change = 0.0;

        if ($tendered > $total) {
            $change = Money::round($tendered - $total);
            $cashTotal = array_sum(array_map(fn ($p) => $p['method'] === Payment::CASH ? $p['amount'] : 0, $clean));
            if ($change > $cashTotal + 0.0005) {
                throw new BusinessException(__('المبلغ المدفوع إلكترونياً أكبر من قيمة الفاتورة'), 'overpayment');
            }
            // Keep only the net cash actually retained
            $remaining = $change;
            foreach ($clean as &$p) {
                if ($p['method'] === Payment::CASH && $remaining > 0) {
                    $cut = min($p['amount'], $remaining);
                    $p['amount'] = Money::round($p['amount'] - $cut);
                    $remaining = Money::round($remaining - $cut);
                }
            }
            unset($p);
            $clean = array_values(array_filter($clean, fn ($p) => $p['amount'] > 0));
        }

        $paid = Money::round(min($tendered, $total));

        return [$clean, $paid, $change];
    }

    protected function assertEditable(SaleInvoice $invoice): void
    {
        if ($invoice->repair_ticket_id) {
            throw new BusinessException(__('فاتورة الصيانة لا تُعدّل أو تُلغى من المبيعات'), 'repair_invoice', 409);
        }
        if ($invoice->status !== SaleInvoice::COMPLETED) {
            throw new BusinessException(__('لا يمكن تعديل فاتورة ملغاة'), 'invoice_voided');
        }
        if ((float) $invoice->returned_total > 0) {
            throw new BusinessException(__('لا يمكن تعديل فاتورة عليها مرتجعات'), 'invoice_has_returns', 409);
        }
        if (ReceiptAllocation::query()->where('sale_invoice_id', $invoice->id)->exists()) {
            throw new BusinessException(__('لا يمكن تعديل فاتورة عليها سندات قبض، قم بإلغائها وإصدار فاتورة جديدة'), 'invoice_has_receipts');
        }
    }

    /** Undo stock, IMEIs, payments and customer debt of an invoice. */
    protected function reverse(SaleInvoice $invoice, User $user, string $type, string $reason): void
    {
        $invoice->loadMissing('items.product', 'items.imei');

        foreach ($invoice->items as $item) {
            $this->inventory->increase($invoice->branch_id, $item->product, (float) $item->quantity, (float) $item->unit_cost, $type, $invoice, $user, $reason);

            if ($item->imei) {
                $item->imei->update([
                    'status' => ProductImei::IN_STOCK, 'branch_id' => $invoice->branch_id,
                    'sale_invoice_id' => null, 'sale_item_id' => null, 'customer_id' => null, 'sold_at' => null,
                ]);
                $this->imeis->log($item->imei, $type === 'sale_void' ? 'sale_voided' : 'sale_edited', $invoice, $user, [
                    'customer_id' => $invoice->customer_id, 'notes' => $reason,
                ]);
            }
        }

        // Refund the money taken at the counter (receipts paid later stay as customer credit)
        $direct = $invoice->payments()->get()->groupBy('method')->map(fn ($g) => Money::round($g->sum('amount')));
        $session = null;
        foreach ($direct as $method => $amount) {
            if ($amount <= 0) {
                continue;
            }
            $session ??= $this->cash->sessionFor($user, $invoice->branch_id, $method === Payment::CASH);
            $invoice->payments()->create([
                'branch_id' => $invoice->branch_id, 'user_id' => $user->id, 'cash_session_id' => $session?->id,
                'customer_id' => $invoice->customer_id, 'method' => $method, 'amount' => -$amount, 'reference' => Payment::refundReference($reason),
            ]);
        }

        if ($invoice->customer_id) {
            $customer = Customer::findOrFail($invoice->customer_id);
            $directPaid = Money::round($direct->sum());
            $reverseDebt = Money::round((float) $invoice->total - $directPaid);
            if ($reverseDebt > 0) {
                $this->accounts->credit($customer, $reverseDebt, $type, $invoice, $user, $invoice->branch_id, $reason);
            }
        }
    }
}
