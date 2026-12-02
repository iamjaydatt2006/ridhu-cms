<?php

declare(strict_types=1);

/**
 * Reliability (admin only): component health, cron ticks, the job queue (retry / cancel), paused services, and the
 * errors of the last 24 hours. Reads cached, lightweight checks; "Run live checks" asks for the checks that touch the
 * network (SMTP) and the cache round trip, and is the only thing here that does more than read.
 */
require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Database;
use App\Health;
use App\Jobs\Queue;

Auth::requireRole('admin');

$live = false;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    $act = (string) ($_POST['action'] ?? '');
    $id = (int) ($_POST['id'] ?? 0);
    $msg = '';
    try {
        switch ($act) {
            case 'live':
                App\Cache::forget('health_report_v1');
                $_SESSION['_rel_live'] = 1;
                $msg = 'Live checks finished.';
                break;
            case 'retry':
                $msg = Queue::retry($id) ? 'Job #' . $id . ' is queued to run again at the next tick. If an earlier attempt may have posted, it checks first and never posts twice.' : 'Job #' . $id . ' cannot be retried from its current state.';
                break;
            case 'cancel':
                $msg = Queue::cancel($id) ? 'Job #' . $id . ' was cancelled.' : 'Job #' . $id . ' cannot be cancelled from its current state.';
                break;
            case 'circuit_reset':
                Database::execute("UPDATE service_circuits SET state = 'closed', failures = 0, open_until = NULL, updated_at = NOW() WHERE service = :s", [':s' => (string) ($_POST['service'] ?? '')]);
                $msg = 'The service will be tried again at the next tick.';
                break;
        }
        App\Cache::forget('health_report_v1');
    } catch (Throwable $e) {
        App\AppErrors::event('database', 'error', 'Reliability action failed: ' . $e->getMessage());
        $msg = 'The action could not be completed (the database did not answer). Nothing was changed.';
    }
    $_SESSION['_admin_flash'] = $msg;
    redirect(base_url('admin/reliability.php'));
}
$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);
$live = !empty($_SESSION['_rel_live']);
unset($_SESSION['_rel_live']);

$rep = Health::report($live);
$pillClass = ['healthy' => 'p-ok', 'warning' => 'p-pend', 'critical' => 'p-bad'];
$word = ['healthy' => 'Healthy', 'warning' => 'Warning', 'critical' => 'Critical'];

