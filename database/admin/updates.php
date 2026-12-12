<?php

declare(strict_types=1);

/**
 * System → Updates (administrators only): the installed version, the newest official release, its release notes,
 * one-click update with live progress, the update history and the update settings. Every action goes through
 * updates-api.php; this page renders the current state.
 */
require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Backup\Lock;
use App\Cms;
use App\Database;
use App\Update\Checker;
use App\Update\Config;
use App\Update\Markdown;
use App\Update\Updater;
use App\Update\Version;

Auth::requireRole('admin');
Updater::recoverStale();                                       // a job whose process died shows as failed, not "running"

$st = Checker::status();
$latest = Checker::available();
$running = Updater::running();
$history = Updater::history(25);
$lockState = Lock::state();
$interrupted = $lockState !== null && ($lockState['kind'] ?? '') === 'update' && !Lock::active();
$users = [];
foreach (Database::select('SELECT id, name FROM users') as $u) { $users[(int) $u['id']] = (string) $u['name']; }
$when = static fn (int|string|null $t): string => $t ? date('M j, Y H:i', is_int($t) ? $t : (int) strtotime((string) $t)) : '—';
$last = $history[0] ?? null;
$showJob = null;
$jobId = (int) ($_GET['job'] ?? 0);
foreach ($history as $h) {
    if (($jobId > 0 && (int) $h['id'] === $jobId) || ($jobId === 0 && $h === $last && !in_array($h['status'], ['queued', 'running'], true) && strtotime((string) ($h['finished_at'] ?? '')) > time() - 3600)) {
        $showJob = $h;
    }
}
$kind = $latest !== null ? Version::kind(Cms::VERSION, (string) $latest['version']) : 'none';
$compat = $latest['compat'] ?? ['ok' => false, 'problems' => ['The release has not been checked yet.']];
$kindLabel = ['major' => 'Major release', 'minor' => 'Feature release', 'patch' => 'Maintenance release', 'prerelease' => 'Beta release', 'none' => ''];
$statusPill = static fn (string $s): string => match ($s) {
    'completed' => '<span class="pill p-pub">Completed</span>', 'rolled_back' => '<span class="pill p-rej">Rolled back</span>',
    'failed' => '<span class="pill p-rej">Failed</span>', 'queued', 'running' => '<span class="pill p-pend">Running</span>', default => '<span class="pill p-draft">' . e($s) . '</span>',
};
$duration = static function (array $h): string {
    if (empty($h['started_at']) || empty($h['finished_at'])) { return '—'; }
    $s = max(0, (int) strtotime((string) $h['finished_at']) - (int) strtotime((string) $h['started_at']));
    return $s >= 60 ? intdiv($s, 60) . ' min ' . ($s % 60) . ' s' : $s . ' s';
};
$cronLast = (string) (App\Settings::raw('seo_cron_last') ?? '');
$cronRuns = Updater::cronRunsUpdates();
$diskFree = App\Infrastructure\Storage::free(APP_ROOT . '/storage');

$adminTitle = 'Updates';
$adminActive = 'updates';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1><?= e($adminTitle) ?></h1><p>Official Ridhu CMS releases from GitHub. Before an update a full backup is made and verified. The package is checked against its published SHA-256 checksum. If anything fails, the site is rolled back automatically.</p></div>
  <div class="page-actions">
    <button class="btn ghost" type="button" data-up-check><i class="fa-solid fa-rotate" aria-hidden="true"></i>Check again</button>
  </div>
</div>

<div id="upAlerts" class="bk-alerts">
<?php if ($interrupted): ?>
  <div class="alert alert-danger" role="alert"><div><strong>An update was interrupted.</strong> The site is in maintenance mode until the update is rolled back. The rollback starts automatically on the next page load; you can also start it now.
    <div class="bk-alert-act"><button class="btn sm" type="button" data-up-recover><i class="fa-solid fa-rotate-left" aria-hidden="true"></i>Roll back now</button></div></div></div>
