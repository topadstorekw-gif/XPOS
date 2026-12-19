<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Customer extends Model
{
    use SoftDeletes;

    protected $attributes = ['balance' => 0];

    protected $fillable = ['name', 'phone', 'phone_alt', 'email', 'civil_id', 'address', 'credit_limit', 'branch_id', 'notes'];

    protected $casts = ['balance' => 'float', 'credit_limit' => 'float'];

    public function saleInvoices(): HasMany
    {
        return $this->hasMany(SaleInvoice::class);
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(CustomerReceipt::class);
    }

    public function ledger(): HasMany
    {
        return $this->hasMany(CustomerLedgerEntry::class);
    }

    public function imeis(): HasMany
    {
        return $this->hasMany(ProductImei::class);
    }

    public function branch(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function scopeWithDebt(Builder $q): Builder
    {
        return $q->where('balance', '>', 0);
    }

    public function scopeSettled(Builder $q): Builder
    {
        return $q->where('balance', '<=', 0);
    }
}
