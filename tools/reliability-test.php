<?php

declare(strict_types=1);

/**
 * Reliability integration tests, run against an INSTALLED disposable copy and its database (MySQL or MariaDB):
 *
 *   php tools/reliability-test.php --yes [--base=http://127.0.0.1:8000 --admin=admin --pass='…'] [--any-db]
 *
 * Without --base: the job queue, claims, missed ticks, retries, dead letters, idempotent publishing, circuit breaker,
 * cache stampede, database reconnection and sign-in outcomes (everything that needs only PHP and the database).
 * With --base (a running copy of this site, e.g. `php -S 127.0.0.1:8000 router.php`) and the admin's credentials:
 * repeated and concurrent public requests, concurrent admin requests and tabs, sessions for robots, sign-in
 * throttling, CSRF and expired-session messages, a media upload during concurrent requests, request ids.
 *
 * The database name must contain "test" (or pass --any-db). Rows it creates are removed. Exit 1 on any failure.
 */
if (PHP_SAPI !== 'cli') { exit(2); }
$o = getopt('', ['yes', 'any-db', 'base::', 'admin::', 'pass::', 'worker::', 'n::', 'loop::', 'restart-cmd::']);
if (!isset($o['yes'])) { fwrite(STDERR, "Run only in a disposable installed copy: php tools/reliability-test.php --yes [--base=URL --admin=USER --pass=PASSWORD]\n"); exit(2); }
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Cache;
use App\Database;
use App\Jobs\AuthException;
use App\Jobs\Circuit;
use App\Jobs\PermanentException;
use App\Jobs\Queue;
use App\Jobs\Registry;
use App\Jobs\Social\Platform;
use App\Jobs\Social\Platforms;
use App\Jobs\Social\Publisher;
use App\Jobs\Ticks;
use App\Jobs\TransientException;
use App\Jobs\UnknownOutcomeException;
use App\Jobs\Worker;

// ---------------------------------------------------------------- child mode: claim jobs in a loop (overlapping workers)
if (isset($o['worker'])) {
    $claimed = [];
    $me = 'child-' . getmypid();
    while (($j = Queue::claim($me, 1, ['test.noop'])) !== []) {
        $claimed[] = (int) $j[0]['id'];
        usleep(random_int(0, 3000));
    }
    echo json_encode($claimed);
    exit;
}

// ---------------------------------------------------------------- child mode: keep working through a database restart
if (isset($o['loop'])) {
    $end = microtime(true) + (float) $o['loop'];
    $r = ['ok' => 0, 'errors' => [], 'upserts_ok' => 0, 'enqueued' => 0, 'unknown' => 0, 'last_ok_at' => 0.0];
    (static function (): void { $p = new ReflectionProperty(App\Database::class, 'cfg'); $p->setValue(null, ['cli_connect_budget' => 100000] + $p->getValue()); })();
    for ($i = 1; microtime(true) < $end; $i++) {
        try {
            App\Settings::set('rt_loop', (string) $i);                  // idempotent upsert
            $r['upserts_ok']++;
            Queue::enqueue('test.noop', ['i' => $i], ['idempotency_key' => 'rt:loop:' . $i]);   // INSERT with a unique key
            $r['enqueued']++;
            Database::scalar('SELECT COUNT(*) FROM jobs');
            $r['ok']++;
            $r['last_ok_at'] = microtime(true);
        } catch (Throwable $e) {
            $r['errors'][get_class($e)] = ($r['errors'][get_class($e)] ?? 0) + 1;
            if ($e instanceof App\DatabaseOutcomeUnknown) { $r['unknown']++; }
        }
        usleep(80000);
    }
    echo json_encode($r);
    exit(0);
}

$dbName = (string) config('db.name', '');
if (!isset($o['any-db']) && stripos($dbName, 'test') === false && !preg_match('#(127\.0\.0\.1|localhost)#', (string) config('db.host', ''))) {
    fwrite(STDERR, "Refusing to run: database \"$dbName\" does not look disposable (name it *test* or pass --any-db).\n"); exit(2);
}
App\Upgrade::run(true);
(static function (): void { $p = new ReflectionProperty(App\Database::class, 'cfg'); $p->setValue(null, ['cli_connect_budget' => 100000] + $p->getValue()); })();   // this test reconnects on purpose, many times a minute

$pass = 0; $fail = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$pass, &$fail): void {
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($detail !== '' && (!$ok || getenv('VERBOSE')) ? "  [$detail]" : '') . "\n";
};
$section = static function (string $t): void { echo "\n== $t\n"; };
$job = static fn (int $id): array => Queue::find($id) ?? [];
$cleanup = static function (): void {
    Database::execute("DELETE FROM jobs WHERE type LIKE 'test.%' OR type = 'social.publish' OR idempotency_key LIKE 'rt:%'");
    Database::execute("DELETE FROM service_circuits WHERE service LIKE 'rt%'");
};
$cleanup();
// the real tick log is not touched: tests that need ticks work on a snapshot
Database::execute('CREATE TABLE IF NOT EXISTS cron_ticks_rt_backup LIKE cron_ticks');
Database::execute('DELETE FROM cron_ticks_rt_backup');
Database::execute('INSERT INTO cron_ticks_rt_backup SELECT * FROM cron_ticks');

// ================================================================= 1. queue basics
$section('Job queue: states, idempotency, scheduling');
Registry::register('test.noop', static fn (array $j): array => ['result' => ['ran' => true]], ['service' => '']);
$a = Queue::enqueue('test.noop', ['n' => 1], ['idempotency_key' => 'rt:one', 'article_id' => 7]);
$b = Queue::enqueue('test.noop', ['n' => 1], ['idempotency_key' => 'rt:one', 'article_id' => 7]);
$check($a['created'] && !$b['created'] && $a['id'] === $b['id'], 'the same idempotency key queues one job');
$f = Queue::enqueue('test.noop', [], ['run_at' => time() + 3600, 'idempotency_key' => 'rt:future']);
$check($f['status'] === 'scheduled' && $job($f['id'])['status'] === 'scheduled', 'a future job is "scheduled"');
$check(Queue::claim('w', 5, ['test.noop'])[0]['id'] === $a['id'] && (int) $job($a['id'])['attempts'] === 1, 'a due job is claimed, a future one is not');
$r = $job($a['id']);
$check($r['status'] === 'processing' && $r['worker_id'] === 'w' && $r['started_at'] !== null && $r['lease_expires_at'] !== null, 'claim records worker, start time and lease');
$check(Queue::complete($r, ['result' => ['ok' => 1]], 12) && $job($a['id'])['status'] === 'completed' && (int) $job($a['id'])['duration_ms'] === 12 && $job($a['id'])['completed_at'] !== null, 'completion records duration and time');
$check(!Queue::complete($r, [], 1), 'a second completion by the same worker is refused');
$check(Queue::cancel($f['id']) && $job($f['id'])['status'] === 'cancelled', 'a scheduled job can be cancelled');
$check(!Queue::cancel($a['id']), 'a completed job cannot be cancelled');

