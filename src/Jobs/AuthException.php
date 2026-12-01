<?php

declare(strict_types=1);

namespace App\Jobs;

/**
 * The service refused the credentials: an expired, revoked or under-privileged access token. Different from a network
 * failure: retrying with the same token cannot work, and the circuit breaker must not open (the service is fine).
 * The job becomes "failed" with error code "auth" and waits for a person to reconnect the account and retry it.
 */
final class AuthException extends PermanentException
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 'auth', $previous);
    }
}
