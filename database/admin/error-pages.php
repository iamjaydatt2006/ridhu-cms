<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Database;
use App\ErrorChecks;
use App\ErrorPages;
use App\Media;

Auth::requireRole('admin');

$tab  = in_array($_GET['tab'] ?? '', ['pages', 'options', 'log', 'app', 'security', 'checks'], true) ? (string) $_GET['tab'] : 'pages';
$back = static fn (string $t, array $q = []): string => base_url('admin/error-pages.php?' . http_build_query(['tab' => $t] + $q));
$cfg  = ErrorPages::config();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    $msg = '';
    switch ($action) {
        case 'save_page':
            $code = (int) ($_POST['code'] ?? 0);
            if (!ErrorPages::known($code)) { $msg = 'Unknown error code.'; break; }
            $o = $cfg['pages'][(string) $code] ?? [];
            $o['title'] = mb_substr(trim((string) ($_POST['title'] ?? '')), 0, 120);
            $o['desc']  = mb_substr(trim((string) ($_POST['desc'] ?? '')), 0, 400);
            if (!empty($_POST['remove_image'])) {
                $o['image'] = '';
            }
            if (isset($_FILES['image']) && ($_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                try {
                    $up = Media::storeUpload($_FILES['image'], ['by' => Auth::id(), 'alt' => '', 'hint' => 'error-' . $code]);
                    $o['image'] = (string) $up['url'];
                } catch (\RuntimeException $e) {
                    $msg = 'Image not saved: ' . $e->getMessage() . ' ';
                }
            }
            $cfg['pages'][(string) $code] = $o;
            ErrorPages::save($cfg);
            if (in_array($code, ErrorPages::STATIC_CODES, true)) { ErrorPages::writeStatic(); }
            $msg .= 'Error ' . $code . ' page saved.';
            break;
        case 'restore_page':
            $code = (string) (int) ($_POST['code'] ?? 0);
            unset($cfg['pages'][$code]);
            ErrorPages::save($cfg);
            ErrorPages::writeStatic();
            $msg = 'Error ' . $code . ' page restored to the default text.';
            break;
        case 'restore_all':
            $cfg['pages'] = [];
            ErrorPages::save($cfg);
            ErrorPages::writeStatic();
            $msg = 'All error pages restored to the default text.';
            break;
        case 'save_options':
            $links = [];
            foreach (preg_split('/\R/', (string) ($_POST['links'] ?? '')) ?: [] as $line) {
                $parts = array_map('trim', explode('|', $line, 2));
                if (count($parts) === 2 && $parts[0] !== '' && (str_starts_with($parts[1], '/') && !str_starts_with($parts[1], '//') || safe_http_url($parts[1]) !== '')) {
                    $links[] = [mb_substr($parts[0], 0, 60), mb_substr($parts[1], 0, 300)];
                }
            }
            $cfg['links'] = array_slice($links, 0, 8);
            foreach (['show_search', 'show_popular', 'show_trending', 'show_contact', 'log_enabled', 'log_404'] as $k) {
                $cfg[$k] = isset($_POST[$k]);
            }
            $cfg['retention_days'] = max(1, min(365, (int) ($_POST['retention_days'] ?? 30)));
            $cfg['retry_after'] = ['429' => max(1, min(86400, (int) ($_POST['retry_429'] ?? 60))), '503' => max(1, min(86400, (int) ($_POST['retry_503'] ?? 120)))];
            ErrorPages::save($cfg);
            $msg = 'Options saved.';
            break;
        case 'publish_static':
            $r = ErrorPages::writeStatic();
            $msg = in_array(false, $r, true) ? 'Some files could not be written. Check that the errors/ folder is writable.' : 'Fallback pages written to /errors/ (500, 502, 503, 504).';
            break;
        case 'prune':
            $msg = ErrorPages::prune() . ' old log entries removed.';
            break;
        case 'clear_log':
            $msg = ErrorPages::clearLog() . ' log entries removed.';
            break;
        case 'delete_entries':
            $ids = array_values(array_filter(array_map('intval', (array) ($_POST['ids'] ?? []))));
            $msg = $ids === [] ? 'Select entries first.' : Database::execute('DELETE FROM error_log_entries WHERE id IN (' . implode(',', $ids) . ')') . ' entries removed.';
            break;
        case 'recheck_entries':
            $ids = array_values(array_filter(array_map('intval', (array) ($_POST['ids'] ?? []))));
            session_write_close();                 // the site is asked over HTTP; this session must not block it
            $r = ErrorPages::recheck($ids, 20);
            @session_start();
            $msg = $ids === [] && $r['checked'] === 0 ? 'Nothing needed checking (every open entry was checked within the last day).'
                : $r['checked'] . ' address(es) checked: ' . $r['resolved'] . ' answer without an error now (marked resolved), ' . $r['failing'] . ' still fail.' . (count($ids) > 20 ? ' Only the first 20 selected were checked.' : '');
            break;
        case 'security_unblock':
            $ip = (string) ($_POST['ip'] ?? '');
            if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                App\Security\Probes::unblock($ip);
                $msg = 'Address ' . $ip . ' can reach the site again.';
            }
            break;
        case 'security_clear':
            App\Security\Probes::clear();
            $msg = 'Security event counters cleared and every temporary block lifted.';
            break;
        case 'clear_app_errors':
            App\AppErrors::clear();
            $msg = 'Application error records removed.';
            break;
        case 'run_checks':
            $r = ErrorChecks::run(rtrim(base_url(), '/'));
            $msg = $r['pass'] . ' passed, ' . $r['fail'] . ' failed, ' . $r['skip'] . ' not tested.';
            break;
    }
    App\SeoLog::add('info', 'error_pages', $action . ($msg !== '' ? ': ' . mb_substr($msg, 0, 120) : ''), ['code' => (int) ($_POST['code'] ?? 0)]);
    $_SESSION['_admin_flash'] = $msg;
    redirect($back((string) ($_POST['tab'] ?? $tab), array_filter(['code' => $_POST['code'] ?? null])));
}

