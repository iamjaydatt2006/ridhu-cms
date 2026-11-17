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
$avatar = (string) ($author['avatar'] ?? '');
$site   = setting('site_name', 'Blue Tick News');

$canonical = author_url($author['username']) . ($page > 1 ? '?page=' . $page : '');
$meta = [
    'title'       => $author['name'] . ' — ' . $desig . ' | ' . $site,
    'description' => !empty($author['bio'])
        ? excerpt((string) $author['bio'], 30)
        : ($author['name'] . ', ' . $desig . ' at ' . $site . '. Read their latest news and reports.'),
    'canonical'   => $canonical,
    'active'      => '',
    'jsonld'      => [[
        '@context'   => 'https://schema.org',
        '@type'      => 'ProfilePage',
        'mainEntity' => [
            '@type'    => 'Person',
            'name'     => $author['name'],
            'jobTitle' => $desig,
            'url'      => author_url($author['username']),
            'image'    => $avatar !== '' ? $avatar : null,
        ],
    ]],
];

require __DIR__ . '/includes/partials/header.php';
?>
<div class="wrap author-page">
  <h2 class="author-label">Author</h2>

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
          <?php if (!empty($author['social_twitter'])): ?><a href="<?= e(safe_http_url((string) $author['social_twitter']) ?: '#') ?>" target="_blank" rel="noopener">𝕏 (Twitter)</a><?php endif; ?>
          <?php if (!empty($author['social_fb'])): ?><a href="<?= e(safe_http_url((string) $author['social_fb']) ?: '#') ?>" target="_blank" rel="noopener">Facebook</a><?php endif; ?>
        </div>
      </div>
    </div>
    <?php if (!empty($author['bio'])): ?><p class="author-card-bio"><?= e($author['bio']) ?></p><?php endif; ?>
  </div>

  <h2 class="author-articles-head">Articles by <?= e($author['name']) ?></h2>

  <?php if ($items === []): ?>
    <div class="dyn-empty"><h2>No articles yet</h2><p><?= e($author['name']) ?> hasn't published any articles yet.</p></div>
  <?php else: ?>
  <div class="author-list">
    <?php foreach ($items as $a): ?>
    <a class="author-row" href="<?= e(article_url($a['slug'])) ?>">
      <span class="author-row-img"><img loading="lazy" src="<?= e(article_image($a, '300/200')) ?>" alt=""></span>
      <span class="author-row-body">
        <h3><?= e($a['title']) ?></h3>
        <?php if (!empty($a['subtitle'])): ?><p><?= e(excerpt((string) $a['subtitle'], 22)) ?></p><?php endif; ?>
        <span class="author-row-meta"><?= e((string) ($a['category_name'] ?? '')) ?><?php if (!empty($a['published_at'])): ?> &middot; <?= e(date('M j, Y', strtotime((string) $a['published_at']))) ?><?php endif; ?></span>
      </span>
    </a>
    <?php endforeach; ?>
  </div>

  <?= pager($page, $pages, static fn (int $p): string => author_url($author['username']) . ($p > 1 ? '?page=' . $p : '')) ?>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/partials/footer.php';
