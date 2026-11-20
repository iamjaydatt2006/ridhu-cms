<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Ads;

Auth::requirePermission('ads');

$errors = [];
$form = ['id' => 0, 'title' => '', 'ad_type' => 'image', 'ad_client' => '', 'ad_slot' => '', 'ad_format' => 'auto', 'placement' => 'header_leaderboard', 'image' => '', 'target_url' => '',
         'devices' => 'all', 'priority' => 100, 'min_height' => 0, 'session_cap' => 0, 'is_active' => 1, 'start_date' => '', 'end_date' => '', 'html_code' => ''];
$uid = (int) Auth::id();
// Raw ad code (third-party tags) runs on every reader's page, so only admins may add or change it.
$canCode = Auth::isAdmin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'delete') {
        if (($id = (int) ($_POST['id'] ?? 0)) > 0) {
            $victim = Ads::find($id);
            if ($victim !== null && in_array((string) $victim['ad_type'], Ads::CODE_TYPES, true) && !$canCode) {
                $_SESSION['_admin_flash'] = 'Only an admin can delete an ad that uses code.';
                redirect(base_url('admin/ads.php'));
            }
            Ads::delete($id, $uid);
        }
        $_SESSION['_admin_flash'] = 'Ad deleted.';
        redirect(base_url('admin/ads.php'));
    }
    if ($action === 'toggle') {
        if (($a = Ads::find((int) ($_POST['id'] ?? 0))) !== null) {
            $a['is_active'] = $a['is_active'] ? 0 : 1;
            Ads::update((int) $a['id'], array_map(static fn ($v) => $v ?? '', $a), $uid);
        }
        $_SESSION['_admin_flash'] = 'Ad updated.';
        redirect(base_url('admin/ads.php'));
    }

    $devs = array_values(array_intersect(['desktop', 'tablet', 'mobile'], (array) ($_POST['devices'] ?? [])));
    $form = [
        'id'          => (int) ($_POST['id'] ?? 0),
        'title'       => trim((string) ($_POST['title'] ?? '')),
        'ad_type'     => array_key_exists((string) ($_POST['ad_type'] ?? ''), Ads::TYPES) ? (string) $_POST['ad_type'] : 'image',
        'ad_client'   => strtolower(trim((string) ($_POST['ad_client'] ?? ''))),
        'ad_slot'     => trim((string) ($_POST['ad_slot'] ?? '')),
        'ad_format'   => array_key_exists((string) ($_POST['ad_format'] ?? ''), Ads::FORMATS) ? (string) $_POST['ad_format'] : 'auto',
        'placement'   => (string) ($_POST['placement'] ?? ''),
        'image'       => trim((string) ($_POST['image'] ?? '')),
        'target_url'  => trim((string) ($_POST['target_url'] ?? '')),
        'devices'     => $devs === [] || count($devs) === 3 ? 'all' : implode(',', $devs),
        'priority'    => max(0, min(999, (int) ($_POST['priority'] ?? 100))),
        'min_height'  => max(0, min(1200, (int) ($_POST['min_height'] ?? 0))),
        'session_cap' => max(0, min(100, (int) ($_POST['session_cap'] ?? 0))),
        'is_active'   => isset($_POST['is_active']) ? 1 : 0,
        'start_date'  => trim((string) ($_POST['start_date'] ?? '')),
        'end_date'    => trim((string) ($_POST['end_date'] ?? '')),
        'html_code'   => '',
    ];
    $existing = $form['id'] > 0 ? Ads::find($form['id']) : null;
    // Code ads (AdSense units, HTML, scripts, iframes) run on every reader's page: admins only.
    if (!$canCode) {
        if ($existing !== null && in_array((string) $existing['ad_type'], Ads::CODE_TYPES, true)) {
            $errors[] = 'This ad uses code: only an admin can change it.';
        }
        if (in_array($form['ad_type'], Ads::CODE_TYPES, true)) {
            $errors[] = 'Only an admin can create AdSense, code, script or iframe ads.';
        }
        foreach (['ad_client', 'ad_slot'] as $k) { $form[$k] = (string) ($existing[$k] ?? ''); }
    }
    $form['html_code'] = $canCode && in_array($form['ad_type'], ['html', 'script'], true) ? trim((string) ($_POST['html_code'] ?? '')) : ($canCode ? '' : (string) ($existing['html_code'] ?? ''));
    if ($form['ad_type'] === 'adsense') {
        if ($form['ad_client'] !== '' && preg_match('/^pub-\d{16}$/', $form['ad_client'])) { $form['ad_client'] = 'ca-' . $form['ad_client']; }
        if ($form['ad_client'] !== '' && !preg_match('/^ca-pub-\d{16}$/', $form['ad_client'])) { $errors[] = 'Ad client must look like ca-pub-1234567890123456 (blank = the Publisher ID in Integrations → Google AdSense).'; }
        if (!preg_match('/^\d{6,12}$/', $form['ad_slot'])) { $errors[] = 'Ad slot is the number in data-ad-slot="…" of the ad unit code (AdSense → Ads → By ad unit).'; }
        if ($form['ad_client'] === '' && App\Integrations\Config::adsenseClient() === '') { $errors[] = 'Enter the Publisher ID in Integrations → Google AdSense first, or the ad client here.'; }
    } else {
        $form['ad_client'] = $form['ad_slot'] = '';
    }
    if ($form['ad_type'] === 'iframe' && !preg_match('#^https://[^\s"<>]+$#', $form['target_url'])) {
        $errors[] = 'An iframe ad needs the https:// address of the ad page (Target URL).';
    }
    if (in_array($form['ad_type'], ['html', 'script'], true) && $form['html_code'] === '' && $canCode) {
        $errors[] = 'Paste the ad code.';
    }
    if ($form['ad_type'] === 'adsense' && $form['html_code'] === '' && preg_match('/adsbygoogle/', (string) ($_POST['html_code'] ?? ''))) {
        $errors[] = 'For an AdSense unit enter its slot number; the code is built for you.';
    }
    foreach (['start_date' => 'Start date', 'end_date' => 'End date'] as $dk => $dl) {
        if ($form[$dk] !== '' && (\DateTime::createFromFormat('Y-m-d', $form[$dk]) === false || \DateTime::createFromFormat('Y-m-d', $form[$dk])->format('Y-m-d') !== $form[$dk])) {
            $errors[] = $dl . ' is not a valid date.';
        }
    }
    if ($form['start_date'] !== '' && $form['end_date'] !== '' && $form['end_date'] < $form['start_date']) {
        $errors[] = 'End date must be on or after the start date.';
    }
    if (mb_strlen($form['html_code']) > 20000) {
        $errors[] = 'Ad code is too long (20,000 characters at most).';
    }
    if ($form['title'] === '')                                  { $errors[] = 'Title is required.'; }
    if (!in_array($form['placement'], Ads::placements(), true)) { $errors[] = 'Invalid placement.'; }
    // Image field holds one or more URLs (one per line); each may be a full URL OR a site-relative /path.
    $okUrl   = static fn (string $u): bool => $u !== '' && (filter_var($u, FILTER_VALIDATE_URL) !== false || $u[0] === '/');
    $imgList = array_values(array_filter(array_map('trim', preg_split('/[\r\n]+/', $form['image']) ?: [])));
    $form['image'] = implode("\n", $imgList); // normalise — strip blank lines / stray spaces
    if ($form['ad_type'] === 'image' && $imgList === []) {
        $errors[] = 'Add at least one image.';
    } elseif (count(array_filter($imgList, $okUrl)) !== count($imgList)) {
        $errors[] = 'Each image must be a valid URL or a /path.';
    }
    if ($form['target_url'] === '#') { $form['target_url'] = ''; } // "#" = no link (optional field)
    if ($form['target_url'] !== '' && !$okUrl($form['target_url'])) { $errors[] = 'Target URL is not valid.'; }

    if ($errors === []) {
        if ($form['id'] > 0) { Ads::update($form['id'], $form, $uid); $msg = 'Ad updated.'; }
        else                 { Ads::create($form, $uid);             $msg = 'Ad created.'; }
        if ($form['ad_type'] === 'adsense' && !App\Integrations\Config::adsenseOn()) {
            $msg .= ' It stays hidden until Google AdSense is turned on in Integrations & Monetization.';
        }
        $_SESSION['_admin_flash'] = $msg;
        redirect(base_url('admin/ads.php'));
    }
}

