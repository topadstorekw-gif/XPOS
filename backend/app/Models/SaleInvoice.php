<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class SaleInvoice extends Model
{
    use SoftDeletes;

    public const COMPLETED = 'completed';
    public const VOIDED = 'voided';

    public const PAID = 'paid';
    public const PARTIAL = 'partial';
    public const UNPAID = 'unpaid';

    protected $fillable = [
        'number', 'branch_id', 'user_id', 'customer_id', 'cash_session_id', 'subtotal', 'discount', 'total',
        'cost_total', 'paid_amount', 'due_amount', 'payment_status', 'status', 'voided_at', 'voided_by',
        'void_reason', 'edited_at', 'edited_by', 'notes', 'public_token', 'order_type', 'delivery_address',
    ];

    public const ORDER_TYPES = ['in_store', 'pickup', 'delivery'];

    protected $casts = [
        'subtotal' => 'float', 'discount' => 'float', 'total' => 'float', 'cost_total' => 'float',
        'paid_amount' => 'float', 'due_amount' => 'float',
        'voided_at' => 'datetime', 'edited_at' => 'datetime',
    ];

    protected $hidden = ['public_token'];

    protected static function booted(): void
    {
        static::creating(function (SaleInvoice $invoice) {
            $invoice->public_token ??= (string) Str::uuid();
        });
    }

    public function publicUrl(): string
    {
        return rtrim(config('xpos.invoice_public_url'), '/').'/'.$this->public_token;
    }

    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
    public function cashSession(): BelongsTo { return $this->belongsTo(CashSession::class); }
    public function items(): HasMany { return $this->hasMany(SaleItem::class); }
    public function payments(): HasMany { return $this->hasMany(Payment::class); }
    public function voidedBy(): BelongsTo { return $this->belongsTo(User::class, 'voided_by'); }
}
