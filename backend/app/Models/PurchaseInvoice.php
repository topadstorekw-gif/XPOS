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
        'due_date', 'payment_method', 'attachment_path', 'attachment_name',
    ];

    protected $hidden = ['attachment_path'];

    protected $appends = ['payment_status', 'has_attachment'];

    /** paid | partial | credit (آجل) */
    public function getPaymentStatusAttribute(): string
    {
        if ((float) $this->due_amount <= 0.0005) {
            return 'paid';
        }

        return (float) $this->paid_amount > 0 ? 'partial' : 'credit';
    }

    public function getHasAttachmentAttribute(): bool
    {
        return (bool) $this->attachment_path;
    }

    protected $casts = [
        'invoice_date' => 'date:Y-m-d',
        'due_date' => 'date:Y-m-d',
        'subtotal' => 'float', 'discount' => 'float', 'total' => 'float',
        'paid_amount' => 'float', 'due_amount' => 'float',
    ];

    public function supplier(): BelongsTo { return $this->belongsTo(Supplier::class); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function items(): HasMany { return $this->hasMany(PurchaseItem::class); }
    public function imeis(): HasMany { return $this->hasMany(ProductImei::class); }
}