<?php endif; ?>
<?php if (!empty($st['error'])): ?>
  <div class="alert alert-warning" role="status"><div>The last check for updates failed (<?= e($when((int) ($st['error_at'] ?? 0))) ?>): <?= e((string) $st['error']) ?></div></div>
<?php endif; ?>
<?php if ($latest !== null && $running === null): ?>
  <div class="alert alert-info" role="status"><div><strong>An updated version of Ridhu CMS is available.</strong> Version <?= e((string) $latest['version']) ?> can be installed; you have <?= e(Cms::VERSION) ?>.</div></div>
<?php elseif ($latest === null && !empty($st['checked_at']) && empty($st['error'])): ?>
  <div class="alert alert-success" role="status"><div>Your Ridhu CMS is up to date.</div></div>
<?php endif; ?>
<?php if (Config::autoCheck() && ($cronLast === '' || strtotime($cronLast) < time() - 3 * 3600)): ?>
  <div class="alert alert-warning" role="status"><div>Automatic update checks run from the cron job (<code>tools/cron.php</code>), which has not run <?= $cronLast === '' ? 'yet' : 'since ' . e($when($cronLast)) ?>. Until it runs, use “Check again”. <a href="hosting.php#cron">Set up the cron job</a>.</div></div>
<?php endif; ?>
</div>

<div class="stats bk-stats" aria-label="Update status">
  <div class="stat"><span class="lbl">Current version</span><span class="num"><?= e(Cms::VERSION) ?></span><span class="chg">installed</span></div>
  <div class="stat"><span class="lbl">Latest version</span><span class="num"><?= e($latest !== null ? (string) $latest['version'] : (string) ($st['latest']['version'] ?? Cms::VERSION)) ?></span><span class="chg"><?= Config::beta() ? 'stable and beta channel' : 'stable channel' ?></span></div>
  <div class="stat"><span class="lbl">Status</span><span class="num bk-num-sm" id="upState"><?= $running !== null ? 'Updating…' : ($interrupted ? 'Needs recovery' : ($latest !== null ? 'Update available' : (empty($st['checked_at']) ? 'Not checked yet' : 'Up to date'))) ?></span><span class="chg"><?= $latest !== null && $kindLabel[$kind] !== '' ? e($kindLabel[$kind]) : '&nbsp;' ?></span></div>
  <div class="stat"><span class="lbl">Last checked</span><span class="num bk-num-sm"><?= e($when((int) ($st['checked_at'] ?? 0))) ?></span><span class="chg"><?= !empty($st['cached']) ? 'no change on GitHub' : '&nbsp;' ?></span></div>
  <div class="stat"><span class="lbl">Next check</span><span class="num bk-num-sm"><?= !Config::autoCheck() ? 'Off' : ((int) ($st['next_at'] ?? 0) > time() ? e($when((int) $st['next_at'])) : 'At the next cron run') ?></span><span class="chg"><?= Config::autoCheck() ? 'every ' . Config::hours() . ' h' : 'automatic checks off' ?></span></div>
</div>

<section class="panel bk-progress" id="upProgress"<?= $running === null ? ' hidden' : '' ?> aria-labelledby="upProgH" data-id="<?= $running !== null ? (int) $running['id'] : 0 ?>">
  <div class="panel-head"><h2 class="panel-title" id="upProgH">Updating Ridhu CMS<?= $running !== null ? ' to ' . e((string) $running['to_version']) : '' ?></h2></div>
  <div class="panel-body">
    <progress id="upBar" max="100" value="<?= $running !== null ? (int) $running['progress'] : 0 ?>" aria-labelledby="upProgH"></progress>
    <p class="bk-msg" id="upMsg" role="status" aria-live="polite"><?= $running !== null ? e((string) $running['message']) : '' ?></p>
    <ol class="bk-steps" id="upSteps">
      <?php foreach (['requirements', 'backup', 'download', 'verify', 'extract', 'maintenance', 'apply', 'migrate', 'verify_install', 'done'] as $k): ?>
      <li data-stage="<?= e($k) ?>"><?= e(preg_replace('#^\d+/10 #', '', Updater::STAGES[$k])) ?></li>
      <?php endforeach; ?>
    </ol>
    <p class="hint">The update runs on the server: closing or reloading this page does not stop it. Visitors see a short maintenance page while the files and the database change.</p>
  </div>
