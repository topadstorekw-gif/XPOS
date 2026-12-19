<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductImei extends Model
{
    public const IN_STOCK = 'in_stock';
    public const IN_TRANSIT = 'in_transit';
    public const SOLD = 'sold';
    public const RETURNED = 'returned';
    public const DEFECTIVE = 'defective';
    public const INSPECTION = 'inspection';
    public const RESERVED = 'reserved';
    public const RETURNED_SUPPLIER = 'returned_supplier';

    protected $fillable = [
        'product_id', 'imei', 'imei2', 'serial', 'branch_id', 'status', 'cost',
        'purchase_invoice_id', 'purchase_item_id', 'sale_invoice_id', 'sale_item_id', 'customer_id', 'sold_at', 'app_order_id',
    ];

    protected $casts = ['cost' => 'float', 'sold_at' => 'datetime'];

    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function purchaseInvoice(): BelongsTo { return $this->belongsTo(PurchaseInvoice::class); }
    public function saleInvoice(): BelongsTo { return $this->belongsTo(SaleInvoice::class); }
    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
    public function histories(): HasMany { return $this->hasMany(ImeiHistory::class)->orderBy('id'); }
}
