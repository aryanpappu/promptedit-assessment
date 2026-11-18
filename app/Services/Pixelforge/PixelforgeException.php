<?php

namespace App\Services\Pixelforge;

use RuntimeException;

/**
 * An error response from Pixelforge, keeping the documented error code.
 * retryAfter is set for 429/503 responses that are safe to retry later.
 */
class PixelforgeException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly ?string $errorCode = null,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message, $status);
    }

    /** Overloaded, per-minute or concurrency limits: nothing was created, try again later. */
    public function isRetryable(): bool
    {
        return in_array($this->errorCode, ['overloaded', 'rate_limit_exceeded', 'concurrency_limit_exceeded'], true)
            || $this->status >= 500
            || $this->status === 0;
    }
}
