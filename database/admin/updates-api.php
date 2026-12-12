<?php

declare(strict_types=1);

/**
 * JSON endpoint of Admin → Updates (administrators only; every action is POST with the CSRF token in X-CSRF).
 *
 *   status    [id]          installed version, last check, the offered release, the running or given update job
 *   check                   ask GitHub now (at most once every 30 seconds)
 *   start     version, confirm="UPDATE"   start the update; the answer comes at once, the job continues on the server:
 *                           in the command-line cron when it works (Updater::cronRunsUpdates), else in this request
 *   status    [id]          (also: a manual update the cron has not started within Updater::CRON_PICKUP s is run here)
 *   settings  auto_check, channel, hours, auto_install, notify
 *   recover                 roll back an interrupted update / close jobs whose process is gone
 *
 * Internal (the updater's own requests to the installed code, see App\Update\Updater::selfRequest):
 *   GET ?internal=ping|refresh|migrate with the header X-Ridhu-Restore-Check = the running update's secret lock token.
 */
if (isset($_GET['internal'])) {
    define('NO_SESSION', true);
}
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Auth;
use App\Backup\Lock;
use App\Backup\Manager;
use App\Cms;
use App\SeoLog;
use App\Update\Checker;
use App\Update\Config;
use App\Update\Markdown;
use App\Update\UpdateException;
use App\Update\Updater;
use App\Update\Version;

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

