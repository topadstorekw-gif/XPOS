<?php

namespace App\Services\WhatsApp\Drivers;

use App\Services\WhatsApp\WhatsAppGateway;
use Illuminate\Support\Facades\Http;

/**
 * Official WhatsApp Cloud API. Business-initiated messages need an approved template.
 * Template params: {{1}} customer name, {{2}} invoice number, {{3}} total, {{4}} link
 */
class MetaCloudDriver implements WhatsAppGateway
{
    public function send(string $phone, string $message, array $context = []): array
    {
        $cfg = config('xpos.whatsapp.meta');
        $inv = $context['invoice'] ?? [];

        $res = Http::timeout(15)->withToken((string) $cfg['token'])
            ->post("https://graph.facebook.com/v20.0/{$cfg['phone_number_id']}/messages", [
                'messaging_product' => 'whatsapp',
                'to' => $phone,
                'type' => 'template',
                'template' => [
                    'name' => $cfg['template'],
                    'language' => ['code' => $cfg['language']],
                    'components' => [[
                        'type' => 'body',
                        'parameters' => array_map(fn ($v) => ['type' => 'text', 'text' => (string) $v], [
                            $inv['customer_name'] ?? '-', $inv['number'] ?? '-', $inv['total'] ?? '-', $inv['url'] ?? '-',
                        ]),
                    ]],
                ],
            ]);

        return ['success' => $res->successful(), 'response' => $res->json() ?? []];
    }

    public function name(): string
    {
        return 'meta';
    }
}
