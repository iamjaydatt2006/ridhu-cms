<?php

declare(strict_types=1);

/** Media Trash: originals replaced by optimised copies and deleted library files, kept for the retention period. */
require __DIR__ . '/includes/guard.php';
require __DIR__ . '/includes/media-nav.php';

use App\Auth;
use App\Media;
use App\MediaSettings;
use App\MediaTrash;

Auth::requirePermission('media');
$kind = in_array($_GET['kind'] ?? '', ['original', 'asset'], true) ? (string) $_GET['kind'] : '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    $ids = array_values(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])), static fn (int $i): bool => $i > 0));
    if (preg_match('/^(restore|purge):(\d+)$/', (string) ($_POST['one'] ?? ''), $one)) {   // a single row's button
        [$action, $ids] = [$one[1], [(int) $one[2]]];
    }
    $ok = 0;
    $msgs = [];
    if ($action === 'cleanup' && Auth::isAdmin()) {
        $c = MediaTrash::cleanup();
        $_SESSION['_admin_flash'] = 'Cleanup ran: ' . $c['purged'] . ' expired item(s) deleted, ' . $c['kept'] . ' kept (still in use or protected; see the notes).';
        redirect(base_url('admin/media-trash.php'));
    }
    foreach (array_slice($ids, 0, 200) as $tid) {
        $r = $action === 'restore' ? MediaTrash::restore($tid, Auth::id()) : ($action === 'purge' ? MediaTrash::purge($tid, Auth::id()) : ['ok' => false, 'message' => 'Unknown action.']);
        if ($r['ok']) { $ok++; } else { $msgs[] = $r['message']; }
    }
    if ($ids === []) {
        $_SESSION['_admin_flash_err'] = 'Select at least one item.';
    } else {
        $_SESSION['_admin_flash'] = ($action === 'restore' ? $ok . ' item(s) restored.' : $ok . ' item(s) deleted permanently.');
        if ($msgs !== []) {
            $_SESSION['_admin_flash_err'] = count($msgs) . ' not done: ' . implode(' ', array_slice(array_unique($msgs), 0, 5));
        }
    }
    redirect(base_url('admin/media-trash.php' . ($kind !== '' ? '?kind=' . $kind : '')));
}

$total = MediaTrash::page($kind, 1, 0)[1];
$pg = paginate($total, 50, [25, 50, 100]);
[$rows] = MediaTrash::page($kind, $pg['per_page'], $pg['offset']);
$hours = MediaSettings::trashHours();
$last = (string) (App\Settings::raw('media_cleanup_last') ?? '');
$flash = $_SESSION['_admin_flash'] ?? null;
$flashErr = $_SESSION['_admin_flash_err'] ?? null;
unset($_SESSION['_admin_flash'], $_SESSION['_admin_flash_err']);
$left = static function (string $exp): string {
    $s = strtotime($exp) - time();
    if ($s <= 0) { return 'due now'; }
    return $s >= 3600 ? 'in ' . floor($s / 3600) . ' h ' . floor(($s % 3600) / 60) . ' min' : 'in ' . max(1, (int) floor($s / 60)) . ' min';
};

$adminTitle  = 'Media Trash';
$adminActive = 'media-trash';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1>Media Trash</h1>
    <p>Items are deleted permanently <?= (int) $hours ?> hours after they arrive, by the cleanup job<?= $last !== '' ? ' (last run ' . e(fmt_date($last, 'j M, H:i')) . ')' : ' (not run yet)' ?>. Anything that is still used is kept and noted.</p></div>
  <?php if (Auth::isAdmin()): ?>
  <form method="post" class="page-actions" data-confirm="Delete every expired item that nothing uses now?"><?= csrf_field() ?><input type="hidden" name="action" value="cleanup"><button class="btn ghost" type="submit"><i class="fa-solid fa-broom" aria-hidden="true"></i>Run cleanup now</button></form>
  <?php endif; ?>
</div>
<?= media_tabs('trash') ?>
<?php if ($flash !== null): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($flashErr !== null): ?><div class="alert alert-danger" role="alert"><?= e((string) $flashErr) ?></div><?php endif; ?>

<nav class="ep-tabs" aria-label="Trash contents">
  <?php foreach (['' => 'Everything', 'original' => 'Replaced originals', 'asset' => 'Deleted files'] as $k => $l): ?>
  <a class="btn sm<?= $kind === $k ? '' : ' ghost' ?>" href="media-trash.php<?= $k !== '' ? '?kind=' . $k : '' ?>"<?= $kind === $k ? ' aria-current="page"' : '' ?>><?= e($l) ?></a>
  <?php endforeach; ?>
