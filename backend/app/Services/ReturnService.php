<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductImei;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseReturn;
use App\Models\SaleInvoice;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Models\Supplier;
use App\Models\User;
use App\Services\License\LicenseGuard;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Returns & warranty (RMA).
 *
 * Sales return: full or partial, per line. The returned value first clears the invoice's unpaid part,
 * the rest is refunded cash (from the active shift) / electronically or kept as customer credit.
 * Condition of each returned unit:
 *   resellable → back to sellable stock (IMEI in_stock)
 *   inspection → IMEI "inspection", not sellable until a manager releases it
 *   defective  → IMEI "defective", out of stock
 *
 * Purchase return: units / IMEIs leave stock back to the supplier, the supplier balance is debited.
 */
class ReturnService
{
    public function __construct(
        protected LicenseGuard $guard,
        protected InventoryService $inventory,
        protected ImeiService $imeis,
        protected CustomerAccountService $accounts,
        protected SupplierAccountService $suppliers,
        protected CashSessionService $cash,
        protected NumberGenerator $numbers,
        protected ActivityLogger $logger,
    ) {}

    /**
     * $data = [sale_invoice_id, refund_method: cash|knet|transfer|wamd|link|credit, reason, notes?,
     *          items: [{sale_item_id, quantity?, condition: resellable|inspection|defective}]]
     */
    public function saleReturn(array $data, User $user): SaleReturn
    {
        $this->guard->require('sales');

        return DB::transaction(function () use ($data, $user) {
            $invoice = SaleInvoice::query()->lockForUpdate()->findOrFail($data['sale_invoice_id']);
            if ($invoice->status !== SaleInvoice::COMPLETED) {
                throw new BusinessException(__('لا يمكن إرجاع فاتورة ملغاة'), 'invoice_voided', 409);
            }
            if ($invoice->repair_ticket_id) {
                throw new BusinessException(__('فاتورة الصيانة لا تُرجع من المرتجعات؛ القطع المركبة تُعالج من قسم الصيانة'), 'repair_invoice', 409);
            }
            if (! $user->canAccessBranch($invoice->branch_id)) {
                throw new BusinessException(__('لا تملك صلاحية الوصول لهذا الفرع'), 'branch_forbidden', 403);
            }

            $items = SaleItem::query()->where('sale_invoice_id', $invoice->id)->lockForUpdate()->get()->keyBy('id');
            $linesTotal = (float) $items->sum('line_total');
            // Invoice-level discount spread over the lines
            $factor = $linesTotal > 0 ? (float) $invoice->total / $linesTotal : 1;

            $return = SaleReturn::create([
                'number' => $this->numbers->next('RET', Branch::find($invoice->branch_id)),
                'branch_id' => $invoice->branch_id, 'sale_invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id,
                'user_id' => $user->id, 'refund_method' => $data['refund_method'], 'reason' => $data['reason'], 'notes' => $data['notes'] ?? null,
            ]);

            $total = 0.0;
            $cost = 0.0;
            $seen = [];
            foreach ($data['items'] as $idx => $row) {
                $item = $items->get((int) $row['sale_item_id'])
                    ?? throw new BusinessException(__('الصنف لا يتبع هذه الفاتورة'), 'item_not_in_invoice', 422, ['item' => $idx]);
                if (isset($seen[$item->id])) {
                    throw new BusinessException(__('الصنف مكرر في طلب الإرجاع'), 'duplicate_item', 422, ['item' => $idx]);
                }
                $seen[$item->id] = true;

                $left = Money::round((float) $item->quantity - (float) $item->returned_quantity);
                $qty = $item->product_imei_id ? 1.0 : (float) ($row['quantity'] ?? $left);
                if ($qty <= 0 || $qty > $left + 0.0005) {
                    throw new BusinessException(__('الكمية المرتجعة أكبر من المتبقي في الفاتورة (:left)', ['left' => $left]), 'return_exceeds_sold', 409, ['item' => $idx]);
                }
                $condition = $row['condition'] ?? 'resellable';
                $value = Money::round((float) $item->line_total / (float) $item->quantity * $qty * $factor);
                $product = Product::withTrashed()->findOrFail($item->product_id);

                $imei = null;
                if ($item->product_imei_id) {
                    $imei = ProductImei::query()->lockForUpdate()->findOrFail($item->product_imei_id);
                    if ($imei->status !== ProductImei::SOLD || (int) $imei->sale_invoice_id !== (int) $invoice->id) {
                        throw new BusinessException(__('IMEI :imei لم يعد مرتبطاً بهذه الفاتورة', ['imei' => $imei->imei]), 'imei_state_conflict', 409);
                    }
                }

                if ($condition === 'resellable') {
                    $this->inventory->increase($invoice->branch_id, $product, $qty, (float) $item->unit_cost, 'sale_return', $return, $user, $imei?->imei);
                }
                if ($imei) {
                    $imei->update([
                        'status' => match ($condition) {
                            'resellable' => ProductImei::IN_STOCK,
                            'inspection' => ProductImei::RETURNED_INSPECT,
                            default => ProductImei::DEFECTIVE,
                        },
                        'branch_id' => $invoice->branch_id, 'sale_invoice_id' => null, 'sale_item_id' => null, 'sold_at' => null,
                    ]);
                    $this->imeis->log($imei, 'returned', $return, $user, [
                        'customer_id' => $invoice->customer_id, 'notes' => "{$condition}: {$data['reason']}",
                    ]);
                    $imei->update(['customer_id' => null]);
                }

                $return->items()->create([
                    'sale_item_id' => $item->id, 'product_id' => $product->id, 'product_imei_id' => $imei?->id,
                    'quantity' => $qty, 'unit_price' => (float) $item->unit_price, 'unit_cost' => (float) $item->unit_cost,
                    'line_total' => $value, 'condition' => $condition,
                ]);
                $item->update(['returned_quantity' => Money::round((float) $item->returned_quantity + $qty)]);
                $total += $value;
                $cost += (float) $item->unit_cost * $qty;
            }

            $total = Money::round(min($total, (float) $invoice->total - (float) $invoice->returned_total));
            if ($total < 0) {
                throw new BusinessException(__('قيمة المرتجع غير صحيحة'), 'invalid_return');
            }

            // 1) clear what the customer still owes on this invoice
            $debtReduced = Money::round(min($total, (float) $invoice->due_amount));
            // 2) refund the rest
            $refund = Money::round($total - $debtReduced);
            $customer = $invoice->customer_id ? Customer::query()->lockForUpdate()->find($invoice->customer_id) : null;

            if ($debtReduced > 0 && $customer) {
                $this->accounts->credit($customer, $debtReduced, 'sale_return', $return, $user, $invoice->branch_id, $return->number);
            }

            $session = null;
            if ($refund > 0) {
                if ($data['refund_method'] === 'credit') {
                    if (! $customer) {
                        throw new BusinessException(__('الاسترداد كرصيد يتطلب فاتورة عليها عميل'), 'customer_required');
                    }
                    $this->accounts->credit($customer, $refund, 'sale_return', $return, $user, $invoice->branch_id, $return->number.__(' — رصيد للعميل'));
                } else {
                    $session = $this->cash->sessionFor($user, $invoice->branch_id, $data['refund_method'] === Payment::CASH);
                    if ($data['refund_method'] === Payment::CASH && ! $session) {
                        throw new BusinessException(__('يجب فتح وردية لصرف المرتجع نقداً'), 'cash_session_required');
                    }
                    if ($data['refund_method'] === Payment::CASH) {
                        $inDrawer = $this->cash->summary($session)['expected_cash'];
                        if ($refund > $inDrawer + 0.0005) {
                            throw new BusinessException(__('الكاش في الدرج (:cash) لا يكفي للاسترداد — استخدم كي نت أو رصيد للعميل', ['cash' => number_format($inDrawer, 3)]), 'insufficient_drawer_cash', 409, ['in_drawer' => $inDrawer]);
                        }
                    }
                    Payment::create([
                        'branch_id' => $invoice->branch_id, 'user_id' => $user->id, 'cash_session_id' => $session?->id,
                        'sale_return_id' => $return->id, 'customer_id' => $invoice->customer_id,
                        'method' => $data['refund_method'], 'amount' => -$refund, 'reference' => $return->number,
                    ]);
                }
            }

            $due = Money::round((float) $invoice->due_amount - $debtReduced);
            $invoice->update([
                'returned_total' => Money::round((float) $invoice->returned_total + $total),
                'due_amount' => $due,
                'payment_status' => Money::isZero($due) ? SaleInvoice::PAID : $invoice->payment_status,
            ]);
            $return->update([
                'total' => $total, 'cost_total' => Money::round($cost), 'debt_reduced' => $debtReduced,
                'refund_amount' => $refund, 'cash_session_id' => $session?->id,
            ]);

            $this->logger->change('sale.returned', $return, ['returned_total' => (float) $invoice->getOriginal('returned_total')],
                ['returned_total' => (float) $invoice->returned_total], ['invoice' => $invoice->number, 'refund' => $refund, 'method' => $data['refund_method']]);

            return $return->load('items.product:id,name,name_en', 'items.imei:id,imei,status', 'invoice:id,number', 'customer:id,name,phone,balance');
        });
    }

