<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use App\Articles;

$slug = trim((string) ($_GET['slug'] ?? ''));
$article = $slug !== '' ? Articles::findBySlug($slug) : null;

// Logged-in editors/authors may preview an unpublished article via ?preview=1.
$isPreview = false;
if ($article === null && $slug !== '' && isset($_GET['preview']) && App\Auth::check()) {
    $maybe = Articles::findBySlugAnyStatus($slug);
    if ($maybe !== null) {
        $role = (string) (App\Auth::user()['role'] ?? '');
        if (in_array($role, ['admin', 'editor'], true) || (int) $maybe['author_id'] === (int) App\Auth::id()) {
            $article   = $maybe;
            $isPreview = true;
        }
    }
}


if ($article === null) {
    http_response_code(404);
    require __DIR__ . '/404.php';
    exit;
}

$articleId = (int) $article['id'];

/* ---- Reader comments: handle submission (Post/Redirect/Get) ---- */
$commentErrors = [];
$commentOld    = ['name' => '', 'email' => '', 'body' => ''];
$commentFlash  = $_SESSION['_comment_flash'] ?? null;
unset($_SESSION['_comment_flash']);

if (!$isPreview && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['comment_submit'])) {
    csrf_check();
    $backToComments = article_url((string) $article['slug']) . '#comments';

    if (trim((string) ($_POST['website'] ?? '')) !== '') {
        // Honeypot tripped — almost certainly a bot. Pretend success, store nothing.
        $_SESSION['_comment_flash'] = "Thank you — we've received your comment.";
        redirect($backToComments);
    } elseif (time() - (int) ($_SESSION['_comment_last'] ?? 0) < 20) {
        $commentErrors[] = 'Please wait a few seconds before posting another comment.';
    } else {
        $commentOld = [
            'name'  => trim((string) ($_POST['name'] ?? '')),
            'email' => trim((string) ($_POST['email'] ?? '')),
            'body'  => trim((string) ($_POST['body'] ?? '')),
        ];
        if ($commentOld['name'] === '')                               { $commentErrors[] = 'Please enter your name.'; }
        if (!filter_var($commentOld['email'], FILTER_VALIDATE_EMAIL)) { $commentErrors[] = 'Please enter a valid email address.'; }
        if (mb_strlen($commentOld['body']) < 2)                       { $commentErrors[] = 'Your comment is too short.'; }

        if ($commentErrors === []) {
            $savedStatus = App\Comments::create(
                $articleId,
                $commentOld['name'],
                $commentOld['email'],
                $commentOld['body'],
                (string) ($_SERVER['REMOTE_ADDR'] ?? '')
            );
            $_SESSION['_comment_last']  = time();
            $_SESSION['_comment_flash'] = $savedStatus === 'approved'
                ? 'Thank you — your comment has been published.'
                : 'Thank you — your comment has been submitted and will appear after approval.';
            redirect($backToComments);
        }
    }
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
    $ua    = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    $isBot = $ua === '' || preg_match('/bot|crawl|spider|slurp|bingpreview|facebookexternalhit|embedly|feedfetcher|monitor|scan|curl|wget/i', $ua) === 1;
    $seen  = (array) ($_SESSION['_viewed'] ?? []);
    if (!$isBot && !in_array($articleId, $seen, true)) {
        Articles::incrementViews($articleId);
        $seen[] = $articleId;
        $_SESSION['_viewed'] = array_slice($seen, -200); // keep the session list bounded
    }
}

$related      = Articles::relatedSmart($articleId, (int) $article['category_id'], 7);
$sideMostRead = Articles::mostRead(6);
$sideVids     = Articles::byType('video', 4);

/* ---- SEO ---- */
$desc      = $article['meta_desc'] ?: ($article['subtitle'] ?: excerpt((string) $article['content'], 30));
$ogImage   = $article['og_image'] ?: ($article['featured_image'] ?: ((string) setting('og_default_image', '') ?: asset('img/og-cover.jpg')));
$published = $article['published_at'] ? date('c', strtotime((string) $article['published_at'])) : null;
$updated   = $article['updated_at'] ? date('c', strtotime((string) $article['updated_at'])) : $published;

$tags = array_values(array_filter(array_map('trim', explode(',', (string) ($article['meta_keywords'] ?? '')))));

