<?php

declare(strict_types=1);

/**
 * JSON endpoint of Backup & Restore (administrators only). Every action is POST with the CSRF token in X-CSRF,
 * except "download" (GET, streams the archive). Long jobs (create, verify, restore) run inside the request: the
 * session is released first so the page can poll "status" at the same time.
 *
 *   status                         running job, lock and maintenance state, the latest restore
 *   create     name, password, preset (full|database|files|custom), parts[]   build a backup (password = optional AES-256)
 *   verify     id, password, test_restore   independent verification (report per check; test restore into isolated tables)
 *   delete     id                  delete a backup (refused for protected ones)
 *   details    id                  manifest summary of a backup
 *   preflight  id, password        every restore check, without changing anything (the summary shown before restoring)
 *   restore    id, password, confirm="RESTORE", parts[], keep_env   staged restore with rollback (after a passed preflight)
 *   upload-start  name, size       begin a chunked import upload
 *   upload-chunk  ?token&offset    raw body: the next part of the file
 *   upload-finish token, password  validate the archive; if it passes, add it to the history as "imported"
 *   upload-status token            bytes the server already has (resume after an interruption or a reload)
 *   upload-cancel token
 *   recover                        roll back an interrupted restore, discard interrupted backups
 *   settings   schedule, time, weekday, monthday, every_hours, scope, keep, max_age_days, max_storage_gb, notify, secrets, before_update
 *   download   GET ?id             the archive, under a readable file name
 */
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Auth;
use App\Backup\BackupException;
use App\Backup\Catalog;
use App\Backup\Lock;
use App\Backup\Manager;
use App\Backup\Paths;
use App\Backup\Restore;
use App\Backup\Validator;
use App\Database;
use App\Settings;

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
$out = static function (array $d, int $code = 200): never {
    if (!headers_sent()) {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
// Authentication first, in JSON: nothing about backups (not even whether one exists) is shown to anyone else.
if (!Auth::check()) {
    $out(['ok' => false, 'error' => 'Your session has ended. Please sign in again.', 'auth' => false], 401);
}
if (!Auth::isAdmin()) {
    $out(['ok' => false, 'error' => 'Only administrators can use Backup & Restore.'], 403);
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string) ($_POST['action'] ?? ($_GET['action'] ?? ''));
$uid = Auth::id();

// ---------------------------------------------------------------- download (GET)
if ($action === 'download' && $method === 'GET') {
    $b = Manager::find((int) ($_GET['id'] ?? 0));
    if ($b === null || $b['status'] !== 'completed' || $b['file'] === null) {
        $out(['ok' => false, 'error' => 'Backup not found.'], 404);
    }
    $path = Paths::archive((string) $b['file']);
    if (!is_file($path)) {
        $out(['ok' => false, 'error' => 'The archive file is missing.'], 404);
    }
    $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(site_name())), '-') ?: 'site';
    $name = Manager::downloadName($b);   // ridhu-full-backup-2026-11-20-143000.zip
    App\SeoLog::add('info', 'backup', 'Backup #' . (int) $b['id'] . ' downloaded', ['by' => $uid]);
    session_write_close();
    @set_time_limit(0);
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: application/zip');
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('X-Content-Type-Options: nosniff');
    $h = fopen($path, 'rb');
    while ($h !== false && !feof($h)) {
        echo fread($h, 1048576);
        flush();
        if (connection_aborted()) { break; }
    }
    if ($h !== false) { fclose($h); }
    exit;
}

