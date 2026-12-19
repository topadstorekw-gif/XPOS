<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class SupplierLedgerEntry extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['supplier_id', 'branch_id', 'type', 'debit', 'credit', 'balance_after', 'reference_type', 'reference_id', 'user_id', 'notes'];

    protected $casts = ['debit' => 'float', 'credit' => 'float', 'balance_after' => 'float'];

    public function reference(): MorphTo { return $this->morphTo(); }
}
