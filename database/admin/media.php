<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';
require __DIR__ . '/includes/media-nav.php';

use App\Auth;
use App\Database;
use App\Media;
use App\MediaGalleries;
use App\MediaSettings;
use App\MediaUsage;

Auth::requirePermission('media');

/* filters (kept in the query string, so switching view, size or page keeps them) */
$f = [
    'q'      => trim(mb_substr((string) ($_GET['q'] ?? ''), 0, 100)),
    'type'   => (string) ($_GET['type'] ?? ''),
    'format' => (string) ($_GET['format'] ?? ''),
    'orient' => (string) ($_GET['orient'] ?? ''),
    'size'   => (string) ($_GET['size'] ?? ''),
    'usage'  => (string) ($_GET['usage'] ?? ''),
    'opt'    => (string) ($_GET['opt'] ?? ''),
    'folder' => ($_GET['folder'] ?? '') === 'none' ? 'none' : (int) ($_GET['folder'] ?? 0),
    'cat'    => (int) ($_GET['cat'] ?? 0),
    'by'     => (int) ($_GET['by'] ?? 0),
    'from'   => (string) ($_GET['from'] ?? ''),
    'to'     => (string) ($_GET['to'] ?? ''),
];
$sort = (string) ($_GET['sort'] ?? 'new');
$view = ($_GET['view'] ?? 'grid') === 'list' ? 'list' : 'grid';
$gridSize = in_array($_GET['grid'] ?? '', ['s', 'm', 'l'], true) ? (string) $_GET['grid'] : 'm';
$mode = ($_GET['mode'] ?? '') === 'compact' ? 'compact' : 'comfortable';

$total = Media::count($f);
$pg = paginate($total, 48, [24, 48, 96, 192]);
$rows = Media::search($f, $pg['per_page'], $pg['offset'], $sort, false)[0];
$ids = array_map(static fn ($r) => (int) $r['id'], $rows);
$usage = MediaUsage::counts($ids);
$thumbs = [];
if ($ids !== []) {
    foreach (Database::select("SELECT media_id, kind, url FROM media_derivatives WHERE media_id IN (" . implode(',', $ids) . ") AND kind IN ('thumb','small')") as $d) {
        if (!isset($thumbs[(int) $d['media_id']]) || $d['kind'] === 'thumb') { $thumbs[(int) $d['media_id']] = (string) $d['url']; }
    }
}
$stats = Media::stats();
$folders = MediaGalleries::folders();
$cats = MediaGalleries::categories();
$formats = array_column(Database::select("SELECT format, COUNT(*) n FROM media WHERE status = 'active' AND format IS NOT NULL GROUP BY format ORDER BY n DESC"), 'n', 'format');
$uploaders = Database::select("SELECT DISTINCT u.id, u.name FROM media m JOIN users u ON u.id = m.uploaded_by WHERE m.status = 'active' ORDER BY u.name");
$filtered = array_filter($f, static fn ($v) => $v !== '' && $v !== 0) !== [];
/* active filters as removable chips: [label, value, URL without this filter] */
$fLabels = [
    'q' => ['Search', static fn ($v) => '“' . $v . '”'], 'format' => ['Format', static fn ($v) => strtoupper($v)],
    'usage' => ['Usage', static fn ($v) => ['used' => 'Used somewhere', 'unused' => 'Not used', 'noalt' => 'Missing alt text'][$v] ?? $v],
    'type' => ['Type', static fn ($v) => ucfirst($v)], 'orient' => ['Orientation', static fn ($v) => ucfirst($v)],
    'size' => ['Width', static fn ($v) => ['small' => 'under 800 px', 'medium' => '800–1599 px', 'large' => '1600 px or more'][$v] ?? $v],
    'opt' => ['Optimisation', static fn ($v) => ucfirst($v)], 'folder' => ['Folder', static fn ($v) => $v === 'none' ? 'No folder' : (string) ($folders[array_search((int) $v, array_map('intval', array_column($folders, 'id')), true)]['name'] ?? '#' . $v)],
    'cat' => ['Category', static fn ($v) => (string) ($cats[array_search((int) $v, array_map('intval', array_column($cats, 'id')), true)]['name'] ?? '#' . $v)],
    'by' => ['Uploaded by', static fn ($v) => (string) ($uploaders[array_search((int) $v, array_map('intval', array_column($uploaders, 'id')), true)]['name'] ?? '#' . $v)],
    'from' => ['From', static fn ($v) => $v], 'to' => ['Until', static fn ($v) => $v],
];
$activeFilters = [];
foreach ($f as $k => $v) {
    if ($v === '' || $v === 0 || !isset($fLabels[$k])) { continue; }
    $activeFilters[] = [$fLabels[$k][0], ($fLabels[$k][1])((string) $v), query_url('media.php', [$k => null, 'page' => null])];
}
$flash = $_SESSION['_admin_flash'] ?? null;
$flashErr = $_SESSION['_admin_flash_err'] ?? null;
unset($_SESSION['_admin_flash'], $_SESSION['_admin_flash_err']);

