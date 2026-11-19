<?php

declare(strict_types=1);

/**
 * Bulk actions endpoint for every admin list (App\Bulk). POST only, CSRF token in X-CSRF (or _csrf for the CSV
 * export, which is a normal form submission so the browser downloads the file).
 *
 *   summary  resource, filters, ids      which of the ids still exist (and their states); count + states of all matching
 *   start    resource, action, params, selection   create a job (validates the action, its input and the selection)
 *   run      job                          process the next batch; returns progress, failures and skipped records
 *   status   job
 *   retry    job                          new job with the failed records of a finished job
 *   cancel   job
 *   export   resource, selection          CSV download
 *
 * selection = {"ids":[…]} or {"all":true,"filters":{…},"exclude":[…]} (every record matching the list filters).
 */
require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Bulk\Export;
use App\Bulk\Jobs;
use App\Bulk\Registry;

header('Cache-Control: no-store');
$out = static function (array $d, int $code = 200): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    $out(['ok' => false, 'error' => 'POST required.'], 405);
}
if (!csrf_verify((string) ($_SERVER['HTTP_X_CSRF'] ?? ($_POST['_csrf'] ?? '')))) {
    $out(['ok' => false, 'error' => 'Security check failed. Reload the page.'], 419);
}
$action = (string) ($_POST['action'] ?? '');
$json = static function (string $key): array {
    $raw = (string) ($_POST[$key] ?? '');
    if ($raw === '') {
        return [];
    }
    if (strlen($raw) > 1048576) {
        throw new InvalidArgumentException('The selection is too large.');
    }
    $v = json_decode($raw, true);
    if (!is_array($v)) {
        throw new InvalidArgumentException('The request is not valid.');
    }
    return $v;
};
$filters = static function (array $f): array {
    $clean = [];
    foreach ($f as $k => $v) {                                  // flat scalar filters only; each resource validates its own
        if (is_string($k) && preg_match('/^[a-z_]{1,20}$/', $k) && is_scalar($v)) { $clean[$k] = mb_substr((string) $v, 0, 200); }
    }
    return $clean;
};

try {
    if (in_array($action, ['run', 'status', 'retry', 'cancel'], true)) {
        $job = Jobs::find((int) ($_POST['job'] ?? 0));
        if ($job === null || !Jobs::owns($job)) {
            $out(['ok' => false, 'error' => 'Job not found.'], 404);
        }
        $r = Registry::get((string) $job['resource']);
        if ($r === null) {
            $out(['ok' => false, 'error' => 'You do not have permission for this section.'], 403);
        }
        session_write_close();                                  // long batches must not block the user's other requests
        switch ($action) {
            case 'run':
                $out(['ok' => true] + Jobs::run($r, (int) $job['id']));
            case 'status':
                $out(['ok' => true] + Jobs::status((int) $job['id']));
            case 'cancel':
                $out(['ok' => true] + Jobs::cancel($r, (int) $job['id']));
            case 'retry':
                $id = Jobs::retry($r, (int) $job['id']);
                $out(['ok' => true] + Jobs::status($id));
        }
    }

    $r = Registry::get((string) ($_POST['resource'] ?? ''));
    if ($r === null) {
        $out(['ok' => false, 'error' => 'You do not have permission for this section.'], 403);
    }
    $sel = $json('selection');
    if (isset($sel['filters'])) {
        $sel['filters'] = $filters((array) $sel['filters']);
    }

    switch ($action) {
        case 'summary':
            $f = $filters($json('filters'));
            $ids = Jobs::resolve($r, ['ids' => array_slice((array) ($json('ids')), 0, Jobs::MAX_ITEMS)]);
            $known = [];
            foreach (array_chunk($ids, 500) as $chunk) {
                foreach ($r->load($chunk) as $id => $row) { $known[(string) $id] = $r->states($row); }
            }
            $out(['ok' => true, 'count' => $r->countMatching($f), 'states' => $r->stateCounts($f), 'known' => (object) $known]);

        case 'start':
            $act = (string) ($_POST['bulk_action'] ?? '');
            $id = Jobs::create($r, $act, $json('params'), $sel);
            session_write_close();
            $out(['ok' => true] + Jobs::status($id));

        case 'export':
            if (!isset($r->actions()['export'])) {
                $out(['ok' => false, 'error' => 'Export is not available here.'], 403);
            }
            Export::stream($r, $sel);
    }
    $out(['ok' => false, 'error' => 'Unknown action.'], 400);
} catch (InvalidArgumentException $e) {
    $out(['ok' => false, 'error' => $e->getMessage()], 422);
} catch (Throwable $e) {
    error_log('[bulk] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    $out(['ok' => false, 'error' => 'An unexpected error stopped the request. Details are in the server log.'], 500);
}
