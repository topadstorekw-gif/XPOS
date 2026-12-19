<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HeldOrder extends Model
{
    public const HELD = 'held';
    public const RESUMED = 'resumed';
    public const CANCELLED = 'cancelled';

    protected $fillable = [
        'uuid', 'branch_id', 'user_id', 'cash_session_id', 'customer_id', 'order_type', 'delivery_address',
        'discount', 'items', 'total', 'note', 'status', 'held_at', 'resumed_by', 'resumed_at', 'cancelled_by', 'cancelled_at',
    ];

    protected $attributes = ['status' => self::HELD, 'order_type' => 'in_store', 'discount' => 0, 'total' => 0];

    protected $casts = [
        'items' => 'array', 'discount' => 'float', 'total' => 'float',
        'held_at' => 'datetime', 'resumed_at' => 'datetime', 'cancelled_at' => 'datetime',
    ];

    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
    public function cashSession(): BelongsTo { return $this->belongsTo(CashSession::class); }
}
