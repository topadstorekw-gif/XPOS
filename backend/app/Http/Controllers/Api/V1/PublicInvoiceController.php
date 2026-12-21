<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\SaleInvoice;
use App\Services\InvoiceDocumentService;
use App\Services\License\LicenseService;
use Illuminate\Http\Request;

/** GET /public/invoices/{token} — invoice data for the link sent by WhatsApp (no auth, no cost data). */
class PublicInvoiceController extends Controller
{
    public function show(string $token)
    {
        $invoice = SaleInvoice::query()->where('public_token', $token)
            ->with('branch:id,name,phone,address', 'customer:id,name', 'items.product:id,name,name_en', 'items.imei:id,imei', 'payments:id,sale_invoice_id,method,amount')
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
            'payments' => Payment::onInvoice($invoice)->map(fn ($p) => ['method' => $p->method, 'amount' => (float) $p->amount])->values(),
            'currency' => config('xpos.currency'),
        ]);
    }

    /**
     * GET /i/{token}?f=80mm|a4 — printable page opened from the WhatsApp link (web route, no auth).
     * Hard lock only (423) when the license is not valid; nothing is deleted.
     */
    public function page(Request $request, string $token, LicenseService $license, InvoiceDocumentService $documents)
    {
        if (! $license->state()['valid']) {
            $l = app()->getLocale();

            return response('<!DOCTYPE html><html lang="'.$l.'" dir="'.($l === 'en' ? 'ltr' : 'rtl').'"><meta charset="utf-8"><body style="font-family:system-ui;padding:24px">'
                .'<h1>'.e(__('تم إيقاف النظام')).'</h1><p>'.e(__('يرجى التواصل مع المتجر.')).' (LICENSE_LOCKED)</p></body></html>', 423, ['Content-Type' => 'text/html; charset=UTF-8']);
        }

        $invoice = SaleInvoice::query()->where('public_token', $token)->firstOrFail();
        $format = in_array($request->query('f'), InvoiceDocumentService::FORMATS, true) ? $request->query('f') : 'a4';

        return response($documents->render($invoice, $format), 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }
}