// ================================================================= 2. overlapping workers
$section('Overlapping workers claim every job exactly once');
$N = (int) ($o['n'] ?? 120);
Database::execute("DELETE FROM jobs WHERE type = 'test.noop'");
for ($i = 0; $i < $N; $i++) { Queue::enqueue('test.noop', ['i' => $i], ['idempotency_key' => 'rt:par:' . $i]); }
$procs = [];
for ($w = 0; $w < 6; $w++) {
    $p = proc_open([PHP_BINARY, __FILE__, '--yes', '--any-db', '--worker=1'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, APP_ROOT);
    $procs[] = [$p, $pipes];
}
$all = []; $per = [];
foreach ($procs as [$p, $pipes]) {
    $out = stream_get_contents($pipes[1]); fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    $ids = json_decode($out, true) ?: [];
    $per[] = count($ids);
    $all = array_merge($all, $ids);
}
$check(count($all) === $N && count(array_unique($all)) === $N, "6 concurrent workers claimed $N jobs, none twice", 'claimed ' . count($all) . ', unique ' . count(array_unique($all)) . ', per worker ' . implode('/', $per));
$check(count(array_filter($per)) >= 2, 'the work was actually shared between workers', implode('/', $per));
$check((int) Database::scalar("SELECT COUNT(*) FROM jobs WHERE type = 'test.noop' AND status = 'processing' AND attempts <> 1") === 0, 'every claimed job has exactly one attempt');
Database::execute("DELETE FROM jobs WHERE type = 'test.noop'");

// ================================================================= 3. retries, backoff, dead letter, manual retry
$section('Failure handling: backoff, permanent failures, dead letter, manual retry');
$calls = 0;
Registry::register('test.flaky', static function (array $j) use (&$calls): array {
    $calls++;
    if ($j['data']['mode'] === 'transient') { throw new TransientException('API answered 503', 'http_503'); }
    if ($j['data']['mode'] === 'permanent') { throw new PermanentException('Caption rejected', 'rejected'); }
    if ($j['data']['mode'] === 'auth') { throw new AuthException('Token expired'); }
    if ($j['data']['mode'] === 'bug') { throw new \TypeError('programming error'); }
    return ['result' => ['fine' => true]];
}, ['max_attempts' => 3]);
$t = Queue::enqueue('test.flaky', ['mode' => 'transient'], ['idempotency_key' => 'rt:t', 'max_attempts' => 3]);
$p = Queue::enqueue('test.flaky', ['mode' => 'permanent'], ['idempotency_key' => 'rt:p']);
$au = Queue::enqueue('test.flaky', ['mode' => 'auth'], ['idempotency_key' => 'rt:a']);
$ok = Queue::enqueue('test.flaky', ['mode' => 'fine'], ['idempotency_key' => 'rt:ok']);
$bug = Queue::enqueue('test.flaky', ['mode' => 'bug'], ['idempotency_key' => 'rt:bug']);
$r = Worker::run(['types' => ['test.flaky'], 'max_jobs' => 10, 'seconds' => 20]);
$check($job($ok['id'])['status'] === 'completed', 'one failing job does not stop the next one (isolation)', json_encode($r['results']));
$check($job($t['id'])['status'] === 'retry_pending' && (int) $job($t['id'])['attempts'] === 1 && $job($t['id'])['last_error_code'] === 'http_503', 'a transient failure goes to retry_pending with its error code');
$wait = strtotime((string) $job($t['id'])['available_at']) - time();
$check($wait >= 40 && $wait <= 90, 'first retry is about 60 s away (exponential backoff base)', (string) $wait);
$check($job($p['id'])['status'] === 'failed' && $job($p['id'])['last_error_code'] === 'rejected', 'a permanent failure is "failed", not retried');
$check($job($au['id'])['status'] === 'failed' && $job($au['id'])['last_error_code'] === 'auth', 'an expired token is "failed" with code auth, distinct from network errors');
$check($job($bug['id'])['status'] === 'retry_pending', 'an unexpected exception is retried, not lost');
$check(Queue::backoff(1) < Queue::backoff(4) && Queue::backoff(20) <= (int) (Queue::$backoffCap * 1.2) + 1, 'backoff grows and is capped');
for ($i = 2; $i <= 3; $i++) {
    Database::execute("UPDATE jobs SET available_at = NOW() - INTERVAL 1 SECOND WHERE id = :id", [':id' => $t['id']]);
    Worker::run(['types' => ['test.flaky'], 'max_jobs' => 1, 'seconds' => 20]);
}
$check($job($t['id'])['status'] === 'dead_letter' && (int) $job($t['id'])['attempts'] === 3, 'after the last allowed attempt the job is dead_letter (kept, with its payload)');
$check(count(Database::select('SELECT id FROM job_attempts WHERE job_id = :j', [':j' => $t['id']])) === 3, 'every attempt is logged');
Registry::register('test.flaky', static fn (array $j): array => ['result' => ['recovered' => true]], ['max_attempts' => 3]);
$check(Queue::retry($t['id']) && $job($t['id'])['status'] === 'pending', 'a dead-letter job can be retried by hand');
Worker::run(['types' => ['test.flaky'], 'max_jobs' => 5, 'seconds' => 20]);
$check($job($t['id'])['status'] === 'completed', 'and completes once the cause is gone');
$check(Queue::retry($p['id']) && Queue::retry($au['id']), 'failed (permanent / auth) jobs can be retried by hand');
Database::execute("DELETE FROM jobs WHERE type = 'test.flaky'");

// ================================================================= 4. dead worker, missed tick, overdue jobs
$section('Missed ticks and lost workers');
Registry::register('test.late', static fn (array $j): array => ['result' => []]);
$late = Queue::enqueue('test.late', [], ['run_at' => time() - 1200, 'idempotency_key' => 'rt:late']);
Database::execute("UPDATE jobs SET available_at = scheduled_at WHERE id = :i", [':i' => $late['id']]);
$sched = $job($late['id'])['scheduled_at'];
Database::execute('DELETE FROM cron_ticks');
Database::execute("INSERT INTO cron_ticks (source, status, started_at, finished_at, seconds) VALUES ('cli', 'ok', NOW() - INTERVAL 20 MINUTE, NOW() - INTERVAL 20 MINUTE, 1)");
$tick = Ticks::begin('cli');
$check($tick['missed'] && str_contains($tick['reason'], 'min'), 'a 20-minute gap is recorded as a missed tick with a reason', $tick['reason']);
$r = Worker::run(['types' => ['test.late'], 'reason' => $tick['reason']]);
$j = $job($late['id']);
$check($j['status'] === 'completed' && $r['overdue'] === 1, 'the overdue job runs at the next tick');
$check($j['scheduled_at'] === $sched && $j['first_started_at'] !== null && strtotime((string) $j['first_started_at']) - strtotime((string) $j['scheduled_at']) >= 1100, 'its scheduled time is preserved and the late start is recorded');
$check(str_contains((string) $j['missed_reason'], 'min'), 'the reason it was late is stored on the job', (string) $j['missed_reason']);
Ticks::finish($tick['id'], 'ok', 0.1, 1, 0, 1);
$tick2 = Ticks::begin('cli');
$check(!$tick2['missed'], 'the next tick on time is not a missed tick');
Ticks::finish($tick2['id'], 'ok', 0.1, 0, 0, 0);
$tick3 = Ticks::begin('web');   // tick2 finished; simulate a crash: begin and never finish
$tick4 = Ticks::begin('web');
$check(Database::scalar('SELECT status FROM cron_ticks WHERE id = :i', [':i' => $tick3['id']]) === 'aborted', 'a tick that never finished is marked aborted by the next one');
Ticks::finish($tick4['id'], 'ok', 0.1, 0, 0, 0);

Registry::register('test.lost', static fn (array $j): array => ['result' => []]);
$l = Queue::enqueue('test.lost', [], ['idempotency_key' => 'rt:lost']);
Queue::claim('dead-worker', 1, ['test.lost']);
Database::execute("UPDATE jobs SET lease_expires_at = NOW() - INTERVAL 5 MINUTE WHERE id = :i", [':i' => $l['id']]);
$check(Queue::recoverStale() === 1 && $job($l['id'])['status'] === 'retry_pending' && (int) $job($l['id'])['verify_first'] === 1, 'a job left "processing" by a dead worker is recovered and flagged "verify first"');
$check((int) $job($l['id'])['attempts'] === 1, 'the lost attempt still counts');
Worker::run(['types' => ['test.lost']]);
$check($job($l['id'])['status'] === 'completed', 'the recovered job then completes');
// a worker that finishes after its lease was taken over must not overwrite the new owner's result
$z = Queue::enqueue('test.lost', [], ['idempotency_key' => 'rt:zombie']);
$old = Queue::claim('slow', 1, ['test.lost'])[0];
Database::execute("UPDATE jobs SET lease_expires_at = NOW() - INTERVAL 1 MINUTE WHERE id = :i", [':i' => $z['id']]);
Queue::recoverStale();
$new = Queue::claim('fast', 1, ['test.lost'])[0];
$check(!Queue::complete($old, [], 5), 'a worker whose lease was taken over cannot complete the job');
$check(Queue::complete($new, [], 5) && $job($z['id'])['status'] === 'completed', 'the current owner can');

// ================================================================= 5. publishing: idempotency, verification, tokens, limits, circuit breaker
$section('Social publishing: no duplicates, verified results, token and rate-limit handling, circuit breaker');

/** A fake platform that records the posts it "created". Behaviour is scripted per test. */
final class FakePlatform implements Platform
{
    /** @var array<string,array{id:string,url:string}> posts by idempotency key */
    public array $posts = [];
    public int $publishCalls = 0;
    public int $lookupCalls = 0;
    /** @var list<string> actions for the next publish() calls: ok | timeout_after_create | timeout_before_create | 429 | 401 | 400 | 503 | no_id */
    public array $script = [];
    public bool $lookup = true;
    public bool $idem = false;
    public bool $lookupFails = false;
    public function __construct(private string $n) {}
    public function name(): string { return $this->n; }
    public function supportsIdempotencyKey(): bool { return $this->idem; }
    public function supportsLookup(): bool { return $this->lookup; }
    public function checkAccount(array $payload): void { if (($payload['expired_token'] ?? false) === true) { throw new AuthException('OAuth token expired'); } }
    public function findPost(string $key, array $payload): ?array { $this->lookupCalls++; if ($this->lookupFails) { throw new UnknownOutcomeException('lookup timed out'); } return $this->posts[$key] ?? null; }
    public function publish(string $key, array $payload): array
    {
        $this->publishCalls++;
        $act = array_shift($this->script) ?? 'ok';
        if ($this->idem && isset($this->posts[$key])) { return $this->posts[$key]; }     // the platform deduplicates by key
        switch ($act) {
            case 'timeout_after_create': $this->posts[$key] = ['id' => 'p' . count($this->posts), 'url' => 'https://x.test/p']; throw new UnknownOutcomeException('timed out after the request was sent');
            case 'timeout_before_create': throw new UnknownOutcomeException('timed out');
            case '429': throw new TransientException('rate limited', 'rate_limited', 900);
            case '401': throw new AuthException('invalid access token');
            case '400': throw new PermanentException('content rejected', 'rejected');
            case '503': throw new TransientException('service unavailable', 'http_503');
            case 'no_id': return ['id' => ''];
        }
        $this->posts[$key] = ['id' => 'p' . count($this->posts), 'url' => 'https://x.test/p' . count($this->posts)];
        return $this->posts[$key];
    }
}
$mk = static function (string $name, bool $lookup = true, bool $idem = false): FakePlatform {
    $p = new FakePlatform($name); $p->lookup = $lookup; $p->idem = $idem; Platforms::register($p); return $p;
};
$run = static function () { return Worker::run(['types' => ['social.publish'], 'max_jobs' => 5, 'seconds' => 20]); };
$due = static function (int $id): void { Database::execute("UPDATE jobs SET available_at = NOW() - INTERVAL 1 SECOND WHERE id = :i", [':i' => $id]); };
$img = APP_ROOT . '/storage/cache/rt-hero.jpg'; file_put_contents($img, 'jpegdata');
$payload = ['caption' => 'Platform specific caption #1', 'link' => 'https://example.test/a', 'image' => 'storage/cache/rt-hero.jpg'];

// A. timeout AFTER the platform created the post: the retry must look it up, not post again
$px = $mk('rtx');
$px->script = ['timeout_after_create'];
$e1 = Publisher::enqueue(501, 'rtx', $payload);
$e1b = Publisher::enqueue(501, 'rtx', $payload);
$check($e1['created'] && !$e1b['created'], 'queuing the same article/platform twice creates one job');
$run();
$j = $job($e1['id']);
$check($j['status'] === 'retry_pending' && (int) $j['verify_first'] === 1 && $j['last_error_code'] === 'unknown_outcome', 'a timeout leaves the outcome "unknown": retry pending, verify first');
$check(strtotime((string) $j['available_at']) - time() >= 100, 'the verification waits at least two minutes (eventual consistency)');
$check($j['external_id'] === null && $j['status'] !== 'completed', 'it is not marked published without confirmation');
$due($e1['id']); $run();
$j = $job($e1['id']);
$check($j['status'] === 'completed' && $px->publishCalls === 1 && $px->lookupCalls === 1 && count($px->posts) === 1, 'the retry finds the existing post by lookup: one post, publish() called once', "publish {$px->publishCalls} lookup {$px->lookupCalls} posts " . count($px->posts));
$check($j['external_id'] === 'p0' && $j['external_url'] === 'https://x.test/p' && (int) $j['article_id'] === 501, 'post id, URL and article relation are saved');
$check(json_decode((string) $j['payload'], true)['caption'] === $payload['caption'], 'the platform-specific caption is preserved unchanged');

// B. timeout BEFORE the platform created anything: lookup says "not there", so posting again is safe
$py = $mk('rty');
$py->script = ['timeout_before_create', 'ok'];
$e2 = Publisher::enqueue(502, 'rty', $payload);
$run(); $due($e2['id']); $run();
$check($job($e2['id'])['status'] === 'completed' && $py->publishCalls === 2 && count($py->posts) === 1, 'when the lookup proves the post is absent, one retry posts it once');

// C. platform that can neither be searched nor deduplicates: never guess
$pz = $mk('rtz', false, false);
$pz->script = ['timeout_after_create'];
$e3 = Publisher::enqueue(503, 'rtz', $payload);
$run(); $due($e3['id']); $run();
$j = $job($e3['id']);
$check($j['status'] === 'failed' && $j['last_error_code'] === 'manual_check' && $pz->publishCalls === 1, 'an unverifiable unknown outcome stops for a person instead of posting again', "calls {$pz->publishCalls} status {$j['status']}");

// D. platform with idempotency keys but no lookup: resubmitting the same key is safe
$pw = $mk('rtw', false, true);
$pw->script = ['timeout_after_create'];
$e4 = Publisher::enqueue(504, 'rtw', $payload);
$run(); $due($e4['id']); $run();
$check($job($e4['id'])['status'] === 'completed' && count($pw->posts) === 1, 'with a platform idempotency key the retry cannot duplicate the post');

// E. lookup itself fails: still no resubmission
$pv = $mk('rtv');
$pv->script = ['timeout_after_create']; $pv->lookupFails = true;
$e5 = Publisher::enqueue(505, 'rtv', $payload);
$run(); $due($e5['id']); $run();
$check($job($e5['id'])['status'] === 'retry_pending' && $pv->publishCalls === 1, 'if the lookup also fails the job waits; it does not post blindly');
$pv->lookupFails = false; $due($e5['id']); $run();
$check($job($e5['id'])['status'] === 'completed' && $pv->publishCalls === 1 && count($pv->posts) === 1, 'and completes by lookup once the platform answers');

// F. token expiry, rate limit, rejected content, no id in the answer, missing image
$pa = $mk('rta');
$e6 = Publisher::enqueue(506, 'rta', $payload + ['expired_token' => true]);
$run();
$j = $job($e6['id']);
$check($j['status'] === 'failed' && $j['last_error_code'] === 'auth' && $pa->publishCalls === 0, 'an expired token fails with code auth before anything is sent; assets are kept', $j['last_error_code'] ?? '');
$check(json_decode((string) $j['payload'], true)['image'] === 'storage/cache/rt-hero.jpg', 'the prepared image reference survives the failure');
$check(Database::scalar("SELECT state FROM service_circuits WHERE service = 'rta'") !== 'open', 'a token problem does not open the circuit (the service is fine)');
$pa->script = ['429'];
$e7 = Publisher::enqueue(507, 'rta', $payload);
$run();
$j = $job($e7['id']);
$check($j['status'] === 'retry_pending' && $j['last_error_code'] === 'rate_limited' && strtotime((string) $j['available_at']) - time() >= 800, 'a rate limit waits for the Retry-After the platform sent');
$check((int) $j['verify_first'] === 0, 'a definite refusal (429) does not require a lookup next time');
$pa->script = ['400'];
$e8 = Publisher::enqueue(508, 'rta', $payload);
$run();
$check($job($e8['id'])['status'] === 'failed' && $job($e8['id'])['last_error_code'] === 'rejected', 'rejected content is a permanent failure');
$pa->script = ['no_id'];
$e9 = Publisher::enqueue(509, 'rta', $payload);
$run();
$check($job($e9['id'])['status'] === 'retry_pending' && $job($e9['id'])['external_id'] === null, 'an answer without a post id is not a confirmation');
$e10 = Publisher::enqueue(510, 'rta', ['image' => 'storage/cache/does-not-exist.jpg'] + $payload);
$run();
$check($job($e10['id'])['status'] === 'failed' && $job($e10['id'])['last_error_code'] === 'asset_missing', 'a missing image fails clearly, nothing is regenerated or posted');
$e11 = Publisher::enqueue(511, 'nosuchplatform', $payload);
$run();
$check($job($e11['id'])['status'] === 'failed' && $job($e11['id'])['last_error_code'] === 'no_connector', 'a platform without a connector fails clearly and keeps the job');
$check(Queue::retry($e11['id']) && $job($e11['id'])['status'] === 'pending', 'it can be retried after connecting the account');

// G. circuit breaker: one platform down does not stop the others; no hammering
$pd = $mk('rtd'); $pd->script = array_fill(0, 40, '503');
$ph = $mk('rth');
$ids = [];
for ($i = 0; $i < 7; $i++) { $ids[] = Publisher::enqueue(600 + $i, 'rtd', $payload)['id']; }
$good = Publisher::enqueue(650, 'rth', $payload);
$run(); $run();
$check($job($good['id'])['status'] === 'completed', 'while rtd fails, the other platform still publishes');
$check(Database::scalar("SELECT state FROM service_circuits WHERE service = 'rtd'") === 'open', 'five failures in a row open the circuit of the failing service');
$calls = $pd->publishCalls;
$run();
$check($pd->publishCalls === $calls, 'with the circuit open the service is not called again', "{$pd->publishCalls} vs $calls");
$deferred = (int) Database::scalar("SELECT COUNT(*) FROM jobs WHERE service = 'rtd' AND last_error_code = 'deferred'");
$check($deferred >= 1 && (int) Database::scalar("SELECT COUNT(*) FROM jobs WHERE service = 'rtd' AND attempts > 5") === 0, 'deferred jobs keep their attempt count', "deferred $deferred");
Database::execute("UPDATE service_circuits SET open_until = NOW() - INTERVAL 1 SECOND WHERE service = 'rtd'");
$pd->script = [];
Database::execute("UPDATE jobs SET available_at = NOW() - INTERVAL 1 SECOND WHERE service = 'rtd'");
$run();
$check(Database::scalar("SELECT state FROM service_circuits WHERE service = 'rtd'") === 'closed', 'after the cool-down one probe goes through and a success closes the circuit');
$run();
$check((int) Database::scalar("SELECT COUNT(*) FROM jobs WHERE service = 'rtd' AND status = 'completed'") >= 2, 'the held-back jobs then run');
@unlink($img);

// ================================================================= 6. cron: overlap, steps, ticks
$section('Cron: overlapping runs, tick log, isolation');
Database::execute('DELETE FROM cron_ticks');
$lockFile = APP_ROOT . '/storage/cache/cron.lock';
$h = fopen($lockFile, 'c'); flock($h, LOCK_EX | LOCK_NB);
$r = App\Cron::run([]);
$check($r['locked'] === true && $r['ran'] === false, 'a second cron run while the first holds the lock does nothing');
$check((int) Database::scalar("SELECT COUNT(*) FROM cron_ticks WHERE status = 'locked'") === 1, 'and the skipped tick is recorded');
flock($h, LOCK_UN); fclose($h);
$r = App\Cron::run([]);
$check($r['ran'] === true && (int) Database::scalar("SELECT COUNT(*) FROM cron_ticks WHERE status IN ('ok','partial')") === 1, 'the next run works and is recorded');
// heavy work does not hold up the next tick's fast phase
$hh = fopen(APP_ROOT . '/storage/cache/cron-heavy.lock', 'c'); flock($hh, LOCK_EX | LOCK_NB);
Queue::enqueue('test.noop', [], ['idempotency_key' => 'rt:during-heavy']);
Registry::register('test.noop', static fn (array $j): array => ['result' => []]);
$t0 = microtime(true);
$r = App\Cron::run([]);
$check($r['ran'] === true && Database::scalar("SELECT status FROM jobs WHERE idempotency_key = 'rt:during-heavy'") === 'completed', 'a long heavy run (backups, updates, sitemaps) does not stop the next tick from running jobs');
$check(in_array('heavy work (backups, updates, sitemaps) is still running from an earlier tick; skipped this time', $r['log'], true), 'the heavy phase is skipped, not queued behind it');
flock($hh, LOCK_UN); fclose($hh);
// a step that throws does not stop the others
Registry::register('test.boom', static function (array $j): array { throw new \RuntimeException('boom'); });
Queue::enqueue('test.boom', [], ['idempotency_key' => 'rt:boom']);
$r = App\Cron::run([]);
$check($r['ran'] === true && $job((int) Database::scalar("SELECT id FROM jobs WHERE idempotency_key = 'rt:boom'"))['status'] === 'retry_pending', 'a failing job inside a cron run leaves the run intact');

// a story scheduled for a tick that never happened is published by the next one, and its time is kept
$cat = (int) Database::scalar('SELECT id FROM categories ORDER BY id LIMIT 1');
$usr = (int) Database::scalar("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1");
$slugS = 'rt-scheduled-' . bin2hex(random_bytes(3));
Database::execute("INSERT INTO articles (title, slug, content, category_id, author_id, type, status, published_at, modified_at, created_at)
                   VALUES ('Scheduled story', :s, '<p>x</p>', :c, :u, 'article', 'scheduled', NOW() - INTERVAL 25 MINUTE, NOW() - INTERVAL 1 HOUR, NOW() - INTERVAL 1 HOUR)", [':s' => $slugS, ':c' => $cat, ':u' => $usr]);
$sid = Database::lastInsertId();
$when = Database::scalar('SELECT published_at FROM articles WHERE id = :i', [':i' => $sid]);
$r = App\Cron::run([]);
$check(Database::scalar('SELECT status FROM articles WHERE id = :i', [':i' => $sid]) === 'published' && Database::scalar('SELECT published_at FROM articles WHERE id = :i', [':i' => $sid]) === $when, 'a story scheduled 25 minutes ago is published by the next run, with its scheduled time kept');
Database::execute('DELETE FROM articles WHERE id = :i', [':i' => $sid]);
App\Cache::forgetHome();

// ================================================================= 7. database: transient errors, reconnect, sign-in outcomes
$section('Database failure handling and sign-in outcomes');
$check(Database::isTransient(new PDOException('SQLSTATE[HY000] [2002] Connection refused')) && Database::isTransient(new PDOException('MySQL server has gone away')), 'connection loss is classified as transient');
$check(!Database::isTransient(new PDOException("SQLSTATE[HY000] [1045] Access denied for user 'x'")), 'a wrong password is not retried');
$pdo = Database::pdo();
$id = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
$other = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s', config('db.host'), (int) config('db.port', 3306), config('db.name')), (string) config('db.user'), (string) config('db.pass'));
try { $other->exec('KILL ' . $id); } catch (Throwable) { }
usleep(200000);
$v = null;
try { $v = Database::scalar('SELECT 41 + 1'); } catch (Throwable $e) { $v = get_class($e); }
$check((int) $v === 42, 'a read after the server dropped the connection reconnects and succeeds', (string) $v);

// sign-in with the database failing: UNAVAILABLE, not INVALID, nothing counted
$uid = (int) Database::scalar("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1");
$user = (string) Database::scalar('SELECT username FROM users WHERE id = :i', [':i' => $uid]);
Database::execute("DELETE FROM login_attempts WHERE ip = :ip", [':ip' => client_ip()]);
$_SESSION = [];
$before = (int) Database::scalar('SELECT COUNT(*) FROM login_attempts');
// the database cannot be reached at all: the server is down, so the connection cannot be replaced either
$real = new ReflectionProperty(Database::class, 'pdo');
$cfgP = new ReflectionProperty(Database::class, 'cfg');
$goodCfg = $cfgP->getValue();
$cfgP->setValue(null, ['port' => 1, 'connect_attempts' => 1] + $goodCfg);
$real->setValue(null, null);
$res = App\Auth::login($user, 'any password at all');
$cfgP->setValue(null, $goodCfg);
Database::reconnect();
$check($res === App\Auth::UNAVAILABLE, 'a database error during sign-in is reported as "unavailable", not as a wrong password', $res);
$check((int) Database::scalar('SELECT COUNT(*) FROM login_attempts') === $before, 'and is not counted as a failed attempt');
$check(App\Auth::login($user, 'definitely wrong') === App\Auth::INVALID && (int) Database::scalar('SELECT COUNT(*) FROM login_attempts') === $before + 1, 'a real wrong password is counted');
Database::execute("DELETE FROM login_attempts WHERE ip = :ip", [':ip' => client_ip()]);
for ($i = 0; $i < 12; $i++) { App\Auth::login($user, 'wrong' . $i); }
$check(App\Auth::login($user, 'wrong again') === App\Auth::THROTTLED, 'brute force is throttled after six failures');
Database::execute("DELETE FROM login_attempts WHERE ip = :ip", [':ip' => client_ip()]);

// ================================================================= 8. cache
$section('Cache: stampede protection, stale serving, invalidation');
@unlink(APP_ROOT . '/storage/cache/rt_stampede.cache');
$counter = APP_ROOT . '/storage/cache/rt-counter.txt'; @unlink($counter);
$self = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/reliability-test.php');
$script = APP_ROOT . '/storage/cache/rt-stampede.php';
file_put_contents($script, '<?php require ' . var_export(APP_ROOT . '/includes/bootstrap.php', true) . '; echo json_encode(App\Cache::remember("rt_stampede", 60, function () { file_put_contents(' . var_export($counter, true) . ', "x", FILE_APPEND); usleep(400000); return ["v" => 1]; }));');
$ps = [];
for ($i = 0; $i < 8; $i++) { $ps[] = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, APP_ROOT); $ps[$i] = [$ps[$i], $pp]; }
$outs = [];
foreach ($ps as [$p, $pp]) { $outs[] = stream_get_contents($pp[1]); fclose($pp[1]); fclose($pp[2]); proc_close($p); }
$check(strlen((string) @file_get_contents($counter)) === 1, '8 simultaneous requests for an expired entry rebuild it once', 'rebuilds: ' . strlen((string) @file_get_contents($counter)));
$check(count(array_filter($outs, static fn ($x) => $x === '{"v":1}')) === 8, 'and every request gets the value');
// stale-while-revalidate
Cache::put('rt_stale', ['v' => 'old'], 1, 60);
sleep(2);
$lk = fopen(APP_ROOT . '/storage/cache/rt_stale.cache.lock', 'c'); flock($lk, LOCK_EX | LOCK_NB);
$t0 = microtime(true);
$got = Cache::remember('rt_stale', 1, static function (): array { usleep(500000); return ['v' => 'new']; });
$check($got === ['v' => 'old'] && microtime(true) - $t0 < 0.3, 'while another request rebuilds, an expired entry is served instead of making everyone wait');
flock($lk, LOCK_UN); fclose($lk);
$got = Cache::remember('rt_stale', 5, static fn (): array => ['v' => 'new']);
$check($got === ['v' => 'new'], 'once nobody rebuilds, the next request rebuilds');
Cache::forget('rt_stale'); @unlink(APP_ROOT . '/storage/cache/rt_stale.cache.lock'); @unlink($script); @unlink($counter);
// article change drops the homepage bundles, the category counts and the audit cache, and leaves unrelated entries alone
Cache::put('home_data_rt', ['x' => 1], 300); Cache::put('home_data_catcount_1', 5, 300); Cache::put('rt_unrelated', ['x' => 1], 300);
App\Cache::forgetHome();
$check(Cache::get('home_data_rt') === null && Cache::get('home_data_catcount_1') === null, 'invalidation drops homepage data and category counts');
$check(Cache::get('rt_unrelated') === ['x' => 1], 'and keeps unrelated entries');
Cache::forget('rt_unrelated');
$cid = (int) Database::scalar('SELECT id FROM categories ORDER BY id LIMIT 1');
$c1 = App\Articles::countByCategory($cid);
$direct = (int) Database::scalar("SELECT COUNT(*) FROM articles a WHERE a.status = 'published' AND a.published_at <= NOW() AND (a.category_id IN (SELECT id FROM categories WHERE id = :c OR parent_id = :cp) OR a.id IN (SELECT article_id FROM article_category WHERE category_id IN (SELECT id FROM categories WHERE id = :c2 OR parent_id = :c2p)))", [':c' => $cid, ':cp' => $cid, ':c2' => $cid, ':c2p' => $cid]);
$check($c1 === $direct, 'the rewritten category count equals the original query', "$c1 vs $direct");

// ================================================================= 9. errors
$section('Error records');
$ev = App\AppErrors::event('database', 'critical', 'probe password=hunter2 Authorization: Bearer abcdefghijklmnop', ['access_token' => 'tok_secret_123'], 503);
$lines = file(App\AppErrors::file(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
$raw = (string) end($lines);                      // the record just written
$check($ev['ref'] !== '' && !str_contains($raw, 'hunter2') && !str_contains($raw, 'abcdefghijklmnop') && !str_contains($raw, 'tok_secret_123'), 'event records get a reference and never contain passwords or tokens');
$check(str_contains($raw, (string) App\AppErrors::requestId()), 'every record carries the request id');
$sum = App\AppErrors::summary(time() - 60);
$check(($sum['by_status'][503] ?? 0) >= 1 && ($sum['by_category']['database'] ?? 0) >= 1, 'the health summary counts by status and category');
$h = App\Health::report(true);
$check(isset($h['components']['cron'], $h['components']['jobs'], $h['components']['database'], $h['components']['publishing']) && $h['overall'] !== '', 'the health report covers every component');

// ================================================================= 9b. connection lifecycle (error 2006)
$section('Connection lifecycle: idle timeout, lost connections, ambiguous writes');
$dbcfg = new ReflectionProperty(Database::class, 'cfg');
$dsnOf = static fn () => sprintf('mysql:host=%s;port=%d;dbname=%s', config('db.host'), (int) config('db.port', 3306), config('db.name'));
$killer = static function (int $connId, float $afterSeconds) use ($dsnOf): void {
    // a separate process that kills the given server connection after a delay (a restart, a wait_timeout, a network drop)
    $code = 'usleep(' . (int) ($afterSeconds * 1e6) . '); $p = new PDO(' . var_export($dsnOf(), true) . ', ' . var_export((string) config('db.user'), true) . ', ' . var_export((string) config('db.pass'), true) . '); try { $p->exec("KILL ' . $connId . '"); } catch (Throwable $e) {}';
    proc_open([PHP_BINARY, '-r', $code], [], $pp);
};
$kill = static function () use ($dsnOf): int {
    $id = (int) Database::scalar('SELECT CONNECTION_ID()');
    $p = new PDO($dsnOf(), (string) config('db.user'), (string) config('db.pass'));
    try { $p->exec('KILL ' . $id); } catch (Throwable) { }
    usleep(150000);
    return $id;
};

// 1. the production incident: the connection idles longer than wait_timeout, then a write
Database::pdo()->exec('SET SESSION wait_timeout = 2');
sleep(3);
$before = Database::reconnects();
try { App\Settings::set('rt_idle', 'ok'); $r = 'ok'; } catch (Throwable $e) { $r = get_class($e) . ': ' . $e->getMessage(); }
$check($r === 'ok' && Database::reconnects() === $before + 1, 'a write after the server closed an idle connection (the 2006 incident) succeeds on a fresh connection', $r);
$check(Database::scalar("SELECT setting_value FROM settings WHERE setting_key = 'rt_idle'") === 'ok', 'and it was stored exactly once');
Database::execute("DELETE FROM settings WHERE setting_key = 'rt_idle'");

// 2. without the pre-flight test (pinging switched off): a lost connection found while PREPARING is safe for any statement
$cfg = $dbcfg->getValue(); $dbcfg->setValue(null, $cfg + ['ping_after' => 9999] + [] );
$cfg2 = $dbcfg->getValue(); $cfg2['ping_after'] = 9999; $dbcfg->setValue(null, $cfg2);
Database::execute('CREATE TABLE IF NOT EXISTS rt_amb (id INT AUTO_INCREMENT PRIMARY KEY, k VARCHAR(20) NOT NULL, v INT NOT NULL DEFAULT 0, UNIQUE KEY uq_k (k)) ENGINE=InnoDB');
Database::execute('DELETE FROM rt_amb');
Database::scalar('SELECT 1');
$kill();
try { Database::execute("INSERT INTO rt_amb (k, v) VALUES ('prep', 1)"); $r = 'ok'; } catch (Throwable $e) { $r = get_class($e); }
$check($r === 'ok' && (int) Database::scalar("SELECT COUNT(*) FROM rt_amb WHERE k = 'prep'") === 1, 'a plain INSERT whose connection was already dead when it was prepared is sent once, on a new connection', $r);

// 3. a write that was SENT when the connection died is never repeated blindly
$id = (int) Database::scalar('SELECT CONNECTION_ID()');
$killer($id, 0.7);
try { Database::execute("INSERT INTO rt_amb (k, v) SELECT 'amb', SLEEP(4)"); $r = 'completed'; } catch (Throwable $e) { $r = get_class($e); }
$check($r === 'App\\DatabaseOutcomeUnknown', 'a write cut off while running reports "outcome unknown" instead of repeating', $r);
$n = (int) Database::scalar("SELECT COUNT(*) FROM rt_amb WHERE k = 'amb'");
$check($n <= 1, 'it was applied at most once (never duplicated)', "rows: $n");
$check((int) Database::scalar('SELECT 42') === 42, 'and the next statement works on a replaced connection');
// 4. the same, declared idempotent (an upsert of an absolute value): repeated, stored once
Database::execute('DELETE FROM rt_amb');
$id = (int) Database::scalar('SELECT CONNECTION_ID()');
$killer($id, 0.7);
try { Database::execute("INSERT INTO rt_amb (k, v) SELECT 'idem', SLEEP(3) + 5 ON DUPLICATE KEY UPDATE v = VALUES(v)", [], true); $r = 'ok'; } catch (Throwable $e) { $r = get_class($e); }
$check($r === 'ok' && (int) Database::scalar("SELECT COUNT(*) FROM rt_amb WHERE k = 'idem'") === 1, 'an idempotent upsert cut off while running is repeated safely, one row', $r);
// 5. reads are repeated
$id = (int) Database::scalar('SELECT CONNECTION_ID()');
$killer($id, 0.7);
try { $v = Database::scalar('SELECT SLEEP(3) + 7'); } catch (Throwable $e) { $v = get_class($e); }
$check((int) $v === 7 || (int) $v === 8, 'a read cut off while running is repeated on a new connection', (string) $v);
$cfg2['ping_after'] = 3; $dbcfg->setValue(null, $cfg2);

// 6. transactions
Database::execute('DELETE FROM rt_amb');
$runs = 0;
$res = Database::transaction(static function (PDO $pdo) use (&$runs, $kill): string {
    $runs++;
    $pdo->exec("INSERT INTO rt_amb (k) VALUES ('tx1')");
    if ($runs === 1) { $kill(); }                      // the connection dies inside the transaction: the server rolls it back
    $pdo->exec("INSERT INTO rt_amb (k) VALUES ('tx2')");
    return 'committed';
});
$check($res === 'committed' && $runs === 2 && (int) Database::scalar('SELECT COUNT(*) FROM rt_amb') === 2, 'a transaction that lost its connection before COMMIT is run again once: both rows, no duplicates', "runs $runs");
Database::execute('DELETE FROM rt_amb');
try {
    Database::transaction(static function (PDO $pdo) use ($kill): void { $pdo->exec("INSERT INTO rt_amb (k) VALUES ('late')"); $kill(); });
    $r = 'committed';
} catch (Throwable $e) { $r = get_class($e); }
$check($r === 'App\\DatabaseOutcomeUnknown' && (int) Database::scalar("SELECT COUNT(*) FROM rt_amb WHERE k = 'late'") <= 1, 'a connection lost at COMMIT is reported as unknown, never retried', $r);
Database::execute('DELETE FROM rt_amb');
try { Database::transaction(static function (PDO $pdo): void { $pdo->exec("INSERT INTO rt_amb (k) VALUES ('boom')"); throw new RuntimeException('app error'); }); } catch (RuntimeException) { }
$check((int) Database::scalar("SELECT COUNT(*) FROM rt_amb WHERE k = 'boom'") === 0, 'an exception inside a transaction rolls it back');
Database::execute('DROP TABLE IF EXISTS rt_amb');

// 7. cron survives a lost connection inside a job and a connection that idled out during a long step
Registry::register('test.killer', static function (array $j) use ($kill): array { $kill(); return ['result' => ['after_kill' => true]]; });
Registry::register('test.slow', static function (array $j): array { sleep(3); return ['result' => []]; });
$k1 = Queue::enqueue('test.killer', [], ['idempotency_key' => 'rt:killer']);
$r0 = Database::reconnects();
$r = Worker::run(['types' => ['test.killer'], 'seconds' => 20]);
$check($job($k1['id'])['status'] === 'completed' && Database::reconnects() > $r0, 'a job whose connection died while it worked is still recorded as completed');
$s1 = Queue::enqueue('test.slow', [], ['idempotency_key' => 'rt:slow']);
Database::pdo()->exec('SET SESSION wait_timeout = 2');
$r = Worker::run(['types' => ['test.slow'], 'seconds' => 20]);
$check($job($s1['id'])['status'] === 'completed', 'a job that outlives the idle timeout is recorded as completed (the connection is tested before the result is written)');
Database::pdo()->exec('SET SESSION wait_timeout = 28800');
Database::execute('DELETE FROM cron_ticks');
Queue::enqueue('test.slow', [], ['idempotency_key' => 'rt:slow2']);
Database::pdo()->exec('SET SESSION wait_timeout = 2');
$r = App\Cron::run([]);
$tk = Database::selectOne('SELECT status FROM cron_ticks ORDER BY id DESC LIMIT 1');
$check($r['ran'] === true && in_array($tk['status'] ?? '', ['ok', 'partial'], true) && !preg_grep('/FAILED/', $r['log']), 'a whole cron run with a 2-second idle timeout and a 3-second job finishes cleanly and records its tick', implode(' | ', array_filter($r['log'], static fn ($l) => str_contains($l, 'FAILED'))));
Database::pdo()->exec('SET SESSION wait_timeout = 28800');
// the work is not done twice: a job that was killed after it started is recovered once
$z = Queue::enqueue('test.killer', [], ['idempotency_key' => 'rt:once']);
Worker::run(['types' => ['test.killer'], 'seconds' => 20]); Worker::run(['types' => ['test.killer'], 'seconds' => 20]);
$check((int) $job($z['id'])['attempts'] === 1, 'a completed job is never run a second time');

// ================================================================= 9c. probes, error log
$section('Probes and blocking');
use App\Security\Probes;
$check(Probes::family('/wp-admin/install.php') === 'wordpress' && Probes::family('/xmlrpc.php') === 'wordpress' && Probes::family('/blog/wp-includes/js/x.js') === 'wordpress', 'WordPress paths are recognised');
$check(Probes::family('/.env') === 'dotfiles' && Probes::family('/phpmyadmin/index.php') === 'admin-tools' && Probes::family('/db.sql') === 'dumps-backups', '.env, phpMyAdmin and database dumps are recognised');
$check(Probes::family('/.well-known/security.txt') === null && Probes::family('/.well-known/acme-challenge/abc') === null && Probes::family('/.well-known/traffic-advice') === null, '/.well-known/ resources are never probes');
$check(Probes::family('/article/some-story-1795578028') === null && Probes::family('/category/india') === null && Probes::family('/no-such-page-c4101b') === null && Probes::family('/search') === null, 'real and merely missing pages are not probes');
$_SERVER['REMOTE_ADDR'] = '93.184.216.34'; unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_CF_CONNECTING_IP']);
Probes::clear();
$rec = new ReflectionMethod(Probes::class, 'record');
for ($i = 0; $i < 14; $i++) { $rec->invoke(null, 'wordpress', '/wp-login.php', 404); }
$marker = fn () => glob(APP_ROOT . '/storage/cache/pb_*') ?: [];
$check($marker() === [], '14 probes from one trusted public address: counted, not blocked');
$rec->invoke(null, 'wordpress', '/wp-login.php', 404);
$check(count($marker()) === 1 && (int) file_get_contents($marker()[0]) > time() + 800 && (int) file_get_contents($marker()[0]) <= time() + 900 + 5, 'the 15th starts a temporary block of 15 minutes');
$sum = Probes::summary();
$check($sum['blocked'] === 1 && $sum['families']['wordpress']['count'] === 15, 'the counters and the block are visible to the administrator');
$script = APP_ROOT . '/storage/cache/rt-enforce.php';
file_put_contents($script, '<?php $_SERVER["REMOTE_ADDR"]="93.184.216.34"; $_SERVER["REQUEST_METHOD"]="GET"; require ' . var_export(APP_ROOT . '/src/Security/Probes.php', true) . '; App\\Security\\Probes::enforce(); echo "NOT BLOCKED";');
$out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script));
$check(str_contains($out, 'Too many requests') && !str_contains($out, 'NOT BLOCKED'), 'a blocked address is refused before the application starts');
file_put_contents($script, '<?php $_SERVER["REMOTE_ADDR"]="93.184.216.99"; $_SERVER["REQUEST_METHOD"]="GET"; require ' . var_export(APP_ROOT . '/src/Security/Probes.php', true) . '; App\\Security\\Probes::enforce(); echo "NOT BLOCKED";');
$check(str_contains((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script)), 'NOT BLOCKED'), 'another address is not affected');
Probes::unblock('93.184.216.34');
$check($marker() === [], 'an administrator can lift a block');
Probes::clear();
$_SERVER['HTTP_CF_CONNECTING_IP'] = '93.184.216.34'; $_SERVER['REMOTE_ADDR'] = '172.71.1.1';
$check(Probes::canBlock('93.184.216.34')['trusted'] === false, 'behind a proxy that is not in app.trusted_proxies nobody is blocked (the address would be the proxy\'s)');
unset($_SERVER['HTTP_CF_CONNECTING_IP']); $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$check(Probes::canBlock('127.0.0.1')['trusted'] === false && Probes::canBlock('10.0.0.5')['trusted'] === false, 'private and loopback addresses are never blocked');
@unlink($script); Probes::clear();


