<?php

declare(strict_types=1);

/**
 * Admin → Appearance: branding, header, navigation menus, homepage sections, footer,
 * typography, layout and theme colours, with a live preview of the unpublished draft.
 * Option storage and validation: App\Appearance. Menus: App\Nav.
 */
require __DIR__ . '/includes/guard.php';

use App\Appearance;
use App\Auth;
use App\Nav;

Auth::requirePermission('appearance');

$groups = Appearance::GROUPS;
$tab    = array_key_exists((string) ($_GET['tab'] ?? ''), $groups) ? (string) $_GET['tab'] : 'branding';
$menu   = array_key_exists((string) ($_GET['menu'] ?? ''), Nav::MENUS) ? (string) $_GET['menu'] : 'header';
$isAjax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
$self   = static fn (array $q = []): string => 'appearance.php?' . http_build_query(['tab' => $tab] + ($tab === 'nav' ? ['menu' => $menu] : []) + $q);

// Newsletter sign-ups as CSV (Footer tab).
if (($_GET['export'] ?? '') === 'newsletter') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="newsletter-subscribers-' . date('Ymd') . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['email', 'status', 'subscribed_at']);
    foreach (App\Database::select('SELECT email, status, created_at FROM newsletter_subscribers ORDER BY created_at DESC, id DESC') as $r) {
        // A leading = + - @ would run as a formula in spreadsheet apps.
        fputcsv($out, array_map(static fn ($v): string => preg_match('/^[=+\-@]/', (string) $v) ? "'" . $v : (string) $v, [$r['email'], $r['status'], $r['created_at']]));
    }
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    $group  = array_key_exists((string) ($_POST['group'] ?? ''), $groups) ? (string) $_POST['group'] : $tab;
    $msg    = '';
    $errs   = [];
    try {
        switch ($action) {
            case 'draft':
            case 'publish':
                [$clean, $errs] = Appearance::validate($_POST, $group);
                if ($errs === []) {
                    Appearance::saveDraft($clean);
                    if ($action === 'publish') {
                        $n   = Appearance::publish();
                        $msg = $n > 0 ? 'Published. Readers now see the new appearance.' : 'Nothing to publish.';
                    } else {
                        $msg = 'Draft saved. Readers still see the published version.';
                    }
                }
                break;
            case 'discard':
                Appearance::discardDraft();
                $msg = 'Draft discarded.';
                break;
            case 'reset':
                Appearance::reset($group);
                $msg = ($groups[$group][0] ?? 'Appearance') . ' reset to the defaults. Use Undo to bring the previous values back.';
                break;
            case 'undo':
                $msg = Appearance::undo() ? 'Previous values restored.' : 'Nothing to undo.';
                break;
            case 'nav_save':
                [$item, $errs] = Nav::validate($_POST + ['menu' => $menu]);
                if ($errs === []) {
                    Nav::save($item, (int) ($_POST['id'] ?? 0));
                    $msg = 'Menu saved. The change is live.';
                }
                break;
            case 'nav_delete':
                Nav::delete((int) ($_POST['id'] ?? 0));
                $msg = 'Menu item deleted.';
                break;
            case 'nav_toggle':
                Nav::toggle((int) ($_POST['id'] ?? 0));
                $msg = 'Menu item updated.';
                break;
            case 'nav_move':
                Nav::move((int) ($_POST['id'] ?? 0), ($_POST['dir'] ?? '') === 'up' ? -1 : 1);
                $msg = 'Order updated.';
                break;
            case 'nav_import':
                $n   = Nav::importDefaults($menu);
                $msg = $n > 0 ? $n . ' items copied from the current menu. Edit them below.' : 'This menu already has items.';
                break;
            default:
                $errs[] = 'Unknown action.';
        }
    } catch (\RuntimeException $e) {
        $errs[] = $e->getMessage();
    }
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $errs === [], 'message' => $msg, 'errors' => $errs, 'draft' => count(Appearance::draft())]);
        exit;
    }
    $_SESSION[$errs === [] ? '_admin_flash' : '_admin_flash_err'] = $errs === [] ? $msg : implode(' ', $errs);
    if ($errs !== [] && in_array($action, ['draft', 'publish', 'nav_save'], true)) {
        $_SESSION['_ap_old'] = $_POST;   // give the form back as typed
    }
    redirect(base_url('admin/' . $self()));
}

