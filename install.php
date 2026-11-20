<?php

declare(strict_types=1);

/**
 * Ridhu CMS — installation wizard.
 *
 *   1. Server requirements   2. Database   3. Website   4. Administrator   5. Options and review
 *   6. Installation (real server stages, one request each)   7. Done
 *
 * Open https://your-domain/install.php after uploading or deploying the files (see INSTALL.md, DEPLOYMENT.md).
 * The logic (checks, database, stages, config file) is in src/Installer.php; this file handles the requests and
 * renders the pages. Values are kept in a separate, HTTP-only, SameSite=Strict installer session until the
 * installation is complete; the administrator password is kept only as a bcrypt hash, and no password is ever put
 * back into the page. Every form is CSRF-protected. The installer closes for good once config/config.php,
 * config/config.local.php or config/install.lock exists, and it never overwrites a configuration file.
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');      // problems go to the server error log, never into the page
ini_set('log_errors', '1');

$ROOT = __DIR__;
require $ROOT . '/src/PasswordPolicy.php';
require $ROOT . '/src/Installer.php';
require $ROOT . '/includes/auth-ui.php';

use App\Installer;
use App\PasswordPolicy;

$inst = new Installer($ROOT);
$TOTAL = 7;
$STEP_NAMES = [1 => 'Requirements', 2 => 'Database', 3 => 'Website', 4 => 'Administrator', 5 => 'Options', 6 => 'Install', 7 => 'Done'];

header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com; img-src 'self' data:; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'");

// ---------------------------------------------------------------- installer session
session_name('ridhu_install');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'secure' => Installer::isHttps(), 'samesite' => 'Strict']);
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_start();
if (!isset($_SESSION['inst']) || !is_array($_SESSION['inst'])) {
    $_SESSION['inst'] = ['reached' => 1, 'done' => []];
}
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$S = &$_SESSION['inst'];
$csrf = (string) $_SESSION['csrf'];

$completed = $S['completed'] ?? null;
// the session that wrote config/config.php may still finish its last stage; everyone else sees "installed"
$locked = $inst->installed() && $completed === null && empty($S['done']['config']);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $method === 'POST' ? (string) ($_POST['action'] ?? '') : '';
$fieldErr = [];
$notice = null;               // [type ok|err|warn|info, text]

function install_go(int $step): never
{
    header('Location: install.php?step=' . $step, true, 303);
    exit;
}

function json_out(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/** Fingerprint of the database details (the password included, never stored on its own). */
function db_fp(array $db): string
{
    return hash('sha256', json_encode([$db['host'] ?? '', $db['port'] ?? '', $db['name'] ?? '', $db['user'] ?? '', $db['pass'] ?? '']));
}

/** Changing details after stages ran: those stages run again. */
function reset_stages(array &$S): void
{
    $S['done'] = [];
    unset($S['fail']);
}

/** Run one stage for the wizard state; true when it (or an earlier run of it) succeeded. */
function run_stage(Installer $inst, array &$S, string $stage): array
{
    if (!empty($S['done'][$stage])) {
        return ['ok' => true, 'message' => (string) $S['done'][$stage], 'repeat' => true];
    }
    foreach (array_keys(Installer::STAGES) as $k) {           // stages run in order, each exactly once
        if ($k === $stage) {
            break;
        }
        if (empty($S['done'][$k])) {
            return ['ok' => false, 'message' => 'The step “' . Installer::STAGES[$k] . '” has to finish first.'];
        }
    }
    $r = $inst->runStage($stage, $S);
    if ($r['ok']) {
        $S['done'][$stage] = $r['message'];
        unset($S['fail']);
    } else {
        $S['fail'] = ['stage' => $stage, 'message' => $r['message']];
    }
    return $r;
}

/** All stages done: keep only what the summary page shows, forget every secret. */
function complete(array &$S): void
{
    $S = [
        'reached' => 7,
        'done' => $S['done'],
        'completed' => ['url' => $S['site']['url'], 'name' => $S['site']['name'], 'user' => $S['admin']['user'], 'at' => time()],
    ];
    session_regenerate_id(true);
}

/** An exclusive, non-blocking lock across browsers and tabs while a stage runs (config/ is denied to the web). */
function stage_lock(string $root)
{
    $h = @fopen($root . '/config/.install-running', 'c');
    if ($h === false || !flock($h, LOCK_EX | LOCK_NB)) {
        return null;
    }
    return $h;
}

