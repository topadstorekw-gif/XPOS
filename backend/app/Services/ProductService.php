<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\BranchStock;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\Supplier;
use App\Models\User;
use App\Services\License\LicenseGuard;
use Illuminate\Support\Facades\DB;

/**
 * Product catalog writes: create (with opening stock), update, add stock, active/inactive.
 * Stock always enters through a purchase invoice so every IMEI keeps its origin (invoice, supplier, branch, date).
 * Nothing is ever deleted here: an inactive product stays in the list and in old invoices.
 */
class ProductService
{
    public const OPENING_SUPPLIER = 'مخزون افتتاحي';

    public function __construct(
        protected LicenseGuard $guard,
        protected PurchaseService $purchases,
        protected ActivityLogger $logger,
        protected PriceHistoryService $prices,
    ) {}

    /**
     * $data: product fields + quantity?, imeis?: string[], supplier_id?
     *
     * @return array{product: Product, purchase: ?PurchaseInvoice}
     */
    public function create(array $data, User $user, int $branchId): array
    {
        $this->guard->require('inventory');
        [$stock, $fields] = $this->splitStock($data);

        return DB::transaction(function () use ($fields, $stock, $user, $branchId) {
            $product = Product::create($fields);
            $this->prices->record($product, 'sale_price', null, (float) $product->sale_price, $user, null, null, __('إضافة المنتج'));
            $purchase = $stock['quantity'] > 0 ? $this->receive($product, $stock, $user, $branchId, __('رصيد افتتاحي عند إضافة المنتج')) : null;
            $this->logger->log('product.created', $product, ['quantity' => $stock['quantity']]);

            return ['product' => $product->fresh(), 'purchase' => $purchase];
        });
    }

    /** Update fields; optional `add_quantity` (+ imeis) enters new stock through a purchase. */
    public function update(Product $product, array $data, User $user, int $branchId): array
    {
        $this->guard->require('inventory');
        $add = (float) ($data['add_quantity'] ?? 0);
        unset($data['add_quantity']);
        [$stock, $fields] = $this->splitStock($data);
        $stock['quantity'] = $add;

        if (array_key_exists('tracks_imei', $fields) && (bool) $fields['tracks_imei'] !== $product->tracks_imei
            && BranchStock::query()->where('product_id', $product->id)->where('quantity', '!=', 0)->exists()) {
            throw new BusinessException(__('لا يمكن تغيير تتبع IMEI لمنتج له مخزون'), 'imei_flag_locked');
        }

        return DB::transaction(function () use ($product, $fields, $stock, $user, $branchId) {
            // name / description as stored (Arabic), not the English display value
            $stored = fn (array $values, bool $before) => array_merge($values, array_intersect_key(
                array_map(fn ($f) => $before ? $product->getRawOriginal($f) : $product->getAttributes()[$f] ?? null, ['name' => 'name', 'description' => 'description']), $values));
            $original = $stored($product->only(array_keys($fields)), true);
            $product->update($fields);
            $changed = array_keys(array_diff_key($product->getChanges(), ['updated_at' => 1]));
            if ($changed) {
                $this->logger->change('product.updated', $product, array_intersect_key($original, array_flip($changed)), $stored($product->only($changed), false));
            }
            if (in_array('cost_price', $changed, true)) {
                $this->logger->change('product.cost_changed', $product, ['cost_price' => $original['cost_price'] ?? null], ['cost_price' => $product->cost_price]);
            }
            foreach (['cost_price' => 'cost', 'sale_price' => 'sale_price', 'min_sale_price' => 'min_sale_price', 'technician_price' => 'technician_price'] as $col => $field) {
                if (in_array($col, $changed, true)) {
                    $old = $original[$col] ?? null;
                    $this->prices->record($product, $field, $old !== null ? (float) $old : null, $product->{$col} !== null ? (float) $product->{$col} : null, $user, null, null, __('تعديل المنتج'));
                }
            }
            $purchase = $stock['quantity'] > 0 ? $this->receive($product->fresh(), $stock, $user, $branchId, __('إضافة كمية من شاشة المنتج')) : null;

            return ['product' => $product->fresh(), 'purchase' => $purchase];
        });
    }

    /** Active ⇄ Inactive. Inactive = never sellable (POS grid + API), data kept. */
    public function setActive(Product $product, bool $active, User $user): Product
    {
        $this->guard->require('inventory');
        if ($product->is_active !== $active) {
            $product->update(['is_active' => $active]);
            $this->logger->change($active ? 'product.activated' : 'product.deactivated', $product, ['is_active' => ! $active], ['is_active' => $active]);
        }

        return $product;
    }

    protected function splitStock(array $data): array
    {
        $stock = [
            'quantity' => (float) ($data['quantity'] ?? 0),
            'imeis' => array_values(array_filter(array_map(fn ($i) => strtoupper(trim((string) $i)), $data['imeis'] ?? []))),
            'supplier_id' => $data['supplier_id'] ?? null,
        ];
        unset($data['quantity'], $data['imeis'], $data['supplier_id']);

        return [$stock, $data];
    }

    /** Stock-in through a (paid) purchase invoice → IMEIs linked to invoice, supplier, branch and date. */
    protected function receive(Product $product, array $stock, User $user, int $branchId, string $note): PurchaseInvoice
    {
        $this->guard->require('inventory');
        if ($product->tracks_imei && count($stock['imeis']) !== (int) $stock['quantity']) {
            throw new BusinessException(__('عدد أرقام IMEI / السيريال (:count) لا يطابق الكمية (:quantity)', ['count' => count($stock['imeis']), 'quantity' => (int) $stock['quantity']]), 'imei_count_mismatch', 422,
                ['count' => count($stock['imeis']), 'quantity' => (int) $stock['quantity']]);
        }
        $supplierId = $stock['supplier_id'] ?: Supplier::query()->firstOrCreate(['name' => self::OPENING_SUPPLIER], ['notes' => 'system'])->id;
        $cost = (float) $product->cost_price;

        return $this->purchases->create([
            'supplier_id' => $supplierId,
            'branch_id' => $branchId,
            'paid_amount' => round($stock['quantity'] * $cost, 3),
            'notes' => $note,
            'items' => [[
                'product_id' => $product->id, 'quantity' => $stock['quantity'], 'unit_cost' => $cost,
                'imeis' => $product->tracks_imei ? $stock['imeis'] : null,
            ]],
        ], $user);
    }
}