// ================================================================= 9c1. production audit (1.9.0)
$section('Trusted proxies, final-status logging, fallback routes, socket fallback, branding');
use App\TrustedProxies;
$tpFile = APP_ROOT . TrustedProxies::FILE;
$tpBackup = is_file($tpFile) ? (string) file_get_contents($tpFile) : null;
$appCfgBackup = $GLOBALS['app_config']['app'] ?? [];
$GLOBALS['app_config']['app']['trusted_proxies'] = [];
unset($GLOBALS['app_config']['app']['trusted_proxy_cloudflare']);
try {
    $check(TrustedProxies::valid('0.0.0.0/0') !== null && TrustedProxies::valid('10.0.0.0/7') !== null && TrustedProxies::valid('::/0') !== null && TrustedProxies::valid('2400::/15') !== null && TrustedProxies::valid('not-an-ip') !== null && TrustedProxies::valid('1.2.3.4/33') !== null,
        'trusted proxy ranges: "everything", ranges wider than /8 (IPv4) or /16 (IPv6), malformed addresses and prefixes are refused');
    $check(TrustedProxies::valid('103.21.244.0/22') === null && TrustedProxies::valid('2400:cb00::/32') === null && TrustedProxies::valid('127.0.0.1') === null && TrustedProxies::valid('::1') === null, 'single addresses and CIDR ranges, IPv4 and IPv6, are accepted');
    $check(TrustedProxies::contains('103.21.245.9', ['103.21.244.0/22']) && !TrustedProxies::contains('103.21.248.1', ['103.21.244.0/22']) && TrustedProxies::contains('2400:cb00:12::1', ['2400:cb00::/32']) && !TrustedProxies::contains('2400:cb01::1', ['2400:cb00::/32']) && !TrustedProxies::contains('103.21.244.1', ['2400:cb00::/32']),
        'range matching is exact for IPv4 and IPv6 (and never mixes the two)');
    @unlink($tpFile); TrustedProxies::reset();
    $_SERVER['REMOTE_ADDR'] = '103.181.101.122'; $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4'; $_SERVER['HTTP_CF_CONNECTING_IP'] = '5.6.7.8';
    $check(client_ip() === '103.181.101.122', 'with no trusted proxy, forwarded headers are ignored: a client cannot choose its address by sending X-Forwarded-For or CF-Connecting-IP', client_ip());
    $bad = TrustedProxies::save(['103.21.244.0/22', '0.0.0.0/0'], 'test');
    $check(!$bad['ok'] && !is_file($tpFile) && count($bad['errors']) === 1, 'a list with one unacceptable range is refused as a whole and nothing is written');
    $ok = TrustedProxies::save(["103.21.244.0/22\n", '# comment', '2400:cb00::/32', ''], 'test');
    $check($ok['ok'] && $ok['saved'] === ['103.21.244.0/22', '2400:cb00::/32'] && is_file($tpFile) && (fileperms($tpFile) & 0777) === 0640, 'the admin list is saved to config/trusted-proxies.php (mode 0640), comments and blank lines dropped', json_encode($ok));
    $_SERVER['REMOTE_ADDR'] = '103.21.244.7'; $_SERVER['HTTP_X_FORWARDED_FOR'] = '6.6.6.6, 198.51.100.7';
    $check(client_ip() === '198.51.100.7', 'through a trusted proxy the client is the right-most forwarded address (what the proxy wrote), not what the client put in front', client_ip());
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7, 103.21.244.9';
    $check(client_ip() === '198.51.100.7', 'trusted proxies in the chain are skipped');
    $_SERVER['HTTP_X_FORWARDED_FOR'] = 'garbage';
    $check(client_ip() === '103.21.244.7', 'a malformed forwarded header falls back to the connecting address');
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '';
    $check(client_ip() === '103.21.244.7', 'CF-Connecting-IP is not believed unless the ranges were loaded as Cloudflare\'s', client_ip());
    $_SERVER['REMOTE_ADDR'] = '93.184.216.34'; $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4';
    $check(client_ip() === '93.184.216.34', 'a connecting address outside the ranges is used as it is, whatever it forwards');
    TrustedProxies::save(['103.21.244.0/22'], 'test', true);
    $_SERVER['REMOTE_ADDR'] = '103.21.244.7'; $_SERVER['HTTP_X_FORWARDED_FOR'] = '9.9.9.9';
    $check(client_ip() === '5.6.7.8' && TrustedProxies::cloudflareHeader(), 'with Cloudflare ranges, CF-Connecting-IP from a Cloudflare address is the client', client_ip());
    $_SERVER['REMOTE_ADDR'] = '103.181.101.122';
    $check(client_ip() === '103.181.101.122', 'and the same header from any other address is still ignored');
    $_SERVER['REMOTE_ADDR'] = '103.21.244.7'; unset($_SERVER['HTTP_CF_CONNECTING_IP']); $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7';
    $check(Probes::clientIp() === '198.51.100.7' && Probes::canBlock('198.51.100.7')['trusted'] === true, 'the probe handler (before the application loads) reads the same trusted list');
} finally {
    $tpBackup === null ? @unlink($tpFile) : file_put_contents($tpFile, $tpBackup);
    TrustedProxies::reset();
    $GLOBALS['app_config']['app'] = $appCfgBackup;
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1'; unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_CF_CONNECTING_IP']);
}

