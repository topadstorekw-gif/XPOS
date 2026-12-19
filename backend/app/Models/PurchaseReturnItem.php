<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseReturnItem extends Model
{
    protected $fillable = ['purchase_return_id', 'product_id', 'product_imei_id', 'quantity', 'unit_cost', 'line_total'];

    protected $casts = ['quantity' => 'float', 'unit_cost' => 'float', 'line_total' => 'float'];

    public function product(): BelongsTo { return $this->belongsTo(Product::class)->withTrashed(); }
    public function imei(): BelongsTo { return $this->belongsTo(ProductImei::class, 'product_imei_id'); }
}
