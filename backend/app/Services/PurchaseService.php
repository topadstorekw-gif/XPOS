<?php

namespace App\Services;

use App\Services\License\LicenseGuard;
use App\Exceptions\BusinessException;
use App\Models\Branch;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductImei;
use App\Models\PurchaseInvoice;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

class PurchaseService
{
    public function __construct(
        protected LicenseGuard $guard,
        protected InventoryService $inventory,
        protected ImeiService $imeis,
        protected NumberGenerator $numbers,
        protected ActivityLogger $logger,
        protected SupplierAccountService $accounts,
        protected PriceHistoryService $prices,
    ) {}

    /**
     * $data = [
     *   supplier_id, branch_id, invoice_date, supplier_reference?, discount?, paid_amount?, notes?,
     *   items: [ { product_id, quantity, unit_cost, imeis?: ["35...", ...], imeis2?: ["35...", null, ...] } ]
     *   imeis2[i] = IMEI2 of the dual-SIM device imeis[i] (optional)
     * ]
     */
    public function create(array $data, User $user): PurchaseInvoice
    {
        $this->guard->require('purchases');
        return DB::transaction(function () use ($data, $user) {
            $branch = Branch::findOrFail($data['branch_id']);
            $supplier = Supplier::query()->lockForUpdate()->findOrFail($data['supplier_id']);
            if (! $supplier->is_active) {
                throw new BusinessException(__('المورد موقوف — فعّله أولاً'), 'supplier_inactive');
            }
            $products = Product::query()->whereIn('id', collect($data['items'])->pluck('product_id'))->get()->keyBy('id');

            // Validate IMEI items before touching anything
            $allImeis = [];
            $allImeis2 = [];
            foreach ($data['items'] as $i => $item) {
                $product = $products[$item['product_id']] ?? throw new BusinessException(__('منتج غير موجود'), 'product_not_found');
                if ($product->tracks_imei) {
                    $list = $item['imeis'] ?? [];
                    if (count($list) !== (int) $item['quantity'] || (float) $item['quantity'] != (int) $item['quantity']) {
                        throw new BusinessException(__('المنتج :name يتطلب إدخال IMEI لكل قطعة (العدد = الكمية)', ['name' => $product->name]), 'imei_count_mismatch', 422, ['item' => $i]);
                    }
                    if (count($item['imeis2'] ?? []) > count($list)) {
                        throw new BusinessException(__('عدد IMEI2 أكبر من عدد الأجهزة للمنتج :name', ['name' => $product->name]), 'imei_count_mismatch', 422, ['item' => $i]);
                    }
                    $allImeis = array_merge($allImeis, $list);
                    $allImeis2 = array_merge($allImeis2, $item['imeis2'] ?? []);
                }
            }
            $this->imeis->assertNew($allImeis, $allImeis2);

            $subtotal = Money::round(collect($data['items'])->sum(fn ($it) => $it['quantity'] * $it['unit_cost']));
            $discount = Money::round($data['discount'] ?? 0);
            $total = Money::round($subtotal - $discount);
            $paid = Money::round(min($data['paid_amount'] ?? $total, $total));

            $invoice = PurchaseInvoice::create([
                'number' => $this->numbers->next('PUR', $branch),
                'supplier_id' => $supplier->id, 'branch_id' => $branch->id, 'user_id' => $user->id,
                'supplier_reference' => $data['supplier_reference'] ?? null,
                'invoice_date' => $data['invoice_date'] ?? now()->toDateString(),
                'subtotal' => $subtotal, 'discount' => $discount, 'total' => $total,
                'paid_amount' => $paid, 'due_amount' => Money::round($total - $paid),
                'status' => PurchaseInvoice::POSTED, 'notes' => $data['notes'] ?? null,
                'due_date' => $data['due_date'] ?? null,
                'payment_method' => $paid > 0 ? ($data['payment_method'] ?? Payment::CASH) : null,
                'attachment_path' => $data['attachment_path'] ?? null,
                'attachment_name' => $data['attachment_name'] ?? null,
            ]);

            // Invoice-level discount is spread over the lines so stock cost is net cost
            $discountRatio = $subtotal > 0 ? $discount / $subtotal : 0;

            foreach ($data['items'] as $item) {
                $product = $products[$item['product_id']];
                $netCost = Money::round($item['unit_cost'] * (1 - $discountRatio));

                $line = $invoice->items()->create([
                    'product_id' => $product->id, 'quantity' => $item['quantity'], 'unit_cost' => $item['unit_cost'],
                    'line_total' => Money::round($item['quantity'] * $item['unit_cost']),
                ]);

                // cost / price history + manager alert when the purchase cost moved (suggested price keeps the margin)
                $oldAvg = (float) $product->cost_price;
                $previous = $this->prices->lastPurchaseCost($product->id, $invoice->id) ?? ($oldAvg > 0 ? $oldAvg : null);
                $salePrice = (float) (\App\Models\BranchStock::query()->where('branch_id', $branch->id)->where('product_id', $product->id)->value('sale_price') ?? $product->sale_price);
                if ($previous !== null) {
                    $this->prices->purchaseCost($product, $previous, $netCost, $salePrice, $user, $invoice, $branch->id, $invoice->number);
                } else {
                    $this->prices->record($product, 'purchase_cost', null, $netCost, $user, $invoice, $branch->id, $invoice->number);
                }

                // Weighted average: (oldQty×oldCost + newQty×newCost) / (oldQty+newQty) → product cost price
                $stock = $this->inventory->increase($branch->id, $product, (float) $item['quantity'], $netCost, 'purchase', $invoice, $user);
                $product->update(['cost_price' => (float) $stock->avg_cost]);
                $this->prices->record($product, 'cost', $oldAvg, (float) $stock->avg_cost, $user, $invoice, $branch->id, $invoice->number);

                foreach ($product->tracks_imei ? $item['imeis'] : [] as $n => $raw) {
                    $second = ImeiService::clean($item['imeis2'][$n] ?? '');
                    $imei = ProductImei::create([
                        'product_id' => $product->id, 'imei' => ImeiService::clean($raw), 'imei2' => $second !== '' ? $second : null, 'branch_id' => $branch->id,
                        'status' => ProductImei::IN_STOCK, 'cost' => $netCost,
                        'purchase_invoice_id' => $invoice->id, 'purchase_item_id' => $line->id,
                    ]);
                    $this->imeis->log($imei, 'purchased', $invoice, $user, ['notes' => "Supplier: {$supplier->name}"]);
                }
            }

            $this->accounts->credit($supplier, (float) $invoice->total, 'purchase', $invoice, $user, $branch->id, $invoice->number);
            if ($paid > 0) {
                $this->accounts->debit($supplier, $paid, 'purchase_payment', $invoice, $user, $branch->id, $invoice->number);
            }

            return $invoice->load('items.product', 'supplier', 'imeis');
        });
    }

