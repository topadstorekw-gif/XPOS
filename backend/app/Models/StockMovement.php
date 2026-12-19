<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class StockMovement extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['branch_id', 'product_id', 'type', 'quantity', 'balance_after', 'unit_cost', 'reference_type', 'reference_id', 'user_id', 'notes'];

    protected $casts = ['quantity' => 'float', 'balance_after' => 'float', 'unit_cost' => 'float'];

    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function reference(): MorphTo { return $this->morphTo(); }
}
