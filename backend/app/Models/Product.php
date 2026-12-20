<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

class Product extends Model
{
    use Concerns\HasEnglishText, SoftDeletes;

    protected $attributes = ['is_active' => true, 'tracks_imei' => false, 'is_spare_part' => false, 'sellable_in_pos' => true, 'usable_in_repair' => true, 'cost_price' => 0, 'alert_quantity' => 0, 'unit' => 'pcs'];

    protected $fillable = [
        'category_id', 'brand_id', 'name', 'name_en', 'sku', 'barcode', 'image_path', 'unit', 'cost_price', 'sale_price',
        'min_sale_price', 'technician_price', 'tracks_imei', 'is_spare_part', 'compatible_models', 'part_grade', 'sellable_in_pos', 'usable_in_repair', 'condition', 'warranty_period', 'warranty_unit', 'warranty_type', 'alert_quantity', 'description', 'description_en', 'is_active',
    ];

    public const WARRANTY_UNITS = ['days', 'months'];
    public const WARRANTY_TYPES = ['local', 'agent', 'store'];
    /** Spare-part grade: original / agent, refurbished (pulled), aftermarket first grade */
    public const PART_GRADES = ['original', 'refurbished', 'aftermarket'];

    protected $casts = [
        'cost_price' => 'float',
        'sale_price' => 'float',
        'min_sale_price' => 'float',
        'technician_price' => 'float',
        'is_spare_part' => 'boolean',
        'sellable_in_pos' => 'boolean',
        'usable_in_repair' => 'boolean',
        'alert_quantity' => 'float',
        'tracks_imei' => 'boolean',
        'is_active' => 'boolean',
        'warranty_period' => 'integer',
    ];

    protected $appends = ['image_url'];

    protected function name(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return $this->englishAware('name');
    }

    protected function description(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return $this->englishAware('description');
    }

    /** Arabic texts as stored (edit forms), next to name_en / description_en. */
    public function getDescriptionArAttribute(): ?string
    {
        return $this->attributes['description'] ?? null;
    }

    public function toArray()
    {
        return parent::toArray() + array_filter(['name_ar' => $this->name_ar, 'description_ar' => $this->description_ar], fn ($v) => $v !== null);
    }

    public function getImageUrlAttribute(): ?string
    {
        // ?v= changes whenever the product is saved, so a replaced image is never served from a cache
        return $this->image_path ? Storage::disk('public')->url($this->image_path).'?v='.($this->updated_at?->timestamp ?? 0) : null;
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    /** Warranty end for a device/item sold at $soldAt (null = no warranty). */
    public function warrantyUntil($soldAt): ?\Illuminate\Support\Carbon
    {
        if (! $this->warranty_period || ! $soldAt) {
            return null;
        }
        $from = \Illuminate\Support\Carbon::parse($soldAt);

        return $this->warranty_unit === 'days' ? $from->copy()->addDays($this->warranty_period) : $from->copy()->addMonthsNoOverflow($this->warranty_period);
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
