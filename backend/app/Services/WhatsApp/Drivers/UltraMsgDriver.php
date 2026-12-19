<?php

namespace App\Services\WhatsApp\Drivers;

use App\Services\WhatsApp\WhatsAppGateway;
use Illuminate\Support\Facades\Http;

class UltraMsgDriver implements WhatsAppGateway
{
    public function send(string $phone, string $message, array $context = []): array
    {
        $cfg = config('xpos.whatsapp.ultramsg');

        $res = Http::timeout(15)->asForm()->post("https://api.ultramsg.com/{$cfg['instance']}/messages/chat", [
            'token' => $cfg['token'], 'to' => '+'.$phone, 'body' => $message,
        ]);

        return ['success' => $res->successful() && ! isset($res->json()['error']), 'response' => $res->json() ?? []];
    }

    public function name(): string
    {
        return 'ultramsg';
    }
}
