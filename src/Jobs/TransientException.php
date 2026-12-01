<?php

declare(strict_types=1);

namespace App\Jobs;

/**
 * A temporary failure where the work was certainly NOT done: a rate limit (HTTP 429), a refused connection, a
 * maintenance answer from a service that did not look at the request. The job is retried with exponential backoff.
 */
class TransientException extends \RuntimeException
{
    /** @param int $retryAfter seconds the service asked to wait (Retry-After); 0 = use the backoff schedule */
    public function __construct(string $message, private string $errorCode = 'transient', private int $retryAfter = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function retryAfter(): int
    {
        return $this->retryAfter;
    }
}
