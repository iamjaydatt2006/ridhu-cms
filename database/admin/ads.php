<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Ads;

Auth::requirePermission('ads');

$errors = [];
$form = ['id' => 0, 'title' => '', 'placement' => 'header_leaderboard', 'image' => '', 'target_url' => '', 'is_active' => 1];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'delete') {
        if (($id = (int) ($_POST['id'] ?? 0)) > 0) { Ads::delete($id); }
        $_SESSION['_admin_flash'] = 'Ad deleted.';
        redirect(base_url('admin/ads.php'));
    }
    if ($action === 'toggle') {
        if (($a = Ads::find((int) ($_POST['id'] ?? 0))) !== null) {
            $a['is_active'] = $a['is_active'] ? 0 : 1;
            Ads::update((int) $a['id'], $a);
        }
        $_SESSION['_admin_flash'] = 'Ad updated.';
        redirect(base_url('admin/ads.php'));
    }

    $form = [
        'id'         => (int) ($_POST['id'] ?? 0),
        'title'      => trim((string) ($_POST['title'] ?? '')),
        'placement'  => (string) ($_POST['placement'] ?? ''),
        'image'      => trim((string) ($_POST['image'] ?? '')),
        'target_url' => trim((string) ($_POST['target_url'] ?? '')),
        'is_active'  => isset($_POST['is_active']) ? 1 : 0,
    ];
    if ($form['title'] === '')                                  { $errors[] = 'Title is required.'; }
    if (!in_array($form['placement'], Ads::placements(), true)) { $errors[] = 'Invalid placement.'; }
    // Image field holds one or more URLs (one per line); each may be a full URL OR a site-relative /path.
    $okUrl   = static fn (string $u): bool => $u !== '' && (filter_var($u, FILTER_VALIDATE_URL) !== false || $u[0] === '/');
    $imgList = array_values(array_filter(array_map('trim', preg_split('/[\r\n]+/', $form['image']) ?: [])));
    $form['image'] = implode("\n", $imgList); // normalise — strip blank lines / stray spaces
    if ($imgList === []) {
        $errors[] = 'At least one image URL is required.';
    } elseif (count(array_filter($imgList, $okUrl)) !== count($imgList)) {
        $errors[] = 'Each image must be a valid URL or a /path.';
    }
    if ($form['target_url'] === '#') { $form['target_url'] = ''; } // "#" = no link (optional field)
    if ($form['target_url'] !== '' && !$okUrl($form['target_url'])) { $errors[] = 'Target URL is not valid.'; }

    if ($errors === []) {
        if ($form['id'] > 0) { Ads::update($form['id'], $form); $msg = 'Ad updated.'; }
        else                 { Ads::create($form);             $msg = 'Ad created.'; }
        $_SESSION['_admin_flash'] = $msg;
        redirect(base_url('admin/ads.php'));
    }
}

if ($form['id'] === 0 && isset($_GET['edit']) && ($a = Ads::find((int) $_GET['edit'])) !== null) {
    $form = ['id' => (int) $a['id'], 'title' => $a['title'], 'placement' => $a['placement'], 'image' => (string) ($a['image'] ?? ''), 'target_url' => (string) ($a['target_url'] ?? ''), 'is_active' => (int) $a['is_active']];
}

$allAds = Ads::all();
$aTotal = count($allAds);
$aPages = max(1, (int) ceil($aTotal / 20));
$aPage  = min(max(1, (int) ($_GET['page'] ?? 1)), $aPages);
$ads    = array_slice($allAds, ($aPage - 1) * 20, 20);
$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

$adminTitle  = 'Ads';
$adminActive = 'ads';
require __DIR__ . '/includes/head.php';

?>
<div class="page-head">
  <div><h1>Ads</h1><p><?= count($ads) ?> ad<?= count($ads) === 1 ? '' : 's' ?> &middot; served from the database by placement</p></div>
</div>

<?php if ($flash !== null): ?>
<div class="alert alert-success"><?= e((string) $flash) ?></div>
<?php endif; ?>
<?php if ($errors !== []): ?>
<div class="alert alert-danger"><?= e(implode(' ', $errors)) ?></div>
<?php endif; ?>

