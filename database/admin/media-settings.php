<?php

declare(strict_types=1);

/** Media Settings (admin only): upload limits, optimisation, sizes, retention, formats, defaults; image engines; background jobs. */
require __DIR__ . '/includes/guard.php';
require __DIR__ . '/includes/media-nav.php';

use App\Auth;
use App\Database;
use App\ImageEngine;
use App\Media;
use App\MediaJobs;
use App\MediaSettings;

Auth::requireRole('admin');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    $msg = '';
    switch ((string) ($_POST['action'] ?? '')) {
        case 'save':
            $reset = MediaSettings::save($_POST);
            Media::log(null, 'settings', 'Media settings saved.');
            $msg = 'Settings saved. They apply to new uploads and new jobs; existing files are not changed.' . ($reset ? ' Reset to the default because the value was outside the allowed range: ' . implode(', ', $reset) . '.' : '');
            break;
        case 'run':
            $ran = MediaJobs::run(25, 20.0);
            $ok = count(array_filter($ran, static fn ($j) => $j['status'] === 'completed'));
            $msg = count($ran) . ' job(s) run: ' . $ok . ' completed, ' . (count($ran) - $ok) . ' failed or retrying.';
            break;
        case 'retry':
            $msg = MediaJobs::retry((int) ($_POST['job'] ?? 0)) ? 'Job queued again.' : 'Only failed jobs can be retried.';
            break;
        case 'retry_all':
            $n = Database::execute("UPDATE media_jobs SET status = 'pending', attempts = 0, error = NULL, available_at = NOW(), finished_at = NULL WHERE status = 'failed'");
            $msg = $n . ' failed job(s) queued again.';
            break;
        case 'import':
            $r = Media::importExisting(Auth::id());
            $msg = $r['added'] . ' existing file(s) registered in the library (their addresses are unchanged). ' . $r['skipped'] . ' skipped (already registered, sizes, or not images).';
            break;
        case 'scan_all':
            $n = 0;
            foreach (Database::select("SELECT id FROM media WHERE status = 'active'") as $r) { MediaJobs::enqueue('usage', (int) $r['id'], [], 'scan-all', Auth::id()); $n++; }
            $msg = 'Usage check queued for ' . $n . ' file(s).';
            break;
        case 'regen_all':
            $n = 0;
            foreach (Database::select("SELECT id FROM media WHERE status = 'active' AND type = 'image' AND COALESCE(format, '') <> 'svg' AND COALESCE(animated, 0) = 0") as $r) { MediaJobs::enqueue('derivatives', (int) $r['id'], [], 'regen-all', Auth::id()); $n++; }
            $msg = 'Responsive sizes queued for ' . $n . ' image(s). Existing files keep working while the jobs run.';
            break;
        case 'optimize_all':
            $n = 0;
            foreach (Database::select("SELECT id FROM media WHERE status = 'active' AND type = 'image' AND optimize_status IN ('none','failed') AND COALESCE(format, '') <> 'svg' AND COALESCE(animated, 0) = 0") as $r) { MediaJobs::enqueue('optimize', (int) $r['id'], [], 'opt-all', Auth::id()); $n++; }
            $msg = 'Optimisation queued for ' . $n . ' image(s).';
            break;
        case 'ffmpeg_install':                                   // download (pinned, checksum-verified), test, install
            $r = App\FfmpegInstaller::install();
            if (!$r['ok']) { $_SESSION['_admin_flash_err'] = 'ffmpeg was not installed: ' . $r['message']; }
            $msg = $r['ok'] ? $r['message'] . ' Video processing for web stories and the ffmpeg image fallback are now available.' : '';
            break;
        case 'ffmpeg_remove':
            App\FfmpegInstaller::remove();
            $msg = 'The ffmpeg copy installed by the CMS was removed.';
            break;
    }
    if ($msg !== '') { $_SESSION['_admin_flash'] = $msg; }
    redirect(base_url('admin/media-settings.php'));
}