$flash    = $_SESSION['_admin_flash'] ?? null;
$flashErr = $_SESSION['_admin_flash_err'] ?? null;
$old      = $_SESSION['_ap_old'] ?? null;
unset($_SESSION['_admin_flash'], $_SESSION['_admin_flash_err'], $_SESSION['_ap_old']);

$draft  = Appearance::draft();
$fields = array_filter(Appearance::fields(), static fn (array $f): bool => $f[0] === $tab);
$value  = static function (string $key) use ($draft, $old): string {
    if (is_array($old) && array_key_exists($key, $old)) { return is_string($old[$key]) ? $old[$key] : ''; }
    if (array_key_exists($key, $draft)) { return $draft[$key]; }
    $raw = App\Settings::raw($key);
    if ($raw !== null && $raw !== '') { return $raw; }
    $f = Appearance::fields()[$key] ?? null;
    return $f !== null && $f[1] === 'color' ? (string) App\Settings::brand($key, '') : (string) ($f[2] ?? '');
};
$sample   = App\Articles::latest(1)[0]['slug'] ?? '';
$preview  = base_url(($tab === 'typography' && $sample !== '' ? 'article/' . rawurlencode((string) $sample) : '') . '?ap_preview=1');
$categories = App\Categories::all();

$adminTitle  = 'Appearance';
$adminActive = $tab === 'nav' ? 'appearance-nav' : 'appearance';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1>Appearance</h1><p>Change how the website looks. Edits are saved as a draft and previewed here; readers see them after you publish.</p></div>
  <div class="page-actions">
    <a class="btn ghost" href="<?= e(base_url('?ap_preview=1')) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-up-right-from-square" aria-hidden="true"></i>Open preview</a>
  </div>
</div>

<?php if ($flash !== null): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($flashErr !== null): ?><div class="alert alert-danger" role="alert"><?= e((string) $flashErr) ?></div><?php endif; ?>

<nav class="ap-tabs" aria-label="Appearance sections">
  <?php foreach ($groups as $g => [$label, $ic]): ?>
  <a href="appearance.php?tab=<?= e($g) ?>"<?= $g === $tab ? ' aria-current="page"' : '' ?>><i class="fa-solid <?= e($ic) ?>" aria-hidden="true"></i><?= e($label) ?></a>
  <?php endforeach; ?>
</nav>

<div class="ap-draft-bar" id="apDraftBar"<?= $draft === [] ? ' hidden' : '' ?>>
  <span><i class="fa-solid fa-pen-ruler" aria-hidden="true"></i><b id="apDraftN"><?= count($draft) ?></b> unpublished change<?= count($draft) === 1 ? '' : 's' ?> in the draft.</span>
  <form method="post" class="inline" data-confirm="Discard all unpublished changes?"><?= csrf_field() ?><input type="hidden" name="action" value="discard"><button class="btn sm ghost" type="submit"><i class="fa-solid fa-trash-can" aria-hidden="true"></i>Discard draft</button></form>
</div>

<div class="ap-grid">
  <div class="ap-form">
