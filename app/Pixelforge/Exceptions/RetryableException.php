<?php

namespace App\Pixelforge\Exceptions;

use Throwable;

/**
 * Temporary problem: the same request may succeed later.
 */
class RetryableException extends PixelforgeException
{
    public function __construct(
        string $errorCode,
        string $message,
        public readonly ?int $retryAfter = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($errorCode, $message, $previous);
    }
}
