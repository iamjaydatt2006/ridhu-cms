<?php
/**
 * Editorial side widgets (App\Layout\Widgets::build): Most Read, Trending News, Latest Updates, Popular Articles,
 * Editor's Picks. Only widgets that have stories are passed in, so nothing empty is printed.
 *
 * INPUTS: $widgets (list from Widgets::build), $variant 'home' (homepage rail) | 'dyn' (story and section pages)
 */
declare(strict_types=1);

$variant = ($variant ?? 'dyn') === 'home' ? 'home' : 'dyn';
foreach ($widgets ?? [] as $w):
    $hid = 'sw-' . $variant . '-' . $w['key'];
?>
<section class="<?= $variant === 'home' ? 'widget' : 'dyn-widget' ?>" aria-labelledby="<?= e($hid) ?>">
  <h2 class="widget-title" id="<?= e($hid) ?>"><?= e($w['title']) ?></h2>
<?php if ($w['style'] === 'rank'): ?>
  <ol class="<?= $variant === 'home' ? 'rank-list' : 'dyn-rank' ?>">
<?php foreach ($w['items'] as $i => $a): ?>
    <li><?php if ($variant === 'dyn'): ?><span class="n" aria-hidden="true"><?= $i + 1 ?></span><?php endif; ?><a href="<?= e(article_url((string) $a['slug'])) ?>"><?= e((string) $a['title']) ?></a></li>
<?php endforeach; ?>
  </ol>
<?php else: ?>
  <ul class="<?= $variant === 'home' ? 'timeline' : 'side-latest' ?>">
<?php foreach ($w['items'] as $a): $t = (string) $a['published_at']; ?>
<?php if ($variant === 'home'): ?>
    <li><time datetime="<?= e(date('c', (int) strtotime($t))) ?>"><?= e(time_ago($t)) ?></time><a href="<?= e(article_url((string) $a['slug'])) ?>"><?= e((string) $a['title']) ?></a></li>
<?php else: ?>
    <li><a href="<?= e(article_url((string) $a['slug'])) ?>"><?= e((string) $a['title']) ?></a><time datetime="<?= e(date('c', (int) strtotime($t))) ?>"><?= e(time_ago($t)) ?></time></li>
<?php endif; ?>
<?php endforeach; ?>
  </ul>
<?php endif; ?>
</section>
<?php endforeach;
