<?php
/**
 * A row of Web Story posters. With JavaScript a click opens the story in the official amp-story-player
 * (assets/js/story-player.js); without it the poster is a normal link to the story's own AMP page.
 * Expects $stripStories (rows from App\WebStories), $stripTitle, $stripId, optional $stripMore (url, label).
 */
use App\WebStories;

if (empty($stripStories)) {
    return;
}
static $stripScript = false;
$stripId = $stripId ?? 'sec-web-stories';
?>
<section class="hm-sec vstories ws-strip" aria-labelledby="<?= e($stripId) ?>">
  <header class="sec-head">
    <h2 class="sec-title" id="<?= e($stripId) ?>"><a href="<?= e(base_url('web-stories/')) ?>"><?= e($stripTitle ?? 'Web Stories') ?><?= icon('chevron-right') ?></a></h2>
  </header>
  <div class="vs-rail">
<?php foreach ($stripStories as $s): $img = WebStories::cardImage($s); $u = WebStories::storyUrl((string) $s['slug']); ?>
    <a class="vs-card" href="<?= e($u) ?>" data-story="<?= e($u) ?>" data-story-title="<?= e((string) $s['title']) ?>">
      <span class="vs-img media-frame"><?php if ($img !== ''): ?><img loading="lazy" src="<?= e($img) ?>" alt="<?= e((string) $s['title']) ?>" width="360" height="640"><?php endif; ?></span>
      <span class="vs-title"><?= e((string) $s['title']) ?></span>
      <span class="vs-meta"><?php if (!empty($s['category_name'])): ?><span class="vs-cat"><?= e((string) $s['category_name']) ?></span> · <?php endif; ?><?= e(App\Seo::siteName()) ?><?php if (!empty($s['published_at'])): ?> · <time datetime="<?= e(date('c', (int) strtotime((string) $s['published_at']))) ?>"><?= e(fmt_date((string) $s['published_at'], 'M j')) ?></time><?php endif; ?></span>
      <?php if (($s['live_mode'] ?? 'off') === 'live'): ?><span class="vs-live">Live</span><?php endif; ?>
    </a>
<?php endforeach; ?>
  </div>
</section>
<?php if (!$stripScript): $stripScript = true; ?>
<script src="<?= e(asset('js/story-player.js')) ?>?v=<?= (int) @filemtime(APP_ROOT . '/assets/js/story-player.js') ?>" defer></script>
<?php endif;
