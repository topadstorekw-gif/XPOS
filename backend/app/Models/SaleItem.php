<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SaleItem extends Model
{
    protected $fillable = [
        'sale_invoice_id', 'product_id', 'product_imei_id', 'quantity', 'unit_price', 'unit_cost', 'discount', 'line_total', 'returned_quantity',
        'warranty_days', 'warranty_until', 'warranty_terms',
    ];

    protected $casts = [
        'quantity' => 'float', 'unit_price' => 'float', 'unit_cost' => 'float',
        'discount' => 'float', 'line_total' => 'float', 'returned_quantity' => 'float',
        'warranty_days' => 'integer', 'warranty_until' => 'date',
    ];

    public function invoice(): BelongsTo { return $this->belongsTo(SaleInvoice::class, 'sale_invoice_id'); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class)->withTrashed(); }
    public function imei(): BelongsTo { return $this->belongsTo(ProductImei::class, 'product_imei_id'); }

    /**
     * Warranty of this sold line: the period chosen at sale (used devices: 7 / 30 / 60 days / custom / none)
     * or else the product's default warranty. ['days'|'months', period, until, source] or null = no warranty.
     */
    public function warranty(): ?array
    {
        $soldAt = $this->invoice?->created_at ?? $this->created_at;
        if ($this->warranty_days !== null) {
            if ($this->warranty_days <= 0) {
                return null;
            }
            $until = $this->warranty_until ?? \Illuminate\Support\Carbon::parse($soldAt)->addDays($this->warranty_days);

            return ['unit' => 'days', 'period' => $this->warranty_days, 'type' => 'store', 'until' => $until, 'source' => 'sale'];
        }
        $until = $this->product?->warrantyUntil($soldAt);

        return $until ? ['unit' => $this->product->warranty_unit, 'period' => $this->product->warranty_period, 'type' => $this->product->warranty_type, 'until' => $until, 'source' => 'product'] : null;
    }
}
