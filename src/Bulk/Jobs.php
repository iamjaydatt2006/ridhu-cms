<?php

declare(strict_types=1);

namespace App\Bulk;

use App\Auth;
use App\Database;
use App\SeoLog;

/**
 * Server-side batch processing of bulk actions.
 *
 * A job (table bulk_jobs) holds the action, its validated input and one item per selected record (bulk_job_items,
 * primary key job + record: a record is in a job once and is processed once). The browser starts the job and then
 * calls run() until it reports "done"; each call processes a small batch within a time budget, so a selection of
 * thousands of records never needs one long request or one huge query. A selection "all records matching the
 * filters" is resolved on the server with the same filters as the list (keyset pages of ids).
 *
 * Every item ends as ok, failed or skipped, with a message (the record and the reason). Failed items can be retried
 * as a new job. Each record is changed in its own transaction together with its item status, so an interrupted run
 * leaves the item pending (it is processed by the next run) rather than half done. Only one run of a job at a time
 * (MySQL GET_LOCK). Finished jobs are written to the activity log (System → Activity Logs).
 */
final class Jobs
{
    public const MAX_ITEMS = 20000;
    private const INSERT_BATCH = 500;
    private const FETCH_BATCH = 50;

    /**
     * @param array{ids?:list<int>,all?:bool,filters?:array,exclude?:list<int>} $selection
     * @return int job id
     * @throws \InvalidArgumentException with a message for the user
     */
    public static function create(Resource $r, string $action, array $rawParams, array $selection, ?int $retryOf = null): int
    {
        $actions = $r->actions();
        if (!isset($actions[$action]) || $action === 'export') {
            throw new \InvalidArgumentException('This action is not available.');
        }
        $params = $r->params($action, $rawParams);
        $r->prepare($action, $params);
        $ids = self::resolve($r, $selection);
        if ($ids === []) {
            throw new \InvalidArgumentException('Nothing is selected.');
        }
        Database::execute('INSERT INTO bulk_jobs (resource, action, params, status, total, retry_of, created_by, created_at) VALUES (:r, :a, :p, :s, :t, :ro, :u, NOW())', [
            ':r' => $r->key(), ':a' => $action, ':p' => json_encode($params, JSON_UNESCAPED_UNICODE), ':s' => 'pending', ':t' => count($ids), ':ro' => $retryOf, ':u' => Auth::id(),
        ]);
        $job = Database::lastInsertId();
        foreach (array_chunk($ids, self::INSERT_BATCH, false) as $c => $chunk) {
            $rows = [];
            foreach ($chunk as $i => $id) {
                $rows[] = '(' . $job . ',' . $id . ',' . ($c * self::INSERT_BATCH + $i + 1) . ')';
            }
            Database::execute('INSERT IGNORE INTO bulk_job_items (job_id, record_id, seq) VALUES ' . implode(',', $rows));
        }
        return $job;
    }

    /** Selected ids: explicit (validated, de-duplicated, in the given order) or every record matching the filters. */
    public static function resolve(Resource $r, array $selection): array
    {
        if (!empty($selection['all'])) {
            $exclude = array_fill_keys(array_map('intval', (array) ($selection['exclude'] ?? [])), true);
            $out = [];
            $after = 0;
            do {
                $page = $r->matchingIds((array) ($selection['filters'] ?? []), $after, 2000);
                foreach ($page as $id) {
                    if (!isset($exclude[$id])) { $out[] = $id; }
                }
                $after = $page === [] ? $after : (int) end($page);
                if (count($out) > self::MAX_ITEMS) {
                    throw new \InvalidArgumentException('More than ' . number_format(self::MAX_ITEMS) . ' records match. Narrow the filters and run the action in parts.');
                }
            } while (count($page) === 2000);
            return $out;
        }
        $out = [];
        foreach ((array) ($selection['ids'] ?? []) as $v) {
            if (!is_scalar($v) || !preg_match('/^[1-9]\d{0,18}$/', (string) $v)) {
                throw new \InvalidArgumentException('The selection contains an invalid record id.');
            }
            $out[(int) $v] = true;
        }
        if (count($out) > self::MAX_ITEMS) {
            throw new \InvalidArgumentException('At most ' . number_format(self::MAX_ITEMS) . ' records can be changed at once.');
        }
        return array_keys($out);
    }

