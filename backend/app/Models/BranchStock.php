<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BranchStock extends Model
{
    protected $fillable = ['branch_id', 'product_id', 'quantity', 'avg_cost', 'sale_price', 'reserved_quantity'];

    protected $casts = ['quantity' => 'float', 'avg_cost' => 'float', 'sale_price' => 'float', 'reserved_quantity' => 'float'];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