if ($method !== 'POST') {
    $out(['ok' => false, 'error' => 'POST required.'], 405);
}
if (!csrf_verify((string) ($_SERVER['HTTP_X_CSRF'] ?? ($_POST['_csrf'] ?? '')))) {
    $out(['ok' => false, 'error' => 'Security check failed. Reload the page.'], 419);
}
$password = static function (): ?string {
    $p = (string) ($_POST['password'] ?? '');
    return $p === '' ? null : $p;
};
$row = static function (array $b): array {
    $why = Manager::protectedReason($b);
    return ['id' => (int) $b['id'], 'name' => (string) $b['name'], 'type' => (string) $b['type'], 'status' => (string) $b['status'],
        'stage' => (string) $b['stage'], 'stage_label' => Manager::STAGES[$b['stage']] ?? (string) $b['stage'], 'progress' => (int) $b['progress'],
        'message' => (string) ($b['message'] ?? ''), 'error' => (string) ($b['error'] ?? ''), 'bytes' => (int) $b['bytes'],
        'encrypted' => (int) $b['encrypted'] === 1, 'verify_status' => (string) $b['verify_status'], 'created_at' => (string) $b['created_at'],
        'protected' => $why, 'parts' => Manager::parts($b), 'scope' => Catalog::scopeName(Manager::parts($b)), 'scope_label' => Catalog::scopeLabel(Manager::parts($b)),
        'db_bytes' => (int) $b['db_bytes'], 'files_bytes' => (int) $b['files_bytes'], 'file_name' => $b['status'] === 'completed' ? Manager::downloadName($b) : '',
        'report' => json_decode((string) ($b['verify_report'] ?? ''), true)];
};
$restoreRow = static function (?array $r): ?array {
    if ($r === null) {
        return null;
    }
    return ['id' => (int) $r['id'], 'backup_id' => (int) $r['backup_id'], 'backup_name' => (string) $r['backup_name'], 'status' => (string) $r['status'],
        'stage' => (string) $r['stage'], 'stage_label' => Restore::STAGES[$r['stage']] ?? (string) $r['stage'], 'progress' => (int) $r['progress'],
        'message' => (string) ($r['message'] ?? ''), 'error' => (string) ($r['error'] ?? ''), 'snapshot_id' => $r['snapshot_id'] !== null ? (int) $r['snapshot_id'] : null,
        'log' => (string) ($r['log'] ?? ''), 'created_at' => (string) $r['created_at'], 'failed_stage' => (string) ($r['failed_stage'] ?? ''),
        'options' => Restore::options($r), 'report' => json_decode((string) ($r['report'] ?? ''), true)];
};
/** Jobs below run long: release the session so "status" polls are not blocked by the session lock. */
$long = static function (): void {
    session_write_close();
    @set_time_limit(0);
    @ignore_user_abort(true);
};