<div class="rep-grid">
  <div class="panel">
    <div class="panel-body tbl-wrap">
      <table>
        <thead><tr><th scope="col">Ad</th><th scope="col">Placement</th><th scope="col">Images</th><th scope="col">Active</th><th scope="col">Action</th></tr></thead>
        <tbody>
        <?php if ($ads === []): ?>
          <tr><td colspan="5" style="text-align:center;padding:32px;color:var(--muted)">No ads yet. Add one using the form.</td></tr>
        <?php else: foreach ($ads as $a): $imgs = ad_images($a); ?>
          <tr>
            <td><div style="display:flex;gap:12px;align-items:center"><span style="position:relative;flex-shrink:0"><img src="<?= e($imgs[0] ?? '') ?>" alt="<?= e($a['title']) ?>" title="<?= e($a['title']) ?>" style="width:64px;height:34px;object-fit:cover;border-radius:0;background:#eee;display:block"><?php if (count($imgs) > 1): ?><b style="position:absolute;bottom:2px;right:2px;background:rgba(0,0,0,.65);color:#fff;font-size:var(--fs-2xs);font-weight:700;padding:0 4px;border-radius:0">+<?= count($imgs) - 1 ?></b><?php endif; ?></span><div class="t-title"><?= e($a['title']) ?></div></div></td>
            <td><span class="pill"><?= e(str_replace('_', ' ', (string) $a['placement'])) ?></span></td>
            <td><span style="font-weight:600"><?= count($imgs) ?></span> <span style="color:var(--muted);font-size:var(--fs-xs)"><?= count($imgs) === 1 ? 'image' : 'images' ?></span></td>
            <td><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>"><button type="submit"><?= $a['is_active'] ? '<span class="pill p-pub">On</span>' : '<span class="pill p-draft">Off</span>' ?></button></form></td>
            <td><div class="row-act">
              <a title="Edit" aria-label="Edit" href="ads.php?edit=<?= (int) $a['id'] ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i></a>
              <form method="post" style="display:inline" onsubmit="return confirm('Delete this ad?');"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>"><button type="submit" title="Delete" aria-label="Delete" style="color:var(--muted)"><i class="fa-solid fa-trash" aria-hidden="true"></i></button></form>
            </div></td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
      <?= admin_pager($aPage, $aPages, 'ads.php') ?>
    </div>
  </div>

  <div class="panel">
    <div class="panel-head"><h2 class="panel-title"><?= $form['id'] ? 'Edit Ad' : 'Add Ad' ?></h2></div>
    <div class="panel-body pad">
      <form method="post" autocomplete="off" style="display:flex;flex-direction:column;gap:12px">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="<?= (int) $form['id'] ?>">
        <label class="f-label">Title<input name="title" value="<?= e($form['title']) ?>" required></label>
        <?php $adSizes = ['header_leaderboard' => '970 × 90', 'below_hero' => '970 × 90', 'home_mid_1' => '970 × 90', 'home_mid_2' => '970 × 90', 'home_mid_3' => '970 × 90', 'home_box_1' => '300 × 250', 'home_box_2' => '300 × 250', 'home_box_3' => '300 × 250', 'showbiz_side' => '300 × 250', 'sidebar_300x250' => '300 × 250', 'sidebar_300x600' => '300 × 600', 'in_article' => '728 × 90', 'footer' => '970 × 90', 'sticky_mobile' => '320 × 50']; ?>
        <label class="f-label">Placement<select id="ad_placement" name="placement">
          <?php foreach (Ads::placements() as $pl): ?><option value="<?= e($pl) ?>" data-size="<?= e($adSizes[$pl] ?? '') ?>"<?= $form['placement'] === $pl ? ' selected' : '' ?>><?= e(str_replace('_', ' ', $pl)) ?></option><?php endforeach; ?>
        </select></label>
        <div class="f-label">Images <span style="font-weight:400;color:var(--muted)">&mdash; preferred size <b id="adPrefSize" style="color:var(--brand)"><?= e($adSizes[$form['placement']] ?? '—') ?></b> px &middot; 1 se zyada = slider</span>
          <div style="display:flex;gap:8px;align-items:flex-start">
            <textarea id="ad_image" aria-label="Image URLs, one per line" name="image" rows="3" placeholder="Har line par ek image URL — Media/Upload se add karein" style="resize:vertical;font-size:var(--fs-sm);line-height:1.55"><?= e($form['image']) ?></textarea>
            <div style="display:flex;flex-direction:column;gap:8px">
              <button type="button" class="btn media-pick-btn" data-target="#ad_image" data-append style="padding:8px 12px;white-space:nowrap"><i class="fa-solid fa-images" aria-hidden="true"></i>Media</button>
              <button type="button" class="btn ghost media-upload-btn" data-target="#ad_image" data-append><i class="fa-solid fa-upload" aria-hidden="true"></i>Upload</button>
            </div>
          </div>
          <div id="ad_image_prev" class="ad-img-strip"></div>
        </div>
        <label class="f-label">Target URL<input name="target_url" value="<?= e($form['target_url']) ?>" placeholder="https://…"></label>
        <label style="display:flex;gap:8px;align-items:center;font-size:var(--fs-sm);font-weight:600"><input type="checkbox" name="is_active" <?= $form['is_active'] ? 'checked' : '' ?>> Active</label>
        <button class="btn" type="submit" style="justify-content:center"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i><?= $form['id'] ? 'Update Ad' : 'Create Ad' ?></button>
        <?php if ($form['id']): ?><a href="ads.php" style="text-align:center;font-size:var(--fs-sm);color:var(--muted)">Cancel edit</a><?php endif; ?>
      </form>
    </div>
  </div>
</div>
<script>
(function(){
  var ta = document.getElementById('ad_image'), strip = document.getElementById('ad_image_prev');
  if(!ta || !strip) return;
  function urls(){ return ta.value.split(/[\r\n]+/).map(function(s){return s.trim();}).filter(Boolean); }
  function render(){
    strip.innerHTML = urls().map(function(u, i){
      return '<span class="ad-img-thumb"><img src="'+u.replace(/"/g,'&quot;')+'" alt=""><b>'+(i+1)+'</b><button type="button" data-i="'+i+'" title="Remove image" aria-label="Remove image '+(i+1)+'"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></span>';
    }).join('');
  }
  strip.addEventListener('click', function(e){
    var b = e.target.closest('button[data-i]'); if(!b) return;
    var list = urls(); list.splice(+b.getAttribute('data-i'), 1);
    ta.value = list.join('\n'); render();
  });
  ta.addEventListener('input', render);
  render();
  var psel = document.getElementById('ad_placement'), psize = document.getElementById('adPrefSize');
  if(psel && psize){ psel.addEventListener('change', function(){ var o = psel.options[psel.selectedIndex]; psize.textContent = (o && o.getAttribute('data-size')) || '—'; }); }
})();
</script>
<?php require __DIR__ . '/includes/foot.php';
