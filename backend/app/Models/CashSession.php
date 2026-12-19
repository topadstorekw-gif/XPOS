<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CashSession extends Model
{
    public const OPEN = 'open';
    public const CLOSED = 'closed';

    protected $fillable = [
        'branch_id', 'user_id', 'opened_at', 'closed_at', 'opening_cash', 'expected_cash',
        'counted_cash', 'difference', 'status', 'notes', 'reviewed_by', 'reviewed_at', 'review_notes',
    ];

    protected $casts = [
        'opened_at' => 'datetime', 'closed_at' => 'datetime', 'reviewed_at' => 'datetime',
        'opening_cash' => 'float', 'expected_cash' => 'float',
        'counted_cash' => 'float', 'difference' => 'float',
    ];

    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function payments(): HasMany { return $this->hasMany(Payment::class); }
    public function reviewer(): BelongsTo { return $this->belongsTo(User::class, 'reviewed_by'); }
}
