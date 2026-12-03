<?php

namespace App\Modules\CRM\Application\Exceptions;

use RuntimeException;

class CustomerDeletionException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly string $title,
        string $message,
        public readonly int $statusCode = 422
    ) {
        parent::__construct($message);
    }
}
