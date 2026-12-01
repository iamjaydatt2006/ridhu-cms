<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Database;
use App\Settings;

/**
 * One row per cron tick (table cron_ticks). Written by App\Cron after it holds the run lock. A tick that never ends
 * (killed by a time or resource limit) is detected by the next tick, a gap between ticks is recorded as a missed tick
 * with its probable reason, and Admin → System → Reliability reads the history.
 */
final class Ticks
{
    /** Seconds between expected ticks (the cron job runs every minute). */
    public static function interval(): int
    {
        return max(30, (int) (Settings::raw('cron_interval_seconds') ?? 60));
    }

    /**
     * Start a tick.
     * @return array{id:int,missed:bool,gap:int,reason:string}
     */
    public static function begin(string $source): array
    {
        $gap = 0;
        $missed = false;
        $reason = '';
        // We hold the run lock, so any "running" row belongs to a run that died.
        $aborted = Database::execute(
            "UPDATE cron_ticks SET status = 'aborted', note = 'The run did not finish: the process was stopped (time or resource limit, restart) or crashed.' WHERE status = 'running'"
        );
        $prev = Database::selectOne('SELECT status, started_at, TIMESTAMPDIFF(SECOND, started_at, NOW()) gap FROM cron_ticks ORDER BY id DESC LIMIT 1');
        $prevOk = Database::selectOne("SELECT started_at, TIMESTAMPDIFF(SECOND, started_at, NOW()) gap FROM cron_ticks WHERE status IN ('ok','partial') ORDER BY id DESC LIMIT 1");
        if ($prev !== null) {
            $gap = (int) $prev['gap'];
            $sinceOk = (int) ($prevOk['gap'] ?? $gap);
            if ($sinceOk > (int) (self::interval() * 2.5)) {
                $missed = true;
                $min = (int) round($sinceOk / 60);
                if ($aborted > 0 || $prev['status'] === 'aborted') {
                    $reason = 'The previous run (started ' . ($prev['started_at']) . ') did not finish; no completed tick for ' . $min . ' min.';
                } elseif ($prev['status'] === 'locked') {
                    $reason = 'Earlier ticks found the previous run still working (the lock was held); no completed tick for ' . $min . ' min.';
                } else {
                    $reason = 'No tick arrived for ' . $min . ' min: the cron job, the web cron caller or the server was not running.';
                }
            }
        }
        Database::execute(
            "INSERT INTO cron_ticks (source, status, started_at, gap_seconds, missed, note) VALUES (:s, 'running', NOW(), :g, :m, :n)",
            [':s' => substr($source, 0, 8), ':g' => $gap, ':m' => $missed ? 1 : 0, ':n' => $reason !== '' ? mb_substr($reason, 0, 500) : null]
        );
        return ['id' => Database::lastInsertId(), 'missed' => $missed, 'gap' => $gap, 'reason' => $reason];
    }

    /** A tick that found the run lock taken: recorded, nothing else happens. */
    public static function locked(string $source): void
    {
        Database::execute("INSERT INTO cron_ticks (source, status, started_at, finished_at, seconds, note) VALUES (:s, 'locked', NOW(), NOW(), 0, 'The previous run was still working; this tick did nothing.')", [':s' => substr($source, 0, 8)]);
    }

    public static function finish(int $id, string $status, float $seconds, int $run, int $failed, int $overdue, string $note = ''): void
    {
        // The note is added to the statement only when there is one: comparing a bound parameter with '' in SQL fails with
        // "Illegal mix of collations" on servers whose session collation differs from the client character set (error 1267).
        $sql = 'UPDATE cron_ticks SET status = :st, finished_at = NOW(), seconds = :sec, jobs_run = :r, jobs_failed = :f, overdue_at_start = :o'
            . ($note !== '' ? ', note = :n' : '') . ' WHERE id = :id';
        $p = [':st' => $status, ':sec' => round($seconds, 1), ':r' => $run, ':f' => $failed, ':o' => $overdue, ':id' => $id];
        if ($note !== '') {
            $p[':n'] = mb_substr($note, 0, 500);
        }
        Database::execute($sql, $p);
    }

    /** Keep two weeks of history. */
    public static function prune(int $days = 14): int
    {
        return Database::execute('DELETE FROM cron_ticks WHERE started_at < DATE_SUB(NOW(), INTERVAL ' . max(1, $days) . ' DAY)');
    }

    /** @return array<string,mixed> numbers for Admin → System → Reliability */
    public static function summary(): array
    {
        $last = static fn (string $where): ?array => Database::selectOne("SELECT id, source, status, started_at, finished_at, seconds, note FROM cron_ticks WHERE $where ORDER BY id DESC LIMIT 1");
        $ok = $last("status IN ('ok','partial')");
        $bad = $last("status IN ('failed','aborted')");
        $lastAny = $last("status <> 'locked'");
        $age = $ok !== null ? (int) Database::scalar('SELECT TIMESTAMPDIFF(SECOND, :t, NOW())', [':t' => $ok['started_at']]) : null;
        return [
            'last_ok' => $ok, 'last_failed' => $bad, 'last' => $lastAny, 'age_seconds' => $age,
            'next_expected' => $lastAny !== null ? date('Y-m-d H:i:s', strtotime((string) $lastAny['started_at']) + self::interval()) : null,
            'missed_24h' => (int) Database::scalar("SELECT COUNT(*) FROM cron_ticks WHERE missed = 1 AND started_at > DATE_SUB(NOW(), INTERVAL 1 DAY)"),
            'locked_24h' => (int) Database::scalar("SELECT COUNT(*) FROM cron_ticks WHERE status = 'locked' AND started_at > DATE_SUB(NOW(), INTERVAL 1 DAY)"),
            'aborted_24h' => (int) Database::scalar("SELECT COUNT(*) FROM cron_ticks WHERE status = 'aborted' AND started_at > DATE_SUB(NOW(), INTERVAL 1 DAY)"),
            'avg_seconds' => (float) Database::scalar("SELECT COALESCE(AVG(seconds), 0) FROM cron_ticks WHERE status IN ('ok','partial') AND started_at > DATE_SUB(NOW(), INTERVAL 1 DAY)"),
            'recent' => Database::select('SELECT id, source, status, started_at, seconds, jobs_run, jobs_failed, missed, note FROM cron_ticks ORDER BY id DESC LIMIT 15'),
        ];
    }
}
