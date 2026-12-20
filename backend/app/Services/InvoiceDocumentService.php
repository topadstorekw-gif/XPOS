<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\SaleInvoice;
use App\Support\CompanySettings;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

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
            throw new BusinessException(__('صيغة الفاتورة غير مدعومة'), 'invalid_format');
        }

        $invoice->loadMissing('branch:id,code,name,phone,address', 'customer:id,name,phone', 'user:id,name',
            'items.product:id,name,name_en,barcode,sku,condition', 'items.imei:id,imei,imei2,serial', 'payments', 'repairTicket');

        $currency = config('xpos.currency');
        $decimals = (int) (config('xpos.currencies')[$currency] ?? 3);
        $publicUrl = $invoice->publicUrl($format);

        return view('invoices.document', [
            'format' => $format,
            'invoice' => $invoice,
            'company' => [
                'name' => CompanySettings::get('company.name', config('app.name')),
                'phone' => $invoice->branch->phone ?: CompanySettings::get('company.phone'),
                'email' => CompanySettings::get('company.email'),
                'address' => $invoice->branch->address ?: CompanySettings::get('company.address'),
            ],
            'terms' => CompanySettings::get('invoice.terms') ?: config('xpos.invoice_terms'),
            'header' => CompanySettings::get('invoice.header'),
            'footer' => CompanySettings::get('invoice.footer'),
            'width' => (int) (CompanySettings::get('printer.width') ?: 80) === 58 ? 58 : 80,
            'showQr' => (string) CompanySettings::get('invoice.show_qr', '1') !== '0',
            'payments' => $invoice->payments->where('amount', '>', 0)->values(),
            'decimals' => $decimals,
            'currency' => $currency,
            'money' => fn ($n) => number_format((float) $n, $decimals),
            'orderTypes' => ['in_store' => __('داخل المحل'), 'pickup' => __('استلام من الفرع'), 'delivery' => __('توصيل')],
            'sources' => ['pos' => __('نقطة البيع'), 'app' => __('التطبيق'), 'repair' => __('قسم الصيانة')],
            'methods' => ['cash' => __('كاش'), 'knet' => __('كي نت')],
            'statuses' => ['paid' => __('مدفوعة'), 'partial' => __('مدفوعة جزئياً'), 'unpaid' => __('غير مدفوعة')],
            'publicUrl' => $publicUrl,
            'barcode' => $this->barcode($invoice->number, $format === '80mm' ? 260 : 220, $format === '80mm' ? 46 : 40),
            'qr' => $this->qr($publicUrl),
        ])->render();
    }

    /** Code128 of the invoice number as inline SVG. */
    public function barcode(string $value, int $width, int $height): string
    {
        return \App\Support\Barcode::code128($value, $width, $height);
    }

    /** QR of the public invoice link as inline SVG. */
    public function qr(string $value): string
    {
        $options = new QROptions([
            'outputType' => QROutputInterface::MARKUP_SVG,
            'outputBase64' => false,
            'addQuietzone' => false,
            'svgAddXmlHeader' => false,
            'drawLightModules' => false,
        ]);

        return (new QRCode($options))->render($value);
    }
}