// scanners asking for secrets: a probe (cheap 404, not logged), never a page
$check(Probes::family('/secrets.json') === 'secrets' && Probes::family('/config.js') === 'secrets' && Probes::family('/.aws/credentials.json') !== null && Probes::family('/id_rsa') === 'secrets' && Probes::family('/web.config') === 'secrets',
    'requests for secrets and configuration files (/secrets.json, /config.js, id_rsa, web.config) are recognised as probes');
$check(Probes::family('/tag/zakir-naik') === null && Probes::family('/feed/tag/sakshi-mishra.xml') === null && Probes::family('/sitemap.xml') === null && Probes::family('/category/rate') === null, 'tags, feeds, sitemaps and categories are never probes');

// file-like CMS addresses reaching 404.php as the web server's ErrorDocument
$fr = App\FallbackRoute::match('/sitemap.xml');
$check($fr !== null && $fr[0] === 'sitemap.php' && $fr[1] === ['file' => 'sitemap.xml'] && App\FallbackRoute::match('/news-sitemap.xml')[1] === ['file' => 'news-sitemap.xml']
    && App\FallbackRoute::match('/feed/tag/uttar-pradesh-police.xml')[1] === ['type' => 'tag', 'key' => 'uttar-pradesh-police', 'format' => 'rss'] && App\FallbackRoute::match('/config.js') === null && App\FallbackRoute::match('/secrets.json') === null,
    'the fallback table answers sitemaps and feeds like the .htaccess rules, and nothing else');
