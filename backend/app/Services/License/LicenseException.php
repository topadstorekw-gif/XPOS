<?php

namespace App\Services\License;

use App\Exceptions\BusinessException;

class LicenseException extends BusinessException
{
    public function __construct(string $message, string $errorCode = 'license_invalid', array $context = [])
    {
        parent::__construct($message, $errorCode, 402, $context);
    }
}
