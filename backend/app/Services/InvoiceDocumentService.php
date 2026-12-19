<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\SaleInvoice;
use App\Support\CompanySettings;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Picqer\Barcode\Renderers\SvgRenderer;
use Picqer\Barcode\Types\TypeCode128;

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
            'items.product:id,name,barcode,sku', 'items.imei:id,imei,imei2,serial', 'payments');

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
            'orderTypes' => ['in_store' => 'داخل المحل', 'pickup' => 'استلام من الفرع', 'delivery' => 'توصيل'],
            'sources' => ['pos' => 'نقطة البيع', 'app' => 'التطبيق'],
            'methods' => ['cash' => 'كاش', 'knet' => 'كي نت'],
            'statuses' => ['paid' => 'مدفوعة', 'partial' => 'مدفوعة جزئياً', 'unpaid' => 'غير مدفوعة'],
            'publicUrl' => $publicUrl,
            'barcode' => $this->barcode($invoice->number, $format === '80mm' ? 260 : 220, $format === '80mm' ? 46 : 40),
            'qr' => $this->qr($publicUrl),
        ])->render();
    }

    /** Code128 of the invoice number as inline SVG. */
    protected function barcode(string $value, int $width, int $height): string
    {
        $svg = (new SvgRenderer())->render((new TypeCode128())->getBarcode($value), $width, $height);

        return preg_replace('/^<\?xml[^>]*>\s*(<!DOCTYPE[^>]*>\s*)?/', '', $svg);
    }

    /** QR of the public invoice link as inline SVG. */
    protected function qr(string $value): string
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