$frScript = APP_ROOT . '/storage/cache/rt-fallback.php';
file_put_contents($frScript, '<?php $_SERVER["REDIRECT_STATUS"]="404"; $_SERVER["REQUEST_URI"]=$argv[1]; $_SERVER["REQUEST_METHOD"]="GET"; $_SERVER["HTTP_HOST"]="localhost"; chdir(' . var_export(APP_ROOT, true) . '); require "404.php";');
$fo = static fn (string $u): string => (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($frScript) . ' ' . escapeshellarg($u) . ' 2>&1');
$check(str_starts_with(ltrim($fo('/sitemap.xml')), '<?xml') && str_contains($fo('/feed.xml'), '<rss'), 'through the ErrorDocument, /sitemap.xml and /feed.xml are answered by their scripts (not a 404)');
$check(trim($fo('/secrets.json')) === 'Not found' && !str_contains($fo('/config.js'), '<html'), 'through the ErrorDocument, /secrets.json and /config.js stay a short 404');
@unlink($frScript);

// the command-line PHP looking for the MySQL socket elsewhere (SQLSTATE[HY000] [2002] No such file or directory)
$sockScript = APP_ROOT . '/storage/cache/rt-socket.php';
file_put_contents($sockScript, '<?php require ' . var_export(APP_ROOT . '/includes/bootstrap.php', true) . '; $c = $GLOBALS["app_config"]["db"]; $c["host"] = "localhost"; unset($c["socket"]);'
    . ' App\Database::release(); App\Database::configure($c); App\Database::resetBudget(); echo "RESULT=" . App\Database::scalar("SELECT 1");');
$sockOut = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d pdo_mysql.default_socket=/nonexistent/mysql.sock ' . escapeshellarg($sockScript) . ' 2>&1');
$check(str_contains($sockOut, 'RESULT=1'), 'db.host "localhost" with a socket path the command-line PHP cannot find: the cron connects anyway (the web server\'s socket, else TCP 127.0.0.1)', trim($sockOut));
@unlink($sockScript);

// a media job for a file moved to the Trash before it ran
Database::execute("INSERT INTO media (url, status) VALUES ('/assets/uploads/media/rt-trashed.jpg', 'trashed')");
$tm = Database::lastInsertId();
$jb = 'rt-trash-' . bin2hex(random_bytes(3));
$jid = App\MediaJobs::enqueue('optimize', $tm, [], $jb);
App\MediaJobs::run(5, 10.0, $jb);
$jr = Database::selectOne('SELECT status, result FROM media_jobs WHERE id = :i', [':i' => $jid]);
$check(($jr['status'] ?? '') === 'completed' && str_contains((string) $jr['result'], 'Trash'), 'an optimisation job for a trashed file ends as skipped, not as a failed job retried three times', json_encode($jr));
Database::execute('DELETE FROM media_jobs WHERE batch = :b', [':b' => $jb]); Database::execute('DELETE FROM media WHERE id = :i', [':i' => $tm]);

// Branding & Credits: defaults, saved values, escaping
$brKeys = ['credit_text', 'credit_name', 'credit_cms_name'];
$brOld = [];
foreach ($brKeys as $k) { $brOld[$k] = App\Settings::raw($k); }
foreach ($brKeys as $k) { App\Settings::set($k, ''); }
$cr = credits();
$check($cr === ['text' => 'Developed by', 'name' => 'Jaydatt Khodave', 'cms' => (string) (config('cms.name', '') ?: 'Ridhu CMS')], 'empty Branding & Credits fields use the defaults (Developed by · Jaydatt Khodave · Ridhu CMS)', json_encode($cr));
App\Settings::set('credit_name', 'A & B "Studio"'); App\Settings::set('credit_cms_name', 'NewsDesk');
$check(credits()['name'] === 'A & B "Studio"' && cms_name() === 'NewsDesk', 'saved values are used for the credit and for the CMS name in the admin');
foreach ($brOld as $k => $v) { $v === null ? Database::execute('DELETE FROM settings WHERE setting_key = :k', [':k' => $k]) : App\Settings::set($k, $v); }
App\Settings::flush();

// ================================================================= 9c2. uploads
$section('Uploads: type detection and duplicate file names');
$mkPng = static function (int $w, int $h, int $seed, bool $svgText = false): string {
    $im = imagecreatetruecolor($w, $h); imagefilledrectangle($im, 0, 0, $w, $h, imagecolorallocate($im, $seed % 255, ($seed * 7) % 255, ($seed * 13) % 255));
    ob_start(); imagepng($im); $png = ob_get_clean();
    if (!$svgText) { return $png; }
    $d = "XML:com.adobe.xmp\0\0\0\0\0" . '<x:xmpmeta><dc:source>logo.svg</dc:source><!-- exported from <svg viewBox="0 0 10 10"> --></x:xmpmeta>';
    $chunk = pack('N', strlen($d)) . 'iTXt' . $d . pack('N', crc32('iTXt' . $d));
    return substr($png, 0, 33) . $chunk . substr($png, 33);
};
$tmpDir = APP_ROOT . '/storage/cache';
$put = static function (string $bytes) use ($tmpDir): string { $f = $tmpDir . '/rt-up-' . bin2hex(random_bytes(4)) . '.png'; file_put_contents($f, $bytes); return $f; };
$rmMedia = static function (array $ids): void {
    foreach ($ids as $id) {
        $row = Database::selectOne('SELECT url FROM media WHERE id = :i', [':i' => $id]);
        if ($row !== null) {
            $stem = APP_ROOT . '/' . preg_replace('#\.[a-z0-9]+$#i', '', ltrim((string) $row['url'], '/'));
            foreach (glob($stem . '*') ?: [] as $f) { @unlink($f); }
        }
        Database::execute('DELETE FROM media_metadata WHERE media_id = :i', [':i' => $id]);
        Database::execute('DELETE FROM media WHERE id = :i OR parent_id = :p', [':i' => $id, ':p' => $id]);
    }
};
$f1 = $put($mkPng(40, 30, 11, true));
$check(App\ImageEngine::probe($f1)['format'] === 'png', 'a PNG whose metadata mentions "<svg" is a PNG, not an SVG');
$f2 = $put($mkPng(40, 30, 12));
$check(App\ImageEngine::probe($f2)['format'] === 'png', 'a plain PNG is a PNG');
file_put_contents($f2, '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="5" height="5"/>');
$check(App\ImageEngine::probe($f2)['format'] === 'svg', 'a real SVG is still an SVG');
file_put_contents($f2, "<?php echo 1; ?>\n<svg xmlns='http://www.w3.org/2000/svg'/>");
$check(App\ImageEngine::probe($f2) === null || App\ImageEngine::probe($f2)['format'] !== 'png', 'a PHP file with an <svg> tag after the code is not accepted as an image type it is not');
@unlink($f2);
$ids = [];
try {
    $a = App\Media::storeFile($f1, 'logo.png', ['keep_source' => true, 'sync' => false]);
    $ids[] = $a['id'];
    $check(!str_ends_with((string) $a['url'], '.svg') && $a['duplicate'] === false, 'the PNG with SVG text in its metadata is stored as an image, not as an SVG', (string) $a['url']);
    $b = App\Media::storeFile($put($mkPng(41, 31, 21)), 'logo.png', ['sync' => false]);
    $ids[] = $b['id'];
    $c = App\Media::storeFile($put($mkPng(42, 32, 31)), 'logo.png', ['sync' => false]);
    $ids[] = $c['id'];
    $check($b['url'] !== $a['url'] && $c['url'] !== $b['url'] && $b['duplicate'] === false && $c['duplicate'] === false, 'three different pictures uploaded under the same file name get three different stored files (nothing overwritten)', "{$a['url']} {$b['url']} {$c['url']}");
    $d = App\Media::storeFile($put($mkPng(41, 31, 21)), 'logo.png', ['sync' => false]);
    $check($d['duplicate'] === true && $d['id'] === $b['id'] && str_contains($d['message'], 'already in the library'), 'the same picture uploaded again is recognised and the existing copy is used, with a plain message');
    $e = App\Media::storeFile($put($mkPng(41, 31, 21)), 'logo.png', ['sync' => false, 'allow_duplicate' => true]);
    $ids[] = $e['id'];
    $check($e['duplicate'] === false && $e['id'] !== $b['id'] && $e['url'] !== $b['url'], 'when a second copy is wanted it gets its own file name');
    foreach ([$a, $b, $c, $e] as $m) { $check(is_file(APP_ROOT . '/' . ltrim((string) $m['url'], '/')), 'file exists on disk: ' . basename((string) $m['url'])); }
    // the featured-image flow: upload queues an optimisation job, the editor then optimises directly
    $jpgF = $tmpDir . '/rt-up-' . bin2hex(random_bytes(4)) . '.jpg';
    $im = imagecreatetruecolor(900, 600); imagefilledrectangle($im, 0, 0, 900, 600, imagecolorallocate($im, 30, 120, 200)); imagejpeg($im, $jpgF, 92); imagedestroy($im);
    $fi = App\Media::storeFile($jpgF, 'featured.jpg', ['sync' => false]);
    $ids[] = $fi['id'];
    $st0 = (string) Database::scalar('SELECT optimize_status FROM media WHERE id = :i', [':i' => $fi['id']]);
    if ($st0 === 'pending') {
        Database::execute("UPDATE media SET optimize_status = 'processing', updated_at = NOW() WHERE id = :i", [':i' => $fi['id']]);
        $busy = App\Media::process($fi['id']);
        $check(!empty($busy['skipped']) && Database::scalar('SELECT optimize_status FROM media WHERE id = :i', [':i' => $fi['id']]) === 'processing', 'an image that another process is optimising right now is not optimised a second time', (string) ($busy['message'] ?? ''));
        Database::execute("UPDATE media SET optimize_status = 'pending' WHERE id = :i", [':i' => $fi['id']]);
        $direct = App\Media::process($fi['id']);
        $check($direct['ok'] && Database::scalar('SELECT optimize_status FROM media WHERE id = :i', [':i' => $fi['id']]) === 'done', 'the editor\'s direct optimisation completes', (string) $direct['message']);
        $runJobs = App\MediaJobs::run(5, 20.0);
        $mine = array_values(array_filter($runJobs, static fn ($j) => (int) ($j['media_id'] ?? 0) === (int) $fi['id'] && ($j['type'] ?? '') === 'optimize'));
        $check(Database::scalar('SELECT optimize_status FROM media WHERE id = :i', [':i' => $fi['id']]) === 'done', 'the job queued at upload does not optimise it again afterwards (the status stays "done"; 1.8.0 could leave it "processing")', json_encode($mine));
    } else {
        echo "  skip featured-image race: optimisation is not queued on this server ({$st0})\n";
    }
} catch (Throwable $ex) {
    $check(false, 'upload checks ran without an exception', get_class($ex) . ': ' . $ex->getMessage());
} finally {
    $rmMedia($ids);
    @unlink($f1);
    foreach (glob($tmpDir . '/rt-up-*') ?: [] as $x) { @unlink($x); }
}

