<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockTransfer extends Model
{
    public const PENDING = 'pending';   // قيد الإرسال
    public const RECEIVED = 'received'; // تم الاستلام
    public const REJECTED = 'rejected'; // مرفوض

    protected $fillable = [
        'number', 'from_branch_id', 'to_branch_id', 'status', 'created_by', 'processed_by',
        'processed_at', 'reject_reason', 'notes',
    ];

    protected $casts = ['processed_at' => 'datetime'];

    public function fromBranch(): BelongsTo { return $this->belongsTo(Branch::class, 'from_branch_id'); }
    public function toBranch(): BelongsTo { return $this->belongsTo(Branch::class, 'to_branch_id'); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
    public function processor(): BelongsTo { return $this->belongsTo(User::class, 'processed_by'); }
    public function items(): HasMany { return $this->hasMany(StockTransferItem::class); }
}
