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
$last = App\DbStats::lastConnected();
$cool = (array) json_decode((string) @file_get_contents(APP_ROOT . '/storage/cache/db-cooldown.json'), true);
$dbErrors = array_values(array_filter(App\AppErrors::recent(200), static fn (array $r): bool => ($r['category'] ?? '') === 'database'));
$slowQ = App\DbStats::slowQueries(10);
$ratio = $ds['hit_ratio'];
?>
<section class="panel" aria-labelledby="dbH">
  <div class="panel-head"><h2 class="panel-title" id="dbH">Database connections and page cache (last 24 hours)</h2></div>
  <div class="panel-body">
    <p class="hint">Hostinger allows 20 new database connections per second for the whole plan. A request answered from the page cache opens none. These numbers come from small log files, not from the database, so this section opens no extra connection.</p>
    <p>Requests counted: <b><?= number_format($ds['requests']) ?></b> · connections opened: <b><?= number_format($ds['connections']) ?></b> (average <?= (int) $ds['avg_connect_ms'] ?> ms, most in one second: <b><?= (int) $ds['max_per_second'] ?></b>) ·
      connection attempts: <?= number_format($ds['attempts']) ?> · refused: <b><?= number_format($ds['failures']) ?></b> ·
      last successful connection: <b><?= $last > 0 ? e(date('j M, H:i:s', $last)) : 'not recorded yet' ?></b></p>
    <p>Answered without the database (page cache or sitemap file): <b><?= number_format((int) ($ds['outcomes']['hit'] ?? 0)) ?></b> · served an older copy during a refusal: <b><?= number_format((int) ($ds['outcomes']['stale'] ?? 0)) ?></b> ·
      503 because the database was unreachable: <b><?= number_format((int) ($ds['outcomes']['dbdown'] ?? 0) + (int) ($ds['outcomes']['cooldown'] ?? 0)) ?></b> · limited (429): <?= number_format((int) ($ds['outcomes']['limited'] ?? 0)) ?>
      · page cache hit ratio: <b><?= $ratio === null ? 'n/a' : e((string) round($ratio * 100)) . ' %' ?></b> (<?= number_format($ds['cache_hits']) ?> hits, <?= number_format($ds['cache_misses']) ?> misses)</p>
    <p>Statements: <?= number_format($ds['queries']) ?> (average <?= e((string) $ds['avg_query_ms']) ?> ms), slow (over <?= (int) (config('db.slow_ms', 300)) ?> ms): <b><?= (int) $ds['slow'] ?></b> ·
      reads answered from this request's memory: counted per request, not stored.</p>
    <p>Page cache: <?= $pc['enabled'] ? 'on' : '<b>off</b>' ?>, folder <?= $pc['writable'] ? 'writable' : '<b>NOT writable (pages are rendered every time)</b>' ?>, <?= number_format($pc['files']) ?> page(s), <?= e(App\Media::humanBytes((int) $pc['bytes'])) ?>, generation <?= (int) $pc['generation'] ?>.
      Connection cooldown: <?= (int) ($cool['until'] ?? 0) > time() ? '<b>active for ' . ((int) $cool['until'] - time()) . ' s</b> (the database refused connections ' . (int) $cool['fails'] . ' time(s) in a row)' : 'not active' ?>.</p>
    <?php if ($ds['per_hour'] !== []): ?>
    <div class="tbl-wrap"><table class="tbl-cards" data-nosort><caption class="sr-only">Requests and new connections per hour</caption><thead><tr><th scope="col">Hour</th><th scope="col">Requests</th><th scope="col">New connections</th></tr></thead><tbody>
      <?php foreach (array_slice($ds['per_hour'], -12, null, true) as $h => $v): ?><tr><td><?= e($h) ?></td><td><?= number_format($v['requests']) ?></td><td><?= number_format($v['connections']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
    <?php if ($dbErrors !== []): ?>
    <h3>Recent connection and database errors</h3>
    <div class="tbl-wrap"><table class="tbl-cards" data-nosort><thead><tr><th scope="col">Time</th><th scope="col">Ref</th><th scope="col">What</th></tr></thead><tbody>
      <?php foreach (array_slice($dbErrors, 0, 8) as $r): ?><tr><td><?= $fmt((string) $r['at']) ?></td><td><code><?= e((string) $r['ref']) ?></code></td><td><?= e(mb_substr((string) $r['message'], 0, 200)) ?></td></tr><?php endforeach; ?>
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
