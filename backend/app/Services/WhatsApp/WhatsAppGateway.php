<?php

namespace App\Services\WhatsApp;

interface WhatsAppGateway
{
    /**
     * Send a text message.
     *
     * @return array{success: bool, response: array}
     */
    public function send(string $phone, string $message, array $context = []): array;

    public function name(): string;
}
