<?php

declare(strict_types=1);

/**
 * System (admin only): health checks read from this server, cache management, and the activity log
 * (media library events and SEO / scheduler events in one list).
 */
require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Database;
use App\ImageEngine;
use App\Media;
use App\MediaJobs;

Auth::requireRole('admin');
$tab = in_array($_GET['tab'] ?? '', ['cache', 'logs'], true) ? (string) $_GET['tab'] : 'health';
$cacheDir = APP_ROOT . '/storage/cache';

/** Files and bytes in a folder (non-recursive unless $deep). */
$sizeOf = static function (string $dir, string $pattern = '*', bool $deep = false): array {
    $n = 0;
    $b = 0;
    if (!is_dir($dir)) { return [0, 0]; }
    if ($deep) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile()) { $n++; $b += $f->getSize(); }
        }
        return [$n, $b];
    }
    foreach (glob($dir . '/' . $pattern) ?: [] as $f) {
        if (is_file($f)) { $n++; $b += (int) filesize($f); }
    }
    return [$n, $b];
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    $msg = '';
    switch ((string) ($_POST['action'] ?? '')) {
        case 'clear_data':
            $n = 0;
            foreach (glob($cacheDir . '/*.cache') ?: [] as $f) {
                if (!preg_match('/^(api_rl_|pwreset_)/', basename($f)) && @unlink($f)) { $n++; }   // rate-limit counters stay
            }
            App\PageCache::flush('admin: clear cache');   // the cached public pages (storage/cache/pages) become stale too
            $n += App\PageCache::status()['files'];
            $msg = $n . ' cached page and data file(s) cleared. They are rebuilt on the next visit.';
            break;
        case 'clear_purifier':
            $n = 0;
            if (is_dir($cacheDir . '/htmlpurifier')) {
                foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cacheDir . '/htmlpurifier', FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
                    $f->isDir() ? @rmdir($f->getPathname()) : (@unlink($f->getPathname()) && $n++);
                }
            }
            $msg = $n . ' HTML sanitiser cache file(s) removed.';
            break;
        case 'sitemaps':
            App\SitemapStore::dirtyAll();
            $msg = 'Every sitemap and feed is marked for rebuilding; they are regenerated on the next request or cron run.';
            break;
        case 'repair':                                    // Data integrity: one relationship at a time, on purpose
            $key = (string) ($_POST['key'] ?? '');
            try {
                if ($key === 'credits') {
                    $msg = App\Integrity::repairCredits() . ' missing primary-author credit(s) added.';
                } else {
                    $n = App\Integrity::repair($key);
                    $msg = 'Repaired: ' . $n . ' row(s) changed, and the foreign key was added where possible.';
                }
            } catch (Throwable $e) {
                error_log('[integrity] repair ' . $key . ': ' . $e->getMessage());
                $msg = 'The repair failed; nothing was changed. Details are in the PHP error log.';
            }
            break;
        case 'engines':
            @unlink($cacheDir . '/media-ffmpeg-caps.json');
            $msg = 'Image library detection reset; it runs again on the next image job.';
            break;
    }
    App\SeoLog::add('info', 'cache', $msg !== '' ? $msg : 'Cache action');
    $_SESSION['_admin_flash'] = $msg;
    redirect(base_url('admin/system.php?tab=' . $tab));
}
$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

$adminTitle  = ['health' => 'System Health', 'cache' => 'Cache Management', 'logs' => 'Activity Logs'][$tab];
$adminActive = 'system-' . $tab;
require __DIR__ . '/includes/head.php';
?>
<div class="page-head"><div><h1><?= e($adminTitle) ?></h1><p><?= $tab === 'logs' ? 'Media library, SEO and scheduler events, newest first.' : ($tab === 'cache' ? 'Cached pages and data are rebuilt automatically; clear them after changing templates or when something looks out of date.' : 'Checks read from this server just now.') ?></p></div></div>
<nav class="tabs" aria-label="System sections">
  <?php foreach (['health' => ['System Health', 'fa-heart-pulse'], 'cache' => ['Cache Management', 'fa-database'], 'logs' => ['Activity Logs', 'fa-clock-rotate-left']] as $k => [$l, $ic]): ?>
  <a href="system.php<?= $k !== 'health' ? '?tab=' . $k : '' ?>"<?= $tab === $k ? ' class="on" aria-current="page"' : '' ?>><i class="fa-solid <?= $ic ?>" aria-hidden="true"></i><?= $l ?></a>
  <?php endforeach; ?>
  <a href="hosting.php"><i class="fa-solid fa-server" aria-hidden="true"></i>Hosting &amp; Server</a>
  <a href="backups.php"><i class="fa-solid fa-box-archive" aria-hidden="true"></i>Backup &amp; Restore</a>