    public static function find(int $id): ?array
    {
        return Database::selectOne('SELECT * FROM bulk_jobs WHERE id = :id', [':id' => $id]);
    }

    /** The signed-in user may run / read this job: the person who started it, or an administrator. */
    public static function owns(array $job): bool
    {
        return (int) $job['created_by'] === (int) Auth::id() || Auth::isAdmin();
    }

    /**
     * Process the next batch of a job.
     * @return array status (see status())
     */
    public static function run(Resource $r, int $jobId, float $budget = 5.0): array
    {
        $job = self::find($jobId);
        if ($job === null || !in_array($job['status'], ['pending', 'running'], true)) {
            return self::status($jobId);
        }
        $lock = 'ridhu_bulk_' . $jobId;
        if ((int) Database::scalar('SELECT GET_LOCK(:l, 0)', [':l' => $lock]) !== 1) {
            return self::status($jobId) + ['busy' => true];   // another request is processing this job right now
        }
        try {
            if ($job['status'] === 'pending') {
                Database::execute("UPDATE bulk_jobs SET status = 'running' WHERE id = :id", [':id' => $jobId]);
            }
            // a previous run that died while changing a record outside a transaction: never guess, report it
            Database::execute("UPDATE bulk_job_items SET status = 'failed', message = 'The run was interrupted while this record was being changed. Check it, then retry.' WHERE job_id = :j AND status = 'running'", [':j' => $jobId]);
            $action = (string) $job['action'];
            $params = (array) json_decode((string) $job['params'], true);
            $start = microtime(true);
            @set_time_limit(max(30, (int) $budget * 4));
            while (microtime(true) - $start < $budget) {
                $items = Database::select("SELECT record_id, seq FROM bulk_job_items WHERE job_id = :j AND status = 'pending' ORDER BY seq LIMIT " . self::FETCH_BATCH, [':j' => $jobId]);
                if ($items === []) {
                    break;
                }
                $rows = $r->load(array_map(static fn ($i) => (int) $i['record_id'], $items));
                foreach ($items as $it) {
                    self::item($r, $jobId, (int) $it['record_id'], (int) $it['seq'], $rows[(int) $it['record_id']] ?? null, $action, $params);
                    if (microtime(true) - $start >= $budget) {
                        break 2;
                    }
                }
            }
            self::count($jobId);
            if ((int) Database::scalar("SELECT COUNT(*) FROM bulk_job_items WHERE job_id = :j AND status = 'pending'", [':j' => $jobId]) === 0) {
                self::finish($r, $jobId);
            }
        } finally {
            Database::scalar('SELECT RELEASE_LOCK(:l)', [':l' => $lock]);
        }
        return self::status($jobId);
    }