$meta = [
    'title'       => ($article['meta_title'] ?: $article['title']) . ' — ' . setting('site_name', 'Blue Tick News'),
    'description' => $desc,
    'keywords'    => (string) ($article['meta_keywords'] ?? ''),
    'canonical'   => $article['canonical_url'] ?: article_url($article['slug']),
    'og_type'     => 'article',
    'og_image'    => $ogImage,
    'article'     => ['published' => $published, 'modified' => $updated, 'section' => $article['category_name'], 'tags' => $tags],
    'active'      => $article['category_slug'],
    'jsonld'      => [
        [
            '@context'      => 'https://schema.org',
            '@type'         => 'NewsArticle',
            'headline'      => $article['title'],
            'description'   => $desc,
            'image'         => [$ogImage],
            'datePublished' => $published,
            'dateModified'  => $updated,
            'author'        => array_filter(['@type' => 'Person', 'name' => $article['author_name'],
                                   'url' => !empty($article['author_username']) ? author_url((string) $article['author_username']) : null]),
            'inLanguage'    => 'en-IN',
            'articleSection' => $article['category_name'],
            'keywords'      => $tags,
            'wordCount'     => text_word_count((string) $article['content']),
            'isAccessibleForFree' => true,
            'publisher'     => [
                '@type' => 'NewsMediaOrganization',
                'name'  => setting('site_name', 'Blue Tick News'),
                'logo'  => ['@type' => 'ImageObject', 'url' => brand_asset_abs('brand_logo', 'img/logo.png')],
            ],
            'mainEntityOfPage' => article_url($article['slug']),
        ],
        [
            '@context'        => 'https://schema.org',
            '@type'           => 'BreadcrumbList',
            'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => base_url() . '/'],
                ['@type' => 'ListItem', 'position' => 2, 'name' => $article['category_name'], 'item' => category_url($article['category_slug'])],
                ['@type' => 'ListItem', 'position' => 3, 'name' => $article['title']],
            ],
        ],
    ],
];

$shareUrl = rawurlencode(article_url($article['slug']));
$shareTxt = rawurlencode((string) $article['title']);

require __DIR__ . '/includes/partials/header.php';
?>
<?php if ($isPreview): ?>
<div class="notice notice--warn notice--bar" role="status">
  Preview &mdash; this article is in <strong><?= e((string) $article['status']) ?></strong> status and is not visible to the public. <a href="<?= e(base_url('admin/article-edit.php?id=' . (int) $article['id'])) ?>">Edit</a>