<?php if ($tab === 'nav'): ?>
    <?php $items = Nav::all($menu); $parents = array_values(array_filter($items, static fn (array $i): bool => empty($i['parent_id']))); ?>
    <section class="panel ae-sec" aria-labelledby="hNav">
      <h2 class="panel-title" id="hNav"><i class="fa-solid fa-bars" aria-hidden="true"></i>Menus</h2>
      <p class="hint">Menu changes are live as soon as you save them. An empty menu shows the built-in default.</p>
      <div class="seg" role="tablist" aria-label="Menu">
        <?php foreach (Nav::MENUS as $mk => $ml): ?><a role="tab" aria-selected="<?= $mk === $menu ? 'true' : 'false' ?>" href="appearance.php?tab=nav&amp;menu=<?= e($mk) ?>"><?= e($ml) ?></a><?php endforeach; ?>
      </div>
      <?php if ($items === []): ?>
      <div class="empty-box">
        <p>This menu has no items yet, so the site shows its default <?= $menu === 'header' || $menu === 'footer' ? 'category list' : 'links' ?>.</p>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="nav_import"><button class="btn sm" type="submit"><i class="fa-solid fa-file-import" aria-hidden="true"></i>Start from the current menu</button></form>
      </div>
      <?php else: ?>
      <ul class="nav-list">
        <?php foreach ($items as $it): $child = !empty($it['parent_id']); ?>
        <li class="<?= $child ? 'is-child' : '' ?><?= (int) $it['is_active'] ? '' : ' is-off' ?>">
          <span class="nl-main"><?php if ($child): ?><i class="fa-solid fa-turn-up fa-rotate-90" aria-hidden="true"></i><?php endif; ?><b><?= e((string) $it['label']) ?></b>
            <small><?= e(Nav::TYPES[(string) $it['type']] ?? '') ?>: <?= e($it['type'] === 'category' ? (string) ($it['category_name'] ?? 'deleted category') : (string) $it['url']) ?><?= (int) $it['new_tab'] ? ' · new tab' : '' ?><?= (int) $it['is_active'] ? '' : ' · hidden' ?></small></span>
          <span class="row-act">
            <?php foreach (['up' => 'fa-arrow-up', 'down' => 'fa-arrow-down'] as $dir => $ic): ?>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="nav_move"><input type="hidden" name="id" value="<?= (int) $it['id'] ?>"><input type="hidden" name="dir" value="<?= $dir ?>"><button type="submit" title="Move <?= $dir ?>" aria-label="Move <?= e((string) $it['label']) ?> <?= $dir ?>"><i class="fa-solid <?= $ic ?>" aria-hidden="true"></i></button></form>
            <?php endforeach; ?>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="nav_toggle"><input type="hidden" name="id" value="<?= (int) $it['id'] ?>"><button type="submit" title="<?= (int) $it['is_active'] ? 'Hide' : 'Show' ?>" aria-label="<?= (int) $it['is_active'] ? 'Hide' : 'Show' ?> <?= e((string) $it['label']) ?>"><i class="fa-solid <?= (int) $it['is_active'] ? 'fa-eye' : 'fa-eye-slash' ?>" aria-hidden="true"></i></button></form>
            <a href="<?= e($self(['edit' => (int) $it['id']])) ?>#navForm" title="Edit" aria-label="Edit <?= e((string) $it['label']) ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i></a>
            <form method="post" data-confirm="Delete “<?= e((string) $it['label']) ?>”<?= $child ? '' : ' and its drop-down items' ?>?"><?= csrf_field() ?><input type="hidden" name="action" value="nav_delete"><input type="hidden" name="id" value="<?= (int) $it['id'] ?>"><button type="submit" class="del" title="Delete" aria-label="Delete <?= e((string) $it['label']) ?>"><i class="fa-solid fa-trash" aria-hidden="true"></i></button></form>
          </span>
        </li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
    </section>

    <?php
      $editId = (int) ($_GET['edit'] ?? 0);
      $edit   = $editId > 0 ? (array_values(array_filter($items, static fn (array $i): bool => (int) $i['id'] === $editId))[0] ?? null) : null;
      $nv     = is_array($old) ? $old : ($edit ?? ['type' => 'internal', 'label' => '', 'url' => '', 'category_id' => 0, 'parent_id' => 0, 'is_active' => 1, 'new_tab' => 0]);
    ?>
    <section class="panel ae-sec" id="navForm" aria-labelledby="hNavForm">
      <h2 class="panel-title" id="hNavForm"><i class="fa-solid <?= $edit ? 'fa-pen' : 'fa-plus' ?>" aria-hidden="true"></i><?= $edit ? 'Edit menu item' : 'Add menu item' ?></h2>
      <form method="post" class="form-stack" id="navItemForm" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="nav_save">
        <input type="hidden" name="menu" value="<?= e($menu) ?>">
        <input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
        <div class="field"><label for="nvType">Link to</label>
          <select id="nvType" name="type"><?php foreach (Nav::TYPES as $tk => $tl): ?><option value="<?= $tk ?>"<?= ($nv['type'] ?? '') === $tk ? ' selected' : '' ?>><?= e($tl) ?></option><?php endforeach; ?></select></div>
        <div class="field" data-nv="category"><label for="nvCat">Category</label>
          <select id="nvCat" name="category_id"><option value="">Choose…</option><?php foreach ($categories as $c): ?><option value="<?= (int) $c['id'] ?>"<?= (int) ($nv['category_id'] ?? 0) === (int) $c['id'] ? ' selected' : '' ?>><?= e(($c['parent_id'] ? '— ' : '') . $c['name']) ?></option><?php endforeach; ?></select></div>
        <div class="field" data-nv="internal,external"><label for="nvUrl">Address</label>
          <input id="nvUrl" name="url" value="<?= e((string) ($nv['url'] ?? '')) ?>" maxlength="500" placeholder="/contact-us.php" aria-describedby="nvUrlHelp">
          <p class="hint" id="nvUrlHelp">Site pages start with <code>/</code>. External links start with <code>https://</code>.</p></div>
        <div class="field"><label for="nvLabel">Label</label>
          <input id="nvLabel" name="label" value="<?= e((string) ($nv['label'] ?? '')) ?>" maxlength="80" placeholder="Shown in the menu (blank = category name)"></div>
        <?php if ($menu === 'header'): ?>
        <div class="field"><label for="nvParent">Position</label>
          <select id="nvParent" name="parent_id"><option value="0">Top level</option><?php foreach ($parents as $p): if ((int) $p['id'] === (int) ($edit['id'] ?? 0)) { continue; } ?><option value="<?= (int) $p['id'] ?>"<?= (int) ($nv['parent_id'] ?? 0) === (int) $p['id'] ? ' selected' : '' ?>>Drop-down under “<?= e((string) $p['label']) ?>”</option><?php endforeach; ?></select></div>
        <?php endif; ?>
        <label class="check"><input type="checkbox" name="is_active" value="1"<?= !empty($nv['is_active']) ? ' checked' : '' ?>> Show in the menu</label>
        <label class="check"><input type="checkbox" name="new_tab" value="1"<?= !empty($nv['new_tab']) ? ' checked' : '' ?>> Open in a new tab</label>
        <div class="form-actions"><button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i><?= $edit ? 'Save item' : 'Add item' ?></button><?php if ($edit): ?><a class="btn ghost" href="<?= e($self()) ?>">Cancel</a><?php endif; ?></div>
      </form>
    </section>