</nav>
<?php if ($flash): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>

<?php if ($tab === 'health'):
    $checks = [];
    $add = static function (string $group, string $name, string $state, string $detail) use (&$checks): void { $checks[$group][] = [$name, $state, $detail]; };
    $add('Server', 'PHP version', version_compare(PHP_VERSION, '8.1.0', '>=') ? 'ok' : 'bad', PHP_VERSION . ' (8.1 or newer required)');
    $dbv = (string) Database::scalar('SELECT VERSION()');
    $add('Server', 'Database', 'ok', 'MySQL / MariaDB ' . $dbv);
    $add('Server', 'Memory limit', 'info', (string) ini_get('memory_limit'));
    $add('Server', 'Error display', ini_get('display_errors') && !in_array(strtolower((string) ini_get('display_errors')), ['0', 'off', 'stderr'], true) ? 'warn' : 'ok', ini_get('display_errors') ? 'display_errors is on: switch it off on the live site' : 'Errors are not shown to visitors');
    $free = @disk_free_space(APP_ROOT);
    $add('Server', 'Free disk space', $free !== false && $free < 1073741824 ? 'warn' : 'ok', $free !== false ? Media::humanBytes((int) $free) : 'Unknown');
    foreach (['pdo_mysql' => 'Database driver', 'mbstring' => 'Unicode text', 'fileinfo' => 'File type detection (uploads)', 'exif' => 'Photo orientation and camera data', 'zip' => 'ZIP downloads', 'curl' => 'Outgoing HTTP checks'] as $ext => $why) {
        $req = in_array($ext, ['pdo_mysql', 'mbstring', 'fileinfo'], true);
        $add('PHP extensions', $ext, extension_loaded($ext) ? 'ok' : ($req ? 'bad' : 'info'), (extension_loaded($ext) ? 'Installed' : 'Not installed') . ' · ' . $why);
    }
    // Image processing: read from the PHP process serving this page (the web server's runtime, not the CLI)
    $img = ImageEngine::environment();
    $names = ['imagick' => 'Imagick', 'gd' => 'GD', 'ffmpeg' => 'ffmpeg', '' => 'None'];
    $fmts = static fn (array $l): string => $l === [] ? 'none' : strtoupper(implode(', ', $l));
    $G = 'Image processing';
    $add($G, 'PHP version', 'info', $img['php'] . ' · ' . $img['sapi'] . ' · ' . $img['binary'] . ($img['loadable'] ? '' : ' (cannot load extensions)'));
    $add($G, 'Imagick extension', $img['imagick'] ? 'ok' : ($img['any'] ? 'warn' : 'bad'), $img['imagick'] ? 'Available' . ($img['imagick_version'] !== '' ? ' · ImageMagick ' . $img['imagick_version'] : '') : 'Not available' . ($img['any'] ? ' · images are processed with the fallback engine' : ''));
    $add($G, 'ImageMagick', $img['imagemagick'] !== '' ? ($img['imagick'] ? 'ok' : 'info') : 'info', $img['imagemagick'] !== '' ? 'Available: ' . $img['imagemagick'] : 'Not available');
    $add($G, 'GD extension', $img['gd'] ? ($img['gd_formats']['write'] !== [] && in_array('jpg', $img['gd_formats']['read'], true) ? 'ok' : 'warn') : 'info', $img['gd'] ? 'Available ' . $img['gd_version'] . ' · reads ' . $fmts($img['gd_formats']['read']) . ' · writes ' . $fmts($img['gd_formats']['write']) : 'Not available');
    $add($G, 'ffmpeg', 'info', $img['ffmpeg'] !== '' ? 'Available: ' . $img['ffmpeg'] . ' · reads ' . $fmts(ImageEngine::caps()['ffmpeg']['read']) . ' · writes ' . $fmts(ImageEngine::caps()['ffmpeg']['write']) : 'Not available');
    $add($G, 'Active image engine', $img['active'] !== '' ? 'ok' : 'bad', $img['active'] !== '' ? $names[$img['active']] . ($img['photo_engine'] !== '' ? ' (processes JPEG photos)' : ' (cannot process JPEG photos)') : 'None: uploads are stored as uploaded, without resizing or WebP copies');
    $add($G, 'WebP support', $img['webp'] !== '' ? 'ok' : 'warn', $img['webp'] !== '' ? 'Available via ' . $names[$img['webp']] : 'Not available: images are delivered in their uploaded format');
    $add($G, 'AVIF support', $img['avif'] !== '' ? 'ok' : 'info', $img['avif'] !== '' ? 'Available via ' . $names[$img['avif']] : 'Not available');
    $add('Media', 'Upload limit', 'info', Media::humanBytes(App\MediaSettings::maxBytes()) . ' per file');
    foreach (['assets/uploads' => 'Uploads', 'storage/cache' => 'Cache', Media::TRASH => 'Media Trash'] as $dir => $l) {
        $abs = APP_ROOT . '/' . $dir;
        if (!is_dir($abs)) { @mkdir($abs, 0775, true); }
        $add('Media', $l . ' folder writable', is_writable($abs) ? 'ok' : 'bad', '/' . $dir);
    }
    $j = MediaJobs::counts();
    $add('Media', 'Background jobs', $j['failed'] > 0 ? 'warn' : 'ok', $j['pending'] . ' waiting, ' . $j['processing'] . ' running, ' . $j['failed'] . ' failed');
    $cron = (string) (App\Settings::raw('seo_cron_last') ?? '');
    $age = $cron !== '' ? time() - (int) strtotime($cron) : null;
    $add('Scheduler', 'Cron (tools/cron.php)', $age === null ? 'warn' : ($age > 3600 ? 'warn' : 'ok'), $age === null ? 'No run recorded. Page requests run scheduled work as a fallback.' : 'Last run ' . fmt_date($cron, 'j M Y, H:i') . ($age > 3600 ? ' (more than an hour ago)' : ''));
    $mc = (string) (App\Settings::raw('media_cleanup_last') ?? '');
    $add('Scheduler', 'Media Trash cleanup', $mc === '' ? 'info' : 'ok', $mc === '' ? 'Not run yet' : 'Last run ' . fmt_date($mc, 'j M Y, H:i'));
    // website addresses: one configured base URL drives links, assets, uploads, admin, sitemaps and canonical URLs
    $cfgBase = (string) config('app.base_url', '');
    $setBase = (string) (App\Settings::raw('site_url') ?? '');
    $G = 'Website addresses';
    $add($G, 'Site address', $setBase !== '' || $cfgBase !== '' ? 'ok' : 'warn', base_url() . ' (' . ($setBase !== '' ? 'Settings → Site URL' : ($cfgBase !== '' ? 'config/config.php app.base_url' : 'detected from the request: set it in Settings')) . ')');
    $add($G, 'Canonical address', App\Seo::isLocalHost((string) parse_url(App\Seo::origin(), PHP_URL_HOST)) ? 'warn' : 'ok', App\Seo::origin() . ' (sitemaps, canonical tags, structured data; an unknown Host header never changes it)');
    $sub = (string) parse_url(base_url(), PHP_URL_PATH);
    $add($G, 'Installation folder', 'info', $sub === '' || $sub === '/' ? 'Domain root' : $sub . ' (a subfolder: set RewriteBase ' . rtrim($sub, '/') . '/ in .htaccess)');
    $proxyHttps = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    $add($G, 'HTTPS detection', (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || $proxyHttps ? 'ok' : (str_starts_with(base_url(), 'https://') ? 'warn' : 'info'),
        (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'This request came over HTTPS' : ($proxyHttps ? 'HTTPS ended at a proxy (X-Forwarded-Proto)' : 'This request came over plain HTTP'));
    $add($G, 'Assets, uploads, admin', 'info', asset('') . ' · ' . base_url('assets/uploads/') . ' · ' . base_url('admin/'));
    // errors: shown to administrators here, never to visitors
    $logFile = (string) ini_get('error_log');
    $recent = [];
    if ($logFile !== '' && is_readable($logFile) && ($fh = @fopen($logFile, 'rb'))) {
        $size = (int) filesize($logFile);
        fseek($fh, max(0, $size - 65536));
        $lines = array_filter(explode("\n", (string) stream_get_contents($fh)));
        fclose($fh);
        $recent = array_slice(array_values(array_filter($lines, static fn ($l) => (bool) preg_match('/(Fatal|Warning|Error|Exception|\[seo\]|\[backup\]|\[integrity\])/i', $l))), -5);
    }
    $add('Errors', 'PHP error log', $logFile === '' ? 'warn' : 'ok', $logFile === '' ? 'No error_log set: errors go to the web server log' : 'Errors are written to the server log (' . basename($logFile) . '), not shown to visitors');
    foreach ($recent as $l) { $add('Errors', 'Recent entry', 'info', mb_substr(str_replace(APP_ROOT, '…', $l), 0, 240)); }
    $sd = App\SitemapDiagnostics::last();
    $sdBad = $sd === null ? null : count(array_filter((array) $sd['checks'], static fn ($c) => $c[0] === 'fail'));
    $add('SEO', 'Sitemap diagnostics', $sd === null ? 'info' : ($sdBad === 0 ? 'ok' : 'bad'), $sd === null ? 'Not run yet: SEO → Sitemap Manager → Run diagnostics' : ($sdBad === 0 ? 'No problems at the last run' : $sdBad . ' problem(s) at the last run') . ($sd !== null ? ' (' . fmt_date((string) $sd['at'], 'j M Y, H:i') . ')' : ''));
    $usingDefault = password_verify('Admin@12345', (string) Database::scalar('SELECT password_hash FROM users WHERE id = :id', [':id' => (int) Auth::id()]));
    $add('Security', 'Your password', $usingDefault ? 'bad' : 'ok', $usingDefault ? 'You still use the shipped default password' : 'Not the default');
    $add('Security', 'HTTPS', (str_starts_with(base_url(), 'https://') ? 'ok' : 'warn'), base_url());
    $labels = ['ok' => ['p-pub', 'OK'], 'warn' => ['p-pend', 'Check'], 'bad' => ['p-rej', 'Problem'], 'info' => ['p-draft', 'Info']];
?>
<div class="sys-grid">
  <?php foreach ($checks as $group => $rows): ?>
  <section class="panel" aria-labelledby="h<?= e(md5($group)) ?>">
    <div class="panel-head"><h2 class="panel-title" id="h<?= e(md5($group)) ?>"><?= e($group) ?></h2></div>
    <ul class="list-r sys-list"><?php foreach ($rows as [$n, $s, $d]): ?><li><span class="tx"><?= e($n) ?><small><?= e($d) ?></small></span><span class="pill <?= $labels[$s][0] ?>"><?= $labels[$s][1] ?></span></li><?php endforeach; ?></ul>
  </section>
  <?php endforeach; ?>
</div>
<section class="panel sys-integrity" aria-labelledby="hInteg">
  <div class="panel-head"><h2 class="panel-title" id="hInteg">Data integrity</h2></div>
  <ul class="list-r sys-list"><?php foreach (App\Integrity::report() as [$n, $s, $d, $fix]): ?><li><span class="tx"><?= e($n) ?><small><?= e($d) ?></small></span>
    <span class="sys-act"><?php if ($fix !== ''): ?><form method="post" data-confirm="<?= e($fix === 'credits' ? 'Add the missing primary-author credits?' : 'Repair this relationship? Links to missing records are removed or cleared; no article, category or file is deleted.') ?>"><?= csrf_field() ?><input type="hidden" name="action" value="repair"><input type="hidden" name="key" value="<?= e($fix) ?>"><button class="btn sm ghost" type="submit">Repair</button></form><?php endif; ?><span class="pill <?= $labels[$s][0] ?>"><?= $labels[$s][1] ?></span></span></li><?php endforeach; ?></ul>
</section>
<?php if ($img['recommend'] !== []): ?>
<section class="panel" aria-labelledby="hImgRec">
  <div class="panel-head"><h2 class="panel-title" id="hImgRec">Image processing: recommendations</h2></div>
  <div class="panel-body form-stack">
    <ul class="sys-rec"><?php foreach ($img['recommend'] as $r): ?><li><?= e($r) ?></li><?php endforeach; ?></ul>
    <p class="hint">Run these on the server as an administrator (the CMS never runs them). Detected system: <?= e($img['os']) ?>.</p>
    <?php foreach (array_filter(['imagick' => !$img['imagick'] ? 'Imagick (preferred)' : '', 'gd' => !$img['gd'] || $img['gd_formats']['write'] === [] || !in_array('jpg', $img['gd_formats']['read'], true) ? 'GD (fallback)' : '']) as $k => $label): ?>
    <div><h3 class="sub-h"><?= e($label) ?></h3><pre class="sys-cmd" tabindex="0"><?= e($img['install'][$k]) ?></pre></div>
    <?php endforeach; ?>
    <p>Then: <?= e($img['restart']) ?> Open <a href="system.php?tab=cache">Cache</a> and press <b>Detect again</b>.</p>
  </div>
</section>
<?php endif; ?>

<?php elseif ($tab === 'cache'):
    [$dn, $db] = $sizeOf($cacheDir, '*.cache');
    [$pn, $pb] = $sizeOf($cacheDir . '/htmlpurifier', '*', true);
    [$sn, $sb] = $sizeOf(App\SitemapStore::dir(), '*', true);
    $dirty = count(App\SitemapStore::dirtyMap());
?>
<div class="sys-grid">
  <section class="panel"><div class="panel-head"><h2 class="panel-title">Pages and data</h2></div><div class="panel-body form-stack">
    <p><?= number_format($dn) ?> file(s), <?= e(Media::humanBytes($db)) ?>. Home page blocks, menus, rendered pages and API answers.</p>
    <form method="post" data-confirm="Clear the page and data cache?"><?= csrf_field() ?><input type="hidden" name="action" value="clear_data"><button class="btn" type="submit"><i class="fa-solid fa-broom" aria-hidden="true"></i>Clear page and data cache</button></form></div></section>
  <section class="panel"><div class="panel-head"><h2 class="panel-title">Sitemaps and feeds</h2></div><div class="panel-body form-stack">
    <p><?= number_format($sn) ?> file(s), <?= e(Media::humanBytes($sb)) ?><?= $dirty > 0 ? ' · ' . $dirty . ' section(s) waiting to be rebuilt' : ' · all up to date' ?>.</p>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="sitemaps"><button class="btn ghost" type="submit"><i class="fa-solid fa-sitemap" aria-hidden="true"></i>Rebuild all sitemaps and feeds</button></form></div></section>
  <section class="panel"><div class="panel-head"><h2 class="panel-title">HTML sanitiser</h2></div><div class="panel-body form-stack">
    <p><?= number_format($pn) ?> file(s), <?= e(Media::humanBytes($pb)) ?>. Definitions used to clean article HTML.</p>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="clear_purifier"><button class="btn ghost" type="submit">Clear sanitiser cache</button></form></div></section>
  <section class="panel"><div class="panel-head"><h2 class="panel-title">Image libraries</h2></div><div class="panel-body form-stack">
    <p><?= e(ImageEngine::describe()) ?></p>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="engines"><button class="btn ghost" type="submit">Detect again</button></form><p class="hint">Use after installing Imagick, a newer GD or ffmpeg.</p></div></section>
</div>

<?php else:
    $src = in_array($_GET['source'] ?? '', ['media', 'seo'], true) ? (string) $_GET['source'] : '';
    $lvl = in_array($_GET['level'] ?? '', ['info', 'success', 'warning', 'error'], true) ? (string) $_GET['level'] : '';
    $parts = [];
    if ($src !== 'seo') { $parts[] = "SELECT 'media' AS src, l.level, l.action AS event, l.message, l.media_id, l.created_at, u.name FROM media_log l LEFT JOIN users u ON u.id = l.user_id"; }
    if ($src !== 'media') { $parts[] = "SELECT 'seo' AS src, s.level, s.event, s.message, NULL AS media_id, s.created_at, u.name FROM seo_log s LEFT JOIN users u ON u.id = s.user_id"; }
    $sql = 'SELECT * FROM (' . implode(' UNION ALL ', $parts) . ') x' . ($lvl !== '' ? ' WHERE x.level = :l' : '');
    $p = $lvl !== '' ? [':l' => $lvl] : [];
    $total = (int) Database::scalar('SELECT COUNT(*) FROM (' . $sql . ') c', $p);
    $pg = paginate($total, 50, [25, 50, 100]);
    $rows = Database::select($sql . ' ORDER BY created_at DESC LIMIT ' . $pg['per_page'] . ' OFFSET ' . $pg['offset'], $p);
    $mids = array_values(array_unique(array_filter(array_map(static fn (array $r): int => (int) $r['media_id'], $rows))));
    $liveMedia = $mids === [] ? [] : array_flip(array_map('intval', array_column(Database::select('SELECT id FROM media WHERE id IN (' . implode(',', $mids) . ')'), 'id')));   // log entries outlive deleted files
?>
<form method="get" class="filters" action="system.php"><input type="hidden" name="tab" value="logs">
  <label class="sr-only" for="lSrc">Source</label><select id="lSrc" name="source" data-autosubmit-field><option value="">All sources</option><option value="media"<?= $src === 'media' ? ' selected' : '' ?>>Media library</option><option value="seo"<?= $src === 'seo' ? ' selected' : '' ?>>SEO and scheduler</option></select>
  <label class="sr-only" for="lLvl">Level</label><select id="lLvl" name="level" data-autosubmit-field><option value="">All levels</option><?php foreach (['info', 'success', 'warning', 'error'] as $l): ?><option value="<?= $l ?>"<?= $lvl === $l ? ' selected' : '' ?>><?= ucfirst($l) ?></option><?php endforeach; ?></select>
  <noscript><button class="btn ghost sm" type="submit">Apply</button></noscript>
</form>
<div class="panel">
  <?php if ($rows === []): ?><div class="empty"><p>No events.</p></div><?php else: ?>
  <div class="tbl-wrap"><table class="tbl-cards" data-nosort aria-label="Activity log"><thead><tr><th scope="col">When</th><th scope="col">Source</th><th scope="col">Level</th><th scope="col">Event</th><th scope="col">Message</th><th scope="col">User</th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?>
    <tr><td><?= e(fmt_date((string) $r['created_at'], 'j M Y, H:i')) ?></td><td><?= $r['src'] === 'media' ? 'Media' : 'SEO' ?></td>
      <td><span class="pill <?= ['error' => 'p-rej', 'warning' => 'p-pend', 'success' => 'p-pub'][$r['level']] ?? 'p-draft' ?>"><?= e(ucfirst((string) $r['level'])) ?></span></td>
      <td><?= e((string) $r['event']) ?></td>
      <td class="ls-title"><?= e((string) $r['message']) ?><?php if ($r['media_id']): ?> <?= isset($liveMedia[(int) $r['media_id']]) ? '<a href="media-item.php?id=' . (int) $r['media_id'] . '">File #' . (int) $r['media_id'] . '</a>' : 'File #' . (int) $r['media_id'] . ' <span class="muted">(deleted)</span>' ?><?php endif; ?></td>
      <td><?= e((string) ($r['name'] ?? '—')) ?></td></tr>
  <?php endforeach; ?></tbody></table></div>
  <?php endif; ?>
</div>
<?= admin_pager_bar($pg, 'system.php', 'events', [25, 50, 100]) ?>
<?php endif; ?>
<?php require __DIR__ . '/includes/foot.php';
