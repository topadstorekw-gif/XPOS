<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class ImeiHistory extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'product_imei_id', 'event', 'branch_id', 'from_branch_id', 'to_branch_id',
        'reference_type', 'reference_id', 'customer_id', 'user_id', 'notes',
    ];

    public function imei(): BelongsTo { return $this->belongsTo(ProductImei::class, 'product_imei_id'); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function fromBranch(): BelongsTo { return $this->belongsTo(Branch::class, 'from_branch_id'); }
    public function toBranch(): BelongsTo { return $this->belongsTo(Branch::class, 'to_branch_id'); }
    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function reference(): MorphTo { return $this->morphTo(); }
}
