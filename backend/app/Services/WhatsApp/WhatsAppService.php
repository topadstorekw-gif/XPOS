<?php

namespace App\Services\WhatsApp;

use App\Exceptions\BusinessException;
use App\Jobs\SendWhatsappMessage;
use App\Models\SaleInvoice;
use App\Models\WhatsappMessage;
use App\Services\WhatsApp\Drivers\LogDriver;
use App\Services\WhatsApp\Drivers\MetaCloudDriver;
use App\Services\WhatsApp\Drivers\UltraMsgDriver;
use App\Services\WhatsApp\Drivers\WebhookDriver;

class WhatsAppService
{
    public function gateway(): WhatsAppGateway
    {
        return match (config('xpos.whatsapp.driver')) {
            'webhook' => new WebhookDriver(),
            'ultramsg' => new UltraMsgDriver(),
            'meta' => new MetaCloudDriver(),
            default => new LogDriver(),
        };
    }

    public function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone);
        $cc = (string) config('xpos.whatsapp.country_code');

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }
        // Local Kuwaiti numbers are 8 digits
        if (strlen($digits) <= 8) {
            $digits = $cc.$digits;
        }

        return $digits;
    }

    public function invoiceMessage(SaleInvoice $invoice, ?string $format = null): string
    {
        $invoice->loadMissing('items.product:id,name,name_en', 'branch:id,name', 'customer:id,name');
        $cur = config('xpos.currency');
        $lines = $invoice->items->map(fn ($i) => "• {$i->product->name} × ".(float) $i->quantity.' = '.number_format((float) $i->line_total, 3))->implode("\n");

        $msg = __('مرحباً :name', ['name' => $invoice->customer?->name])."\n"
            .__('شكراً لتسوقك من :name', ['name' => $invoice->branch->name])."\n"
            .__('فاتورة رقم: :number', ['number' => $invoice->number])."\n"
            ."{$lines}\n"
            .__('الإجمالي: ').number_format((float) $invoice->total, 3)." {$cur}\n"
            .__('المدفوع: ').number_format((float) $invoice->paid_amount, 3)." {$cur}\n";

        if ((float) $invoice->due_amount > 0) {
            $msg .= __('المتبقي (آجل): ').number_format((float) $invoice->due_amount, 3)." {$cur}\n";
        }

        return $msg.__('رابط الفاتورة: ').$invoice->publicUrl($format);
    }

    /** Queue an invoice for sending. */
    /** @param string|null $format 80mm | a4 — layout of the invoice link in the message */
    public function queueInvoice(SaleInvoice $invoice, ?string $phone = null, ?string $format = null): WhatsappMessage
    {
        $phone ??= $invoice->customer?->phone;
        if (! $phone) {
            throw new BusinessException(__('لا يوجد رقم هاتف للعميل'), 'phone_required');
        }

        $message = WhatsappMessage::create([
            'sale_invoice_id' => $invoice->id,
            'customer_id' => $invoice->customer_id,
            'phone' => $this->normalizePhone($phone),
            'message' => $this->invoiceMessage($invoice, $format),
            'provider' => $this->gateway()->name(),
            'status' => 'queued',
        ]);

        SendWhatsappMessage::dispatch($message->id);

        return $message;
    }

    public function deliver(WhatsappMessage $message): WhatsappMessage
    {
        $invoice = $message->sale_invoice_id ? SaleInvoice::with('customer')->find($message->sale_invoice_id) : null;

        try {
            $result = $this->gateway()->send($message->phone, $message->message, [
                'invoice' => $invoice ? [
                    'id' => $invoice->id, 'number' => $invoice->number, 'total' => (float) $invoice->total,
                    'paid' => (float) $invoice->paid_amount, 'due' => (float) $invoice->due_amount,
                    'customer_name' => $invoice->customer?->name, 'url' => $invoice->publicUrl(),
                ] : null,
            ]);
        } catch (\Throwable $e) {
            $result = ['success' => false, 'response' => ['error' => $e->getMessage()]];
        }

        $message->update([
            'status' => $result['success'] ? 'sent' : 'failed',
            'response' => $result['response'],
            'attempts' => $message->attempts + 1,
            'sent_at' => $result['success'] ? now() : null,
        ]);

        return $message;
    }
}