$accept = 'image/jpeg,image/png,image/gif,image/webp' . (MediaSettings::on('media_allow_avif') ? ',image/avif' : '') . (MediaSettings::on('media_allow_svg') ? ',image/svg+xml' : '')
    . (MediaSettings::on('media_allow_video') ? ',video/mp4,video/webm' : '') . (MediaSettings::on('media_allow_docs') ? ',application/pdf' : '');
$acceptLabel = 'JPG, PNG, GIF, WebP' . (MediaSettings::on('media_allow_avif') ? ', AVIF' : '') . (MediaSettings::on('media_allow_svg') ? ', SVG' : '')
    . (MediaSettings::on('media_allow_video') ? ', MP4, WebM' : '') . (MediaSettings::on('media_allow_docs') ? ', PDF' : '');
$maxBytes = MediaSettings::maxBytes();

$sortLink = static function (string $label, string $desc, string $asc) use ($sort): string {
    $on = $sort === $desc || $sort === $asc;
    $next = $sort === $desc ? $asc : $desc;
    $dir = $sort === $desc ? 'descending' : ($sort === $asc ? 'ascending' : 'none');
    return '<a href="' . e(query_url('media.php', ['sort' => $next, 'page' => null])) . '" class="th-sort-link' . ($on ? ' on' : '') . '" aria-label="Sort by ' . e(strtolower($label)) . '">' . e($label)
        . ($on ? ' <i class="fa-solid fa-arrow-' . ($dir === 'ascending' ? 'up' : 'down') . '-short" aria-hidden="true"></i>' : '') . '</a>';
};
$ariaSort = static fn (string $desc, string $asc): string => $sort === $desc ? ' aria-sort="descending"' : ($sort === $asc ? ' aria-sort="ascending"' : '');

$adminTitle  = 'Media Library';
$adminActive = 'media';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div>
    <h1>Media Library</h1>
    <p><?= number_format($stats['files']) ?> file<?= $stats['files'] === 1 ? '' : 's' ?> · <?= e(Media::humanBytes($stats['bytes'])) ?> delivered files + <?= e(Media::humanBytes($stats['derivative_bytes'])) ?> responsive sizes<?php if ($stats['saved_bytes'] > 0): ?> · optimisation saved <?= e(Media::humanBytes($stats['saved_bytes'])) ?><?php endif; ?></p>
  </div>
  <div class="page-actions">
    <button type="button" class="btn" id="mlUploadToggle" aria-expanded="<?= $total === 0 && !$filtered ? 'true' : 'false' ?>" aria-controls="mlUpload"><i class="fa-solid fa-cloud-arrow-up" aria-hidden="true"></i>Upload files</button>
  </div>
</div>
<?= media_tabs('library') ?>

