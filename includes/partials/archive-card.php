<?php
declare(strict_types=1);

/**
 * Archive grid card (/article/, category directory latest story, tag pages).
 * Expects $a (Archive::articles() row), $eager (first image in view: no lazy loading),
 * $variant ('' | 'lead' for the featured block).
 *
 * @var array<string,mixed> $a
 * @var bool $eager
 * @var string $variant
 */
$aUrl     = article_url((string) $a['slug']);
$pubTs    = strtotime((string) $a['published_at']) ?: 0;
$modTs    = !empty($a['modified_at']) ? (strtotime((string) $a['modified_at']) ?: 0) : 0;
$updated  = $modTs > $pubTs + 3600;
$dek      = story_dek($a, $variant === 'lead' ? 36 : 22);
?>
<article class="ac<?= $variant !== '' ? ' ac--' . e($variant) : '' ?>" data-key="a<?= (int) $a['id'] ?>">
  <a class="ac-img media-frame" href="<?= e($aUrl) ?>" tabindex="-1" aria-hidden="true">
    <img src="<?= e(article_image($a, '640/360')) ?>"<?= img_srcset($a, $variant === 'lead' ? '(max-width:768px) 100vw, 760px' : '(max-width:576px) 100vw, (max-width:992px) 50vw, 400px') ?> alt="" width="640" height="360"<?= $eager ? ' fetchpriority="high"' : ' loading="lazy"' ?> decoding="async">
  </a>
  <div class="ac-body">
    <p class="ac-kicker">
      <a class="ac-cat" href="<?= e(category_url((string) $a['category_slug'])) ?>"><?= e((string) $a['category_name']) ?></a>
      <?php if ((int) ($a['is_breaking'] ?? 0) === 1): ?><span class="ac-flag ac-flag--breaking">Breaking</span><?php endif; ?>
      <?php if ((int) ($a['is_featured'] ?? 0) === 1 && $variant !== 'lead'): ?><span class="ac-flag">Featured</span><?php endif; ?>
    </p>
    <h<?= $variant === 'lead' ? '2' : '3' ?> class="ac-title"><a href="<?= e($aUrl) ?>"><?= e((string) $a['title']) ?></a></h<?= $variant === 'lead' ? '2' : '3' ?>>
    <?php if ($dek !== ''): ?><p class="ac-dek"><?= e($dek) ?></p><?php endif; ?>
    <p class="ac-meta">
      <?php $acAu = author_url((string) ($a['author_username'] ?? '')); if ($acAu !== ''): ?><a href="<?= e($acAu) ?>"><?= e((string) $a['author_name']) ?></a><?php else: ?><span><?= e((string) $a['author_name']) ?></span><?php endif; ?>
      <span aria-hidden="true">&middot;</span>
      <time datetime="<?= e(date('c', $pubTs)) ?>"><?= e(date('j M Y', $pubTs)) ?></time>
      <?php if ($updated): ?><span aria-hidden="true">&middot;</span><span>Updated <time datetime="<?= e(date('c', $modTs)) ?>"><?= e(date('j M Y', $modTs)) ?></time></span><?php endif; ?>
    </p>
  </div>
</article>