    /** Cancel a purchase (sensitive). Only possible while its goods are still in stock. */
    public function cancel(PurchaseInvoice $invoice, User $user, string $reason): PurchaseInvoice
    {
        $this->guard->require('purchases');
        if ($invoice->status === PurchaseInvoice::CANCELLED) {
            throw new BusinessException(__('الفاتورة ملغاة بالفعل'), 'already_cancelled');
        }

        return DB::transaction(function () use ($invoice, $user, $reason) {
            $imeis = ProductImei::query()->where('purchase_invoice_id', $invoice->id)->lockForUpdate()->get();
            $moved = $imeis->first(fn ($i) => $i->status !== ProductImei::IN_STOCK || $i->branch_id !== $invoice->branch_id);
            if ($moved) {
                throw new BusinessException(__('لا يمكن الإلغاء: IMEI :imei تم بيعه أو نقله', ['imei' => $moved->imei]), 'imei_already_used');
            }

            foreach ($invoice->items()->with('product')->get() as $line) {
                $this->inventory->decrease($invoice->branch_id, $line->product, (float) $line->quantity, 'purchase_cancel', $invoice, $user, $reason, false);
            }

            // Devices of a cancelled purchase never entered the business: remove them (history cascades)
            $this->logger->log('purchase.imeis_removed', $invoice, ['imeis' => $imeis->pluck('imei')]);
            $imeis->each->delete();

            // Reverse what is still owed; amounts already paid stay as a credit with the supplier
            $supplier = Supplier::query()->findOrFail($invoice->supplier_id);
            $this->accounts->debit($supplier, (float) $invoice->total, 'purchase_cancel', $invoice, $user, $invoice->branch_id, $reason);

            $invoice->update(['status' => PurchaseInvoice::CANCELLED, 'notes' => trim(($invoice->notes ?? '')."\n[CANCELLED] ".$reason)]);
            $this->logger->log('purchase.cancelled', $invoice, ['reason' => $reason]);

            return $invoice;
        });
    }
}