<?php if ($flash !== null): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($flashErr !== null): ?><div class="alert alert-danger" role="alert"><?= e((string) $flashErr) ?></div><?php endif; ?>
<?php if ($stats['pending'] > 0 || $stats['failed'] > 0 || $stats['no_alt'] > 0): ?>
<div class="ml-notes">
  <?php if ($stats['pending'] > 0): ?><a class="chip" href="<?= e(query_url('media.php', ['opt' => 'pending', 'page' => null])) ?>"><i class="fa-solid fa-hourglass-half" aria-hidden="true"></i><?= (int) $stats['pending'] ?> waiting for optimisation</a><?php endif; ?>
  <?php if ($stats['failed'] > 0): ?><a class="chip chip-bad" href="<?= e(query_url('media.php', ['opt' => 'failed', 'page' => null])) ?>"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><?= (int) $stats['failed'] ?> optimisation failed</a><?php endif; ?>
  <?php if ($stats['no_alt'] > 0): ?><a class="chip" href="<?= e(query_url('media.php', ['usage' => 'noalt', 'page' => null])) ?>"><i class="fa-solid fa-eye-low-vision" aria-hidden="true"></i><?= (int) $stats['no_alt'] ?> image<?= $stats['no_alt'] === 1 ? '' : 's' ?> without alt text</a><?php endif; ?>
</div>
<?php endif; ?>

<section class="panel ml-upload" id="mlUpload"<?= $total === 0 && !$filtered ? '' : ' hidden' ?> aria-labelledby="mlUpH">
  <div class="panel-head"><h2 class="panel-title" id="mlUpH">Upload</h2><span class="hint"><?= e($acceptLabel) ?> · up to <?= e(Media::humanBytes($maxBytes)) ?> each<?= MediaSettings::on('media_auto_optimize') ? ' · optimised automatically' : '' ?></span></div>
  <div class="panel-body">
    <div class="ml-drop" id="mlDrop" data-max="<?= (int) $maxBytes ?>" data-accept="<?= e($accept) ?>">
      <i class="fa-solid fa-cloud-arrow-up" aria-hidden="true"></i>
      <p><strong>Drop files here</strong> or <label class="ml-pick" for="mlFiles">choose files</label></p>
      <input type="file" id="mlFiles" multiple accept="<?= e($accept) ?>" class="sr-only">
      <div class="ml-up-opts">
        <label for="mlUpFolder">Folder</label>
        <select id="mlUpFolder"><option value="">No folder</option><?php foreach ($folders as $fo): ?><option value="<?= (int) $fo['id'] ?>"><?= e((string) $fo['name']) ?></option><?php endforeach; ?></select>
      </div>
    </div>
    <div class="ml-queue-head" id="mlQueueHead" hidden>
      <span id="mlQueueSum" role="status" aria-live="polite"></span>
      <span class="btn-group"><button type="button" class="btn sm ghost" id="mlCancelAll">Cancel remaining</button><a class="btn sm" id="mlReload" href="<?= e(query_url('media.php', ['page' => null])) ?>" hidden>Show in library</a></span>
    </div>
    <ul class="ml-queue" id="mlQueue" aria-label="Upload queue"></ul>
    <noscript><p class="hint">Uploading needs JavaScript. Images can also be uploaded from the article editor.</p></noscript>
  </div>
</section>

