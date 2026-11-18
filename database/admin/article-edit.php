<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Articles;
use App\Categories;
use App\Users;

$id      = (int) ($_GET['id'] ?? 0);
$editing = $id > 0;
$article = $editing ? Articles::adminFind($id) : null;

if ($editing && $article === null) {
    http_response_code(404);
    exit('Article not found.');
}

$categories = Categories::all();
$authors    = Users::authors();
$errors     = [];

$me         = App\Auth::user() ?? [];
$isReporter = App\Auth::isContributor();   // reporters and authors: can only open their own news
$mustReview = !App\Auth::can('publish');   // no "Publish directly" right (Admin → Permissions) → news is sent for review

// Reporters may only open their own articles for editing.
if ($isReporter && $editing && (int) ($article['author_id'] ?? 0) !== (int) (App\Auth::id() ?? 0)) {
    http_response_code(403);
    exit('You can only edit your own articles.');
}

// Defaults for a new article (also used to repopulate on validation error).
$form = [
    'title'         => $article['title']         ?? '',
    'slug'          => $article['slug']          ?? '',
    'subtitle'      => $article['subtitle']       ?? '',
    'content'       => $article['content']        ?? '',
    'featured_image'=> $article['featured_image'] ?? '',
    'image_caption' => $article['image_caption']  ?? '',
    'category_id'   => (int) ($article['category_id'] ?? ($categories[0]['id'] ?? 0)),
    'author_id'     => (int) ($article['author_id'] ?? (App\Auth::id() ?? 0)),
    'type'          => $article['type']           ?? 'article',
    'status'        => $article['status']         ?? ($mustReview ? 'pending' : 'published'), // new posts: publish by default (roles without the "Publish directly" right send for review)
    'is_breaking'   => (int) ($article['is_breaking'] ?? 0),
    'is_featured'   => (int) ($article['is_featured'] ?? 0),
    'is_trending'   => (int) ($article['is_trending'] ?? 0),
    'video_url'     => $article['video_url']      ?? '',
    'source'        => $article['source']         ?? '',
    'meta_title'    => $article['meta_title']     ?? '',
    'meta_desc'     => $article['meta_desc']      ?? '',
    'meta_keywords' => $article['meta_keywords']  ?? '',
    'image_alt'     => $article['image_alt']      ?? '',
    'image_credit'  => $article['image_credit']   ?? '',
    'focus_keyword' => $article['focus_keyword']  ?? '',
    'robots'        => $article['robots']         ?? '',
    'canonical_url' => $article['canonical_url']  ?? '',
    'og_title'      => $article['og_title']       ?? '',
    'og_desc'       => $article['og_desc']        ?? '',
    'og_image'      => $article['og_image']       ?? '',
    'twitter_title' => $article['twitter_title']  ?? '',
    'twitter_desc'  => $article['twitter_desc']   ?? '',
    'twitter_image' => $article['twitter_image']  ?? '',
    'published_at'  => isset($article['published_at']) && $article['published_at']
                        ? date('Y-m-d\TH:i:s', strtotime((string) $article['published_at'])) : '',
];

