<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\SaleInvoice;
use App\Support\CompanySettings;

/**
 * Printable invoice documents: thermal 80mm receipt and standard A4.
 * Read-only: builds HTML from the stored invoice, never changes data.
 */
class InvoiceDocumentService
{
    public const FORMATS = ['80mm', 'a4'];

    public function render(SaleInvoice $invoice, string $format): string
    {
        if (! in_array($format, self::FORMATS, true)) {
            throw new BusinessException('صيغة الفاتورة غير مدعومة', 'invalid_format');
        }

        $invoice->loadMissing('branch:id,code,name,phone,address', 'customer:id,name,phone', 'user:id,name',
            'items.product:id,name,barcode', 'items.imei:id,imei', 'payments');

        $currency = config('xpos.currency');
        $decimals = (int) (config('xpos.currencies')[$currency] ?? 3);

        return view('invoices.document', [
            'format' => $format,
            'invoice' => $invoice,
            'company' => [
                'name' => CompanySettings::get('company.name', config('app.name')),
                'phone' => CompanySettings::get('company.phone'),
                'address' => CompanySettings::get('company.address'),
            ],
            'payments' => $invoice->payments->where('amount', '>', 0)->values(),
            'money' => fn ($n) => number_format((float) $n, $decimals).' '.$currency,
            'orderTypes' => ['in_store' => 'داخل المحل', 'pickup' => 'استلام من الفرع', 'delivery' => 'توصيل'],
            'methods' => ['cash' => 'كاش', 'knet' => 'كي نت'],
            'publicUrl' => $invoice->publicUrl($format),
        ])->render();
    }
}