try {
    switch ($action) {
        case 'status':
            $s = Lock::state();
            $running = Database::selectOne("SELECT * FROM backups WHERE status IN ('queued','running') ORDER BY id DESC LIMIT 1");
            $rid = (int) ($_POST['restore_id'] ?? 0);
            $rest = $rid > 0 ? Restore::find($rid) : Database::selectOne("SELECT * FROM backup_restores WHERE status IN ('queued','running') ORDER BY id DESC LIMIT 1");
            $out(['ok' => true, 'busy' => Lock::active(), 'kind' => $s['kind'] ?? null, 'maintenance' => Lock::maintenance(),
                  'stale' => Lock::stale(), 'backup' => $running !== null ? $row($running) : null, 'restore' => $restoreRow($rest)]);

        case 'create':
            $pw = $password();
            if ($pw !== null && $pw !== (string) ($_POST['password2'] ?? '')) {
                $out(['ok' => false, 'error' => 'The two passwords are different.'], 422);
            }
            if ($pw !== null && mb_strlen($pw) < App\Backup\Archive::MIN_PASSWORD) {
                $out(['ok' => false, 'error' => 'The password must have at least ' . App\Backup\Archive::MIN_PASSWORD . ' characters.'], 422);
            }
            if (Lock::active()) {
                $out(['ok' => false, 'error' => 'Another backup or restore is running. Wait until it has finished.'], 409);
            }
            $preset = (string) ($_POST['preset'] ?? 'full');
            $parts = isset(Catalog::PRESETS[$preset]) ? Catalog::PRESETS[$preset][1] : Catalog::normaliseParts((array) ($_POST['parts'] ?? []));
            if ($parts === []) {
                $out(['ok' => false, 'error' => 'Choose at least one part to back up.'], 422);
            }
            $id = Manager::create('manual', mb_substr(trim(strip_tags((string) ($_POST['name'] ?? ''))), 0, 120), $uid, $pw !== null, $parts);
            $long();
            $r = Manager::run($id, $pw);
            $b = Manager::find($id);
            $out(['ok' => $r['ok'], 'error' => $r['error'], 'backup' => $b !== null ? $row($b) : null], $r['ok'] ? 200 : 422);

        case 'verify':
            $id = (int) ($_POST['id'] ?? 0);
            $b = Manager::find($id);
            if ($b === null) { $out(['ok' => false, 'error' => 'Backup not found.'], 404); }
            if ((int) $b['encrypted'] === 1 && $password() === null) {
                $out(['ok' => false, 'error' => 'This backup is encrypted: enter its password to verify every checksum.', 'need_password' => true], 422);
            }
            $long();
            if (Lock::active()) {
                $out(['ok' => false, 'error' => 'A backup or restore is running. Verify when it has finished.'], 409);
            }
            $r = Manager::verify($id, $password(), ($_POST['test_restore'] ?? '1') !== '0');
            $out(['ok' => $r['ok'], 'errors' => array_slice($r['errors'], 0, 20), 'warnings' => array_slice($r['warnings'] ?? [], 0, 10),
                  'entries' => (int) ($r['entries'] ?? 0), 'report' => $r['report'] ?? null, 'labels' => Manager::CHECKS, 'backup' => ($b = Manager::find($id)) !== null ? $row($b) : null]);

        case 'delete':
            $r = Manager::delete((int) ($_POST['id'] ?? 0), $uid);
            $out($r, $r['ok'] ? 200 : 422);

        case 'details':
            $b = Manager::find((int) ($_POST['id'] ?? 0));
            if ($b === null) { $out(['ok' => false, 'error' => 'Backup not found.'], 404); }
            $m = json_decode((string) ($b['manifest'] ?? ''), true);
            $restores = Database::select('SELECT * FROM backup_restores WHERE backup_id = :id ORDER BY id DESC LIMIT 10', [':id' => $b['id']]);
            $out(['ok' => true, 'backup' => $row($b) + ['finished_at' => (string) ($b['finished_at'] ?? ''), 'verified_at' => (string) ($b['verified_at'] ?? ''),
                    'files_count' => (int) $b['files_count'], 'tables_count' => (int) $b['tables_count'], 'rows_count' => (int) $b['rows_count'],
                    'db_bytes' => (int) $b['db_bytes'], 'files_bytes' => (int) $b['files_bytes']],
                  'manifest' => is_array($m) ? [
                      'backup_id' => $m['backup_id'] ?? '', 'format_version' => $m['format_version'] ?? '', 'cms' => $m['cms'] ?? [], 'created_at' => $m['created_at'] ?? '',
                      'timezone' => $m['timezone'] ?? '', 'site' => $m['site'] ?? [], 'php' => $m['php'] ?? [],
                      'database' => array_intersect_key((array) ($m['database'] ?? []), array_flip(['engine', 'version', 'charset', 'dump_format', 'bytes', 'sha256', 'tables'])),
                      'components' => $m['components'] ?? [], 'files' => $m['files'] ?? [], 'encryption' => $m['encryption'] ?? [], 'integrity' => $m['integrity'] ?? [],
                      'excludes' => $m['excludes'] ?? [], 'scope' => $m['scope'] ?? ['label' => 'Full website'],
                      'website' => Manager::websiteView($m), 'created_by' => Manager::creatorView($m), 'contents' => Manager::contentsView($m),
                      'application' => ['included' => !empty($m['application']['included']), 'count' => (int) ($m['application']['count'] ?? 0), 'bytes' => (int) ($m['application']['bytes'] ?? 0),
                                        'trusted' => !empty($m['application']['included']) && App\Backup\Paths::signedHere($m)],
                      'secrets' => ['policy' => $m['secrets']['policy'] ?? 'included', 'count' => count((array) ($m['secrets']['keys'] ?? []))],
                  ] : null,
                  'labels' => Manager::CHECKS, 'report_labels' => ['components' => Restore::COMPONENT_LABELS, 'checks' => Restore::CHECK_LABELS],
                  'restores' => array_map($restoreRow, $restores)]);

        case 'preflight':
            $b = Manager::find((int) ($_POST['id'] ?? 0));
            if ($b === null || $b['status'] !== 'completed' || $b['file'] === null) { $out(['ok' => false, 'error' => 'Only a completed backup can be restored.'], 404); }
            if ((int) $b['encrypted'] === 1 && $password() === null) {
                $out(['ok' => false, 'error' => 'This backup is encrypted: enter its password.', 'need_password' => true], 422);
            }
            $long();
            $r = Validator::inspect(Paths::archive((string) $b['file']), $password(), true);
            $sum = Manager::summary($r);
            $sum['current'] = ['tables' => count(App\Backup\Catalog::tables()), 'db_bytes' => App\Backup\DatabaseDump::size(), 'files_bytes' => Manager::folderBytes(), 'site' => site_name()];
            if ($r['ok']) {
                session_start();
                $_SESSION['_bk_preflight'][(int) $b['id']] = time();
                session_write_close();
            }
            $out(['ok' => $r['ok'], 'summary' => $sum]);

        case 'restore':
            $id = (int) ($_POST['id'] ?? 0);
            if (trim((string) ($_POST['confirm'] ?? '')) !== 'RESTORE') {
                $out(['ok' => false, 'error' => 'Type RESTORE to confirm.'], 422);
            }
            if ((int) ($_SESSION['_bk_preflight'][$id] ?? 0) < time() - 1800) {
                $out(['ok' => false, 'error' => 'Run the restore checks first (they are valid for 30 minutes).'], 422);
            }
            if (Lock::active() || Lock::stale()) {
                $out(['ok' => false, 'error' => Lock::stale() ? 'An interrupted job must be recovered first.' : 'Another backup or restore is running.'], 409);
            }
            unset($_SESSION['_bk_preflight'][$id]);
            $want = isset($_POST['parts']) ? Catalog::normaliseParts((array) $_POST['parts']) : null;
            $keepEnv = isset($_POST['keep_env']) ? $_POST['keep_env'] === '1' : null;
            $rid = Restore::start($id, $uid, $want, $keepEnv);
            App\SeoLog::add('info', 'backup', 'Restore #' . $rid . ' of backup #' . $id . ' started (' . Catalog::scopeLabel($want ?? Manager::parts((array) Manager::find($id))) . ')', ['by' => $uid]);
            $long();
            $r = Restore::run($rid, $password());
            $out(['ok' => $r['ok'], 'error' => $r['error'], 'warnings' => $r['warnings'], 'rolled_back' => $r['rolled_back'], 'restore' => $restoreRow(Restore::find($rid)),
                  'report_labels' => ['components' => Restore::COMPONENT_LABELS, 'checks' => Restore::CHECK_LABELS]], $r['ok'] ? 200 : 422);

        case 'upload-start':
            $size = (int) ($_POST['size'] ?? 0);
            $max = (int) (Settings::get('backup_max_unpacked_gb', '50') ?: 50) * 1073741824;
            if ($size < 22 || $size > $max) {
                $out(['ok' => false, 'error' => $size < 22 ? 'The file is empty.' : 'The file is larger than the import limit (' . Validator::human($max) . ').'], 422);
            }
            if (!preg_match('/\.zip$/i', (string) ($_POST['name'] ?? ''))) {
                $out(['ok' => false, 'error' => 'Choose a .zip backup file.'], 422);
            }
            $free = Paths::free(Paths::dir('incoming'));
            if ($free !== null && $free < $size * 3) {
                $out(['ok' => false, 'error' => 'Not enough free disk space for this upload and its checks (' . Validator::human($size * 3) . ' needed, ' . Validator::human($free) . ' free).'], 422);
            }
            if (Lock::active()) {
                $out(['ok' => false, 'error' => 'A backup or restore is running. Import when it has finished.'], 409);
            }
            $token = bin2hex(random_bytes(16));
            if (@file_put_contents(Paths::dir('incoming') . '/' . $token . '.part', '') === false) {
                $out(['ok' => false, 'error' => 'The upload folder is not writable.'], 500);
            }
            $_SESSION['_bk_up'][$token] = ['size' => $size, 'name' => mb_substr(basename((string) $_POST['name']), 0, 100), 'at' => time()];
            $out(['ok' => true, 'token' => $token]);

        case 'upload-chunk':
            $token = (string) ($_GET['token'] ?? '');
            $up = $_SESSION['_bk_up'][$token] ?? null;
            if (!preg_match('/^[a-f0-9]{32}$/', $token) || !is_array($up)) {
                $out(['ok' => false, 'error' => 'Unknown upload.'], 404);
            }
            session_write_close();
            $file = Paths::dir('incoming') . '/' . $token . '.part';
            clearstatcache(true, $file);
            $have = is_file($file) ? (int) filesize($file) : -1;
            $offset = (int) ($_GET['offset'] ?? -1);
            if ($have < 0 || $offset !== $have) {
                $out(['ok' => false, 'error' => 'The upload is out of step; start it again.', 'have' => $have], 409);
            }
            $in = fopen('php://input', 'rb');
            $o = fopen($file, 'ab');
            $n = 0;
            while ($in !== false && $o !== false && !feof($in)) {
                $c = fread($in, 1048576);
                if ($c === false || $c === '') { break; }
                $n += strlen($c);
                if ($have + $n > $up['size']) { fclose($o); @unlink($file); $out(['ok' => false, 'error' => 'More data than the announced size.'], 422); }
                if (fwrite($o, $c) !== strlen($c)) { fclose($o); @unlink($file); $out(['ok' => false, 'error' => 'The disk is full: the upload stopped.'], 507); }
            }
            if ($o !== false) { fclose($o); }
            $out(['ok' => true, 'received' => $have + $n]);

        case 'upload-finish':
            $token = (string) ($_POST['token'] ?? '');
            $up = $_SESSION['_bk_up'][$token] ?? null;
            if (!preg_match('/^[a-f0-9]{32}$/', $token) || !is_array($up)) {
                $out(['ok' => false, 'error' => 'Unknown upload.'], 404);
            }
            unset($_SESSION['_bk_up'][$token]);
            $file = Paths::dir('incoming') . '/' . $token . '.part';
            clearstatcache(true, $file);
            if (!is_file($file) || (int) filesize($file) !== (int) $up['size']) {
                @unlink($file);
                $out(['ok' => false, 'error' => 'The upload is incomplete. Try again.'], 422);
            }
            $long();
            $r = Validator::inspect($file, $password(), true);
            $sum = Manager::summary($r);
            if (!$r['ok']) {
                @unlink($file);                                   // a rejected archive is never kept
                App\SeoLog::add('warning', 'backup', 'Import rejected (' . Validator::printable((string) $up['name']) . '): ' . implode(' ', array_slice($r['errors'], 0, 2)), ['by' => $uid]);
                $out(['ok' => false, 'error' => 'The archive did not pass the checks; nothing was imported.', 'summary' => $sum], 422);
            }
            try {
                $id = Manager::import($file, $r, '', $uid);
            } catch (App\Backup\BackupException $e) {
                @unlink($file);                                   // e.g. the same backup is already in the list
                $out(['ok' => false, 'error' => $e->getMessage(), 'summary' => $sum], 409);
            }
            $out(['ok' => true, 'id' => $id, 'summary' => $sum, 'backup' => $row((array) Manager::find($id))]);

        case 'upload-status':
            $token = (string) ($_POST['token'] ?? '');
            $up = $_SESSION['_bk_up'][$token] ?? null;
            $file = Paths::dir('incoming') . '/' . $token . '.part';
            if (!preg_match('/^[a-f0-9]{32}$/', $token) || !is_array($up) || !is_file($file)) {
                $out(['ok' => false, 'error' => 'That upload cannot be resumed; start it again.'], 404);
            }
            if ((int) $up['size'] !== (int) ($_POST['size'] ?? -1) || (string) $up['name'] !== mb_substr(basename((string) ($_POST['name'] ?? '')), 0, 100)) {
                $out(['ok' => false, 'error' => 'This is not the file of the interrupted upload.'], 409);
            }
            clearstatcache(true, $file);
            $out(['ok' => true, 'received' => (int) filesize($file), 'size' => (int) $up['size']]);

        case 'upload-cancel':
            $token = (string) ($_POST['token'] ?? '');
            if (preg_match('/^[a-f0-9]{32}$/', $token) && isset($_SESSION['_bk_up'][$token])) {
                unset($_SESSION['_bk_up'][$token]);
                @unlink(Paths::dir('incoming') . '/' . $token . '.part');
            }
            $out(['ok' => true]);

        case 'recover':
            $long();
            $r = Restore::recover();
            $n = Manager::recoverStale();
            $out(['ok' => $r['ok'], 'message' => $r['message'] . ($n > 0 ? ' ' . $n . ' interrupted backup(s) discarded.' : '')], $r['ok'] ? 200 : 500);

        case 'settings':
            $sch = (string) ($_POST['schedule'] ?? 'off');
            if (!isset(App\Backup\Scheduler::KINDS[$sch])) { $out(['ok' => false, 'error' => 'Unknown schedule.'], 422); }
            $time = (string) ($_POST['time'] ?? '02:30');
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) { $out(['ok' => false, 'error' => 'Enter the time as HH:MM (24 hours).'], 422); }
            $int = static function (string $k, int $min, int $max, int $def, string $label) use ($out): int {
                $v = isset($_POST[$k]) && $_POST[$k] !== '' ? (int) $_POST[$k] : $def;
                if ($v < $min || $v > $max) { $out(['ok' => false, 'error' => "$label must be between $min and $max."], 422); }
                return $v;
            };
            $keep = $int('keep', 1, 100, 7, 'Backups to keep');
            $weekday = $int('weekday', 0, 6, 0, 'The weekday');
            $monthday = $int('monthday', 1, 28, 1, 'The day of the month');
            $every = $int('every_hours', 1, 168, 6, 'The interval');
            $age = $int('max_age_days', 0, 3650, 0, 'The maximum age');
            $gb = $int('max_storage_gb', 0, 100000, 0, 'The storage limit');
            $scope = ($_POST['scope'] ?? 'full') === 'database' ? 'database' : 'full';
            $notify = in_array($_POST['notify'] ?? 'failures', ['failures', 'all', 'off'], true) ? (string) $_POST['notify'] : 'failures';
            $secrets = ($_POST['secrets'] ?? 'withhold') === 'include' ? 'include' : 'withhold';
            if ($sch !== (string) Settings::get('backup_schedule', 'off') || $time !== (string) Settings::get('backup_time', '02:30')) {
                Settings::set('backup_schedule_saved_at', date('c'));   // a changed schedule starts with its next slot
            }
            foreach (['backup_schedule' => $sch, 'backup_time' => $time, 'backup_weekday' => (string) $weekday, 'backup_monthday' => (string) $monthday,
                      'backup_every_hours' => (string) $every, 'backup_scope' => $scope, 'backup_keep' => (string) $keep, 'backup_max_age_days' => (string) $age,
                      'backup_max_storage_gb' => (string) $gb, 'backup_notify' => $notify, 'backup_secrets' => $secrets,
                      'backup_before_update' => !empty($_POST['before_update']) ? '1' : '0'] as $k => $v) {
                Settings::set($k, $v);
            }
            $next = App\Backup\Scheduler::next();
            App\SeoLog::add('info', 'backup', 'Backup settings changed: schedule ' . $sch . ($sch !== 'off' ? ' at ' . $time . ', ' . $scope : '') . ', keep ' . $keep . ', secrets ' . $secrets, ['by' => $uid]);
            $out(['ok' => true, 'message' => 'Backup settings saved.' . ($next !== null ? ' Next automatic backup: ' . date('D, M j, H:i', $next) . '.' : ''), 'next' => $next !== null ? date('c', $next) : null]);

        default:
            $out(['ok' => false, 'error' => 'Unknown action.'], 400);
    }
} catch (BackupException $e) {
    $out(['ok' => false, 'error' => $e->getMessage()], 422);
} catch (Throwable $e) {
    error_log('[backup] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    $out(['ok' => false, 'error' => 'An unexpected error stopped the request. Details are in the server log.'], 500);
}
