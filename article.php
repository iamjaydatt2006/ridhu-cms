<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use App\Articles;

$slug = trim((string) ($_GET['slug'] ?? ''));
$article = $slug !== '' ? Articles::findBySlug($slug) : null;

// Logged-in editors/authors may preview an unpublished article via ?preview=1, or the
// editor's unsaved version via ?preview={token} (form data kept in the session by article-edit.php).
$isPreview = false;
if ($slug !== '' && isset($_GET['preview']) && App\Auth::check()) {
    $tok     = (string) $_GET['preview'];
    $draft   = preg_match('/^[a-f0-9]{24}$/', $tok) ? ($_SESSION['_preview'][$tok] ?? null) : null;
    $maybe   = Articles::findBySlugAnyStatus($slug);
    $canSee  = static fn (?array $a): bool => App\Auth::can('verify') || in_array((string) (App\Auth::user()['role'] ?? ''), ['admin', 'editor'], true)
        || ($a !== null && (int) ($a['author_id'] ?? 0) === (int) App\Auth::id());
    if (is_array($draft) && (int) ($draft['_id'] ?? 0) === (int) ($maybe['id'] ?? 0) && $canSee($maybe ?? ['author_id' => $draft['author_id'] ?? 0])) {
        $article   = Articles::previewRecord($draft, $maybe);
        $isPreview = true;
    } elseif ($article === null && $maybe !== null && $canSee($maybe)) {
        $article   = $maybe;
        $isPreview = true;
    }
}


// A published story whose URL changed: 301 to its permanent address (one hop, no chains).
if ($article === null && $slug !== '' && ($newSlug = Articles::redirectTarget($slug)) !== null) {
    redirect(article_url($newSlug), 301);
}
if ($isPreview) {
    header('X-Robots-Tag: noindex, nofollow');
}

// /live/{slug} is only for live blogs, /article/{slug} only for other stories: a live blog opened at its old /article/
// address moves to /live/ (301, links shared before keep working); /live/ never shows an ordinary article.
$liveRoute = ($_GET['live'] ?? '') === '1';
if ($article !== null && $liveRoute && ($article['type'] ?? '') !== 'live_blog') {
    $article = null;
}
if ($article !== null && !$liveRoute && ($article['type'] ?? '') === 'live_blog') {
    $qs = array_diff_key($_GET, ['slug' => 1, 'live' => 1]);
    redirect(article_url((string) $article['slug'], 'live_blog') . ($qs !== [] ? '?' . http_build_query($qs) : ''), 301);
}
if ($article === null) {
    App\PageCache::depend('missing:article');   // a stored 404 ends when a story is published
    http_response_code(App\Gone::has(($liveRoute ? '/live/' : '/article/') . $slug) ? 410 : 404);
    require __DIR__ . '/404.php';
    exit;
}

$articleId = (int) $article['id'];
App\PageCache::story($articleId);   // views of this page are counted when it is answered from the page cache

/* ---- Reader comments: handle submission (Post/Redirect/Get) ---- */
$commentErrors = [];
$commentOld    = ['name' => '', 'email' => '', 'body' => ''];
$commentFlash  = $_SESSION['_comment_flash'] ?? null;
unset($_SESSION['_comment_flash']);

$commentFieldErrors = [];
$cmtActor = App\Comments::actor();
if (!$isPreview && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['comment_submit'])) {
    // Works without JavaScript. With JavaScript the same checks run in comment-action.php.
    csrf_check();
    $backToComments = article_url((string) $article['slug']) . '#comments';
    $cmtActor = App\Comments::actor(true);
    $commentOld = [
        'name'  => trim((string) ($_POST['name'] ?? '')),
        'email' => trim((string) ($_POST['email'] ?? '')),
        'body'  => (string) ($_POST['body'] ?? ''),
    ];
    $parentPost = (int) ($_POST['parent_id'] ?? 0);
    $res = App\Comments::submit($articleId, $parentPost > 0 ? $parentPost : null, $_POST, $cmtActor, client_ip());
    if ($res['ok']) {
        $_SESSION['_comment_flash'] = $res['message'];
        redirect($backToComments);
    }
    $commentFieldErrors = $res['errors'];
    $commentErrors = array_values($res['errors']);
}

