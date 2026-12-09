<?php

declare(strict_types=1);

/**
 * Web cron: runs the scheduled jobs (App\Cron) when called with this site's secret token, for hosts without
 * command-line cron and for external cron services. The command-line cron (tools/cron.php) is preferred where the
 * host offers it: it has no PHP time limit. Admin → Hosting & Server shows the address and the commands.
 *
 *   GET or POST https://your-site/cron.php?token=SECRET        answers at once, then runs the jobs
 *   …&wait=1                                                    runs the jobs first and answers with a summary
 *   or the header  X-Cron-Token: SECRET  instead of ?token=
 *
 * Without a token set up (none is created until an administrator opens Admin → Hosting & Server) the address answers
 * 403. A wrong token answers 403 and is logged. Runs at most once every 30 seconds; a run that is still working is
 * never overlapped (the same lock as the command-line cron).
 */
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Content-Type: application/json; charset=utf-8');
header('X-Ridhu-Cron: 1');                     // tells Admin → Hosting & Server that the CMS (not the web server or CDN) answered

$isHead = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD';
$out = static function (int $code, array $body) use ($isHead): never {
    http_response_code($code);
    $json = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    header('Content-Length: ' . strlen($json));
    if (!$isHead) {
        echo $json;
    }
    exit;
};
if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'POST', 'HEAD'], true)) {
    header('Allow: GET, HEAD, POST');
    $out(405, ['ok' => false, 'error' => 'method not allowed']);
}
$given = (string) ($_SERVER['HTTP_X_CRON_TOKEN'] ?? ($_POST['token'] ?? ($_GET['token'] ?? '')));
// No token, or one that cannot be a token: refused before the application starts. An unauthenticated request never
// opens a database connection or runs the upgrade steps, so it always answers 403, even while the database is down or a
// restore holds the site in maintenance (which answer 503 for everyone else).
if (!preg_match('/^[a-f0-9]{48}$/', $given)) {
    $out(403, ['ok' => false, 'error' => $given === '' ? 'token required' : 'wrong token']);
}

define('NO_SESSION', true);
define('RIDHU_LONG_REQUEST', true);   // a web cron run is long by design: not a "slow request" warning
require __DIR__ . '/includes/bootstrap.php';

$expected = (string) (App\Settings::raw('cron_token') ?? '');
if (!preg_match('/^[a-f0-9]{48}$/', $expected)) {
    $out(403, ['ok' => false, 'error' => 'The web cron is not set up. An administrator can turn it on in Admin → Hosting & Server.']);
}
if ($given === '' || !hash_equals($expected, $given)) {
    error_log('[cron] web cron called with a wrong token from ' . client_ip());
    $out(403, ['ok' => false, 'error' => 'wrong token']);
}

// at most one start every 30 seconds (a cron service retrying, or two services set up by mistake)
$tick = APP_ROOT . '/storage/cache/cron-web.tick';
if (is_file($tick) && time() - (int) @filemtime($tick) < 30) {
    $out(200, ['ok' => true, 'ran' => false, 'reason' => 'the previous web run started less than 30 seconds ago']);
}
@touch($tick);

if (empty($_GET['wait']) && empty($_POST['wait'])) {
    // answer now, then work: cron services with short timeouts (30 s) must not see a failure while the jobs run
    ignore_user_abort(true);
    $body = (string) json_encode(['ok' => true, 'accepted' => true, 'at' => date('c')]);
    header('Content-Length: ' . strlen($body));
    header('Connection: close');
    if (!$isHead) {
        echo $body;
    }
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    } else {
        @ob_flush();
        flush();
    }
    App\Cron::run(['web' => true]);
    exit;
}
$r = App\Cron::run(['web' => true]);
$out(200, ['ok' => true, 'ran' => $r['ran'], 'locked' => $r['locked'], 'seconds' => $r['seconds'], 'skipped' => $r['skipped'], 'log' => $r['log']]);
