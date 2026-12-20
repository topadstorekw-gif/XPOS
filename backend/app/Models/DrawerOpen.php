<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The cash drawer opened without a sale (No-Sale), with its reason. */
class DrawerOpen extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['cash_session_id', 'branch_id', 'user_id', 'reason'];

    protected $casts = ['created_at' => 'datetime'];

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
}