$caps = ImageEngine::caps();
$jobs = MediaJobs::counts();
$jobFilter = (string) ($_GET['jobs'] ?? '');
$recent = MediaJobs::recent(40, $jobFilter);
$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);
$cronLast = (string) (App\Settings::raw('seo_cron_last') ?? '');
$groups = [
    'Uploads'        => ['media_max_upload_mb', 'media_max_megapixels', 'media_allow_avif', 'media_allow_svg', 'media_allow_video', 'media_allow_docs'],
    'Optimisation'   => ['media_auto_optimize', 'media_auto_webp', 'media_webp_quality', 'media_max_width'],
    'Responsive sizes' => ['media_size_thumb', 'media_size_small', 'media_size_medium', 'media_size_large'],
    'Trash and cleanup' => ['media_keep_originals', 'media_trash_hours', 'media_cleanup_minutes'],
    'Watermark'      => ['media_wm_enabled', 'media_wm_image', 'media_wm_text', 'media_wm_position', 'media_wm_opacity', 'media_wm_size', 'media_wm_min_width', 'media_wm_video'],
    'Galleries'      => ['media_gallery_status', 'media_gallery_layout'],
    'Metadata defaults' => ['media_default_credit', 'media_default_license'],
];
$enumLabels = ['none' => 'None (text only)', 'site_logo' => 'Site logo', 'light_logo' => 'Light logo (for dark photos)', 'bottom-right' => 'Bottom right', 'bottom-left' => 'Bottom left', 'top-right' => 'Top right', 'top-left' => 'Top left', 'center' => 'Centre', 'draft' => 'Draft', 'public' => 'Public', 'private' => 'Private', 'grid' => 'Grid', 'masonry' => 'Masonry', 'carousel' => 'Carousel'] + MediaSettings::LICENSES;

$adminTitle  = 'Media Settings';
$adminActive = 'media-settings';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head"><div><h1>Media Settings</h1><p>Changes apply to new uploads and jobs. Existing files, their addresses and their sizes are never rewritten because a setting changed.</p></div></div>
<?= media_tabs('settings') ?>
<?php if ($flash): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php $ffErr = $_SESSION['_admin_flash_err'] ?? null; unset($_SESSION['_admin_flash_err']); if ($ffErr): ?><div class="alert alert-danger" role="alert"><?= e((string) $ffErr) ?></div><?php endif; ?>

