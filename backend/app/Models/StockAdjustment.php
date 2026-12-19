<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockAdjustment extends Model
{
    protected $fillable = ['branch_id', 'product_id', 'user_id', 'old_quantity', 'new_quantity', 'difference', 'reason'];

    protected $casts = ['old_quantity' => 'float', 'new_quantity' => 'float', 'difference' => 'float'];

    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
}