</section>

<?php if ($showJob !== null): $rep = json_decode((string) ($showJob['report'] ?? ''), true) ?: []; ?>
<section class="panel" id="upResult" aria-labelledby="upResH">
  <?php if ($showJob['status'] === 'completed'): ?>
  <div class="panel-head"><h2 class="panel-title" id="upResH"><i class="fa-solid fa-circle-check up-ok" aria-hidden="true"></i> Ridhu CMS has been successfully updated!</h2></div>
  <div class="panel-body">
    <dl class="up-facts">
      <div><dt>Previous version</dt><dd><?= e((string) $showJob['from_version']) ?></dd></div>
      <div><dt>Current version</dt><dd><?= e((string) $showJob['to_version']) ?></dd></div>
      <div><dt>Backup</dt><dd><?= !empty($rep['backup']['verified']) ? 'Verified' : 'Not verified' ?><?= $showJob['backup_id'] ? ' (<a href="backups.php?q=%23' . (int) $showJob['backup_id'] . '">#' . (int) $showJob['backup_id'] . '</a>)' : '' ?></dd></div>
      <div><dt>Database migrations</dt><dd><?= $showJob['migration_status'] === 'ok' ? 'Successful' . (!empty($rep['migrations']['applied']) ? ' (' . count($rep['migrations']['applied']) . ' applied)' : ' (none needed)') : e((string) $showJob['migration_status']) ?></dd></div>
      <div><dt>Installation verification</dt><dd><?= empty($rep['warnings']) ? 'Passed' : 'Passed with ' . count($rep['warnings']) . ' warning(s)' ?></dd></div>
      <div><dt>Duration</dt><dd><?= e($duration($showJob)) ?></dd></div>
    </dl>
  <?php else: ?>
  <div class="panel-head"><h2 class="panel-title" id="upResH"><i class="fa-solid fa-triangle-exclamation up-bad" aria-hidden="true"></i> The update to <?= e((string) $showJob['to_version']) ?> <?= $showJob['status'] === 'rolled_back' ? 'failed and was rolled back' : 'failed' ?></h2></div>
  <div class="panel-body">
    <p><?= e((string) $showJob['error']) ?></p>
    <dl class="up-facts">
      <div><dt>Failed at</dt><dd><?= e(Updater::STAGES[(string) $showJob['failed_stage']] ?? (string) $showJob['failed_stage']) ?></dd></div>
      <div><dt>Rollback</dt><dd><?= $showJob['rollback_status'] === 'ok' ? 'Completed, files' . ($showJob['migration_status'] === 'reverted' ? ' and database' : '') . ' restored' : ($showJob['rollback_status'] === 'failed' ? 'INCOMPLETE' : 'Not needed (nothing was changed)') ?></dd></div>
      <div><dt>Running version</dt><dd><?= e(Cms::VERSION) ?></dd></div>
      <div><dt>Backup</dt><dd><?= $showJob['backup_id'] ? '<a href="backups.php?q=%23' . (int) $showJob['backup_id'] . '">#' . (int) $showJob['backup_id'] . '</a>' : 'none (not reached)' ?></dd></div>
    </dl>
  <?php endif; ?>
    <?php if (!empty($rep['checks'])): ?>
    <h3 class="up-h3">Checks</h3>
    <ul class="up-checks"><?php foreach ($rep['checks'] as $c): ?><li class="up-c-<?= e((string) $c[0]) ?>"><i class="fa-solid <?= $c[0] === 'ok' ? 'fa-check' : ($c[0] === 'fail' ? 'fa-xmark' : ($c[0] === 'skip' ? 'fa-minus' : 'fa-exclamation')) ?>" aria-hidden="true"></i><span class="sr-only"><?= e((string) $c[0]) ?>: </span><?= e((string) $c[1]) ?></li><?php endforeach; ?></ul>
    <?php endif; ?>
    <details class="up-log"><summary>Update log</summary><pre><?= e((string) ($showJob['log'] ?? '')) ?></pre></details>
  </div>
