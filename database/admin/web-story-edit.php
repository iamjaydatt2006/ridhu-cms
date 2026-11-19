<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Categories;
use App\StoryAmp;
use App\Users;
use App\WebStories;

Auth::requirePermission('web_stories');
$canPublish = Auth::can('web_stories_publish');

$id      = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$editing = $id > 0;
$story   = $editing ? WebStories::find($id) : null;
if ($editing && $story === null) {
    App\ErrorPages::send(404, ['admin' => true]);
}
if ($editing && Auth::isContributor() && (int) $story['author_id'] !== (int) Auth::id()) {
    App\ErrorPages::send(403, ['admin' => true, 'message' => 'You can only edit your own stories.']);
}
$st = WebStories::settings();

$f = [
    'title' => $story['title'] ?? '', 'slug' => $story['slug'] ?? '', 'sub' => $story['sub'] ?? '', 'meta_title' => $story['meta_title'] ?? '', 'meta_desc' => $story['meta_desc'] ?? '',
    'category_id' => (int) ($story['category_id'] ?? 0), 'author_id' => (int) ($story['author_id'] ?? Auth::id()), 'language' => $story['language'] ?? '',
    'template' => $story['template'] ?? $st['default_template'],
    'poster_portrait' => $story['poster_portrait'] ?? '', 'poster_square' => $story['poster_square'] ?? '', 'poster_landscape' => $story['poster_landscape'] ?? '',
    'publisher_logo' => $story['publisher_logo'] ?? '', 'background_audio' => $story['background_audio'] ?? '', 'robots' => $story['robots'] ?? '',
    'canonical_url' => $story['canonical_url'] ?? '', 'tags' => $story['tags'] ?? '', 'is_featured' => (int) ($story['is_featured'] ?? 0), 'live_mode' => $story['live_mode'] ?? 'off', 'live_poll' => (int) ($story['live_poll'] ?? 30),
];
$pages  = $editing ? array_map(static fn (array $p): array => WebStories::toV2($p, (string) $story['title']), WebStories::pages($story)) : [];
$errors = [];
$notes  = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $op = (string) ($_POST['op'] ?? 'save');
    foreach (array_keys($f) as $k) {
        if ($k === 'is_featured') { $f[$k] = isset($_POST[$k]) ? 1 : 0; }
        elseif ($k === 'robots') { $f[$k] = isset($_POST['noindex']) ? 'noindex' : ''; }
        elseif (is_string($_POST[$k] ?? null)) { $f[$k] = trim((string) $_POST[$k]); }
    }
    $f['category_id'] = (int) $f['category_id'];
    $f['live_poll']   = (int) $f['live_poll'];
    if (Auth::isContributor() || !$editing && !Auth::isAdmin() && !in_array((string) (Auth::user()['role'] ?? ''), ['editor'], true)) {
        $f['author_id'] = (int) Auth::id();
    }
    $pages = WebStories::pages(['slides' => (string) ($_POST['pages_json'] ?? '[]'), 'title' => $f['title']]);
    $chk = WebStories::validate($f, $pages);
    $errors = $chk['errors'];
    if (in_array($op, ['publish', 'schedule'], true)) {
        $errors = array_merge($errors, $chk['publish']);
    }
    $ajax = !empty($_POST['ajax']);
    if ($errors !== [] && $ajax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'errors' => $errors]);
        exit;
    }
    if ($errors === []) {
        $id = WebStories::save($editing ? $id : null, $f, $pages, (int) Auth::id());
        if ($ajax && $op === 'save') {
            $cur = WebStories::find($id);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => true, 'id' => $id, 'slug' => $cur['slug'], 'status' => $cur['status'], 'preview' => WebStories::storyUrl((string) $cur['slug']) . ($cur['status'] === 'published' ? '' : '?preview=1'), 'message' => 'Saved ' . date('g:i:s A')]);
            exit;
        }
        $msg = $editing ? 'Story saved.' : 'Story created as a draft.';
        $err = '';
        if ($op === 'publish' || $op === 'schedule' || $op === 'submit') {
            $s2 = WebStories::find($id);
            if ($err === '') {
                $err = WebStories::apply($id, $op, (string) ($_POST['when'] ?? ''), $canPublish);
            }
            if ($err === '') {
                $msg = match ($op) { 'publish' => 'Published. The story is live at its own address.', 'schedule' => 'Scheduled.', default => 'Sent for review.' };
            }
        }
        $_SESSION[$err === '' ? '_admin_flash' : '_admin_flash_err'] = $err === '' ? $msg : $err;
        redirect(base_url('admin/web-story-edit.php?id=' . $id));
    }
}