// ================================================================= 9c3. connection management, page cache, limits
$section('Connections: one per request, bounded retries, request memory');
$opened0 = Database::opened();
for ($i = 0; $i < 40; $i++) { Database::scalar('SELECT ' . $i); }
Database::selectOne('SELECT COUNT(*) c FROM settings');
$check(Database::opened() === $opened0, '40 statements in one request use the one connection they started with', (string) (Database::opened() - $opened0));
$child = APP_ROOT . '/storage/cache/rt-lazy.php';
file_put_contents($child, '<?php define("APP_ROOT", ' . var_export(APP_ROOT, true) . '); spl_autoload_register(function ($c) { $f = APP_ROOT . "/src/" . str_replace(["App\\\\", "\\\\"], ["", "/"], $c) . ".php"; if (is_file($f)) require $f; });
$c = file_exists(APP_ROOT . "/config/config.local.php") ? require APP_ROOT . "/config/config.local.php" : require APP_ROOT . "/config/config.php";
App\Database::configure($c["db"]); echo App\Database::opened(), ",";
for ($i = 0; $i < 12; $i++) { App\Database::scalar("SELECT 1"); } echo App\Database::opened();');
$check(trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($child))) === '0,1', 'a web request declares the database and opens it on its first statement: 0 connections before, exactly 1 after 12 statements');
@unlink($child);

$cfgP = new ReflectionProperty(Database::class, 'cfg');
$realP = new ReflectionProperty(Database::class, 'pdo');
$good = $cfgP->getValue();
$a0 = App\DbStats::$attempts;
$cfgP->setValue(null, ['port' => 1, 'connect_attempts' => 3, 'connect_retry_ms' => 10] + $good);
$realP->setValue(null, null);
$t0 = microtime(true);
try { Database::reconnect(); $r = 'connected'; } catch (PDOException $e) { $r = 'refused'; }
$ms = (microtime(true) - $t0) * 1000;
$check($r === 'refused' && App\DbStats::$attempts - $a0 === 3 && $ms < 3000, 'a refused connection is tried exactly connect_attempts times (3), with backoff, then gives up', (App\DbStats::$attempts - $a0) . ' attempts, ' . round($ms) . ' ms');
$a1 = App\DbStats::$attempts;
$cfgP->setValue(null, ['pass' => 'definitely-wrong-password', 'connect_attempts' => 3, 'connect_retry_ms' => 10] + $good);
try { Database::reconnect(); $r = 'connected'; } catch (PDOException $e) { $r = 'refused'; }
$check($r === 'refused' && App\DbStats::$attempts - $a1 === 1, 'a wrong password is not retried (one attempt)', (string) (App\DbStats::$attempts - $a1));
$cfgP->setValue(null, $good);
Database::reconnect();
$check((int) Database::scalar('SELECT 5') === 5, 'and the connection is back afterwards');

// ---- retry amplification: a burst of web requests that are all refused
$burst = APP_ROOT . '/storage/cache/rt-burst.php';
file_put_contents($burst, '<?php define("APP_ROOT", ' . var_export(APP_ROOT, true) . '); spl_autoload_register(function ($c) { $f = APP_ROOT . "/src/" . str_replace(["App\\\\", "\\\\"], ["", "/"], $c) . ".php"; if (is_file($f)) require $f; });
$c = file_exists(APP_ROOT . "/config/config.local.php") ? require APP_ROOT . "/config/config.local.php" : require APP_ROOT . "/config/config.php";
$c["db"]["port"] = 1; $c["db"]["connect_retry_ms"] = 200;
App\Database::$web = true; App\Database::configure($c["db"]);
usleep((int) $argv[1]);
try { App\Database::reconnect(); } catch (Throwable $e) { }
echo App\DbStats::$attempts, ",", App\DbStats::$retries;');
@unlink(APP_ROOT . '/storage/cache/db-cooldown.json');
$N = 12;
$ps = [];
for ($i = 0; $i < $N; $i++) { $ps[] = proc_open([PHP_BINARY, $burst, (string) random_int(0, 40000)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp); $pipes[$i] = $pp; }
$att = 0; $ret = 0;
foreach ($ps as $i => $p) { [$a1, $r1] = array_map('intval', explode(',', trim((string) stream_get_contents($pipes[$i][1])) . ',0')); $att += $a1; $ret += $r1; fclose($pipes[$i][1]); fclose($pipes[$i][2]); proc_close($p); }
$check($att <= $N + 1 && $ret <= 1, "$N simultaneous web requests refused by the database made $att connection attempts in total (at most one retry for the whole site; 1.7.0 and 1.8.0 made up to " . ($N * 3) . ')', "attempts $att, retries $ret");
$check(is_file(APP_ROOT . '/storage/cache/db-cooldown.json'), 'and a cooldown is running');
file_put_contents(APP_ROOT . '/storage/cache/db-cooldown.json', json_encode(['until' => time() + 20, 'fails' => 1, 'since' => time()]));   // a cooldown running now
$later = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($burst) . ' 0');
$check(trim($later) === '0,0', 'a request that arrives during the cooldown makes no attempt at all (answered from the cache or with 503)', trim($later));
@unlink(APP_ROOT . '/storage/cache/db-cooldown.json');
$ok = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('define("APP_ROOT", ' . var_export(APP_ROOT, true) . '); spl_autoload_register(function ($c) { $f = APP_ROOT . "/src/" . str_replace(["App\\\\", "\\\\"], ["", "/"], $c) . ".php"; if (is_file($f)) require $f; }); $c = file_exists(APP_ROOT . "/config/config.local.php") ? require APP_ROOT . "/config/config.local.php" : require APP_ROOT . "/config/config.php"; App\Database::$web = true; App\Database::configure($c["db"]); echo App\Database::scalar("SELECT 7"), ",", App\DbStats::$attempts;'));
$check(trim($ok) === '7,1', 'once the cooldown is over a request connects with one attempt', trim($ok));
@unlink($burst);

// ---- the per-process budgets
Database::resetBudget();
$cfgP->setValue(null, ['port' => 1, 'connect_attempts' => 2, 'connect_retry_ms' => 10, 'cli_connect_budget' => 4] + $good);
$realP->setValue(null, null);
$b0 = App\DbStats::$attempts;
for ($i = 0; $i < 5; $i++) { try { Database::reconnect(); } catch (PDOException) { } }
$check(App\DbStats::$attempts - $b0 === 4, 'the command line spends at most its budget (4 here, 6 a minute by default): five reconnects in a row made 4 attempts, not 10', (string) (App\DbStats::$attempts - $b0));
Database::$web = true; Database::resetBudget();
$cfgP->setValue(null, ['port' => 1, 'connect_attempts' => 3, 'connect_retry_ms' => 10] + $good);
@unlink(APP_ROOT . '/storage/cache/db-cooldown.json');
$b1 = App\DbStats::$attempts;
for ($i = 0; $i < 4; $i++) { try { Database::reconnect(); } catch (PDOException) { } @unlink(APP_ROOT . '/storage/cache/db-cooldown.json'); }
$check(App\DbStats::$attempts - $b1 === 2, 'a web request makes at most 2 attempts in total (budget), however many helpers ask to reconnect', (string) (App\DbStats::$attempts - $b1));
Database::$web = null; Database::resetBudget();
@unlink(APP_ROOT . '/storage/cache/db-cooldown.json');
$cfgP->setValue(null, ['cli_connect_budget' => 100000] + $good);
Database::reconnect();
$check((int) Database::scalar('SELECT 6') === 6, 'back to normal afterwards');
// release: the session slot is given back and the next statement reconnects by itself
$o0 = Database::opened();
Database::release();
$check((int) Database::scalar('SELECT 8') === 8 && Database::opened() === $o0 + 1, 'Database::release() closes the connection; the next statement opens a new one');

Database::memo(true);
$q0 = App\DbStats::$queries;
Database::scalar('SELECT COUNT(*) FROM categories'); Database::scalar('SELECT COUNT(*) FROM categories'); Database::scalar('SELECT COUNT(*) FROM categories');
$check(App\DbStats::$queries - $q0 === 1, 'the same SELECT asked three times in a request is sent once', (string) (App\DbStats::$queries - $q0));
Database::select('SELECT id FROM categories ORDER BY id LIMIT 2'); $q1 = App\DbStats::$queries; Database::select('SELECT id FROM categories ORDER BY id LIMIT 2');
$check(App\DbStats::$queries === $q1, 'row lists are remembered too');
Database::select('SELECT id FROM categories WHERE id > :a ORDER BY id LIMIT 2', [':a' => 0]); $q2 = App\DbStats::$queries; Database::select('SELECT id FROM categories WHERE id > :a ORDER BY id LIMIT 2', [':a' => 1]);
$check(App\DbStats::$queries === $q2 + 1, 'a different value is a different question');
Database::execute("INSERT INTO settings (setting_key, setting_value) VALUES ('rt_memo', 'a') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)", [], true);
$a = Database::scalar("SELECT setting_value FROM settings WHERE setting_key = 'rt_memo'");
Database::execute("UPDATE settings SET setting_value = 'b' WHERE setting_key = 'rt_memo'");
$b = Database::scalar("SELECT setting_value FROM settings WHERE setting_key = 'rt_memo'");
$check($a === 'a' && $b === 'b', 'a write forgets the remembered reads: the next read sees the new value', "$a / $b");
Database::scalar('SELECT SLEEP(0)'); $q3 = App\DbStats::$queries; Database::scalar('SELECT SLEEP(0)');
$check(App\DbStats::$queries === $q3 + 1, 'statements that are not pure reads of data (SLEEP, RAND, locks) are never remembered');
Database::pdo()->beginTransaction(); Database::scalar('SELECT COUNT(*) FROM tags'); $q4 = App\DbStats::$queries; Database::scalar('SELECT COUNT(*) FROM tags'); $in = App\DbStats::$queries === $q4 + 1; Database::pdo()->rollBack();
$check($in, 'nothing is remembered inside a transaction');
Database::execute("DELETE FROM settings WHERE setting_key = 'rt_memo'");
Database::memo(false);

$section('Page cache: storage, expiry, invalidation, damage, permissions, concurrency');
use App\PageCache;
function DbStats_classify(string $path): string { return App\DbStats::classify($path); }
PageCache::$cli = true; PageCache::reset();
$_SERVER['REQUEST_METHOD'] = 'GET'; $_SERVER['HTTP_HOST'] = '127.0.0.1';
$m = static function (string $uri) { $_SERVER['REQUEST_URI'] = $uri; PageCache::reset(); PageCache::$cli = true; return PageCache::match(); };
$check($m('/') !== null && $m('/article/some-story-1795578028') !== null && $m('/category/india') !== null && $m('/tag/x') !== null && $m('/web-stories/') !== null && $m('/robots.txt') !== null, 'the public pages (home, story, category, tag, web stories, robots.txt) are cacheable');
$check($m('/search?q=a') === null && $m('/admin/') === null && $m('/api/v1/x') === null && $m('/?sort=x') === null && $m('/article/x?preview=1') === null && $m('/contact-us.php') === null && $m('/newsletter.php') === null, 'search, admin, API, forms, previews and unknown parameters are never cached');
$check($m('/category/india?page=2')['key'] !== $m('/category/india')['key'] && $m('/category/india?page=0') === null && $m('/category/india?page=2&x=1') === null, 'a page number is part of the key; other query strings are not allowed');
$check($m('/category/india?page=2&utm_source=a&fbclid=b')['key'] === $m('/category/india?page=2')['key'] && $m('/?gclid=1')['key'] === $m('/')['key'], 'tracking parameters (utm_*, fbclid, gclid …) do not split the cache: same key as the clean address');
$m('/article/x?fbclid=abc&page=2');
$check(($_GET['fbclid'] ?? null) === null && $_SERVER['REQUEST_URI'] === '/article/x?page=2' && $_SERVER['QUERY_STRING'] === 'page=2', 'and the page is rendered as the clean address (the parameter cannot appear in a cached page)', $_SERVER['REQUEST_URI']);
$check($m('/live-feed.php?id=5&rev=9')['key'] !== $m('/live-feed.php?id=5&rev=10')['key'] && $m('/live-feed.php?id=5&rev=9&x=1') === null && $m('/live-feed.php?id=abc') === null, 'the live refresh is cached per story and revision, nothing else');
$_SERVER['REQUEST_METHOD'] = 'POST';
$check($m('/') === null, 'a POST is never cached');
$_SERVER['REQUEST_METHOD'] = 'GET';
$req = $m('/category/rt-test');
$wr = new ReflectionMethod(PageCache::class, 'write'); $rd = new ReflectionMethod(PageCache::class, 'read');
$body = '<!doctype html><html><body>' . str_repeat('x', 400) . ' ' . PageCache::PLACEHOLDER . '</body></html>';
$wr->invoke(null, $req['key'], $body, ['Content-Type: text/html; charset=utf-8'], 200, 120, 0);
$page = $rd->invoke(null, $req['key']);
$check($page !== null && $page['body'] === $body && $page['status'] === 200 && $page['exp'] > time() + 100, 'a stored page is read back byte for byte with its headers and expiry');
$f = PageCache::dir() . '/' . substr($req['key'], 0, 2) . '/' . $req['key'] . '.page';
$_SERVER['HTTP_HOST'] = '127.0.0.1';
$check(is_file($f) && (fileperms($f) & 0007) === 0 && str_ends_with($f, '.page'), 'the file is not world-readable and is not executable code (.page)');
file_put_contents($f, substr((string) file_get_contents($f), 0, -50));
$check($rd->invoke(null, $req['key']) === null && !is_file($f), 'a damaged (cut off) file is a miss and is removed');
$wr->invoke(null, $req['key'], $body, [], 200, 120, 0);
file_put_contents($f, "not json\nbody");
$check($rd->invoke(null, $req['key']) === null, 'garbage in the file is a miss, not an error');
$wr->invoke(null, $req['key'], $body, [], 200, 120, 0);
$g0 = PageCache::status()['generation']; PageCache::flush(); PageCache::reset(); $g1 = PageCache::status()['generation'];
$check($g1 === $g0 + 1 && $rd->invoke(null, $req['key'])['gen'] === $g0, 'flush() moves the generation (every file becomes stale at once, nothing is deleted)');
App\Settings::set('rt_visible_setting', 'x'); PageCache::reset(); $g2 = PageCache::status()['generation'];
App\Settings::set('cron_last_rt', 'x'); App\Settings::set('seo_cron_last', date('c')); PageCache::reset(); $g3 = PageCache::status()['generation'];
$check($g2 === $g1 + 1 && $g3 === $g2, 'saving a visible setting drops cached pages; the cron\'s own bookkeeping does not');
Database::execute("DELETE FROM settings WHERE setting_key IN ('rt_visible_setting', 'cron_last_rt')");
$aid = (int) Database::scalar("SELECT id FROM articles WHERE status = 'published' ORDER BY id LIMIT 1");
if ($aid > 0) {
    PageCache::reset(); $g4 = PageCache::status()['generation'];
    Database::execute('UPDATE articles SET views = views + 1 WHERE id = :i', [':i' => $aid]);
    PageCache::reset(); $g5 = PageCache::status()['generation'];
    Database::execute('UPDATE articles SET views = views - 1 WHERE id = :i', [':i' => $aid]);
    $title = (string) Database::scalar('SELECT title FROM articles WHERE id = :i', [':i' => $aid]);
    Database::execute('UPDATE articles SET title = :t WHERE id = :i', [':t' => $title, ':i' => $aid]);
    PageCache::reset(); $g6 = PageCache::status()['generation'];
    $check($g5 === $g4 && $g6 === $g4 + 1, 'a reader\'s view count does not drop cached pages; an edit of a story does', "$g4 $g5 $g6");
}
PageCache::forgetPaths(['/category/rt-test']);
$check(!is_file($f), 'one page can be dropped alone (a comment on a story)');
$wr->invoke(null, $req['key'], $body, ['Content-Type: text/html'], 200, 120, 0);
@touch($f . '.rebuild');                         // another request "is rebuilding" it
PageCache::flush();                              // and the content changed (the page was deleted)
$_SERVER['REQUEST_URI'] = '/category/rt-test'; PageCache::reset(); PageCache::$cli = true;
PageCache::serve();
$check(PageCache::$state === 'miss', 'after a content change an old copy is never handed out, even while another request rebuilds it (a deleted page answers 410, not its old text)', PageCache::$state);
while (ob_get_level() > 1) { ob_end_clean(); }
PageCache::reset(); PageCache::$cli = true;
@unlink($f . '.rebuild'); PageCache::forgetPaths(['/category/rt-test']);
// a content change WHILE the page renders: the copy must keep the generation its render started under (stale at once)
$_SERVER['REQUEST_URI'] = '/category/rt-test'; PageCache::reset(); PageCache::$cli = true;
$level = ob_get_level();
PageCache::serve();
$captured = PageCache::$state === 'miss' && ob_get_level() === $level + 1;
http_response_code(200);
echo $body;
ob_end_clean();                                  // cleaning a capture buffer must never store it
$check($captured && !is_file($f), 'a page that is not cached is captured, and a render that is thrown away is not stored', PageCache::$state);
PageCache::reset(); PageCache::$cli = true; PageCache::serve(); $gRender2 = PageCache::currentGeneration();
PageCache::flush('rt-during-render');            // an editor saves while the page is being built from the old content
// the end of the render stores the page (capture() calls write(); called directly here because this command line has already
// printed output, so it cannot set the 200 status capture() requires)
$wr->invoke(null, $req['key'], $body, ['Content-Type: text/html'], 200, 120, 0);
ob_end_clean();
$stored = $rd->invoke(null, $req['key']);
$check($stored !== null && $stored['gen'] === $gRender2 && $stored['gen'] !== PageCache::currentGeneration(),
    'a page whose content changed during its render is stored under the generation it started with, so it is never served as fresh', ($stored['gen'] ?? 'none') . ' vs ' . PageCache::currentGeneration());
