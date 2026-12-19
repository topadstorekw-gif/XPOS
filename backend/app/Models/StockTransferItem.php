<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class StockTransferItem extends Model
{
    protected $fillable = ['stock_transfer_id', 'product_id', 'quantity', 'unit_cost'];

    protected $casts = ['quantity' => 'float', 'unit_cost' => 'float'];

    public function transfer(): BelongsTo { return $this->belongsTo(StockTransfer::class, 'stock_transfer_id'); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }

    public function imeis(): BelongsToMany
    {
        return $this->belongsToMany(ProductImei::class, 'stock_transfer_imeis');
    }
}