<section class="panel" aria-labelledby="hEng">
  <div class="panel-head"><h2 class="panel-title" id="hEng">Image processing on this server</h2></div>
  <div class="panel-body">
    <dl class="ml-dl">
      <?php foreach (['imagick' => 'Imagick', 'gd' => 'GD', 'ffmpeg' => 'ffmpeg'] as $k => $l): $c = $caps[$k]; ?>
      <dt><?= $l ?></dt><dd><?php if ($c['read'] === [] && $c['write'] === []): ?><span class="pill p-draft">Not available</span><?php else: ?>reads <?= e(strtoupper(implode(', ', $c['read'])) ?: 'nothing') ?> · writes <?= e(strtoupper(implode(', ', $c['write'])) ?: 'nothing') ?><?php endif; ?></dd>
      <?php endforeach; ?>
      <?php $env = ImageEngine::environment(); ?>
      <dt>ImageMagick</dt><dd><?= $env['imagemagick'] !== '' ? e($env['imagemagick']) : '<span class="pill p-draft">Not available</span>' ?></dd>
      <dt>Active engine</dt><dd><?= $env['active'] !== '' ? e(['imagick' => 'Imagick', 'gd' => 'GD', 'ffmpeg' => 'ffmpeg'][$env['active']]) . ($env['photo_engine'] === '' ? ' (cannot process JPEG photos)' : '') : '<span class="pill p-rej">None</span> Uploads are stored as uploaded.' ?><?php if (!$env['imagick'] && $env['any']): ?> · Imagick is not available; <a href="system.php">System</a> explains how to add it.<?php endif; ?></dd>
      <dt>WebP output</dt><dd><?= ImageEngine::canWrite('webp') ? '<span class="pill p-pub">Available</span> using ' . e(ImageEngine::engineFor('jpg', 'webp') ?: ImageEngine::engineFor('png', 'webp')) : '<span class="pill p-rej">Not available</span> Uploads are stored and delivered as uploaded.' ?></dd>
      <dt>AVIF output</dt><dd><?= ImageEngine::canWrite('avif') ? '<span class="pill p-pub">Available</span>' : '<span class="pill p-draft">Not available</span>' ?></dd>
      <?php $wmc = App\Watermark::capabilities(); ?>
      <dt>Watermark</dt><dd><?php if (!MediaSettings::on('media_wm_enabled')): ?><span class="pill p-draft">Off</span><?php elseif (!App\Watermark::enabled()): ?><span class="pill p-pend">On, nothing to draw</span> Choose a logo (set one in Settings) or enter a text below.<?php else: ?><span class="pill p-pub">On</span> <?= e(implode(' + ', array_filter([App\Watermark::logoFile() !== '' ? 'logo' : '', App\Watermark::text() !== '' ? 'text' : '']))) ?><?php endif; ?><?= $wmc['note'] !== '' ? ' · ' . e(ucfirst($wmc['note'])) . '.' : '' ?><?= !$wmc['video'] ? ' · Videos cannot be watermarked here (ffmpeg with the overlay filter is needed).' : '' ?></dd>
      <?php $ff = App\FfmpegInstaller::status(); ?>
      <dt>ffmpeg program</dt><dd class="ml-ff">
        <?php if (isset($ff['system']['ffmpeg'], $ff['system']['ffprobe'])): ?>Installed on the server: <code><?= e($ff['system']['ffmpeg']) ?></code>, <code><?= e($ff['system']['ffprobe']) ?></code><?= $ff['bundled']['ffmpeg'] !== '' ? ' · a copy installed by the CMS is also in <code>storage/bin</code> (used only if the server\'s copy disappears)' : '' ?>
        <?php elseif ($ff['bundled']['ffmpeg'] !== '' && $ff['bundled']['ffprobe'] !== ''): ?><span class="pill p-pub">Installed by the CMS</span> <?= e((string) ($ff['meta']['version'] ?? 'ffmpeg')) ?> in <code>storage/bin</code>
          <form method="post" class="inline-form"><?= csrf_field() ?><button class="btn sm ghost danger" name="action" value="ffmpeg_remove" data-confirm="Remove the ffmpeg copy installed by the CMS? Web story videos can then no longer be processed.">Remove</button></form>
        <?php else: ?><span class="pill p-draft">Not installed</span> Needed for web story videos (and as a third image engine).
          <?php if ($ff['problems'] === []): ?>
          <form method="post" class="inline-form" data-ff-install><?= csrf_field() ?><button class="btn sm" name="action" value="ffmpeg_install" data-confirm="Download ffmpeg and ffprobe (about 56 MB, static Linux build of FFmpeg 7.0.2, GPL licence) into storage/bin? This can take a few minutes." data-busy-label="Installing ffmpeg…"><i class="fa-solid fa-download" aria-hidden="true"></i>Install ffmpeg</button></form>
          <span class="hint">Downloads the pinned <a href="https://github.com/eugeneware/ffmpeg-static/releases/tag/<?= e(App\FfmpegInstaller::RELEASE) ?>" target="_blank" rel="noopener">ffmpeg-static <?= e(App\FfmpegInstaller::RELEASE) ?></a> build, checks its SHA-256 checksum and that it runs here, then keeps it in storage/bin (deployments do not remove it).</span>
          <?php else: ?><span class="hint">Can not be installed here: <?= e(implode(' ', $ff['problems'])) ?></span><?php endif; ?>
        <?php endif; ?></dd>
      <dt>EXIF reading</dt><dd><?= $caps['exif'] ? 'Available (orientation, camera and copyright fields)' : 'Not available: the PHP exif extension is missing' ?></dd>
      <dt>Upload limit</dt><dd><?= e(Media::humanBytes(MediaSettings::maxBytes())) ?> per file (setting <?= (int) MediaSettings::int('media_max_upload_mb') ?> MB; server allows <?= e(Media::humanBytes(MediaSettings::serverLimitBytes())) ?>: upload_max_filesize <?= e((string) ini_get('upload_max_filesize')) ?>, post_max_size <?= e((string) ini_get('post_max_size')) ?>)</dd>
      <dt>Cron</dt><dd><?= $cronLast !== '' ? 'Last run ' . e(fmt_date($cronLast, 'j M Y, H:i')) : 'No run recorded. Add <code>* * * * * ' . e(App\Hosting::cronCommand()) . '</code> (<a href="hosting.php#cron">Hosting &amp; Server</a>); until then page requests run the jobs and the cleanup.' ?></dd>
    </dl>
  </div>