<?php else: ?>
    <form method="post" id="apForm" class="panel ae-sec" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="group" value="<?= e($tab) ?>">
      <h2 class="panel-title"><i class="fa-solid <?= e($groups[$tab][1]) ?>" aria-hidden="true"></i><?= e($groups[$tab][0]) ?></h2>
      <div class="form-stack">
      <?php foreach ($fields as $key => [$g, $type, $def, $label, $opt]): $v = $value($key); $id = 'ap-' . $key; ?>
        <?php if ($type === 'bool'): ?>
        <label class="check"><input type="checkbox" name="<?= e($key) ?>" value="1"<?= $v === '1' ? ' checked' : '' ?>> <?= e($label) ?></label>
        <?php elseif ($type === 'blocks'): ?>
        <div class="field">
          <span class="f-label-above"><?= e($label) ?></span>
          <input type="hidden" name="ap_home_blocks" id="apBlocks" value="<?= e($v !== '' ? $v : (string) json_encode(Appearance::HOME_DEFAULT)) ?>">
          <ol class="blk-list" id="blkList" aria-live="polite"></ol>
          <button type="button" class="btn ghost sm" id="blkAdd"><i class="fa-solid fa-plus" aria-hidden="true"></i>Add section</button>
          <p class="hint">Automatic = newest stories of the category. Manual = the stories you pick, in that order (the category gives the title and “more” link).</p>
        </div>
        <?php else: ?>
        <div class="field">
          <div class="f-head"><label for="<?= e($id) ?>"><?= e($label) ?></label><?php if ($type === 'range'): ?><output for="<?= e($id) ?>" id="<?= e($id) ?>-out"><?= e($v) ?></output><?php endif; ?></div>
          <?php if ($type === 'textarea'): ?>
          <textarea id="<?= e($id) ?>" name="<?= e($key) ?>" rows="3"<?= isset($opt['max']) ? ' maxlength="' . (int) $opt['max'] . '"' : '' ?>><?= e($v) ?></textarea>
          <?php elseif ($type === 'select'): ?>
          <select id="<?= e($id) ?>" name="<?= e($key) ?>"><?php foreach ($opt['options'] as $ok => $ol): ?><option value="<?= e((string) $ok) ?>"<?= (string) $ok === $v ? ' selected' : '' ?>><?= e($ol) ?></option><?php endforeach; ?></select>
          <?php elseif ($type === 'range'): ?>
          <input id="<?= e($id) ?>" type="range" name="<?= e($key) ?>" min="<?= (int) $opt['min'] ?>" max="<?= (int) $opt['max'] ?>" step="<?= (int) $opt['step'] ?>" value="<?= e($v) ?>" oninput="document.getElementById('<?= e($id) ?>-out').value=this.value">
          <?php elseif ($type === 'color'): ?>
          <div class="color-field">
            <input type="color" id="<?= e($id) ?>-pick" value="<?= e($v !== '' ? $v : '#ffffff') ?>" aria-label="<?= e($label) ?> picker" data-color-for="<?= e($id) ?>">
            <input id="<?= e($id) ?>" name="<?= e($key) ?>" value="<?= e($v) ?>" maxlength="7" pattern="#[0-9a-fA-F]{6}" placeholder="default" spellcheck="false">
            <button type="button" class="btn ghost sm" data-color-clear="<?= e($id) ?>" title="Use the default colour"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i><span class="sr-only">Default</span></button>
          </div>
          <?php elseif ($type === 'image'): ?>
          <div class="btn-group" style="flex-wrap:nowrap">
            <input id="<?= e($id) ?>" name="<?= e($key) ?>" value="<?= e($v) ?>" maxlength="255" placeholder="Default" data-preview="#<?= e($id) ?>-prev" style="flex:1;min-width:0">
            <button type="button" class="btn ghost media-pick-btn" data-target="#<?= e($id) ?>" title="Choose from media" aria-label="Choose <?= e($label) ?> from media"><i class="fa-solid fa-images" aria-hidden="true"></i></button>
            <button type="button" class="btn ghost media-upload-btn" data-target="#<?= e($id) ?>" title="Upload" aria-label="Upload <?= e($label) ?>"><i class="fa-solid fa-upload" aria-hidden="true"></i></button>
          </div>
          <div id="<?= e($id) ?>-prev" class="media-prev ap-img-prev"></div>
          <?php else: ?>
          <input id="<?= e($id) ?>" name="<?= e($key) ?>" value="<?= e($v) ?>"<?= isset($opt['max']) ? ' maxlength="' . (int) $opt['max'] . '"' : '' ?><?= !empty($opt['required']) ? ' required' : '' ?>>
          <?php endif; ?>
        </div>
        <?php endif; ?>
      <?php endforeach; ?>
      </div>
      <?php if ($tab === 'footer'): $nlN = (int) App\Database::scalar("SELECT COUNT(*) FROM newsletter_subscribers WHERE status = 'active'"); ?>
      <p class="hint" style="margin-top:var(--sp-4)"><i class="fa-solid fa-envelope-open-text" aria-hidden="true"></i> <?= number_format($nlN) ?> newsletter subscriber<?= $nlN === 1 ? '' : 's' ?><?php if ($nlN > 0): ?> &middot; <a href="appearance.php?export=newsletter">Download CSV</a><?php endif; ?>. Sign-ups are stored only; send the newsletter with your mail service.</p>
      <?php endif; ?>
      <p class="ap-status" id="apStatus" role="status" aria-live="polite"></p>
      <div class="ap-actions">
        <button class="btn ghost" type="submit" name="action" value="draft"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save draft</button>
        <button class="btn ghost" type="button" id="apRefresh"><i class="fa-solid fa-eye" aria-hidden="true"></i>Preview</button>
        <button class="btn" type="submit" name="action" value="publish" data-confirm="Publish these changes? Readers will see them straight away."><i class="fa-solid fa-globe" aria-hidden="true"></i>Publish</button>
      </div>
    </form>
    <div class="ap-reset">
      <?php if ($tab !== 'branding'): ?>
      <form method="post" data-confirm="Reset <?= e($groups[$tab][0]) ?> to the defaults? You can undo this once."><?= csrf_field() ?><input type="hidden" name="action" value="reset"><input type="hidden" name="group" value="<?= e($tab) ?>"><button class="btn ghost sm" type="submit"><i class="fa-solid fa-arrow-rotate-left" aria-hidden="true"></i>Reset <?= e(strtolower($groups[$tab][0])) ?> to defaults</button></form>
      <?php endif; ?>
      <?php if (Appearance::hasBackup()): ?>
      <form method="post" data-confirm="Restore the values from before the last publish or reset?"><?= csrf_field() ?><input type="hidden" name="action" value="undo"><button class="btn ghost sm" type="submit"><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i>Undo last publish / reset</button></form>
      <?php endif; ?>
    </div>
