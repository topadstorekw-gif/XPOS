<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Supplier extends Model
{
    use SoftDeletes;

    protected $attributes = ['balance' => 0, 'opening_balance' => 0, 'is_active' => true];

    protected $fillable = ['name', 'phone', 'phone_alt', 'email', 'address', 'branch_id', 'balance', 'opening_balance', 'is_active', 'notes'];

    protected $casts = ['balance' => 'float', 'opening_balance' => 'float', 'is_active' => 'boolean'];

    /** Supplier used for stock added from the product screen (no real supplier). */
    public const OPENING = 'مخزون افتتاحي';

    /** The system "opening stock" supplier is shown in the request language. */
    protected function name(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::get(fn (?string $v) => $v === self::OPENING ? __($v) : $v);
    }

    public function purchaseInvoices(): HasMany
    {
        return $this->hasMany(PurchaseInvoice::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SupplierPayment::class);
    }

    public function ledger(): HasMany
    {
        return $this->hasMany(SupplierLedgerEntry::class);
    }

    public function branch(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
