<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SaleReturn extends Model
{
    public const CONDITIONS = ['resellable', 'inspection', 'defective'];
    public const REFUNDS = ['cash', 'knet', 'credit'];

    protected $fillable = [
        'number', 'branch_id', 'sale_invoice_id', 'customer_id', 'user_id', 'cash_session_id',
        'total', 'cost_total', 'debt_reduced', 'refund_method', 'refund_amount', 'reason', 'notes',
    ];

    protected $casts = ['total' => 'float', 'cost_total' => 'float', 'debt_reduced' => 'float', 'refund_amount' => 'float'];

    public function items(): HasMany { return $this->hasMany(SaleReturnItem::class); }
    public function invoice(): BelongsTo { return $this->belongsTo(SaleInvoice::class, 'sale_invoice_id'); }
    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
}