$flash    = $_SESSION['_admin_flash'] ?? null;
$flashErr = $_SESSION['_admin_flash_err'] ?? null;
unset($_SESSION['_admin_flash'], $_SESSION['_admin_flash_err']);
$categories = Categories::all();
$authors    = Users::authors();
$status     = (string) ($story['status'] ?? 'draft');
$quality    = $editing ? StoryAmp::quality($story) : [];
$av         = App\AmpValidator::available();
$report     = $editing && !empty($story['amp_report']) ? json_decode((string) $story['amp_report'], true) : null;
$ampSt      = (string) ($story['amp_status'] ?? '');
$publicUrl  = $editing ? WebStories::storyUrl((string) $story['slug']) : '';

$adminTitle  = $editing ? 'Edit Web Story' : 'Create Web Story';
$adminActive = $editing ? 'ws-all' : 'ws-new';
require __DIR__ . '/includes/head.php';
$ic = ['ok' => 'fa-circle-check', 'warning' => 'fa-triangle-exclamation', 'error' => 'fa-circle-xmark', 'unknown' => 'fa-circle-question'];
$img = static function (string $id, string $name, string $val, string $label, string $crop = '', string $hint = ''): void { ?>
  <div class="f-label"><?= e($label) ?>
    <div style="display:flex;gap:8px"><input id="<?= e($id) ?>"<?= $name !== '' ? ' name="' . e($name) . '"' : '' ?> maxlength="255" value="<?= e($val) ?>" placeholder="Pick or upload" style="flex:1;min-width:0" aria-label="<?= e($label) ?> address"<?= $hint !== '' ? ' aria-describedby="' . e($id) . '-h"' : '' ?>>
      <button type="button" class="btn media-pick-btn" data-target="#<?= e($id) ?>"><i class="fa-solid fa-images" aria-hidden="true"></i>Media<span class="sr-only"> for <?= e($label) ?></span></button>
      <button type="button" class="btn ghost media-upload-btn" data-target="#<?= e($id) ?>"<?= $crop !== '' ? ' data-crop="' . e($crop) . '"' : '' ?>><i class="fa-solid fa-upload" aria-hidden="true"></i>Upload<span class="sr-only"> for <?= e($label) ?></span></button></div>
    <?php if ($hint !== ''): ?><span class="hint" id="<?= e($id) ?>-h"><?= e($hint) ?></span><?php endif; ?>
  </div>
<?php };
?>
<div class="page-head">
  <div><h1><?= e($adminTitle) ?></h1><p>Build the story page by page. It is published as a valid AMP Web Story.</p></div>
  <div style="display:flex;gap:8px;flex-wrap:wrap"><a class="btn ghost" href="web-stories.php"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i>All stories</a>
    <?php if ($editing): ?><a class="btn ghost" href="<?= e($publicUrl . ($status === 'published' ? '' : '?preview=1')) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-eye" aria-hidden="true"></i><?= $status === 'published' ? 'View' : 'Preview' ?> in AMP<span class="sr-only"> (opens in a new tab)</span></a><?php endif; ?></div>
</div>
<?php if ($flash): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($flashErr): ?><div class="alert alert-danger" role="alert"><?= e((string) $flashErr) ?></div><?php endif; ?>
<?php if ($errors): ?><div class="alert alert-danger" role="alert" id="se-errors" tabindex="-1"><strong>Please fix:</strong><ul style="margin:8px 0 0 20px"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>

