<?php

namespace App\Events;

use App\Models\SaleInvoice;
use Illuminate\Foundation\Events\Dispatchable;

class SaleCompleted
{
    use Dispatchable;

    public function __construct(public SaleInvoice $invoice, public bool $sendWhatsapp = false) {}
}
