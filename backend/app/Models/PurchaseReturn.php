<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseReturn extends Model
{
    protected $fillable = ['number', 'branch_id', 'supplier_id', 'purchase_invoice_id', 'user_id', 'total', 'reason', 'notes'];

    protected $casts = ['total' => 'float'];

    public function items(): HasMany { return $this->hasMany(PurchaseReturnItem::class); }
    public function supplier(): BelongsTo { return $this->belongsTo(Supplier::class); }
    public function invoice(): BelongsTo { return $this->belongsTo(PurchaseInvoice::class, 'purchase_invoice_id'); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
}