$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

$adminTitle  = 'Error Pages';
$adminActive = 'error-pages';
require __DIR__ . '/includes/head.php';
$tabs = ['pages' => ['Page texts', 'fa-file-lines'], 'options' => ['Options', 'fa-sliders'], 'log' => ['Error log', 'fa-list'], 'app' => ['Application errors', 'fa-bug'], 'security' => ['Security events', 'fa-shield-halved'], 'checks' => ['Status checks', 'fa-list-check']];
?>
<div class="page-head">
  <div><h1>Error Pages</h1><p>What visitors see when a page cannot be shown, and a log of those errors.</p></div>
</div>
<?php if ($flash): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>

<nav class="ep-tabs" aria-label="Error page sections">
  <?php foreach ($tabs as $k => [$l, $ic]): ?>
  <a class="btn sm<?= $tab === $k ? '' : ' ghost' ?>" href="<?= e($back($k)) ?>"<?= $tab === $k ? ' aria-current="page"' : '' ?>><i class="fa-solid <?= $ic ?>" aria-hidden="true"></i><?= e($l) ?></a>
  <?php endforeach; ?>
</nav>

<?php if ($tab === 'pages'): $sel = (int) ($_GET['code'] ?? 404); if (!ErrorPages::known($sel)) { $sel = 404; } $pg = ErrorPages::page($sel); $ov = $cfg['pages'][(string) $sel] ?? []; ?>
<div class="ep-grid">
  <div class="panel">
    <div class="panel-head"><h2 class="panel-title">Error codes</h2></div>
    <ul class="ep-codes">
      <?php foreach (ErrorPages::CODES as $c => $def): $custom = !empty($cfg['pages'][(string) $c]['title']) || !empty($cfg['pages'][(string) $c]['desc']) || !empty($cfg['pages'][(string) $c]['image']); ?>
      <li><a href="<?= e($back('pages', ['code' => $c])) ?>"<?= $c === $sel ? ' aria-current="true"' : '' ?>><strong><?= $c ?></strong> <?= e(ErrorPages::page($c)['title']) ?><?= $custom ? ' <span class="pill">Edited</span>' : '' ?></a></li>
      <?php endforeach; ?>
    </ul>
  </div>
  <div class="panel">
    <div class="panel-head"><h2 class="panel-title">Error <?= $sel ?> page</h2>
      <a class="btn sm ghost" style="margin-left:auto" href="<?= e(base_url('error.php?preview=' . $sel)) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-eye" aria-hidden="true"></i>Preview<span class="sr-only"> (opens in a new tab)</span></a></div>
    <div class="panel-body">
      <form method="post" enctype="multipart/form-data" class="form-stack">
        <?= csrf_field() ?><input type="hidden" name="action" value="save_page"><input type="hidden" name="code" value="<?= $sel ?>"><input type="hidden" name="tab" value="pages">
        <label class="f-label">Heading<input name="title" maxlength="120" value="<?= e((string) ($ov['title'] ?? '')) ?>" placeholder="<?= e(ErrorPages::CODES[$sel][0]) ?>"></label>
        <label class="f-label">Explanation<textarea name="desc" rows="3" maxlength="400" placeholder="<?= e(ErrorPages::CODES[$sel][1]) ?>"><?= e((string) ($ov['desc'] ?? '')) ?></textarea></label>
        <p class="hint">Leave a field empty to use the default text shown in grey.</p>
        <?php if (in_array($sel, ErrorPages::STATIC_CODES, true)): ?><p class="hint"><i class="fa-solid fa-circle-info" aria-hidden="true"></i> This page is also saved as a plain file for the web server (Options → Publish fallback pages). The illustration is not used there.</p><?php endif; ?>
        <div class="f-label">Illustration (optional, replaces the icon)
          <?php if (!empty($ov['image'])): ?><img src="<?= e((string) $ov['image']) ?>" alt="Current illustration" style="max-width:200px;height:auto;border:1px solid var(--line)"><label style="font-weight:500"><input type="checkbox" name="remove_image" value="1"> Remove the illustration</label><?php endif; ?>
          <input type="file" name="image" accept="image/png,image/jpeg,image/webp" aria-label="Upload an illustration">
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap"><button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save</button></div>
      </form>
      <form method="post" style="margin-top:12px"><?= csrf_field() ?><input type="hidden" name="action" value="restore_page"><input type="hidden" name="code" value="<?= $sel ?>"><input type="hidden" name="tab" value="pages">
        <button class="btn sm ghost" type="submit" data-confirm="Restore the default text for error <?= $sel ?>?"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i>Restore default</button></form>
      <h3 class="ep-sub">Current text</h3>
      <div class="ep-preview"><p class="ep-code"><?= $sel ?></p><p class="ep-h"><?= e($pg['title']) ?></p><p><?= e($pg['desc']) ?></p></div>
    </div>
  </div>