// ---------------------------------------------------------------- requests
if ($method === 'POST') {
    $tokenOk = hash_equals($csrf, (string) ($_POST['_csrf'] ?? ''));
    if ($action === 'stage') {
        if ($locked || $completed !== null) { json_out(['ok' => false, 'message' => 'This site is already installed. The installer does not run again.'], 409); }
        if (!$tokenOk) { json_out(['ok' => false, 'message' => 'This page expired. Reload it and select Install now again.'], 419); }
        if ((int) $S['reached'] < 6) { json_out(['ok' => false, 'message' => 'Complete the previous steps first.'], 409); }
        $stage = (string) ($_POST['stage'] ?? '');
        $h = stage_lock($ROOT);
        if ($h === null) { json_out(['ok' => false, 'message' => 'Another installation step is running (perhaps in another tab). Wait a moment, then retry.'], 409); }
        $r = run_stage($inst, $S, $stage);
        if ($r['ok'] && $stage === 'finalize') {
            complete($S);
            flock($h, LOCK_UN); fclose($h); @unlink($ROOT . '/config/.install-running');
        }
        json_out(['ok' => $r['ok'], 'message' => $r['message'], 'stage' => $stage]);
    }
    if (!$tokenOk) {
        $notice = ['err', 'This page expired, so nothing was saved. Please check the form and send it again.'];
    } elseif ($locked) {
        $notice = ['err', 'This site is already installed. The installer does not run again.'];
    } elseif ($completed !== null) {
        if ($action === 'delete_installer') {
            $S['deleted'] = @unlink(__FILE__) && !is_file(__FILE__);
            if (!$S['deleted']) {
                error_log('[install] install.php could not be deleted');
            }
            install_go(7);
        }
    } else {
        switch ($action) {
            case 'requirements':
                if (Installer::tally($inst->requirements())['fail'] === 0) {
                    $S['reached'] = max(2, (int) $S['reached']);
                    install_go(2);
                }
                $notice = ['err', 'Some requirements are not met yet. Fix the items marked Failed, then check again.'];
                break;

            case 'db_test':
            case 'db_save':
                $in = [
                    'host' => $_POST['db_host'] ?? '', 'port' => $_POST['db_port'] ?? '', 'name' => $_POST['db_name'] ?? '',
                    'user' => $_POST['db_user'] ?? '', 'pass' => (string) ($_POST['db_pass'] ?? ''),
                ];
                if ($in['pass'] === '' && !empty($_POST['db_pass_keep']) && isset($S['db']['pass'])) {
                    $in['pass'] = (string) $S['db']['pass'];           // "leave empty to keep the saved password"
                }
                [$db, $err] = Installer::validateDatabase($in);
                $create = !empty($_POST['create_db']);
                if (isset($S['db']) && db_fp($S['db']) !== db_fp($db)) {
                    reset_stages($S);
                    unset($S['dbtest']);
                    $S['options']['replace_confirmed'] = false;
                    $S['reached'] = min((int) $S['reached'], 2);
                }
                $S['db'] = $db;
                $S['options']['create_db'] = $create;
                if ($err !== []) {
                    $fieldErr = $err;
                    $notice = ['err', 'Check the highlighted fields.'];
                    break;
                }
                $r = $inst->inspectDatabase($db, $create);
                $S['dbtest'] = $r + ['fp' => db_fp($db)];
                if ($action === 'db_test' || !$r['ok']) {
                    break;                                             // the result is shown on the page
                }
                if (($r['conflicts'] ?? []) !== []) {
                    if (empty($_POST['replace_ok'])) {
                        $fieldErr['replace_ok'] = 'Tick this box to replace the existing tables, or choose an empty database.';
                    }
                    if (trim((string) ($_POST['replace_name'] ?? '')) !== $db['name']) {
                        $fieldErr['replace_name'] = 'Type the database name exactly: ' . $db['name'];
                    }
                    if ($fieldErr !== []) {
                        $notice = ['err', 'Confirm that the existing tables may be replaced, or use an empty database.'];
                        break;
                    }
                    $S['options']['replace_confirmed'] = true;
                } else {
                    $S['options']['replace_confirmed'] = false;
                }
                $S['reached'] = max(3, (int) $S['reached']);
                install_go(3);

            case 'site_save':
                [$site, $err] = Installer::validateSite(['name' => $_POST['site_name'] ?? '', 'url' => $_POST['site_url'] ?? '', 'timezone' => $_POST['timezone'] ?? '', 'lang' => $_POST['site_lang'] ?? '']);
                if (($S['site'] ?? null) !== $site) {
                    reset_stages($S);
                }
                $S['site'] = $site;
                if ($err !== []) {
                    $fieldErr = $err;
                    $notice = ['err', 'Check the highlighted fields.'];
                    break;
                }
                $S['reached'] = max(4, (int) $S['reached']);
                install_go(4);

            case 'admin_save':
                $pass = (string) ($_POST['admin_pass'] ?? '');
                $keep = $pass === '' && (string) ($_POST['admin_confirm'] ?? '') === '' && !empty($_POST['admin_pass_keep']) && !empty($S['admin']['hash']);
                $in = ['user' => $_POST['admin_user'] ?? '', 'email' => $_POST['admin_email'] ?? '', 'pass' => $pass, 'confirm' => (string) ($_POST['admin_confirm'] ?? '')];
                [$admin, $err] = Installer::validateAdmin($in);
                if ($keep) {
                    unset($err['pass'], $err['confirm']);
                }
                $old = $S['admin'] ?? [];
                $S['admin'] = $admin + ['hash' => $keep ? (string) $old['hash'] : (string) ($old['hash'] ?? '')];
                if ($err !== []) {
                    $fieldErr = $err;
                    $notice = ['err', 'Check the highlighted fields.'];
                    break;
                }
                if (!$keep) {
                    $S['admin']['hash'] = password_hash($pass, PASSWORD_BCRYPT);
                }
                if (($old['user'] ?? null) !== $admin['user'] || ($old['email'] ?? null) !== $admin['email'] || !$keep) {
                    reset_stages($S);
                }
                $S['reached'] = max(5, (int) $S['reached']);
                install_go(5);

            case 'options_save':
                $demo = !empty($_POST['demo']);
                if ($demo && !is_file($inst->demoFile())) {
                    $fieldErr['demo'] = 'The demo content file (database/demo/demo.sql) is missing.';
                } elseif ($demo && empty($_POST['demo_confirm'])) {
                    $fieldErr['demo_confirm'] = 'Tick this box to confirm that you want the sample content.';
                }
                if ((bool) ($S['options']['demo'] ?? false) !== $demo) {
                    reset_stages($S);
                }
                $S['options']['demo'] = $demo;
                if ($fieldErr !== []) {
                    $notice = ['err', 'Check the highlighted option.'];
                    break;
                }
                foreach (['db' => 2, 'site' => 3, 'admin' => 4] as $k => $st) {
                    if (empty($S[$k])) { install_go($st); }
                }
                $S['reached'] = max(6, (int) $S['reached']);
                install_go(6);

            case 'install':                                           // without JavaScript: all stages in this request
                if ((int) $S['reached'] < 6) { install_go((int) $S['reached']); }
                $h = stage_lock($ROOT);
                if ($h === null) {
                    $notice = ['err', 'Another installation step is running (perhaps in another tab). Wait a moment, then retry.'];
                    break;
                }
                foreach (array_keys(Installer::STAGES) as $stage) {
                    $r = run_stage($inst, $S, $stage);
                    if (!$r['ok']) {
                        break;
                    }
                    if ($stage === 'finalize') {
                        complete($S);
                        flock($h, LOCK_UN); fclose($h); @unlink($ROOT . '/config/.install-running');
                        install_go(7);
                    }
                }
                install_go(6);
        }
    }
}

