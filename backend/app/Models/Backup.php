<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Backup extends Model
{
    protected $fillable = ['file', 'size', 'type', 'status', 'tables', 'rows', 'files', 'user_id', 'message'];

    protected $hidden = ['file'];

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
}
