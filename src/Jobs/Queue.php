<?php

declare(strict_types=1);

namespace App\Jobs;

use App\AppErrors;
use App\Database;

/**
 * The job queue (table `jobs`). Every state change is one conditional UPDATE, so two workers can never both claim or
 * both complete the same job, and nothing depends on PHP variables, sessions or file locks.
 *
 * States
 *   pending        due now, waiting for a worker
 *   scheduled      due at a later time (scheduled_at / available_at in the future)
 *   processing     claimed by a worker, with a lease; a worker that dies leaves a lease that expires
 *   completed      done and confirmed
 *   failed         permanent failure (rejected content, missing asset, expired token): needs a person, can be retried by hand
 *   retry_pending  transient failure: will run again at available_at (exponential backoff)
 *   cancelled      withdrawn by an administrator
 *   dead_letter    retries used up: kept with its payload and error history, retried by hand only
 *
 * `scheduled_at` is when the job was meant to run and never changes. `available_at` is when it may run next (moves with
 * backoff). `first_started_at` / `started_at` record when it really ran, so a late run is visible as the difference.
 */
final class Queue
{
    public const PENDING = 'pending';
    public const SCHEDULED = 'scheduled';
    public const PROCESSING = 'processing';
    public const COMPLETED = 'completed';
    public const FAILED = 'failed';
    public const RETRY_PENDING = 'retry_pending';
    public const CANCELLED = 'cancelled';
    public const DEAD_LETTER = 'dead_letter';

    public const STATES = [self::PENDING, self::SCHEDULED, self::PROCESSING, self::COMPLETED, self::FAILED, self::RETRY_PENDING, self::CANCELLED, self::DEAD_LETTER];
    /** States a worker may claim. */
    private const CLAIMABLE = "('pending','scheduled','retry_pending')";

    /** First retry after this many seconds; doubles each time, capped. */
    public static int $backoffBase = 60;
    public static int $backoffCap = 3600;

    /**
     * Add a job. With an idempotency key the same key can never be queued twice (a second call returns the existing job).
     *
     * @param array<string,mixed> $payload
     * @param array{article_id?:int,run_at?:int,idempotency_key?:string,max_attempts?:int,service?:string} $o
     * @return array{id:int,created:bool,status:string}
     */
    public static function enqueue(string $type, array $payload = [], array $o = []): array
    {
        $now = time();
        $runAt = (int) ($o['run_at'] ?? $now);
        $reg = Registry::get($type);
        $key = isset($o['idempotency_key']) && $o['idempotency_key'] !== '' ? mb_substr((string) $o['idempotency_key'], 0, 160) : null;
        $status = $runAt > $now ? self::SCHEDULED : self::PENDING;
        $when = date('Y-m-d H:i:s', $runAt);
        try {
            Database::execute(
                'INSERT INTO jobs (type, service, article_id, idempotency_key, status, payload, scheduled_at, available_at, max_attempts, created_at, updated_at)
                 VALUES (:t, :s, :a, :k, :st, :p, :w, :w2, :m, NOW(), NOW())',
                [':t' => $type, ':s' => (string) ($o['service'] ?? $reg['service'] ?? ''), ':a' => isset($o['article_id']) ? (int) $o['article_id'] : null,
                    ':k' => $key, ':st' => $status, ':p' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
                    ':w' => $when, ':w2' => $when, ':m' => (int) ($o['max_attempts'] ?? $reg['max_attempts'] ?? 6)]
            );
            return ['id' => Database::lastInsertId(), 'created' => true, 'status' => $status];
        } catch (\PDOException $e) {
            if ($key !== null && (int) ($e->errorInfo[1] ?? 0) === 1062) {
                $row = Database::selectOne('SELECT id, status FROM jobs WHERE idempotency_key = :k', [':k' => $key]);
                if ($row !== null) {
                    return ['id' => (int) $row['id'], 'created' => false, 'status' => (string) $row['status']];
                }
            }
            throw $e;
        }
    }