</nav>

<form method="post" class="panel" id="trashForm">
  <?= csrf_field() ?>
  <div class="panel-head">
    <label class="ml-all"><input type="checkbox" id="tAll"> <span>Select all</span></label>
    <span class="btn-group">
      <button type="submit" name="action" value="restore" class="btn sm ghost"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i>Restore selected</button>
      <button type="submit" name="action" value="purge" class="btn sm danger" data-confirm="Delete the selected items permanently? This cannot be undone. Items still used by published content are kept."><i class="fa-solid fa-trash-can" aria-hidden="true"></i>Delete permanently</button>
    </span>
  </div>
  <?php if ($rows === []): ?>
  <div class="empty"><i class="fa-regular fa-trash-can" aria-hidden="true"></i><p>The Trash is empty.</p></div>
  <?php else: ?>
  <div class="tbl-wrap"><table class="tbl-cards" data-nosort>
    <thead><tr><th scope="col"><span class="sr-only">Select</span></th><th scope="col">Preview</th><th scope="col">File</th><th scope="col">Kind</th><th scope="col">Format</th><th scope="col">Dimensions</th><th scope="col">Size</th><th scope="col">Moved here</th><th scope="col">Deleted</th><th scope="col">Actions</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $t): $tid = (int) $t['id']; $nm = (string) ($t['original_name'] ?: basename((string) $t['path'])); ?>
      <tr>
        <td><input type="checkbox" name="ids[]" value="<?= $tid ?>" class="t-check" aria-label="Select <?= e($nm) ?>"></td>
        <td class="ml-c-prev"><span class="media-thumb media-thumb--row"><?php if (str_starts_with((string) $t['mime'], 'image/') && $t['format'] !== 'svg'): ?><img src="media-file.php?trash=<?= $tid ?>" alt="" loading="lazy"><?php else: ?><i class="fa-solid fa-file" aria-hidden="true"></i><?php endif; ?></span></td>
        <td class="ls-title"><?= e($nm) ?><?php if (!empty($t['note'])): ?><br><small class="hint"><?= e((string) $t['note']) ?></small><?php endif; ?>
          <?php if ($t['kind'] === 'original' && $t['media_id']): ?><br><small><a href="media-item.php?id=<?= (int) $t['media_id'] ?>">Optimised file #<?= (int) $t['media_id'] ?></a></small><?php endif; ?></td>
        <td><?= $t['kind'] === 'original' ? 'Replaced original' : 'Deleted file' ?></td>
        <td><?= e(strtoupper((string) $t['format'])) ?></td>
        <td><?= $t['width'] ? (int) $t['width'] . '×' . (int) $t['height'] : '—' ?></td>
        <td><?= e(Media::humanBytes((int) $t['bytes'])) ?></td>
        <td><?= e(fmt_date((string) $t['trashed_at'], 'j M, H:i')) ?><?= $t['trashed_by_name'] ? '<br><small>' . e((string) $t['trashed_by_name']) . '</small>' : '' ?></td>
        <td><?= e($left((string) $t['expires_at'])) ?></td>
        <td class="actions">
          <button type="submit" name="one" value="restore:<?= $tid ?>" class="btn sm ghost">Restore<span class="sr-only"> <?= e($nm) ?></span></button>
          <a class="btn sm ghost" href="media-file.php?trash=<?= $tid ?>&amp;download=1">Download<span class="sr-only"> <?= e($nm) ?></span></a>
          <button type="submit" name="one" value="purge:<?= $tid ?>" class="btn sm danger" data-confirm="Delete “<?= e($nm) ?>” permanently? This cannot be undone.">Delete<span class="sr-only"> <?= e($nm) ?> permanently</span></button>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</form>
<?= admin_pager_bar($pg, 'media-trash.php', 'items', [25, 50, 100]) ?>
<script>
(function(){
  var all = document.getElementById('tAll'), f = document.getElementById('trashForm');
  if (all) all.addEventListener('change', function(){ f.querySelectorAll('.t-check').forEach(function(c){ c.checked = all.checked; }); });
  f.addEventListener('submit', function(e){
    if (e.submitter && e.submitter.name === 'one') return;
    if (!f.querySelector('.t-check:checked')) { e.preventDefault(); alert('Select at least one item first.'); }
  });
})();
</script>
<?php require __DIR__ . '/includes/foot.php';
