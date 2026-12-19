<?php

namespace App\Exceptions;

use RuntimeException;

/** A business-rule violation returned to the client as HTTP 422 (or a custom status). */
class BusinessException extends RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode = 'business_error', public readonly int $status = 422, public readonly array $context = [])
    {
        parent::__construct($message);
    }
}