<?php endif; ?>
  </div>

  <section class="panel ap-preview" aria-labelledby="hPreview">
    <div class="ap-preview-head">
      <h2 class="panel-title" id="hPreview">Live preview <small>(draft)</small></h2>
      <div class="seg seg-sm" role="group" aria-label="Preview width">
        <button type="button" data-w="1280" aria-pressed="true"><i class="fa-solid fa-desktop" aria-hidden="true"></i><span class="sr-only">Desktop</span></button>
        <button type="button" data-w="768" aria-pressed="false"><i class="fa-solid fa-tablet-screen-button" aria-hidden="true"></i><span class="sr-only">Tablet</span></button>
        <button type="button" data-w="390" aria-pressed="false"><i class="fa-solid fa-mobile-screen" aria-hidden="true"></i><span class="sr-only">Phone</span></button>
      </div>
    </div>
    <div class="ap-frame-wrap" id="apFrameWrap"><iframe id="apFrame" title="Website preview" src="<?= e($preview) ?>" loading="lazy" data-tab="<?= e($tab) ?>"></iframe></div>
  </section>
</div>

<script>
window.AP = <?= json_encode([
    'categories' => array_map(static fn (array $c): array => ['slug' => (string) $c['slug'], 'name' => (string) $c['name'], 'top' => empty($c['parent_id'])], $categories),
    'csrf'       => csrf_token(),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
</script>
<script src="appearance.js?v=<?= filemtime(__DIR__ . '/appearance.js') ?>"></script>
<?php require __DIR__ . '/includes/foot.php';