PageCache::reset(); PageCache::$cli = true; PageCache::forgetPaths(['/category/rt-test']);
// concurrent flushes: every one moves the generation (read and write under one lock, never a lost step)
$g0c = PageCache::currentGeneration();
$procs = [];
for ($i = 0; $i < 12; $i++) {
    $procs[] = proc_open([PHP_BINARY, '-r', 'require ' . var_export(APP_ROOT . '/src/PageCache.php', true) . '; for ($j = 0; $j < 100; $j++) { App\PageCache::flush("rt-concurrent"); }'], [], $pipes);
}
foreach ($procs as $p) { proc_close($p); }
$check(PageCache::currentGeneration() === $g0c + 1200 && is_numeric(trim((string) file_get_contents(PageCache::dir() . '/generation'))),
    '12 processes flushing 100 times each at once move the generation by exactly 1200 (no lost update, never an empty file)', $g0c . ' → ' . PageCache::currentGeneration());
$gen = static function (): int { PageCache::reset(); return PageCache::status()['generation']; };
$ga = $gen();
$st = Database::pdo()->prepare("UPDATE categories SET name = name WHERE id = :i"); $st->execute([':i' => (int) Database::scalar('SELECT id FROM categories ORDER BY id LIMIT 1')]);
$gb = $gen();
Database::pdo()->exec("UPDATE tags SET name = name WHERE id = 0");
$gc = $gen();
Database::execute("INSERT INTO login_attempts (ip, identifier, created_at) VALUES ('203.0.113.9', 'rt', NOW())");
Database::execute("DELETE FROM login_attempts WHERE identifier = 'rt' AND ip = '203.0.113.9'");
$gd = $gen();
$check($gb === $ga + 1 && $gc === $gb + 1, 'writes through the raw connection (a module\'s own prepared statement or exec) drop cached pages too', "$ga $gb $gc");
$check($gd === $gc, 'writes to tables no reader sees (sign-in attempts, logs, queues) do not');
Database::execute("INSERT INTO settings (setting_key, setting_value) VALUES ('rt_direct', '1') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
$ge = $gen();
App\Settings::set('cron_rt_bookkeeping', 'x');
$gf = $gen();
$check($ge === $gd + 1 && $gf === $ge, 'a setting written directly to the table drops cached pages; the system\'s own bookkeeping through Settings::set does not', "$gd $ge $gf");
Database::execute("DELETE FROM settings WHERE setting_key IN ('rt_direct', 'cron_rt_bookkeeping')");
$gd = $gen();
if (Database::select("SHOW TABLES LIKE 'article_extras'") !== []) {
    Database::execute('UPDATE article_extras SET article_id = article_id WHERE article_id = 0');
    $check($gen() === $gd + 1, 'a table that is not listed anywhere (article_extras: story overrides) drops cached pages by default');
}

// ---- selective invalidation: a story change drops the pages that show the story, not the site ----
$scopedReq = $m('/tag/rt-scope-a'); $otherReq = $m('/tag/rt-scope-b');
$built = (int) round(microtime(true) * 1000000);
$wr->invoke(null, $scopedReq['key'], $body, ['Content-Type: text/html'], 200, 300, 0, ['tag:990001'], $built);
$wr->invoke(null, $otherReq['key'], $body, ['Content-Type: text/html'], 200, 300, 0, ['tag:990002'], $built);
$untouched = new ReflectionMethod(PageCache::class, 'scopesUntouched');
$gs0 = $gen(); usleep(2000);
PageCache::invalidate(['tag:990001'], 'rt-scoped');
$check($gen() === $gs0, 'invalidate() does not move the site-wide generation');
$check($untouched->invoke(null, $rd->invoke(null, $scopedReq['key'])['deps'], $built) === false && $untouched->invoke(null, $rd->invoke(null, $otherReq['key'])['deps'], $built) === true, 'a scoped invalidation drops the page that depends on the scope and keeps the others');
$check($untouched->invoke(null, ['tag:990001'], $built + 5000000) === true, 'a page rendered after the change is fresh again');
$check($untouched->invoke(null, ['tag:no-such-scope'], 0) === true && $untouched->invoke(null, ['../etc/passwd'], 0) === true, 'an unknown scope never makes a page stale and a path in a scope name is ignored');
$flushLog = (string) @file_get_contents(APP_ROOT . '/storage/logs/pagecache-flush.log');
$check(str_contains($flushLog, 'scoped:rt-scoped') && PageCache::flushSummary(1)['scoped'] >= 1, 'scoped invalidations are counted apart from whole-cache ones');
PageCache::forgetPaths(['/tag/rt-scope-a', '/tag/rt-scope-b']);
@unlink(PageCache::dir() . '/inv/tag-990001');

// a story change through StoryInvalidation
$sid = (int) Database::scalar("SELECT id FROM articles WHERE status = 'published' AND is_breaking = 0 ORDER BY id LIMIT 1");
if ($sid > 0) {
    $sg0 = $gen();
    App\StoryInvalidation::around($sid, static function () use ($sid): void {
        Database::execute('UPDATE articles SET title = title WHERE id = :i', [':i' => $sid]);
        Database::execute('UPDATE article_tag SET tag_id = tag_id WHERE article_id = :i', [':i' => $sid]);
    });
    $check($gen() === $sg0 && is_file(PageCache::dir() . '/inv/article-' . $sid) && is_file(PageCache::dir() . '/inv/home'), 'editing a published story drops its own page and the home page, not the whole cache', "$sg0 " . $gen());
    $sg1 = $gen();
    $before = App\StoryInvalidation::begin($sid);
    Database::execute('UPDATE articles SET status = status WHERE id = :i', [':i' => $sid]);
    App\StoryInvalidation::end($before, $sid, false);
    $check($gen() === $sg1 + 1, 'a story change that failed halfway drops everything (what was written is not known)');
    $sg2 = $gen();
    App\StoryInvalidation::around($sid, static function () use ($sid): void {
        Database::execute("UPDATE articles SET status = 'draft' WHERE id = :i", [':i' => $sid]);
    });
    $check($gen() === $sg2 + 1, 'unpublishing a story drops every page (other pages link to it)');
    $sg3 = $gen();
    App\StoryInvalidation::around($sid, static function () use ($sid): void {
        Database::execute("UPDATE articles SET status = 'draft', title = title WHERE id = :i", [':i' => $sid]);
    });
    $check($gen() === $sg3, 'saving a story that is and stays a draft drops nothing');
    App\StoryInvalidation::around($sid, static function () use ($sid): void {
        Database::execute("UPDATE articles SET status = 'published' WHERE id = :i", [':i' => $sid]);
    });
    $check($gen() === $sg3, 'publishing a story drops the pages that list it, not the whole cache');
}
$gc0 = $gen();
Database::execute('UPDATE comments SET body = body WHERE id = 0');
Database::execute("UPDATE media SET optimize_status = optimize_status, updated_at = updated_at WHERE id = 0");
Database::execute('UPDATE media_derivatives SET bytes = bytes WHERE id = 0');
$check($gen() === $gc0, 'a comment and the media queue\'s own progress do not drop cached pages');

// addresses no route serves, and stored 404s
$check($m('/tag/foo.bar') !== null && $m('/tag/%E0%A4%B9%E0%A4%BF') !== null && $m('/category/Foo%20Bar') !== null && $m('/article/old.html') !== null, 'tag, category and story addresses that no route serves are cache candidates (their 404 is stored)');
$check($m('/tag/foo.bar?x=1') === null && $m('/tag/') !== null && $m('/wp-login.php') === null && $m('/admin/x') === null, 'only the page number is allowed in a query, and probes and the admin are never cached');
$gc1 = $gen();
Database::select("WITH RECURSIVE vis(id) AS (SELECT id FROM comments WHERE article_id = 0 AND parent_id IS NULL UNION ALL SELECT c.id FROM comments c JOIN vis ON c.parent_id = vis.id) SELECT id FROM vis");
App\WebStories::publishDue();
Database::execute('UPDATE media_trash SET note = note WHERE id = 0');
$check($gen() === $gc1, 'WITH RECURSIVE comment CTE, idle WebStories::publishDue() and media_trash do not flush the page cache', "$gc1 " . $gen());
$check($m('/feed/tag/india.xml') !== null && $m('/feed/breaking.xml') !== null && $m('/sitemap/') !== null && $m('/manifest.php') !== null, 'section feeds, breaking feed, HTML sitemap and manifest are cacheable');
$check(App\DbStats::classify('/authors.php') === 'author' && App\DbStats::classify('/ads-txt.php') === 'ads' && App\DbStats::classify('/500.php') === 'error', 'DbStats classifies authors.php, ads-txt.php and 500.php without logging them as unknown');
$check(DbStats_classify('/wp-login.php') === 'scanner' && DbStats_classify('/about-us.php') === 'page' && DbStats_classify('/tag/x') === 'tag' && DbStats_classify('/Tag/x') === 'other' && DbStats_classify('/') === 'home' && DbStats_classify('/article-archive.php') === 'archive', 'request addresses are classified (scanner, fixed pages, directories, and "other" for the rest)');

// the size limit removes the oldest pages first
$GLOBALS['app_config']['cache'] = ['page_max_mb' => 1]; PageCache::reset(); PageCache::$cli = true;
$big = '<!doctype html><html><body>' . str_repeat('y', 600000) . '</body></html>';
$keys = [];
foreach (['rt-size-1', 'rt-size-2', 'rt-size-3'] as $i => $slug) {
    $rq = $m('/category/' . $slug); $keys[] = $rq['key'];
    $wr->invoke(null, $rq['key'], $big, ['Content-Type: text/html'], 200, 300, 0);
    @touch(PageCache::dir() . '/' . substr($rq['key'], 0, 2) . '/' . $rq['key'] . '.page', time() - 3600 + $i * 100);   // older than every other page, so they go first
}
$removed = PageCache::prune();
$left = array_filter($keys, static fn (string $k): bool => is_file(PageCache::dir() . '/' . substr($k, 0, 2) . '/' . $k . '.page'));
$check($removed >= 2 && !in_array($keys[0], $left, true) && !in_array($keys[1], $left, true), 'above cache.page_max_mb the oldest pages are removed first', 'removed ' . $removed . ', left ' . count($left));
unset($GLOBALS['app_config']['cache']); PageCache::reset(); PageCache::$cli = true;
PageCache::forgetPaths(['/category/rt-size-1', '/category/rt-size-2', '/category/rt-size-3']);
$lockF = APP_ROOT . '/storage/backups/lock.json';
if (!is_file($lockF)) {
    // storage/backups/ exists only after a backup was made; on a fresh install it must be created first
    if (!is_dir(dirname($lockF))) { mkdir(dirname($lockF), 0775, true); }
    file_put_contents($lockF, '{"kind":"test"}');
    $_SERVER['REQUEST_URI'] = '/category/rt-test';
    PageCache::reset(); PageCache::$cli = true; PageCache::serve();
    $held = PageCache::$state === 'maintenance' && !PageCache::capturing();
    @unlink($lockF);
    while (ob_get_level() > 1) { ob_end_clean(); }   // before $check: serve() may have opened a buffer that would swallow its line
    $check($held, 'while a restore or an update holds the site, the page cache neither answers nor stores', 'state ' . PageCache::$state);
}
// unwritable folder: no exception, nothing stored, the page is simply rendered
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
    $req2 = $m('/category/rt-readonly');
    $d2 = dirname(PageCache::dir() . '/' . substr($req2['key'], 0, 2) . '/x');
    @mkdir($d2, 0750, true); chmod($d2, 0555);
    try { $wr->invoke(null, $req2['key'], $body, [], 200, 60, 0); $ex = false; } catch (Throwable) { $ex = true; }
    chmod($d2, 0750);
    $check(!$ex && !is_file($d2 . '/' . $req2['key'] . '.page'), 'an unwritable cache folder is survived: no exception, nothing stored');
} else {
    echo "  skip an unwritable folder (running as root)\n";
}
// concurrent writers of one key leave one complete file
$cw = APP_ROOT . '/storage/cache/rt-cw.php';
file_put_contents($cw, '<?php define("APP_ROOT", ' . var_export(APP_ROOT, true) . '); spl_autoload_register(function ($c) { $f = APP_ROOT . "/src/" . str_replace(["App\\\\", "\\\\"], ["", "/"], $c) . ".php"; if (is_file($f)) require $f; });
$w = new ReflectionMethod(App\PageCache::class, "write"); $key = $argv[1]; $id = $argv[2];
for ($i = 0; $i < 30; $i++) { $w->invoke(null, $key, "<html>" . str_repeat("writer " . $id . " ", 3000) . "</html>", ["Content-Type: text/html"], 200, 60, 0); }');
$ps = [];
for ($i = 0; $i < 12; $i++) { $ps[] = proc_open([PHP_BINARY, $cw, $req['key'], (string) $i], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp); }
foreach ($ps as $p) { proc_close($p); }
$pg = $rd->invoke(null, $req['key']);
preg_match_all('/writer (\d+) /', (string) ($pg['body'] ?? ''), $wm);   // writer ids go up to 11: \d alone missed writers 10 and 11
$check($pg !== null && preg_match('/^<html>(writer \d+ )+<\/html>$/', $pg['body']) === 1 && count($wm[1]) === 3000 && count(array_unique($wm[1])) === 1, '12 processes writing one page 360 times leave one complete, undamaged page (never a mixture)', $pg === null ? 'no page' : count($wm[1]) . ' parts from writer(s) ' . implode(',', array_unique($wm[1])));
@unlink($cw);
PageCache::forgetPaths(['/category/rt-test']);
PageCache::$cli = false; PageCache::reset();

$section('Views buffer, rate limits, crawler verification');
if ($aid > 0) {
    $v0 = (int) Database::scalar('SELECT views FROM articles WHERE id = :i', [':i' => $aid]);
    App\ViewBuffer::flush();
    $v0 = (int) Database::scalar('SELECT views FROM articles WHERE id = :i', [':i' => $aid]);
    for ($i = 0; $i < 5; $i++) { App\ViewBuffer::add($aid); }
    $added = App\ViewBuffer::flush();
    $v1 = (int) Database::scalar('SELECT views FROM articles WHERE id = :i', [':i' => $aid]);
    $check($added === 5 && $v1 === $v0 + 5 && App\ViewBuffer::flush() === 0, 'readings counted from the page cache are added to the story exactly once', "$v0 → $v1");
    Database::execute('UPDATE articles SET views = :v WHERE id = :i', [':v' => $v0, ':i' => $aid]);
}
use App\Security\RateLimit; use App\Security\Crawlers;
$ipx = '93.184.216.' . random_int(1, 250);
$r = []; for ($i = 0; $i < 5; $i++) { $r[] = RateLimit::hit('rt', $ipx, 3, 60)['allowed']; }
$check($r === [true, true, true, false, false], 'the 4th request in a window is over a limit of 3');
$check(RateLimit::hit('rt', '93.184.217.' . random_int(1, 250), 3, 60)['allowed'] === true, 'another address has its own counter');
$ipw = '93.184.218.' . random_int(1, 250); RateLimit::hit('rtw', $ipw, 1, 1); RateLimit::hit('rtw', $ipw, 1, 1); sleep(2);
$check(RateLimit::hit('rtw', $ipw, 1, 1)['allowed'] === true, 'the counter starts again when the window is over');
Crawlers::$reverse = static fn (string $ip): ?string => ['66.249.66.1' => 'crawl-66-249-66-1.googlebot.com', '1.2.3.4' => 'googlebot.com.evil.example', '5.6.7.8' => 'crawl.googlebot.com', '9.9.9.9' => null][$ip] ?? null;
Crawlers::$forward = static fn (string $h): array => ['crawl-66-249-66-1.googlebot.com' => ['66.249.66.1'], 'crawl.googlebot.com' => ['10.0.0.1']][$h] ?? [];
Database::scalar('SELECT 1'); App\Security\RateLimit::prune();
foreach (glob(APP_ROOT . '/storage/cache/rl/crawler-*') ?: [] as $x) { @unlink($x); }
$check(Crawlers::verified('66.249.66.1') === true, 'a real Googlebot address (reverse name in googlebot.com, forward lookup returns the same address) is verified');
$check(Crawlers::verified('1.2.3.4') === false, 'a name that merely contains "googlebot.com" is not');
$check(Crawlers::verified('5.6.7.8') === false, 'a name whose forward lookup returns another address is not (spoofed reverse record)');
$check(Crawlers::verified('9.9.9.9') === false && Crawlers::verified('not an ip') === false, 'no reverse name, or no address at all: not verified');
Crawlers::$reverse = static fn (string $ip): ?string => throw new RuntimeException('cached: no second lookup');
$check(Crawlers::verified('66.249.66.1') === true, 'a verified address is remembered (no second DNS lookup)');
Crawlers::$reverse = null; Crawlers::$forward = null;
foreach (glob(APP_ROOT . '/storage/cache/rl/crawler-*') ?: [] as $x) { @unlink($x); }
$gs = APP_ROOT . '/storage/cache/rt-guard.php';
file_put_contents($gs, '<?php define("APP_ROOT", ' . var_export(APP_ROOT, true) . '); spl_autoload_register(function ($c) { $f = APP_ROOT . "/src/" . str_replace(["App\\\\", "\\\\"], ["", "/"], $c) . ".php"; if (is_file($f)) require $f; });
$_SERVER["REMOTE_ADDR"] = $argv[1]; $_SERVER["REQUEST_METHOD"] = "GET"; App\Security\Crawlers::$reverse = fn ($ip) => null;
for ($i = 1; $i <= 6; $i++) { App\Security\RateLimit::guard("rtguard", 4, 60); fwrite(STDERR, "ok$i "); }');
$ipg = '93.184.219.' . random_int(1, 250);
$out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($gs) . ' ' . $ipg . ' 2>&1');
$check(str_contains($out, 'ok4') && !str_contains($out, 'ok5') && str_contains($out, 'Too many requests'), 'a request over the limit is answered 429 before the application starts; the four before it were served', trim($out));
@unlink($gs);
foreach (glob(APP_ROOT . '/storage/cache/rl/rtguard-*') ?: [] as $x) { @unlink($x); }

// ================================================================= 9d. server restart (optional)
if (isset($o['restart-cmd'])) {
    $section('Database server restart while the site and a worker are running');
    Database::execute("DELETE FROM jobs WHERE idempotency_key LIKE 'rt:loop:%'");
    $child = proc_open([PHP_BINARY, __FILE__, '--yes', '--any-db', '--loop=26'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $cp, APP_ROOT);
    $codes = [];
    $tStart = microtime(true);
    sleep(4);
    $rp = proc_open((string) $o['restart-cmd'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rpp);
    $restartDone = false; $up = 0.0;
    while (microtime(true) - $tStart < 20) {
        if (isset($o['base'])) {
            $ch = curl_init(rtrim((string) $o['base'], '/') . '/'); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_USERAGENT => 'Mozilla/5.0 RestartTest']);
            curl_exec($ch); $codes[] = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        }
        if (!$restartDone && !proc_get_status($rp)['running']) { $restartDone = true; $up = microtime(true); }
        usleep(250000);
    }
    $out = stream_get_contents($cp[1]); fclose($cp[1]); fclose($cp[2]); $exit = proc_close($child);
    foreach ($rpp as $x) { is_resource($x) && fclose($x); } proc_close($rp);
    $res = json_decode($out, true) ?: [];
    $check($exit === 0 && isset($res['ok']), 'the worker process survived a database restart (exit 0)', $out);
    $check(($res['ok'] ?? 0) > 20 && ($res['last_ok_at'] ?? 0) > $up, 'and was working again after the server was back', json_encode($res));
    $bad = array_diff(array_keys($res['errors'] ?? []), ['PDOException', 'App\\DatabaseOutcomeUnknown']);
    $check($bad === [], 'every failure during the outage was a database exception, nothing else broke', implode(',', $bad));
    $dupes = (int) Database::scalar("SELECT COUNT(*) FROM (SELECT idempotency_key FROM jobs WHERE idempotency_key LIKE 'rt:loop:%' GROUP BY idempotency_key HAVING COUNT(*) > 1) d");
    $rows = (int) Database::scalar("SELECT COUNT(*) FROM jobs WHERE idempotency_key LIKE 'rt:loop:%'");
    $check($dupes === 0 && $rows >= (int) ($res['enqueued'] ?? 0), 'no change was applied twice and none that was reported done is missing', "rows $rows, reported " . ($res['enqueued'] ?? 0) . ', unknown ' . ($res['unknown'] ?? 0));
    if ($codes !== []) {
        $odd = array_values(array_unique(array_diff($codes, [200, 503])));
        $check($odd === [] && in_array(503, $codes, true) && end($codes) === 200, 'over HTTP the outage is a controlled 503 (never a 500 or a broken page) and the site is 200 again afterwards', implode(',', array_unique($codes)));
    }
    Database::execute("DELETE FROM jobs WHERE idempotency_key LIKE 'rt:loop:%'");
    Database::execute("DELETE FROM settings WHERE setting_key = 'rt_loop'");
}

// ================================================================= 10. HTTP (optional)
if (isset($o['base'])) {
    $base = rtrim((string) $o['base'], '/');
    require __DIR__ . '/reliability-http.php';
}

// ---------------------------------------------------------------- cleanup
$cleanup();
Database::execute("DELETE FROM jobs WHERE type LIKE 'test.%'");
Database::execute('DELETE FROM cron_ticks');
Database::execute('INSERT INTO cron_ticks SELECT * FROM cron_ticks_rt_backup');
Database::execute('DROP TABLE IF EXISTS cron_ticks_rt_backup');
// ================================================================= upgrade runs: bounded retry, one page-cache flush per code version
$section('Upgrade: a failed run is retried after a pause, the page cache is emptied once per code version');
App\Upgrade::run(true);                                     // a settled state: the current code's signature is recorded
$sig = (string) App\Settings::raw('upgrade_signature');
$check($sig !== '' && App\Settings::raw('upgrade_flushed_signature') === $sig, 'a completed run records its signature and that it emptied the page cache for this code');
$flushLog = APP_ROOT . '/storage/logs/pagecache-flush.log';
$upgradeFlushes = static fn (): int => is_file($flushLog) ? count(preg_grep('/\|upgrade\|/', (array) file($flushLog))) : 0;
// the same code needs another run (as after a failed step): it must not empty the page cache again
Database::execute("DELETE FROM settings WHERE setting_key = 'upgrade_signature'"); App\Settings::flush();
$before = $upgradeFlushes();
App\Upgrade::run();
$check(App\Settings::raw('upgrade_signature') === $sig && $upgradeFlushes() === $before, 'running again for the same code completes without emptying the page cache a second time', ($upgradeFlushes() - $before) . ' upgrade flush(es)');
// a run that failed moments ago for this code: requests do not run it again (no steps, no lock wait)
Database::execute("DELETE FROM settings WHERE setting_key = 'upgrade_signature'");
App\Settings::set('upgrade_failed_signature', $sig);
App\Settings::set('upgrade_failed_at', (string) time());
App\Settings::flush();
$t0 = microtime(true);
App\Upgrade::run();
$check(App\Settings::raw('upgrade_signature') === null && microtime(true) - $t0 < 0.05, 'right after a failed run, a request does not run the upgrade again', round((microtime(true) - $t0) * 1000) . ' ms');
App\Settings::set('upgrade_failed_at', (string) (time() - 200));
App\Settings::flush();
App\Upgrade::run();
$check(App\Settings::raw('upgrade_signature') === $sig, 'after the pause it runs again and completes');

echo "\n" . ($fail === 0 ? "ALL $pass CHECKS PASSED\n" : "$fail FAILED, $pass passed\n");
exit($fail === 0 ? 0 : 1);
