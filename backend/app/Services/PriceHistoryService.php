<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductPriceHistory;
use App\Models\PurchaseItem;
use App\Models\User;
use App\Support\CompanySettings;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;

/**
 * History of every cost / sale price change of a product (who, when, reference),
 * and the manager alert when a purchase comes in at a different cost (with a suggested price).
 */
class PriceHistoryService
{
    public function __construct(protected AlertService $alerts) {}

    public function record(Product $product, string $field, ?float $old, ?float $new, ?User $user, ?Model $reference = null, ?int $branchId = null, ?string $notes = null): ?ProductPriceHistory
    {
        if ($old !== null && $new !== null && abs($old - $new) < 0.0005) {
            return null;
        }
        if ($old === null && $new === null) {
            return null;
        }

        return ProductPriceHistory::create([
            'product_id' => $product->id, 'branch_id' => $branchId, 'field' => $field,
            'old_value' => $old !== null ? Money::round($old) : null, 'new_value' => $new !== null ? Money::round($new) : null,
            'user_id' => $user?->id, 'reference_type' => $reference?->getMorphClass(), 'reference_id' => $reference?->getKey(), 'notes' => $notes,
        ]);
    }

    /** Last purchase unit cost of the product before $exceptInvoiceId (net of the invoice discount when known). */
    public function lastPurchaseCost(int $productId, ?int $exceptInvoiceId = null): ?float
    {
        $line = PurchaseItem::query()->where('product_id', $productId)
            ->when($exceptInvoiceId, fn ($q) => $q->where('purchase_invoice_id', '!=', $exceptInvoiceId))
            ->whereHas('invoice', fn ($q) => $q->where('status', 'posted'))
            ->with('invoice:id,subtotal,discount')->latest('id')->first();
        if (! $line) {
            return null;
        }
        $sub = (float) ($line->invoice->subtotal ?? 0);
        $ratio = $sub > 0 ? (float) $line->invoice->discount / $sub : 0;

        return Money::round((float) $line->unit_cost * (1 - $ratio));
    }

    /** Target margin % from settings (pricing.target_margin), else the product's current margin. */
    public function targetMargin(Product $product, float $oldCost, float $salePrice): ?float
    {
        $setting = CompanySettings::get('pricing.target_margin');
        if ($setting !== null && $setting !== '' && (float) $setting > 0 && (float) $setting < 100) {
            return (float) $setting;
        }

        return $salePrice > 0 && $oldCost > 0 && $salePrice > $oldCost ? round(($salePrice - $oldCost) / $salePrice * 100, 2) : null;
    }

    /** Price that keeps the target margin at the new cost: cost ÷ (1 − margin). */
    public function suggestedPrice(float $newCost, ?float $marginPercent): ?float
    {
        return $marginPercent !== null && $marginPercent < 100 ? Money::round($newCost / (1 - $marginPercent / 100)) : null;
    }

    /** Called for each line of a posted purchase: records the purchase cost and alerts the manager when it changed. */
    public function purchaseCost(Product $product, float $previous, float $netCost, float $salePrice, User $user, Model $invoice, int $branchId, string $number): void
    {
        $this->record($product, 'purchase_cost', $previous, $netCost, $user, $invoice, $branchId, $number);
        if (abs($previous - $netCost) < 0.0005 || $previous <= 0) {
            return;
        }
        $margin = $this->targetMargin($product, $previous, $salePrice);
        $suggested = $this->suggestedPrice($netCost, $margin);
        $up = $netCost > $previous;
        $pct = round(($netCost - $previous) / $previous * 100, 1);

        $this->alerts->raise('cost_change',
            __($up ? 'ارتفاع تكلفة :name :pct%' : 'انخفاض تكلفة :name :pct%', ['name' => $product->name, 'pct' => ($up ? '+' : '').$pct]),
            __('التكلفة السابقة :old ← الجديدة :new (فاتورة :number)', ['old' => number_format($previous, 3), 'new' => number_format($netCost, 3), 'number' => $number])
                .' · '.__('سعر البيع الحالي :price', ['price' => number_format($salePrice, 3)])
                .($suggested !== null ? ' · '.__('السعر المقترح :price للحفاظ على هامش :margin%', ['price' => number_format($suggested, 3), 'margin' => $margin]) : ''),
            $branchId, $user,
            ['product_id' => $product->id, 'old_cost' => $previous, 'new_cost' => $netCost, 'sale_price' => $salePrice, 'margin' => $margin, 'suggested_price' => $suggested, 'purchase' => $number],
            '/products?price_history='.$product->id, $up ? 'warning' : 'info', $product);
    }
}
