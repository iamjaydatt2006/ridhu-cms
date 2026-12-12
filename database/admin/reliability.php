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

// ---- readings shown on the page (all read-only; the database ones use this page's own connection)
$ds = App\DbStats::summary(24);
$pc = App\PageCache::status();
$fl = App\PageCache::flushSummary(24);
$last = App\DbStats::lastConnected();
$cool = (array) json_decode((string) @file_get_contents(APP_ROOT . '/storage/cache/db-cooldown.json'), true);
$slowQ = App\DbStats::slowQueries(10);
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
$unknownRoutes = App\DbStats::unknownRoutes(24, 12);
$reqN = max(1, (int) $ds['requests']);
$err5 = (int) array_sum(array_filter($ds['by_status'], static fn ($c) => $c >= 500, ARRAY_FILTER_USE_KEY));
$cr = $rep['cron'];
$jc = $rep['jobs'] !== [] ? $rep['jobs']['counts'] : null;
$attention = $jc !== null ? (int) $jc['failed'] + (int) $jc['dead_letter'] + (int) $jc['retry_pending'] : count($problemJobs);
$a = $rep['app'];
$sec = App\Security\Probes::summary();

$na = 'Not available on this hosting environment.';
$n = static fn (int $v): string => number_format($v);
$fmt = static fn (?string $t): string => $t ? e(date('j M, H:i:s', strtotime($t))) : '—';
$ago = static function (?string $t): string {
    if (!$t) { return 'never'; }
    $s = max(0, time() - (int) strtotime($t));
    return $s < 90 ? $s . ' s ago' : ($s < 5400 ? round($s / 60) . ' min ago' : round($s / 3600, 1) . ' h ago');
};
/** One "label: value" line of a reading list; $html is already escaped. */
$kv = static fn (string $label, string $html): string => '<div><dt>' . e($label) . '</dt><dd>' . $html . '</dd></div>';

$adminTitle = 'Reliability';
$adminActive = 'reliability';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head"><div><h1>Reliability</h1><p>Health of the website, the database, the cron schedule, background jobs and the errors of the last day. Checked <?= e(date('H:i:s', strtotime($rep['at']))) ?><?= $rep['live'] ? ' (live checks)' : ' (cached for 60 seconds)' ?>.</p></div>
  <div class="page-actions"><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="live"><button class="btn" type="submit"><i class="fa-solid fa-stethoscope" aria-hidden="true"></i>Run live checks</button></form></div></div>
<?php if ($flash): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>

<section class="kpis rel-kpis" aria-label="Summary">
  <a class="kpi" href="#relH"><span class="kn"><span class="pill <?= $pillClass[$rep['overall']] ?>"><?= $word[$rep['overall']] ?></span></span><span class="kl">Overall</span></a>
  <a class="kpi" href="#dbH"><span class="kn"><?= $dbLive !== null ? (int) $dbLive['ms'] . ' ms' : 'Down' ?></span><span class="kl">Database <?= $dbLive !== null ? 'answers' : 'not connected' ?></span></a>
  <a class="kpi" href="#dbH"><span class="kn"><?= $ratio === null ? 'n/a' : e((string) round($ratio * 100)) . ' %' ?></span><span class="kl">Page cache hit ratio, 24 h</span></a>
  <a class="kpi" href="#appH"><span class="kn"><?= $n($err5) ?></span><span class="kl">Server errors (5xx), 24 h</span></a>
  <a class="kpi" href="#cronH"><span class="kn"><?= e($ago($cr['last_ok']['started_at'] ?? null)) ?></span><span class="kl">Last successful cron tick</span></a>
  <a class="kpi" href="#jobH"><span class="kn"><?= $n($attention) ?></span><span class="kl">Jobs that need attention</span></a>
</section>

<nav class="tabs rel-nav" aria-label="Sections of this page">
  <a href="#relH">Components</a><a href="#dbH">Database &amp; cache</a><a href="#cronH">Cron</a><a href="#jobH">Background jobs</a><?php if ($rep['circuits'] !== []): ?><a href="#cirH">External services</a><?php endif; ?><a href="#appH">Application</a>
</nav>

