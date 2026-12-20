<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    public const CASH = 'cash';
    public const KNET = 'knet';

    protected $fillable = [
        'branch_id', 'user_id', 'cash_session_id', 'sale_invoice_id', 'customer_receipt_id', 'supplier_payment_id', 'expense_id', 'sale_return_id', 'used_purchase_id', 'repair_ticket_id',
        'customer_id', 'method', 'amount', 'reference',
    ];

    protected $casts = ['amount' => 'float'];

    public function saleInvoice(): BelongsTo { return $this->belongsTo(SaleInvoice::class); }
    public function receipt(): BelongsTo { return $this->belongsTo(CustomerReceipt::class, 'customer_receipt_id'); }
}
