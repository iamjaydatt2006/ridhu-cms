<?php

declare(strict_types=1);

/**
 * Admin → Appearance: branding, header, navigation menus, homepage sections, footer,
 * typography, layout and theme colours, with a live preview of the unpublished draft.
 * Option storage and validation: App\Appearance. Menus: Admin → Navigation (navigation.php, App\Nav).
 */
require __DIR__ . '/includes/guard.php';

use App\Appearance;
use App\Auth;

Auth::requirePermission('appearance');

// menus moved to Admin → Navigation (older links and bookmarks still arrive here)
if (($_GET['tab'] ?? '') === 'nav') {
    redirect(base_url('admin/navigation.php'));
}

$groups = Appearance::GROUPS;
$tab    = array_key_exists((string) ($_GET['tab'] ?? ''), $groups) ? (string) $_GET['tab'] : 'branding';
$isAjax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
$self   = static fn (array $q = []): string => 'appearance.php?' . http_build_query(['tab' => $tab] + $q);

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
    if ($errs !== [] && in_array($action, ['draft', 'publish'], true)) {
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
$adminActive = 'appearance';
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
          <div id="<?= e($id) ?>-prev" class="media-prev media-thumb ap-img-prev"></div>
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