$extraCats = ($article['id'] ?? 0) ? Articles::additionalCategoryIds((int) $article['id']) : [];
$askDuplicate = false;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();

    foreach (array_keys($form) as $k) {
        $form[$k] = is_string($_POST[$k] ?? null) ? trim((string) $_POST[$k]) : ($_POST[$k] ?? $form[$k]);
    }
    // One category list: every ticked category; the main one (★) sets the URL & badge.
    $picked = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['categories'] ?? [])))));
    $form['category_id'] = (int) ($_POST['category_id'] ?? 0);
    if (!in_array($form['category_id'], $picked, true)) {
        $form['category_id'] = $picked[0] ?? 0;
    }
    $form['author_id']   = (int) ($_POST['author_id'] ?? 0);
    $form['is_breaking'] = isset($_POST['is_breaking']) ? 1 : 0;
    $form['is_featured'] = isset($_POST['is_featured']) ? 1 : 0;
    $form['is_trending'] = isset($_POST['is_trending']) ? 1 : 0;
    $extraCats           = array_values(array_diff($picked, [$form['category_id']]));

    // Reporters/authors cannot post on someone else's behalf; without the "Publish directly" right
    // (set in Admin → Permissions) nobody can publish, only save a draft or send it for review.
    if ($isReporter) {
        $form['author_id'] = (int) (App\Auth::id() ?? 0);
    }
    if ($mustReview && !in_array($form['status'], ['draft', 'pending'], true)) {
        $form['status'] = 'pending';
    }

    // ---- Validation ----
    if ($form['title'] === '') {
        $errors[] = 'Title is required.';
    }
    if ($form['content'] === '') {
        $errors[] = 'Content is required.';
    }
    if ($form['category_id'] <= 0) {
        $errors[] = 'Please choose a category.';
    }
    if ($form['author_id'] <= 0) {
        $errors[] = 'Please choose an author.';
    }
    if (!in_array($form['type'], ['article', 'video', 'photo', 'web_story', 'live_blog'], true)) {
        $form['type'] = 'article';
    }
    if (!in_array($form['status'], ['draft', 'pending', 'published', 'scheduled', 'trash'], true)) {
        $form['status'] = 'draft';
    }
    // Canonical override: full https URL on a public host (blocks localhost / scheme injection).
    if ($form['canonical_url'] !== '' && (!preg_match('#^https://[^\s"<>]+$#i', (string) $form['canonical_url'])
            || App\Seo::isLocalHost((string) parse_url((string) $form['canonical_url'], PHP_URL_HOST)))) {
        $errors[] = 'Canonical URL must be a full https:// address on a public domain (or leave it blank).';
    }
    foreach (['og_image' => 'Social image', 'twitter_image' => 'X image'] as $k => $lbl) {
        if ($form[$k] !== '' && !preg_match('#^(https://[^\s"<>]+|/?assets/uploads/[A-Za-z0-9._/-]+)$#', (string) $form[$k])) {
            $errors[] = $lbl . ' must be an https:// URL or an uploaded image.';
        }
    }
    $form['robots'] = $form['robots'] === 'noindex' ? 'noindex' : '';
    // A second story with the same headline or text is usually a double submission — ask first.
    if (!$editing && $errors === [] && empty($_POST['confirm_duplicate'])) {
        foreach (Articles::duplicates((string) $form['title'], (string) $form['content']) as $dup) {
            if ($dup['reason'] !== 'same meta description') {
                $errors[] = 'This looks like a duplicate of “' . $dup['title'] . '” (#' . $dup['id'] . ', ' . $dup['status'] . ': ' . $dup['reason'] . '). Tick “This is a separate story” to save it anyway.';
                $askDuplicate = true;
                break;
            }
        }
    }
    // Only allow http(s) video URLs — blocks javascript:/data: scheme injection.
    if ($form['video_url'] !== '' && !preg_match('#^https?://#i', (string) $form['video_url'])) {
        $errors[] = 'Video URL must start with http:// or https://.';
    }

    if ($errors === []) {
        // Permanent slug "{headline-words}-{timestamp}" (see Articles::buildSlug): created once, kept on edit;
        // a published story whose slug an editor changes keeps its old URL as a 301 redirect.
        $form['slug'] = Articles::buildSlug((string) $form['slug'], (string) $form['title'], $editing ? $id : 0, $editing ? (string) $article['slug'] : null);

        // published_at: normalise; default to now when publishing without a date.
        if ($form['published_at'] !== '') {
            $ts = strtotime((string) $form['published_at']);
            $form['published_at'] = $ts ? date('Y-m-d H:i:s', $ts) : '';
            // The original publication time is never shifted by an edit: a value that matches the stored one
            // to the minute (browsers may drop the seconds) keeps the stored value exactly.
            $orig = (string) ($article['published_at'] ?? '');
            if ($editing && $orig !== '' && $ts && date('Y-m-d H:i', $ts) === date('Y-m-d H:i', (int) strtotime($orig))) {
                $form['published_at'] = $orig;
            }
        } elseif ($editing && !empty($article['published_at'])) {
            $form['published_at'] = (string) $article['published_at'];   // field cleared: keep the first publication time
        }
        if ($form['status'] === 'published' && $form['published_at'] === '') {
            $form['published_at'] = date('Y-m-d H:i:s');
        }

        // Reading time from word count if not editing-provided.
        $words = text_word_count((string) $form['content']);
        $form['reading_time'] = max(1, (int) ceil($words / 200));

        // Auto-generate excerpt + SEO meta when left blank (preserves any manual values).
        $plain = trim((string) preg_replace('/\s+/', ' ', strip_tags((string) $form['content'])));
        if ($form['subtitle'] === '')      { $form['subtitle']   = text_trim_words($plain, 200); }
        // SEO title / description / social fields stay empty unless an editor sets them: App\Seo generates
        // them from the headline and summary at render time, so they never drift out of sync.
        if ($form['meta_keywords'] === '') {
            $catName = '';
            foreach ($categories as $c) {
                if ((int) $c['id'] === (int) $form['category_id']) { $catName = (string) $c['name']; break; }
            }
            $form['meta_keywords'] = seo_keywords((string) $form['title'], $catName);
        }
        if ($form['source'] === '')        { $form['source']        = auto_dateline((string) $form['title'], (string) $form['content']); }
        $wasPublished = $editing && (string) ($article['status'] ?? '') === 'published';
        if ($editing) {
            Articles::update($id, $form);
            $_SESSION['_admin_flash'] = 'Article updated successfully.';
        } else {
            $id = Articles::create($form);
            $_SESSION['_admin_flash'] = 'Article created successfully.';
        }
        Articles::setCategories((int) $id, $extraCats, (int) $form['category_id']);
        if ($form['status'] === 'published' && !$wasPublished) {
            App\IndexNow::notifyArticle((int) $id);   // newly published: tell Bing / Yandex (IndexNow)
        }
        if ($form['status'] === 'published' && (int) $form['is_breaking'] === 1) {
            App\WebPush::maybeNotifyArticle((int) $id);   // Breaking + published: push it to subscribed readers (once)
        }
        redirect(base_url('admin/articles.php'));
    }
}

