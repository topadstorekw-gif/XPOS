<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** One change of a product's cost / purchase cost / sale price / branch price. */
class ProductPriceHistory extends Model
{
    public const UPDATED_AT = null;

    public const FIELDS = [
        'cost' => 'متوسط التكلفة', 'purchase_cost' => 'تكلفة الشراء', 'sale_price' => 'سعر البيع',
        'branch_price' => 'سعر الفرع', 'min_sale_price' => 'الحد الأدنى للسعر', 'technician_price' => 'سعر الفني / الجملة',
    ];

    protected $fillable = ['product_id', 'branch_id', 'field', 'old_value', 'new_value', 'user_id', 'reference_type', 'reference_id', 'notes'];

    protected $casts = ['old_value' => 'float', 'new_value' => 'float', 'created_at' => 'datetime'];

    public function product(): BelongsTo { return $this->belongsTo(Product::class)->withTrashed(); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function reference(): MorphTo { return $this->morphTo(); }
}