// ---------------------------------------------------------------- which page
$completed = $S['completed'] ?? null;
$reached = (int) ($S['reached'] ?? 1);
if ($completed !== null) {
    $step = 7;
} else {
    $step = (int) ($_GET['step'] ?? ($action !== '' ? 0 : $reached));
    if ($action !== '') {
        $step = match ($action) { 'requirements' => 1, 'db_test', 'db_save' => 2, 'site_save' => 3, 'admin_save' => 4, 'options_save' => 5, default => 6 };
    }
    if ($step < 1 || $step > 6) {
        $step = min($reached, 6);
    }
    if ($step > $reached) {
        install_go($reached);
    }
}

$reqs = $step === 1 ? $inst->requirements() : [];
$tally = $reqs ? Installer::tally($reqs) : ['pass' => 0, 'warn' => 0, 'fail' => 0];
$db = $S['db'] ?? ['host' => 'localhost', 'port' => 3306, 'name' => '', 'user' => ''];
$dbtest = isset($S['dbtest'], $S['db']) && ($S['dbtest']['fp'] ?? '') === db_fp($S['db']) ? $S['dbtest'] : null;
$site = $S['site'] ?? ['name' => '', 'url' => Installer::guessUrl(), 'timezone' => date_default_timezone_get() ?: 'UTC', 'lang' => 'en'];
$admin = $S['admin'] ?? ['user' => 'admin', 'email' => '', 'hash' => ''];
$opt = ($S['options'] ?? []) + ['demo' => false, 'create_db' => false, 'replace_confirmed' => false];
$prefix = $inst->accountPrefix();
$fe = static fn (string $k): ?string => $fieldErr[$k] ?? null;
$h = 'auth_h';
$ver = static fn (string $f): string => (string) @filemtime($ROOT . '/assets/' . $f);
$faV = $ver('vendor/fontawesome/css/fontawesome.min.css');
$title = $locked ? 'Already installed' : ($STEP_NAMES[$step] ?? 'Install');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= $h($title) ?> · Install Ridhu CMS</title>
<link rel="icon" href="assets/img/favicon-32.png" sizes="32x32">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400..800&amp;family=Faustina:ital,wght@0,400..700;1,400..700&amp;display=swap">
<link rel="stylesheet" href="assets/css/site.css?v=<?= $ver('css/site.css') ?>">
<link rel="stylesheet" href="assets/vendor/fontawesome/css/fontawesome.min.css?v=<?= $faV ?>">
<link rel="stylesheet" href="assets/vendor/fontawesome/css/solid.min.css?v=<?= $faV ?>">
<link rel="stylesheet" href="assets/vendor/fontawesome/css/regular.min.css?v=<?= $faV ?>">
<link rel="stylesheet" href="assets/css/auth.css?v=<?= $ver('css/auth.css') ?>">
</head>
<body class="auth-body">
<a class="skip-link" href="#main-content">Skip to the installer</a>
<header class="auth-top">
  <div class="auth-top-in">
    <span class="auth-logo"><span class="wordmark">Ridhu CMS</span></span>
    <span class="auth-top-link"><i class="fa-solid fa-screwdriver-wrench" aria-hidden="true"></i>Installation</span>
  </div>
</header>

<main class="auth-main" id="main-content">
<?php if ($locked): ?>
  <div class="auth-card">
    <span class="auth-eyebrow">Installer closed</span>
    <h1>Already installed</h1>
    <p class="auth-lede">This website already has a configuration, so the installer is closed. It does not run again and never changes an existing installation.</p>
    <?php if ($notice !== null): ?><div class="notice notice--err" role="alert"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><p><?= $h($notice[1]) ?></p></div><?php endif; ?>
    <div class="notice notice--warn"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><p>For security, delete <code>install.php</code> from the website folder (cPanel » File Manager). Deployments do not put it back.</p></div>
    <div class="wiz-actions">
      <a class="btn" href="./"><i class="fa-solid fa-globe" aria-hidden="true"></i>View website</a>
      <a class="btn btn-primary" href="admin/login.php"><i class="fa-solid fa-right-to-bracket" aria-hidden="true"></i>Admin sign-in</a>
    </div>
  </div>
<?php else: ?>
  <div class="wiz">
    <nav aria-label="Installation steps">
      <ol class="wiz-steps">
        <?php foreach ($STEP_NAMES as $n => $label):
            $cls = $n === $step ? 'is-current' : ($n < $step || $n < $reached || $completed !== null ? 'is-done' : ($n > $reached ? 'is-locked' : ''));
            $link = $completed === null && $n <= min($reached, 6) && $n !== $step; ?>
        <li class="<?= $cls ?>">
          <?php if ($link): ?><a href="install.php?step=<?= $n ?>"><span class="wiz-num" aria-hidden="true"><?= $cls === 'is-done' ? '<i class="fa-solid fa-check"></i>' : $n ?></span><span><?= $h($label) ?><span class="sr-only"> (step <?= $n ?><?= $cls === 'is-done' ? ', completed' : '' ?>)</span></span></a>
          <?php else: ?><span class="wiz-step"<?= $n === $step ? ' aria-current="step"' : '' ?>><span class="wiz-num" aria-hidden="true"><?= $cls === 'is-done' ? '<i class="fa-solid fa-check"></i>' : $n ?></span><span><?= $h($label) ?><span class="sr-only"> (step <?= $n ?><?= $cls === 'is-done' ? ', completed' : ($cls === 'is-locked' ? ', not available yet' : '') ?>)</span></span></span><?php endif; ?>
        </li>
        <?php endforeach; ?>
      </ol>
      <div class="wiz-mobile" aria-hidden="true">
        <div class="wiz-mobile-text"><strong><?= $h($STEP_NAMES[$step]) ?></strong><span>Step <?= $step ?> of <?= $TOTAL ?></span></div>
        <div class="wiz-bar" data-step="<?= $step ?>"><span></span></div>
      </div>
    </nav>

    <div class="wiz-panel">
      <?php if ($notice !== null && $step !== 6): ?>
      <div class="notice notice--<?= $h($notice[0]) ?>" role="alert"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><p><?= $h($notice[1]) ?></p></div>
      <?php endif; ?>