    /**
     * $data = [supplier_id, branch_id, purchase_invoice_id?, reason, notes?,
     *          items: [{product_id, quantity?, imeis?: [], unit_cost?}]]
     */
    public function purchaseReturn(array $data, User $user): PurchaseReturn
    {
        $this->guard->require('purchases');

        return DB::transaction(function () use ($data, $user) {
            $supplier = Supplier::query()->lockForUpdate()->findOrFail($data['supplier_id']);
            $branch = Branch::findOrFail($data['branch_id']);
            $invoice = null;
            if (! empty($data['purchase_invoice_id'])) {
                $invoice = PurchaseInvoice::query()->lockForUpdate()->findOrFail($data['purchase_invoice_id']);
                if ((int) $invoice->supplier_id !== (int) $supplier->id || $invoice->status !== PurchaseInvoice::POSTED) {
                    throw new BusinessException(__('فاتورة الشراء لا تتبع هذا المورد أو ملغاة'), 'invoice_mismatch', 409);
                }
            }

            $return = PurchaseReturn::create([
                'number' => $this->numbers->next('PRT', $branch), 'branch_id' => $branch->id, 'supplier_id' => $supplier->id,
                'purchase_invoice_id' => $invoice?->id, 'user_id' => $user->id, 'reason' => $data['reason'], 'notes' => $data['notes'] ?? null,
            ]);

            $total = 0.0;
            foreach ($data['items'] as $idx => $row) {
                $product = Product::withTrashed()->findOrFail($row['product_id']);

                if ($product->tracks_imei) {
                    $list = array_values(array_unique(array_map(fn ($i) => strtoupper(trim((string) $i)), $row['imeis'] ?? [])));
                    if (! $list) {
                        throw new BusinessException(__('حدد أرقام IMEI للمنتج :name', ['name' => $product->name]), 'imei_required', 422, ['item' => $idx]);
                    }
                    $rows = $this->imeis->resolve($list, true); // IMEI1 or IMEI2
                    foreach ($list as $code) {
                        $imei = $rows->get($code) ?? throw new BusinessException(__('IMEI غير موجود: :code', ['code' => $code]), 'imei_not_found', 404);
                        if ((int) $imei->product_id !== (int) $product->id) {
                            throw new BusinessException(__('IMEI :code لا يتبع هذا المنتج', ['code' => $code]), 'imei_product_mismatch', 409);
                        }
                        if ((int) $imei->branch_id !== (int) $branch->id
                            || ! in_array($imei->status, [ProductImei::IN_STOCK, ProductImei::DEFECTIVE, ProductImei::RETURNED_INSPECT], true)) {
                            throw new BusinessException(__('IMEI :code غير متاح للإرجاع من هذا الفرع (الحالة: :status)', ['code' => $code, 'status' => $imei->status]), 'imei_unavailable', 409);
                        }
                        if ($invoice && (int) $imei->purchase_invoice_id !== (int) $invoice->id) {
                            throw new BusinessException(__('IMEI :code ليس من فاتورة الشراء المحددة', ['code' => $code]), 'imei_not_in_invoice', 409);
                        }
                        if ($imei->status === ProductImei::IN_STOCK) {
                            $this->inventory->decrease($branch->id, $product, 1, 'purchase_return', $return, $user, $code, false);
                        }
                        $from = $imei->status;
                        $imei->update(['status' => ProductImei::RETURNED_SUPPLIER]);
                        $this->imeis->log($imei, 'returned_supplier', $return, $user, ['notes' => "{$from}: {$data['reason']}"]);
                        $return->items()->create([
                            'product_id' => $product->id, 'product_imei_id' => $imei->id, 'quantity' => 1,
                            'unit_cost' => (float) $imei->cost, 'line_total' => Money::round((float) $imei->cost),
                        ]);
                        $total += (float) $imei->cost;
                    }
                } else {
                    $qty = (float) ($row['quantity'] ?? 0);
                    if ($qty <= 0) {
                        throw new BusinessException(__('الكمية يجب أن تكون أكبر من صفر'), 'invalid_quantity', 422, ['item' => $idx]);
                    }
                    $avg = $this->inventory->decrease($branch->id, $product, $qty, 'purchase_return', $return, $user, $data['reason'], false);
                    $unit = Money::round(isset($row['unit_cost']) ? (float) $row['unit_cost'] : $avg);
                    $line = Money::round($unit * $qty);
                    $return->items()->create(['product_id' => $product->id, 'quantity' => $qty, 'unit_cost' => $unit, 'line_total' => $line]);
                    $total += $line;
                }
            }

            $total = Money::round($total);
            if ($invoice) {
                $cut = Money::round(min($total, (float) $invoice->due_amount));
                $invoice->update(['due_amount' => Money::round((float) $invoice->due_amount - $cut)]);
            }
            $return->update(['total' => $total]);
            // We owe the supplier less (or the supplier now owes us)
            $this->suppliers->debit($supplier, $total, 'purchase_return', $return, $user, $branch->id, $return->number);
            $this->logger->change('purchase.returned', $return, ['supplier_balance' => (float) $supplier->getOriginal('balance')],
                ['supplier_balance' => (float) $supplier->fresh()->balance], ['total' => $total]);

            return $return->load('items.product:id,name,name_en', 'items.imei:id,imei,status', 'supplier:id,name,balance');
        });
    }

