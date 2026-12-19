<?php

namespace App\Services\License;

/**
 * Signed proof that THIS request passed the license gate.
 * Created only by LicenseGuard::establish() and verified by LicenseGuard::require()
 * in every core module. A missing or forged context locks the module.
 */
final class LicenseContext
{
    public function __construct(
        public readonly string $requestId,
        public readonly int $issuedAt,
        public readonly string $payloadHash,  // sha256 of the Ed25519-signed server answer
        public readonly string $domain,
        public readonly ?string $expiresAt,
        public readonly ?string $validUntil,
        public readonly array $disabledModules,
        public readonly string $mac,          // HMAC-SHA256 over all fields above
    ) {}

    public function signedFields(): string
    {
        return implode('|', [
            $this->requestId, $this->issuedAt, $this->payloadHash, $this->domain,
            $this->expiresAt ?? '-', $this->validUntil ?? '-', implode(',', $this->disabledModules),
        ]);
    }
}
