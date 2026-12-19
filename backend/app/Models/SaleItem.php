<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SaleItem extends Model
{
    protected $fillable = [
        'sale_invoice_id', 'product_id', 'product_imei_id', 'quantity', 'unit_price', 'unit_cost', 'discount', 'line_total', 'returned_quantity',
    ];

    protected $casts = [
        'quantity' => 'float', 'unit_price' => 'float', 'unit_cost' => 'float',
        'discount' => 'float', 'line_total' => 'float', 'returned_quantity' => 'float',
    ];

    public function invoice(): BelongsTo { return $this->belongsTo(SaleInvoice::class, 'sale_invoice_id'); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class)->withTrashed(); }
    public function imei(): BelongsTo { return $this->belongsTo(ProductImei::class, 'product_imei_id'); }
}