if ($form['id'] === 0 && isset($_GET['edit']) && ($a = Ads::find((int) $_GET['edit'])) !== null) {
    $form = array_map(static fn ($v) => $v ?? '', array_intersect_key($a, $form)) + $form;
    $form['id'] = (int) $a['id'];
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
$bulk        = bulk_resource('ads');
require __DIR__ . '/includes/head.php';

?>
<div class="page-head">
  <div><h1>Ads</h1><p><?= $aTotal ?> ad<?= $aTotal === 1 ? '' : 's' ?> &middot; shown by placement, within their dates, highest priority first</p></div>
  <?php if (Auth::isAdmin()): ?><div class="page-actions"><a class="btn ghost" href="integrations.php?tab=ads"><i class="fa-solid fa-sliders" aria-hidden="true"></i>Advertising settings</a></div><?php endif; ?>
</div>
<?php if (!App\Integrations\Config::on('int_ads_on')): ?><div class="alert alert-warning" role="status">Advertisements are turned off for the whole website (Integrations &amp; Monetization → Advertising).</div><?php endif; ?>

<?php if ($flash !== null): ?>
<div class="alert alert-success"><?= e((string) $flash) ?></div>
<?php endif; ?>
<?php if ($errors !== []): ?>
<div class="alert alert-danger"><?= e(implode(' ', $errors)) ?></div>
<?php endif; ?>

<?php $bulkStates = bulk_states($bulk, array_map(static fn ($a) => (int) $a['id'], $ads)); ?>
<?= bulk_toolbar($bulk, [], $aTotal) ?>

<div class="rep-grid">
  <div class="panel">
    <div class="panel-body tbl-wrap">
      <table class="tbl-cards" aria-label="Ads">
        <thead><tr><?php if ($bulk !== null): ?><th scope="col" class="bulk-cell"><?= bulk_check_all('Select every ad on this page') ?></th><?php endif; ?><th scope="col">Ad</th><th scope="col">Placement</th><th scope="col">Schedule</th><th scope="col">Status</th><th scope="col">Action</th></tr></thead>
        <tbody>
        <?php if ($ads === []): ?>
          <tr><td colspan="<?= $bulk !== null ? 6 : 5 ?>" class="tbl-empty">No ads yet. Add one using the form.</td></tr>
        <?php else: foreach ($ads as $a): $imgs = ad_images($a); ?>
          <tr>
            <?php if ($bulk !== null): ?><td class="bulk-cell"><?= bulk_check($bulk, (int) $a['id'], $bulkStates, (string) $a['title']) ?></td><?php endif; ?>
            <td><div style="display:flex;gap:12px;align-items:center"><span style="position:relative;flex-shrink:0"><img src="<?= e($imgs[0] ?? '') ?>" alt="" style="width:64px;height:34px;object-fit:cover;border-radius:0;background:#eee;display:block"><?php if (count($imgs) > 1): ?><b style="position:absolute;bottom:2px;right:2px;background:rgba(0,0,0,.65);color:#fff;font-size:var(--fs-2xs);font-weight:700;padding:0 4px;border-radius:0">+<?= count($imgs) - 1 ?></b><?php endif; ?></span><div class="t-title"><?= e($a['title']) ?></div></div></td>
            <td><span class="pill"><?= e(Ads::PLACEMENTS[(string) $a['placement']][1] ?? str_replace('_', ' ', (string) $a['placement'])) ?></span> <span class="pill"><?= e(Ads::TYPES[(string) $a['ad_type']] ?? (string) $a['ad_type']) ?></span><?= $a['devices'] !== 'all' ? ' <span class="pill" title="Devices">' . e(ucwords(str_replace(',', ', ', (string) $a['devices']))) . '</span>' : '' ?></td>
            <td class="nowrap" style="font-size:var(--fs-sm)"><?= $a['start_date'] || $a['end_date'] ? e(($a['start_date'] ? date('M j, Y', strtotime((string) $a['start_date'])) : 'Now') . ' – ' . ($a['end_date'] ? date('M j, Y', strtotime((string) $a['end_date'])) : 'no end')) : '<span style="color:var(--muted)">Always</span>' ?></td>
            <?php $st = Ads::state($a); ?>
            <td><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>"><?php $stLabel = ['live' => 'Live', 'scheduled' => 'Scheduled', 'expired' => 'Expired', 'off' => 'Off'][$st]; ?><button type="submit" title="<?= $a['is_active'] ? 'Turn off' : 'Turn on' ?>" aria-label="<?= e($stLabel . ' — ' . ($a['is_active'] ? 'turn off ' : 'turn on ') . $a['title']) ?>"><?= ['live' => '<span class="pill p-pub">Live</span>', 'scheduled' => '<span class="pill p-sched">Scheduled</span>', 'expired' => '<span class="pill p-rej">Expired</span>', 'off' => '<span class="pill p-draft">Off</span>'][$st] ?></button></form></td>
            <td><div class="row-act">
              <a title="Edit" aria-label="Edit" href="ads.php?edit=<?= (int) $a['id'] ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i></a>
              <form method="post" style="display:inline" data-confirm="Delete this ad? This cannot be undone."><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>"><button type="submit" title="Delete" aria-label="Delete" style="color:var(--muted)"><i class="fa-solid fa-trash" aria-hidden="true"></i></button></form>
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
        <label class="f-label">Type<select name="ad_type" id="ad_type">
          <?php foreach (Ads::TYPES as $tk => $tl): if (!$canCode && in_array($tk, Ads::CODE_TYPES, true) && $form['ad_type'] !== $tk) { continue; } ?><option value="<?= e($tk) ?>"<?= $form['ad_type'] === $tk ? ' selected' : '' ?>><?= e($tl) ?></option><?php endforeach; ?>
        </select></label>
        <?php if (!$canCode): ?><p class="hint" style="margin:0"><i class="fa-solid fa-lock" aria-hidden="true"></i> AdSense, code, script and iframe ads run code on every reader's page, so only an admin can add them.</p><?php endif; ?>
        <fieldset class="ad-fs" data-for="adsense"><legend>AdSense ad unit</legend>
          <label class="f-label">Ad slot <small>(data-ad-slot from AdSense → Ads → By ad unit)</small><input name="ad_slot" inputmode="numeric" value="<?= e((string) $form['ad_slot']) ?>" placeholder="1234567890"></label>
          <label class="f-label">Ad client <small>(blank = <?= e(App\Integrations\Config::adsenseClient() ?: 'the Publisher ID in Integrations') ?>)</small><input name="ad_client" value="<?= e((string) $form['ad_client']) ?>" placeholder="ca-pub-…"></label>
          <label class="f-label">Format<select name="ad_format"><?php foreach (Ads::FORMATS as $fk => $fl): ?><option value="<?= e($fk) ?>"<?= $form['ad_format'] === $fk ? ' selected' : '' ?>><?= e($fl) ?></option><?php endforeach; ?></select></label>
          <p class="hint" style="margin:0">The unit's code is built from these fields; the AdSense library loads once per page. <?= App\Integrations\Config::adsenseOn() ? '' : '<strong>Google AdSense is off in Integrations, so this unit is not shown yet.</strong>' ?></p>
        </fieldset>
        <?php $adSizes = array_map(static fn (array $p): string => $p[2], Ads::PLACEMENTS); $areas = []; foreach (Ads::PLACEMENTS as $pk => $pd) { $areas[$pd[0]][$pk] = $pd[1]; } ?>
        <label class="f-label">Placement<select id="ad_placement" name="placement">
          <?php foreach ($areas as $area => $opts): ?><optgroup label="<?= e($area) ?>"><?php foreach ($opts as $pl => $pll): ?><option value="<?= e($pl) ?>" data-size="<?= e($adSizes[$pl] ?? '') ?>"<?= $form['placement'] === $pl ? ' selected' : '' ?>><?= e($pll) ?></option><?php endforeach; ?></optgroup><?php endforeach; ?>
        </select></label>
        <div class="f-label" data-for="image">Images <span style="font-weight:400;color:var(--muted)">&mdash; preferred size <b id="adPrefSize" style="color:var(--brand)"><?= e($adSizes[$form['placement']] ?? '—') ?></b> px &middot; 1 se zyada = slider</span>
          <div style="display:flex;gap:8px;align-items:flex-start">
            <textarea id="ad_image" aria-label="Image URLs, one per line" name="image" rows="3" placeholder="Har line par ek image URL — Media/Upload se add karein" style="resize:vertical;font-size:var(--fs-sm);line-height:1.55"><?= e($form['image']) ?></textarea>
            <div style="display:flex;flex-direction:column;gap:8px">
              <button type="button" class="btn media-pick-btn" data-target="#ad_image" data-append style="padding:8px 12px;white-space:nowrap"><i class="fa-solid fa-images" aria-hidden="true"></i>Media</button>
              <button type="button" class="btn ghost media-upload-btn" data-target="#ad_image" data-append><i class="fa-solid fa-upload" aria-hidden="true"></i>Upload</button>
            </div>
          </div>
          <div id="ad_image_prev" class="ad-img-strip"></div>
        </div>
        <label class="f-label" data-for="image iframe"><span data-for="image">Link (target URL)</span><span data-for="iframe">Ad page address (https://, shown in a sandboxed frame)</span><input name="target_url" value="<?= e($form['target_url']) ?>" placeholder="https://…"></label>
        <div class="row">
          <label class="f-label">Start date<input type="date" name="start_date" value="<?= e($form['start_date']) ?>"></label>
          <label class="f-label">End date<input type="date" name="end_date" value="<?= e($form['end_date']) ?>"></label>
        </div>
        <p class="hint" style="margin:0">Blank dates = runs until you turn it off. Dates use the site time zone (<?= e(date_default_timezone_get()) ?>).</p>
        <?php if ($canCode): ?>
        <label class="f-label" data-for="html script">Ad code <small style="font-weight:400;color:var(--muted)">(optional, admins only; replaces the images. Scripts must come from hosts allowed in the site's security policy.)</small>
          <textarea name="html_code" rows="5" spellcheck="false" style="font-family:var(--font-mono,monospace);font-size:12px" placeholder="&lt;ins class=&quot;adsbygoogle&quot; …&gt;&lt;/ins&gt;"><?= e($form['html_code']) ?></textarea></label>
        <?php elseif ($form['html_code'] !== ''): ?>
        <p class="hint" style="margin:0"><i class="fa-solid fa-lock" aria-hidden="true"></i> This ad uses ad code, which only an admin can change.</p>
        <?php endif; ?>
        <fieldset class="ad-fs"><legend>Devices</legend>
          <div class="ad-devs"><?php $dv = $form['devices'] === 'all' ? ['desktop', 'tablet', 'mobile'] : explode(',', (string) $form['devices']); foreach (['desktop' => 'Desktop', 'tablet' => 'Tablet', 'mobile' => 'Mobile'] as $dk => $dl): ?>
            <label class="ep-check"><input type="checkbox" name="devices[]" value="<?= $dk ?>"<?= in_array($dk, $dv, true) ? ' checked' : '' ?>> <?= $dl ?></label><?php endforeach; ?></div>
          <p class="hint" style="margin:0">By screen width (phones under 768px, tablets to 1023px), not by guessing the device from the browser name.</p>
        </fieldset>
        <div class="row">
          <label class="f-label">Priority <small>(higher wins)</small><input type="number" name="priority" min="0" max="999" value="<?= (int) $form['priority'] ?>"></label>
          <label class="f-label">Reserved height (px) <small>(stops the page jumping)</small><input type="number" name="min_height" min="0" max="1200" value="<?= (int) $form['min_height'] ?>" placeholder="e.g. 90 or 250"></label>
        </div>
        <label class="f-label" data-for="adsense html script iframe">At most … times per visit <small>(0 = no limit; counted in the visitor's browser)</small><input type="number" name="session_cap" min="0" max="100" value="<?= (int) $form['session_cap'] ?>"></label>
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
  /* show the fields of the chosen ad type */
  var tsel = document.getElementById('ad_type');
  function byType(){ var t = tsel ? tsel.value : 'image'; document.querySelectorAll('[data-for]').forEach(function(el){ el.hidden = el.getAttribute('data-for').split(' ').indexOf(t) < 0; }); }
  if(tsel){ tsel.addEventListener('change', byType); byType(); }
  var psel = document.getElementById('ad_placement'), psize = document.getElementById('adPrefSize');
  if(psel && psize){ psel.addEventListener('change', function(){ var o = psel.options[psel.selectedIndex]; psize.textContent = (o && o.getAttribute('data-size')) || '—'; }); }
})();
</script>
<?php require __DIR__ . '/includes/foot.php';
