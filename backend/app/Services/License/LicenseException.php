<?php

namespace App\Services\License;

use App\Exceptions\BusinessException;

/**
 * Hard lock (Kill-Switch). The system stops answering — it NEVER deletes or alters data.
 * Rendered as: HTTP 423 { success:false, error_code:"LICENSE_LOCKED", reason:"license_suspended", message, license }
 */
class LicenseException extends BusinessException
{
    public const STATUS = 423;
    public const CODE = 'LICENSE_LOCKED';

    public function __construct(string $message, public readonly string $reason = 'license_invalid', array $context = [])
    {
        parent::__construct($message, self::CODE, self::STATUS, $context);
    }

    public function toArray(): array
    {
        return [
            'success' => false,
            'error_code' => self::CODE,
            'reason' => $this->reason,
            'message' => $this->getMessage(),
            'license' => $this->context['license'] ?? null,
        ];
    }
}
