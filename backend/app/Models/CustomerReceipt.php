<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CustomerReceipt extends Model
{
    protected $fillable = ['number', 'customer_id', 'branch_id', 'user_id', 'cash_session_id', 'amount', 'method', 'reference', 'notes'];

    protected $casts = ['amount' => 'float'];

    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function allocations(): HasMany { return $this->hasMany(ReceiptAllocation::class); }
}
