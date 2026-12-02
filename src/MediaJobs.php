<?php

declare(strict_types=1);

namespace App;

/**
 * Background work for the media library (table media_jobs): optimise, responsive sizes, conversion,
 * usage scans, technical metadata, trash cleanup. Jobs are claimed atomically, so cron, the request
 * scheduler and the library page can all run the queue without doing a job twice. A failed job is
 * retried with a growing delay (1, 2, 4… minutes) up to its attempt limit, then marked failed with the
 * error. Jobs stuck in "processing" for 15 minutes (a crashed worker) go back to the queue.
 */
final class MediaJobs
{
    public const TYPES = ['optimize' => 'Optimise', 'derivatives' => 'Responsive sizes', 'convert' => 'Convert', 'usage' => 'Usage scan',
                          'metadata' => 'Technical details', 'cleanup' => 'Trash cleanup'];

    public static function enqueue(string $type, ?int $mediaId, array $payload = [], string $batch = '', ?int $by = null, int $maxAttempts = 3): int
    {
        if (!isset(self::TYPES[$type])) {
            throw new \InvalidArgumentException('Unknown job type ' . $type);
        }
        // one waiting job per file and type is enough
        if ($mediaId !== null && ($dup = Database::scalar("SELECT id FROM media_jobs WHERE type = :t AND media_id = :m AND status = 'pending' AND COALESCE(payload, '') = :p LIMIT 1",
                [':t' => $type, ':m' => $mediaId, ':p' => $payload !== [] ? json_encode($payload) : ''])) !== null && $dup !== false) {
            if ($batch !== '') {
                Database::execute('UPDATE media_jobs SET batch = :b WHERE id = :id', [':b' => $batch, ':id' => (int) $dup]);
            }
            return (int) $dup;
        }
        if ($type === 'optimize' && $mediaId !== null) {
            Database::execute("UPDATE media SET optimize_status = 'pending' WHERE id = :id AND optimize_status IN ('none','failed')", [':id' => $mediaId]);
        }
        Database::execute('INSERT INTO media_jobs (type, media_id, payload, status, max_attempts, batch, created_by, created_at, available_at) VALUES (:t, :m, :p, \'pending\', :x, :b, :by, NOW(), NOW())', [
            ':t' => $type, ':m' => $mediaId, ':p' => $payload !== [] ? json_encode($payload) : null, ':x' => max(1, min(10, $maxAttempts)),
            ':b' => $batch !== '' ? mb_substr($batch, 0, 40) : null, ':by' => $by,
        ]);
        return Database::lastInsertId();
    }