<?php if ($step === 1): /* ============================================ requirements */ ?>
      <span class="auth-eyebrow">Step 1 of <?= $TOTAL ?></span>
      <h1>Check your server</h1>
      <p class="auth-lede">Ridhu CMS needs a few things from your hosting. Items marked Failed must be fixed before you can continue; warnings only limit some features.</p>
      <p class="status-tally" role="status">
        <span><strong><?= $tally['pass'] ?></strong> passed</span>
        <span><strong><?= $tally['warn'] ?></strong> <?= $tally['warn'] === 1 ? 'warning' : 'warnings' ?></span>
        <span><strong><?= $tally['fail'] ?></strong> failed</span>
      </p>
      <?php foreach ($reqs as $group => $items): ?>
      <section class="wiz-section" aria-labelledby="g-<?= md5($group) ?>">
        <h2 id="g-<?= md5($group) ?>"><?= $h($group) ?></h2>
        <ul class="status-list">
          <?php foreach ($items as [$label, $state, $detail, $fix]):
              $icon = ['pass' => 'fa-circle-check', 'warn' => 'fa-triangle-exclamation', 'fail' => 'fa-circle-xmark'][$state];
              $word = ['pass' => 'Passed', 'warn' => 'Warning', 'fail' => 'Failed'][$state]; ?>
          <li class="status-row <?= $state ?>">
            <i class="fa-solid <?= $icon ?>" aria-hidden="true"></i>
            <div>
              <p class="status-name"><?= $h($label) ?></p>
              <p class="status-detail"><?= $h($detail) ?></p>
              <?php if ($state !== 'pass'): ?><p class="status-fix"><strong>How to fix:</strong> <?= $h($fix) ?></p><?php endif; ?>
            </div>
            <span class="status-badge"><?= $word ?></span>
          </li>
          <?php endforeach; ?>
        </ul>
      </section>
      <?php endforeach; ?>
      <div class="notice notice--info"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><p>The database connection is tested in the next step, with the details from cPanel » MySQL Databases.</p></div>
      <form method="post" action="install.php" data-guard>
        <input type="hidden" name="_csrf" value="<?= $h($csrf) ?>">
        <div class="wiz-actions">
          <a class="btn" href="install.php?step=1"><i class="fa-solid fa-rotate" aria-hidden="true"></i>Check again</a>
          <div class="grow">
            <button class="btn btn-primary" type="submit" name="action" value="requirements"<?= $tally['fail'] > 0 ? ' disabled aria-describedby="req-blocked"' : '' ?>><span>Continue</span><i class="fa-solid fa-arrow-right" aria-hidden="true"></i></button>
          </div>
        </div>
        <?php if ($tally['fail'] > 0): ?><p class="field-help" id="req-blocked">Fix the <?= $tally['fail'] ?> failed <?= $tally['fail'] === 1 ? 'item' : 'items' ?>, then select Check again.</p><?php endif; ?>
      </form>

