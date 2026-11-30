<?php

declare(strict_types=1);

/**
 * System → Backup & Restore (administrators only).
 * Dashboard, backup history (search / filter), create, import, verify, details, download, restore, delete, settings.
 * Every action goes through backups-api.php; this page renders the current state (and works as a plain list without JS).
 */
require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Backup\Archive;
use App\Backup\Catalog;
use App\Backup\Scheduler;
use App\Backup\Lock;
use App\Backup\Manager;
use App\Backup\Paths;
use App\Backup\Restore;
use App\Backup\Validator;
use App\Database;
use App\Settings;

Auth::requireRole('admin');
Paths::protect();
if (!Lock::active()) {
    Manager::recoverStale();                                  // a backup whose process died shows as failed, not "running"
}

$h = static fn (int $b): string => Validator::human($b);
$stats = Manager::stats();
$lockState = Lock::state();
$stale = Lock::stale() && ($lockState['kind'] ?? '') === 'restore';

// ---- history filters (GET, so the list is linkable and works without JavaScript)
$q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 80);
$fType = isset(Manager::TYPES[$_GET['type'] ?? '']) ? (string) $_GET['type'] : '';
$fStatus = in_array($_GET['status'] ?? '', ['completed', 'failed', 'running', 'unverified'], true) ? (string) $_GET['status'] : '';
$fScope = isset(Catalog::PRESETS[$_GET['scope'] ?? '']) || ($_GET['scope'] ?? '') === 'custom' ? (string) $_GET['scope'] : '';
$where = ['1=1'];
$args = [];
if ($q !== '') { $where[] = '(name LIKE :q OR CAST(id AS CHAR) = :qi)'; $args[':q'] = '%' . addcslashes($q, '%_\\') . '%'; $args[':qi'] = ltrim($q, '#'); }
if ($fType !== '') { $where[] = 'type = :t'; $args[':t'] = $fType; }
if ($fStatus === 'running') { $where[] = "status IN ('queued','running')"; }
elseif ($fStatus === 'unverified') { $where[] = "status = 'completed' AND verify_status <> 'ok'"; }
elseif ($fStatus !== '') { $where[] = 'status = :s'; $args[':s'] = $fStatus; }
if ($fScope !== '' && $fScope !== 'custom') { $where[] = 'scope = :sc'; $args[':sc'] = implode(',', Catalog::PRESETS[$fScope][1]); }
elseif ($fScope === 'custom') { $where[] = 'scope NOT IN (' . implode(',', array_map(static fn ($p) => Database::pdo()->quote(implode(',', $p[1])), Catalog::PRESETS)) . ')'; }
$total = (int) Database::scalar('SELECT COUNT(*) FROM backups WHERE ' . implode(' AND ', $where), $args);
$rows = Database::select('SELECT * FROM backups WHERE ' . implode(' AND ', $where) . ' ORDER BY created_at DESC, id DESC LIMIT 100', $args);
$restores = Database::select('SELECT r.*, u.name AS by_name FROM backup_restores r LEFT JOIN users u ON u.id = r.created_by ORDER BY r.id DESC LIMIT 10');
$users = [];
foreach (Database::select('SELECT id, name FROM users') as $u) { $users[(int) $u['id']] = (string) $u['name']; }

$last = $stats['last'];
$lastOk = Database::selectOne("SELECT * FROM backups WHERE status = 'completed' AND verify_status = 'ok' ORDER BY created_at DESC, id DESC LIMIT 1");
$lastFailed = Database::selectOne("SELECT * FROM backups WHERE status = 'failed' ORDER BY id DESC LIMIT 1");
$cronLast = (string) (Settings::raw('seo_cron_last') ?? '');
$schedule = (string) Settings::get('backup_schedule', 'off');
$sc = Scheduler::config();
$next = $stats['next'];
$secretsPolicy = Settings::get('backup_secrets', 'withhold') === 'include' ? 'include' : 'withhold';
$keep = (int) (Settings::get('backup_keep', '7') ?: 7);
$beforeUpdate = Settings::get('backup_before_update', '1') === '1';
$postMax = (static function (): int {
    $v = trim((string) ini_get('post_max_size'));
    $n = (int) $v;
    return match (strtolower(substr($v, -1))) { 'g' => $n << 30, 'm' => $n << 20, 'k' => $n << 10, default => $n };
})();
$chunk = max(262144, min(4194304, (int) ($postMax > 0 ? $postMax / 2 : 4194304)));

