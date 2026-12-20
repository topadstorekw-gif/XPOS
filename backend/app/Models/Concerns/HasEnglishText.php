<?php

namespace App\Models\Concerns;

use App\Support\Locale;
use Illuminate\Database\Eloquent\Casts\Attribute;

/**
 * Dynamic content in two languages: `name` / `description` read as the English column
 * (name_en / description_en) for English requests when it is filled, else the Arabic one.
 * The stored Arabic values stay available as name_ar / description_ar for edit forms.
 */
trait HasEnglishText
{
    /** Not typed as Attribute on purpose: Eloquent treats every method returning Attribute as an accessor. */
    protected function englishAware(string $field)
    {
        return Attribute::get(fn ($value, array $attributes) => Locale::pick($value, $attributes[$field.'_en'] ?? null));
    }

    public function getNameArAttribute(): ?string
    {
        return $this->attributes['name'] ?? null;
    }
}