<?php elseif ($step === 2): /* ============================================ database */ ?>
      <span class="auth-eyebrow">Step 2 of <?= $TOTAL ?></span>
      <h1>Connect the database</h1>
      <p class="auth-lede">Enter the MySQL or MariaDB details from your hosting. The installer does not create databases on its own.</p>
      <div class="notice notice--info"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><div>
        <p><strong>On cPanel:</strong> open MySQL Databases, create a database and a user, then add the user to the database with <strong>All Privileges</strong>.</p>
        <p>cPanel puts your account name in front of both names<?= $prefix !== '' ? ', for example <code>' . $h($prefix) . '_ridhu</code> and <code>' . $h($prefix) . '_admin</code>' : ' (for example <code>account_ridhu</code>)' ?>. Enter the full names here. The host is usually <code>localhost</code>.</p>
      </div></div>

      <?php if ($dbtest !== null): ?>
        <?php if ($dbtest['ok']): ?>
        <div class="notice notice--ok" role="status"><i class="fa-solid fa-circle-check" aria-hidden="true"></i><div>
          <p><strong>Connection successful.</strong> <?= $h($dbtest['message']) ?></p>
          <p><?= (int) ($dbtest['tables'] ?? 0) === 0 ? 'The database is empty.' : 'The database has ' . (int) $dbtest['tables'] . ' ' . ((int) $dbtest['tables'] === 1 ? 'table' : 'tables') . '; ' . (count($dbtest['conflicts'] ?? []) === 0 ? 'none of them belong to Ridhu CMS, and they are not changed.' : count($dbtest['conflicts']) . ' of them are Ridhu CMS tables (see below).') ?></p>
        </div></div>
        <?php else: ?>
        <div class="notice notice--err" role="alert"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><p><strong>Connection failed.</strong> <?= $h($dbtest['message']) ?></p></div>
        <?php endif; ?>
      <?php endif; ?>

      <form class="auth-form" method="post" action="install.php" data-guard autocomplete="off">
        <input type="hidden" name="_csrf" value="<?= $h($csrf) ?>">
        <div class="wiz-grid db">
          <div class="field">
            <label class="field-label" for="d-host">Database host</label>
            <input id="d-host" name="db_host" value="<?= $h($db['host']) ?>" required maxlength="255" autocapitalize="none" spellcheck="false" data-msg-required="Enter the database host (usually localhost)."<?= auth_aria('d-host', $fe('host'), 'd-host-help') ?>>
            <p class="field-help" id="d-host-help">Usually <code>localhost</code> on shared hosting.</p>
            <?= auth_error('d-host', $fe('host')) ?>
          </div>
          <div class="field">
            <label class="field-label" for="d-port">Port</label>
            <input id="d-port" name="db_port" value="<?= $h($db['port']) ?>" inputmode="numeric" pattern="[0-9]{1,5}" maxlength="5" required data-msg-pattern="Enter a port number, for example 3306." data-msg-required="Enter the port (3306 for MySQL)."<?= auth_aria('d-port', $fe('port'), 'd-port-help') ?>>
            <p class="field-help" id="d-port-help">Default <code>3306</code>.</p>
            <?= auth_error('d-port', $fe('port')) ?>
          </div>
        </div>
        <div class="field">
          <label class="field-label" for="d-name">Database name</label>
          <input id="d-name" name="db_name" value="<?= $h($db['name']) ?>" required maxlength="64" pattern="[A-Za-z0-9_$\-]{1,64}" autocapitalize="none" spellcheck="false" placeholder="<?= $h(($prefix !== '' ? $prefix : 'account') . '_ridhu') ?>" data-msg-required="Enter the database name." data-msg-pattern="Use letters, numbers, underscores (_), hyphens or $."<?= auth_aria('d-name', $fe('name')) ?>>
          <?= auth_error('d-name', $fe('name')) ?>
        </div>
        <div class="wiz-grid cols-2">
          <div class="field">
            <label class="field-label" for="d-user">Database username</label>
            <input id="d-user" name="db_user" value="<?= $h($db['user']) ?>" required maxlength="80" autocapitalize="none" spellcheck="false" autocomplete="off" placeholder="<?= $h(($prefix !== '' ? $prefix : 'account') . '_admin') ?>" data-msg-required="Enter the database username."<?= auth_aria('d-user', $fe('user')) ?>>
            <?= auth_error('d-user', $fe('user')) ?>
          </div>
          <div class="field">
            <label class="field-label" for="d-pass">Database password</label>
            <?= auth_password_input(['id' => 'd-pass', 'name' => 'db_pass', 'autocomplete' => 'new-password', 'required' => false, 'error' => $fe('pass'), 'describedby' => isset($S['db']['pass']) ? 'd-pass-help' : '', 'attrs' => 'maxlength="512"']) ?>
            <?php if (isset($S['db']['pass']) && $S['db']['pass'] !== ''): ?><input type="hidden" name="db_pass_keep" value="1"><p class="field-help" id="d-pass-help">A password is saved for this installation. Leave empty to keep it.</p><?php endif; ?>
            <?= auth_error('d-pass', $fe('pass')) ?>
          </div>
        </div>
        <label class="auth-check" for="d-create">
          <input id="d-create" type="checkbox" name="create_db" value="1"<?= $opt['create_db'] ? ' checked' : '' ?>>
          <span>Create the database if it does not exist<br><span class="field-help">Only works when your database user may create databases. On cPanel, create it in MySQL Databases instead.</span></span>
        </label>

        <?php if ($dbtest !== null && $dbtest['ok'] && ($dbtest['conflicts'] ?? []) !== []):
            $c = $dbtest['conflicts']; ?>
        <div class="option-box is-danger" role="group" aria-labelledby="rep-title">
          <p class="status-name" id="rep-title"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> This database already contains Ridhu CMS tables</p>
          <p class="field-help">Installing replaces these <?= count($c) ?> tables and <strong>deletes their data</strong>: <code><?= $h(implode(', ', array_slice($c, 0, 12))) ?><?= count($c) > 12 ? ', …' : '' ?></code>. Other tables are not changed. If this is a live site, stop and back it up first (phpMyAdmin » Export), or use an empty database.</p>
          <div class="option-confirm">
            <label class="auth-check" for="r-ok"><input id="r-ok" type="checkbox" name="replace_ok" value="1" required data-msg-required="Tick this box to replace the existing tables, or use an empty database."<?= auth_aria('r-ok', $fe('replace_ok')) ?>><span>I have a backup, or the data is not needed. Replace these tables.</span></label>
            <?= auth_error('r-ok', $fe('replace_ok')) ?>
            <div class="field">
              <label class="field-label" for="r-name">Type the database name to confirm</label>
              <input id="r-name" name="replace_name" autocomplete="off" autocapitalize="none" spellcheck="false" required data-equals="<?= $h($db['name']) ?>" data-msg-equals="Type the database name exactly: <?= $h($db['name']) ?>" data-msg-required="Type the database name to confirm."<?= auth_aria('r-name', $fe('replace_name')) ?>>
              <?= auth_error('r-name', $fe('replace_name')) ?>
            </div>
          </div>
        </div>
        <?php endif; ?>

        <div class="wiz-actions">
          <a class="btn" href="install.php?step=1"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i><span>Back</span></a>
          <div class="grow">
            <button class="btn btn-outline" type="submit" name="action" value="db_test" data-busy-label="Testing the connection"><i class="fa-solid fa-plug" aria-hidden="true"></i><span>Test connection</span></button>
            <button class="btn btn-primary" type="submit" name="action" value="db_save" data-busy-label="Checking the database"><span>Continue</span><i class="fa-solid fa-arrow-right" aria-hidden="true"></i></button>
          </div>
        </div>
      </form>

