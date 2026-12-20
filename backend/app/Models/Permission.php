<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Permission extends Model
{
    protected $fillable = ['key', 'group', 'name', 'is_sensitive'];

    protected $casts = ['is_sensitive' => 'boolean'];

    /** Stored in Arabic (config/permissions.php), shown in the request language. */
    protected function name(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::get(fn (?string $v) => $v === null ? null : __($v));
    }
}
