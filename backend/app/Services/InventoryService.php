<?php

namespace App\Services;

use App\Services\License\LicenseGuard;
use App\Exceptions\BusinessException;
use App\Models\BranchStock;
use App\Models\Product;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Single entry point for every quantity change. Keeps branch_stocks,
 * moving-average cost and the stock_movements ledger consistent.
 * Must be called inside a DB transaction.
 */
class InventoryService
{
    public function __construct(protected LicenseGuard $guard) {}

    public function lockStock(int $branchId, int $productId): BranchStock
    {
        $this->guard->require('inventory');
        $stock = BranchStock::query()
            ->where('branch_id', $branchId)->where('product_id', $productId)
            ->lockForUpdate()->first();

        if (! $stock) {
            BranchStock::query()->insertOrIgnore([
                'branch_id' => $branchId, 'product_id' => $productId,
                'quantity' => 0, 'avg_cost' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $stock = BranchStock::query()
                ->where('branch_id', $branchId)->where('product_id', $productId)
                ->lockForUpdate()->firstOrFail();
        }

        return $stock;
    }

    /** Stock in: recalculates the branch moving average cost. */
    public function increase(int $branchId, Product $product, float $qty, float $unitCost, string $type, ?Model $reference, ?User $user, ?string $notes = null): BranchStock
    {
        $this->guard->require('inventory');
        $stock = $this->lockStock($branchId, $product->id);
        $oldQty = (float) $stock->quantity;
        $newQty = $oldQty + $qty;

        // Moving average only over positive stock
        $base = max($oldQty, 0);
        $stock->avg_cost = $newQty > 0
            ? Money::round((($base * (float) $stock->avg_cost) + ($qty * $unitCost)) / ($base + $qty))
            : $unitCost;
        $stock->quantity = $newQty;
        $stock->save();

        $this->record($branchId, $product->id, $type, $qty, $newQty, $unitCost, $reference, $user, $notes);

        return $stock;
    }

    /** Stock out. Returns the unit cost (avg) used for COGS. */
    public function decrease(int $branchId, Product $product, float $qty, string $type, ?Model $reference, ?User $user, ?string $notes = null, ?bool $allowNegative = null): float
    {
        $this->guard->require('inventory');
        $stock = $this->lockStock($branchId, $product->id);
        $allowNegative ??= (bool) config('xpos.allow_negative_stock') && ! $product->tracks_imei;

        $available = (float) $stock->quantity - (float) $stock->reserved_quantity;
        if (! $allowNegative && $available + 0.0005 < $qty) {
            throw new BusinessException(
                __('الكمية غير كافية للمنتج: :name (المتوفر :available)', ['name' => $product->name, 'available' => $available]),
                'insufficient_stock', 422, ['product_id' => $product->id, 'available' => $available, 'reserved' => (float) $stock->reserved_quantity]
            );
        }

        $stock->quantity = (float) $stock->quantity - $qty;
        $stock->save();

        $this->record($branchId, $product->id, $type, -$qty, (float) $stock->quantity, (float) $stock->avg_cost, $reference, $user, $notes);

        return (float) $stock->avg_cost;
    }

    /** Manual correction to an absolute quantity (sensitive permission). */
    public function adjust(int $branchId, Product $product, float $newQuantity, string $reason, User $user): StockAdjustment
    {
        $this->guard->require('inventory');
        return DB::transaction(function () use ($branchId, $product, $newQuantity, $reason, $user) {
            $stock = $this->lockStock($branchId, $product->id);
            $old = (float) $stock->quantity;
            $diff = $newQuantity - $old;

            $stock->quantity = $newQuantity;
            $stock->save();

            $adjustment = StockAdjustment::create([
                'branch_id' => $branchId, 'product_id' => $product->id, 'user_id' => $user->id,
                'old_quantity' => $old, 'new_quantity' => $newQuantity, 'difference' => $diff, 'reason' => $reason,
            ]);

            $this->record($branchId, $product->id, 'adjustment', $diff, $newQuantity, (float) $stock->avg_cost, $adjustment, $user, $reason);

            app(ActivityLogger::class)->change('inventory.adjusted', $adjustment, ['quantity' => $old], ['quantity' => $newQuantity], ['product_id' => $product->id, 'reason' => $reason]);

            return $adjustment;
        });
    }

    /**
     * Approved stocktake: applies the counted DIFFERENCE to the current quantity (sales made after the count stay right).
     * The average cost does not change. A shortage never takes the stock below zero: refused, not clamped.
     * $adjustment also writes the stock_adjustments row (quantity products; a lost IMEI device has its own history).
     */
    public function stocktake(int $branchId, Product $product, float $difference, Model $reference, User $user, string $notes, bool $adjustment = true): BranchStock
    {
        $this->guard->require('inventory');
        $stock = $this->lockStock($branchId, $product->id);
        $old = (float) $stock->quantity;
        $new = round($old + $difference, 3);
        if ($difference < 0 && $new < 0) {
            throw new BusinessException(
                __('الفرق أكبر من الكمية الحالية للمنتج: :name (الحالي :current، الفرق :difference) — أعد عدّه', ['name' => $product->name, 'current' => $old, 'difference' => $difference]),
                'stocktake_below_zero', 409, ['product_id' => $product->id, 'name' => $product->name, 'current' => $old, 'difference' => $difference]
            );
        }

        $stock->quantity = $new;
        $stock->save();

        if ($adjustment) {
            StockAdjustment::create([
                'branch_id' => $branchId, 'product_id' => $product->id, 'user_id' => $user->id,
                'old_quantity' => $old, 'new_quantity' => $new, 'difference' => $difference, 'reason' => $notes,
            ]);
        }
        $this->record($branchId, $product->id, 'stocktake', $difference, $new, (float) $stock->avg_cost, $reference, $user, $notes);

        return $stock;
    }

    protected function record(int $branchId, int $productId, string $type, float $qty, float $balance, float $unitCost, ?Model $reference, ?User $user, ?string $notes): void
    {
        StockMovement::create([
            'branch_id' => $branchId, 'product_id' => $productId, 'type' => $type,
            'quantity' => $qty, 'balance_after' => $balance, 'unit_cost' => $unitCost,
            'reference_type' => $reference?->getMorphClass(), 'reference_id' => $reference?->getKey(),
            'user_id' => $user?->id, 'notes' => $notes,
        ]);
    }
}