    private static function item(Resource $r, int $jobId, int $recordId, int $seq, ?array $row, string $action, array $params): void
    {
        $set = static function (string $status, string $msg) use ($jobId, $recordId): int {
            return Database::execute("UPDATE bulk_job_items SET status = :s, message = :m WHERE job_id = :j AND record_id = :r AND status IN ('pending','running')",
                [':s' => $status, ':m' => mb_substr($msg, 0, 255), ':j' => $jobId, ':r' => $recordId]);
        };
        [$one] = $r->nouns();
        if ($row === null) {
            $set('failed', ucfirst($one) . ' #' . $recordId . ' no longer exists, or you may not change it.');
            return;
        }
        $label = $r->title($row);
        if (!$r->applies($action, $row)) {
            $set('skipped', $label . ': ' . self::notApplicable($r, $action, $row));
            return;
        }
        $pdo = Database::pdo();
        $tx = $r->transactional($action);
        try {
            if ($tx) {
                $pdo->beginTransaction();
                // claim the item inside the same transaction as the change: either both happen or neither
                if (Database::selectOne("SELECT record_id FROM bulk_job_items WHERE job_id = :j AND record_id = :r AND status = 'pending' FOR UPDATE", [':j' => $jobId, ':r' => $recordId]) === null) {
                    $pdo->rollBack();
                    return;
                }
            } elseif ($set('running', '') === 0) {
                return;                                        // already taken
            }
            $note = $r->apply($row, $action, $params, $seq);
            $set('ok', $label . ($note !== '' ? ': ' . $note : ''));
            if ($tx) { $pdo->commit(); }
        } catch (Skip $e) {
            if ($tx && $pdo->inTransaction()) { $pdo->rollBack(); }
            $set('skipped', $label . ': ' . $e->getMessage());
        } catch (\Throwable $e) {
            if ($tx && $pdo->inTransaction()) { $pdo->rollBack(); }
            $msg = $e instanceof \RuntimeException || $e instanceof \InvalidArgumentException ? $e->getMessage() : 'Unexpected error.';
            if (!($e instanceof \RuntimeException) && !($e instanceof \InvalidArgumentException)) {
                error_log('[bulk] job ' . $jobId . ' record ' . $recordId . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            }
            $set('failed', $label . ': ' . $msg);
        }
    }

    private static function notApplicable(Resource $r, string $action, array $row): string
    {
        $a = $r->actions()[$action] ?? [];
        return 'not changed: “' . strtolower((string) ($a['label'] ?? $action)) . '” does not apply to it (' . implode(', ', array_slice($r->states($row), 0, 2)) . ').';
    }

    private static function count(int $jobId): void
    {
        Database::execute("UPDATE bulk_jobs j SET
              done    = (SELECT COUNT(*) FROM bulk_job_items i WHERE i.job_id = j.id AND i.status NOT IN ('pending','running')),
              ok      = (SELECT COUNT(*) FROM bulk_job_items i WHERE i.job_id = j.id AND i.status = 'ok'),
              failed  = (SELECT COUNT(*) FROM bulk_job_items i WHERE i.job_id = j.id AND i.status = 'failed'),
              skipped = (SELECT COUNT(*) FROM bulk_job_items i WHERE i.job_id = j.id AND i.status IN ('skipped','cancelled'))
            WHERE j.id = :id", [':id' => $jobId]);
    }

    private static function finish(Resource $r, int $jobId, string $status = 'done'): void
    {
        $n = Database::execute("UPDATE bulk_jobs SET status = :s, finished_at = NOW() WHERE id = :id AND status IN ('pending','running')", [':s' => $status, ':id' => $jobId]);
        if ($n === 0) {
            return;                                            // finished by another request
        }
        $j = self::find($jobId);
        try { $r->finish((string) $j['action'], (int) $j['ok'], $jobId); } catch (\Throwable $e) { error_log('[bulk] finish: ' . $e->getMessage()); }
        [$one, $many] = $r->nouns();
        $label = (string) ($r->actions()[$j['action']]['label'] ?? $j['action']);
        $msg = 'Bulk “' . $label . '” on ' . number_format((int) $j['total']) . ' ' . ((int) $j['total'] === 1 ? $one : $many) . ': '
            . number_format((int) $j['ok']) . ' done, ' . number_format((int) $j['failed']) . ' failed, ' . number_format((int) $j['skipped']) . ' skipped'
            . ($status === 'cancelled' ? ' (cancelled)' : '') . ($j['retry_of'] ? ' (retry of job #' . (int) $j['retry_of'] . ')' : '') . '.';
        $failed = array_column(Database::select("SELECT message FROM bulk_job_items WHERE job_id = :j AND status = 'failed' ORDER BY seq LIMIT 5", [':j' => $jobId]), 'message');
        SeoLog::add((int) $j['failed'] > 0 ? 'warning' : 'success', 'bulk', $msg, ['job' => $jobId, 'resource' => $r->key(), 'action' => $j['action'], 'by' => $j['created_by'], 'failed' => $failed]);
    }

    /** @return array{id:int,status:string,total:int,done:int,succeeded:int,failed:int,skipped:int,items:list<array>} */
    public static function status(int $jobId, int $maxItems = 200): array
    {
        $j = self::find($jobId);
        if ($j === null) {
            return ['id' => $jobId, 'status' => 'missing', 'total' => 0, 'done' => 0, 'succeeded' => 0, 'failed' => 0, 'skipped' => 0, 'items' => [], 'done_ids' => []];
        }
        $items = Database::select("SELECT record_id, status, message FROM bulk_job_items WHERE job_id = :j AND status IN ('failed','skipped','cancelled') ORDER BY FIELD(status, 'failed', 'skipped', 'cancelled'), seq LIMIT " . max(1, $maxItems), [':j' => $jobId]);
        return [
            'id' => (int) $j['id'], 'status' => (string) $j['status'], 'resource' => (string) $j['resource'], 'action' => (string) $j['action'],
            'total' => (int) $j['total'], 'done' => (int) $j['done'], 'succeeded' => (int) $j['ok'], 'failed' => (int) $j['failed'], 'skipped' => (int) $j['skipped'],
            'retry_of' => $j['retry_of'] !== null ? (int) $j['retry_of'] : null,
            'items' => array_map(static fn ($i) => ['id' => (int) $i['record_id'], 'status' => (string) $i['status'], 'message' => (string) $i['message']], $items),
        ];
    }

    /** Ids of the records an action changed successfully (the page drops them from its selection when they left the view). */
    public static function okIds(int $jobId, int $limit = 20000): array
    {
        return array_map('intval', array_column(Database::select("SELECT record_id FROM bulk_job_items WHERE job_id = :j AND status = 'ok' ORDER BY seq LIMIT " . max(1, $limit), [':j' => $jobId]), 'record_id'));
    }

    /** New job with the failed records of a finished job (same action and input). */
    public static function retry(Resource $r, int $jobId): int
    {
        $j = self::find($jobId);
        if ($j === null || !in_array($j['status'], ['done', 'cancelled'], true)) {
            throw new \InvalidArgumentException('Only a finished job can be retried.');
        }
        $ids = array_map('intval', array_column(Database::select("SELECT record_id FROM bulk_job_items WHERE job_id = :j AND status = 'failed' ORDER BY seq", [':j' => $jobId]), 'record_id'));
        if ($ids === []) {
            throw new \InvalidArgumentException('This job has no failed records.');
        }
        return self::create($r, (string) $j['action'], (array) json_decode((string) $j['params'], true), ['ids' => $ids], $jobId);
    }

    /** Stop a job: records not processed yet are marked cancelled (nothing already done is undone). */
    public static function cancel(Resource $r, int $jobId): array
    {
        $lock = 'ridhu_bulk_' . $jobId;
        Database::scalar('SELECT GET_LOCK(:l, 10)', [':l' => $lock]);
        try {
            Database::execute("UPDATE bulk_job_items SET status = 'cancelled', message = 'Not processed: the job was cancelled.' WHERE job_id = :j AND status = 'pending'", [':j' => $jobId]);
            self::count($jobId);
            self::finish($r, $jobId, 'cancelled');
        } finally {
            Database::scalar('SELECT RELEASE_LOCK(:l)', [':l' => $lock]);
        }
        return self::status($jobId);
    }

    /** Delete job records older than 30 days (called from cron). */
    public static function prune(int $days = 30): int
    {
        return Database::execute("DELETE FROM bulk_jobs WHERE created_at < NOW() - INTERVAL " . max(1, $days) . " DAY AND status IN ('done','cancelled')");
    }
}