$problemJobs = [];
$recentJobs = [];
try {
    $problemJobs = Database::select("SELECT id, type, article_id, status, attempts, max_attempts, scheduled_at, available_at, last_error, last_error_code, verify_first, missed_reason, external_url
                                       FROM jobs WHERE status IN ('failed','dead_letter','retry_pending') ORDER BY updated_at DESC LIMIT 25");
    $recentJobs = Database::select("SELECT id, type, article_id, status, scheduled_at, first_started_at, completed_at, duration_ms, worker_id, external_url, missed_reason
                                      FROM jobs ORDER BY id DESC LIMIT 15");
} catch (Throwable) {
}
$errors = App\AppErrors::recent(15);

$adminTitle = 'Reliability';
$adminActive = 'reliability';
require __DIR__ . '/includes/head.php';
$fmt = static fn (?string $t): string => $t ? e(date('j M, H:i:s', strtotime($t))) : '—';
?>
<div class="page-head"><div><h1>Reliability</h1><p>Health of the website, the cron schedule, background jobs and recent errors. Checked <?= e(date('H:i:s', strtotime($rep['at']))) ?><?= $rep['live'] ? ' (live checks)' : ' (cached for 60 seconds)' ?>.</p></div>
  <div class="page-actions"><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="live"><button class="btn" type="submit"><i class="fa-solid fa-stethoscope" aria-hidden="true"></i>Run live checks</button></form></div></div>
<?php if ($flash): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>

<section class="panel" aria-labelledby="relH">
  <div class="panel-head"><h2 class="panel-title" id="relH">Overall: <span class="pill <?= $pillClass[$rep['overall']] ?>"><?= $word[$rep['overall']] ?></span></h2></div>
  <div class="panel-body">
    <div class="tbl-wrap"><table class="tbl-cards" data-nosort><thead><tr><th>Component</th><th>Status</th><th>Detail</th></tr></thead><tbody>
    <?php foreach ($rep['components'] as $c): ?>
      <tr><td><?= e($c['label']) ?></td><td><span class="pill <?= $pillClass[$c['status']] ?>"><?= $word[$c['status']] ?></span></td>
        <td><?= e($c['detail']) ?><?php if ($c['fix'] !== ''): ?><br><small class="hint"><?= e($c['fix']) ?></small><?php endif; ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  </div>
</section>

<?php
$ds = App\DbStats::summary(24);
$pc = App\PageCache::status();
$fl = App\PageCache::flushSummary(24);
$last = App\DbStats::lastConnected();
$cool = (array) json_decode((string) @file_get_contents(APP_ROOT . '/storage/cache/db-cooldown.json'), true);
$dbErrors = array_values(array_filter(App\AppErrors::recent(200), static fn (array $r): bool => ($r['category'] ?? '') === 'database'));
$slowQ = App\DbStats::slowQueries(10);
$groups = App\AppErrors::groups(24);
$ratio = $ds['hit_ratio'];
$ss = App\Health::dbSessions();
$dbLive = null;
try {
    $t0 = microtime(true);
    App\Database::scalar('SELECT 1');
    $dbLive = ['ms' => (int) round((microtime(true) - $t0) * 1000), 'version' => (string) App\Database::scalar('SELECT VERSION()')];
} catch (Throwable) {
}
// the command-line cron's failed connections (written by Database::connect when there is no database to log to)
$cliFails = [];
$cliLog = APP_ROOT . '/storage/logs/cli-connect-failures.log';
if (is_file($cliLog)) {
    $lines = array_slice((array) @file($cliLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), -5);
    foreach (array_reverse($lines) as $l) {
        $p = explode('|', (string) $l, 4);
        if (count($p) === 4) {
            $cliFails[] = ['at' => $p[0], 'php' => $p[1], 'version' => $p[2], 'error' => $p[3]];
        }
    }
}
$na = 'Not available on this hosting environment.';
$n = static fn (int $v): string => number_format($v);
?>
<section class="panel" aria-labelledby="dbH">
  <div class="panel-head"><h2 class="panel-title" id="dbH">Database connections and page cache</h2></div>
  <div class="panel-body">
    <p class="hint">Hostinger allows 20 <em>new</em> database connections per second for the whole plan. The counts below come from small log files written by this site's own PHP requests (one line per request), not from the database, so this section adds no connection beyond the one this page already has. They count requests, attempts and connections <em>made</em>; how many sessions are open <em>right now</em> is the separate live reading at the top.</p>
    <h3>Right now (live, read from the database server)</h3>
    <div class="tbl-wrap"><table class="tbl-cards" data-nosort><caption class="sr-only">Live database readings</caption><tbody>
      <tr><th scope="row">Connectivity</th><td><?= $dbLive !== null ? '<b>connected</b>, answered in ' . (int) $dbLive['ms'] . ' ms' : '<b>not connected</b>' ?></td></tr>
      <tr><th scope="row">Server</th><td><?= $dbLive !== null && $dbLive['version'] !== '' ? e($dbLive['version']) : e($na) ?></td></tr>
      <tr><th scope="row">This account's open sessions</th><td><?php if ($ss['total'] === null): ?><?= e($na) ?><?php else: ?><b><?= $n($ss['total']) ?></b>: <?= $n((int) $ss['busy']) ?> working, <?= $n($ss['total'] - (int) $ss['busy']) ?> idle (<?= $n((int) $ss['idle_long']) ?> idle for over a minute, the longest <?= $n((int) $ss['max_idle']) ?> s), from <?= $n((int) $ss['hosts']) ?> client host(s); this page is one of them<?php endif; ?></td></tr>
      <tr><th scope="row">This account's limit</th><td><?= $ss['limit'] === null ? e($na) : ($ss['limit'] > 0 ? $n($ss['limit']) . ' simultaneous connections (max_user_connections)' : 'none set for this account') ?></td></tr>
      <tr><th scope="row">Whole database server (every account on it)</th><td><?= $ss['server_threads'] === null ? e($na) : $n($ss['server_threads']) . ' session(s)' . ($ss['server_limit'] !== null ? ' of ' . $n($ss['server_limit']) . ' (max_connections)' : '') . '. On shared hosting most belong to other customers; this number is not compared with the account limit.' ?></td></tr>
    </tbody></table></div>
    <?php if ($ss['total'] !== null && (int) $ss['limit'] > 0 && $ss['total'] >= 0.8 * $ss['limit']): ?><div class="alert alert-info"><span><?= $n($ss['total']) ?> of this account's <?= $n($ss['limit']) ?> connections are open<?= (int) $ss['idle_long'] > $ss['total'] / 2 ? ', most of them idle for over a minute. This site\'s requests close their connection when they end, so idle sessions are usually held by something else using the same database user (another application, a database tool, a stuck process). The server closes them after wait_timeout.' : '.' ?></span></div><?php endif; ?>
    <h3>Last 24 hours (this site's PHP requests)</h3>
    <div class="tbl-wrap"><table class="tbl-cards" data-nosort><caption class="sr-only">Connection statistics</caption><tbody>
      <tr><th scope="row">Requests counted</th><td><?= $n($ds['requests']) ?></td></tr>
      <tr><th scope="row">Answered without the database (page cache, sitemap file)</th><td><?= $n((int) ($ds['outcomes']['hit'] ?? 0)) ?> · page cache hit ratio <b><?= $ratio === null ? 'n/a' : e((string) round($ratio * 100)) . ' %' ?></b> (<?= $n($ds['cache_hits']) ?> hits, <?= $n($ds['cache_misses']) ?> misses)</td></tr>
      <tr><th scope="row">Connection attempts (new connections asked for)</th><td><?= $n($ds['attempts']) ?> · the most in one second: <b><?= $n($ds['max_attempts_per_second']) ?></b></td></tr>
      <tr><th scope="row">Successful connections (PDO opened)</th><td><?= $n($ds['connections']) ?> · the most in one second: <b><?= $n($ds['max_per_second']) ?></b> · average time <?= (int) $ds['avg_connect_ms'] ?> ms · last success <?= $last > 0 ? e(date('j M, H:i:s', $last)) : 'not recorded yet' ?></td></tr>
      <tr><th scope="row">Failed attempts (refused, timed out)</th><td><b><?= $n($ds['failures']) ?></b>, of which retries: <?= $n($ds['retries']) ?> · last failure <?= $ds['last_failure_at'] > 0 ? e(date('j M, H:i:s', $ds['last_failure_at'])) : 'none in 24 hours' ?></td></tr>
      <?php if ($ds['by_status'] !== []): ?><tr><th scope="row">Final HTTP status of the requests</th><td><?= e(implode(', ', array_map(static fn ($c, $v) => $c . ' × ' . number_format($v), array_keys($ds['by_status']), $ds['by_status']))) ?></td></tr><?php endif; ?>
      <tr><th scope="row">Older copy served while the database refused</th><td><?= $n((int) ($ds['outcomes']['stale'] ?? 0)) ?></td></tr>
      <tr><th scope="row">503 because the database could not be reached</th><td><?= $n((int) ($ds['outcomes']['dbdown'] ?? 0)) ?> after trying, <?= $n((int) ($ds['outcomes']['cooldown'] ?? 0)) ?> without trying (cooldown)</td></tr>
      <tr><th scope="row">Limited (429)</th><td><?= $n((int) ($ds['outcomes']['limited'] ?? 0)) ?></td></tr>
      <tr><th scope="row">Statements</th><td><?= $n($ds['queries']) ?> (average <?= e((string) $ds['avg_query_ms']) ?> ms, the most in one request <?= $n($ds['max_queries_per_request']) ?>) · slow (over <?= (int) config('db.slow_ms', 300) ?> ms): <b><?= (int) $ds['slow'] ?></b></td></tr>
      <?php $reqN = max(1, (int) $ds['requests']); $err5 = array_sum(array_filter($ds['by_status'], static fn ($c) => $c >= 500, ARRAY_FILTER_USE_KEY)); ?>
      <tr><th scope="row">Server errors (HTTP 500 and 503)</th><td>500: <b><?= $n((int) ($ds['by_status'][500] ?? 0)) ?></b> · 503: <b><?= $n((int) ($ds['by_status'][503] ?? 0)) ?></b> · all 5xx: <?= $n((int) $err5) ?> of <?= $n($reqN) ?> requests (<?= e(number_format(100 * $err5 / $reqN, 2)) ?> %)</td></tr>
      <tr><th scope="row">Slow requests</th><td><?= $ds['timed_requests'] > 0 ? '<b>' . $n($ds['slow_requests']) . '</b> took 1.5 s or more, average ' . (int) $ds['avg_request_ms'] . ' ms (of ' . $n($ds['timed_requests']) . ' timed requests)' : 'no timings recorded yet' ?></td></tr>
      <tr><th scope="row">Page cache invalidations</th><td>whole cache: <b><?= $n($fl['global']) ?></b> · only some pages (one story, tag, category or author): <b><?= $n($fl['scoped']) ?></b><?= $fl['last'] > 0 ? ' · last ' . e(date('j M, H:i:s', $fl['last'])) : '' ?></td></tr>
      <tr><th scope="row">Page cache</th><td><?= $pc['enabled'] ? 'on' : '<b>off</b>' ?>, folder <?= $pc['writable'] ? 'writable' : '<b>NOT writable (pages are rendered every time)</b>' ?>, <?= $n($pc['files']) ?> page(s), <?= e(App\Media::humanBytes((int) $pc['bytes'])) ?> · emptied <b><?= $n($fl['global']) ?></b> time(s)<?= $fl['by_cause'] !== [] ? ' (' . e(implode(', ', array_map(static fn ($k, $v) => $k . ' × ' . $v, array_keys(array_slice($fl['by_cause'], 0, 6, true)), array_slice($fl['by_cause'], 0, 6, true)))) . ')' : '' ?></td></tr>
      <tr><th scope="row">Connection cooldown</th><td><?= (int) ($cool['until'] ?? 0) > time() ? '<b>active for ' . ((int) $cool['until'] - time()) . ' s</b> (' . (int) $cool['fails'] . ' refusal(s) in a row)' : 'not active' ?></td></tr>
    </tbody></table></div>
    <?php if ($cliFails !== []): ?>
    <h3>Command-line cron: failed database connections</h3>
    <p class="hint">The cron command could not connect, so nothing could be written to the database. “No such file or directory” (SQLSTATE 2002) means the command-line PHP looks for the MySQL socket in another place than the web server does; since this version the CMS then tries the socket the web requests use and TCP 127.0.0.1. If it still fails, set <code>db.host</code> to <code>127.0.0.1</code> in config/config.php, or use the PHP binary shown in Hosting &amp; Server → Cron jobs.</p>
    <div class="tbl-wrap"><table class="tbl-cards" data-nosort><thead><tr><th scope="col">Time</th><th scope="col">PHP binary</th><th scope="col">Error</th></tr></thead><tbody>
      <?php foreach ($cliFails as $cf): ?><tr><td><?= $fmt((string) $cf['at']) ?></td><td><code><?= e($cf['php']) ?></code> (PHP <?= e($cf['version']) ?>)</td><td><?= e($cf['error']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
    <?php if ($fl['global'] > 200): ?><div class="alert alert-info"><span>The page cache was emptied <?= $n($fl['global']) ?> times in 24 hours. Every time, the next reader of each page opens a database connection again. The causes above name the table that was written; a write on every request (a counter, a log) that is not recognised as such is a defect worth reporting.</span></div><?php endif; ?>
    <?php if ($ds['by_endpoint'] !== []): ?>
    <h3>By kind of request</h3>
    <div class="tbl-wrap"><table class="tbl-cards" data-nosort><caption class="sr-only">Requests, connections and failures by endpoint</caption><thead><tr><th scope="col">Endpoint</th><th scope="col">Requests</th><th scope="col">Without the database</th><th scope="col">Connections</th><th scope="col">Failed attempts</th><th scope="col">Statements</th></tr></thead><tbody>
      <?php foreach (array_slice($ds['by_endpoint'], 0, 14, true) as $ep => $v): ?><tr><td><?= e($ep) ?></td><td><?= $n($v['requests']) ?></td><td><?= $n($v['hits']) ?></td><td><?= $n($v['connections']) ?></td><td><?= $n($v['failures']) ?></td><td><?= $n($v['queries']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
    <?php $unknownRoutes = App\DbStats::unknownRoutes(24, 12); if ($ds['unknown_endpoint'] > 0 || $unknownRoutes !== []): ?>
    <h3>Requests no route name covers</h3>
    <p class="hint"><?= $n((int) $ds['unknown_endpoint']) ?> request(s) in 24 hours: <?= $n((int) ($ds['by_endpoint']['other']['requests'] ?? 0)) ?> for addresses listed below, <?= $n((int) ($ds['by_endpoint']['legacy']['requests'] ?? 0)) ?> from the log lines written before addresses were classified (they stop counting as the hours pass). A 404 here is the correct answer for an address that does not exist; it is never changed to 200.</p>
    <?php if ($unknownRoutes !== []): ?>
    <div class="tbl-wrap"><table class="tbl-cards" data-nosort><caption class="sr-only">Addresses outside the named routes</caption><thead><tr><th scope="col">Address</th><th scope="col">Requests</th><th scope="col">Answers</th></tr></thead><tbody>
      <?php foreach ($unknownRoutes as $u): ?><tr><td data-label="Address"><code><?= e($u['path']) ?></code></td><td data-label="Requests"><?= $n($u['count']) ?></td><td data-label="Answers"><?= e(implode(', ', array_map(static fn ($c, $v) => $c . ' × ' . $v, array_keys($u['statuses']), $u['statuses']))) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
    <?php endif; ?>
    <?php if ($ds['crawlers'] !== []): ?>
    <h3>Search-engine access (visitors that identify themselves as Googlebot or Bingbot)</h3>
    <p class="hint">Only requests that reached PHP are counted. A 403 sent by the host's firewall, a CDN or Cloudflare never reaches this site, so it cannot appear here: if a crawler is missing from this table, test the address from outside (see docs/SEARCH-ENGINES.md). The User-Agent is a claim, not proof.</p>
    <div class="tbl-wrap"><table class="tbl-cards" data-nosort><caption class="sr-only">Crawler requests and answers</caption><thead><tr><th scope="col">Crawler</th><th scope="col">Address kind</th><th scope="col">Requests</th><th scope="col">Answered 2xx/3xx</th><th scope="col">Refused (401, 403, 429)</th><th scope="col">Errors (5xx)</th></tr></thead><tbody>
      <?php foreach ($ds['crawlers'] as $bot => $kinds): foreach ($kinds as $kind => $c): ?><tr><td data-label="Crawler"><?= e($bot) ?></td><td data-label="Address kind"><?= e($kind) ?></td><td data-label="Requests"><?= $n($c['requests']) ?></td><td data-label="2xx/3xx"><?= $n($c['ok']) ?></td><td data-label="Refused"><?= $c['blocked'] > 0 ? '<b>' . $n($c['blocked']) . '</b>' : '0' ?></td><td data-label="5xx"><?= $c['errors'] > 0 ? '<b>' . $n($c['errors']) . '</b>' : '0' ?></td></tr><?php endforeach; endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
    <?php if ($ds['per_hour'] !== []): ?>
    <h3>Per hour</h3>
    <div class="tbl-wrap"><table class="tbl-cards" data-nosort><caption class="sr-only">Requests and new connections per hour</caption><thead><tr><th scope="col">Hour</th><th scope="col">Requests</th><th scope="col">New connections</th></tr></thead><tbody>
      <?php foreach (array_slice($ds['per_hour'], -12, null, true) as $h => $v): ?><tr><td><?= e($h) ?></td><td><?= $n($v['requests']) ?></td><td><?= $n($v['connections']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
    <?php if ($groups !== []): ?>
    <h3>Recorded errors in 24 hours, grouped</h3>
    <div class="tbl-wrap"><table class="tbl-cards" data-nosort><thead><tr><th scope="col">Times</th><th scope="col">Category</th><th scope="col">What</th><th scope="col">Where</th><th scope="col">Last</th><th scope="col">Ref</th></tr></thead><tbody>
      <?php foreach ($groups as $g): ?><tr><td><b><?= $n($g['count']) ?></b></td><td><?= e($g['category']) ?></td><td><?= e($g['class']) ?>: <?= e($g['message']) ?></td><td><code><?= e($g['where']) ?></code></td><td><?= $fmt($g['last']) ?></td><td><code><?= e($g['ref']) ?></code></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
    <?php if ($dbErrors !== []): ?>
    <h3>Recent connection and database errors</h3>
    <div class="tbl-wrap"><table class="tbl-cards" data-nosort><thead><tr><th scope="col">Time</th><th scope="col">Ref</th><th scope="col">What</th></tr></thead><tbody>
      <?php foreach (array_slice($dbErrors, 0, 8) as $r): ?><tr><td><?= $fmt((string) $r['at']) ?></td><td><code><?= e((string) $r['ref']) ?></code></td><td><?= e(mb_substr((string) $r['message'], 0, 200)) ?> <small class="hint">CMS <?= e((string) ($r['cms'] ?? '')) ?></small></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
    <?php if ($slowQ !== []): ?>
    <h3>Slowest recent statements (text only, no values)</h3>
    <div class="tbl-wrap"><table class="tbl-cards" data-nosort><thead><tr><th scope="col">When</th><th scope="col">ms</th><th scope="col">Statement</th></tr></thead><tbody>
      <?php foreach (array_reverse($slowQ) as $q): ?><tr><td><?= e((string) $q['at']) ?></td><td><?= (int) $q['ms'] ?></td><td><code><?= e((string) $q['sql']) ?></code></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
  </div>
</section>

<section class="panel" aria-labelledby="cronH">
  <div class="panel-head"><h2 class="panel-title" id="cronH">Cron ticks</h2></div>
  <div class="panel-body">
  <?php $cr = $rep['cron']; if ($cr === []): ?><p>No tick data yet.</p><?php else: ?>
    <p>Last successful tick: <b><?= $fmt($cr['last_ok']['started_at'] ?? null) ?></b> · last failed or aborted: <b><?= $fmt($cr['last_failed']['started_at'] ?? null) ?></b> · next expected: <b><?= $fmt($cr['next_expected']) ?></b> · average duration <?= e((string) round((float) $cr['avg_seconds'], 1)) ?> s (24 h)</p>
    <div class="tbl-wrap"><table class="tbl-cards" data-nosort><thead><tr><th>Started</th><th>Source</th><th>Result</th><th>Seconds</th><th>Jobs run / failed</th><th>Note</th></tr></thead><tbody>
    <?php foreach ($cr['recent'] as $t): ?>
      <tr><td><?= $fmt($t['started_at']) ?></td><td><?= e($t['source']) ?></td><td><?= e($t['status']) ?><?= (int) $t['missed'] === 1 ? ' <span class="pill p-pend">after a missed tick</span>' : '' ?></td>
        <td><?= e((string) $t['seconds']) ?></td><td><?= (int) $t['jobs_run'] ?> / <?= (int) $t['jobs_failed'] ?></td><td><?= e((string) $t['note']) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?php endif; ?>
  </div>
</section>

<section class="panel" aria-labelledby="jobH">
  <div class="panel-head"><h2 class="panel-title" id="jobH">Background jobs</h2></div>
  <div class="panel-body">
  <?php if ($rep['jobs'] !== []): $n = $rep['jobs']['counts']; ?>
    <p><?= $n['pending'] + $n['scheduled'] ?> waiting · <?= $n['processing'] ?> running · <?= $n['retry_pending'] ?> retrying · <?= $n['completed'] ?> completed · <?= $n['failed'] ?> failed · <?= $n['dead_letter'] ?> dead letter · <?= $n['cancelled'] ?> cancelled · <b><?= (int) $rep['jobs']['overdue'] ?> overdue</b> · average run <?= (int) $rep['jobs']['avg_ms'] ?> ms</p>
  <?php endif; ?>
  <?php if ($problemJobs !== []): ?>
    <div class="tbl-wrap"><table class="tbl-cards" data-nosort><thead><tr><th>#</th><th>Type</th><th>Story</th><th>State</th><th>Tries</th><th>Next / scheduled</th><th>Last error</th><th></th></tr></thead><tbody>
    <?php foreach ($problemJobs as $j): ?>
      <tr><td><?= (int) $j['id'] ?></td><td><?= e($j['type']) ?></td><td><?= $j['article_id'] ? (int) $j['article_id'] : '—' ?></td><td><?= e(str_replace('_', ' ', $j['status'])) ?><?= (int) $j['verify_first'] === 1 ? '<br><small class="hint">checks the platform before posting again</small>' : '' ?></td>
        <td><?= (int) $j['attempts'] ?>/<?= (int) $j['max_attempts'] ?></td><td><?= $fmt($j['available_at']) ?><br><small class="hint">planned <?= $fmt($j['scheduled_at']) ?></small></td>
        <td><?= e((string) $j['last_error_code']) ?>: <?= e(mb_substr((string) $j['last_error'], 0, 200)) ?></td>
        <td style="white-space:nowrap">
          <?php if (in_array($j['status'], ['failed', 'dead_letter'], true)): ?><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="retry"><input type="hidden" name="id" value="<?= (int) $j['id'] ?>"><button class="btn" type="submit">Retry</button></form><?php endif; ?>
          <form method="post" style="display:inline" data-confirm="Cancel job #<?= (int) $j['id'] ?>?"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= (int) $j['id'] ?>"><button class="btn ghost" type="submit">Cancel</button></form></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?php else: ?><p>No failed, retrying or dead-letter jobs.</p><?php endif; ?>
  <?php if ($recentJobs !== []): ?>
    <h3>Latest jobs</h3>
    <div class="tbl-wrap"><table class="tbl-cards" data-nosort><thead><tr><th>#</th><th>Type</th><th>Story</th><th>State</th><th>Scheduled</th><th>Started</th><th>Completed</th><th>ms</th><th>Worker</th><th>Late because</th></tr></thead><tbody>
    <?php foreach ($recentJobs as $j): ?>
      <tr><td><?= (int) $j['id'] ?></td><td><?= e($j['type']) ?></td><td><?= $j['article_id'] ? (int) $j['article_id'] : '—' ?></td><td><?= e(str_replace('_', ' ', $j['status'])) ?></td><td><?= $fmt($j['scheduled_at']) ?></td><td><?= $fmt($j['first_started_at']) ?></td><td><?= $fmt($j['completed_at']) ?></td>
        <td><?= $j['duration_ms'] !== null ? (int) $j['duration_ms'] : '—' ?></td><td><?= e((string) $j['worker_id']) ?></td><td><?= e((string) $j['missed_reason']) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?php endif; ?>
  </div>
</section>

<?php if ($rep['circuits'] !== []): ?>
<section class="panel" aria-labelledby="cirH">
  <div class="panel-head"><h2 class="panel-title" id="cirH">External services</h2></div>
  <div class="panel-body">
    <div class="tbl-wrap"><table class="tbl-cards" data-nosort><thead><tr><th>Service</th><th>State</th><th>Failures in a row</th><th>Paused until</th><th>Last error</th><th></th></tr></thead><tbody>
    <?php foreach ($rep['circuits'] as $r): ?>
      <tr><td><?= e($r['service']) ?></td><td><?= e($r['state'] === 'closed' ? 'working' : ($r['state'] === 'open' ? 'paused after repeated failures' : 'testing')) ?></td><td><?= (int) $r['failures'] ?></td><td><?= $fmt($r['open_until']) ?></td><td><?= e((string) $r['last_error']) ?></td>
        <td><?php if ($r['state'] !== 'closed'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="circuit_reset"><input type="hidden" name="service" value="<?= e($r['service']) ?>"><button class="btn ghost" type="submit">Try again now</button></form><?php endif; ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  </div>
</section>
<?php endif; ?>

<section class="panel" aria-labelledby="appH">
  <div class="panel-head"><h2 class="panel-title" id="appH">Application, last 24 hours</h2></div>
  <div class="panel-body">
    <?php $a = $rep['app']; ?>
    <p>HTTP 500: <b><?= $a['http_500'] ?></b> · HTTP 503: <b><?= $a['http_503'] ?></b> · database failures: <b><?= $a['database_failures'] ?></b> · slow requests: <b><?= $a['slow_requests'] ?></b> · failed background tasks: <b><?= $a['failed_jobs'] ?></b> · cron errors: <b><?= $a['cron_errors'] ?></b> · failed sign-ins: <b><?= $a['failed_logins'] ?></b> · sign-ins refused because the server was busy: <b><?= $a['auth_infrastructure'] ?></b></p>
    <?php $sec = App\Security\Probes::summary(); ?>
    <p>Probes for software this site does not run (answered before the site starts, no database): <b><?= (int) $sec['total_24h'] ?></b> today and yesterday · addresses blocked now: <b><?= (int) $sec['blocked'] ?></b> · <a href="error-pages.php?tab=security">Security events</a></p>
    <?php if ($errors !== []): ?>
    <div class="tbl-wrap"><table class="tbl-cards" data-nosort><thead><tr><th>Time</th><th>Ref</th><th>Request</th><th>Severity</th><th>What</th></tr></thead><tbody>
    <?php foreach ($errors as $r): ?>
      <tr><td><?= $fmt((string) $r['at']) ?></td><td><code><?= e((string) $r['ref']) ?></code></td><td><code><?= e((string) ($r['request_id'] ?? '')) ?></code></td><td><?= e((string) ($r['severity'] ?? 'error')) ?></td><td><?= e((string) ($r['category'] ?? 'php')) ?>: <?= e(mb_substr((string) $r['message'], 0, 220)) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php else: ?><p>No errors recorded.</p><?php endif; ?>
  </div>
</section>
<?php require __DIR__ . '/includes/foot.php';
