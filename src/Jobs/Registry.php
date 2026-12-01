<?php

declare(strict_types=1);

namespace App\Jobs;

/**
 * Job types and the code that runs them. A handler is a callable receiving the claimed job row (payload already
 * decoded into $job['data']) and returning null or an array with optional 'external_id', 'external_url' and 'result'.
 * It reports problems by throwing TransientException, UnknownOutcomeException, AuthException or PermanentException;
 * any other throwable counts as a transient failure until the retry limit is reached.
 */
final class Registry
{
    /** @var array<string,array{handler:callable,service:string,lease:int,max_attempts:int}> */
    private static array $types = [];
    private static bool $booted = false;

    /** @param array{service?:string,lease?:int,max_attempts?:int} $o service = circuit-breaker name, lease = seconds a claim stays valid */
    public static function register(string $type, callable $handler, array $o = []): void
    {
        self::$types[$type] = [
            'handler' => $handler,
            'service' => (string) ($o['service'] ?? ''),
            'lease' => max(30, (int) ($o['lease'] ?? 300)),
            'max_attempts' => max(1, (int) ($o['max_attempts'] ?? 6)),
        ];
    }

    /** @return array{handler:callable,service:string,lease:int,max_attempts:int}|null */
    public static function get(string $type): ?array
    {
        self::boot();
        return self::$types[$type] ?? null;
    }

    /** @return list<string> */
    public static function types(): array
    {
        self::boot();
        return array_keys(self::$types);
    }

    private static function boot(): void
    {
        if (self::$booted) {
            return;
        }
        self::$booted = true;
        Social\Publisher::register();
    }

    /** Tests: forget everything registered. */
    public static function reset(): void
    {
        self::$types = [];
        self::$booted = false;
    }
}
