<?php

declare(strict_types=1);

/**
 * JSON endpoint of the SEO Analyzer. POST only, CSRF token in X-CSRF (or _csrf).
 *   analyze   mode=url|html|markdown (SEO permission) or mode=draft (anyone who may edit articles)
 *   save      store the last result of this session as a report (SEO permission)
 *   fix       preview a one-click fix; with confirm=1 apply it (administrators and editors who may publish)
 * Rate limited per session: 20 URL/paste analyses and 90 draft analyses per minute.
 */
require __DIR__ . '/includes/guard.php';

use App\Analyzer\Analyzer;
use App\Analyzer\Fixes;
use App\Analyzer\Reports;
use App\Auth;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
$out = static function (array $d, int $code = 200): never {
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    $out(['ok' => false, 'error' => 'POST required.'], 405);
}
if (!csrf_verify((string) ($_SERVER['HTTP_X_CSRF'] ?? ($_POST['_csrf'] ?? '')))) {
    $out(['ok' => false, 'error' => 'Security check failed. Reload the page.'], 419);
}
$limit = static function (string $bucket, int $max): void {
    $now = time();
    $_SESSION['_an_rate'][$bucket] = array_values(array_filter((array) ($_SESSION['_an_rate'][$bucket] ?? []), static fn ($t) => $t > $now - 60));
    if (count($_SESSION['_an_rate'][$bucket]) >= $max) {
        http_response_code(429);
        header('Retry-After: 30');
        echo json_encode(['ok' => false, 'error' => 'Too many analyses in a minute. Wait a moment and try again.']);
        exit;
    }
    $_SESSION['_an_rate'][$bucket][] = $now;
};
$action = (string) ($_POST['action'] ?? '');
@set_time_limit(60);

if ($action === 'analyze') {
    $mode = (string) ($_POST['mode'] ?? '');
    $kw = mb_substr(trim(strip_tags((string) ($_POST['keyword'] ?? ''))), 0, 160);
    if ($mode === 'draft') {
        $limit('draft', 90);
        $in = $_POST;
        if (Auth::isContributor() && (int) ($in['id'] ?? 0) > 0
                && (int) App\Database::scalar('SELECT author_id FROM articles WHERE id = :id', [':id' => (int) $in['id']]) !== (int) Auth::id()) {
            unset($in['id']);   // reporters analyse their own stories only
        }
        if (!empty($in['stored']) && (int) ($in['id'] ?? 0) > 0) {   // a stored article (draft or published), as saved
            $row = App\Database::selectOne('SELECT * FROM articles WHERE id = :id', [':id' => (int) $in['id']]);
            if ($row === null) {
                $out(['ok' => false, 'error' => 'Article not found.'], 404);
            }
            $in = ['id' => (int) $row['id']] + array_map(static fn ($v) => (string) $v, $row);
        }
        $r = Analyzer::draft(['keyword' => $kw] + $in);
    } else {
        if (!Auth::can('seo')) {
            $out(['ok' => false, 'error' => 'You do not have permission to use the SEO Analyzer.'], 403);
        }
        $limit('analyze', 20);
        $r = match ($mode) {
            'url'      => Analyzer::url((string) ($_POST['url'] ?? ''), $kw),
            'html'     => Analyzer::paste((string) ($_POST['text'] ?? ''), $kw, false),
            'markdown' => Analyzer::paste((string) ($_POST['text'] ?? ''), $kw, true),
            default    => ['ok' => false, 'error' => 'Unknown mode.'],
        };
    }
    if ($r['ok']) {
        $_SESSION['_an_last'] = $r;   // what “Save report” stores (the client cannot submit a result of its own)
    }
    $out($r, $r['ok'] ? 200 : 422);
}

if ($action === 'save') {
    if (!Auth::can('seo')) {
        $out(['ok' => false, 'error' => 'You do not have permission to save reports.'], 403);
    }
    $last = $_SESSION['_an_last'] ?? null;
    if (!is_array($last)) {
        $out(['ok' => false, 'error' => 'Run an analysis first.'], 422);
    }
    $id = Reports::save($last, Auth::id());
    App\SeoLog::add('info', 'analyzer', 'SEO report #' . $id . ' saved for ' . $last['target'] . ' (score ' . ($last['score'] ?? 'n/a') . ')');
    $out(['ok' => true, 'id' => $id, 'message' => 'Report #' . $id . ' saved.', 'url' => 'seo-analyzer.php?report=' . $id]);
}

if ($action === 'fix') {
    if (!Auth::isAdmin() && !Auth::can('publish')) {
        $out(['ok' => false, 'error' => 'Only editors who may publish can change stories from here.'], 403);
    }
    $id = (int) ($_POST['article_id'] ?? 0);
    $fixer = (string) ($_POST['fixer'] ?? '');
    $r = !empty($_POST['confirm']) ? Fixes::apply($id, $fixer, Auth::id()) : Fixes::preview($id, $fixer);
    $out($r, $r['ok'] ? 200 : 422);
}

$out(['ok' => false, 'error' => 'Unknown action.'], 400);