    /**
     * Claim up to $limit due jobs for $worker. Each claim is an UPDATE guarded by the job's current state: of two
     * workers racing for one job exactly one sees an affected row.
     *
     * @param list<string> $types limit to these job types (empty = all registered)
     * @return list<array<string,mixed>> claimed rows, payload decoded into 'data'
     */
    public static function claim(string $worker, int $limit = 1, array $types = []): array
    {
        $types = $types !== [] ? $types : Registry::types();
        if ($types === []) {
            return [];
        }
        $in = implode(',', array_map(static fn (int $i): string => ':t' . $i, array_keys($types)));
        $params = [];
        foreach (array_values($types) as $i => $t) {
            $params[':t' . $i] = $t;
        }
        $ids = Database::select(
            'SELECT id, type FROM jobs WHERE status IN ' . self::CLAIMABLE . ' AND available_at <= NOW() AND type IN (' . $in . ')
              ORDER BY available_at ASC, id ASC LIMIT ' . max(1, $limit * 4),
            $params
        );
        $out = [];
        foreach ($ids as $c) {
            $lease = (int) (Registry::get((string) $c['type'])['lease'] ?? 300);
            $n = Database::execute(
                'UPDATE jobs SET status = \'processing\', worker_id = :w, started_at = NOW(), first_started_at = COALESCE(first_started_at, NOW()),
                        lease_expires_at = DATE_ADD(NOW(), INTERVAL ' . $lease . ' SECOND), attempts = attempts + 1, updated_at = NOW()
                  WHERE id = :id AND status IN ' . self::CLAIMABLE . ' AND available_at <= NOW()',
                [':w' => $worker, ':id' => (int) $c['id']]
            );
            if ($n === 1) {
                $row = self::find((int) $c['id']);
                if ($row !== null) {
                    $out[] = $row;
                }
                if (count($out) >= $limit) {
                    break;
                }
            }
        }
        return $out;
    }

    /** @return array<string,mixed>|null the job with its payload decoded into 'data' */
    public static function find(int $id): ?array
    {
        $r = Database::selectOne('SELECT * FROM jobs WHERE id = :id', [':id' => $id]);
        if ($r === null) {
            return null;
        }
        $d = json_decode((string) ($r['payload'] ?? ''), true);
        $r['data'] = is_array($d) ? $d : [];
        $res = json_decode((string) ($r['result'] ?? ''), true);
        $r['result_data'] = is_array($res) ? $res : [];
        return $r;
    }

    /** Longer lease for a job that is still working (handlers that run for minutes call this). */
    public static function extendLease(array $job, int $seconds): bool
    {
        return Database::execute(
            "UPDATE jobs SET lease_expires_at = DATE_ADD(NOW(), INTERVAL " . max(30, $seconds) . " SECOND) WHERE id = :id AND status = 'processing' AND worker_id = :w AND attempts = :a",
            [':id' => (int) $job['id'], ':w' => (string) $job['worker_id'], ':a' => (int) $job['attempts']]
        ) === 1;
    }

    /**
     * Remember that a request is about to leave (or has left) whose outcome would be unknown after a crash or a
     * timeout. A recovered job with this flag must look the result up before it submits again.
     */
    public static function setVerifyFirst(array $job, bool $on): void
    {
        Database::execute('UPDATE jobs SET verify_first = :v, updated_at = NOW() WHERE id = :id AND worker_id = :w AND attempts = :a',
            [':v' => $on ? 1 : 0, ':id' => (int) $job['id'], ':w' => (string) $job['worker_id'], ':a' => (int) $job['attempts']]);
    }

