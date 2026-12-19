<?php

namespace App\Services\WhatsApp\Drivers;

use App\Services\WhatsApp\WhatsAppGateway;
use Illuminate\Support\Facades\Http;

/**
 * Generic driver: POSTs a JSON payload to any gateway / n8n / Zapier / custom service.
 * Payload: { phone, message, invoice: {...}, event: "invoice.created" }
 * Header : Authorization: Bearer {WHATSAPP_WEBHOOK_TOKEN}
 */
class WebhookDriver implements WhatsAppGateway
{
    public function send(string $phone, string $message, array $context = []): array
    {
        $cfg = config('xpos.whatsapp.webhook');

        $res = Http::timeout(15)->withToken((string) $cfg['token'])->acceptJson()
            ->post((string) $cfg['url'], array_merge(['event' => 'invoice.created', 'phone' => $phone, 'message' => $message], $context));

        return ['success' => $res->successful(), 'response' => ['status' => $res->status(), 'body' => $res->json() ?? $res->body()]];
    }

    public function name(): string
    {
        return 'webhook';
    }
}
