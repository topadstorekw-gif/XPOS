<?php

namespace App\Listeners;

use App\Events\SaleCompleted;
use App\Services\WhatsApp\WhatsAppService;
use Illuminate\Support\Facades\Log;

class SendInvoiceViaWhatsapp
{
    public function __construct(protected WhatsAppService $whatsapp) {}

    public function handle(SaleCompleted $event): void
    {
        if (! config('xpos.whatsapp.enabled') || ! $event->sendWhatsapp) {
            return;
        }

        $event->invoice->loadMissing('customer');
        if (! $event->invoice->customer?->phone) {
            return;
        }

        try {
            $this->whatsapp->queueInvoice($event->invoice);
        } catch (\Throwable $e) {
            Log::warning('WhatsApp queue failed: '.$e->getMessage());
        }
    }
}
