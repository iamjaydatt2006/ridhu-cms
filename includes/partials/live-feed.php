<?php
/**
 * Live blog timeline (inside the article). Expects $article, $articleId, $liveMeta, $liveFeed, $liveOrder.
 * The first page is rendered here; assets/js/live.js asks live-feed.php for changes.
 */
use App\LiveBlogs;
use App\LiveView;

$lvCfg     = LiveBlogs::settings();
$lvRefresh = (int) ($liveMeta['refresh_seconds'] ?: $lvCfg['refresh']);
$lvPoll    = $lvCfg['polling'] && in_array($liveMeta['state'], ['live', 'paused', 'upcoming'], true) && ($article['status'] ?? '') === 'published';
$lvBase    = article_url((string) $article['slug']);
$lvRelated = array_values(array_filter(array_map('intval', explode(',', (string) ($liveMeta['related'] ?? '')))));
?>
<?php
$lvDefault = $liveDefaultOrder ?? (($liveMeta['default_order'] ?? '') === 'oldest' ? 'oldest' : 'newest');
$lvOrderUrl = static fn (string $o): string => $lvBase . ($o === $lvDefault ? '' : '?order=' . $o) . '#live-updates';
$lvTitle = trim((string) ($liveMeta['title'] ?? '')) ?: 'Live updates';
?>
<section class="lb" id="live-updates" aria-labelledby="lb-h"
         data-endpoint="<?= e(base_url('live-feed.php')) ?>" data-id="<?= (int) $articleId ?>" data-rev="<?= (int) $liveMeta['rev'] ?>"
         data-order="<?= e($liveOrder) ?>" data-refresh="<?= $lvRefresh ?>" data-poll="<?= $lvPoll ? '1' : '0' ?>" data-tz="<?= $lvCfg['time_display'] === 'reader' ? '' : e(date_default_timezone_get()) ?>"
         data-newest-url="<?= e($lvOrderUrl('newest')) ?>"
         data-offset="<?= (int) ($liveOffset ?? 0) + count($liveFeed['items']) ?>" data-more="<?= $liveFeed['more'] ? '1' : '0' ?>">
  <div class="lb-head">
    <h2 class="lb-h" id="lb-h"><?= e($lvTitle) ?> <span class="lb-count">(<span id="lb-total"><?= number_format((int) $liveFeed['total']) ?></span><span class="visually-hidden"> updates</span>)</span></h2>
    <nav class="lb-order" aria-label="Order of updates">
      <a href="<?= e($lvOrderUrl('newest')) ?>" rel="nofollow"<?= $liveOrder === 'newest' ? ' aria-current="true"' : '' ?>>Newest first</a>
      <a href="<?= e($lvOrderUrl('oldest')) ?>" rel="nofollow"<?= $liveOrder === 'oldest' ? ' aria-current="true"' : '' ?>>Oldest first</a>
    </nav>
  </div>
  <?php if (trim((string) ($liveMeta['description'] ?? '')) !== ''): ?><p class="lb-desc"><?= e((string) $liveMeta['description']) ?></p><?php endif; ?>
  <div class="lb-tools" id="lb-tools" role="toolbar" aria-label="Live updates tools" hidden>
    <button type="button" class="lb-tool" id="lb-jump"><?= icon('arrow-up') ?>Jump to latest</button>
    <button type="button" class="lb-tool" id="lb-refresh"<?= $lvPoll ? '' : ' hidden' ?>><?= icon('rotate') ?>Refresh</button>
    <button type="button" class="lb-tool" id="lb-collapse" aria-pressed="false" aria-controls="lb-feed"><?= icon('chevron-up') ?><span>Headlines only</span></button>
  </div>
  <?php if ($liveMeta['state'] === 'ended'): ?>
  <p class="notice notice--ok lb-ended" role="note">Coverage ended<?= !empty($liveMeta['coverage_end']) ? ' at ' . e(date('g:i A T, j M Y', (int) strtotime((string) $liveMeta['coverage_end']))) : '' ?>. No new updates will be added.</p>
  <?php elseif ($liveMeta['state'] === 'upcoming' && !empty($liveMeta['coverage_start'])): ?>
  <p class="notice lb-ended" role="note">Coverage starts <?= e(date('j M Y, g:i A T', (int) strtotime((string) $liveMeta['coverage_start']))) ?>.</p>
  <?php endif; ?>

  <div class="lb-new" id="lb-new" hidden>
    <button type="button" class="btn btn-primary lb-new-btn" id="lb-new-btn"><?= icon('arrow-up') ?><span id="lb-new-t">New updates available</span></button>
  </div>
  <p class="visually-hidden" id="lb-live" role="status" aria-live="polite"></p>

  <?php if ($liveFeed['pinned'] !== []): ?>
  <div class="lb-pinned" id="lb-pinned" aria-label="Pinned updates" role="region">
    <?php foreach ($liveFeed['pinned'] as $u) { echo LiveView::update($u); } ?>
  </div>
  <?php else: ?><div class="lb-pinned" id="lb-pinned" aria-label="Pinned updates" role="region" hidden></div><?php endif; ?>

  <div class="lb-feed" id="lb-feed" aria-busy="false">
    <?php foreach ($liveFeed['items'] as $u) { echo LiveView::update($u); } ?>
  </div>
  <?php if ((int) $liveFeed['total'] === 0): ?><p class="lb-empty" id="lb-empty">No updates yet. This page refreshes on its own when the first one is published.</p><?php endif; ?>
  <div class="lb-pager"<?= $liveFeed['more'] ? '' : ' hidden' ?>>
    <a class="btn btn-secondary" id="lb-more" href="<?= e($lvBase . '?order=' . $liveOrder . '&offset=' . ((int) ($liveOffset ?? 0) + count($liveFeed['items']))) ?>#live-updates"><?= icon('chevron-down') ?><?= $liveOrder === 'oldest' ? 'Load later updates' : 'Load earlier updates' ?></a>
  </div>
  <p class="lb-err" id="lb-err" role="alert" hidden></p>

  <?php if ($lvRelated !== []): $lvRel = App\Database::select("SELECT id, title, slug FROM articles WHERE status = 'published' AND id IN (" . implode(',', $lvRelated) . ")"); ?>
  <?php if ($lvRel !== []): ?>
  <aside class="lb-related" aria-labelledby="lb-rel-h"><h2 class="lb-h" id="lb-rel-h">Related coverage</h2>
    <ul><?php foreach ($lvRel as $r): ?><li><a href="<?= e(article_url((string) $r['slug'])) ?>"><?= e((string) $r['title']) ?></a></li><?php endforeach; ?></ul></aside>
  <?php endif; endif; ?>
</section>
<script src="<?= e(asset('js/live.js')) ?>?v=<?= (int) @filemtime(APP_ROOT . '/assets/js/live.js') ?>" defer></script>
