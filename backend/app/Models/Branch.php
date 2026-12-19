<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Branch extends Model
{
    use SoftDeletes;

    protected $attributes = ['is_active' => true, 'is_main' => false];

    protected $fillable = ['code', 'name', 'phone', 'address', 'is_active', 'is_main'];

    protected $casts = ['is_active' => 'boolean', 'is_main' => 'boolean'];

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(BranchStock::class);
    }
}