<form method="post" id="se-form" novalidate>
  <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>">
  <input type="hidden" name="pages_json" id="se-json" value="<?= e((string) json_encode($pages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>">

  <section class="panel" aria-labelledby="se-info-h">
    <div class="panel-head"><h2 class="panel-title" id="se-info-h"><i class="fa-solid fa-heading" aria-hidden="true"></i>Story information</h2></div>
    <div class="panel-body form-stack">
      <label class="f-label">Title (up to 90 characters)<input id="se-title" name="title" maxlength="200" value="<?= e((string) $f['title']) ?>" required aria-required="true"></label>
      <div class="set-grid">
        <label class="f-label">Address (slug)<input name="slug" maxlength="150" value="<?= e((string) $f['slug']) ?>" placeholder="made from the title"></label>
        <label class="f-label">Subtitle (card text)<input name="sub" maxlength="200" value="<?= e((string) $f['sub']) ?>"></label>
      </div>
      <label class="f-label">Tags (comma separated, up to 10)<input name="tags" maxlength="255" value="<?= e((string) $f['tags']) ?>" placeholder="election, delhi, results"></label>
      <label class="f-label">Description for search and sharing (155 characters or fewer)<textarea name="meta_desc" rows="2" maxlength="255"><?= e((string) $f['meta_desc']) ?></textarea></label>
      <div class="set-grid">
        <label class="f-label">Category<select name="category_id"><option value="0">No category</option><?php foreach ($categories as $c): ?><option value="<?= (int) $c['id'] ?>"<?= (int) $f['category_id'] === (int) $c['id'] ? ' selected' : '' ?>><?= e((string) $c['name']) ?></option><?php endforeach; ?></select></label>
        <label class="f-label">Author<select name="author_id"<?= Auth::isContributor() ? ' disabled' : '' ?>><?php foreach ($authors as $a): ?><option value="<?= (int) $a['id'] ?>"<?= (int) $f['author_id'] === (int) $a['id'] ? ' selected' : '' ?>><?= e((string) $a['name']) ?></option><?php endforeach; ?></select></label>
        <label class="f-label">Story template<select name="template"><?php foreach (WebStories::TEMPLATES as $k => $t): ?><option value="<?= $k ?>"<?= $f['template'] === $k ? ' selected' : '' ?>><?= e($t[0]) ?></option><?php endforeach; ?></select></label>
        <label class="f-label">Language<input name="language" maxlength="12" value="<?= e((string) $f['language']) ?>" placeholder="<?= e(App\Seo::inLanguage()) ?> (site default)"></label>
      </div>
      <p class="hint">The publisher is always <strong><?= e(App\Seo::siteName()) ?></strong>.</p>
    </div>
  </section>

  <section class="panel se-wrap" aria-labelledby="se-ed-h" style="margin-top:16px">
    <div class="panel-head se-top"><h2 class="panel-title" id="se-ed-h"><i class="fa-solid fa-pen-ruler" aria-hidden="true"></i>Story editor</h2>
      <div class="se-bar" role="toolbar" aria-label="Editor actions">
        <button type="button" class="btn sm ghost" id="se-undo" disabled><i class="fa-solid fa-rotate-left" aria-hidden="true"></i>Undo</button>
        <button type="button" class="btn sm ghost" id="se-redo" disabled><i class="fa-solid fa-rotate-right" aria-hidden="true"></i>Redo</button>
        <button type="button" class="btn sm ghost" id="se-playpage" aria-pressed="false"><i class="fa-solid fa-play" aria-hidden="true"></i>Preview page</button>
        <button type="button" class="btn sm ghost" id="se-previewstory"><i class="fa-solid fa-eye" aria-hidden="true"></i>Preview story</button>
        <button type="button" class="btn sm" id="se-save"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save</button>
        <?php if ($canPublish && $status !== 'published'): ?><button class="btn sm" type="submit" name="op" value="publish"><i class="fa-solid fa-circle-check" aria-hidden="true"></i>Publish</button><?php endif; ?>
      </div>
      <span class="muted" id="se-msg" role="status" aria-live="polite"></span></div>
    <div class="se" id="se" data-live="<?= $f['live_mode'] !== 'off' ? '1' : '0' ?>"
         data-cfg="<?= e((string) json_encode([
             'anims' => WebStories::ANIMATIONS, 'max' => WebStories::MAX_PAGES, 'maxEl' => WebStories::MAX_ELEMENTS, 'textSize' => WebStories::TEXT_SIZE,
             'templates' => array_map(static fn (array $t): array => ['accent' => $t[1], 'kicker' => $t[2]], WebStories::TEMPLATES),
             'mediaEndpoint' => 'story-media.php', 'id' => $id, 'slug' => (string) ($story['slug'] ?? ''),
         ], JSON_UNESCAPED_UNICODE)) ?>">
      <div class="se-left">
        <h3 class="se-sub" id="se-pages-h">Pages <span class="muted" id="se-count"></span></h3>
        <ol class="se-pages" id="se-pages" aria-labelledby="se-pages-h"></ol>
        <div class="se-list-acts">
          <details class="se-tpl"><summary class="btn sm"><i class="fa-solid fa-plus" aria-hidden="true"></i>Add page</summary><div class="se-tpl-grid" id="se-tpl-grid"></div></details>
          <button type="button" class="btn sm ghost" id="se-dup"><i class="fa-solid fa-copy" aria-hidden="true"></i>Duplicate</button>
          <button type="button" class="btn sm ghost" id="se-up"><i class="fa-solid fa-arrow-up" aria-hidden="true"></i>Move up</button>
          <button type="button" class="btn sm ghost" id="se-down"><i class="fa-solid fa-arrow-down" aria-hidden="true"></i>Move down</button>
          <button type="button" class="btn sm danger" id="se-del"><i class="fa-solid fa-trash" aria-hidden="true"></i>Delete</button>
        </div>
        <p class="hint">Drag a page to move it, or use the buttons.</p>
      </div>
      <div class="se-center">
        <div class="se-tools" role="toolbar" aria-label="Add to the page">
          <button type="button" class="btn sm ghost" data-add="text"><i class="fa-solid fa-font" aria-hidden="true"></i>Text</button>
          <button type="button" class="btn sm ghost" data-add="image"><i class="fa-solid fa-image" aria-hidden="true"></i>Image</button>
          <button type="button" class="btn sm ghost" data-add="shape"><i class="fa-solid fa-shapes" aria-hidden="true"></i>Shape</button>
          <button type="button" class="btn sm ghost" data-add="video"><i class="fa-solid fa-film" aria-hidden="true"></i>Video</button>
        </div>
        <div class="se-canvas-wrap"><div class="se-canvas" id="se-canvas" tabindex="-1" role="application" aria-label="Story page canvas. Tab moves between elements, arrow keys move the selected element, Delete removes it."></div></div>
        <p class="hint" id="se-warn" role="status"></p>
      </div>
      <div class="se-right" id="se-props" role="region" aria-label="Properties"></div>
    </div>
  </section>

  <section class="panel" aria-labelledby="se-media-h" style="margin-top:16px">
    <div class="panel-head"><h2 class="panel-title" id="se-media-h"><i class="fa-solid fa-image" aria-hidden="true"></i>Posters and logo</h2></div>
    <div class="panel-body form-stack">
      <p class="hint">Posters appear in search and Discover. Do not put the title on the image. Uploaded images are checked against these sizes; external images cannot be checked.</p>
      <?php $img('se-pp', 'poster_portrait', (string) $f['poster_portrait'], 'Portrait poster (required, 3:4, at least 640 x 853 px)', '3:4'); ?>
      <?php $img('se-ps', 'poster_square', (string) $f['poster_square'], 'Square poster (optional, 1:1, at least 640 x 640 px)', '1:1'); ?>
      <?php $img('se-pl', 'poster_landscape', (string) $f['poster_landscape'], 'Landscape poster (optional, 4:3, at least 853 x 640 px)', '4:3'); ?>
      <?php $img('se-logo', 'publisher_logo', (string) $f['publisher_logo'], 'Publisher logo for this story (square, at least 96 x 96 px; empty = site logo)', '1:1'); ?>
      <label class="f-label">Sound for the whole story (.mp3 address, optional)<input name="background_audio" maxlength="255" value="<?= e((string) $f['background_audio']) ?>"></label>
    </div>
  </section>

  <section class="panel" aria-labelledby="se-seo-h" style="margin-top:16px">
    <div class="panel-head"><h2 class="panel-title" id="se-seo-h"><i class="fa-solid fa-magnifying-glass-chart" aria-hidden="true"></i>Search, live mode and display</h2></div>
    <div class="panel-body form-stack">
      <label class="f-label">SEO title (empty = title)<input name="meta_title" maxlength="200" value="<?= e((string) $f['meta_title']) ?>"></label>
      <label class="f-label">Canonical address (only for a story republished from elsewhere)<input name="canonical_url" maxlength="255" value="<?= e((string) $f['canonical_url']) ?>" placeholder="https://…"></label>
      <label class="ep-check"><input type="checkbox" name="noindex"<?= $f['robots'] === 'noindex' ? ' checked' : '' ?>> Ask search engines not to index this story</label>
      <label class="ep-check"><input type="checkbox" name="is_featured"<?= $f['is_featured'] ? ' checked' : '' ?>> Feature on the Web Stories page</label>
      <div class="set-grid">
        <label class="f-label">Live story<select name="live_mode" id="se-live"><option value="off"<?= $f['live_mode'] === 'off' ? ' selected' : '' ?>>Off: a normal story</option><option value="live"<?= $f['live_mode'] === 'live' ? ' selected' : '' ?>>Live: readers get new pages while they watch</option><option value="ended"<?= $f['live_mode'] === 'ended' ? ' selected' : '' ?>>Ended: stop updating</option></select></label>
        <label class="f-label">Live check interval (seconds, 15 or more)<input type="number" name="live_poll" min="15" max="600" value="<?= (int) $f['live_poll'] ?>"></label>
      </div>
      <p class="hint">A live story uses AMP's own live-story feature: the viewer reloads the story at the interval above and appends pages that were added. Add new pages with "Show from" set to when they should appear. This is separate from Live Coverage (live blogs).</p>
    </div>
  </section>

  <div class="panel" style="margin-top:16px"><div class="panel-body" style="display:flex;gap:8px;flex-wrap:wrap;align-items:end">
    <button class="btn" type="submit" name="op" value="save"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save<?= $status === 'published' ? ' changes' : ' draft' ?></button>
    <?php if ($status === 'draft'): ?><button class="btn ghost" type="submit" name="op" value="submit"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i>Send for review</button><?php endif; ?>
    <?php if ($canPublish && $status !== 'published'): ?><button class="btn" type="submit" name="op" value="publish"><i class="fa-solid fa-circle-check" aria-hidden="true"></i>Publish</button>
      <label class="f-label" style="margin-left:8px">Schedule for<input type="datetime-local" name="when"></label><button class="btn ghost" type="submit" name="op" value="schedule"><i class="fa-solid fa-clock" aria-hidden="true"></i>Schedule</button><?php endif; ?>
    <?php if (!$canPublish && $status !== 'published'): ?><span class="hint">Publishing needs the "Publish web stories" permission.</span><?php endif; ?>
    <span style="margin-left:auto"><?= $editing ? e(WebStories::STATUSES[$status] ?? $status) : 'Not saved yet' ?></span>
  </div></div>
