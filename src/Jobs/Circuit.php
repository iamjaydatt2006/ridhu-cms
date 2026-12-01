<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Database;

/**
 * Circuit breaker per external service (table service_circuits). After $threshold consecutive transient failures the
 * circuit opens: jobs of that service are put back in the queue untouched instead of hammering a service that is down.
 * After the cooldown (2 min, then doubling up to 1 h) exactly one job is let through as a probe; success closes the
 * circuit, failure reopens it for longer. State is in the database, so every worker and every cron run agrees.
 */
final class Circuit
{
    public static int $threshold = 5;

    /** May a job of $service run now? Returns the seconds to wait when not (0 = allowed). */
    public static function wait(string $service): int
    {
        if ($service === '') {
            return 0;
        }
        $r = Database::selectOne('SELECT state, TIMESTAMPDIFF(SECOND, NOW(), open_until) left_s FROM service_circuits WHERE service = :s', [':s' => $service]);
        if ($r === null || $r['state'] === 'closed') {
            return 0;
        }
        $left = (int) ($r['left_s'] ?? 0);
        if ($left > 0) {
            return $left;                                    // open (cooling down) or a probe is in flight
        }
        // cooldown over (or the probe died): one caller wins the right to probe
        $n = Database::execute(
            "UPDATE service_circuits SET state = 'half_open', open_until = DATE_ADD(NOW(), INTERVAL 60 SECOND), updated_at = NOW()
              WHERE service = :s AND state IN ('open','half_open') AND open_until <= NOW()",
            [':s' => $service]
        );
        return $n === 1 ? 0 : 60;
    }

    public static function success(string $service): void
    {
        if ($service === '') {
            return;
        }
        Database::execute(
            "INSERT INTO service_circuits (service, state, failures, last_success_at, updated_at) VALUES (:s, 'closed', 0, NOW(), NOW())
             ON DUPLICATE KEY UPDATE state = 'closed', failures = 0, open_until = NULL, last_success_at = NOW(), updated_at = NOW()",
            [':s' => $service]
        );
    }

    public static function failure(string $service, string $why): void
    {
        if ($service === '') {
            return;
        }
        Database::execute(
            "INSERT INTO service_circuits (service, state, failures, last_error, updated_at) VALUES (:s, 'closed', 1, :e, NOW())
             ON DUPLICATE KEY UPDATE failures = failures + 1, last_error = VALUES(last_error), updated_at = NOW()",
            [':s' => $service, ':e' => mb_substr($why, 0, 300)]
        );
        $r = Database::selectOne('SELECT state, failures, opened_count FROM service_circuits WHERE service = :s', [':s' => $service]);
        if ($r !== null && ($r['state'] === 'half_open' || (int) $r['failures'] >= self::$threshold)) {
            $cool = (int) min(3600, 120 * (2 ** min(5, (int) $r['opened_count'])));
            Database::execute(
                "UPDATE service_circuits SET state = 'open', opened_count = opened_count + 1, open_until = DATE_ADD(NOW(), INTERVAL $cool SECOND), updated_at = NOW() WHERE service = :s",
                [':s' => $service]
            );
        }
    }

    /** @return list<array<string,mixed>> */
    public static function all(): array
    {
        return Database::select('SELECT service, state, failures, opened_count, open_until, last_error, last_success_at, updated_at FROM service_circuits ORDER BY service');
    }
}