$statusPill = static function (array $b): string {
    return match (true) {
        in_array($b['status'], ['queued', 'running'], true) => '<span class="pill p-pend">Running</span>',
        $b['status'] === 'failed' => '<span class="pill p-rej">Failed</span>',
        $b['verify_status'] === 'ok' => '<span class="pill p-pub">Verified</span>',
        $b['verify_status'] === 'failed' => '<span class="pill p-rej">Damaged</span>',
        default => '<span class="pill p-draft">Not verified</span>',
    };
};
$when = static fn (?string $d): string => $d ? date('M j, Y H:i', strtotime($d)) : '—';

$adminTitle = 'Backup & Restore';
$adminActive = 'backups';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1><?= e($adminTitle) ?></h1><p>Full backups of the database, uploaded media, website defaults and application files. Every backup is verified before it is listed; a restore first saves the current site, puts back exactly what the backup holds and rolls back on any failure.</p></div>
  <div class="page-actions">
    <button class="btn ghost" type="button" data-bk-open="bkImport"><i class="fa-solid fa-file-import" aria-hidden="true"></i>Import backup ZIP</button>
    <button class="btn" type="button" data-bk-open="bkCreate"><i class="fa-solid fa-box-archive" aria-hidden="true"></i>Create backup</button>
  </div>
</div>

<div id="bkAlerts" class="bk-alerts">
<?php if ($stale): ?>
  <div class="alert alert-danger" role="alert"><div><strong>A restore was interrupted.</strong> The site is in maintenance mode until it is rolled back to its state before the restore.
    <div class="bk-alert-act"><button class="btn sm" type="button" data-bk-recover><i class="fa-solid fa-rotate-left" aria-hidden="true"></i>Roll back now</button></div></div></div>
<?php elseif (Lock::maintenance()): ?>
  <div class="alert alert-warning" role="status">A restore is replacing the database and files. The public site answers “temporarily unavailable” until it finishes.</div>
