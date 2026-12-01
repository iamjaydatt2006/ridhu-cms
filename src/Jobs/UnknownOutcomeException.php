<?php

declare(strict_types=1);

namespace App\Jobs;

/**
 * The request may or may not have been accepted: a timeout after the request was sent, a dropped connection, an HTTP
 * 5xx from a service that may have processed it. The job must not be submitted again until the result has been looked
 * up (or the service accepts an idempotency key). The job keeps "verify first" set.
 */
final class UnknownOutcomeException extends TransientException
{
    public function __construct(string $message, string $errorCode = 'unknown_outcome', int $retryAfter = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $errorCode, $retryAfter, $previous);
    }
}
