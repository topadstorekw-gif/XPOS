<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class PurchaseInvoice extends Model
{
    use SoftDeletes;

    public const POSTED = 'posted';
    public const CANCELLED = 'cancelled';

    protected $fillable = [
        'number', 'supplier_id', 'branch_id', 'user_id', 'supplier_reference', 'invoice_date',
        'subtotal', 'discount', 'total', 'paid_amount', 'due_amount', 'status', 'notes',
    ];

    protected $casts = [
        'invoice_date' => 'date',
        'subtotal' => 'float', 'discount' => 'float', 'total' => 'float',
        'paid_amount' => 'float', 'due_amount' => 'float',
    ];

    public function supplier(): BelongsTo { return $this->belongsTo(Supplier::class); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function items(): HasMany { return $this->hasMany(PurchaseItem::class); }
    public function imeis(): HasMany { return $this->hasMany(ProductImei::class); }
}
