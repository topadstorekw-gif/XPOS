<?php

namespace App\Services\WhatsApp\Drivers;

use App\Services\WhatsApp\WhatsAppGateway;
use Illuminate\Support\Facades\Log;

/** Development driver: writes the message to the log instead of sending it. */
class LogDriver implements WhatsAppGateway
{
    public function send(string $phone, string $message, array $context = []): array
    {
        Log::info('[WhatsApp:log] to '.$phone, ['message' => $message]);

        return ['success' => true, 'response' => ['driver' => 'log']];
    }

    public function name(): string
    {
        return 'log';
    }
}
