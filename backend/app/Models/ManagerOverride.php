<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One-time manager approval given at the counter (price edit / below cost). */
class ManagerOverride extends Model
{
    protected $fillable = ['token_hash', 'manager_id', 'cashier_id', 'branch_id', 'action', 'reason', 'reference_type', 'reference_id', 'details', 'expires_at', 'used_at'];

    protected $casts = ['details' => 'array', 'expires_at' => 'datetime', 'used_at' => 'datetime'];

    public function manager(): BelongsTo { return $this->belongsTo(User::class, 'manager_id'); }
    public function cashier(): BelongsTo { return $this->belongsTo(User::class, 'cashier_id'); }
}