</form>

<?php if ($editing): $rep = json_decode((string) ($story['report'] ?? ''), true); $lv = ['valid' => ['Valid', 'p-pub', 'fa-circle-check'], 'warning' => ['Warning', 'p-pend', 'fa-triangle-exclamation'], 'error' => ['Error', 'p-rej', 'fa-circle-xmark'], 'na' => ['Not applicable', '', 'fa-minus'], 'untested' => ['Not tested', '', 'fa-circle-question']]; ?>
<section class="panel" aria-labelledby="se-chk-h" style="margin-top:16px" id="checks">
  <div class="panel-head"><h2 class="panel-title" id="se-chk-h"><i class="fa-solid fa-list-check" aria-hidden="true"></i>Checks</h2>
    <form method="post" action="web-stories.php" style="margin-left:auto"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="back" value="edit">
      <button class="btn sm" name="op" value="report"><i class="fa-solid fa-play" aria-hidden="true"></i>Run full report</button></form></div>
  <div class="panel-body">
    <?php if (!is_array($rep)): ?>
      <p><span class="pill">Not tested</span> No report yet. Run it, or press Publish: publishing runs the same checks first and stops on any error.</p>
    <?php else: ?>
      <p class="se-rep-sum"><strong><?= (int) $rep['errors'] ?> error(s)</strong>, <?= (int) $rep['warnings'] ?> warning(s), <?= (int) $rep['untested'] ?> not tested · <?= e(fmt_date((string) $rep['ran_at'], 'M j, g:i:s A')) ?>.
        <?= !empty($rep['blocking']) ? 'Publishing is blocked until the errors outside "Public page" and "Links" are fixed.' : 'Nothing blocks publishing.' ?> Saving changes clears the report.</p>
      <?php $groups = []; foreach ($rep['rows'] as $row) { $groups[$row['group']][] = $row; } ?>
      <?php foreach ($groups as $gname => $rows): $worst = in_array('error', array_column($rows, 'level'), true) ? 'error' : (in_array('warning', array_column($rows, 'level'), true) ? 'warning' : (in_array('untested', array_column($rows, 'level'), true) ? 'untested' : 'valid')); ?>
      <details class="se-rep"<?= $worst === 'error' || $worst === 'warning' ? ' open' : '' ?>>
        <summary><span class="pill <?= $lv[$worst][1] ?>"><?= $lv[$worst][0] ?></span> <?= e($gname) ?> <span class="muted">(<?= count($rows) ?>)</span></summary>
        <table class="se-rep-t"><caption class="sr-only"><?= e($gname) ?> checks</caption>
          <thead><tr><th scope="col">Check</th><th scope="col">Result</th><th scope="col">Details and fix</th></tr></thead><tbody>
          <?php foreach ($rows as $row): ?><tr><td><?= e($row['check']) ?></td><td><span class="pill <?= $lv[$row['level']][1] ?>"><i class="fa-solid <?= $lv[$row['level']][2] ?>" aria-hidden="true"></i><?= $lv[$row['level']][0] ?></span></td>
            <td><?= e($row['text']) ?><?php if ($row['fix'] !== ''): ?><div class="cm-adm-small"><?= preg_match('#^https://#', $row['fix']) ? '<a href="' . e($row['fix']) . '" target="_blank" rel="noopener">AMP documentation</a>' : e($row['fix']) ?></div><?php endif; ?></td></tr><?php endforeach; ?>
          </tbody></table>
      </details>
      <?php endforeach; ?>
    <?php endif; ?>
    <p class="hint">"Valid" means the check ran and passed. "Not tested" means it could not run (for example the AMP validator is not installed, or a site did not answer); it is never counted as passed. Google's Rich Results Test is not run from here: paste the public address into https://search.google.com/test/rich-results.</p>
  </div>
</section>
<?php endif; ?>
<script src="<?= e('story-editor.js') ?>?v=<?= (int) @filemtime(__DIR__ . '/story-editor.js') ?>" defer></script>
<?php require __DIR__ . '/includes/foot.php';