<form class="panel ml-filters" method="get" action="media.php" role="search" aria-label="Filter the library">
  <input type="hidden" name="view" value="<?= e($view) ?>"><input type="hidden" name="grid" value="<?= e($gridSize) ?>"><input type="hidden" name="mode" value="<?= e($mode) ?>">
  <div class="ml-frow">
    <label class="search-field ml-q"><span class="sr-only">Search file name, title or alt text</span><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Search file name, title, alt text"></label>
    <label class="sr-only" for="fFormat">Format</label>
    <select id="fFormat" name="format" data-autosubmit-field><option value="">All formats</option><?php foreach ($formats as $fm => $n): ?><option value="<?= e((string) $fm) ?>"<?= $f['format'] === $fm ? ' selected' : '' ?>><?= e(strtoupper((string) $fm)) ?> (<?= (int) $n ?>)</option><?php endforeach; ?></select>
    <label class="sr-only" for="fUsage">Usage</label>
    <select id="fUsage" name="usage" data-autosubmit-field>
      <?php foreach (['' => 'Any usage', 'used' => 'Used somewhere', 'unused' => 'Not used (last scan)', 'noalt' => 'Missing alt text'] as $k => $l): ?><option value="<?= e($k) ?>"<?= $f['usage'] === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
    </select>
    <label class="sr-only" for="fSort">Sort</label>
    <select id="fSort" name="sort" data-autosubmit-field>
      <?php foreach (['new' => 'Newest first', 'old' => 'Oldest first', 'name' => 'Name A–Z', 'name_desc' => 'Name Z–A', 'size' => 'Largest file', 'size_asc' => 'Smallest file', 'width' => 'Widest'] as $k => $l): ?><option value="<?= e($k) ?>"<?= $sort === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
    </select>
    <button type="submit" class="btn ghost"><i class="fa-solid fa-filter" aria-hidden="true"></i>Apply</button>
    <?php if ($filtered): ?><a class="btn text" href="<?= e('media.php?' . http_build_query(['view' => $view, 'grid' => $gridSize, 'mode' => $mode])) ?>">Reset</a><?php endif; ?>
  </div>
  <?php if ($activeFilters !== []): ?>
  <div class="ml-active" aria-label="Active filters">
    <span class="ml-active-n" role="status"><?= number_format($total) ?> file<?= $total === 1 ? '' : 's' ?> match</span>
    <?php foreach ($activeFilters as [$fl, $fv, $furl]): ?><a class="ml-fchip" href="<?= e($furl) ?>"><span><?= e($fl) ?>: <b><?= e($fv) ?></b></span><span class="x" aria-hidden="true"><i class="fa-solid fa-xmark"></i></span><span class="sr-only">Remove this filter</span></a><?php endforeach; ?>
  </div>
  <?php endif; ?>
  <details class="ml-more"<?= ($f['type'] . $f['orient'] . $f['size'] . $f['opt'] . $f['from'] . $f['to']) !== '' || $f['folder'] || $f['cat'] || $f['by'] ? ' open' : '' ?>>
    <summary>More filters</summary>
    <div class="ml-fgrid">
      <div class="field"><label for="fType">Type</label><select id="fType" name="type"><option value="">Any type</option><?php foreach (['image' => 'Images', 'video' => 'Videos', 'doc' => 'Documents'] as $k => $l): ?><option value="<?= $k ?>"<?= $f['type'] === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="fOrient">Orientation</label><select id="fOrient" name="orient"><option value="">Any</option><?php foreach (['landscape' => 'Landscape', 'portrait' => 'Portrait', 'square' => 'Square'] as $k => $l): ?><option value="<?= $k ?>"<?= $f['orient'] === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="fSize">Width</label><select id="fSize" name="size"><option value="">Any</option><?php foreach (['small' => 'Under 800 px', 'medium' => '800–1599 px', 'large' => '1600 px or more'] as $k => $l): ?><option value="<?= $k ?>"<?= $f['size'] === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="fOpt">Optimisation</label><select id="fOpt" name="opt"><option value="">Any</option><?php foreach (['done' => 'Optimised', 'pending' => 'Queued', 'failed' => 'Failed', 'skipped' => 'Kept as uploaded', 'none' => 'Not optimised'] as $k => $l): ?><option value="<?= $k ?>"<?= $f['opt'] === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="fFolder">Folder</label><select id="fFolder" name="folder"><option value="">Any folder</option><option value="none"<?= $f['folder'] === 'none' ? ' selected' : '' ?>>No folder</option><?php foreach ($folders as $fo): ?><option value="<?= (int) $fo['id'] ?>"<?= $f['folder'] === (int) $fo['id'] ? ' selected' : '' ?>><?= e((string) $fo['name']) ?> (<?= (int) $fo['n'] ?>)</option><?php endforeach; ?></select></div>
      <div class="field"><label for="fCat">Category</label><select id="fCat" name="cat"><option value="">Any category</option><?php foreach ($cats as $c): ?><option value="<?= (int) $c['id'] ?>"<?= $f['cat'] === (int) $c['id'] ? ' selected' : '' ?>><?= e((string) $c['name']) ?> (<?= (int) $c['n'] ?>)</option><?php endforeach; ?></select></div>
      <div class="field"><label for="fBy">Uploaded by</label><select id="fBy" name="by"><option value="">Anyone</option><?php foreach ($uploaders as $u): ?><option value="<?= (int) $u['id'] ?>"<?= $f['by'] === (int) $u['id'] ? ' selected' : '' ?>><?= e((string) $u['name']) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="fFrom">Uploaded from</label><input type="date" id="fFrom" name="from" value="<?= e($f['from']) ?>"></div>
      <div class="field"><label for="fTo">Uploaded until</label><input type="date" id="fTo" name="to" value="<?= e($f['to']) ?>"></div>
    </div>
  </details>