    /**
     * Work through due jobs until $seconds or $max jobs are used up.
     * @return list<array{id:int,type:string,media_id:?int,status:string,message:string}>
     */
    public static function run(int $max = 10, float $seconds = 20.0, ?string $batch = null): array
    {
        if (Backup\Lock::active()) {
            return [];   // paused while a backup or restore runs (files must not change under it)
        }
        $start = microtime(true);
        $done = [];
        Database::execute("UPDATE media_jobs SET status = IF(attempts >= max_attempts, 'failed', 'pending'), error = COALESCE(error, 'The worker stopped while running this job.'), available_at = NOW()
                            WHERE status = 'processing' AND started_at < DATE_SUB(NOW(), INTERVAL 15 MINUTE)");
        @set_time_limit(max(30, (int) $seconds + 30));
        while (count($done) < $max && microtime(true) - $start < $seconds) {
            $job = Database::selectOne("SELECT * FROM media_jobs WHERE status = 'pending' AND available_at <= NOW()" . ($batch !== null ? ' AND batch = :b' : '') . ' ORDER BY id LIMIT 1',
                $batch !== null ? [':b' => $batch] : []);
            if ($job === null) {
                break;
            }
            $claimed = Database::execute("UPDATE media_jobs SET status = 'processing', attempts = attempts + 1, started_at = NOW() WHERE id = :id AND status = 'pending'", [':id' => (int) $job['id']]);
            if ($claimed !== 1) {
                continue;                                           // another worker took it
            }
            $job['attempts'] = (int) $job['attempts'] + 1;
            try {
                $r = self::execute($job);
            } catch (\Throwable $e) {
                $r = ['ok' => false, 'message' => 'Error: ' . $e->getMessage()];
            }
            if ($r['ok']) {
                Database::execute("UPDATE media_jobs SET status = 'completed', result = :r, error = NULL, finished_at = NOW() WHERE id = :id", [':r' => mb_substr($r['message'], 0, 500), ':id' => (int) $job['id']]);
                $status = 'completed';
            } else {
                $retry = $job['attempts'] < (int) $job['max_attempts'] && empty($r['final']);
                // finished_at decided here: comparing a parameter with a string literal in SQL can fail on servers whose
                // literals and parameters get different collations (error 1267)
                Database::execute('UPDATE media_jobs SET status = :s, error = :e, available_at = DATE_ADD(NOW(), INTERVAL :d SECOND), finished_at = ' . ($retry ? 'NULL' : 'NOW()') . ' WHERE id = :id', [
                    ':s' => $retry ? 'pending' : 'failed', ':e' => mb_substr($r['message'], 0, 500),
                    ':d' => 60 * (2 ** ($job['attempts'] - 1)), ':id' => (int) $job['id'],
                ]);
                $status = $retry ? 'retrying' : 'failed';
                if (!$retry && $job['type'] === 'optimize' && $job['media_id'] !== null) {
                    Database::execute("UPDATE media SET optimize_status = 'failed' WHERE id = :id AND optimize_status IN ('pending','processing')", [':id' => (int) $job['media_id']]);
                }
            }
            $done[] = ['id' => (int) $job['id'], 'type' => (string) $job['type'], 'media_id' => $job['media_id'] !== null ? (int) $job['media_id'] : null, 'status' => $status, 'message' => $r['message']];
        }
        return $done;
    }

    /** @return array{ok:bool,message:string,final?:bool} */
    private static function execute(array $job): array
    {
        $id = $job['media_id'] !== null ? (int) $job['media_id'] : 0;
        $payload = json_decode((string) ($job['payload'] ?? ''), true) ?: [];
        if ($job['type'] !== 'cleanup' && ($id === 0 || Media::find($id) === null)) {
            return ['ok' => false, 'message' => 'The file no longer exists.', 'final' => true];
        }
        // A file moved to the Trash (or deleted) after the job was queued: there is nothing to process, and retrying three
        // times only produced a "failed" job for a file nobody uses any more. The job is done; the original is untouched.
        if (in_array($job['type'], ['optimize', 'derivatives', 'convert', 'formats'], true) && (string) (Media::find($id)['status'] ?? '') !== 'active') {
            return ['ok' => true, 'message' => 'Skipped: the file was moved to the Trash before it was processed.'];
        }
        switch ($job['type']) {
            case 'optimize':
                // optimised after this job was queued (the editor did it directly): nothing left to do
                $cur = Database::selectOne('SELECT optimize_status, optimized_at FROM media WHERE id = :id', [':id' => $id]);
                if ($cur !== null && $cur['optimize_status'] === 'done' && !empty($cur['optimized_at']) && !empty($job['created_at'])
                    && strtotime((string) $cur['optimized_at']) >= strtotime((string) $job['created_at'])) {
                    return ['ok' => true, 'message' => 'Already optimised after this job was queued.'];
                }
                $r = Media::process($id, $payload);
                if ($r['ok']) {
                    MediaUsage::scan((array) Media::find($id));
                }
                // "no encoder" and unreadable files will not get better by retrying
                return $r + ['final' => !$r['ok'] && preg_match('/No image library|could not be read|missing on disk|Animated/', $r['message'])];
            case 'derivatives':
                $r = Media::makeDerivatives($id);
                return $r['failed'] === 0 ? ['ok' => true, 'message' => $r['made'] . ' size(s) written.'] : ['ok' => false, 'message' => implode(' ', $r['errors'])];
            case 'convert':
                $r = Media::convert($id, (string) ($payload['format'] ?? 'webp'));
                return $r + ['final' => true];
            case 'usage':
                $u = MediaUsage::scan((array) Media::find($id));
                return ['ok' => true, 'message' => $u === [] ? 'Not used anywhere.' : 'Used by ' . MediaUsage::summary($u) . '.'];
            case 'metadata':
                return Media::refreshTechnical($id);
            case 'cleanup':
                $c = MediaTrash::cleanup();
                return ['ok' => true, 'message' => $c['purged'] . ' deleted, ' . $c['kept'] . ' kept.'];
        }
        return ['ok' => false, 'message' => 'Unknown job type.', 'final' => true];
    }

    public static function counts(): array
    {
        $out = ['pending' => 0, 'processing' => 0, 'completed' => 0, 'failed' => 0];
        foreach (Database::select('SELECT status, COUNT(*) n FROM media_jobs GROUP BY status') as $r) {
            $out[(string) $r['status']] = (int) $r['n'];
        }
        return $out;
    }

    /** @return list<array> */
    public static function recent(int $limit = 50, string $status = ''): array
    {
        $w = in_array($status, ['pending', 'processing', 'completed', 'failed'], true) ? 'WHERE j.status = :s' : '';
        return Database::select("SELECT j.*, m.filename FROM media_jobs j LEFT JOIN media m ON m.id = j.media_id $w ORDER BY j.id DESC LIMIT " . max(1, min(500, $limit)),
            $w !== '' ? [':s' => $status] : []);
    }

    /** State of the jobs of one batch (the upload queue polls this). */
    public static function batch(string $batch): array
    {
        return Database::select('SELECT j.id, j.type, j.media_id, j.status, j.attempts, j.result, j.error, m.url, m.width, m.height, m.bytes, m.format, m.optimize_status
                                   FROM media_jobs j LEFT JOIN media m ON m.id = j.media_id WHERE j.batch = :b ORDER BY j.id', [':b' => $batch]);
    }

    public static function retry(int $id): bool
    {
        return Database::execute("UPDATE media_jobs SET status = 'pending', attempts = 0, error = NULL, available_at = NOW(), finished_at = NULL WHERE id = :id AND status = 'failed'", [':id' => $id]) === 1;
    }

    /** Remove finished jobs older than $days. */
    public static function prune(int $days = 14): int
    {
        return Database::execute("DELETE FROM media_jobs WHERE status IN ('completed','failed') AND COALESCE(finished_at, created_at) < DATE_SUB(NOW(), INTERVAL :d DAY)", [':d' => $days]);
    }
}
