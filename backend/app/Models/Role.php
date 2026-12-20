<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Role extends Model
{
    public const OWNER = 'owner';
    public const COMPANY_MANAGER = 'company_manager';
    public const BRANCH_MANAGER = 'branch_manager';
    public const CASHIER = 'cashier';
    public const ACCOUNTANT = 'accountant';

    protected $fillable = ['slug', 'name', 'level', 'all_branches', 'is_system'];

    protected $casts = ['all_branches' => 'boolean', 'is_system' => 'boolean'];

    /** System role names are stored in Arabic and shown in the request language. */
    protected function name(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::get(fn (?string $v) => $v === null ? null : __($v));
    }

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
