<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

class Product extends Model
{
    use SoftDeletes;

    protected $attributes = ['is_active' => true, 'tracks_imei' => false, 'cost_price' => 0, 'alert_quantity' => 0, 'unit' => 'pcs'];

    protected $fillable = [
        'category_id', 'name', 'sku', 'barcode', 'image_path', 'unit', 'cost_price', 'sale_price',
        'min_sale_price', 'tracks_imei', 'alert_quantity', 'description', 'is_active',
    ];

    protected $casts = [
        'cost_price' => 'float',
        'sale_price' => 'float',
        'min_sale_price' => 'float',
        'alert_quantity' => 'float',
        'tracks_imei' => 'boolean',
        'is_active' => 'boolean',
    ];

    protected $appends = ['image_url'];

    public function getImageUrlAttribute(): ?string
    {
        return $this->image_path ? Storage::disk('public')->url($this->image_path) : null;
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(BranchStock::class);
    }

    public function imeis(): HasMany
    {
        return $this->hasMany(ProductImei::class);
    }
}