<?php elseif ($step === 3): /* ============================================ website */ ?>
      <span class="auth-eyebrow">Step 3 of <?= $TOTAL ?></span>
      <h1>Your website</h1>
      <p class="auth-lede">The basics. The logo, colours, contact details and everything else are set later in Admin » Settings.</p>
      <form class="auth-form" method="post" action="install.php" data-guard>
        <input type="hidden" name="_csrf" value="<?= $h($csrf) ?>">
        <div class="field">
          <label class="field-label" for="s-name">Website name</label>
          <input id="s-name" name="site_name" value="<?= $h($site['name']) ?>" required maxlength="120" placeholder="My News Site" data-msg-required="Enter the name of your website."<?= auth_aria('s-name', $fe('name'), 's-name-help') ?>>
          <p class="field-help" id="s-name-help">Shown in the browser tab, search results, e-mails and the admin.</p>
          <?= auth_error('s-name', $fe('name')) ?>
        </div>
        <div class="field">
          <label class="field-label" for="s-url">Website address (URL)</label>
          <input id="s-url" name="site_url" type="url" value="<?= $h($site['url']) ?>" required maxlength="255" autocapitalize="none" spellcheck="false" placeholder="https://www.example.com" data-msg-required="Enter the address of your website." data-msg-type="Enter a full address starting with https://, for example https://www.example.com."<?= auth_aria('s-url', $fe('url'), 's-url-help') ?>>
          <p class="field-help" id="s-url-help">The address visitors use, with <code>https://</code> and without a trailing slash. Used for links in sitemaps, feeds and e-mails.</p>
          <?= auth_error('s-url', $fe('url')) ?>
        </div>
        <div class="wiz-grid cols-2">
          <div class="field">
            <label class="field-label" for="s-tz">Timezone</label>
            <select id="s-tz" name="timezone" required<?= auth_aria('s-tz', $fe('timezone'), 's-tz-help') ?>>
              <?php $groups = [];
              foreach (timezone_identifiers_list() as $tz) { $groups[str_contains($tz, '/') ? explode('/', $tz)[0] : 'Other'][] = $tz; }
              foreach ($groups as $g => $list): ?>
              <optgroup label="<?= $h($g) ?>"><?php foreach ($list as $tz): ?><option value="<?= $h($tz) ?>"<?= $tz === $site['timezone'] ? ' selected' : '' ?>><?= $h(str_replace('_', ' ', $tz)) ?></option><?php endforeach; ?></optgroup>
              <?php endforeach; ?>
            </select>
            <p class="field-help" id="s-tz-help">Used for publishing times and the dates on stories.</p>
            <?= auth_error('s-tz', $fe('timezone')) ?>
          </div>
          <div class="field">
            <label class="field-label" for="s-lang">Content language</label>
            <select id="s-lang" name="site_lang" required<?= auth_aria('s-lang', $fe('lang'), 's-lang-help') ?>>
              <?php foreach (Installer::LANGUAGES as $code => $label): ?><option value="<?= $h($code) ?>"<?= $code === $site['lang'] ? ' selected' : '' ?>><?= $h($label) ?></option><?php endforeach; ?>
            </select>
            <p class="field-help" id="s-lang-help">The main language of your stories, for browsers and search engines. The admin stays in English.</p>
            <?= auth_error('s-lang', $fe('lang')) ?>
          </div>
        </div>
        <div class="wiz-actions">
          <a class="btn" href="install.php?step=2"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i><span>Back</span></a>
          <div class="grow"><button class="btn btn-primary" type="submit" name="action" value="site_save"><span>Continue</span><i class="fa-solid fa-arrow-right" aria-hidden="true"></i></button></div>
        </div>
      </form>

<?php elseif ($step === 4): /* ============================================ administrator */
      $hasHash = !empty($admin['hash']); ?>
      <span class="auth-eyebrow">Step 4 of <?= $TOTAL ?></span>
      <h1>Administrator account</h1>
      <p class="auth-lede">The first account, with full access. You can add editors and reporters later in Admin » Users.</p>
      <form class="auth-form" method="post" action="install.php" data-guard>
        <input type="hidden" name="_csrf" value="<?= $h($csrf) ?>">
        <div class="wiz-grid cols-2">
          <div class="field">
            <label class="field-label" for="a-user">Username</label>
            <input id="a-user" name="admin_user" value="<?= $h($admin['user']) ?>" required maxlength="80" pattern="[A-Za-z0-9._\-]{3,80}" autocomplete="username" autocapitalize="none" spellcheck="false" data-msg-required="Choose a username." data-msg-pattern="Use 3 to 80 letters, numbers, dots, hyphens or underscores (no spaces)."<?= auth_aria('a-user', $fe('user'), 'a-user-help') ?>>
            <p class="field-help" id="a-user-help">For signing in. Letters, numbers, dots, hyphens and underscores.</p>
            <?= auth_error('a-user', $fe('user')) ?>
          </div>
          <div class="field">
            <label class="field-label" for="a-email">E-mail address</label>
            <input id="a-email" name="admin_email" type="email" value="<?= $h($admin['email']) ?>" required maxlength="160" autocomplete="email" autocapitalize="none" spellcheck="false" placeholder="you@example.com" data-msg-required="Enter your e-mail address."<?= auth_aria('a-email', $fe('email'), 'a-email-help') ?>>
            <p class="field-help" id="a-email-help">You can also sign in with it.</p>
            <?= auth_error('a-email', $fe('email')) ?>
          </div>
        </div>
        <div class="field">
          <label class="field-label" for="a-pass">Password</label>
          <?= auth_password_input(['id' => 'a-pass', 'name' => 'admin_pass', 'autocomplete' => 'new-password', 'required' => !$hasHash, 'error' => $fe('pass'),
              'describedby' => ($hasHash ? 'a-pass-help ' : '') . 'a-pass-rules', 'attrs' => 'maxlength="200" data-pw-meter data-user="#a-user" data-email="#a-email" data-msg-required="Choose a password."']) ?>
          <?php if ($hasHash): ?><input type="hidden" name="admin_pass_keep" value="1"><p class="field-help" id="a-pass-help">A password is saved. Leave both password fields empty to keep it.</p><?php endif; ?>
          <?= auth_password_rules('a-pass', PasswordPolicy::requirements()) ?>
          <?= auth_error('a-pass', $fe('pass')) ?>
        </div>
        <div class="field">
          <label class="field-label" for="a-confirm">Confirm password</label>
          <?= auth_password_input(['id' => 'a-confirm', 'name' => 'admin_confirm', 'autocomplete' => 'new-password', 'required' => !$hasHash, 'error' => $fe('confirm'),
              'attrs' => 'maxlength="200" data-match="a-pass" data-msg-required="Type the password again."']) ?>
          <?= auth_error('a-confirm', $fe('confirm')) ?>
        </div>
        <div class="wiz-actions">
          <a class="btn" href="install.php?step=3"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i><span>Back</span></a>
          <div class="grow"><button class="btn btn-primary" type="submit" name="action" value="admin_save"><span>Continue</span><i class="fa-solid fa-arrow-right" aria-hidden="true"></i></button></div>
        </div>
      </form>