    /**
     * Quick warranty lookup without the paper invoice: by customer phone, or by IMEI1 / IMEI2 / serial
     * (full or the last 4+ characters). One row per sold line that has a warranty or a device number.
     */
    public function warrantySearch(string $q, ?int $branchId): array
    {
        $this->guard->require('sales');
        $q = trim($q);
        $code = strtoupper(preg_replace('/\s+/', '', $q));
        if (mb_strlen($code) < 4) {
            throw new BusinessException(__('اكتب رقم الهاتف أو آخر 4 أرقام على الأقل من IMEI / السيريال'), 'validation_error', 422);
        }
        $digits = preg_replace('/\D+/', '', $q);

        $items = \App\Models\SaleItem::query()
            ->whereHas('invoice', fn ($i) => $i->where('status', \App\Models\SaleInvoice::COMPLETED)->when($branchId, fn ($b) => $b->where('branch_id', $branchId)))
            ->where(function ($w) use ($code, $digits) {
                $w->whereHas('imei', fn ($i) => $i->where('imei', 'like', "%{$code}")->orWhere('imei2', 'like', "%{$code}")->orWhere('serial', 'like', "%{$code}"));
                if (strlen($digits) >= 6) {
                    $w->orWhereHas('invoice.customer', fn ($c) => $c->where('phone', 'like', "%{$digits}%")->orWhere('phone_alt', 'like', "%{$digits}%"));
                }
            })
            ->with('invoice:id,number,branch_id,user_id,customer_id,created_at', 'invoice.branch:id,code,name', 'invoice.user:id,name',
                'invoice.customer:id,name,phone', 'product:id,name,name_en,condition,warranty_period,warranty_unit,warranty_type', 'imei:id,imei,imei2,serial,status')
            ->latest('id')->limit(60)->get();

        $today = now()->startOfDay();

        $items = $items->map(function (\App\Models\SaleItem $it) use ($today) {
            $w = $it->warranty();
            $until = $w ? \Illuminate\Support\Carbon::parse($w['until']) : null;
            $returned = (float) $it->returned_quantity >= (float) $it->quantity - 0.0005;

            return [
                'id' => $it->id,
                'kind' => 'sale',
                'product' => $it->product?->only(['id', 'name', 'condition']),
                'imei' => $it->imei?->only(['id', 'imei', 'imei2', 'serial', 'status']),
                'invoice' => ['id' => $it->invoice->id, 'number' => $it->invoice->number],
                'purchased_at' => $it->invoice->created_at,
                'branch' => $it->invoice->branch?->name,
                'cashier' => $it->invoice->user?->name,
                'customer' => $it->invoice->customer?->only(['id', 'name', 'phone']),
                'returned' => $returned,
                'warranty' => [
                    'has' => $w !== null,
                    'period' => $w['period'] ?? null, 'unit' => $w['unit'] ?? null, 'type' => $w['type'] ?? null, 'source' => $w['source'] ?? null,
                    'until' => $until?->toDateString(),
                    'days_left' => $until ? (int) max($today->diffInDays($until->copy()->startOfDay(), false), 0) : null,
                    'active' => $until !== null && ! $returned && $until->copy()->endOfDay()->isFuture(),
                    'terms' => $w ? $it->warranty_terms : null,
                ],
            ];
        })->filter(fn ($r) => $r['imei'] || $r['warranty']['has'])->values();

        // repair tickets delivered on this device / phone (repair warranty)
        $tickets = \App\Models\RepairTicket::query()->where('status', \App\Models\RepairTicket::DELIVERED)
            ->when($branchId, fn ($b) => $b->where('branch_id', $branchId))
            ->where(function ($w) use ($code, $digits) {
                $w->where('imei', 'like', "%{$code}")->orWhere('imei2', 'like', "%{$code}")->orWhere('serial', 'like', "%{$code}");
                if (strlen($digits) >= 6) {
                    $w->orWhere('customer_phone', 'like', "%{$digits}%");
                }
            })
            ->with('branch:id,code,name', 'deliveredBy:id,name', 'technician:id,name', 'invoice:id,number')->latest('id')->limit(30)->get()
            ->map(function (\App\Models\RepairTicket $t) use ($today) {
                $until = $t->warranty_end ? \Illuminate\Support\Carbon::parse($t->warranty_end) : null;

                return [
                    'id' => 'r'.$t->id,
                    'kind' => 'repair',
                    'ticket' => ['id' => $t->id, 'number' => $t->number, 'issue' => $t->issue, 'technician' => $t->technician?->name],
                    'product' => ['id' => null, 'name' => __('صيانة: :device', ['device' => $t->device_model]), 'condition' => null],
                    'imei' => $t->imei || $t->serial ? ['id' => null, 'imei' => $t->imei, 'imei2' => $t->imei2, 'serial' => $t->serial, 'status' => null] : null,
                    'invoice' => $t->invoice ? ['id' => $t->invoice->id, 'number' => $t->invoice->number] : null,
                    'purchased_at' => $t->delivered_at,
                    'branch' => $t->branch?->name,
                    'cashier' => $t->deliveredBy?->name,
                    'customer' => ['id' => $t->customer_id, 'name' => $t->customer_name, 'phone' => $t->customer_phone],
                    'returned' => false,
                    'warranty' => [
                        'has' => $until !== null, 'period' => $t->warranty_days, 'unit' => 'days', 'type' => 'store', 'source' => 'repair',
                        'until' => $until?->toDateString(),
                        'days_left' => $until ? (int) max($today->diffInDays($until->copy()->startOfDay(), false), 0) : null,
                        'active' => $until !== null && $until->copy()->endOfDay()->isFuture(),
                        'terms' => $t->warranty_terms,
                    ],
                ];
            });

        return $tickets->concat($items)->sortByDesc(fn ($r) => (string) $r['purchased_at'])->values()->all();
    }

