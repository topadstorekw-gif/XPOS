<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IdempotencyKey extends Model
{
    protected $fillable = ['key', 'user_id', 'route', 'request_hash', 'status_code', 'response'];
}
