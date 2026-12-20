<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Stored manager alert (cost change, anti-fraud). Shown in the notification feed for a few days. */
class Alert extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['type', 'severity', 'title', 'body', 'link', 'branch_id', 'user_id', 'data'];

    protected $casts = ['data' => 'array', 'created_at' => 'datetime'];

    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
}