$adminTitle  = $editing ? 'Edit Article' : 'Add New Article';
$adminActive = $editing ? 'articles' : 'new';
$adminRichText = true;
$seoAudit = ($editing || ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') ? App\SeoAudit::article($form, $editing ? $id : 0) : [];
$seoHost  = (string) parse_url(App\Seo::origin(), PHP_URL_HOST);
$seoUrl   = $form['slug'] !== '' ? App\Seo::canonical(article_url((string) $form['slug'])) : App\Seo::origin() . '/article/…';
require __DIR__ . '/includes/head.php';

?>
<div class="page-head">
  <div><h1><?= e($adminTitle) ?></h1><p><?= $editing ? 'Update the story details below.' : 'Fill in the details to publish a new story.' ?></p></div>
  <a class="btn ghost" href="articles.php"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i>Back to list</a>
</div>

<?php if ($errors !== []): ?>
<div class="alert alert-danger">
  <strong>Please fix:</strong>
  <ul style="margin:8px 0 0 20px"><?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul>
</div>
<?php endif; ?>

<form method="post" autocomplete="off" action="article-edit.php<?= $editing ? '?id=' . $id : '' ?>">
  <?= csrf_field() ?>
  <div class="ae-grid">

    <!-- Main column -->
    <div class="panel" style="padding:20px">
      <div style="margin-bottom:16px"><label class="f-label-above" for="f-title">Title *</label><input id="f-title" type="text" name="title" maxlength="255" value="<?= e($form['title']) ?>" required></div>
      <div style="margin-bottom:16px"><label class="f-label-above" for="f-slug">Slug (URL) <span style="color:var(--muted);font-weight:400">— leave blank to auto-generate</span></label><input id="f-slug" type="text" name="slug" maxlength="280" value="<?= e($form['slug']) ?>" placeholder="my-news-headline"></div>
      <div style="margin-bottom:16px"><label class="f-label-above" for="f-content">Content *</label><textarea id="f-content" data-richtext style="min-height:340px;line-height:1.6" name="content"><?= e($form['content']) ?></textarea></div>

      <section class="seo-box" aria-labelledby="seoHead">
        <div class="seo-box-head">
          <h2 class="panel-title" id="seoHead"><i class="fa-solid fa-magnifying-glass-chart" aria-hidden="true"></i>Search &amp; social</h2>
          <p class="hint">Leave fields blank to generate them from the headline, summary and featured image.</p>
        </div>

        <?php if ($seoAudit !== []): $lvIcon = ['error' => 'fa-circle-xmark', 'warn' => 'fa-triangle-exclamation', 'info' => 'fa-circle-info']; ?>
        <ul class="seo-checks" aria-label="SEO checks">
          <?php foreach ($seoAudit as $c): ?><li class="sc-<?= e($c['level']) ?>"><i class="fa-solid <?= $lvIcon[$c['level']] ?>" aria-hidden="true"></i><span><?= e($c['msg']) ?></span></li><?php endforeach; ?>
        </ul>
        <?php elseif ($editing): ?>
        <p class="seo-ok"><i class="fa-solid fa-circle-check" aria-hidden="true"></i>No SEO problems found in the saved version.</p>
        <?php endif; ?>

        <div class="tabs" role="tablist" aria-label="SEO sections">
          <button type="button" role="tab" aria-selected="true" aria-controls="seoBasic" id="tBasic">Search</button>
          <button type="button" role="tab" aria-selected="false" aria-controls="seoSocial" id="tSocial">Social</button>
          <button type="button" role="tab" aria-selected="false" aria-controls="seoAdv" id="tAdv">Indexing</button>
        </div>

        <div class="seo-pane form-stack" id="seoBasic" role="tabpanel" aria-labelledby="tBasic">
          <div class="field"><div class="f-head"><label for="f-meta-title">SEO title</label><span class="char-count" data-count="f-meta-title" data-max="<?= App\Seo::TITLE_MAX ?>"></span></div>
            <input id="f-meta-title" type="text" name="meta_title" maxlength="200" value="<?= e($form['meta_title']) ?>" placeholder="Headline is used when blank"></div>
          <div class="field"><div class="f-head"><label for="f-meta-desc">Meta description</label><span class="char-count" data-count="f-meta-desc" data-max="<?= App\Seo::DESC_MAX ?>"></span></div>
            <textarea id="f-meta-desc" name="meta_desc" maxlength="300" rows="3" placeholder="Summary or opening text is used when blank"><?= e($form['meta_desc']) ?></textarea></div>
          <div class="field"><label for="f-focus-keyword">Focus phrase <small>(editorial aid only — not published)</small></label>
            <input id="f-focus-keyword" type="text" name="focus_keyword" maxlength="100" value="<?= e($form['focus_keyword']) ?>" placeholder="e.g. India vs New Zealand ODI"></div>
          <div class="seo-previews">
            <div class="sp sp-google">
              <div class="sp-label">Google · desktop</div>
              <div class="sp-g"><div class="sp-site"><span class="sp-fav"><?= e(mb_strtoupper(mb_substr(App\Seo::siteName(), 0, 1))) ?></span><span><b><?= e(App\Seo::siteName()) ?></b><small><?= e($seoUrl) ?></small></span></div>
                <div class="sp-gt" data-pv="title"></div><div class="sp-gd" data-pv="desc"></div></div>
            </div>
            <div class="sp sp-google sp-mobile">
              <div class="sp-label">Google · mobile</div>
              <div class="sp-g"><div class="sp-site"><span class="sp-fav"><?= e(mb_strtoupper(mb_substr(App\Seo::siteName(), 0, 1))) ?></span><span><b><?= e(App\Seo::siteName()) ?></b><small><?= e($seoHost) ?></small></span></div>
                <div class="sp-gt" data-pv="title"></div><div class="sp-gd" data-pv="desc"></div></div>
            </div>
          </div>
        </div>

        <div class="seo-pane form-stack" id="seoSocial" role="tabpanel" aria-labelledby="tSocial" hidden>
          <div class="row">
            <div class="field"><label for="f-og-title">Facebook / WhatsApp title</label><input id="f-og-title" type="text" name="og_title" maxlength="200" value="<?= e($form['og_title']) ?>" placeholder="SEO title is used when blank"></div>
            <div class="field"><label for="f-tw-title">X title</label><input id="f-tw-title" type="text" name="twitter_title" maxlength="200" value="<?= e($form['twitter_title']) ?>" placeholder="Facebook title is used when blank"></div>
          </div>
          <div class="row">
            <div class="field"><label for="f-og-desc">Facebook / WhatsApp description</label><textarea id="f-og-desc" name="og_desc" maxlength="300" rows="2" placeholder="Meta description is used when blank"><?= e($form['og_desc']) ?></textarea></div>
            <div class="field"><label for="f-tw-desc">X description</label><textarea id="f-tw-desc" name="twitter_desc" maxlength="300" rows="2" placeholder="Facebook description is used when blank"><?= e($form['twitter_desc']) ?></textarea></div>
          </div>
          <div class="row">
            <div class="field"><label for="og_image">Social image <small>(1200×630 recommended)</small></label>
              <div class="btn-group" style="flex-wrap:nowrap"><input id="og_image" type="text" name="og_image" maxlength="255" value="<?= e($form['og_image']) ?>" placeholder="Featured image is used when blank" style="flex:1;min-width:0">
                <button type="button" class="btn ghost media-pick-btn" data-target="#og_image" title="Choose from media" aria-label="Choose from media"><i class="fa-solid fa-images" aria-hidden="true"></i></button></div></div>
            <div class="field"><label for="tw_image">X image</label>
              <div class="btn-group" style="flex-wrap:nowrap"><input id="tw_image" type="text" name="twitter_image" maxlength="255" value="<?= e($form['twitter_image']) ?>" placeholder="Social image is used when blank" style="flex:1;min-width:0">
                <button type="button" class="btn ghost media-pick-btn" data-target="#tw_image" title="Choose from media" aria-label="Choose from media"><i class="fa-solid fa-images" aria-hidden="true"></i></button></div></div>
          </div>
          <div class="seo-previews">
            <div class="sp"><div class="sp-label">Facebook</div>
              <div class="sp-fb"><div class="sp-img" data-pv="img"></div><div class="sp-fb-tx"><small><?= e(strtoupper($seoHost)) ?></small><b data-pv="ogtitle"></b><span data-pv="ogdesc"></span></div></div></div>
            <div class="sp"><div class="sp-label">WhatsApp</div>
              <div class="sp-wa"><div class="sp-img" data-pv="img"></div><div class="sp-wa-tx"><b data-pv="ogtitle"></b><span data-pv="ogdesc"></span><small><?= e($seoHost) ?></small></div></div></div>
            <div class="sp"><div class="sp-label">X</div>
              <div class="sp-x"><div class="sp-img" data-pv="twimg"></div><div class="sp-x-tx"><b data-pv="twtitle"></b><small>From <?= e($seoHost) ?></small></div></div></div>
          </div>
        </div>

        <div class="seo-pane form-stack" id="seoAdv" role="tabpanel" aria-labelledby="tAdv" hidden>
          <div class="field"><label for="f-robots">Search engines</label>
            <select id="f-robots" name="robots">
              <option value=""<?= $form['robots'] !== 'noindex' ? ' selected' : '' ?>>Index this story (default)</option>
              <option value="noindex"<?= $form['robots'] === 'noindex' ? ' selected' : '' ?>>Do not index (noindex) — also removed from sitemaps</option>
            </select></div>
          <div class="field"><label for="f-canonical">Canonical URL <small>(only for republished / syndicated stories)</small></label>
            <input id="f-canonical" type="url" name="canonical_url" maxlength="255" value="<?= e($form['canonical_url']) ?>" placeholder="<?= e($seoUrl) ?>" aria-describedby="canonHelp">
            <p class="hint" id="canonHelp">Blank = this page is canonical: <code><?= e($seoUrl) ?></code></p></div>
          <?php if ($editing): ?>
          <dl class="seo-facts">
            <dt>Permanent URL</dt><dd><a href="<?= e(article_url((string) $article['slug'])) ?>" target="_blank" rel="noopener"><?= e(article_url((string) $article['slug'])) ?></a></dd>
            <dt>First published</dt><dd><?= !empty($article['published_at']) ? e(App\Seo::iso((string) $article['published_at']) ?? '') : '—' ?></dd>
            <dt>Last editorial update</dt><dd><?= !empty($article['modified_at']) ? e(App\Seo::iso((string) $article['modified_at']) ?? '') : '—' ?> <small class="muted">(changes to text, headline, image, category or author only)</small></dd>
          </dl>
          <?php endif; ?>
        </div>
      </section>
</div>
    </div>

    <!-- Sidebar -->
    <div>
      <div class="panel" style="padding:20px;margin-bottom:20px">
        <h2 class="panel-title side-title">Publish</h2>
        <div style="margin-bottom:12px"><label class="f-label-above" for="f-status">Status</label>
          <select id="f-status" name="status">
            <?php $statusChoices = $mustReview
                ? ['draft' => 'Draft (only you can see it)', 'pending' => 'Send for review']   // reporters add news; an editor/admin publishes it
                : ['draft' => 'Draft', 'pending' => 'Pending review', 'published' => 'Published', 'scheduled' => 'Scheduled', 'trash' => 'Trash'];
            foreach ($statusChoices as $v => $l): ?>
            <option value="<?= e($v) ?>"<?= $form['status'] === $v ? ' selected' : '' ?>><?= e($l) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div style="margin-bottom:12px"><label class="f-label-above" for="f-published-at">Publish date/time</label><input id="f-published-at" type="datetime-local" step="1" name="published_at" value="<?= e($form['published_at']) ?>"></div>
        <label style="display:flex;align-items:center;gap:8px;margin-bottom:8px"><input type="checkbox" name="is_featured" value="1"<?= $form['is_featured'] ? ' checked' : '' ?>> Featured (hero)</label>
        <label style="display:flex;align-items:center;gap:8px;margin-bottom:8px"><input type="checkbox" name="is_trending" value="1"<?= $form['is_trending'] ? ' checked' : '' ?>> Trending</label>
        <label style="display:flex;align-items:center;gap:8px"><input type="checkbox" name="is_breaking" value="1"<?= $form['is_breaking'] ? ' checked' : '' ?>> Breaking news</label>
        <?php if ($askDuplicate): ?><label style="display:flex;align-items:center;gap:8px;margin-top:12px;color:var(--warning)"><input type="checkbox" name="confirm_duplicate" value="1"> This is a separate story</label><?php endif; ?>
        <button class="btn" type="submit" style="width:100%;justify-content:center;margin-top:16px"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i><?= $mustReview ? ($editing ? 'Update &amp; send for review' : 'Submit for review') : ($editing ? 'Update Article' : 'Create Article') ?></button>
      </div>

      <div class="panel" style="padding:20px;margin-bottom:20px">
        <h2 class="panel-title side-title">Organisation</h2>
        <div style="margin-bottom:12px"><label class="f-label-above">Category * <span style="font-weight:400;color:var(--muted)">&mdash; जितनी चाहें चुनें</span></label>
          <input type="hidden" name="category_id" id="catMain" value="<?= (int) $form['category_id'] ?>">
          <div class="cat-pick" id="catPick">
            <?php foreach ($categories as $c): $cid = (int) $c['id']; $on = $cid === (int) $form['category_id'] || in_array($cid, $extraCats, true); ?>
            <label class="cat-chip<?= $on ? ' on' : '' ?><?= $cid === (int) $form['category_id'] ? ' main' : '' ?>" data-id="<?= $cid ?>">
              <input type="checkbox" name="categories[]" value="<?= $cid ?>"<?= $on ? ' checked' : '' ?>>
              <span><?= e(($c['parent_id'] ? '— ' : '') . $c['name']) ?></span>
              <button type="button" class="cat-star" title="मुख्य श्रेणी बनाएँ" aria-label="Make main category"><i class="fa-solid fa-star" aria-hidden="true"></i></button>
            </label>
            <?php endforeach; ?>
          </div>
          <small style="display:block;margin-top:8px;color:var(--muted);font-size:var(--fs-xs)">पहली चुनी गई श्रेणी <b><i class="fa-solid fa-star" aria-hidden="true"></i> मुख्य</b> होती है (URL और बैज इसी से)। किसी और को मुख्य बनाना हो तो उसके <i class="fa-solid fa-star" aria-hidden="true"></i> पर क्लिक करें। बाकी चुनी गई श्रेणियों के पेज पर भी खबर दिखेगी।</small>
        </div>
        <div style="margin-bottom:12px">
          <label class="f-label-above" for="artTags">Tags <span style="font-weight:400;color:var(--muted)">&mdash; comma separated</span></label>
          <input id="artTags" type="text" name="meta_keywords" maxlength="255" value="<?= e($form['meta_keywords']) ?>" placeholder="e.g. cricket, world cup, india" autocomplete="off">
          <div id="artTagSuggest" style="display:none;flex-wrap:wrap;gap:8px;margin-top:8px"></div>
          <div id="artTagsChips" class="tag-chips"></div>
          <small style="display:block;margin-top:4px;color:var(--muted);font-size:var(--fs-xs)">Story page par <b>#tags</b> ban kar dikhenge (+ SEO keywords). Blank = auto from title.</small>
        </div>
        <div style="margin-bottom:12px"><label class="f-label-above" for="f-author-id">Author *</label>
          <select id="f-author-id" name="author_id" required>
            <?php foreach ($authors as $au): ?>
            <option value="<?= (int) $au['id'] ?>"<?= $form['author_id'] === (int) $au['id'] ? ' selected' : '' ?>><?= e($au['name']) ?> (<?= e($au['role']) ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div><label class="f-label-above" for="articleType">Type</label>
          <select name="type" id="articleType">
            <?php foreach (['article' => 'Article', 'video' => 'Video', 'photo' => 'Photo', 'web_story' => 'Web Story', 'live_blog' => 'Live Blog'] as $v => $l): ?>
            <option value="<?= e($v) ?>"<?= $form['type'] === $v ? ' selected' : '' ?>><?= e($l) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>

      <div class="panel" style="padding:20px">
        <h2 class="panel-title side-title">Media</h2>
        <div style="margin-bottom:12px"><label class="f-label-above" for="fe_image">Featured image</label><div style="display:flex;gap:8px;margin-top:4px"><input id="fe_image" type="text" name="featured_image" maxlength="255" value="<?= e($form['featured_image']) ?>" placeholder="https://… / pick / upload" data-preview="#fe_image_prev"><button type="button" class="btn media-pick-btn" data-target="#fe_image"><i class="fa-solid fa-images" aria-hidden="true"></i>Media</button><button type="button" class="btn ghost media-upload-btn" data-target="#fe_image" data-hint-from="#f-title" data-crop="16:9"><i class="fa-solid fa-upload" aria-hidden="true"></i>Upload</button></div></div>
        <div id="fe_image_prev" class="media-prev" style="width:100%;height:auto;aspect-ratio:16/9;margin-bottom:12px"></div>
        <div style="margin-bottom:12px"><label class="f-label-above" for="f-image-alt">Alt text <span style="font-weight:400;color:var(--muted)">&mdash; what the photo shows</span></label><input id="f-image-alt" type="text" name="image_alt" maxlength="255" value="<?= e($form['image_alt']) ?>" placeholder="e.g. Virat Kohli celebrates a century at Wankhede Stadium"></div>
        <div style="margin-bottom:12px"><label class="f-label-above" for="f-image-caption">Image caption</label><input id="f-image-caption" type="text" name="image_caption" maxlength="255" value="<?= e($form['image_caption']) ?>"></div>
        <div style="margin-bottom:12px"><label class="f-label-above" for="f-image-credit">Image credit</label><input id="f-image-credit" type="text" name="image_credit" maxlength="160" value="<?= e($form['image_credit']) ?>" placeholder="e.g. PTI / Photographer name"></div>
        <div style="margin-bottom:12px" data-type="video"><label class="f-label-above" for="f-video-url">Video URL</label><input id="f-video-url" type="url" name="video_url" maxlength="255" value="<?= e($form['video_url']) ?>" placeholder="https://youtube.com/watch?v=…"></div>
        <div><label class="f-label-above" for="f-source">Dateline / Source</label><input id="f-source" type="text" name="source" maxlength="120" value="<?= e($form['source']) ?>" placeholder="New Delhi"></div>
      </div>
    </div>
  </div>
</form>
<script>
/* Search & social previews + tabs + character counters (display only; values are generated server-side too). */
(function(){
  var $ = function(id){ return document.getElementById(id); };
  var site = <?= json_encode(App\Seo::siteName()) ?>, fallbackImg = <?= json_encode((App\Seo::defaultImage())['url']) ?>;
  function plain(s){ var d = document.createElement('div'); d.innerHTML = s || ''; return (d.textContent || '').replace(/\s+/g, ' ').trim(); }
  function cut(s, n){ if (s.length <= n) return s; s = s.slice(0, n - 1); var i = s.lastIndexOf(' '); return (i > n * 0.6 ? s.slice(0, i) : s).replace(/[ ,;:.\-–—]+$/, '') + '…'; }
  function bodyText(){ var ed = (document.querySelector('.ck-editor__editable') || {}).ckeditorInstance; return plain(ed && ed.getData ? ed.getData() : ($('f-content') || {}).value); }
  function val(id){ var el = $(id); return el ? el.value.trim() : ''; }
  function imgUrl(v){ return v ? (/^https?:/.test(v) ? v : '/' + v.replace(/^\//, '')) : ''; }
  function render(){
    var head = val('f-title'), t = val('f-meta-title') || head, d = val('f-meta-desc') || bodyText();
    var title = (t.toLowerCase().indexOf(site.toLowerCase()) >= 0 ? t : t + ' — ' + site) || site, desc = cut(d, 160);
    var ogt = val('f-og-title') || t, ogd = cut(val('f-og-desc') || d, 160), twt = val('f-tw-title') || ogt;
    var img = imgUrl(val('og_image') || val('fe_image')) || fallbackImg, twi = imgUrl(val('tw_image')) || img;
    document.querySelectorAll('[data-pv=title]').forEach(function(e){ e.textContent = cut(title, 70); });
    document.querySelectorAll('[data-pv=desc]').forEach(function(e){ e.textContent = desc || 'No description yet.'; });
    document.querySelectorAll('[data-pv=ogtitle]').forEach(function(e){ e.textContent = cut(ogt, 90); });
    document.querySelectorAll('[data-pv=ogdesc]').forEach(function(e){ e.textContent = cut(ogd, 110); });
    document.querySelectorAll('[data-pv=twtitle]').forEach(function(e){ e.textContent = cut(twt, 70); });
    document.querySelectorAll('[data-pv=img]').forEach(function(e){ e.style.backgroundImage = 'url("' + img.replace(/"/g, '%22') + '")'; });
    document.querySelectorAll('[data-pv=twimg]').forEach(function(e){ e.style.backgroundImage = 'url("' + twi.replace(/"/g, '%22') + '")'; });
    document.querySelectorAll('[data-count]').forEach(function(c){
      var el = $(c.dataset.count), n = el ? el.value.length : 0, max = +c.dataset.max;
      c.textContent = n + ' / ' + max; c.classList.toggle('over', n > max);
    });
  }
  ['f-title','f-meta-title','f-meta-desc','f-og-title','f-og-desc','f-tw-title','f-tw-desc','og_image','tw_image','fe_image'].forEach(function(id){ var el = $(id); if (el) el.addEventListener('input', render); });
  setInterval(render, 2500);   // picks up CKEditor text changes without hooking the editor
  render();
  var tabs = [].slice.call(document.querySelectorAll('.seo-box [role=tab]'));
  tabs.forEach(function(t){ t.addEventListener('click', function(){
    tabs.forEach(function(x){ var on = x === t; x.setAttribute('aria-selected', on ? 'true' : 'false'); $(x.getAttribute('aria-controls')).hidden = !on; });
  }); });
})();
</script>
<script>
/* One category list: tick categories; the first ticked is the main one (★). */
(function(){
  var box = document.getElementById('catPick'), main = document.getElementById('catMain');
  if(!box || !main) return;
  var chips = [].slice.call(box.querySelectorAll('.cat-chip'));
  function paint(){
    chips.forEach(function(c){
      var on = c.querySelector('input').checked;
      c.classList.toggle('on', on);
      c.classList.toggle('main', on && c.dataset.id === main.value);
    });
  }
  function firstOn(){ var c = chips.filter(function(c){ return c.querySelector('input').checked; })[0]; return c ? c.dataset.id : ''; }
  box.addEventListener('click', function(e){
    var star = e.target.closest('.cat-star'), chip = e.target.closest('.cat-chip');
    if(!chip) return;
    e.preventDefault();
    var cb = chip.querySelector('input');
    if(star){ cb.checked = true; main.value = chip.dataset.id; }
    else {
      cb.checked = !cb.checked;
      if(cb.checked && !box.querySelector('.cat-chip.main')) main.value = chip.dataset.id;
      if(!cb.checked && main.value === chip.dataset.id) main.value = firstOn();
    }
    paint();
  });
  var form = box.closest('form');
  if(form) form.addEventListener('submit', function(e){
    if(!main.value){ e.preventDefault(); alert('कम से कम एक श्रेणी चुनें।'); box.scrollIntoView({block:'center'}); }
  });
  paint();
})();
/* Auto-fill SEO (meta title, description, tags, image caption, dateline) when the writer leaves the
   Content box or the Title. Only empty fields — or ones filled here earlier — change. */
(function(){
  var form = document.querySelector('input[name="title"]') && document.querySelector('input[name="title"]').form;
  if(!form) return;
  var fields = ['meta_title','meta_desc','meta_keywords','image_caption','source'].map(function(n){ return form.querySelector('[name="'+n+'"]'); }).filter(Boolean);
  var auto = {}, filling = false;
  fields.forEach(function(f){
    auto[f.name] = f.value.trim() === '';
    f.addEventListener('input', function(){ if(!filling) auto[f.name] = f.value.trim() === ''; });
  });
  function fill(){
    var title = form.querySelector('[name="title"]').value.trim();
    var content = form.querySelector('[name="content"]').value;
    if(title === '' && content.trim() === '') return;
    var fd = new FormData();
    fd.append('title', title); fd.append('content', content);
    fd.append('category_id', (form.querySelector('[name="category_id"]') || {}).value || '');
    fetch('seo-preview.php', {method:'POST', body:fd, credentials:'same-origin'})
      .then(function(r){ return r.json(); })
      .then(function(d){
        filling = true;
        fields.forEach(function(f){
          if(auto[f.name] && d[f.name]){ f.value = d[f.name]; f.dispatchEvent(new Event('input', {bubbles:true})); }
        });
        filling = false;
      }).catch(function(){ filling = false; });
  }
  var content = form.querySelector('[name="content"]');
  if(content) content.addEventListener('richtext-blur', fill);
  form.querySelector('[name="title"]').addEventListener('blur', fill);
})();
/* Auto-fill the slug from the title as soon as the title field loses focus.
   A slug typed by hand is never overwritten. */
(function(){
  var title = document.querySelector('input[name="title"]'), slug = document.querySelector('input[name="slug"]');
  if(!title || !slug) return;
  var auto = slug.value.trim() === '';
  slug.addEventListener('input', function(){ auto = slug.value.trim() === ''; });
  function fill(){
    var t = title.value.trim();
    if(!auto || t === '') return;
    fetch('slug.php?id=<?= (int) $id ?>&title=' + encodeURIComponent(t), {credentials:'same-origin'})
      .then(function(r){ return r.json(); })
      .then(function(d){ if(auto && d && d.slug){ slug.value = d.slug; } })
      .catch(function(){});
  }
  title.addEventListener('blur', fill);
  title.addEventListener('change', fill);
})();
(function(){
  var inp = document.getElementById('artTags'), box = document.getElementById('artTagsChips');
  if(!inp || !box) return;
  function tags(){ return inp.value.split(',').map(function(s){return s.trim();}).filter(Boolean); }
  function render(){
    box.innerHTML = tags().map(function(t, i){
      return '<span class="chip"><b>#'+t.replace(/</g,'&lt;')+'</b><button type="button" data-i="'+i+'" title="Remove" aria-label="Remove tag"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></span>';
    }).join('');
  }
  box.addEventListener('click', function(e){
    var b = e.target.closest('button[data-i]'); if(!b) return;
    var list = tags(); list.splice(+b.getAttribute('data-i'), 1);
    inp.value = list.join(', '); render();
  });
  inp.addEventListener('input', render);
  render();

  // Suggestions from existing tags (Admin → Tags) while typing the current tag.
  var all = <?= json_encode(App\Tags::names(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  var sug = document.getElementById('artTagSuggest');
  function suggest(){
    if(!sug) return;
    var parts = inp.value.split(','), cur = parts[parts.length - 1].trim().toLowerCase();
    var have = tags().map(function(t){ return t.toLowerCase(); });
    var hits = cur === '' ? [] : all.filter(function(n){
      var l = n.toLowerCase(); return l.indexOf(cur) !== -1 && have.indexOf(l) === -1;
    }).slice(0, 8);
    sug.innerHTML = hits.map(function(n){
      return '<button type="button" data-tag="'+n.replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;')+'" class="tag-sugg">+ #'+n.replace(/</g,'&lt;')+'</button>';
    }).join('');
    sug.style.display = hits.length ? 'flex' : 'none';
  }
  if(sug){
    sug.addEventListener('mousedown', function(e){ e.preventDefault(); });   // keep focus in the field
    sug.addEventListener('click', function(e){
      var b = e.target.closest('button[data-tag]'); if(!b) return;
      var parts = inp.value.split(','); parts[parts.length - 1] = ' ' + b.getAttribute('data-tag');
      inp.value = parts.map(function(p){ return p.trim(); }).filter(Boolean).join(', ') + ', ';
      inp.dispatchEvent(new Event('input', {bubbles:true})); inp.focus(); suggest();
    });
    inp.addEventListener('input', suggest);
    inp.addEventListener('blur', function(){ setTimeout(function(){ sug.style.display = 'none'; }, 150); });
  }
})();
</script>
<?php require __DIR__ . '/includes/foot.php';
