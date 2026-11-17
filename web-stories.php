<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use App\WebStories;

/* Web Stories index — grid of all published stories. Tapping a card opens the
   full-screen viewer at /web-story/{slug}. */
$stories = WebStories::published(60);

$meta = [
    'title'       => 'Web Stories — ' . setting('site_name', 'Blue Tick News'),
    'description' => setting('site_name', 'Blue Tick News') . ' Web Stories — in pictures and quick highlights.',
    'canonical'   => base_url('web-story'),
    'active'      => 'web-stories',
    'jsonld'      => [[
        '@context'   => 'https://schema.org',
        '@type'      => 'CollectionPage',
        'name'       => 'Web Stories',
        'url'        => base_url('web-story'),
        'inLanguage' => 'en',
        'isPartOf'   => ['@type' => 'WebSite', 'url' => base_url() . '/'],
        'publisher'  => ['@type' => 'NewsMediaOrganization', 'name' => setting('site_name', 'Blue Tick News')],
        'mainEntity' => [
            '@type'           => 'ItemList',
            'itemListElement' => array_map(
                static fn (array $s, int $i): array => [
                    '@type'    => 'ListItem',
                    'position' => $i + 1,
                    'url'      => base_url('web-story/' . rawurlencode((string) $s['slug'])),
                    'name'     => (string) $s['title'],
                ],
                array_slice($stories, 0, 30),
                array_keys(array_slice($stories, 0, 30))
            ),
        ],
    ], [
        '@context'        => 'https://schema.org',
        '@type'           => 'BreadcrumbList',
        'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => base_url() . '/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => 'Web Stories', 'item' => base_url('web-story')],
        ],
    ]],
];

require __DIR__ . '/includes/partials/header.php';
?>
<div class="wrap dyn">
  <div class="dyn-head">
    <h1>Web Stories</h1>
    <span class="more"><?= count($stories) ?> Stories</span>
  </div>

  <?php if ($stories === []): ?>
    <div class="dyn-empty"><p>No web stories have been published yet.</p></div>
  <?php else: ?>
  <div class="wsx-grid">
    <?php foreach ($stories as $s): $cover = (string) ($s['cover_image'] ?? ''); $n = count(WebStories::slides($s)); ?>
    <a class="wsx-card" href="<?= e(base_url('web-story/' . rawurlencode((string) $s['slug']))) ?>">
      <span class="wsx-img media-frame"><?php if ($cover !== ''): ?><img loading="lazy" src="<?= e($cover) ?>" alt="<?= e($s['title']) ?>" width="360" height="640"><?php endif; ?></span>
      <span class="wsx-body">
        <span class="wsx-title"><?= e($s['title']) ?></span>
        <span class="wsx-sub"><?= $n ?> Photos<?= !empty($s['sub']) ? ' · ' . e($s['sub']) : '' ?></span>
      </span>
    </a>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

<?php require __DIR__ . '/includes/partials/footer.php';