    /**
     * @param array{external_id?:string,external_url?:string,result?:array<mixed>} $res
     * @return bool false when this worker no longer owns the job (its lease expired and the job moved on)
     */
    public static function complete(array $job, array $res, int $ms): bool
    {
        $n = Database::execute(
            "UPDATE jobs SET status = 'completed', completed_at = NOW(), lease_expires_at = NULL, verify_first = 0, duration_ms = :ms,
                    external_id = :e, external_url = :u, result = :r, last_error = NULL, last_error_code = NULL, updated_at = NOW()
              WHERE id = :id AND status = 'processing' AND worker_id = :w AND attempts = :a",
            [':ms' => $ms, ':e' => isset($res['external_id']) ? mb_substr((string) $res['external_id'], 0, 190) : null,
                ':u' => isset($res['external_url']) ? mb_substr((string) $res['external_url'], 0, 500) : null,
                ':r' => json_encode($res['result'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
                ':id' => (int) $job['id'], ':w' => (string) $job['worker_id'], ':a' => (int) $job['attempts']]
        );
        self::attempt($job, $n === 1 ? 'completed' : 'lost', null, $n === 1 ? '' : 'finished after the lease expired; result discarded', $ms);
        return $n === 1;
    }

    /**
     * Record a failure and decide what happens next. Returns the new state.
     */
    public static function fail(array $job, \Throwable $e, int $ms): string
    {
        $attempts = (int) $job['attempts'];
        $max = (int) $job['max_attempts'];
        $msg = AppErrors::redact(mb_substr($e->getMessage(), 0, 1000));
        $code = method_exists($e, 'errorCode') ? (string) $e->errorCode() : ($e instanceof \PDOException ? 'database' : 'error');
        $verify = $e instanceof UnknownOutcomeException;

        if ($e instanceof PermanentException) {
            $state = self::FAILED;
            $delay = 0;
        } elseif ($attempts >= $max) {
            $state = self::DEAD_LETTER;
            $delay = 0;
        } else {
            $state = self::RETRY_PENDING;
            $delay = $e instanceof TransientException && $e->retryAfter() > 0 ? min(21600, $e->retryAfter()) : self::backoff($attempts);
            if ($verify) {
                $delay = max($delay, 120);               // give an eventually consistent service time to show the post before it is looked up
            }
        }
        $sets = "status = :st, last_error = :m, last_error_code = :c, duration_ms = :ms, lease_expires_at = NULL, updated_at = NOW(),
                 available_at = DATE_ADD(NOW(), INTERVAL " . (int) $delay . " SECOND)";
        if ($verify) {
            $sets .= ', verify_first = 1';
        }
        if ($state === self::FAILED || $state === self::DEAD_LETTER) {
            $sets .= ', completed_at = NULL';
        }
        $n = Database::execute(
            'UPDATE jobs SET ' . $sets . " WHERE id = :id AND status = 'processing' AND worker_id = :w AND attempts = :a",
            [':st' => $state, ':m' => $msg, ':c' => mb_substr($code, 0, 40), ':ms' => $ms, ':id' => (int) $job['id'], ':w' => (string) $job['worker_id'], ':a' => $attempts]
        );
        self::attempt($job, $n === 1 ? ($state === self::RETRY_PENDING ? 'retry' : $state) : 'lost', $code, $msg, $ms);
        if ($n === 1 && ($state === self::DEAD_LETTER || $state === self::FAILED)) {
            AppErrors::event('job', $state === self::DEAD_LETTER ? 'error' : 'warning', 'Job #' . $job['id'] . ' (' . $job['type'] . ') ' . $state . ': ' . $msg,
                ['job' => (int) $job['id'], 'code' => $code, 'attempts' => $attempts]);
        }
        return $n === 1 ? $state : 'lost';
    }

    /** Seconds before retry number $attempts: 60, 120, 240 … capped, with ±20 % jitter so jobs do not retry in lockstep. */
    public static function backoff(int $attempts): int
    {
        $d = min(self::$backoffCap, self::$backoffBase * (2 ** max(0, $attempts - 1)));
        return (int) max(1, round($d * (0.8 + mt_rand(0, 400) / 1000)));
    }

    /** Give a claimed job back untouched (circuit open, no time left): the attempt is not counted. */
    public static function release(array $job, int $delaySeconds, string $why): void
    {
        Database::execute(
            "UPDATE jobs SET status = 'retry_pending', attempts = GREATEST(0, attempts - 1), lease_expires_at = NULL, worker_id = NULL,
                    available_at = DATE_ADD(NOW(), INTERVAL " . max(1, $delaySeconds) . " SECOND), last_error = :m, last_error_code = 'deferred', updated_at = NOW()
              WHERE id = :id AND status = 'processing' AND worker_id = :w AND attempts = :a",
            [':m' => mb_substr($why, 0, 500), ':id' => (int) $job['id'], ':w' => (string) $job['worker_id'], ':a' => (int) $job['attempts']]
        );
    }

    /**
     * Jobs left in "processing" by a worker that died (killed by a time or memory limit, a restart): their lease has
     * expired. They go back to the queue marked "verify first" because nobody knows how far they got; with no attempts
     * left they go to the dead letter state. Returns how many were recovered.
     */
    public static function recoverStale(): int
    {
        $rows = Database::select("SELECT id, type, attempts, max_attempts, worker_id FROM jobs WHERE status = 'processing' AND lease_expires_at < NOW() LIMIT 100");
        $n = 0;
        foreach ($rows as $r) {
            $dead = (int) $r['attempts'] >= (int) $r['max_attempts'];
            $c = Database::execute(
                "UPDATE jobs SET status = :st, verify_first = 1, lease_expires_at = NULL, available_at = NOW(), updated_at = NOW(),
                        last_error = 'The worker stopped before finishing this job (time limit, memory limit or restart); it will check what happened before it runs again.',
                        last_error_code = 'worker_lost', missed_reason = COALESCE(missed_reason, 'worker lost its lease')
                  WHERE id = :id AND status = 'processing' AND lease_expires_at < NOW()",
                [':st' => $dead ? self::DEAD_LETTER : self::RETRY_PENDING, ':id' => (int) $r['id']]
            );
            if ($c === 1) {
                $n++;
                Database::execute("INSERT INTO job_attempts (job_id, attempt, worker_id, started_at, duration_ms, outcome, error_code, message) VALUES (:j, :a, :w, NOW(), 0, 'abandoned', 'worker_lost', 'lease expired')",
                    [':j' => (int) $r['id'], ':a' => (int) $r['attempts'], ':w' => $r['worker_id']]);
                AppErrors::event('job', 'warning', 'Job #' . $r['id'] . ' (' . $r['type'] . ') was left running by a worker that stopped; recovered', ['job' => (int) $r['id']]);
            }
        }
        return $n;
    }

    /**
     * Mark jobs that should have run a while ago (the tick that was due did not happen, or did not reach them) with
     * the reason, once. Their scheduled_at stays as it was. Returns how many are overdue.
     */
    public static function markOverdue(string $reason, int $graceSeconds = 120): int
    {
        return Database::execute(
            "UPDATE jobs SET missed_reason = :r, updated_at = NOW() WHERE status IN " . self::CLAIMABLE . "
                AND available_at < DATE_SUB(NOW(), INTERVAL " . max(1, $graceSeconds) . " SECOND) AND missed_reason IS NULL",
            [':r' => mb_substr($reason, 0, 255)]
        );
    }

    /** Administrator action: run again now. A job whose outcome is unknown keeps "verify first". */
    public static function retry(int $id, int $extraAttempts = 3): bool
    {
        return Database::execute(
            "UPDATE jobs SET status = 'pending', available_at = NOW(), max_attempts = attempts + :x, lease_expires_at = NULL, completed_at = NULL, updated_at = NOW()
              WHERE id = :id AND status IN ('failed','dead_letter','cancelled')",
            [':x' => max(1, $extraAttempts), ':id' => $id]
        ) === 1;
    }

    /** Administrator action: withdraw a job that has not started, or one that needs a person. */
    public static function cancel(int $id): bool
    {
        return Database::execute(
            "UPDATE jobs SET status = 'cancelled', lease_expires_at = NULL, updated_at = NOW() WHERE id = :id AND status IN ('pending','scheduled','retry_pending','failed','dead_letter')",
            [':id' => $id]
        ) === 1;
    }

    /** @return array{counts:array<string,int>,overdue:int,avg_ms:int,oldest_overdue:?string} */
    public static function stats(): array
    {
        $counts = array_fill_keys(self::STATES, 0);
        foreach (Database::select('SELECT status, COUNT(*) c FROM jobs GROUP BY status') as $r) {
            $counts[(string) $r['status']] = (int) $r['c'];
        }
        $o = Database::selectOne("SELECT COUNT(*) c, MIN(available_at) oldest FROM jobs WHERE status IN " . self::CLAIMABLE . " AND available_at < DATE_SUB(NOW(), INTERVAL 120 SECOND)");
        return [
            'counts' => $counts,
            'overdue' => (int) ($o['c'] ?? 0),
            'avg_ms' => (int) Database::scalar("SELECT COALESCE(AVG(duration_ms), 0) FROM jobs WHERE status = 'completed' AND completed_at > DATE_SUB(NOW(), INTERVAL 1 DAY)"),
            'oldest_overdue' => $o['oldest'] ?? null,
        ];
    }

    /**
     * Remove finished history: completed and cancelled jobs after $days, failed and dead-letter jobs after four times
     * as long. Pending, scheduled, retrying and processing jobs are never removed.
     */
    public static function prune(int $days = 30): int
    {
        $days = max(1, $days);
        return Database::execute("DELETE FROM jobs WHERE (status IN ('completed','cancelled') AND updated_at < DATE_SUB(NOW(), INTERVAL $days DAY))
                                     OR (status IN ('failed','dead_letter') AND updated_at < DATE_SUB(NOW(), INTERVAL " . ($days * 4) . " DAY))");
    }

    /** @param array<string,mixed> $job */
    private static function attempt(array $job, string $outcome, ?string $code, string $msg, int $ms): void
    {
        try {
            Database::execute(
                'INSERT INTO job_attempts (job_id, attempt, worker_id, started_at, duration_ms, outcome, error_code, message)
                 VALUES (:j, :a, :w, :s, :ms, :o, :c, :m)',
                [':j' => (int) $job['id'], ':a' => (int) $job['attempts'], ':w' => $job['worker_id'] ?? null, ':s' => (string) ($job['started_at'] ?? date('Y-m-d H:i:s')),
                    ':ms' => $ms, ':o' => $outcome, ':c' => $code, ':m' => mb_substr($msg, 0, 500)]
            );
        } catch (\Throwable) {
            // the attempt log is a diagnostic; losing a line must not undo the job's state change
        }
    }
}