</section>

<form method="post" class="section-stack" id="msForm">
  <?= csrf_field() ?><input type="hidden" name="action" value="save">
  <?php foreach ($groups as $title => $keys): $gid = 'g' . substr(md5($title), 0, 6); ?>
  <section class="panel" aria-labelledby="<?= $gid ?>">
    <div class="panel-head"><h2 class="panel-title" id="<?= $gid ?>"><?= e($title) ?></h2></div>
    <div class="panel-body ml-fgrid">
      <?php foreach ($keys as $k): [$type, $def, $a, $b, $label, $hint] = MediaSettings::FIELDS[$k]; $v = MediaSettings::get($k); $hid = $k . '_h'; ?>
      <?php if ($type === 'bool'): ?>
        <div class="field ml-switch"><label class="switch" for="<?= e($k) ?>"><input type="checkbox" id="<?= e($k) ?>" name="<?= e($k) ?>" value="1"<?= $v === '1' ? ' checked' : '' ?><?= $hint ? ' aria-describedby="' . e($hid) . '"' : '' ?>><span class="track" aria-hidden="true"></span><?= e($label) ?></label><?php if ($hint): ?><p class="hint" id="<?= e($hid) ?>"><?= e($hint) ?></p><?php endif; ?></div>
      <?php elseif ($type === 'enum'): ?>
        <div class="field"><label for="<?= e($k) ?>"><?= e($label) ?></label><select id="<?= e($k) ?>" name="<?= e($k) ?>"<?= $hint ? ' aria-describedby="' . e($hid) . '"' : '' ?>><?php foreach ($a as $opt): ?><option value="<?= e($opt) ?>"<?= $v === $opt ? ' selected' : '' ?>><?= e($enumLabels[$opt] ?? $opt) ?></option><?php endforeach; ?></select><?php if ($hint): ?><p class="hint" id="<?= e($hid) ?>"><?= e($hint) ?></p><?php endif; ?></div>
      <?php elseif ($type === 'int'): ?>
        <div class="field"><label for="<?= e($k) ?>"><?= e($label) ?></label><input type="number" id="<?= e($k) ?>" name="<?= e($k) ?>" value="<?= e($v) ?>" min="<?= (int) $a ?>" max="<?= (int) $b ?>" required aria-describedby="<?= e($hid) ?>"><p class="hint" id="<?= e($hid) ?>"><?= $hint !== '' ? e($hint) . ' ' : '' ?><?= (int) $a ?>–<?= (int) $b ?>, default <?= e($def) ?>.</p></div>
      <?php else: ?>
        <div class="field"><label for="<?= e($k) ?>"><?= e($label) ?></label><input id="<?= e($k) ?>" name="<?= e($k) ?>" value="<?= e($v) ?>" maxlength="<?= (int) $b ?>"<?= $hint ? ' aria-describedby="' . e($hid) . '"' : '' ?>><?php if ($hint): ?><p class="hint" id="<?= e($hid) ?>"><?= e($hint) ?></p><?php endif; ?></div>
      <?php endif; ?>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endforeach; ?>
  <div class="form-actions"><button type="submit" class="btn"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save settings</button></div>
</form>

