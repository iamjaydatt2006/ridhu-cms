<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use App\Articles;
use App\Users;

$username = trim((string) ($_GET['author'] ?? ''));
$author   = $username !== '' ? Users::byUsername($username) : null;

if ($author === null) {
    http_response_code(404);
    require __DIR__ . '/404.php';
    exit;
}

$authorId = (int) $author['id'];
$perPage  = max(4, (int) setting('posts_per_page', '12'));
$page     = max(1, (int) ($_GET['page'] ?? 1));
$total    = Articles::countByAuthor($authorId);
$pages    = max(1, (int) ceil($total / $perPage));
$page     = min($page, $pages);
$offset   = ($page - 1) * $perPage;

$items  = Articles::byAuthor($authorId, $perPage, $offset);
$roleLb = ucfirst((string) $author['role']);
$desig  = (string) ($author['designation'] ?: $roleLb);
$avatar = avatar_url((string) ($author['avatar'] ?? ''));   // '' = missing or deleted: the initial is shown
$site   = site_name();

$pageUrl    = static fn (int $p): string => author_url($author['username']) . ($p > 1 ? '?page=' . $p : '');
$renderRows = static function (array $items): void {
    foreach ($items as $a): ?>
    <a class="author-row" href="<?= e(article_url($a['slug'])) ?>">
      <div class="author-row-img"><img loading="lazy" decoding="async" src="<?= e(article_image($a, '300/200')) ?>" width="480" height="270" alt=""></div>
      <div class="author-row-body">
        <h3><?= e($a['title']) ?></h3>
        <?php if (!empty($a['subtitle'])): ?><p><?= e(excerpt((string) $a['subtitle'], 22)) ?></p><?php endif; ?>
        <span class="author-row-meta"><?= e((string) ($a['category_name'] ?? '')) ?><?php if (!empty($a['published_at'])): ?> &middot; <?= e(date('M j, Y', strtotime((string) $a['published_at']))) ?><?php endif; ?></span>
      </div>
    </a>
<?php endforeach;
};
feed_partial($page, $pages, static function () use ($renderRows, $items): void { $renderRows($items); });
$meta = App\Seo::forAuthor($author, array_map(static fn (array $a): string => article_url((string) $a['slug']), $items), $page, $pages, $total);

$feedSection = ['author', (string) $author['username'], (string) $author['name']];   // feed autodiscovery for this section
require __DIR__ . '/includes/partials/header.php';
?>
<div class="wrap author-page">
  <?= breadcrumb_html($meta['breadcrumbs']) ?>
  <p class="author-label">Author</p>

  <div class="author-card">
    <div class="author-card-top">
      <div class="author-av">
        <?php if ($avatar !== ''): ?><img loading="lazy" src="<?= e($avatar) ?>" alt="<?= e($author['name']) ?>" title="<?= e($author['name']) ?>">
        <?php else: ?><span><?= e(mb_strtoupper(mb_substr((string) $author['name'], 0, 1))) ?></span><?php endif; ?>
      </div>
      <div class="author-card-id">
        <h1><?= e($author['name']) ?></h1>
        <?php if ($desig !== '' && $desig !== $author['name']): ?><p class="author-desig"><?= e($desig) ?></p><?php endif; ?>
        <div class="author-meta-row">
          <span><strong><?= (int) $total ?></strong> Articles</span>
          <?php if (!empty($author['social_twitter'])): ?><a href="<?= e(safe_http_url((string) $author['social_twitter']) ?: '#') ?>" target="_blank" rel="noopener me">𝕏 (Twitter)<span class="sr-only"> (opens in a new tab)</span></a><?php endif; ?>
<?php foreach (['social_fb' => 'Facebook', 'social_linkedin' => 'LinkedIn', 'social_instagram' => 'Instagram', 'social_youtube' => 'YouTube', 'website' => 'Website'] as $sk => $sl): $su = safe_http_url((string) ($author[$sk] ?? '')); if ($su === '') { continue; } ?>
          <a href="<?= e($su) ?>" target="_blank" rel="noopener me"><?= $sl ?><span class="sr-only"> (opens in a new tab)</span></a>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <?php if (!empty($author['bio'])): ?><p class="author-card-bio"><?= e($author['bio']) ?></p><?php endif; ?>
    <?php if (trim((string) ($author['expertise'] ?? '')) !== ''): ?><p class="author-card-bio"><strong>Covers:</strong> <?= e(implode(', ', array_filter(array_map('trim', explode(',', (string) $author['expertise']))))) ?></p><?php endif; ?>
  </div>

  <h2 class="author-articles-head">Articles by <?= e($author['name']) ?></h2>

  <?php if ($items === []): ?>
    <div class="dyn-empty"><h2>No articles yet</h2><p><?= e($author['name']) ?> hasn't published any articles yet.</p></div>
  <?php else: ?>
  <div class="author-list" data-feed>
    <?php $renderRows($items); ?>
  </div>

  <?= load_more($page, $pages, $pageUrl) ?>
  <?= pager($page, $pages, $pageUrl) ?>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/partials/footer.php';