<?php elseif ($step === 5): /* ============================================ options + review */
      $demoAvailable = is_file($inst->demoFile()); ?>
      <span class="auth-eyebrow">Step 5 of <?= $TOTAL ?></span>
      <h1>Options and review</h1>
      <p class="auth-lede">Choose whether to add sample content, then check your details. Nothing has been written yet.</p>
      <form class="auth-form" method="post" action="install.php" data-guard>
        <input type="hidden" name="_csrf" value="<?= $h($csrf) ?>">
        <section aria-labelledby="o-title">
          <h2 class="sr-only" id="o-title">Demo content</h2>
          <div class="option-box">
            <label class="auth-check" for="o-demo">
              <input id="o-demo" type="checkbox" name="demo" value="1"<?= $opt['demo'] ? ' checked' : '' ?><?= $demoAvailable ? '' : ' disabled' ?><?= auth_aria('o-demo', $fe('demo'), 'o-demo-help') ?>>
              <span><strong>Install demo content</strong> (off by default)</span>
            </label>
            <p class="field-help" id="o-demo-help"><?= $demoAvailable ? 'Fills the site with the sample news site “Blue Tick News”, to try the CMS before you add your own content:' : 'Not available: database/demo/demo.sql is missing from the package.' ?></p>
            <?php if ($demoAvailable): ?>
            <ul>
              <li>its name, logo, colours and contact details (in place of yours, until you change them in Settings)</li>
              <li>18 categories, 7 pages (About, Contact, Privacy …) and 5 ads</li>
              <li>19 newsroom author accounts that cannot sign in, and sample stories</li>
            </ul>
            <p class="field-help">Leave it off for a real website: you would have to delete the sample content later.</p>
            <?php endif; ?>
            <?= auth_error('o-demo', $fe('demo')) ?>
            <div class="option-confirm" data-reveal-when="o-demo"<?= $opt['demo'] ? '' : ' hidden' ?>>
              <label class="auth-check" for="o-confirm"><input id="o-confirm" type="checkbox" name="demo_confirm" value="1" required data-msg-required="Tick this box to confirm the sample content, or switch demo content off."<?= $opt['demo'] ? ' checked' : '' ?><?= auth_aria('o-confirm', $fe('demo_confirm')) ?>><span>I understand that this adds sample content and the Blue Tick News branding to my site.</span></label>
              <?= auth_error('o-confirm', $fe('demo_confirm')) ?>
            </div>
          </div>
        </section>

        <section aria-labelledby="rv-title">
          <h2 class="wiz-section-title sr-only" id="rv-title">Review</h2>
          <dl class="review">
            <div><dt>Database</dt><dd><span><?= $h($db['name']) ?> on <?= $h($db['host']) ?>:<?= (int) $db['port'] ?> (user <?= $h($db['user']) ?>)<?= $opt['create_db'] ? ', created if missing' : '' ?></span><a class="review-edit" href="install.php?step=2">Edit<span class="sr-only"> database</span></a></dd></div>
            <?php if ($opt['replace_confirmed']): ?><div><dt>Existing tables</dt><dd><span class="field-error">Ridhu CMS tables in this database are replaced</span><a class="review-edit" href="install.php?step=2">Edit<span class="sr-only"> database</span></a></dd></div><?php endif; ?>
            <div><dt>Website</dt><dd><span><?= $h($site['name']) ?> · <?= $h($site['url']) ?></span><a class="review-edit" href="install.php?step=3">Edit<span class="sr-only"> website</span></a></dd></div>
            <div><dt>Timezone and language</dt><dd><span><?= $h(str_replace('_', ' ', $site['timezone'])) ?> · <?= $h(Installer::LANGUAGES[$site['lang']] ?? $site['lang']) ?></span><a class="review-edit" href="install.php?step=3">Edit<span class="sr-only"> timezone and language</span></a></dd></div>
            <div><dt>Administrator</dt><dd><span><?= $h($admin['user']) ?> · <?= $h($admin['email']) ?> · password saved</span><a class="review-edit" href="install.php?step=4">Edit<span class="sr-only"> administrator</span></a></dd></div>
          </dl>
        </section>
        <div class="wiz-actions">
          <a class="btn" href="install.php?step=4"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i><span>Back</span></a>
          <div class="grow"><button class="btn btn-primary" type="submit" name="action" value="options_save"><span>Continue to installation</span><i class="fa-solid fa-arrow-right" aria-hidden="true"></i></button></div>
        </div>
      </form>

<?php elseif ($step === 6): /* ============================================ install */
      $fail = $S['fail'] ?? null; ?>
      <span class="auth-eyebrow">Step 6 of <?= $TOTAL ?></span>
      <h1>Install</h1>
      <p class="auth-lede">These steps run on your server one after another. Each line shows the result the server reported. Keep this page open until it finishes; it usually takes less than a minute.</p>
      <?php if ($notice !== null): ?><div class="notice notice--err" role="alert"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><p><?= $h($notice[1]) ?></p></div><?php endif; ?>
      <ol class="stage-list">
        <?php foreach (Installer::STAGES as $key => $label):
            $state = !empty($S['done'][$key]) ? 'done' : (($fail['stage'] ?? '') === $key ? 'failed' : '');
            $msg = $state === 'done' ? (string) $S['done'][$key] : ($state === 'failed' ? (string) $fail['message'] : ''); ?>
        <li class="stage<?= $state !== '' ? ' is-' . $state : '' ?>" data-stage="<?= $h($key) ?>">
          <span class="stage-icon" aria-hidden="true"><i class="fa-regular fa-circle i-wait"></i><i class="fa-solid fa-spinner i-run"></i><i class="fa-solid fa-circle-check i-ok"></i><i class="fa-solid fa-circle-xmark i-fail"></i></span>
          <span class="stage-name"><?= $h($label) ?> <span class="sr-only stage-state"><?= ['done' => 'Done', 'failed' => 'Failed', '' => 'Waiting'][$state] ?></span></span>
          <span class="stage-msg"><?= $h($msg) ?></span>
        </li>
        <?php endforeach; ?>
      </ol>
      <p class="sr-only" id="install-status" role="status" aria-live="polite"></p>
      <div class="notice notice--warn" id="install-failed"<?= $fail ? '' : ' hidden' ?>><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><p>Fix the problem shown above, then select Retry. Steps that finished are not repeated. To change your details, go back to
        <a href="install.php?step=2">Database</a>, <a href="install.php?step=3">Website</a>, <a href="install.php?step=4">Administrator</a> or <a href="install.php?step=5">Options</a>.</p></div>
      <form method="post" action="install.php" data-install data-done-url="install.php?step=7">
        <input type="hidden" name="_csrf" value="<?= $h($csrf) ?>">
        <input type="hidden" name="action" value="install">
        <div class="wiz-actions">
          <a class="btn" href="install.php?step=5"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i><span>Back</span></a>
          <div class="grow"><button class="btn btn-primary" type="submit" data-install-start><i class="fa-solid fa-download" aria-hidden="true"></i><span><?= $fail ? 'Retry' : (($S['done'] ?? []) !== [] ? 'Continue installation' : 'Install now') ?></span></button></div>
        </div>
      </form>

