<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Database;
use App\ErrorPages;
use App\Media;

Auth::requireRole('admin');

$tab  = in_array($_GET['tab'] ?? '', ['pages', 'options', 'security'], true) ? (string) $_GET['tab'] : 'pages';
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
            foreach (['show_search', 'show_popular', 'show_trending', 'show_contact'] as $k) {
                $cfg[$k] = isset($_POST[$k]);
            }
            $cfg['retry_after'] = ['429' => max(1, min(86400, (int) ($_POST['retry_429'] ?? 60))), '503' => max(1, min(86400, (int) ($_POST['retry_503'] ?? 120)))];
            ErrorPages::save($cfg);
            $msg = 'Options saved.';
            break;
        case 'publish_static':
            $r = ErrorPages::writeStatic();
            $msg = in_array(false, $r, true) ? 'Some files could not be written. Check that the errors/ folder is writable.' : 'Fallback pages written to /errors/ (500, 502, 503, 504).';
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
$tabs = ['pages' => ['Page texts', 'fa-file-lines'], 'options' => ['Options', 'fa-sliders'], 'security' => ['Security events', 'fa-shield-halved']];
?>
<div class="page-head">
  <div><h1>Error Pages</h1><p>What visitors see when a page cannot be shown, and the security events that block scanners.</p></div>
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

<?php endif; ?>
<?php require __DIR__ . '/includes/foot.php';
