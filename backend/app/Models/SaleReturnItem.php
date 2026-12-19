<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SaleReturnItem extends Model
{
    protected $fillable = ['sale_return_id', 'sale_item_id', 'product_id', 'product_imei_id', 'quantity', 'unit_price', 'unit_cost', 'line_total', 'condition'];

    protected $casts = ['quantity' => 'float', 'unit_price' => 'float', 'unit_cost' => 'float', 'line_total' => 'float'];

    public function product(): BelongsTo { return $this->belongsTo(Product::class)->withTrashed(); }
    public function imei(): BelongsTo { return $this->belongsTo(ProductImei::class, 'product_imei_id'); }
}