<?php elseif ($step === 7): /* ============================================ done */
      $c = $completed;
      $url = rtrim((string) $c['url'], '/');
      $lockOk = is_file($inst->lockFile());
      $cfgOk = is_file($inst->configFile());
      $cfgPrivate = $cfgOk && (fileperms($inst->configFile()) & 0004) === 0;
      $installerGone = !is_file(__FILE__) || !empty($S['deleted']);
      $https = str_starts_with($url, 'https://'); ?>
      <div class="done-mark" aria-hidden="true"><i class="fa-solid fa-check"></i></div>
      <span class="auth-eyebrow">Installation complete</span>
      <h1><?= $h($c['name']) ?> is ready</h1>
      <p class="auth-lede">Ridhu CMS is installed at <a href="<?= $h($url) ?>/"><?= $h($url) ?></a>. Sign in as <strong><?= $h($c['user']) ?></strong> with the password you chose.</p>
      <div class="wiz-actions is-plain">
        <a class="btn" href="<?= $h($url) ?>/"><i class="fa-solid fa-globe" aria-hidden="true"></i><span>View website</span></a>
        <div class="grow"><a class="btn btn-primary" href="<?= $h($url) ?>/admin/login.php"><i class="fa-solid fa-right-to-bracket" aria-hidden="true"></i><span>Admin sign-in</span></a></div>
      </div>

      <section class="wiz-section" aria-labelledby="sec-title">
        <h2 id="sec-title">Security checks</h2>
        <ul class="check-list">
          <li><i class="fa-solid <?= $lockOk ? 'fa-circle-check ok' : 'fa-triangle-exclamation todo' ?>" aria-hidden="true"></i><span><?= $lockOk ? 'Installer locked: <code>config/install.lock</code> exists, so the installer does not run again.' : 'config/install.lock is missing, but the installer stays closed because config/config.php exists.' ?></span></li>
          <li><i class="fa-solid <?= $cfgPrivate ? 'fa-circle-check ok' : 'fa-triangle-exclamation todo' ?>" aria-hidden="true"></i><span><?= $cfgPrivate ? 'Configuration saved: <code>config/config.php</code> is readable only by your account, and the web server refuses to send it.' : 'Set the permission of config/config.php to 640 or 600 in File Manager.' ?></span></li>
          <li><i class="fa-solid <?= $https ? 'fa-circle-check ok' : 'fa-triangle-exclamation todo' ?>" aria-hidden="true"></i><span><?= $https ? 'The website address uses HTTPS.' : 'The website address uses plain HTTP. Install an SSL certificate (cPanel » SSL/TLS Status) and change app.base_url in config/config.php to https://.' ?></span></li>
          <li><i class="fa-solid <?= $installerGone ? 'fa-circle-check ok' : 'fa-triangle-exclamation todo' ?>" aria-hidden="true"></i><span><?= $installerGone ? 'install.php has been deleted.' : 'Delete <code>install.php</code> now. It is locked, but it should not stay on a live server.' ?></span></li>
        </ul>
        <?php if (!$installerGone): ?>
        <form method="post" action="install.php" data-guard>
          <input type="hidden" name="_csrf" value="<?= $h($csrf) ?>">
          <button class="btn btn-danger" type="submit" name="action" value="delete_installer" data-busy-label="Deleting install.php"><i class="fa-solid fa-trash-can" aria-hidden="true"></i><span>Delete install.php</span></button>
          <?php if (isset($S['deleted']) && !$S['deleted']): ?><p class="field-error" role="alert">install.php could not be deleted. Delete it in cPanel » File Manager.</p><?php endif; ?>
        </form>
        <?php endif; ?>
      </section>

      <section class="wiz-section" aria-labelledby="next-title">
        <h2 id="next-title">Next steps</h2>
        <ul class="check-list">
          <li><i class="fa-solid fa-arrow-right" aria-hidden="true"></i><span>Keep <code>database/install.sql</code>: web access to it is blocked, and Backup &amp; Restore uses it to recognise the CMS tables.</span></li>
          <li><i class="fa-solid fa-arrow-right" aria-hidden="true"></i><span>Add a cron job that runs every minute: <code>php <?= $h($ROOT) ?>/tools/cron.php</code> (cPanel » Cron Jobs). It publishes scheduled stories on time.</span></li>
          <li><i class="fa-solid fa-arrow-right" aria-hidden="true"></i><span>Set your logo, colours and contact details in Admin » Settings, and make a first backup in Admin » Backup &amp; Restore.</span></li>
          <li><i class="fa-solid fa-arrow-right" aria-hidden="true"></i><span>Updates deployed with cPanel Git Version Control never touch config/, uploads or storage, and never put install.php back.</span></li>
        </ul>
      </section>
<?php endif; ?>
    </div>
  </div>
<?php endif; ?>
</main>

<footer class="auth-foot">
  <div class="auth-foot-in">
    <span>Ridhu CMS installer</span>
    <span>Help: INSTALL.md and DEPLOYMENT.md in the package</span>
  </div>
</footer>
<script src="assets/js/auth.js?v=<?= $ver('js/auth.js') ?>" defer></script>
</body>
</html>
