<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Payment voucher (سند صرف: we pay the supplier) or refund receipt (سند تحصيل: the supplier pays us). */
class SupplierPayment extends Model
{
    public const PAY = 'pay';
    public const RECEIVE = 'receive';

    protected $fillable = ['number', 'supplier_id', 'branch_id', 'user_id', 'cash_session_id', 'direction', 'method', 'amount', 'reference', 'notes'];

    protected $casts = ['amount' => 'float'];

    public function supplier(): BelongsTo { return $this->belongsTo(Supplier::class); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function allocations(): HasMany { return $this->hasMany(SupplierPaymentAllocation::class); }
}