/* ---- Comments shown on first load (also feeds the schema.org markup, so they always match) ---- */
$cmtCfg  = App\Comments::cfg();
$cmtSort = (string) ($_GET['csort'] ?? '');
// Numbered server pagination only (?cpage=N; ?page= belongs to the live timeline on the same URL).
// The page count covers top-level threads — the units page() actually slices — never replies.
$cmtPerPage = max(1, (int) $cmtCfg['per_page']);
$cmtPages   = max(1, (int) ceil(($cmtCfg['enabled'] && !$isPreview && $articleId > 0 ? App\Comments::countThreads($articleId) : 0) / $cmtPerPage));
$cmtPageNo  = filter_var($_GET['cpage'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$cmtPageNo  = min($cmtPageNo === false ? 1 : (int) $cmtPageNo, $cmtPages);
$cmtPage    = ($cmtCfg['enabled'] && !$isPreview && $articleId > 0) ? App\Comments::page($articleId, $cmtActor, $cmtSort, ($cmtPageNo - 1) * $cmtPerPage, $cmtPerPage) : null;
$cmtPageUrl = static function (int $n) use ($cmtSort, $article): string {
    $q = [];
    // Preserve the live timeline's own state (?page=/?order=): both pagers share this article URL,
    // and changing comment pages must not silently reset the reader to timeline page 1.
    if (in_array($_GET['order'] ?? '', ['oldest', 'newest'], true)) { $q['order'] = (string) $_GET['order']; }
    if (filter_var($_GET['page'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false) { $q['page'] = (int) $_GET['page']; }
    if ($cmtSort !== '') { $q['csort'] = $cmtSort; }
    if ($n > 1) { $q['cpage'] = $n; }
    // Pager links land inside the comment section; the article body is above it.
    return article_url((string) $article['slug']) . ($q !== [] ? '?' . http_build_query($q) : '') . '#comments';
};
$commentLd = null;
if ($cmtPage !== null && $cmtPage['total'] > 0) {
    $ldItems = App\CommentView::jsonLd($cmtPage['nodes'], App\Seo::canonical(article_url((string) $article['slug'])), App\Seo::inLanguage());
    $commentLd = $ldItems === [] ? null : ['count' => $cmtPage['total'], 'items' => $ldItems];
}

/* ---- All categories this article belongs to (primary + extras from the pivot) ---- */
$articleCategories = App\Database::select(
    'SELECT c.id, c.name, c.slug, c.color FROM categories c
     WHERE c.id = :prim OR c.id IN (SELECT category_id FROM article_category WHERE article_id = :aid)
     ORDER BY (c.id = :prim2) DESC, c.position',
    ['prim' => (int) $article['category_id'], 'aid' => $articleId, 'prim2' => (int) $article['category_id']]
);
if ($articleCategories === []) {
    $articleCategories = [['id' => (int) $article['category_id'], 'name' => $article['category_name'], 'slug' => $article['category_slug'], 'color' => $article['category_color']]];
}

/* ---- Count a view: once per session per article, skipping obvious bots and
   admin previews. Avoids a DB write on every refresh/crawl and keeps crawlers
   from inflating the "Most Read" ranking. ---- */
if (!$isPreview) {
    $isBot = is_crawler_request();
    $seen  = (array) ($_SESSION['_viewed'] ?? []);
    if (!$isBot && !in_array($articleId, $seen, true)) {
        Articles::incrementViews($articleId);
        $seen[] = $articleId;
        $_SESSION['_viewed'] = array_slice($seen, -200); // keep the session list bounded
    }
}

$related      = Articles::relatedSmart($articleId, (int) $article['category_id'], 7);
$adjacent     = $isPreview || empty($article['published_at']) ? ['prev' => null, 'next' => null] : Articles::adjacent($articleId, (string) $article['published_at']);
$sideVids     = Articles::byType('video', 4);

/* ---- SEO: everything (title, description, canonical, robots, OG, X, NewsArticle graph) from App\Seo ---- */
$tags    = array_values(array_filter(array_map('trim', explode(',', (string) ($article['meta_keywords'] ?? '')))));
$parents = [];
for ($pc = App\Categories::find((int) $article['category_id']), $guard = 0; $pc && !empty($pc['parent_id']) && $guard < 4; $guard++) {
    $pc = App\Categories::find((int) $pc['parent_id']);
    if ($pc) { array_unshift($parents, [(string) $pc['name'], category_url((string) $pc['slug'])]); }
}
/* ---- Live blog: coverage, first page of updates, and the same updates for structured data ---- */
$isLive = ($article['type'] ?? '') === 'live_blog';
$liveMeta = $liveFeed = null;
$liveSchema = null;
if ($isLive) {
    $liveMeta  = App\LiveBlogs::meta($articleId);
    $liveDefaultOrder = ($liveMeta['default_order'] ?? '') === 'oldest' ? 'oldest' : 'newest';
    if (($liveMeta['state'] ?? '') === 'ended' && App\LiveBlogs::settings()['completed_order'] === 'oldest') {
        $liveDefaultOrder = 'oldest';                     // Settings: completed coverage reads from the start
    }
    $liveOrder = in_array($_GET['order'] ?? '', ['oldest', 'newest'], true) ? (string) $_GET['order'] : $liveDefaultOrder;
    // Numbered pages only (no Load More, no offset appending): ?page=N selects the Nth page of updates,
    // with pinned updates shown on page 1. An out-of-range page is clamped to the last page of updates.
    $lvPer   = App\LiveBlogs::settings()['page_size'];
    $lvPages = max(1, (int) ceil(App\LiveBlogs::countPaged($articleId) / max(1, $lvPer)));
    $livePage = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $livePage = min($livePage === false ? 1 : (int) $livePage, $lvPages);
    $liveOffset = ($livePage - 1) * $lvPer;
    $liveFeedPage = $livePage; $liveFeedPages = $lvPages;
    $liveFeed  = App\LiveBlogs::feed($articleId, $liveOrder, $liveOffset);
    $liveSchema = ['meta' => $liveMeta, 'updates' => App\LiveBlogs::forSchema($articleId), 'last' => App\LiveBlogs::lastChange($articleId)];
}
/* ---- Article experience (Settings → Article Experience, overridable per story): switches, takeaways, corrections ---- */
$kitX = App\ArticleKit\Extras::load($articleId);
$kitCor = App\ArticleKit\Extras::corrections($articleId);
if ($isPreview && isset($draft) && is_array($draft) && isset($draft['_kit'])) {
    [$kitX, $kitCor] = $draft['_kit'];                 // the editor's unsaved values
    $kitCor = array_values(array_filter($kitCor, static fn (array $c): bool => !empty($c['is_visible'])));
}
$kit = App\ArticleKit\Config::effective($kitX['settings']);
if (!$kit['corrections']) {
    $kitCor = [];
}
App\Integrations\Render::disablePlacements(array_merge(App\ArticleKit\Config::siteAdsOff(), $kitX['ads_off']));
$kitStats = App\ArticleKit\View::readingStats((string) $article['content']);

/* ---- Public credits (People & Reporters accounts, src/Collab/Credits.php): the byline, the author boxes and the
   NewsArticle authors all come from this one list, so they always agree. Inactive accounts and internal roles never show. ---- */
$article['credits'] = $isPreview && isset($draft) && is_array($draft) && isset($draft['_credits'])
    ? App\Collab\Credits::publicFromList((array) $draft['_credits'])
    : ((int) $article['id'] > 0 ? App\Collab\Credits::publicFor((int) $article['id']) : App\Collab\Credits::publicFromList([['user_id' => (int) $article['author_id'], 'role' => 'lead']]));

$meta = App\Seo::forArticle($article, $tags, array_column($articleCategories, 'name'), $parents, $isPreview, $commentLd, $liveSchema, $kitCor);

require __DIR__ . '/includes/partials/header.php';
?>
<?php if ($isPreview): ?>
<div class="notice notice--warn notice--bar" role="status">
  Preview &mdash; <?= isset($draft) && is_array($draft) ? 'unsaved changes, ' : '' ?>status <strong><?= e(App\Workflow::STATUSES[(string) $article['status']] ?? (string) $article['status']) ?></strong>. Only signed-in editors can see this page.<?php if ((int) $article['id'] > 0): ?> <a href="<?= e(base_url('admin/article-edit.php?id=' . (int) $article['id'])) ?>">Back to editor</a><?php endif; ?>
</div>
<?php endif; ?>
<?php if ($kit['progress']): ?><div class="read-progress" aria-hidden="true"><span></span></div><?php endif; ?>
<div class="wrap dyn">
  <?php if ($adTop = ad_slot('article_top', '970x90')): ?><aside class="tp-ad ad-slot-leaderboard" aria-label="Advertisement above the story"><div class="lbl" aria-hidden="true">Advertisement</div><?= $adTop ?></aside><?php endif; ?>
  <div class="dyn-layout">
    <article class="dyn-article">
      <?= breadcrumb_html($meta['breadcrumbs']) ?>

      <?= ad_block('above_title', 'Advertisement above the headline', 'ad-slot ad-inline ad-slot-leaderboard') ?>
      <header class="art-head">
        <div class="dyn-tags">
          <?php foreach ($articleCategories as $ac): ?>
          <a class="dyn-tag" href="<?= e(category_url((string) $ac['slug'])) ?>"><?= e((string) $ac['name']) ?></a>
          <?php endforeach; ?>
        </div>
        <?php if ($isLive): $lvState = (string) $liveMeta['state']; ?>
        <p class="lb-status" id="lb-status" data-state="<?= e($lvState) ?>">
          <?php if ($lvState === 'live' && !empty($liveMeta['show_badge'])): ?><span class="lb-live<?= App\LiveBlogs::settings()['badge_style'] === 'brand' ? ' is-brand' : '' ?>"><span class="lb-dot" aria-hidden="true"></span>Live</span><?php endif; ?>
          <span class="lb-state-t"<?= $lvState === 'live' && !empty($liveMeta['show_badge']) ? ' hidden' : '' ?>><?= e(App\LiveBlogs::PUBLIC_STATES[$lvState] ?? '') ?></span>
          <?php if (!empty($liveMeta['location'])): ?><span class="lb-loc"><?= icon('location-dot') ?><?= e((string) $liveMeta['location']) ?></span><?php endif; ?>
        </p>
        <?php $lvTeams = App\EditorialTeams::forBlog($articleId); $lvStart = (string) ($liveMeta['coverage_start'] ?: ($article['published_at'] ?? ''));
          $lvT = static fn (string $d): string => '<time datetime="' . e(date('c', (int) strtotime($d))) . '">' . e(date('j M Y, g:i A', (int) strtotime($d))) . ' ' . e(date('T')) . '</time>'; ?>
        <p class="lb-cov">
          <?php if ($lvStart !== ''): ?><span><?= icon('calendar-check') ?><?= $lvState === 'upcoming' ? 'Starts ' : 'Started ' ?><?= $lvT($lvStart) ?></span><?php endif; ?>
          <?php if ($lvState === 'ended' && !empty($liveMeta['coverage_end'])): ?><span>Ended <?= $lvT((string) $liveMeta['coverage_end']) ?></span><?php endif; ?>
          <?php if ($lvTeams !== []): ?><span class="lb-team">Coverage by <?= e(implode(', ', array_column($lvTeams, 'name'))) ?></span><?php endif; ?>
        </p>
        <?php endif; ?>
        <h1><?= e($article['title']) ?></h1>
        <?php if (!empty($article['subtitle'])): ?><p class="lede"><?= e($article['subtitle']) ?></p><?php endif; ?>

        <?php
          $pubIso          = (string) ($meta['article']['published'] ?? '');
          $modIso          = (string) ($meta['article']['modified'] ?? '');
          $showUpdated     = $pubIso !== '' && $modIso !== '' && strtotime($modIso) - strtotime($pubIso) > 600;   // edited after publishing
          $readMins        = $kitStats['minutes'];   // from the story text itself (200 words a minute)
          $tz              = date('T');
          $byCredits       = (array) $article['credits'];
          $byN             = count($byCredits);
          $byAv = static function (array $c, int $size): string {
              $n = (string) ($c['name'] ?? '');
              $src = avatar_url((string) ($c['avatar'] ?? ''));   // this person's own picture, or their initial
              return $src !== ''
                  ? '<img src="' . e($src) . '" alt="" width="' . $size . '" height="' . $size . '" loading="lazy">'
                  : '<span>' . e(mb_strtoupper(mb_substr($n, 0, 1))) . '</span>';
          };
          $byName = static function (array $c): string {
              $u = !empty($c['username']) ? author_url((string) $c['username']) : '';
              return $u !== '' ? '<a rel="author" href="' . e($u) . '">' . e((string) $c['name']) . '</a>' : '<span>' . e((string) $c['name']) . '</span>';
          };
        ?>
        <div class="art-meta">
          <div class="art-by<?= $byN > 1 ? ' art-by-multi' : '' ?>">
            <?php if ($byN <= 1): ?>
            <span class="art-av" aria-hidden="true"><?= $byN === 1 ? $byAv($byCredits[0], 40) : '<span>' . e(mb_strtoupper(mb_substr(site_name(), 0, 1))) . '</span>' ?></span>
            <?php else: ?>
            <span class="art-avs" aria-hidden="true"><?php foreach (array_slice($byCredits, 0, 3) as $c): ?><span class="art-av art-av-sm"><?= $byAv($c, 32) ?></span><?php endforeach; ?></span>
            <?php endif; ?>
            <div class="art-by-tx">
              <?php if ($byN === 0): ?>
              <p class="art-author">By <span><?= e(site_name()) ?></span></p>
              <?php elseif ($byN === 1): $c = $byCredits[0]; ?>
              <p class="art-author">By <?= $byName($c) ?><?php if (!empty($c['designation'])): ?><span class="art-desig">, <?= e((string) $c['designation']) ?></span><?php endif; ?></p>
              <?php elseif ($byN === 2): ?>
              <p class="art-author">By <?= $byName($byCredits[0]) ?> and <?= $byName($byCredits[1]) ?></p>
              <?php else: ?>
              <div class="art-author">By <?= $byName($byCredits[0]) ?>, <?= $byName($byCredits[1]) ?> and
                <details class="art-more"><summary>+<?= $byN - 2 ?> contributor<?= $byN - 2 === 1 ? '' : 's' ?></summary>
                  <ul class="art-credits" aria-label="Everyone credited on this story">
                    <?php foreach ($byCredits as $c): ?>
                    <li><span class="art-av art-av-sm" aria-hidden="true"><?= $byAv($c, 32) ?></span><span class="art-cr-tx"><?= $byName($c) ?><small><?= e(App\Collab\Config::roleLabel((string) $c['role'])) ?><?= !empty($c['designation']) ? ' · ' . e((string) $c['designation']) : '' ?></small></span></li>
                    <?php endforeach; ?>
                  </ul>
                </details>
              </div>
              <?php endif; ?>
              <p class="art-dates">
                <?php if ($pubIso !== ''): ?><span>Published <?= App\ArticleKit\View::time($pubIso, 'M j, Y, H:i T', $kit['relative_time']) ?></span><?php endif; ?>
                <?php if ($showUpdated && empty($isLive)): ?><span>Updated <?= App\ArticleKit\View::time($modIso, 'M j, Y, H:i T', $kit['relative_time']) ?></span><?php endif; ?>
                <?php if (!empty($isLive)): $lvLast = App\LiveBlogs::lastChange($articleId); ?>
                <?php if ($lvLast): ?><span class="lb-updated">Updated <time id="lb-updated" datetime="<?= e(date('c', (int) strtotime($lvLast))) ?>"><?= e(date('M j, Y, g:i A', (int) strtotime($lvLast))) ?> <?= e($tz) ?></time></span><?php endif; ?>
                <?php else: ?>
                <?php if ($kit['reading_time']): ?><span><?= icon('clock') ?><?= $readMins ?> min read<?= $kit['word_count'] ? ' · ' . number_format($kitStats['words']) . ' words' : '' ?></span><?php endif; ?>
                <?php endif; ?>
              </p>
            </div>
          </div>
          <?php if ($kit['share']): ?><div class="art-share-top" role="group" aria-label="Share this story"><?= share_buttons($article) ?></div><?php endif; ?>
        </div>
        <?php if ($kit['font_controls']): /* the reader's text size, before the story is drawn (no layout shift) */ ?><script>try{var s=parseFloat(localStorage.getItem('rt-font-scale'));if(s>=0.85&&s<=1.4){document.documentElement.style.setProperty('--ak-fs',s);}}catch(e){}</script><?php endif; ?>
        <?= App\ArticleKit\View::tools($kit['font_controls'], $kit['audio'] && !$isLive, (string) $kitX['audio_url']) ?>
      </header>
      <?= ad_block('below_title', 'Advertisement below the headline', 'ad-slot ad-inline ad-slot-leaderboard') ?>

      <?php if (!empty($article['featured_image'])): $figCap = App\Seo::articleImageCaption($article); $figCredit = App\Seo::articleImageCredit($article); $figImg = App\Seo::image((string) $article['featured_image']); ?>
      <figure class="dyn-figure">
        <img src="<?= e($article['featured_image']) ?>"<?= img_srcset((string) $article['featured_image'], '(max-width:900px) 100vw, 760px') ?> alt="<?= e(App\Seo::articleImageAlt($article)) ?>"<?= !empty($figImg['width']) ? ' width="' . (int) $figImg['width'] . '" height="' . (int) $figImg['height'] . '"' : '' ?> fetchpriority="high" decoding="async">
        <?php if ($figCap !== '' || $figCredit !== ''): ?><figcaption><?= e($figCap) ?><?php if ($figCredit !== ''): ?> <span class="credit">Photo: <?= e($figCredit) ?></span><?php endif; ?></figcaption><?php endif; ?>
      </figure>
      <?php endif; ?>
      <?= ad_block('below_image', 'Advertisement below the photo', 'ad-slot ad-inline ad-slot-in-article') ?>
      <?= $kit['takeaways'] && $kitX['takeaways_reviewed'] ? App\ArticleKit\View::takeaways($kitX['takeaways']) : '' ?>

      <?php if (($article['type'] ?? '') === 'video' && !empty($article['video_url'])): ?>
      <p class="dyn-video-link"><a class="btn btn-secondary" target="_blank" rel="noopener" href="<?= e($article['video_url']) ?>"><?= icon('play') ?>Watch video<span class="sr-only"> (opens in a new tab)</span></a></p>
      <?php endif; ?>

      <?php $body = article_toc(App\Html::clean((string) $article['content'], (string) $article['title'])); $body['html'] = App\MediaGalleries::embed((string) $body['html']); ?>
      <?php if ($body['toc'] !== []): ?>
      <nav class="dyn-toc" aria-labelledby="tocTitle">
        <h2 class="dyn-toc-title" id="tocTitle">In this article</h2>
        <ol><?php foreach ($body['toc'] as $t): ?><li><a href="#<?= e($t['id']) ?>"><?= e($t['text']) ?></a><?php if (!empty($t['sub'])): ?><ol><?php foreach ($t['sub'] as $st): ?><li><a href="#<?= e($st['id']) ?>"><?= e($st['text']) ?></a></li><?php endforeach; ?></ol><?php endif; ?></li><?php endforeach; ?></ol>
      </nav>
      <?php endif; ?>
      <?php // Read Also cards and click-to-load embeds, then the automatic in-story ads (only between two top-level
        // paragraphs, never inside quotes, lists, tables or embeds), then the channel box when it goes inside the story
        $bodyHtml = App\ArticleKit\View::body((string) $body['html'], $kit['read_also'], $kit['embed_facade'], $articleId);
        $bodyHtml = App\Integrations\Render::inArticle($bodyHtml);
        $kitChannel = $kit['channel'] ? App\ArticleKit\View::channel() : '';
        if ($kitChannel !== '' && App\ArticleKit\Config::option('ax_channel_position') === 'in_content') {
            $chAt = App\Integrations\Render::paragraphBreaks($bodyHtml);
            $chN = (int) App\ArticleKit\Config::option('ax_channel_after');
            $chPos = null;
            foreach ($chAt as $n => $pos) { if ($n >= $chN) { $chPos = $pos; break; } }
            if ($chPos !== null) { $bodyHtml = substr($bodyHtml, 0, $chPos) . $kitChannel . substr($bodyHtml, $chPos); $kitChannel = ''; }
        } ?>
      <div class="dyn-article-body" data-article-body>
        <?= $bodyHtml ?>
      </div>
      <?= App\ArticleKit\View::source((string) ($article['source'] ?? '')) /* links for addresses, several sources listed */ ?>
      <?php if ($isLive) { require __DIR__ . '/includes/partials/live-feed.php'; } ?>
      <?= App\ArticleKit\View::corrections($kitCor, $kit['relative_time']) ?>
      <?= $kitChannel /* after the story (or '' when it went inside it) */ ?>
      <?= ad_block('after_article', 'Advertisement after the story', 'ad-slot ad-inline ad-slot-in-article') ?>

      <?php $tags = array_values(array_filter(array_map('trim', explode(',', (string) ($article['meta_keywords'] ?? ''))))); ?>
      <?php if ($tags !== []): ?>
      <div class="dyn-article-tags">
        <h2 class="dyn-tags-lbl">Tags</h2>
        <div class="dyn-tags-list"><?php foreach ($tags as $t): ?><a class="art-tag" href="<?= e(tag_url($t)) ?>">#<?= e($t) ?></a><?php endforeach; ?></div>
      </div>
      <?php endif; ?>

      <?php if ($kit['share']): ?>
      <div class="dyn-share">
        <h2 class="dyn-share-lbl">Share this story</h2>
        <?= share_buttons($article) ?>
      </div>
      <?php endif; ?>

      <?= $kit['author_bio'] ? App\ArticleKit\View::authorBoxes($article) /* one per credited author, from People & Reporters: only filled-in fields */ : '' ?>

      <?php
        $stripStories = App\WebStories::published(6, (int) $article['category_id']);
        if (count($stripStories) < 3) { $stripStories = array_slice(array_merge($stripStories, App\WebStories::published(8)), 0, 6); $stripStories = array_values(array_intersect_key($stripStories, array_unique(array_column($stripStories, 'id')))); }
        $stripTitle = 'Web Stories'; $stripId = 'sec-art-stories';
        if (!$isPreview) { require __DIR__ . '/includes/partials/story-strip.php'; }
      ?>
      <?php $moreCards = $kit['related'] ? array_slice($related, 0, 3) : []; ?>
      <?= $moreCards !== [] ? ad_block('related', 'Advertisement above related stories') : '' ?>
      <?php if ($moreCards !== []): ?>
      <section class="bv-related" aria-labelledby="read-also">
        <header class="sec-head"><h2 class="sec-title" id="read-also">Related stories</h2><a class="sec-more" href="<?= e(category_url((string) $article['category_slug'])) ?>">More <?= e($article['category_name']) ?> news<?= icon('chevron-right') ?></a></header>
        <div class="grid3">
          <?php foreach ($moreCards as $a): ?>
          <article class="tile">
            <a class="media-frame" href="<?= e(article_url($a['slug'])) ?>" tabindex="-1" aria-hidden="true"><img loading="lazy" src="<?= e(article_image($a, '480/270')) ?>"<?= img_srcset($a, '(max-width:760px) 100vw, 240px') ?> alt="<?= e(card_image_alt($a)) ?>" width="480" height="270"></a>
            <h3 class="title-sm"><a href="<?= e(article_url($a['slug'])) ?>"><?= e($a['title']) ?></a></h3>
            <p class="meta"><?= e($a['author_name']) ?> <span aria-hidden="true">·</span> <?= e(time_ago($a['published_at'])) ?></p>
          </article>
          <?php endforeach; ?>
        </div>
      </section>
      <?php endif; ?>

      <?php if ($adjacent['prev'] || $adjacent['next']): ?>
      <nav class="art-adjacent" aria-label="Previous and next stories">
        <?php foreach (['prev' => ['Previous story', 'arrow-left'], 'next' => ['Next story', 'arrow-right']] as $k => [$lbl, $ic]): $adj = $adjacent[$k]; ?>
          <?php if ($adj): ?>
          <a class="adj adj-<?= $k ?>" href="<?= e(article_url((string) $adj['slug'])) ?>" rel="<?= $k ?>">
            <span class="adj-lbl"><?= $k === 'prev' ? icon($ic) : '' ?><?= $lbl ?><?= $k === 'next' ? icon($ic) : '' ?></span>
            <span class="adj-title"><?= e((string) $adj['title']) ?></span>
          </a>
          <?php endif; ?>
        <?php endforeach; ?>
      </nav>
      <?php endif; ?>

      <?php require __DIR__ . '/includes/partials/comments.php'; ?>

    </article>

    <!-- Sidebar -->
    <aside class="dyn-side-col" aria-label="Story sidebar">
      <?= ad_block('sidebar_top', 'Advertisement at the top of the sidebar', 'dyn-widget ad-slot ad-slot-sidebar') ?>
      <?php $relatedSide = array_slice($related, 3, 4); ?>
      <?php if ($relatedSide !== []): ?>
      <div class="dyn-widget">
        <h2 class="widget-title">Related News</h2>
        <ul class="side-stories">
          <?php foreach ($relatedSide as $a): ?>
          <li><a href="<?= e(article_url($a['slug'])) ?>">
            <span class="ss-img"><img loading="lazy" src="<?= e(article_image($a, '160/107')) ?>" alt="" width="96" height="64"></span>
            <span class="ss-tx"><?php if (!empty($a['category_name'])): ?><span class="ss-cat"><?= e((string) $a['category_name']) ?></span><?php endif; ?><span class="ss-title"><?= e($a['title']) ?></span></span>
          </a></li>
          <?php endforeach; ?>
        </ul>
      </div>
      <?php endif; ?>

      <?php
      // editorial widgets (Latest, Most Read, Trending, Popular, Editor's Picks) up to about the story's height,
      // never repeating this story, its related stories or the previous / next story
      $sidePick = new App\Layout\Picker();
      $sidePick->mark(array_merge([['id' => $articleId]], $related, array_values(array_filter([$adjacent['prev'], $adjacent['next']]))));
      $storyH = 700 + App\Layout\Fit::body((string) ($article['content'] ?? ''));
      if ($isLive) {                                   // a live blog's length is its updates (this page of them)
          foreach (array_merge($liveFeed['pinned'], $liveFeed['items']) as $u) { $storyH += 120 + App\Layout\Fit::body((string) ($u['body'] ?? '')) + (!empty($u['image']) ? 380 : 0); }
      }
      $widgets = App\Layout\Widgets::build($sidePick, $storyH
          - ($relatedSide !== [] ? App\Layout\Fit::WIDGET + 90 * count($relatedSide) : 0) - ($sideVids !== [] ? 400 : 0) - 160,
          ['latest', 'most_read', 'trending', 'popular', 'picks']);
      $variant = 'dyn';
      require __DIR__ . '/includes/partials/side-widgets.php';
      ?>

      <?php if ($adHtml = ad_slot('sidebar_300x250', '300x250')): ?>
      <div class="dyn-widget ad-slot ad-slot-sidebar">
        <span class="ad-tag">Advertisement</span>
        <?= $adHtml ?>
      </div>
      <?php endif; ?>

      <?php if ($sideVids !== []): ?>
      <div class="dyn-widget">
        <h2 class="widget-title">Latest Videos</h2>
        <ol class="dyn-rank dyn-rank--video">
          <?php foreach ($sideVids as $a): ?>
          <li><?= icon('play', 'n') ?><a href="<?= e(article_url($a['slug'])) ?>"><?= e($a['title']) ?></a></li>
          <?php endforeach; ?>
        </ol>
      </div>
      <?php endif; ?>

      <div class="dyn-widget">
        <h2 class="widget-title">Follow Us</h2>
        <?= follow_icons() ?>
      </div>
      <?= ad_block('sidebar_bottom', 'Advertisement at the bottom of the sidebar', 'dyn-widget ad-slot ad-slot-sidebar') ?>
    </aside>
  </div>
</div>
<script src="<?= e(asset('js/article.js')) ?>?v=<?= (int) @filemtime(APP_ROOT . '/assets/js/article.js') ?>" defer></script>
<?php require __DIR__ . '/includes/partials/footer.php';