</section>
<?php endif; ?>

<?php if ($latest !== null): ?>
<section class="panel" aria-labelledby="upRelH">
  <div class="panel-head"><h2 class="panel-title" id="upRelH"><?= e((string) $latest['name']) ?></h2>
    <span class="hint"><?= e($kindLabel[$kind] ?? '') ?><?= !empty($latest['manifest']['security']) ? ' · <strong>security release</strong>' : '' ?><?= !empty($latest['prerelease']) ? ' · beta' : '' ?> · published <?= e($when((string) $latest['published_at'])) ?></span></div>
  <div class="panel-body">
    <?php if ($kind === 'major'): ?><div class="alert alert-warning" role="status"><div>This is a major version: it may change how parts of the CMS work. Read the release notes before updating.</div></div><?php endif; ?>
    <?php if (empty($compat['ok'])): ?>
    <div class="alert alert-danger" role="alert"><div><strong>This server cannot install <?= e((string) $latest['version']) ?> yet:</strong><ul class="bk-list"><?php foreach ((array) $compat['problems'] as $p): ?><li><?= e((string) $p) ?></li><?php endforeach; ?></ul></div></div>
    <?php endif; ?>
    <div class="up-notes" id="upNotes"><?= Markdown::render((string) ($latest['notes'] ?? '')) ?: '<p>No release notes were published.</p>' ?></div>
    <p class="hint"><a href="<?= e((string) $latest['url']) ?>" target="_blank" rel="noopener noreferrer">View this release on GitHub<span class="sr-only"> (opens in a new tab)</span></a></p>
    <dl class="up-facts">
      <div><dt>Installed version</dt><dd><?= e(Cms::VERSION) ?></dd></div>
      <div><dt>Compatible</dt><dd><?= !empty($compat['ok']) ? 'Yes' : 'No (see above)' ?></dd></div>
      <div><dt>Installs in</dt><dd><?= $cronRuns ? 'the scheduled task (command line), within a minute of starting' : 'this web request (no working command-line cron job)' ?></dd></div>
      <div><dt>Free disk space</dt><dd><?= $diskFree !== null ? e(App\Infrastructure\Fs::human($diskFree)) . ' reported by the server; the hosting account quota can be lower and is checked with a test write when the update starts' : 'not reported by this server; a test write checks it when the update starts' ?></dd></div>
    </dl>
    <div class="up-act">
      <button class="btn" type="button" data-up-open<?= empty($compat['ok']) || $running !== null || $interrupted ? ' disabled' : '' ?>><i class="fa-solid fa-download" aria-hidden="true"></i>Update now to <?= e((string) $latest['version']) ?></button>
    </div>
  </div>
</section>
<?php endif; ?>

<section class="panel" aria-labelledby="upHistH">
  <div class="panel-head"><h2 class="panel-title" id="upHistH">Update history</h2></div>
  <?php if ($history === []): ?>
  <div class="empty"><p>No updates have been installed from this page yet.</p></div>
  <?php else: ?>
  <div class="tbl-wrap"><table class="tbl-cards" data-nosort aria-label="Updates"><thead><tr><th scope="col">Update</th><th scope="col">Started</th><th scope="col">By</th><th scope="col">Duration</th><th scope="col">Backup</th><th scope="col">Status</th></tr></thead><tbody>
  <?php foreach ($history as $h): ?>
    <tr>
      <td class="cell-main"><a href="updates.php?job=<?= (int) $h['id'] ?>#upResult"><?= e((string) $h['from_version']) ?> → <?= e((string) $h['to_version']) ?></a><small class="bk-sub">#<?= (int) $h['id'] ?></small>
        <?php if (in_array($h['status'], ['failed', 'rolled_back'], true) && $h['error']): ?><small class="bk-err"><?= e(mb_strimwidth((string) $h['error'], 0, 220, '…')) ?></small><?php endif; ?></td>
      <td data-label="Started"><?= e($when((string) ($h['started_at'] ?? $h['created_at']))) ?></td>
      <td data-label="By"><?= $h['source'] === 'auto' ? 'Automatic' : e($users[(int) $h['initiated_by']] ?? '—') ?></td>
      <td data-label="Duration"><?= e($duration($h)) ?></td>
      <td data-label="Backup"><?= $h['backup_id'] ? '<a href="backups.php?q=%23' . (int) $h['backup_id'] . '">#' . (int) $h['backup_id'] . '</a>' : '—' ?></td>
      <td data-label="Status"><?= $statusPill((string) $h['status']) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
