<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Category extends Model
{
    use Concerns\HasEnglishText, SoftDeletes;

    protected $attributes = ['is_active' => true, 'sort_order' => 0];

    protected $fillable = ['parent_id', 'name', 'name_en', 'image_path', 'sort_order', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    protected function name(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return $this->englishAware('name');
    }

    public function toArray()
    {
        return parent::toArray() + array_filter(['name_ar' => $this->name_ar], fn ($v) => $v !== null);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
