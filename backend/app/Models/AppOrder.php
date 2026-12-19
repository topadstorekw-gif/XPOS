<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AppOrder extends Model
{
    public const PENDING = 'pending';
    public const ACCEPTED = 'accepted';
    public const REJECTED = 'rejected';

    protected $fillable = [
        'number', 'uuid', 'branch_id', 'customer_id', 'customer_name', 'customer_phone', 'order_type', 'delivery_address',
        'items', 'total', 'status', 'sale_invoice_id', 'decided_by', 'decided_at', 'reject_reason', 'notes',
    ];

    protected $casts = ['items' => 'array', 'total' => 'float', 'decided_at' => 'datetime'];

    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
    public function invoice(): BelongsTo { return $this->belongsTo(SaleInvoice::class, 'sale_invoice_id'); }
    public function decider(): BelongsTo { return $this->belongsTo(User::class, 'decided_by'); }
}