</section>

<section class="panel" aria-labelledby="upSetH">
  <div class="panel-head"><h2 class="panel-title" id="upSetH">Update settings</h2></div>
  <form class="panel-body up-settings" id="upSettings">
    <label class="check"><input type="checkbox" name="auto_check" value="1"<?= Config::autoCheck() ? ' checked' : '' ?>> Check for updates automatically</label>
    <label class="f-label">Check every
      <select name="hours"><?php foreach (Config::HOURS as $hh): ?><option value="<?= $hh ?>"<?= Config::hours() === $hh ? ' selected' : '' ?>><?= $hh ?> hour<?= $hh > 1 ? 's' : '' ?></option><?php endforeach; ?></select></label>
    <label class="f-label">Release channel
      <select name="channel"><?php foreach (Config::CHANNELS as $k => $l): ?><option value="<?= e($k) ?>"<?= Config::get('update_channel') === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
    <label class="f-label">Install automatically
      <select name="auto_install"><?php foreach (Config::AUTO as $k => $l): ?><option value="<?= e($k) ?>"<?= Config::autoInstall() === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
    <label class="check"><input type="checkbox" name="notify" value="1"<?= Config::notify() ? ' checked' : '' ?>> Show update notices on the dashboard and in the menu</label>
    <p class="hint">Always on, not optional: a verified full backup before every update, maintenance mode while files change, the release's SHA-256 checksum, the release signature (<?= Cms::RELEASE_PUBLIC_KEY !== '' ? 'required' : 'releases are not signed yet' ?>), and automatic rollback. Major versions are never installed automatically, and beta versions are never installed automatically. Automatic installs run from the cron job.</p>
    <div><button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save settings</button></div>
  </form>
</section>

<dialog class="bk-dlg" id="upConfirm" aria-labelledby="upConfH">
  <form method="dialog" class="bk-dlg-form" id="upConfirmForm">
    <h2 id="upConfH">Update to <?= e((string) ($latest['version'] ?? '')) ?>?</h2>
    <div class="bk-dlg-body">
      <ol class="bk-list">
        <li>A full backup of the database, media, configuration and code is made and verified first.</li>
        <li>The package is downloaded from GitHub and checked against its SHA-256 checksum.</li>
        <li>Visitors see a maintenance page for the minute the files and the database change.</li>
        <li>If any step fails, the previous version and its data are restored automatically.</li>
      </ol>
      <p>Your content, uploads, settings and configuration are not replaced.</p>
      <label class="f-label"><span>Type <strong>UPDATE</strong> to confirm</span><input type="text" name="confirm" autocomplete="off" spellcheck="false" autocapitalize="characters"></label>
    </div>
    <p class="bk-dlg-err" role="alert"></p>
    <div class="bk-dlg-act"><button class="btn ghost" type="button" data-up-close>Cancel</button><button class="btn" type="submit" disabled data-up-submit><i class="fa-solid fa-download" aria-hidden="true"></i>Update now</button></div>
  </form>
</dialog>

<script id="upConfig" type="application/json"><?= json_encode([
    'api' => 'updates-api.php', 'version' => $latest['version'] ?? null, 'running' => $running !== null ? (int) $running['id'] : 0,
    'stages' => ['requirements', 'backup', 'download', 'verify', 'extract', 'maintenance', 'apply', 'migrate', 'verify_install', 'done'],
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
<script src="updates.js?v=<?= filemtime(__DIR__ . '/updates.js') ?>"></script>
<?php require __DIR__ . '/includes/foot.php'; ?>
