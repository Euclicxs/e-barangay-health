<?php

namespace App\Support;

use RuntimeException;

final class VaccineInventoryException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode = 'VACCINE_INVENTORY_ERROR',
        public readonly int $httpStatus = 409,
    ) {
        parent::__construct($message);
    }
}