// ---------------------------------------------------------------- internal (token, no session)
if (isset($_GET['internal'])) {
    $tok = (string) ($_SERVER['HTTP_X_RIDHU_RESTORE_CHECK'] ?? '');
    $s = Lock::state();
    if ($tok === '' || $s === null || ($s['kind'] ?? '') !== 'update' || !Lock::active() || !hash_equals(Lock::token(), $tok)) {
        $out(['ok' => false, 'error' => 'Forbidden.'], 403);
    }
    @set_time_limit(0);
    @ignore_user_abort(true);
    try {
        $out(Updater::internal((string) $_GET['internal']));
    } catch (Throwable $e) {
        error_log('[update] internal ' . $_GET['internal'] . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        $out(['ok' => false, 'error' => mb_substr(str_replace(APP_ROOT, '(site)', $e->getMessage()), 0, 300), 'version' => Cms::VERSION], 500);
    }
}

if (!Auth::check()) {
    $out(['ok' => false, 'error' => 'Your session has ended. Please sign in again.', 'auth' => false], 401);
}
if (!Auth::isAdmin()) {
    $out(['ok' => false, 'error' => 'Only administrators can update Ridhu CMS.'], 403);
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    $out(['ok' => false, 'error' => 'POST required.'], 405);
}
if (!csrf_verify($_SERVER['HTTP_X_CSRF'] ?? ($_POST['_csrf'] ?? ''))) {
    $out(['ok' => false, 'error' => 'Security check failed. Reload the page.'], 419);
}
$action = (string) ($_POST['action'] ?? '');
$uid = Auth::id();

/** Public view of an update job (no paths, no secrets). */
$job = static function (?array $u): ?array {
    if ($u === null) {
        return null;
    }
    $b = $u['backup_id'] !== null ? Manager::find((int) $u['backup_id']) : null;
    return [
        'id' => (int) $u['id'], 'from' => (string) $u['from_version'], 'to' => (string) $u['to_version'], 'source' => (string) $u['source'],
        'status' => (string) $u['status'], 'stage' => (string) $u['stage'], 'stage_label' => Updater::STAGES[$u['stage']] ?? (string) $u['stage'],
        'progress' => (int) $u['progress'], 'message' => (string) ($u['message'] ?? ''), 'error' => (string) ($u['error'] ?? ''),
        'failed_stage' => (string) ($u['failed_stage'] ?? ''), 'backup_id' => $u['backup_id'] !== null ? (int) $u['backup_id'] : null,
        'backup' => $b !== null ? ['status' => (string) $b['status'], 'stage' => (string) $b['stage'], 'progress' => (int) $b['progress'], 'message' => (string) ($b['message'] ?? ''), 'verified' => $b['verify_status'] === 'ok'] : null,
        'migration_status' => (string) ($u['migration_status'] ?? ''), 'rollback_status' => (string) ($u['rollback_status'] ?? ''),
        'report' => json_decode((string) ($u['report'] ?? ''), true), 'log' => (string) ($u['log'] ?? ''),
        'created_at' => (string) $u['created_at'], 'started_at' => (string) ($u['started_at'] ?? ''), 'finished_at' => (string) ($u['finished_at'] ?? ''),
    ];
};
$status = static function () use ($job): array {
    $s = Checker::status();
    $l = Checker::available();
    $lock = Lock::state();
    return [
        'installed' => Cms::VERSION, 'checked_at' => (int) ($s['checked_at'] ?? 0), 'next_at' => Config::autoCheck() ? (int) ($s['next_at'] ?? 0) : 0,
        'error' => (string) ($s['error'] ?? ''), 'kind' => (string) ($s['kind'] ?? ''),
        'latest' => $l !== null ? ['version' => $l['version'], 'name' => $l['name'], 'published_at' => $l['published_at'], 'url' => $l['url'], 'prerelease' => $l['prerelease'],
            'kind' => Version::kind(Cms::VERSION, (string) $l['version']), 'compat' => $l['compat'] ?? null, 'manifest' => $l['manifest'] ?? null,
            'notes_html' => Markdown::render((string) ($l['notes'] ?? ''))] : null,
        'running' => $job(Updater::running()), 'busy' => Lock::active(), 'maintenance' => Lock::maintenance(),
        'interrupted' => $lock !== null && ($lock['kind'] ?? '') === 'update' && !Lock::active(),
    ];
};

/** Answer the browser now, then install update $id in this process (it goes on when the browser goes away). */
$answerThenRun = static function (int $id, array $answer): never {
    session_write_close();
    @set_time_limit(0);
    @ignore_user_abort(true);
    $body = (string) json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    while (ob_get_level() > 0) { ob_end_clean(); }
    http_response_code(202);
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Length: ' . strlen($body));
    header('Connection: close');
    echo $body;
    flush();
    if (function_exists('fastcgi_finish_request')) { fastcgi_finish_request(); }
    elseif (function_exists('litespeed_finish_request')) { litespeed_finish_request(); }
    Updater::run($id);
    exit;
};

try {
    switch ($action) {
        case 'status':
            $id = (int) ($_POST['id'] ?? 0);
            if ($id > 0 && Updater::overdue($id)) {
                SeoLog::add('warning', 'update', 'Update #' . $id . ' was not started by the scheduled task within ' . Updater::CRON_PICKUP . ' s; the web server runs it', ['by' => $uid]);
                $answerThenRun($id, ['ok' => true] + $status() + ['job' => $job(Updater::find($id))]);
            }
            $out(['ok' => true] + $status() + ['job' => $id > 0 ? $job(Updater::find($id)) : null]);

        case 'check':
            session_write_close();
            $r = Checker::check(true);
            SeoLog::add($r['ok'] ? 'info' : 'warning', 'update', 'Manual update check' . ($r['ok'] ? '' : ' failed: ' . $r['error']), ['by' => $uid]);
            $out(['ok' => $r['ok'], 'error' => $r['error']] + $status());

        case 'start':
            if (trim((string) ($_POST['confirm'] ?? '')) !== 'UPDATE') {
                $out(['ok' => false, 'error' => 'Type UPDATE to confirm.'], 422);
            }
            $version = (string) ($_POST['version'] ?? '');
            if (Version::normalise($version) === null) {
                $out(['ok' => false, 'error' => 'Invalid version.'], 422);
            }
            try {
                $id = Updater::create($uid, (string) Version::normalise($version), 'manual');
            } catch (UpdateException $e) {
                $out(['ok' => false, 'error' => $e->getMessage()], 409);
            }
            if (Updater::cronRunsUpdates()) {
                Updater::queueForCron($id);
                SeoLog::add('info', 'update', 'Update to ' . $version . ' started (#' . $id . '); the scheduled task installs it', ['by' => $uid]);
                $out(['ok' => true, 'id' => $id, 'runner' => 'cron'], 202);
            }
            SeoLog::add('info', 'update', 'Update to ' . $version . ' started (#' . $id . '); this web request installs it (no working command-line cron)', ['by' => $uid]);
            $answerThenRun($id, ['ok' => true, 'id' => $id, 'runner' => 'web']);

        case 'settings':
            Config::save($_POST);
            if (Config::autoCheck()) {                    // a shorter interval applies from now on
                $s = Checker::status();
                $s['next_at'] = min((int) ($s['next_at'] ?? 0) ?: PHP_INT_MAX, time() + Config::hours() * 3600);
                App\Settings::set(Checker::STATUS_KEY, (string) json_encode($s, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            }
            SeoLog::add('info', 'update', 'Update settings saved: checks ' . (Config::autoCheck() ? 'every ' . Config::hours() . ' h' : 'off') . ', channel ' . Config::get('update_channel') . ', automatic installs ' . Config::autoInstall(), ['by' => $uid]);
            $out(['ok' => true, 'message' => 'Update settings saved.'] + $status());

        case 'recover':
            session_write_close();
            @set_time_limit(0);
            $s = Lock::state();
            $r = $s !== null && ($s['kind'] ?? '') === 'update' ? Updater::recover() : ['ok' => true, 'message' => Updater::recoverStale() . ' interrupted update(s) closed.'];
            SeoLog::add($r['ok'] ? 'info' : 'error', 'update', 'Update recovery: ' . $r['message'], ['by' => $uid]);
            $out(['ok' => $r['ok'], 'message' => $r['message']] + $status());
    }
    $out(['ok' => false, 'error' => 'Unknown action.'], 400);
} catch (Throwable $e) {
    error_log('[update] api ' . $action . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    $out(['ok' => false, 'error' => 'The request could not be completed. Details are in the PHP error log.'], 500);
}