</form>

<form class="panel ml-lib" id="mlBulk" method="post" action="media-bulk.php" data-no-guard data-view="<?= e($view) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="back" value="<?= e(query_url('media.php')) ?>">
  <div class="panel-head ml-toolbar">
    <div class="ml-sel">
      <label class="ml-all"><input type="checkbox" id="mlAll"<?= $rows !== [] ? ' aria-controls="mlItems"' : ' disabled' ?>> <span>Select all on this page</span></label>
      <span class="ml-count" id="mlCount" aria-live="polite">0 selected</span>
    </div>
    <div class="ml-bulk" id="mlBulkBar">
      <label class="sr-only" for="mlAction">Bulk action</label>
      <select id="mlAction" name="action">
        <option value="">Bulk actions…</option>
        <optgroup label="Organise">
          <option value="folder">Move to folder…</option>
          <option value="cat_add">Add category…</option>
          <option value="cat_remove">Remove category…</option>
          <option value="meta">Edit credit and rights…</option>
        </optgroup>
        <optgroup label="Process (background jobs)">
          <option value="optimize">Optimise</option>
          <option value="regenerate">Regenerate responsive sizes</option>
          <option value="convert">Convert format…</option>
          <option value="scan">Check where used</option>
        </optgroup>
        <optgroup label="Export">
          <option value="download">Download as ZIP</option>
          <option value="export">Export metadata (CSV)</option>
        </optgroup>
        <optgroup label="Delete">
          <option value="trash">Move to Trash</option>
        </optgroup>
      </select>
      <span class="ml-extra" data-for="folder" hidden><label class="sr-only" for="bFolder">Folder</label><select id="bFolder" name="folder_id"><option value="0">No folder</option><?php foreach ($folders as $fo): ?><option value="<?= (int) $fo['id'] ?>"><?= e((string) $fo['name']) ?></option><?php endforeach; ?></select><label class="sr-only" for="bNewFolder">Or a new folder</label><input id="bNewFolder" name="new_folder" placeholder="or new folder name" maxlength="120"></span>
      <span class="ml-extra" data-for="cat_add cat_remove" hidden><label class="sr-only" for="bCat">Category</label><select id="bCat" name="category_id"><?php foreach ($cats as $c): ?><option value="<?= (int) $c['id'] ?>"><?= e((string) $c['name']) ?></option><?php endforeach; ?></select><label class="sr-only" for="bNewCat">Or a new category</label><input id="bNewCat" name="new_category" placeholder="or new category name" maxlength="120"></span>
      <span class="ml-extra" data-for="convert" hidden><label class="sr-only" for="bFmt">Format</label><select id="bFmt" name="format"><?php foreach (['webp' => 'WebP', 'avif' => 'AVIF', 'jpg' => 'JPEG', 'png' => 'PNG'] as $k => $l): if (App\ImageEngine::canWrite($k)): ?><option value="<?= $k ?>"><?= $l ?></option><?php endif; endforeach; ?></select></span>
      <button type="submit" class="btn sm" id="mlApply"><i class="fa-solid fa-check" aria-hidden="true"></i>Apply</button>
    </div>
    <div class="ml-viewopts">
      <div class="seg" role="group" aria-label="View">
        <a href="<?= e(query_url('media.php', ['view' => 'grid'])) ?>"<?= $view === 'grid' ? ' aria-current="true" class="on"' : '' ?> title="Gallery view"><i class="fa-solid fa-grip" aria-hidden="true"></i><span class="sr-only">Gallery view</span></a>
        <a href="<?= e(query_url('media.php', ['view' => 'list'])) ?>"<?= $view === 'list' ? ' aria-current="true" class="on"' : '' ?> title="List view"><i class="fa-solid fa-list" aria-hidden="true"></i><span class="sr-only">List view</span></a>
      </div>
      <?php if ($view === 'grid'): ?>
      <div class="seg" role="group" aria-label="Thumbnail size">
        <?php foreach (['s' => 'Small', 'm' => 'Medium', 'l' => 'Large'] as $k => $l): ?><a href="<?= e(query_url('media.php', ['grid' => $k])) ?>"<?= $gridSize === $k ? ' aria-current="true" class="on"' : '' ?>><?= $k === 's' ? 'S' : ($k === 'm' ? 'M' : 'L') ?><span class="sr-only"> <?= $l ?> thumbnails</span></a><?php endforeach; ?>
      </div>
      <div class="seg" role="group" aria-label="Density">
        <a href="<?= e(query_url('media.php', ['mode' => 'comfortable'])) ?>"<?= $mode === 'comfortable' ? ' aria-current="true" class="on"' : '' ?>>Comfortable</a>
        <a href="<?= e(query_url('media.php', ['mode' => 'compact'])) ?>"<?= $mode === 'compact' ? ' aria-current="true" class="on"' : '' ?>>Compact</a>
      </div>
      <?php endif; ?>
      <div class="seg" role="group" aria-label="Background behind transparent images" data-alpha-bg hidden>
        <button type="button" data-bg="light" aria-pressed="true" title="Light checkerboard"><i class="fa-regular fa-sun" aria-hidden="true"></i><span class="sr-only">Light background</span></button>
        <button type="button" data-bg="dark" aria-pressed="false" title="Dark checkerboard (for white logos)"><i class="fa-solid fa-moon" aria-hidden="true"></i><span class="sr-only">Dark background</span></button>
      </div>
    </div>
  </div>
  <div class="ml-meta-extra" id="mlMetaFields" hidden>
    <p class="hint">Only the fields you fill in are changed on the selected files. Never enter a photographer, owner or licence you have not confirmed.</p>
    <div class="ml-fgrid">
      <div class="field"><label for="bCredit">Credit line</label><input id="bCredit" name="m_credit" maxlength="160"></div>
      <div class="field"><label for="bCreator">Creator / photographer</label><input id="bCreator" name="m_creator" maxlength="160"></div>
      <div class="field"><label for="bHolder">Copyright holder</label><input id="bHolder" name="m_copyright_holder" maxlength="160"></div>
      <div class="field"><label for="bLic">Licence</label><select id="bLic" name="m_license_type"><option value="">No change</option><?php foreach (MediaSettings::LICENSES as $k => $l): if ($k === '') { continue; } ?><option value="<?= e($k) ?>"><?= e($l) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="bSrc">Source URL</label><input id="bSrc" name="m_source" type="url" maxlength="255" placeholder="https://"></div>
    </div>
  </div>

  <div id="mlResults">
  <?php if ($rows === []): ?>
    <div class="empty">
      <i class="fa-regular fa-images" aria-hidden="true"></i>
      <?php if ($filtered): ?><p>No files match these filters.</p><a class="btn ghost sm" href="media.php">Clear filters</a>
      <?php else: ?><p>The library is empty. Upload your first images above.</p><?php endif; ?>
    </div>
  <?php elseif ($view === 'grid'): ?>
    <ul class="ml-grid ml-g-<?= e($gridSize) ?> ml-<?= e($mode) ?>" id="mlItems" role="list">
      <?php foreach ($rows as $m): $id = (int) $m['id']; [$un, $ul] = $usage[$id] ?? [0, 0];
        $src = isset($thumbs[$id]) ? base_url($thumbs[$id]) : Media::adminSrc($m);
        $label = (string) ($m['filename'] ?: basename((string) $m['url'])); ?>
      <li class="ml-card" data-id="<?= $id ?>">
        <div class="ml-card-top">
          <label class="ml-checkbox" for="mi<?= $id ?>"><input type="checkbox" name="ids[]" value="<?= $id ?>" id="mi<?= $id ?>" class="ml-check"><span class="sr-only">Select <?= e($label) ?></span></label>
          <span class="ml-fmt" title="File format"><?= e(strtoupper((string) ($m['format'] ?: $m['type']))) ?></span>
        </div>
        <a class="ml-thumb media-thumb<?= (int) $m['has_alpha'] === 1 ? ' is-alpha' : '' ?>" href="media-item.php?id=<?= $id ?>" aria-describedby="mn<?= $id ?>">
          <?php if ($m['type'] === 'image'): ?><img src="<?= e($src) ?>" alt="<?= e((int) $m['decorative'] === 1 ? '' : (string) $m['alt_text']) ?>" loading="lazy" decoding="async"<?= (int) $m['width'] > 0 ? ' width="' . (int) $m['width'] . '" height="' . (int) $m['height'] . '"' : '' ?>>
          <?php else: ?><span class="ml-file"><i class="fa-solid <?= $m['type'] === 'video' ? 'fa-film' : 'fa-file-pdf' ?>" aria-hidden="true"></i></span><?php endif; ?>
          <span class="sr-only">Open <?= e($label) ?></span>
        </a>
        <div class="ml-info">
          <span class="ml-name" id="mn<?= $id ?>" title="<?= e($label) ?>"><?= e($label) ?></span>
          <span class="ml-sub"><?= (int) $m['width'] > 0 ? (int) $m['width'] . '×' . (int) $m['height'] . ' · ' : '' ?><?= e(Media::humanBytes((int) ($m['bytes'] ?? ((int) $m['size_kb'] * 1024)))) ?></span>
          <span class="ml-sub ml-date"><time datetime="<?= e(date('c', (int) strtotime((string) $m['created_at']))) ?>"><?= e(fmt_date((string) $m['created_at'], 'j M Y')) ?></time></span>
          <span class="ml-badges">
            <?php if ($ul > 0): ?><span class="pill p-pub" title="Used by published content: protected from deletion"><i class="fa-solid fa-lock" aria-hidden="true"></i>Live</span><?php elseif ($un > 0): ?><span class="pill p-ok">Used</span><?php endif; ?>
            <?php if (in_array($m['optimize_status'], ['pending', 'processing', 'failed'], true)): ?><?= media_opt_pill((string) $m['optimize_status'], $m['optimize_error']) ?><?php endif; ?>
            <?php if ($m['type'] === 'image' && (int) $m['decorative'] === 0 && trim((string) $m['alt_text']) === ''): ?><span class="pill p-pend" title="No alternative text">No alt</span><?php endif; ?>
          </span>
        </div>
      </li>
      <?php endforeach; ?>
    </ul>
  <?php else: ?>
    <div class="tbl-wrap">
      <table class="ml-table" id="mlItems" data-nosort>
        <thead><tr>
          <th scope="col" class="ml-c-check"><span class="sr-only">Select</span></th>
          <th scope="col">Preview</th>
          <th scope="col"<?= $ariaSort('name', 'name_desc') ?>><?= $sortLink('Filename', 'name', 'name_desc') ?></th>
          <th scope="col"<?= $ariaSort('alt', 'alt') ?>><?= $sortLink('Alt text', 'alt', 'alt') ?></th>
          <th scope="col"<?= $ariaSort('width', 'width') ?>><?= $sortLink('Dimensions', 'width', 'width') ?></th>
          <th scope="col"<?= $ariaSort('size', 'size_asc') ?>><?= $sortLink('Size', 'size', 'size_asc') ?></th>
          <th scope="col"<?= $ariaSort('format', 'format') ?>><?= $sortLink('Format', 'format', 'format') ?></th>
          <th scope="col">Usage</th>
          <th scope="col"<?= $ariaSort('by', 'by') ?>><?= $sortLink('Uploader', 'by', 'by') ?></th>
          <th scope="col"<?= $ariaSort('new', 'old') ?>><?= $sortLink('Date', 'new', 'old') ?></th>
          <th scope="col">Actions</th>
        </tr></thead>
        <tbody>
        <?php foreach ($rows as $m): $id = (int) $m['id']; [$un, $ul] = $usage[$id] ?? [0, 0]; $label = (string) ($m['filename'] ?: basename((string) $m['url'])); ?>
          <tr data-id="<?= $id ?>">
            <td class="ml-c-check"><input type="checkbox" name="ids[]" value="<?= $id ?>" class="ml-check" aria-label="Select <?= e($label) ?>"></td>
            <td class="ml-c-prev"><span class="media-thumb media-thumb--row<?= (int) $m['has_alpha'] === 1 ? ' is-alpha' : '' ?>"><?php if ($m['type'] === 'image'): ?><img src="<?= e(isset($thumbs[$id]) ? base_url($thumbs[$id]) : Media::adminSrc($m)) ?>" alt="" loading="lazy"<?= (int) $m['width'] > 0 ? ' width="' . (int) $m['width'] . '" height="' . (int) $m['height'] . '"' : '' ?>><?php else: ?><i class="fa-solid fa-file" aria-hidden="true"></i><?php endif; ?></span></td>
            <td class="ml-c-name"><a href="media-item.php?id=<?= $id ?>" title="<?= e($label) ?>"><?= e($label) ?></a></td>
            <td class="ml-c-alt" data-label="Alt"><?= (int) $m['decorative'] === 1 ? '<span class="pill">Decorative</span>' : (trim((string) $m['alt_text']) !== '' ? e(mb_strimwidth((string) $m['alt_text'], 0, 60, '…')) : '<span class="pill p-pend">Missing</span>') ?></td>
            <td data-label="Dimensions"><?= (int) $m['width'] > 0 ? (int) $m['width'] . '×' . (int) $m['height'] : '—' ?></td>
            <td data-label="Size"><?= e(Media::humanBytes((int) ($m['bytes'] ?? ((int) $m['size_kb'] * 1024)))) ?></td>
            <td data-label="Format"><?= e(strtoupper((string) $m['format'])) ?> <?= media_opt_pill((string) $m['optimize_status'], $m['optimize_error']) ?></td>
            <td data-label="Usage"><?php if ($ul > 0): ?><span class="pill p-pub" title="Used by published content: protected from deletion"><i class="fa-solid fa-lock" aria-hidden="true"></i>Live</span> <span class="ml-usage"><?= $un ?> place<?= $un === 1 ? '' : 's' ?></span><?php elseif ($un > 0): ?><span class="pill p-ok">Used</span> <span class="ml-usage"><?= $un ?> place<?= $un === 1 ? '' : 's' ?></span><?php else: ?><span class="ml-usage">Not used</span><?php endif; ?></td>
            <td data-label="Uploader"><?= e((string) ($m['uploader'] ?? '—')) ?></td>
            <td data-label="Date"><time datetime="<?= e(date('c', (int) strtotime((string) $m['created_at']))) ?>"><?= e(fmt_date((string) $m['created_at'], 'j M Y, H:i')) ?></time></td>
            <td class="actions"><a class="btn sm ghost" href="media-item.php?id=<?= $id ?>">Details</a><?php if ($m['type'] === 'image' && $m['format'] !== 'svg' && (int) $m['animated'] !== 1): ?> <a class="btn sm ghost" href="media-editor.php?id=<?= $id ?>">Edit</a><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
  </div>
</form>
<div id="mlPager"><?= admin_pager_bar($pg, 'media.php', 'files', [24, 48, 96, 192]) ?></div>

<script src="media.js?v=<?= filemtime(__DIR__ . '/media.js') ?>"></script>
<?php require __DIR__ . '/includes/foot.php';
