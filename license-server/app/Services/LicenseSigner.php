<?php

namespace App\Services;

use RuntimeException;

/** Ed25519 signing of verification answers. Only this server holds the private key. */
class LicenseSigner
{
    public function sign(array $payload): array
    {
        $secret = base64_decode((string) config('license.private_key'), true);
        if (! $secret || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new RuntimeException('LICENSE_PRIVATE_KEY is missing or invalid. Run: php artisan license:keygen');
        }

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return [
            'payload' => base64_encode($json),
            'signature' => base64_encode(sodium_crypto_sign_detached($json, $secret)),
        ];
    }
}
