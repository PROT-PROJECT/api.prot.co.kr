<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

class TossPaymentException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?string $tossCode = null,
        public readonly ?int $httpStatus = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