<section class="panel" aria-labelledby="hMaint">
  <div class="panel-head"><h2 class="panel-title" id="hMaint">Maintenance</h2></div>
  <div class="panel-body ml-maint">
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="import"><button class="btn ghost" type="submit"><i class="fa-solid fa-file-import" aria-hidden="true"></i>Register existing uploads</button><p class="hint">Adds image files already in /assets/uploads (older uploads, banners) to the library without moving or re-encoding them.</p></form>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="scan_all"><button class="btn ghost" type="submit"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>Check usage of all files</button><p class="hint">Needed for an accurate “Not used” filter after content was edited outside the library.</p></form>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="optimize_all"><button class="btn ghost" type="submit"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>Optimise all unoptimised images</button><p class="hint">Queues every image whose optimisation has not run or failed.</p></form>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="regen_all"><button class="btn ghost" type="submit"><i class="fa-solid fa-rotate" aria-hidden="true"></i>Regenerate all responsive sizes</button><p class="hint">Use after changing the size settings above.</p></form>
  </div>
</section>

<section class="panel" aria-labelledby="hJobs">
  <div class="panel-head"><h2 class="panel-title" id="hJobs">Background jobs</h2>
    <div class="btn-group">
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="run"><button class="btn sm" type="submit"<?= $jobs['pending'] === 0 ? ' disabled' : '' ?>><i class="fa-solid fa-play" aria-hidden="true"></i>Run queued jobs now</button></form>
      <?php if ($jobs['failed'] > 0): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="retry_all"><button class="btn sm ghost" type="submit">Retry all failed</button></form><?php endif; ?>
    </div></div>
  <div class="panel-body">
    <nav class="ep-tabs" aria-label="Job status">
      <?php foreach (['' => 'All', 'pending' => 'Pending', 'processing' => 'Processing', 'completed' => 'Completed', 'failed' => 'Failed'] as $k => $l): ?>
      <a class="btn sm<?= $jobFilter === $k ? '' : ' ghost' ?>" href="media-settings.php<?= $k !== '' ? '?jobs=' . $k : '' ?>#hJobs"<?= $jobFilter === $k ? ' aria-current="page"' : '' ?>><?= $l ?><?= $k !== '' ? ' <span class="count">' . (int) ($jobs[$k] ?? 0) . '</span>' : '' ?></a>
      <?php endforeach; ?>
    </nav>
  </div>
  <?php if ($recent === []): ?><div class="empty-s">No jobs<?= $jobFilter !== '' ? ' with this status' : '' ?>.</div><?php else: ?>
  <div class="tbl-wrap"><table class="tbl-cards" data-nosort>
    <thead><tr><th scope="col">#</th><th scope="col">Job</th><th scope="col">File</th><th scope="col">Status</th><th scope="col">Attempts</th><th scope="col">Result</th><th scope="col">Created</th><th scope="col">Action</th></tr></thead>
    <tbody><?php foreach ($recent as $j): ?>
      <tr><td><?= (int) $j['id'] ?></td><td><?= e(MediaJobs::TYPES[$j['type']] ?? (string) $j['type']) ?></td>
        <td><?= $j['media_id'] ? '<a href="media-item.php?id=' . (int) $j['media_id'] . '">' . e((string) ($j['filename'] ?: '#' . $j['media_id'])) . '</a>' : '—' ?></td>
        <td><span class="pill <?= ['completed' => 'p-pub', 'failed' => 'p-rej', 'processing' => 'p-sched', 'pending' => 'p-pend'][$j['status']] ?? '' ?>"><?= e(ucfirst((string) $j['status'])) ?></span></td>
        <td><?= (int) $j['attempts'] ?>/<?= (int) $j['max_attempts'] ?></td>
        <td class="ls-title"><?= e((string) ($j['error'] ?: $j['result'] ?: '')) ?></td>
        <td><?= e(fmt_date((string) $j['created_at'], 'j M, H:i')) ?></td>
        <td><?php if ($j['status'] === 'failed'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="retry"><input type="hidden" name="job" value="<?= (int) $j['id'] ?>"><button class="btn sm ghost" type="submit">Retry<span class="sr-only"> job <?= (int) $j['id'] ?></span></button></form><?php endif; ?></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/includes/foot.php';