</div>
<form method="post" style="margin-top:16px"><?= csrf_field() ?><input type="hidden" name="action" value="restore_all"><input type="hidden" name="tab" value="pages">
  <button class="btn sm danger" type="submit" data-confirm="Restore the default text on every error page?"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i>Restore all defaults</button></form>

<?php elseif ($tab === 'options'): ?>
<form method="post" class="panel panel-narrow">
  <?= csrf_field() ?><input type="hidden" name="action" value="save_options"><input type="hidden" name="tab" value="options">
  <div class="panel-head"><h2 class="panel-title">What error pages show</h2></div>
  <div class="panel-body form-stack">
    <?php foreach (['show_search' => 'Search box', 'show_popular' => 'Popular news', 'show_trending' => 'Trending news', 'show_contact' => 'Contact link on 403, 410, 429 and server errors'] as $k => $l): ?>
    <label class="ep-check"><input type="checkbox" name="<?= $k ?>"<?= $cfg[$k] ? ' checked' : '' ?>> <?= e($l) ?></label>
    <?php endforeach; ?>
    <p class="hint">Search and recommendations appear on "not found" type pages (400, 403, 404, 405, 408, 410, 414). Server errors stay plain.</p>
    <label class="f-label">Useful links (one per line: <code>Label | /path</code> or a full https:// address, up to 8)
      <textarea name="links" rows="5"><?php foreach ($cfg['links'] as $l) { echo e($l[0] . ' | ' . $l[1]) . "\n"; } ?></textarea></label>
    <div class="set-grid">
      <label class="f-label">Retry-After for 429 (seconds)<input type="number" name="retry_429" min="1" max="86400" value="<?= (int) $cfg['retry_after']['429'] ?>"></label>
      <label class="f-label">Retry-After for 503 (seconds)<input type="number" name="retry_503" min="1" max="86400" value="<?= (int) $cfg['retry_after']['503'] ?>"></label>
    </div>
  </div>
  <div class="panel-head"><h2 class="panel-title">Error log</h2></div>
  <div class="panel-body form-stack">
    <label class="ep-check"><input type="checkbox" name="log_enabled"<?= $cfg['log_enabled'] ? ' checked' : '' ?>> Keep a log of errors</label>
    <label class="ep-check"><input type="checkbox" name="log_404"<?= $cfg['log_404'] ? ' checked' : '' ?>> Include 404 Not Found (can be many on a busy site)</label>
    <label class="f-label" style="max-width:260px">Keep entries for (days)<input type="number" name="retention_days" min="1" max="365" value="<?= (int) $cfg['retention_days'] ?>"></label>
    <p class="hint">Stored: code, method, address (passwords, tokens, keys and email addresses in the query are replaced with [redacted]), the referring site, first and last time, and a count. No IP addresses, cookies or form data. Old entries are removed by the scheduler (tools/cron.php).</p>
    <button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save options</button>
  </div>
</form>
<div class="panel panel-narrow" style=";margin-top:16px">
  <div class="panel-head"><h2 class="panel-title">Fallback pages for the web server</h2></div>
  <div class="panel-body">
    <p>500, 502, 503 and 504 errors can happen before this application runs (PHP stopped, database down, proxy or CDN timeout). For those, the web server shows plain files from <code>/errors/</code>. Apache uses them through <code>.htaccess</code>; for nginx or a CDN, see <code>docs/ERRORS.md</code>.</p>
    <ul class="ep-files"><?php foreach (ErrorPages::STATIC_CODES as $c): $f = ErrorPages::staticFile($c); ?><li><a href="<?= e(base_url('errors/' . $c . '.html')) ?>" target="_blank" rel="noopener">/errors/<?= $c ?>.html</a> — <?= is_file($f) ? 'written ' . e(date('j M Y, g:i A', (int) filemtime($f))) : '<strong>missing</strong>' ?></li><?php endforeach; ?></ul>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="publish_static"><input type="hidden" name="tab" value="options"><button class="btn" type="submit"><i class="fa-solid fa-upload" aria-hidden="true"></i>Publish fallback pages</button></form>
  </div>
</div>

<?php elseif ($tab === 'log'):
    $code  = (int) ($_GET['code'] ?? 0);
    $cat   = (string) ($_GET['cat'] ?? '');
    $kinds = ['content' => 'Content pages', 'feed' => 'Feeds', 'sitemap' => 'Sitemaps', 'asset' => 'Files and images', 'scanner' => 'Scanners and probes', 'admin' => 'Admin', 'api' => 'Scripts and APIs', 'other' => 'Other'];
    $kind  = isset($kinds[$_GET['kind'] ?? '']) ? (string) $_GET['kind'] : '';
    $state = in_array($_GET['state'] ?? '', ['open', 'resolved'], true) ? (string) $_GET['state'] : '';
    $q     = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
    $sort  = in_array($_GET['sort'] ?? '', ['count', 'first'], true) ? (string) $_GET['sort'] : 'last';
    // the status columns come with migration 202612070001; until it has run the log works as before
    $hasStatus = Database::select("SHOW COLUMNS FROM error_log_entries WHERE Field = 'resolved_at'") !== [];
    $where = []; $params = [];
    if (ErrorPages::known($code)) { $where[] = 'code = :c'; $params[':c'] = $code; }
    if (in_array($cat, ['client', 'auth', 'not_found', 'rate_limit', 'server', 'upstream'], true)) { $where[] = 'category = :cat'; $params[':cat'] = $cat; }
    if ($hasStatus && $kind !== '') { $where[] = 'kind = :kind'; $params[':kind'] = $kind; }
    if ($hasStatus && $state !== '') { $where[] = $state === 'open' ? 'resolved_at IS NULL' : 'resolved_at IS NOT NULL'; }
    if ($q !== '') { $where[] = '(url LIKE :q OR referrer LIKE :q2)'; $params[':q'] = $params[':q2'] = '%' . addcslashes($q, '%_\\') . '%'; }
    $w = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $total = (int) Database::scalar("SELECT COUNT(*) FROM error_log_entries {$w}", $params);
    $pg = paginate($total, 50, [25, 50, 100]);
    $order = ['count' => 'occurrences DESC, last_seen DESC', 'first' => 'first_seen DESC', 'last' => 'last_seen DESC'][$sort];
    $rows = Database::select("SELECT * FROM error_log_entries {$w} ORDER BY {$order} LIMIT {$pg['per_page']} OFFSET {$pg['offset']}", $params);
    // the summary counts what still fails: an address that answers 200 again (resolved) is history, not a current error
    $summary = Database::select('SELECT code, ' . ($hasStatus ? 'SUM(resolved_at IS NULL) AS urls, SUM(CASE WHEN resolved_at IS NULL THEN occurrences ELSE 0 END) AS hits, SUM(resolved_at IS NOT NULL) AS resolved, SUM(kind = \'scanner\' AND resolved_at IS NULL) AS scanners'
        : 'COUNT(*) AS urls, SUM(occurrences) AS hits, 0 AS resolved, 0 AS scanners') . ', MAX(last_seen) AS last FROM error_log_entries GROUP BY code ORDER BY code');
?>
<div class="panel">
  <div class="panel-head"><h2 class="panel-title">Summary</h2></div>
  <div class="panel-body tbl-wrap">
    <p class="hint">Each entry is the status this site really sent, recorded when the request ended. “Open” addresses still failed when last served or checked; “Resolved” ones answer without an error now (for example a tag that has a published story since). History is kept either way. Scanners asking for files this site never had (<code>/.env</code>, <code>/config.js</code>) are answered 404 on purpose.</p>
    <table class="tbl-cards">
    <caption class="sr-only">Errors by status code</caption>
    <thead><tr><th scope="col">Code</th><th scope="col">Meaning</th><th scope="col">Open addresses</th><th scope="col">Times seen (open)</th><?php if ($hasStatus): ?><th scope="col">Of these, scanners</th><th scope="col">Resolved</th><?php endif; ?><th scope="col">Last seen</th></tr></thead>
    <tbody><?php if ($summary === []): ?><tr><td colspan="7" class="muted" style="text-align:center;padding:24px">No errors logged.</td></tr><?php endif; foreach ($summary as $s): ?>
      <tr><td><a href="<?= e($back('log', ['code' => $s['code']])) ?>"><strong><?= (int) $s['code'] ?></strong></a></td><td><?= e(ErrorPages::CODES[(int) $s['code']][0] ?? '') ?></td><td><a href="<?= e($back('log', ['code' => $s['code'], 'state' => 'open'])) ?>"><?= number_format((int) $s['urls']) ?></a></td><td><?= number_format((int) $s['hits']) ?></td>
        <?php if ($hasStatus): ?><td><?= number_format((int) $s['scanners']) ?></td><td><a href="<?= e($back('log', ['code' => $s['code'], 'state' => 'resolved'])) ?>"><?= number_format((int) $s['resolved']) ?></a></td><?php endif; ?><td><?= e(fmt_date((string) $s['last'], 'M j, g:i A')) ?></td></tr>
    <?php endforeach; ?></tbody></table></div>
</div>
<div class="panel" style="margin-top:16px">
  <form method="get" class="cm-adm-filter" role="search" aria-label="Filter the error log">
    <input type="hidden" name="tab" value="log">
    <label class="f-label">Code<select name="code"><option value="">All</option><?php foreach (array_keys(ErrorPages::CODES) as $c): ?><option<?= $code === $c ? ' selected' : '' ?>><?= $c ?></option><?php endforeach; ?></select></label>
    <label class="f-label">Category<select name="cat"><option value="">All</option><?php foreach (['client' => 'Bad request', 'auth' => 'Access', 'not_found' => 'Not found / gone', 'rate_limit' => 'Rate limit', 'server' => 'Server', 'upstream' => 'Upstream'] as $k => $l): ?><option value="<?= $k ?>"<?= $cat === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></label>
    <?php if ($hasStatus): ?>
    <label class="f-label">Kind<select name="kind"><option value="">All</option><?php foreach ($kinds as $k => $l): ?><option value="<?= $k ?>"<?= $kind === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
    <label class="f-label">Status now<select name="state"><option value="">All</option><option value="open"<?= $state === 'open' ? ' selected' : '' ?>>Still failing</option><option value="resolved"<?= $state === 'resolved' ? ' selected' : '' ?>>Resolved</option></select></label>
    <?php endif; ?>
    <label class="f-label">Address contains<input type="search" name="q" value="<?= e($q) ?>"></label>
    <label class="f-label">Sort<select name="sort"><option value="last">Last seen</option><option value="count"<?= $sort === 'count' ? ' selected' : '' ?>>Most frequent</option><option value="first"<?= $sort === 'first' ? ' selected' : '' ?>>First seen</option></select></label>
    <button class="btn sm" type="submit">Apply</button>
  </form>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="tab" value="log">
    <div class="cm-adm-bulk">
      <?php if ($hasStatus): ?><button class="btn sm ghost" name="action" value="recheck_entries" type="submit" data-busy-label="Checking"><i class="fa-solid fa-rotate" aria-hidden="true"></i>Check selected again</button><?php endif; ?>
      <button class="btn sm ghost" name="action" value="delete_entries" type="submit">Delete selected</button>
      <button class="btn sm ghost" name="action" value="prune" type="submit">Remove entries older than <?= (int) $cfg['retention_days'] ?> days</button>
      <button class="btn sm danger" name="action" value="clear_log" type="submit" data-confirm="Delete the whole error log?">Clear log</button>
    </div>
    <div class="panel-body tbl-wrap"><table class="tbl-cards">
      <caption class="sr-only">Error log entries</caption>
      <thead><tr><th scope="col"><span class="sr-only">Select</span></th><th scope="col">Code</th><?php if ($hasStatus): ?><th scope="col">Now</th><th scope="col">Kind</th><?php endif; ?><th scope="col">Method</th><th scope="col">Address</th><th scope="col">Referrer</th><th scope="col">Count</th><th scope="col">First seen</th><th scope="col">Last seen</th></tr></thead>
      <tbody>
      <?php if ($rows === []): ?><tr><td colspan="10" class="muted" style="text-align:center;padding:24px">Nothing matches.</td></tr><?php endif; foreach ($rows as $r):
        $rk = (string) ($r['kind'] ?? '') !== '' ? (string) $r['kind'] : ErrorPages::kindOf((string) $r['url']);
        $now = isset($r['current_code']) ? (int) $r['current_code'] : 0; ?>
        <tr><td><input type="checkbox" name="ids[]" value="<?= (int) $r['id'] ?>" aria-label="Select entry <?= (int) $r['id'] ?>"></td>
          <td><span class="pill<?= (int) $r['code'] >= 500 ? ' p-rej' : '' ?>"><?= (int) $r['code'] ?></span></td>
          <?php if ($hasStatus): ?><td><?php if (!empty($r['resolved_at'])): ?><span class="pill p-pub" title="<?= e('Answered ' . ($now ?: 'without an error') . ' on ' . fmt_date((string) $r['resolved_at'], 'M j, g:i A')) ?>">Resolved<?= $now ? ' · ' . $now : '' ?></span><?php elseif ($now > 0 && !empty($r['checked_at'])): ?><span class="pill" title="<?= e('Checked ' . fmt_date((string) $r['checked_at'], 'M j, g:i A')) ?>"><?= $now ?></span><?php else: ?><span class="muted">Not checked</span><?php endif; ?></td>
          <td class="cm-adm-small"><?= e($kinds[$rk] ?? $rk) ?></td><?php endif; ?>
          <td><?= e((string) $r['method']) ?></td>
          <td style="max-width:380px;overflow-wrap:anywhere"><code><?= e(rawurldecode((string) $r['url'])) ?></code></td>
          <td style="max-width:220px;overflow-wrap:anywhere" class="cm-adm-small"><?= e(rawurldecode((string) ($r['referrer'] ?? ''))) ?: '—' ?></td>
          <td><?= number_format((int) $r['occurrences']) ?></td><td class="cm-adm-small"><?= e(fmt_date((string) $r['first_seen'], 'M j, g:i A')) ?></td><td class="cm-adm-small"><?= e(fmt_date((string) $r['last_seen'], 'M j, g:i A')) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
  </form>
  <?= admin_pager_bar($pg, 'error-pages.php', 'entries', [25, 50, 100]) ?>
</div>

<?php elseif ($tab === 'app'):
    $appErr = App\AppErrors::recent(200);
    $want = strtoupper(preg_replace('/[^A-Fa-f0-9]/', '', (string) ($_GET['ref'] ?? '')) ?? '');
?>
<div class="panel" id="app-errors">
  <div class="panel-head"><h2 class="panel-title">Application errors</h2>
    <?php if ($appErr !== []): ?><form method="post" style="margin-left:auto"><?= csrf_field() ?><input type="hidden" name="tab" value="app"><button class="btn sm danger" name="action" value="clear_app_errors" type="submit" data-confirm="Remove every application error record?">Clear records</button></form><?php endif; ?></div>
  <div class="panel-body">
    <p class="hint">When a page stops with an error (HTTP 500), the reason is recorded here with a reference code. Visitors see only the code; signed-in administrators see the reason on the error page itself. The records are in <code>storage/logs/app-errors.log</code>, which the web server never serves. No passwords or query values are stored.</p>
    <form method="get" class="cm-adm-filter" role="search" aria-label="Find an error by its reference"><input type="hidden" name="tab" value="app">
      <label class="f-label">Reference<input name="ref" value="<?= e($want) ?>" maxlength="8" autocapitalize="characters" spellcheck="false"></label><button class="btn sm" type="submit">Find</button></form>
    <?php if ($appErr === []): ?><p class="muted">No application errors recorded.</p><?php else: ?>
    <div class="tbl-wrap"><table class="tbl-cards">
      <caption class="sr-only">Recorded application errors, newest first</caption>
      <thead><tr><th scope="col">Reference</th><th scope="col">When</th><th scope="col">Request</th><th scope="col">Error</th><th scope="col">Where</th></tr></thead>
      <tbody><?php foreach ($appErr as $r): if ($want !== '' && $r['ref'] !== $want) { continue; } ?>
        <tr><td><code><?= e((string) $r['ref']) ?></code></td><td class="cm-adm-small"><?= e(fmt_date((string) $r['at'], 'M j, g:i:s A')) ?></td>
          <td style="max-width:260px;overflow-wrap:anywhere"><code><?= e((string) $r['method'] . ' ' . $r['path']) ?></code><?php if (!empty($r['query_keys'])): ?> <span class="cm-adm-small">?<?= e(implode('&', array_map('strval', $r['query_keys']))) ?></span><?php endif; ?></td>
          <td style="max-width:420px;overflow-wrap:anywhere"><strong><?= e((string) $r['class']) ?></strong>: <?= e((string) $r['message']) ?>
            <?php if (!empty($r['trace'])): ?><details><summary>Call stack</summary><pre style="white-space:pre-wrap;overflow-wrap:anywhere;font-size:12px"><?= e(implode("\n", array_map('strval', $r['trace']))) ?></pre></details><?php endif; ?></td>
          <td class="cm-adm-small" style="overflow-wrap:anywhere"><code><?= e((string) $r['where']) ?></code><br>PHP <?= e((string) $r['php']) ?> · CMS <?= e((string) $r['cms']) ?></td></tr>
      <?php endforeach; ?></tbody></table></div>
    <?php endif; ?>
  </div>
</div>

<?php elseif ($tab === 'security'): $sec = App\Security\Probes::summary(); $scfg = App\Security\Probes::cfg(); ?>
<div class="panel" id="security-events">
  <div class="panel-head"><h2 class="panel-title">Security events</h2>
    <form method="post" style="margin-left:auto"><?= csrf_field() ?><input type="hidden" name="tab" value="security"><button class="btn sm danger" name="action" value="security_clear" type="submit" data-confirm="Clear the counters and lift every temporary block?">Clear</button></form></div>
  <div class="panel-body">
    <p class="hint">Requests for software this site does not run (WordPress installers, phpMyAdmin, shells, <code>.env</code> and backup files) are answered with a short 404 or 403 before the site starts: no database, no session, no entry in the error log. They are counted here. After <?= (int) $scfg['probe_threshold'] ?> of them from one address within <?= (int) $scfg['probe_window'] ?> seconds, that address is refused with HTTP 429 for <?= (int) round($scfg['probe_block_seconds'] / 60) ?> minutes (longer for repeats, at most <?= (int) round($scfg['probe_block_max'] / 60) ?> minutes, never permanent), but only when its address can be trusted: behind a proxy or CDN that is not listed in <code>app.trusted_proxies</code> nobody is blocked. Settings: <code>security</code> in config/config.php.</p>
    <p><strong><?= number_format($sec['total_24h']) ?></strong> probe(s) today and yesterday · <strong><?= (int) $sec['blocked'] ?></strong> address(es) blocked now</p>
    <?php if ($sec['families'] === []): ?><p class="muted">No probes recorded.</p><?php else: ?>
    <div class="tbl-wrap"><table class="tbl-cards"><caption class="sr-only">Probes by kind</caption>
      <thead><tr><th scope="col">Kind</th><th scope="col">Total</th><th scope="col">Answers</th><th scope="col">First seen</th><th scope="col">Last seen</th><th scope="col">Latest path</th></tr></thead>
      <tbody><?php foreach ($sec['families'] as $name => $f): ?>
        <tr><td><strong><?= e((string) $name) ?></strong></td><td><?= number_format((int) $f['count']) ?></td><td><?= e(implode(', ', array_map(static fn ($c, $n) => $c . ' × ' . $n, array_keys((array) ($f['codes'] ?? [])), (array) ($f['codes'] ?? [])))) ?></td>
          <td class="cm-adm-small"><?= e(date('M j, g:i A', (int) ($f['first'] ?? 0))) ?></td><td class="cm-adm-small"><?= e(date('M j, g:i A', (int) ($f['last'] ?? 0))) ?></td><td><code><?= e((string) ($f['sample'] ?? '')) ?></code></td></tr>
      <?php endforeach; ?></tbody></table></div>
    <?php endif; ?>
    <?php if ($sec['ips'] !== []): ?>
    <h3>Addresses</h3>
    <div class="tbl-wrap"><table class="tbl-cards"><caption class="sr-only">Addresses that sent probes</caption>
      <thead><tr><th scope="col">Address</th><th scope="col">Probes</th><th scope="col">Last</th><th scope="col">Status</th><th scope="col"></th></tr></thead>
      <tbody><?php foreach ($sec['ips'] as $i): ?>
        <tr><td><code><?= e((string) $i['ip']) ?></code></td><td><?= number_format((int) $i['count']) ?></td><td class="cm-adm-small"><?= e(date('M j, g:i A', (int) ($i['last'] ?? 0))) ?></td>
          <td><?= !empty($i['blocked']) ? '<span class="pill p-rej">Blocked until ' . e(date('g:i A', (int) $i['blocked_until'])) . '</span>' : '<span class="pill">Counted</span>' ?></td>
          <td><?php if (!empty($i['blocked'])): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="tab" value="security"><input type="hidden" name="ip" value="<?= e((string) $i['ip']) ?>"><button class="btn sm ghost" name="action" value="security_unblock" type="submit">Unblock</button></form><?php endif; ?></td></tr>
      <?php endforeach; ?></tbody></table></div>
    <?php endif; ?>
  </div>
</div>

<?php else: $last = json_decode((string) (App\Settings::raw('error_checks_last') ?? ''), true); ?>
<div class="panel">
  <div class="panel-head"><h2 class="panel-title">HTTP status checks</h2>
    <form method="post" style="margin-left:auto"><?= csrf_field() ?><input type="hidden" name="action" value="run_checks"><input type="hidden" name="tab" value="checks"><button class="btn sm" type="submit"><i class="fa-solid fa-play" aria-hidden="true"></i>Run checks now</button></form></div>
  <div class="panel-body">
    <p class="hint">Sends real requests to <?= e(rtrim(base_url(), '/')) ?> and compares the status code and headers. A check that gets no answer is shown as "not tested". The same checks run from the command line: <code>php tools/http-status-check.php URL</code>.</p>
    <?php if (!is_array($last)): ?><p class="muted">Not tested yet.</p><?php else: ?>
    <p><strong><?= (int) $last['pass'] ?> passed</strong>, <?= (int) $last['fail'] ?> failed, <?= (int) $last['skip'] ?> not tested &middot; <?= e(fmt_date((string) $last['ran_at'], 'M j, Y g:i A')) ?></p>
    <div class="tbl-wrap"><table class="tbl-cards">
      <caption class="sr-only">Result of the last status check</caption>
      <thead><tr><th scope="col">Check</th><th scope="col">Expected</th><th scope="col">Got</th><th scope="col">Result</th><th scope="col">Note</th></tr></thead>
      <tbody><?php foreach ($last['checks'] as $c): ?><tr><td><?= e($c['name']) ?></td><td><?= e($c['expect']) ?></td><td><?= e($c['got']) ?></td>
        <td><?= $c['state'] === 'pass' ? '<span class="pill p-pub">Valid</span>' : ($c['state'] === 'fail' ? '<span class="pill p-rej">Error</span>' : '<span class="pill">Not tested</span>') ?></td><td class="cm-adm-small"><?= e($c['note']) ?></td></tr><?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/foot.php';