</div>
<?php endif; ?>
<div class="wrap dyn">
  <div class="dyn-layout">
    <article class="dyn-article">
      <nav class="dyn-breadcrumb" aria-label="Breadcrumb">
        <a href="<?= e(base_url()) ?>">Home</a> &rsaquo;
        <a href="<?= e(category_url($article['category_slug'])) ?>"><?= e($article['category_name']) ?></a>
      </nav>

      <div class="dyn-tags">
        <?php foreach ($articleCategories as $ac): ?>
        <a class="dyn-tag" href="<?= e(category_url((string) $ac['slug'])) ?>"><?= e((string) $ac['name']) ?></a>
        <?php endforeach; ?>
      </div>
      <h1><?= e($article['title']) ?></h1>
      <?php if (!empty($article['subtitle'])): ?><p class="lede"><?= e($article['subtitle']) ?></p><?php endif; ?>

      <?php
        $bylineAuthorUrl = !empty($article['author_username']) ? author_url((string) $article['author_username']) : '';
        // Byline always credits this site, never an external wire/outlet name stored in the article's source field.
        $bylineSource    = (string) setting('site_name', 'Blue Tick News');
        $bylineDate      = fmt_date($article['published_at'] ?: $article['updated_at'], 'F j, Y, H:i');
      ?>
      <div class="dyn-byline">
        <p class="dyn-byline-pub">
          <span class="lbl">Author:</span>
          <?php if ($bylineAuthorUrl !== ''): ?><a class="auth" href="<?= e($bylineAuthorUrl) ?>"><?= e($article['author_name']) ?></a><?php else: ?><span class="auth"><?= e($article['author_name']) ?></span><?php endif; ?><span class="src">, <?= e($bylineSource) ?></span>
        </p>
        <?php if ($bylineDate !== ''): ?>
        <p class="dyn-byline-upd"><span class="lbl">Updated:</span> <span class="date"><?= e($bylineDate) ?> IST</span></p>
        <?php endif; ?>
      </div>

      <?php if (!empty($article['featured_image'])): ?>
      <figure class="dyn-figure">
        <img src="<?= e($article['featured_image']) ?>"<?= img_srcset((string) $article['featured_image'], '(max-width:900px) 100vw, 780px') ?> alt="<?= e($article['title']) ?>" title="<?= e($article['title']) ?>">
        <?php if (!empty($article['image_caption'])): ?><figcaption><?= e($article['image_caption']) ?></figcaption><?php endif; ?>
      </figure>
      <?php endif; ?>

      <?php if (($article['type'] ?? '') === 'video' && !empty($article['video_url'])): ?>
      <p class="dyn-video-link"><a class="btn btn-secondary" target="_blank" rel="noopener" href="<?= e($article['video_url']) ?>"><?= icon('play') ?>Watch video<span class="sr-only"> (opens in a new tab)</span></a></p>
      <?php endif; ?>

      <div class="dyn-article-body">
        <?= App\Html::clean((string) $article['content'], (string) $article['title']) ?>
      </div>

      <?php $tags = array_values(array_filter(array_map('trim', explode(',', (string) ($article['meta_keywords'] ?? ''))))); ?>
      <?php if ($tags !== []): ?>
      <div class="dyn-article-tags">
        <h2 class="dyn-tags-lbl">Tags</h2>
        <?php foreach ($tags as $t): ?><a class="art-tag" href="<?= e(tag_url($t)) ?>">#<?= e($t) ?></a><?php endforeach; ?>
      </div>
      <?php endif; ?>

      <div class="dyn-share">
        <h2 class="dyn-share-lbl">Share this story</h2>
        <?= share_buttons($article) ?>
      </div>

      <?php $auMore = !empty($article['author_username']) ? author_url((string) $article['author_username']) : ''; ?>
      <div class="dyn-author">
        <?php $auAv = !empty($article['author_avatar']) ? '<img loading="lazy" src="' . e((string) $article['author_avatar']) . '" alt="' . e((string) $article['author_name']) . '" title="' . e((string) $article['author_name']) . '">' : e(mb_strtoupper(mb_substr((string) $article['author_name'], 0, 1))); ?>
        <?php if ($auMore !== ''): ?><a class="av" href="<?= e($auMore) ?>"><?= $auAv ?></a>
        <?php else: ?><div class="av"><?= $auAv ?></div><?php endif; ?>
        <div>
          <?php if ($auMore !== ''): ?><a href="<?= e($auMore) ?>"><b><?= e($article['author_name']) ?></b></a>
          <?php else: ?><b><?= e($article['author_name']) ?></b><?php endif; ?>
          <?php if (!empty($article['author_designation'])): ?> &middot; <span class="dyn-author-desig"><?= e($article['author_designation']) ?></span><?php endif; ?>
          <?php if (!empty($article['author_bio'])): ?><p><?= e(excerpt((string) $article['author_bio'], 34)) ?></p><?php endif; ?>
          <?php if ($auMore !== ''): ?><a class="author-more" href="<?= e($auMore) ?>">More by <?= e($article['author_name']) ?><?= icon('arrow-right') ?></a><?php endif; ?>
        </div>
      </div>

      <?php $moreCards = array_slice($related, 0, 3); ?>
      <?php if ($moreCards !== []): ?>
      <section class="bv-related" aria-labelledby="read-also">
        <header class="sec-head"><h2 class="sec-title" id="read-also">Read Also</h2></header>
        <div class="grid3">
          <?php foreach ($moreCards as $a): ?>
          <article class="tile">
            <a class="media-frame" href="<?= e(article_url($a['slug'])) ?>" tabindex="-1" aria-hidden="true"><img loading="lazy" src="<?= e(article_image($a, '480/270')) ?>"<?= img_srcset($a, '(max-width:760px) 100vw, 240px') ?> alt="<?= e($a['title']) ?>" width="480" height="270"></a>
            <h3 class="title-sm"><a href="<?= e(article_url($a['slug'])) ?>"><?= e($a['title']) ?></a></h3>
            <p class="meta"><?= e($a['author_name']) ?> <span aria-hidden="true">·</span> <?= e(time_ago($a['published_at'])) ?></p>
          </article>
          <?php endforeach; ?>
        </div>
      </section>
      <?php endif; ?>

      <?php require __DIR__ . '/includes/partials/comments.php'; ?>

    </article>

    <!-- Sidebar -->
    <aside class="dyn-side-col">
      <?php $relatedSide = array_slice($related, 3, 4); ?>
      <?php if ($relatedSide !== []): ?>
      <div class="dyn-widget">
        <h2 class="widget-title">Related News</h2>
        <ul class="dyn-list">
          <?php foreach ($relatedSide as $a): ?>
          <li><a href="<?= e(article_url($a['slug'])) ?>"><?= e($a['title']) ?></a></li>
          <?php endforeach; ?>
        </ul>
      </div>
      <?php endif; ?>

      <?php if ($sideMostRead !== []): ?>
      <div class="dyn-widget">
        <h2 class="widget-title">Most Read</h2>
        <ol class="dyn-rank">
          <?php foreach ($sideMostRead as $i => $a): ?>
          <li><span class="n"><?= $i + 1 ?></span><a href="<?= e(article_url($a['slug'])) ?>"><?= e($a['title']) ?></a></li>
          <?php endforeach; ?>
        </ol>
      </div>
      <?php endif; ?>

      <?php if ($adHtml = ad_slot('sidebar_300x250', '300x250')): ?>
      <div class="dyn-widget ad-slot">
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
    </aside>
  </div>
</div>
<?php require __DIR__ . '/includes/partials/footer.php';