<section class="panel" aria-labelledby="relH">
  <div class="panel-head"><h2 class="panel-title" id="relH">Components <span class="pill <?= $pillClass[$rep['overall']] ?>"><?= $word[$rep['overall']] ?></span></h2></div>
  <div class="panel-body">
    <div class="tbl-wrap"><table class="tbl-cards rel-tbl" data-nosort><caption class="sr-only">Health of each component</caption><thead><tr><th scope="col">Component</th><th scope="col">Status</th><th scope="col">Detail</th></tr></thead><tbody>
    <?php foreach ($rep['components'] as $c): ?>
      <tr><td class="cell-main"><b><?= e($c['label']) ?></b></td><td><span class="pill <?= $pillClass[$c['status']] ?>"><?= $word[$c['status']] ?></span></td>
        <td class="rel-detail"><?= e($c['detail']) ?><?php if ($c['fix'] !== ''): ?><small class="hint"><?= e($c['fix']) ?></small><?php endif; ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  </div>
</section>

<section class="panel" aria-labelledby="dbH">
  <div class="panel-head"><h2 class="panel-title" id="dbH">Database connections and page cache</h2></div>
  <div class="panel-body rel-body">
    <p class="hint">Hostinger allows 20 <em>new</em> database connections per second for the whole plan. The 24-hour counts come from small log files written by this site's own PHP requests (one line per request), not from the database, so this section adds no connection beyond the one this page already has. They count requests, attempts and connections <em>made</em>; how many sessions are open <em>right now</em> is the live reading.</p>

    <h3>Right now (live, read from the database server)</h3>
    <dl class="rel-kv">
      <?= $kv('Connectivity', $dbLive !== null ? '<b>connected</b>, answered in ' . (int) $dbLive['ms'] . ' ms' : '<b>not connected</b>') ?>
      <?= $kv('Server', $dbLive !== null && $dbLive['version'] !== '' ? e($dbLive['version']) : e($na)) ?>
      <?= $kv("This account's open sessions", $ss['total'] === null ? e($na) : '<b>' . $n($ss['total']) . '</b>: ' . $n((int) $ss['busy']) . ' working, ' . $n($ss['total'] - (int) $ss['busy']) . ' idle (' . $n((int) $ss['idle_long']) . ' idle for over a minute, the longest ' . $n((int) $ss['max_idle']) . ' s), from ' . $n((int) $ss['hosts']) . ' client host(s); this page is one of them') ?>
      <?= $kv("This account's limit", $ss['limit'] === null ? e($na) : ($ss['limit'] > 0 ? $n($ss['limit']) . ' simultaneous connections (max_user_connections)' : 'none set for this account')) ?>
      <?= $kv('Whole database server (every account on it)', $ss['server_threads'] === null ? e($na) : $n($ss['server_threads']) . ' session(s)' . ($ss['server_limit'] !== null ? ' of ' . $n($ss['server_limit']) . ' (max_connections)' : '') . '. On shared hosting most belong to other customers; this number is not compared with the account limit.') ?>
    </dl>
    <?php if ($ss['total'] !== null && (int) $ss['limit'] > 0 && $ss['total'] >= 0.8 * $ss['limit']): ?><div class="alert alert-info"><span><?= $n($ss['total']) ?> of this account's <?= $n($ss['limit']) ?> connections are open<?= (int) $ss['idle_long'] > $ss['total'] / 2 ? ', most of them idle for over a minute. This site\'s requests close their connection when they end, so idle sessions are usually held by something else using the same database user (another application, a database tool, a stuck process). The server closes them after wait_timeout.' : '.' ?></span></div><?php endif; ?>

    <h3>Last 24 hours (this site's PHP requests)</h3>
    <dl class="rel-kv">
      <?= $kv('Requests counted', $n($ds['requests'])) ?>
      <?= $kv('Answered without the database', $n((int) ($ds['outcomes']['hit'] ?? 0)) . ' (page cache, sitemap file) · hit ratio <b>' . ($ratio === null ? 'n/a' : e((string) round($ratio * 100)) . ' %') . '</b> (' . $n($ds['cache_hits']) . ' hits, ' . $n($ds['cache_misses']) . ' misses)') ?>
      <?= $kv('Connection attempts', $n($ds['attempts']) . ' · the most in one second: <b>' . $n($ds['max_attempts_per_second']) . '</b>') ?>
      <?= $kv('Successful connections', $n($ds['connections']) . ' · the most in one second: <b>' . $n($ds['max_per_second']) . '</b> · average ' . (int) $ds['avg_connect_ms'] . ' ms · last ' . ($last > 0 ? e(date('j M, H:i:s', $last)) : 'not recorded yet')) ?>
      <?= $kv('Failed attempts (refused, timed out)', '<b>' . $n($ds['failures']) . '</b>, of which retries: ' . $n($ds['retries']) . ' · last failure ' . ($ds['last_failure_at'] > 0 ? e(date('j M, H:i:s', $ds['last_failure_at'])) : 'none in 24 hours')) ?>
      <?php if ($ds['by_status'] !== []): ?><?= $kv('Final HTTP status of the requests', e(implode(', ', array_map(static fn ($c, $v) => $c . ' × ' . number_format($v), array_keys($ds['by_status']), $ds['by_status'])))) ?><?php endif; ?>
      <?= $kv('Server errors (HTTP 500 and 503)', '500: <b>' . $n((int) ($ds['by_status'][500] ?? 0)) . '</b> · 503: <b>' . $n((int) ($ds['by_status'][503] ?? 0)) . '</b> · all 5xx: ' . $n($err5) . ' of ' . $n($reqN) . ' requests (' . e(number_format(100 * $err5 / $reqN, 2)) . ' %)') ?>
      <?= $kv('Older copy served while the database refused', $n((int) ($ds['outcomes']['stale'] ?? 0))) ?>
      <?= $kv('503 because the database could not be reached', $n((int) ($ds['outcomes']['dbdown'] ?? 0)) . ' after trying, ' . $n((int) ($ds['outcomes']['cooldown'] ?? 0)) . ' without trying (cooldown)') ?>
      <?= $kv('Limited (429)', $n((int) ($ds['outcomes']['limited'] ?? 0))) ?>
      <?= $kv('Statements', $n($ds['queries']) . ' (average ' . e((string) $ds['avg_query_ms']) . ' ms, the most in one request ' . $n($ds['max_queries_per_request']) . ') · slow (over ' . (int) config('db.slow_ms', 300) . ' ms): <b>' . (int) $ds['slow'] . '</b>') ?>
      <?= $kv('Slow requests', $ds['timed_requests'] > 0 ? '<b>' . $n($ds['slow_requests']) . '</b> took 1.5 s or more, average ' . (int) $ds['avg_request_ms'] . ' ms (of ' . $n($ds['timed_requests']) . ' timed requests)' : 'no timings recorded yet') ?>
      <?= $kv('Page cache', ($pc['enabled'] ? 'on' : '<b>off</b>') . ', folder ' . ($pc['writable'] ? 'writable' : '<b>NOT writable (pages are rendered every time)</b>') . ', ' . $n($pc['files']) . ' page(s), ' . e(App\Media::humanBytes((int) $pc['bytes']))) ?>
      <?= $kv('Page cache invalidations', 'whole cache: <b>' . $n($fl['global']) . '</b> · only some pages (one story, tag, category or author): <b>' . $n($fl['scoped']) . '</b>' . ($fl['last'] > 0 ? ' · last ' . e(date('j M, H:i:s', $fl['last'])) : '')) ?>
      <?php if ($fl['by_cause'] !== []): ?><?= $kv('Why the whole cache was emptied', e(implode(', ', array_map(static fn ($k, $v) => $k . ' × ' . $v, array_keys(array_slice($fl['by_cause'], 0, 6, true)), array_slice($fl['by_cause'], 0, 6, true))))) ?><?php endif; ?>
      <?= $kv('Connection cooldown', (int) ($cool['until'] ?? 0) > time() ? '<b>active for ' . ((int) $cool['until'] - time()) . ' s</b> (' . (int) $cool['fails'] . ' refusal(s) in a row)' : 'not active') ?>
    </dl>
    <?php if ($fl['global'] > 200): ?><div class="alert alert-info"><span>The page cache was emptied <?= $n($fl['global']) ?> times in 24 hours. Every time, the next reader of each page opens a database connection again. “Why the whole cache was emptied” names the table that was written; a write on every request (a counter, a log) that is not recognised as such is a defect worth reporting.</span></div><?php endif; ?>

    <?php if ($cliFails !== []): ?>
    <h3>Command-line cron: failed database connections</h3>
    <p class="hint">The cron command could not connect, so nothing could be written to the database. “No such file or directory” (SQLSTATE 2002) means the command-line PHP looks for the MySQL socket in another place than the web server does; the CMS then tries the socket the web requests use and TCP 127.0.0.1. If it still fails, set <code>db.host</code> to <code>127.0.0.1</code> in config/config.php, or use the PHP binary shown in Hosting &amp; Server → Cron jobs.</p>
    <div class="tbl-wrap"><table class="tbl-cards rel-tbl" data-nosort><caption class="sr-only">Failed connections of the command-line cron</caption><thead><tr><th scope="col">Time</th><th scope="col">PHP binary</th><th scope="col">Error</th></tr></thead><tbody>
      <?php foreach ($cliFails as $cf): ?><tr><td><?= $fmt((string) $cf['at']) ?></td><td><code class="rel-code"><?= e($cf['php']) ?></code> (PHP <?= e($cf['version']) ?>)</td><td class="rel-detail"><?= e($cf['error']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>

    <?php if ($ds['by_endpoint'] !== [] || $ds['unknown_endpoint'] > 0 || $unknownRoutes !== [] || $ds['crawlers'] !== [] || $ds['per_hour'] !== [] || $slowQ !== []): ?>
    <h3>Details</h3>
    <?php endif; ?>
    <?php if ($ds['by_endpoint'] !== []): ?>
    <details class="rel-more"><summary>By kind of request</summary>
      <div class="tbl-wrap"><table class="tbl-cards rel-tbl" data-nosort><caption class="sr-only">Requests, connections and failures by endpoint</caption><thead><tr><th scope="col">Endpoint</th><th scope="col">Requests</th><th scope="col">Without the database</th><th scope="col">Connections</th><th scope="col">Failed attempts</th><th scope="col">Statements</th></tr></thead><tbody>
        <?php foreach (array_slice($ds['by_endpoint'], 0, 14, true) as $ep => $v): ?><tr><td class="cell-main"><b><?= e($ep) ?></b></td><td><?= $n($v['requests']) ?></td><td><?= $n($v['hits']) ?></td><td><?= $n($v['connections']) ?></td><td><?= $n($v['failures']) ?></td><td><?= $n($v['queries']) ?></td></tr><?php endforeach; ?>
      </tbody></table></div>
    </details>
    <?php endif; ?>
    <?php if ($ds['unknown_endpoint'] > 0 || $unknownRoutes !== []): ?>
    <details class="rel-more"><summary>Requests no route name covers (<?= $n((int) $ds['unknown_endpoint']) ?>)</summary>
      <p class="hint"><?= $n((int) $ds['unknown_endpoint']) ?> request(s) in 24 hours: <?= $n((int) ($ds['by_endpoint']['other']['requests'] ?? 0)) ?> for addresses listed below, <?= $n((int) ($ds['by_endpoint']['legacy']['requests'] ?? 0)) ?> from the log lines written before addresses were classified (they stop counting as the hours pass). A 404 here is the correct answer for an address that does not exist; it is never changed to 200.</p>
      <?php if ($unknownRoutes !== []): ?>
      <div class="tbl-wrap"><table class="tbl-cards rel-tbl" data-nosort><caption class="sr-only">Addresses outside the named routes</caption><thead><tr><th scope="col">Address</th><th scope="col">Requests</th><th scope="col">Answers</th></tr></thead><tbody>
        <?php foreach ($unknownRoutes as $u): ?><tr><td class="cell-main"><code class="rel-code"><?= e($u['path']) ?></code></td><td><?= $n($u['count']) ?></td><td><?= e(implode(', ', array_map(static fn ($c, $v) => $c . ' × ' . $v, array_keys($u['statuses']), $u['statuses']))) ?></td></tr><?php endforeach; ?>
      </tbody></table></div>
      <?php endif; ?>
    </details>
    <?php endif; ?>
    <?php if ($ds['crawlers'] !== []): ?>
    <details class="rel-more"><summary>Search-engine access (Googlebot, Bingbot)</summary>
      <p class="hint">Only requests that reached PHP are counted. A 403 sent by the host's firewall, a CDN or Cloudflare never reaches this site, so it cannot appear here: if a crawler is missing from this table, test the address from outside (see docs/SEARCH-ENGINES.md). The User-Agent is a claim, not proof.</p>
      <div class="tbl-wrap"><table class="tbl-cards rel-tbl" data-nosort><caption class="sr-only">Crawler requests and answers</caption><thead><tr><th scope="col">Crawler</th><th scope="col">Address kind</th><th scope="col">Requests</th><th scope="col">Answered 2xx/3xx</th><th scope="col">Refused (401, 403, 429)</th><th scope="col">Errors (5xx)</th></tr></thead><tbody>
        <?php foreach ($ds['crawlers'] as $bot => $kinds): foreach ($kinds as $kind => $c): ?><tr><td class="cell-main"><b><?= e($bot) ?></b></td><td><?= e($kind) ?></td><td><?= $n($c['requests']) ?></td><td><?= $n($c['ok']) ?></td><td><?= $c['blocked'] > 0 ? '<b>' . $n($c['blocked']) . '</b>' : '0' ?></td><td><?= $c['errors'] > 0 ? '<b>' . $n($c['errors']) . '</b>' : '0' ?></td></tr><?php endforeach; endforeach; ?>
      </tbody></table></div>
    </details>
    <?php endif; ?>
    <?php if ($ds['per_hour'] !== []): ?>
    <details class="rel-more"><summary>Per hour (last 12 hours)</summary>
      <div class="tbl-wrap"><table class="tbl-cards rel-tbl" data-nosort><caption class="sr-only">Requests and new connections per hour</caption><thead><tr><th scope="col">Hour</th><th scope="col">Requests</th><th scope="col">New connections</th></tr></thead><tbody>
        <?php foreach (array_slice($ds['per_hour'], -12, null, true) as $h => $v): ?><tr><td class="cell-main"><b><?= e($h) ?></b></td><td><?= $n($v['requests']) ?></td><td><?= $n($v['connections']) ?></td></tr><?php endforeach; ?>
      </tbody></table></div>
    </details>
    <?php endif; ?>
    <?php if ($slowQ !== []): ?>
    <details class="rel-more"><summary>Slowest recent statements (text only, no values)</summary>
      <div class="tbl-wrap"><table class="tbl-cards rel-tbl" data-nosort><caption class="sr-only">Slowest recent statements</caption><thead><tr><th scope="col">When</th><th scope="col">ms</th><th scope="col">Statement</th></tr></thead><tbody>
        <?php foreach (array_reverse($slowQ) as $q): ?><tr><td><?= e((string) $q['at']) ?></td><td><?= (int) $q['ms'] ?></td><td class="rel-detail"><code class="rel-code"><?= e((string) $q['sql']) ?></code></td></tr><?php endforeach; ?>
      </tbody></table></div>
    </details>
    <?php endif; ?>
  </div>
</section>

<section class="panel" aria-labelledby="cronH">
  <div class="panel-head"><h2 class="panel-title" id="cronH">Cron ticks</h2></div>
  <div class="panel-body rel-body">
  <?php if ($cr === []): ?><p>No tick data yet.</p><?php else: ?>
    <dl class="rel-kv">
      <?= $kv('Last successful tick', '<b>' . $fmt($cr['last_ok']['started_at'] ?? null) . '</b> (' . e($ago($cr['last_ok']['started_at'] ?? null)) . ')') ?>
      <?= $kv('Last failed or aborted', $fmt($cr['last_failed']['started_at'] ?? null)) ?>
      <?= $kv('Next expected', $fmt($cr['next_expected'])) ?>
      <?= $kv('Average duration (24 h)', e((string) round((float) $cr['avg_seconds'], 1)) . ' s') ?>
    </dl>
    <details class="rel-more" open><summary>Recent ticks</summary>
      <div class="tbl-wrap"><table class="tbl-cards rel-tbl" data-nosort><caption class="sr-only">Recent cron ticks</caption><thead><tr><th scope="col">Started</th><th scope="col">Source</th><th scope="col">Result</th><th scope="col">Seconds</th><th scope="col">Jobs run / failed</th><th scope="col">Note</th></tr></thead><tbody>
      <?php foreach ($cr['recent'] as $t): ?>
        <tr><td class="cell-main"><b><?= $fmt($t['started_at']) ?></b></td><td><?= e($t['source']) ?></td><td><?= e($t['status']) ?><?= (int) $t['missed'] === 1 ? ' <span class="pill p-pend">after a missed tick</span>' : '' ?></td>
          <td><?= e((string) $t['seconds']) ?></td><td><?= (int) $t['jobs_run'] ?> / <?= (int) $t['jobs_failed'] ?></td><td class="rel-detail"><?= e((string) $t['note']) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    </details>
  <?php endif; ?>
  </div>
</section>

<section class="panel" aria-labelledby="jobH">
  <div class="panel-head"><h2 class="panel-title" id="jobH">Background jobs</h2></div>
  <div class="panel-body rel-body">
  <?php if ($jc !== null): ?>
    <dl class="rel-kv rel-kv-compact">
      <?= $kv('Waiting', $n((int) $jc['pending'] + (int) $jc['scheduled'])) ?>
      <?= $kv('Running', $n((int) $jc['processing'])) ?>
      <?= $kv('Retrying', $n((int) $jc['retry_pending'])) ?>
      <?= $kv('Completed', $n((int) $jc['completed'])) ?>
      <?= $kv('Failed', $n((int) $jc['failed'])) ?>
      <?= $kv('Dead letter', $n((int) $jc['dead_letter'])) ?>
      <?= $kv('Cancelled', $n((int) $jc['cancelled'])) ?>
      <?= $kv('Overdue', '<b>' . $n((int) $rep['jobs']['overdue']) . '</b>') ?>
      <?= $kv('Average run', $n((int) $rep['jobs']['avg_ms']) . ' ms') ?>
    </dl>
  <?php endif; ?>
    <h3>Jobs that need attention</h3>
  <?php if ($problemJobs !== []): ?>
    <div class="tbl-wrap"><table class="tbl-cards rel-tbl" data-nosort><caption class="sr-only">Failed, retrying and dead-letter jobs</caption><thead><tr><th scope="col">Job</th><th scope="col">Story</th><th scope="col">State</th><th scope="col">Tries</th><th scope="col">Next / scheduled</th><th scope="col">Last error</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead><tbody>
    <?php foreach ($problemJobs as $j): ?>
      <tr><td class="cell-main"><b>#<?= (int) $j['id'] ?></b> <?= e($j['type']) ?></td><td><?= $j['article_id'] ? (int) $j['article_id'] : '—' ?></td><td><?= e(str_replace('_', ' ', $j['status'])) ?><?= (int) $j['verify_first'] === 1 ? '<small class="hint">checks the platform before posting again</small>' : '' ?></td>
        <td><?= (int) $j['attempts'] ?>/<?= (int) $j['max_attempts'] ?></td><td><?= $fmt($j['available_at']) ?><small class="hint">planned <?= $fmt($j['scheduled_at']) ?></small></td>
        <td class="rel-detail"><?= e((string) $j['last_error_code']) ?>: <?= e(mb_substr((string) $j['last_error'], 0, 200)) ?></td>
        <td><div class="row-act">
          <?php if (in_array($j['status'], ['failed', 'dead_letter'], true)): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="retry"><input type="hidden" name="id" value="<?= (int) $j['id'] ?>"><button class="btn sm" type="submit">Retry</button></form><?php endif; ?>
          <form method="post" data-confirm="Cancel job #<?= (int) $j['id'] ?>?"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= (int) $j['id'] ?>"><button class="btn sm ghost" type="submit">Cancel</button></form>
        </div></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?php else: ?><p>No failed, retrying or dead-letter jobs.</p><?php endif; ?>
  <?php if ($recentJobs !== []): ?>
    <details class="rel-more"><summary>Latest jobs</summary>
      <div class="tbl-wrap"><table class="tbl-cards rel-tbl" data-nosort><caption class="sr-only">Latest jobs</caption><thead><tr><th scope="col">Job</th><th scope="col">Story</th><th scope="col">State</th><th scope="col">Scheduled</th><th scope="col">Started</th><th scope="col">Completed</th><th scope="col">ms</th><th scope="col">Worker</th><th scope="col">Late because</th></tr></thead><tbody>
      <?php foreach ($recentJobs as $j): ?>
        <tr><td class="cell-main"><b>#<?= (int) $j['id'] ?></b> <?= e($j['type']) ?></td><td><?= $j['article_id'] ? (int) $j['article_id'] : '—' ?></td><td><?= e(str_replace('_', ' ', $j['status'])) ?></td><td><?= $fmt($j['scheduled_at']) ?></td><td><?= $fmt($j['first_started_at']) ?></td><td><?= $fmt($j['completed_at']) ?></td>
          <td><?= $j['duration_ms'] !== null ? (int) $j['duration_ms'] : '—' ?></td><td><?= e((string) $j['worker_id']) ?></td><td class="rel-detail"><?= e((string) $j['missed_reason']) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    </details>
  <?php endif; ?>
  </div>
</section>

<?php if ($rep['circuits'] !== []): ?>
<section class="panel" aria-labelledby="cirH">
  <div class="panel-head"><h2 class="panel-title" id="cirH">External services</h2></div>
  <div class="panel-body">
    <div class="tbl-wrap"><table class="tbl-cards rel-tbl" data-nosort><caption class="sr-only">External services and their circuit state</caption><thead><tr><th scope="col">Service</th><th scope="col">State</th><th scope="col">Failures in a row</th><th scope="col">Paused until</th><th scope="col">Last error</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead><tbody>
    <?php foreach ($rep['circuits'] as $r): ?>
      <tr><td class="cell-main"><b><?= e($r['service']) ?></b></td><td><?= e($r['state'] === 'closed' ? 'working' : ($r['state'] === 'open' ? 'paused after repeated failures' : 'testing')) ?></td><td><?= (int) $r['failures'] ?></td><td><?= $fmt($r['open_until']) ?></td><td class="rel-detail"><?= e((string) $r['last_error']) ?></td>
        <td><?php if ($r['state'] !== 'closed'): ?><div class="row-act"><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="circuit_reset"><input type="hidden" name="service" value="<?= e($r['service']) ?>"><button class="btn sm ghost" type="submit">Try again now</button></form></div><?php endif; ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  </div>
</section>
<?php endif; ?>

<section class="panel" aria-labelledby="appH">
  <div class="panel-head"><h2 class="panel-title" id="appH">Application, last 24 hours</h2></div>
  <div class="panel-body rel-body">
    <dl class="rel-kv rel-kv-compact">
      <?= $kv('HTTP 500', '<b>' . $n((int) $a['http_500']) . '</b>') ?>
      <?= $kv('HTTP 503', '<b>' . $n((int) $a['http_503']) . '</b>') ?>
      <?= $kv('Database failures', '<b>' . $n((int) $a['database_failures']) . '</b>') ?>
      <?= $kv('Slow requests', '<b>' . $n((int) $a['slow_requests']) . '</b>') ?>
      <?= $kv('Failed background tasks', '<b>' . $n((int) $a['failed_jobs']) . '</b>') ?>
      <?= $kv('Cron errors', '<b>' . $n((int) $a['cron_errors']) . '</b>') ?>
      <?= $kv('Failed sign-ins', '<b>' . $n((int) $a['failed_logins']) . '</b>') ?>
      <?= $kv('Sign-ins refused because the server was busy', '<b>' . $n((int) $a['auth_infrastructure']) . '</b>') ?>
      <?= $kv('Probes for software this site does not run', '<b>' . $n((int) $sec['total_24h']) . '</b> today and yesterday (answered before the site starts, no database)') ?>
      <?= $kv('Addresses blocked now', '<b>' . $n((int) $sec['blocked']) . '</b> · <a href="error-pages.php?tab=security">Security events</a>') ?>
    </dl>
  </div>
</section>
<?php require __DIR__ . '/includes/foot.php';
