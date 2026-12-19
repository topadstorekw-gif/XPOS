<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SaleInvoice;

/** GET /public/invoices/{token} — invoice data for the link sent by WhatsApp (no auth, no cost data). */
class PublicInvoiceController extends Controller
{
    public function show(string $token)
    {
        $invoice = SaleInvoice::query()->where('public_token', $token)
            ->with('branch:id,name,phone,address', 'customer:id,name', 'items.product:id,name', 'items.imei:id,imei', 'payments:id,sale_invoice_id,method,amount')
            ->firstOrFail();

        return $this->ok([
            'number' => $invoice->number,
            'date' => $invoice->created_at,
            'status' => $invoice->status,
            'branch' => $invoice->branch,
            'customer' => $invoice->customer?->name,
            'items' => $invoice->items->map(fn ($i) => [
                'name' => $i->product->name, 'imei' => $i->imei?->imei, 'quantity' => (float) $i->quantity,
                'unit_price' => (float) $i->unit_price, 'discount' => (float) $i->discount, 'total' => (float) $i->line_total,
            ]),
            'subtotal' => (float) $invoice->subtotal,
            'discount' => (float) $invoice->discount,
            'total' => (float) $invoice->total,
            'paid' => (float) $invoice->paid_amount,
            'due' => (float) $invoice->due_amount,
            'payments' => $invoice->payments->where('amount', '>', 0)->map(fn ($p) => ['method' => $p->method, 'amount' => (float) $p->amount])->values(),
            'currency' => config('xpos.currency'),
        ]);
    }
}