    /** Warranty card of a device: sale date, remaining days, service state, returns. */
    public function warranty(string $code): array
    {
        $this->guard->require('imei');
        $trace = $this->imeis->trace(strtoupper(trim($code)));
        /** @var ProductImei $imei */
        $imei = $trace['imei'];
        $soldEvent = $imei->histories->where('event', 'sold')->last();
        $soldAt = $imei->sold_at ?? $soldEvent?->created_at;
        $saleItem = $imei->sale_item_id ? \App\Models\SaleItem::with('invoice:id,created_at', 'product')->find($imei->sale_item_id) : null;
        $lineWarranty = $saleItem?->warranty();
        $until = $saleItem ? $lineWarranty['until'] ?? null : ($soldAt ? $imei->product?->warrantyUntil($soldAt) : null);
        $until = $until ? \Illuminate\Support\Carbon::parse($until) : null;
        $days = $until ? (int) max(now()->startOfDay()->diffInDays($until->copy()->startOfDay(), false), 0) : null;

        $returns = \App\Models\SaleReturnItem::query()->where('product_imei_id', $imei->id)
            ->with('product:id,name,name_en')->latest('id')->get()
            ->map(function ($r) {
                $ret = SaleReturn::with('invoice:id,number', 'user:id,name')->find($r->sale_return_id);

                return [
                    'number' => $ret?->number, 'invoice' => $ret?->invoice?->number, 'condition' => $r->condition,
                    'reason' => $ret?->reason, 'amount' => (float) $r->line_total, 'by' => $ret?->user?->name, 'at' => $ret?->created_at,
                ];
            });

        $service = match ($imei->status) {
            ProductImei::RETURNED_INSPECT => 'maintenance',
            ProductImei::DEFECTIVE => 'defective',
            ProductImei::RETURNED_SUPPLIER => 'replacement',
            default => null,
        };

        return [
            'imei' => $imei->only(['id', 'imei', 'imei2', 'serial', 'status']),
            'product' => $imei->product?->only(['id', 'name', 'warranty_period', 'warranty_unit', 'warranty_type']),
            'customer' => $imei->customer?->only(['id', 'name', 'phone']) ?? $soldEvent?->customer?->only(['id', 'name', 'phone']),
            'sale' => $trace['summary']['went_to'] ?? ($soldEvent ? ['date' => $soldEvent->created_at, 'sale' => ['number' => $soldEvent->reference?->number ?? null]] : null),
            'sold_at' => $soldAt,
            'warranty' => [
                'has' => $saleItem ? $lineWarranty !== null : (bool) $imei->product?->warranty_period,
                'period' => $lineWarranty['period'] ?? $imei->product?->warranty_period,
                'unit' => $lineWarranty['unit'] ?? $imei->product?->warranty_unit,
                'type' => $lineWarranty['type'] ?? $imei->product?->warranty_type,
                'until' => $until?->toDateString(),
                'days_left' => $days,
                'active' => $until ? $until->endOfDay()->isFuture() && $imei->status === ProductImei::SOLD : false,
            ],
            'service' => $service,
            'returns' => $returns,
            'history' => $trace['history'],
        ];
    }
}
