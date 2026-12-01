<?php

declare(strict_types=1);

namespace App\Jobs\Social;

/**
 * What the publishing job needs from a social platform connector (Instagram, X, Facebook, …). A connector is a small
 * class that talks to one platform's API; it is registered with Platforms::register(). The CMS ships no connector:
 * it needs that platform's app credentials and approval. The contract is what makes retries safe.
 *
 * Mapping of API answers (the connector's job):
 *   429 / "rate limit"                          → throw TransientException(…, 'rate_limited', $retryAfterSeconds)
 *   401, 190, "token expired", missing scope    → throw AuthException
 *   400 / 403 / 422 (content rejected)          → throw PermanentException
 *   connection refused before sending           → throw TransientException
 *   timeout after sending, dropped connection,
 *   5xx (the platform may have created the post) → throw UnknownOutcomeException
 */
interface Platform
{
    /** Short lowercase name, also the circuit-breaker name: "instagram", "x", "facebook". */
    public function name(): string;

    /** Does the platform accept an idempotency key, so that sending the same key twice can create at most one post? */
    public function supportsIdempotencyKey(): bool;

    /** Can the connector look a post up by its idempotency key (hidden marker, client reference, recent posts)? */
    public function supportsLookup(): bool;

    /** Check the token and the permissions before anything is sent. Throws AuthException / TransientException. @param array<string,mixed> $payload */
    public function checkAccount(array $payload): void;

    /**
     * Look for a post created with this key. null = it is certainly not there. Throw UnknownOutcomeException when the
     * answer cannot be trusted (the lookup itself failed).
     *
     * @param array<string,mixed> $payload
     * @return array{id:string,url?:string}|null
     */
    public function findPost(string $idempotencyKey, array $payload): ?array;

    /**
     * Create the post and return what the platform confirmed. An answer without a post id is not a confirmation.
     *
     * @param array<string,mixed> $payload
     * @return array{id:string,url?:string}
     */
    public function publish(string $idempotencyKey, array $payload): array;
}
