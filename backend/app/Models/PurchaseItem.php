<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseItem extends Model
{
    protected $fillable = ['purchase_invoice_id', 'product_id', 'quantity', 'unit_cost', 'line_total'];

    protected $casts = ['quantity' => 'float', 'unit_cost' => 'float', 'line_total' => 'float'];

    public function invoice(): BelongsTo { return $this->belongsTo(PurchaseInvoice::class, 'purchase_invoice_id'); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
    public function imeis(): HasMany { return $this->hasMany(ProductImei::class); }
}
