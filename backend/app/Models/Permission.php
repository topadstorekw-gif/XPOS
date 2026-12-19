<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Permission extends Model
{
    protected $fillable = ['key', 'group', 'name', 'is_sensitive'];

    protected $casts = ['is_sensitive' => 'boolean'];
}
