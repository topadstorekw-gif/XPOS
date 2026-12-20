<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/** A used device bought from a customer (قسم المستعمل): one product + one IMEI / serial, paid from the drawer. */
class UsedPurchase extends Model
{
    public const CATEGORY = 'قسم المستعمل';

    protected $fillable = [
        'number', 'branch_id', 'product_id', 'product_imei_id', 'user_id', 'cash_session_id', 'customer_id',
        'seller_name', 'seller_phone', 'source', 'ram', 'cost', 'sale_price', 'payment_method', 'inspection_notes', 'photos',
    ];

    protected $casts = ['cost' => 'float', 'sale_price' => 'float', 'photos' => 'array'];

    protected $appends = ['photo_urls'];

    public function getPhotoUrlsAttribute(): array
    {
        return array_map(fn ($p) => Storage::disk('public')->url($p).'?v='.($this->updated_at?->timestamp ?? 0), $this->photos ?? []);
    }

    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class)->withTrashed(); }
    public function imei(): BelongsTo { return $this->belongsTo(ProductImei::class, 'product_imei_id'); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
}
