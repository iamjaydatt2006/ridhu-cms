<?php

declare(strict_types=1);

namespace App\Jobs;

/**
 * A failure that retrying cannot fix without a person: invalid content, a missing image, a rejected request (HTTP 400,
 * 403, 422), no connector for the platform. The job becomes "failed", keeps its payload and can be retried by hand
 * after the cause is fixed.
 */
class PermanentException extends \RuntimeException
{
    public function __construct(string $message, private string $errorCode = 'permanent', ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
