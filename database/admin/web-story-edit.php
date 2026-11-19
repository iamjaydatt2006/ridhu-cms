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
    'canonical_url' => $story['canonical_url'] ?? '', 'is_featured' => (int) ($story['is_featured'] ?? 0), 'live_mode' => $story['live_mode'] ?? 'off', 'live_poll' => (int) ($story['live_poll'] ?? 30),
];
$pages  = $editing ? WebStories::pages($story) : [];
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
    if ($errors === []) {
        $id = WebStories::save($editing ? $id : null, $f, $pages, (int) Auth::id());
        $msg = $editing ? 'Story saved.' : 'Story created as a draft.';
        $err = '';
        if ($op === 'publish' || $op === 'schedule' || $op === 'submit') {
            $s2 = WebStories::find($id);
            if (in_array($op, ['publish', 'schedule'], true) && App\AmpValidator::available()['ok'] && $s2 !== null) {
                $r = App\AmpValidator::run($s2);        // never publish a story the official validator rejects
                if ($r['status'] === 'FAIL') {
                    $err = 'Saved, but not published: the AMP validator found ' . count($r['errors']) . ' error(s). See "Checks" below.';
                }
            }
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

  <section class="panel" aria-labelledby="se-ed-h" style="margin-top:16px">
    <div class="panel-head"><h2 class="panel-title" id="se-ed-h"><i class="fa-solid fa-mobile-screen" aria-hidden="true"></i>Pages</h2>
      <span class="muted" style="margin-left:auto" id="se-count" aria-live="polite"></span></div>
    <div class="se" id="se" data-live="<?= $f['live_mode'] !== 'off' ? '1' : '0' ?>"
         data-cfg="<?= e((string) json_encode(['layouts' => WebStories::LAYOUTS, 'anims' => WebStories::ANIMATIONS, 'max' => WebStories::MAX_PAGES, 'templates' => array_map(static fn (array $t): array => ['accent' => $t[1], 'kicker' => $t[2]], WebStories::TEMPLATES), 'accent' => (WebStories::TEMPLATES[(string) $f['template']] ?? WebStories::TEMPLATES['photo'])[1], 'kicker' => (WebStories::TEMPLATES[(string) $f['template']] ?? WebStories::TEMPLATES['photo'])[2]], JSON_UNESCAPED_UNICODE)) ?>">
      <div class="se-list" aria-label="Pages of the story">
        <ol class="se-pages" id="se-pages" role="list"></ol>
        <div class="se-list-acts"><button type="button" class="btn" id="se-add"><i class="fa-solid fa-plus" aria-hidden="true"></i>Add page</button>
          <button type="button" class="btn ghost" id="se-dup"><i class="fa-solid fa-copy" aria-hidden="true"></i>Duplicate</button>
          <button type="button" class="btn ghost" id="se-up"><i class="fa-solid fa-arrow-up" aria-hidden="true"></i>Move up</button>
          <button type="button" class="btn ghost" id="se-down"><i class="fa-solid fa-arrow-down" aria-hidden="true"></i>Move down</button>
          <button type="button" class="btn danger" id="se-del"><i class="fa-solid fa-trash" aria-hidden="true"></i>Delete page</button></div>
      </div>
      <div class="se-stage" aria-label="Preview of the selected page">
        <div class="se-phone" id="se-prev" aria-hidden="true"></div>
        <p class="hint" style="text-align:center">Approximate preview. Use "Preview in AMP" for the real thing.</p>
      </div>
      <div class="se-form" id="se-fields" role="group" aria-labelledby="se-fields-h">
        <h3 id="se-fields-h" class="se-sub">Page <span id="se-n">1</span></h3>
        <label class="f-label">Layout<select data-k="layout"><?php foreach (WebStories::LAYOUTS as $k => $l): ?><option value="<?= $k ?>"><?= e($l) ?></option><?php endforeach; ?></select></label>
        <fieldset class="lu-fs"><legend>Background</legend>
          <div class="se-radio" role="radiogroup" aria-label="Background type"><label><input type="radio" name="se_bgt" value="image"> Photo</label><label><input type="radio" name="se_bgt" value="video"> Video</label><label><input type="radio" name="se_bgt" value="color"> Colour</label></div>
          <div data-show="image,video"><?php $img('se-bg', '', '', 'Photo or video file', '9:16', 'Photos: use a tall image, at least 720 x 1280 px. Videos: an https:// .mp4 or .webm file.'); ?></div>
          <label class="f-label" data-show="image,video">Alternative text (describe what is shown)<input data-k="bg_alt" maxlength="255"></label>
          <div data-show="video"><?php $img('se-poster', '', '', 'Video poster image', '9:16'); ?>
            <label class="f-label">Captions file (.vtt)<input data-k="captions" maxlength="255" placeholder="https://…/captions.vtt"></label></div>
          <label class="f-label" data-show="color">Colour<input type="color" data-k="bg_color" value="#111111" style="width:64px;height:40px;padding:2px"></label>
        </fieldset>
        <label class="f-label">Heading<input data-k="heading" maxlength="120"></label>
        <label class="f-label">Text<textarea data-k="body" rows="3" maxlength="400"></textarea><span class="hint" id="se-cnt"></span></label>
        <fieldset class="lu-fs"><legend>Photo on the page (optional)</legend>
          <?php $img('se-img', '', '', 'Photo', '4:3'); ?>
          <label class="f-label">Alternative text<input data-k="image_alt" maxlength="255"></label>
          <label class="f-label">Caption<input data-k="caption" maxlength="200"></label>
        </fieldset>
        <label class="f-label">Credit or source line<input data-k="source" maxlength="160" placeholder="e.g. Photo: PTI"></label>
        <div class="set-grid"><label class="f-label">Button label<input data-k="cta_label" maxlength="40" placeholder="e.g. Read the report"></label><label class="f-label">Button link<input data-k="cta_url" maxlength="255" placeholder="https://…"></label></div>
        <div class="set-grid"><label class="f-label">Animation<select data-k="anim"><?php foreach (WebStories::ANIMATIONS as $k => $l): ?><option value="<?= $k ?>"><?= e($l) ?></option><?php endforeach; ?></select></label>
          <label class="f-label">Move on by itself after (seconds, 0 = on tap)<input type="number" min="0" max="60" data-k="advance"></label></div>
        <label class="f-label">Sound for this page (.mp3 address, optional)<input data-k="audio" maxlength="255" placeholder="https://…/sound.mp3"></label>
        <label class="f-label" id="se-at-wrap" hidden>Show from (live story)<input type="datetime-local" data-k="at"></label>
      </div>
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

<?php if ($editing): ?>
<section class="panel" aria-labelledby="se-chk-h" style="margin-top:16px">
  <div class="panel-head"><h2 class="panel-title" id="se-chk-h"><i class="fa-solid fa-list-check" aria-hidden="true"></i>Checks</h2></div>
  <div class="panel-body">
    <h3 class="se-sub">AMP validator (official)</h3>
    <?php if ($ampSt === 'PASS'): ?><p><span class="pill p-pub">Valid</span> Checked <?= e(fmt_date((string) $story['amp_checked_at'], 'M j, g:i A')) ?>. Saving the story clears this result, because the page may have changed.</p>
    <?php elseif ($ampSt === 'FAIL'): ?><p><span class="pill p-rej">Error</span> The validator reported:</p>
      <ul class="lu-issues"><?php foreach ((array) ($report['errors'] ?? []) as $er): ?><li>Line <?= (int) ($er['line'] ?? 0) ?>: <?= e((string) ($er['message'] ?? '')) ?></li><?php endforeach; ?></ul>
    <?php else: ?><p><span class="pill">Not tested</span> <?= $av['ok'] ? 'Run the validator to check this story.' : e($av['reason']) ?></p><?php endif; ?>
    <?php if ($av['ok']): ?><form method="post" action="web-stories.php"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><button class="btn sm" name="op" value="validate"><i class="fa-solid fa-shield-halved" aria-hidden="true"></i>Run AMP validator</button></form><?php endif; ?>
    <h3 class="se-sub" style="margin-top:20px">Story checks (not the AMP validator)</h3>
    <ul class="lu-issues"><?php foreach ($quality as $q): ?><li><i class="fa-solid <?= $ic[$q['level']] ?>" aria-hidden="true"></i> <span class="pill <?= $q['level'] === 'ok' ? 'p-pub' : ($q['level'] === 'error' ? 'p-rej' : ($q['level'] === 'warning' ? 'p-pend' : '')) ?>"><?= ['ok' => 'Valid', 'warning' => 'Warning', 'error' => 'Error', 'unknown' => 'Not tested'][$q['level']] ?></span> <?= e($q['text']) ?></li><?php endforeach; ?></ul>
    <p class="hint">Structured data: this story prints one NewsArticle (headline, description, poster image, author, publisher, dates, language). Check it with <code>node tools/a11y/schema-check.mjs <?= e($publicUrl) ?> --expect=NewsArticle</code>.</p>
  </div>
</section>
<?php endif; ?>
<script src="<?= e('story-editor.js') ?>?v=<?= (int) @filemtime(__DIR__ . '/story-editor.js') ?>" defer></script>
<?php require __DIR__ . '/includes/foot.php';