<?php endif; ?>
<?php if ($lastFailed !== null && ($last === null || strtotime((string) $lastFailed['created_at']) > strtotime((string) $last['created_at']))): ?>
  <div class="alert alert-warning" role="status">The latest backup attempt (#<?= (int) $lastFailed['id'] ?>, <?= e($when($lastFailed['created_at'])) ?>) failed: <?= e((string) $lastFailed['error']) ?></div>
<?php endif; ?>
<?php if ($schedule !== 'off' && ($cronLast === '' || strtotime($cronLast) < time() - 3600)): ?>
  <div class="alert alert-warning" role="status">Automatic backups are on, but the cron job has not run <?= $cronLast === '' ? 'yet' : 'since ' . e($when($cronLast)) ?>. Scheduled backups only run from the cron job: <a href="hosting.php#cron">set it up in Hosting &amp; Server</a>.</div>
<?php endif; ?>
</div>

<div class="stats bk-stats" aria-label="Backup overview">
  <div class="stat"><span class="lbl">Total backups</span><span class="num"><?= number_format($stats['count']) ?></span><span class="chg"><?= e($h($stats['archive_bytes'])) ?> stored<?= $stats['storage_cap'] > 0 ? ' of ' . e($h($stats['storage_cap'])) : '' ?></span></div>
  <div class="stat"><span class="lbl">Next automatic backup</span><span class="num bk-num-sm"><?= $next !== null ? e(date('M j, H:i', $next)) : 'Off' ?></span><span class="chg"><?= $next !== null ? e(Scheduler::KINDS[$sc['kind']] . ' · ' . ($sc['scope'] === 'database' ? 'database only' : 'full website')) : 'No schedule' ?></span></div>
  <div class="stat"><span class="lbl">Failures (30 days)</span><span class="num<?= $stats['failures_30d'] > 0 ? ' bk-bad' : '' ?>"><?= number_format($stats['failures_30d']) ?></span><span class="chg">backups and restores</span></div>
  <div class="stat"><span class="lbl">Last successful backup</span><span class="num bk-num-sm"><?= $lastOk ? e($when($lastOk['created_at'])) : 'None yet' ?></span><span class="chg"><?= $lastOk ? e($h((int) $lastOk['bytes'])) . ' · ' . e(Manager::TYPES[$lastOk['type']] ?? $lastOk['type']) : 'Create one before making big changes' ?></span></div>
  <div class="stat"><span class="lbl">Database size</span><span class="num"><?= e($h($stats['db_bytes'])) ?></span><span class="chg"><?= count(App\Backup\Catalog::tables()) ?> tables</span></div>
  <div class="stat"><span class="lbl">Media storage</span><span class="num"><?= e($h($stats['files_bytes'])) ?></span><span class="chg">uploads and media trash</span></div>
  <div class="stat"><span class="lbl">Free disk space</span><span class="num"><?= $stats['free'] !== null ? e($h($stats['free'])) : 'Unknown' ?></span><span class="chg"><?= $stats['free'] !== null && $stats['free'] < ($stats['db_bytes'] + $stats['files_bytes']) * 3 ? '<span class="bk-warn">may be too little for a backup</span>' : 'on the backup disk' ?></span></div>
  <div class="stat"><span class="lbl">Backup status</span><span class="num bk-num-sm" id="bkState"><?= $stale ? 'Needs recovery' : (Lock::active() ? 'Running' : 'Idle') ?></span><span class="chg"><?= $schedule === 'off' ? 'Automatic backups off' : 'Automatic: ' . e($schedule) . ', keep ' . $keep ?></span></div>
</div>

<section class="panel bk-progress" id="bkProgress" hidden aria-labelledby="bkProgH">
  <div class="panel-head"><h2 class="panel-title" id="bkProgH">Working…</h2></div>
  <div class="panel-body">
    <progress id="bkBar" max="100" value="0" aria-labelledby="bkProgH"></progress>
    <p class="bk-msg" id="bkMsg" role="status" aria-live="polite"></p>
    <ol class="bk-steps" id="bkSteps"></ol>
    <p class="hint">Keep this page open. If the browser is closed the job continues on the server; reload the page to see its result.</p>
  </div>
</section>

<section class="panel" aria-labelledby="bkHistH">
  <div class="panel-head"><h2 class="panel-title" id="bkHistH">Backup history</h2><span class="hint"><?= number_format($total) ?> <?= $total === 1 ? 'backup' : 'backups' ?><?= $total > 100 ? ', newest 100 shown' : '' ?></span></div>
  <form method="get" class="filters bk-filters" action="backups.php" role="search" aria-label="Filter backups">
    <label class="sr-only" for="bkQ">Search</label><input id="bkQ" type="search" name="q" value="<?= e($q) ?>" placeholder="Search by name or #id">
    <label class="sr-only" for="bkT">Type</label><select id="bkT" name="type" data-autosubmit-field><option value="">All types</option><?php foreach (Manager::TYPES as $k => $l): ?><option value="<?= e($k) ?>"<?= $fType === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
    <label class="sr-only" for="bkS">Status</label><select id="bkS" name="status" data-autosubmit-field><option value="">All statuses</option><?php foreach (['completed' => 'Completed', 'unverified' => 'Not verified', 'failed' => 'Failed', 'running' => 'Running'] as $k => $l): ?><option value="<?= $k ?>"<?= $fStatus === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
    <label class="sr-only" for="bkSc">Contents</label><select id="bkSc" name="scope" data-autosubmit-field><option value="">All contents</option><?php foreach (['full' => 'Full backups', 'database' => 'Database backups', 'files' => 'Files backups', 'custom' => 'Custom backups'] as $k => $l): ?><option value="<?= e($k) ?>"<?= $fScope === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
    <button class="btn ghost sm" type="submit">Search</button>
    <?php if ($q !== '' || $fType !== '' || $fStatus !== '' || $fScope !== ''): ?><a class="btn ghost sm" href="backups.php">Clear</a><?php endif; ?>
  </form>
  <?php if ($rows === []): ?>
  <div class="empty"><p><?= $total === 0 && $q === '' && $fType === '' && $fStatus === '' ? 'No backups yet. Create the first full backup now.' : 'No backups match these filters.' ?></p></div>
  <?php else: ?>
  <div class="tbl-wrap"><table class="tbl-cards bk-tbl" data-nosort aria-label="Backups"><thead><tr><th scope="col">Backup</th><th scope="col">Type</th><th scope="col">Contents</th><th scope="col">Created</th><th scope="col">Size</th><th scope="col">Status</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead><tbody>
  <?php foreach ($rows as $b): $done = $b['status'] === 'completed'; $why = Manager::protectedReason($b);
      $bm = json_decode((string) ($b['manifest'] ?? ''), true) ?: [];
      $site = Manager::websiteView($bm); $creator = Manager::creatorView($bm); $bp = Manager::parts($b); ?>
    <tr data-id="<?= (int) $b['id'] ?>" data-name="<?= e((string) $b['name']) ?>" data-enc="<?= (int) $b['encrypted'] ?>">
      <td class="cell-main"><span class="bk-name"><?php if ($site['favicon_data'] !== ''): ?><img class="bk-fav" src="<?= e($site['favicon_data']) ?>" alt="" width="20" height="20"><?php endif; ?><?= e((string) $b['name']) ?></span><?php if ($done && $site['name'] !== ''): ?><small class="bk-sub"><?= e($site['name']) ?><?= $site['domain'] !== '' ? ' · ' . e($site['domain']) : '' ?></small><?php endif; ?><small class="bk-sub">#<?= (int) $b['id'] ?><?php if ((int) $b['encrypted'] === 1): ?> · <i class="fa-solid fa-lock" aria-hidden="true"></i> Encrypted<?php endif; ?><?php if ($done): ?> · <?= number_format((int) $b['files_count']) ?> files, <?= (int) $b['tables_count'] ?> tables<?php endif; ?><?php if ($why !== '' && $done): ?> · <i class="fa-solid fa-shield-halved" aria-hidden="true"></i> Protected<?php endif; ?></small>
        <?php if ($b['status'] === 'failed' && $b['error']): ?><small class="bk-err"><?= e((string) $b['error']) ?></small><?php endif; ?></td>
      <td data-label="Type"><?= e(Manager::TYPES[$b['type']] ?? (string) $b['type']) ?></td>
      <td data-label="Contents"><span class="bk-scope bk-scope-<?= e(Catalog::scopeName($bp)) ?>"><?= e(Catalog::scopeLabel($bp)) ?></span>
        <?php if ($done): ?><span class="bk-chips" aria-label="Parts"><?php foreach (['database' => 'Database', 'uploads' => 'Media', 'application' => 'Application'] as $pk => $pl): $in = in_array($pk, $bp, true); ?><span class="bk-chip<?= $in ? ' is-in' : '' ?>"><i class="fa-solid <?= $in ? 'fa-check' : 'fa-minus' ?>" aria-hidden="true"></i><?= $pl ?><span class="sr-only"><?= $in ? ' included' : ' not included' ?></span></span><?php endforeach; ?></span>
        <small class="bk-sub">DB <?= e($h((int) $b['db_bytes'])) ?> · files <?= e($h((int) $b['files_bytes'])) ?></small><?php endif; ?></td>
      <td data-label="Created"><span><?= e($when($b['created_at'])) ?><?php if (!empty($b['created_by']) && isset($users[(int) $b['created_by']])): ?><small class="bk-sub"><?= e($users[(int) $b['created_by']]) ?></small><?php elseif ($creator['name'] !== ''): ?><small class="bk-sub"><?= e($creator['name']) ?></small><?php endif; ?></span></td>
      <td data-label="Size"><?= $done ? e($h((int) $b['bytes'])) : '—' ?></td>
      <td data-label="Status"><?= $statusPill($b) ?></td>
      <td class="bk-acts"><div class="row-act">
        <?php if ($done): ?>
        <button type="button" data-bk="details" title="Details"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><span class="sr-only">Details</span></button>
        <a href="backups-api.php?action=download&amp;id=<?= (int) $b['id'] ?>" download title="Download"><i class="fa-solid fa-download" aria-hidden="true"></i><span class="sr-only">Download</span></a>
        <button type="button" data-bk="verify" title="Verify integrity"><i class="fa-solid fa-shield-halved" aria-hidden="true"></i><span class="sr-only">Verify</span></button>
        <button type="button" data-bk="restore" title="Restore"><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i><span class="sr-only">Restore</span></button>
        <?php endif; ?>
        <?php if (!in_array($b['status'], ['queued', 'running'], true)): ?>
        <button class="del" type="button" data-bk="delete"<?= $why !== '' ? ' disabled title="Cannot be deleted: ' . e($why) . '"' : ' title="Delete"' ?>><i class="fa-solid fa-trash" aria-hidden="true"></i><span class="sr-only">Delete</span></button>
        <?php endif; ?>
      </div><?php if ($why !== '' && $done): ?><small class="bk-sub bk-why">Kept: <?= e($why) ?></small><?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
</section>

<div class="grid2 bk-lower">
<section class="panel" aria-labelledby="bkSetH">
  <div class="panel-head"><h2 class="panel-title" id="bkSetH">Automatic backups</h2></div>
  <form class="panel-body form-stack" id="bkSettings">
    <div class="bk-grid">
      <label class="f-label">Schedule<select name="schedule" data-bk-sched><?php foreach (Scheduler::KINDS as $k => $l): ?><option value="<?= $k ?>"<?= $sc['kind'] === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
      <label class="f-label" data-bk-when="daily weekly monthly custom">Time<input type="time" name="time" value="<?= e($sc['time']) ?>" step="60" required></label>
      <label class="f-label" data-bk-when="weekly">Day<select name="weekday"><?php foreach (Scheduler::WEEKDAYS as $i => $d): ?><option value="<?= $i ?>"<?= $sc['weekday'] === $i ? ' selected' : '' ?>><?= e($d) ?></option><?php endforeach; ?></select></label>
      <label class="f-label" data-bk-when="monthly">Day of the month<input type="number" name="monthday" min="1" max="28" value="<?= (int) $sc['monthday'] ?>" inputmode="numeric"></label>
      <label class="f-label" data-bk-when="custom">Every (hours)<input type="number" name="every_hours" min="1" max="168" value="<?= (int) $sc['every'] ?>" inputmode="numeric"></label>
      <label class="f-label" data-bk-when="daily weekly monthly custom">Contents<select name="scope"><option value="full"<?= $sc['scope'] === 'full' ? ' selected' : '' ?>>Full website</option><option value="database"<?= $sc['scope'] === 'database' ? ' selected' : '' ?>>Database only</option></select></label>
    </div>
    <p class="hint">Time zone: <?= e(date_default_timezone_get()) ?>. Next run: <strong id="bkNext"><?= $next !== null ? e(date('D, M j, Y, H:i', $next)) : 'none' ?></strong>.</p>
    <div class="bk-grid">
      <label class="f-label">Keep the latest automatic backups<input type="number" name="keep" min="1" max="100" value="<?= $keep ?>" inputmode="numeric"></label>
      <label class="f-label">Remove automatic backups older than (days, 0 = never)<input type="number" name="max_age_days" min="0" max="3650" value="<?= (int) (Settings::get('backup_max_age_days', '0') ?: 0) ?>" inputmode="numeric"></label>
      <label class="f-label">Storage limit for all backups (GB, 0 = none)<input type="number" name="max_storage_gb" min="0" max="100000" value="<?= (int) (Settings::get('backup_max_storage_gb', '0') ?: 0) ?>" inputmode="numeric"></label>
      <label class="f-label">Notify administrators<select name="notify"><?php $nt = (string) Settings::get('backup_notify', 'failures'); foreach (['failures' => 'About failures and low storage', 'all' => 'About every automatic backup', 'off' => 'Never'] as $k => $l): ?><option value="<?= $k ?>"<?= $nt === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
    </div>
    <fieldset class="bk-fs"><legend>Credentials in unencrypted backups</legend>
      <label class="check"><input type="radio" name="secrets" value="withhold"<?= $secretsPolicy === 'withhold' ? ' checked' : '' ?>> Leave them out (recommended): API keys, tokens and private keys are empty in the archive; a restore keeps this server's values</label>
      <label class="check"><input type="radio" name="secrets" value="include"<?= $secretsPolicy === 'include' ? ' checked' : '' ?>> Include them (anyone with the file can read them)</label>
      <p class="hint">Encrypted backups always contain them, protected by the password.</p>
    </fieldset>
    <label class="check"><input type="checkbox" name="before_update" value="1"<?= $beforeUpdate ? ' checked' : '' ?>> Back up before the CMS updates its database</label>
    <p class="hint">Automatic backups run from the server's cron job (<code>* * * * * <?= e(App\Hosting::cronCommand()) ?></code>; see <a href="hosting.php#cron">Hosting &amp; Server</a>), not from the browser, and are not encrypted. Retention removes only automatic backups (scheduled, before updates, before restores); manual and imported backups, the latest verified full backup and the only verified backup are never removed automatically.</p>
    <div class="form-actions"><button class="btn" type="submit">Save settings</button><span class="hint" id="bkSetMsg" role="status"></span></div>
  </form>
</section>

<section class="panel" aria-labelledby="bkRestH">
  <div class="panel-head"><h2 class="panel-title" id="bkRestH">Recent restores</h2></div>
  <?php if ($restores === []): ?><div class="empty"><p>No restores yet.</p></div><?php else: ?>
  <ul class="list-r bk-rlist"><?php foreach ($restores as $r): ?>
    <li><span class="tx"><?= e((string) $r['backup_name']) ?><small><?= e($when($r['created_at'])) ?><?= $r['by_name'] ? ' · ' . e((string) $r['by_name']) : '' ?><?= $r['snapshot_id'] ? ' · recovery snapshot #' . (int) $r['snapshot_id'] : '' ?><?= $r['error'] ? ' · ' . e((string) $r['error']) : '' ?></small></span>
      <span class="pill <?= ['completed' => 'p-pub', 'rolled_back' => 'p-pend', 'failed' => 'p-rej'][$r['status']] ?? 'p-draft' ?>"><?= e(['completed' => 'Completed', 'rolled_back' => 'Rolled back', 'failed' => 'Failed', 'running' => 'Running', 'queued' => 'Waiting'][$r['status']] ?? (string) $r['status']) ?></span></li>
  <?php endforeach; ?></ul><?php endif; ?>
</section>
</div>

<!-- ---------------------------------------------------------------- dialogs -->
<dialog class="bk-dlg" id="bkCreate" aria-labelledby="bkCreateH">
  <form method="dialog" class="bk-dlg-box" data-bk-form="create">
    <h2 class="bk-dlg-h" id="bkCreateH">Create backup</h2>
    <fieldset class="bk-fs"><legend>What to back up</legend>
      <div class="bk-presets">
        <label class="bk-preset"><input type="radio" name="preset" value="full" checked><span><b>Full website</b><small>Database (<?= e($h($stats['db_bytes'])) ?>), uploaded media and Media Trash (<?= e($h($stats['files_bytes'])) ?>), website defaults, application files (code, templates, styles)</small></span></label>
        <label class="bk-preset"><input type="radio" name="preset" value="database"><span><b>Database only</b><small>Articles, users, settings and every other table (<?= e($h($stats['db_bytes'])) ?>)</small></span></label>
        <label class="bk-preset"><input type="radio" name="preset" value="files"><span><b>Files only</b><small>Uploaded media, Media Trash (<?= e($h($stats['files_bytes'])) ?>) and application files</small></span></label>
        <label class="bk-preset"><input type="radio" name="preset" value="custom"><span><b>Custom</b><small>Choose the parts</small></span></label>
      </div>
      <div class="bk-parts" data-bk-custom hidden>
        <?php foreach (Catalog::PARTS as $k => [$l]): ?><label class="check"><input type="checkbox" name="parts[]" value="<?= e($k) ?>" checked> <?= e($l) ?></label><?php endforeach; ?>
      </div>
    </fieldset>
    <p class="hint">Never included: database credentials (<code>config/config.php</code>), <code>storage/</code> (caches, sessions, logs, the ffmpeg binary, other backups), version control and development tools. Application files are restored only from backups made by this installation. <?= $secretsPolicy === 'withhold' ? 'API keys and private keys are left out unless the backup is encrypted.' : 'API keys and private keys are included.' ?></p>
    <label class="f-label">Name <span class="hint">(optional)</span><input type="text" name="name" maxlength="120" autocomplete="off" placeholder="Manual backup <?= e(date('Y-m-d H:i')) ?>"></label>
    <label class="check"><input type="checkbox" name="encrypt" value="1" data-bk-toggle="bkEnc"> Encrypt with a password (AES-256)</label>
    <div class="form-stack" id="bkEnc" hidden>
      <label class="f-label">Password<input type="password" name="password" minlength="<?= Archive::MIN_PASSWORD ?>" autocomplete="new-password"></label>
      <label class="f-label">Repeat the password<input type="password" name="password2" minlength="<?= Archive::MIN_PASSWORD ?>" autocomplete="new-password"></label>
      <p class="hint">At least <?= Archive::MIN_PASSWORD ?> characters. The password is not stored anywhere: without it the backup can never be restored.</p>
    </div>
    <p class="bk-dlg-err" role="alert"></p>
    <div class="bk-dlg-act"><button class="btn ghost" type="button" data-bk-close>Cancel</button><button class="btn" type="submit"><i class="fa-solid fa-box-archive" aria-hidden="true"></i>Create backup</button></div>
  </form>
</dialog>

<dialog class="bk-dlg" id="bkImport" aria-labelledby="bkImportH">
  <form method="dialog" class="bk-dlg-box" data-bk-form="import">
    <h2 class="bk-dlg-h" id="bkImportH">Import backup ZIP</h2>
    <p class="hint">A backup downloaded from this or another Ridhu CMS site. It is checked completely (structure, manifest, version, every checksum, unsafe files) before it is added to the history. Importing does not change the site; restoring is a separate step.</p>
    <div class="bk-drop" data-bk-drop tabindex="-1">
      <i class="fa-solid fa-file-zipper" aria-hidden="true"></i>
      <p><strong>Drop a backup ZIP here</strong> or choose it below</p>
      <label class="f-label">Backup file<input type="file" name="file" accept=".zip,application/zip" required></label>
      <p class="hint">Up to <?= e($h((int) (Settings::get('backup_max_unpacked_gb', '50') ?: 50) * 1073741824)) ?>. Sent in parts of <?= e($h($chunk)) ?>, so PHP's upload limit (<?= e((string) ini_get('upload_max_filesize')) ?>) does not apply; an interrupted upload continues where it stopped.</p>
    </div>
    <label class="f-label">Password <span class="hint">(encrypted backups)</span><input type="password" name="password" autocomplete="off"></label>
    <div class="bk-upbox" hidden>
      <progress class="bk-up" max="100" value="0"></progress>
      <p class="bk-up-t" role="status" aria-live="polite"></p>
    </div>
    <p class="bk-dlg-err" role="alert"></p>
    <div class="bk-sum" hidden></div>
    <div class="bk-dlg-act"><button class="btn ghost" type="button" data-bk-close>Close</button><button class="btn" type="submit" data-bk-submit><i class="fa-solid fa-file-import" aria-hidden="true"></i>Upload and check</button></div>
  </form>
</dialog>

<dialog class="bk-dlg" id="bkPass" aria-labelledby="bkPassH">
  <form method="dialog" class="bk-dlg-box" data-bk-form="password">
    <h2 class="bk-dlg-h" id="bkPassH">Backup password</h2>
    <p class="hint">This backup is encrypted. Enter the password it was created with.</p>
    <label class="f-label">Password<input type="password" name="password" required autocomplete="off"></label>
    <p class="bk-dlg-err" role="alert"></p>
    <div class="bk-dlg-act"><button class="btn ghost" type="button" data-bk-close>Cancel</button><button class="btn" type="submit">Continue</button></div>
  </form>
</dialog>

<dialog class="bk-dlg bk-dlg-wide" id="bkDetails" aria-labelledby="bkDetailsH">
  <div class="bk-dlg-box">
    <h2 class="bk-dlg-h" id="bkDetailsH">Backup details</h2>
    <div class="bk-details"></div>
    <div class="bk-dlg-act"><button class="btn ghost" type="button" data-bk-close>Close</button></div>
  </div>
</dialog>

<dialog class="bk-dlg bk-dlg-wide" id="bkRestore" aria-labelledby="bkRestoreH">
  <form method="dialog" class="bk-dlg-box" data-bk-form="restore">
    <h2 class="bk-dlg-h" id="bkRestoreH">Restore backup</h2>
    <div class="bk-sum"></div>
    <fieldset class="bk-fs bk-ropts" hidden><legend>What to restore</legend>
      <div class="bk-rparts"></div>
      <label class="check bk-keepenv" hidden><input type="checkbox" name="keep_env" value="1" checked> Keep this server's address settings and credentials (recommended when moving a site)</label>
    </fieldset>
    <div class="bk-confirm" hidden>
      <div class="alert alert-warning"><div>Restoring replaces <span class="bk-what">all articles, pages, users, settings and uploaded media</span> with the content of this backup. A recovery snapshot of the current site is created first; if any step fails the site is put back exactly as it is now. The public site is unavailable for a short moment while the data is swapped. You may have to sign in again afterwards.</div></div>
      <label class="f-label"><span>Type <strong>RESTORE</strong> to confirm</span><input type="text" name="confirm" autocomplete="off" spellcheck="false" autocapitalize="characters"></label>
    </div>
    <p class="bk-dlg-err" role="alert"></p>
    <div class="bk-dlg-act"><button class="btn ghost" type="button" data-bk-close>Cancel</button><button class="btn danger" type="submit" disabled data-bk-submit><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i>Restore this backup</button></div>
  </form>
</dialog>

<script id="bkConfig" type="application/json"><?= json_encode([
    'api' => 'backups-api.php', 'chunk' => $chunk, 'minPassword' => Archive::MIN_PASSWORD,
    'backupStages' => array_values(array_diff_key(Manager::STAGES, array_flip(['queued', 'failed']))),
    'backupKeys' => array_values(array_diff(array_keys(Manager::STAGES), ['queued', 'failed'])),
    'restoreStages' => array_values(array_intersect_key(Restore::STAGES, array_flip(['preflight', 'snapshot', 'staging', 'restore', 'verify', 'done']))),
    'restoreKeys' => ['preflight', 'snapshot', 'staging', 'restore', 'verify', 'done'],
    'running' => Lock::active(),
    'parts' => array_map(static fn ($p) => $p[0], Catalog::PARTS),
    'checks' => Manager::CHECKS,
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
<script src="backups.js?v=<?= filemtime(__DIR__ . '/backups.js') ?>"></script>
<?php require __DIR__ . '/includes/foot.php'; ?>
