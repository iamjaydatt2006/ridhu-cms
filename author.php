<?php

declare(strict_types=1);

/**
 * Public author profile /author/{slug}/ (App\Authors): the profile, every published story credited to the person
 * (primary author or a public byline role, App\Collab\Credits), newest first with ?page=N, their web stories, and
 * authors they write with. An old address (renamed profile, or the login name used before profiles had their own
 * address) answers a 301; an unknown or private one a 404.
 */

require __DIR__ . '/includes/bootstrap.php';

use App\Articles;
use App\Authors;

$slug   = strtolower(trim((string) ($_GET['author'] ?? '')));
$author = $slug !== '' ? Authors::bySlug($slug) : null;
App\PageCache::depend($author === null ? 'missing:author' : 'author:' . (int) $author['id']);   // dropped when a story of this author changes

if ($author === null) {
    $to = $slug !== '' ? Authors::redirectFor($slug) : null;
    if ($to !== null) {
        $p = (int) ($_GET['page'] ?? 0);
        header('Location: ' . Authors::url($to) . ($p > 1 ? '?page=' . $p : ''), true, 301);
        exit;
    }
    http_response_code(404);
    require __DIR__ . '/404.php';
    exit;
}

$authorId = (int) $author['id'];
$perPage  = max(4, (int) setting('posts_per_page', '12'));
$total    = (int) $author['stories'];
$pages    = max(1, (int) ceil($total / $perPage));
$base     = Authors::url((string) $author['author_slug']);
$pageUrl  = static fn (int $p): string => $base . ($p > 1 ? '?page=' . $p : '');
$page     = App\Archive::page($pages, $pageUrl);   // ?page=1 → 301, past the end or malformed → 404
$offset   = ($page - 1) * $perPage;

$items   = $total > 0 ? Articles::byAuthor($authorId, $perPage, $offset) : [];
$desig   = trim((string) ($author['designation'] ?? ''));
$avatar  = avatar_url((string) ($author['avatar'] ?? ''));   // '' = missing or deleted: the initial is shown
$topics  = array_values(array_filter(array_map('trim', explode(',', (string) ($author['expertise'] ?? '')))));
$stories = $page === 1 ? Authors::webStories($authorId, 8) : [];
$related = $page === 1 ? Authors::related($authorId, 4) : [];

$renderRows = static function (array $items): void {
    foreach ($items as $a): ?>
    <a class="author-row" href="<?= e(article_url((string) $a['slug'])) ?>">
      <div class="author-row-img"><img loading="lazy" decoding="async" src="<?= e(article_image($a, '300/200')) ?>" width="480" height="270" alt=""></div>
      <div class="author-row-body">
        <h3><?= e((string) $a['title']) ?></h3>
        <?php if (!empty($a['subtitle'])): ?><p><?= e(excerpt((string) $a['subtitle'], 22)) ?></p><?php endif; ?>
        <span class="author-row-meta"><?= e((string) ($a['category_name'] ?? '')) ?><?php if (!empty($a['published_at'])): ?> &middot; <time datetime="<?= e(date('c', (int) strtotime((string) $a['published_at']))) ?>"><?= e(date('M j, Y', (int) strtotime((string) $a['published_at']))) ?></time><?php endif; ?></span>
      </div>
    </a>
<?php endforeach;
};
feed_partial($page, $pages, static function () use ($renderRows, $items): void { $renderRows($items); });
$meta = App\Seo::forAuthor($author, array_map(static fn (array $a): string => article_url((string) $a['slug']), $items), $page, $pages, $total);

$feedSection = ['author', (string) $author['author_slug'], (string) $author['name']];   // feed autodiscovery for this author
require __DIR__ . '/includes/partials/header.php';
?>
<div class="wrap author-page">
  <?= breadcrumb_html($meta['breadcrumbs']) ?>
  <p class="author-label">Author</p>

  <div class="author-card">
    <div class="author-card-top">
      <div class="author-av">
        <?php if ($avatar !== ''): ?><img src="<?= e($avatar) ?>" alt="<?= e((string) $author['name']) ?>" width="160" height="160" decoding="async">
        <?php else: ?><span aria-hidden="true"><?= e(mb_strtoupper(mb_substr((string) $author['name'], 0, 1))) ?></span><?php endif; ?>
      </div>
      <div class="author-card-id">
        <h1><?= e((string) $author['name']) ?></h1>
        <?php if ($desig !== '' && $desig !== $author['name']): ?><p class="author-desig"><?= e($desig) ?></p><?php endif; ?>
        <div class="author-meta-row">
          <span><strong><?= number_format($total) ?></strong> <?= $total === 1 ? 'Article' : 'Articles' ?></span>
          <?php foreach (['social_twitter' => 'X (Twitter)', 'social_fb' => 'Facebook', 'social_linkedin' => 'LinkedIn', 'social_instagram' => 'Instagram', 'social_youtube' => 'YouTube', 'website' => 'Website'] as $sk => $sl): $su = safe_http_url((string) ($author[$sk] ?? '')); if ($su === '') { continue; } ?>
          <a href="<?= e($su) ?>" target="_blank" rel="noopener me"><?= e($sl) ?><span class="sr-only"> (opens in a new tab)</span></a>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <?php if (trim((string) ($author['bio'] ?? '')) !== ''): ?><p class="author-card-bio"><?= nl2br(e((string) $author['bio']), false) ?></p><?php endif; ?>
    <?php if ($topics !== []): ?><p class="author-card-bio"><strong>Covers:</strong> <?= e(implode(', ', $topics)) ?></p><?php endif; ?>
  </div>

  <h2 class="author-articles-head">Articles by <?= e((string) $author['name']) ?><?php if ($pages > 1): ?> <small class="author-page-n">page <?= $page ?> of <?= $pages ?></small><?php endif; ?></h2>

  <?php if ($items === []): ?>
    <div class="dyn-empty"><h2>No articles yet</h2><p><?= e((string) $author['name']) ?> hasn't published any articles yet.</p></div>
  <?php else: ?>
  <div class="author-list" data-feed>
    <?php $renderRows($items); ?>
  </div>

  <?= load_more($page, $pages, $pageUrl) ?>
  <?= pager($page, $pages, $pageUrl) ?>
  <?php endif; ?>

  <?php if ($stories !== []): $stripStories = $stories; $stripTitle = 'Web Stories by ' . $author['name']; $stripId = 'sec-author-stories'; require __DIR__ . '/includes/partials/story-strip.php'; endif; ?>

  <?php if ($related !== []): ?>
  <section class="author-related" aria-labelledby="sec-related-authors">
    <h2 class="author-articles-head" id="sec-related-authors">Writes with</h2>
    <ul class="au-grid au-grid--small">
      <?php foreach ($related as $r): $ra = avatar_url((string) ($r['avatar'] ?? '')); ?>
      <li class="au-card"><a class="au-link" href="<?= e(Authors::url((string) $r['author_slug'])) ?>">
        <span class="au-av"><?php if ($ra !== ''): ?><img src="<?= e($ra) ?>" alt="" width="64" height="64" loading="lazy" decoding="async"><?php else: ?><span aria-hidden="true"><?= e(mb_strtoupper(mb_substr((string) $r['name'], 0, 1))) ?></span><?php endif; ?></span>
        <span class="au-tx"><b class="au-name"><?= e((string) $r['name']) ?></b><?php if (trim((string) $r['designation']) !== ''): ?><span class="au-desig"><?= e((string) $r['designation']) ?></span><?php endif; ?></span>
      </a></li>
      <?php endforeach; ?>
    </ul>
  </section>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/partials/footer.php';
