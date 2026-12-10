<?php
/**
 * Live blog timeline (inside the article). Expects $article, $articleId, $liveMeta, $liveFeed, $liveOrder,
 * $liveFeedPage/$liveFeedPages. One numbered page of updates is rendered server-side (?page=N); the
 * pager below is a real link list. assets/js/live.js only polls for *new* updates to insert.
 */
use App\LiveBlogs;
use App\LiveView;

$lvCfg     = LiveBlogs::settings();
$lvRefresh = (int) ($liveMeta['refresh_seconds'] ?: $lvCfg['refresh']);
$lvPoll    = $lvCfg['polling'] && in_array($liveMeta['state'], ['live', 'paused', 'upcoming'], true) && ($article['status'] ?? '') === 'published';
$lvBase    = article_url((string) $article['slug']);
$lvPage    = (int) ($liveFeedPage ?? 1);
$lvPages   = max(1, (int) ($liveFeedPages ?? 1));
// The default order is known before any URL is built: it decides which links stay param-free.
$lvDefault = $liveDefaultOrder ?? (($liveMeta['default_order'] ?? '') === 'oldest' ? 'oldest' : 'newest');
// Pager links keep the chosen order and anchor to the timeline; page 1 is the clean URL.
// The comment sort/page (?csort=/?cpage=) ride along, so paging the timeline never loses them.
$lvKeep = [];
if (in_array($_GET['csort'] ?? '', ['newest', 'oldest', 'liked'], true)) { $lvKeep['csort'] = (string) $_GET['csort']; }
if (filter_var($_GET['cpage'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false) { $lvKeep['cpage'] = (int) $_GET['cpage']; }
$lvPageUrl = static function (int $n) use ($lvBase, $liveOrder, $lvDefault, $lvKeep): string {
    $q = $lvKeep;
    if ($liveOrder !== $lvDefault) { $q['order'] = $liveOrder; }
    if ($n > 1) { $q['page'] = $n; }
    return $lvBase . ($q !== [] ? '?' . http_build_query($q) : '') . '#live-updates';
};
$lvRelated = array_values(array_filter(array_map('intval', explode(',', (string) ($liveMeta['related'] ?? '')))));
$lvOrderUrl = static fn (string $o): string => $lvBase . ($o === $lvDefault ? '' : '?order=' . $o) . '#live-updates';
$lvTitle = trim((string) ($liveMeta['title'] ?? '')) ?: 'Live updates';
?>
<section class="lb" id="live-updates" aria-labelledby="lb-h"
         data-endpoint="<?= e(base_url('live-feed.php')) ?>" data-id="<?= (int) $articleId ?>" data-rev="<?= (int) $liveMeta['rev'] ?>"
         data-order="<?= e($liveOrder) ?>" data-refresh="<?= $lvRefresh ?>" data-poll="<?= $lvPoll ? '1' : '0' ?>" data-tz="<?= $lvCfg['time_display'] === 'reader' ? '' : e(date_default_timezone_get()) ?>"
         data-newest-url="<?= e($lvOrderUrl('newest')) ?>">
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
  <?php if ($lvPages > 1): ?>
  <nav class="lb-pager dyn-pager lb-pages" aria-label="Live update pages">
    <?php if ($lvPage > 1): ?><a class="pg-btn pg-step" href="<?= e($lvPageUrl($lvPage - 1)) ?>" aria-label="Previous page" rel="prev"><?= icon('chevron-left') ?><span class="pg-tx">Previous</span></a><?php else: ?><span class="pg-btn pg-step is-disabled" aria-disabled="true"><?= icon('chevron-left') ?><span class="pg-tx">Previous</span></span><?php endif; ?>
    <?php for ($n = 1; $n <= $lvPages; $n++): if ($n === $lvPage): ?><span class="pg-btn pg-num is-current" aria-current="page"><span class="sr-only">Page </span><?= $n ?></span><?php else: ?><a class="pg-btn pg-num" href="<?= e($lvPageUrl($n)) ?>" aria-label="Page <?= $n ?>"><?= $n ?></a><?php endif; endfor; ?>
    <?php if ($lvPage < $lvPages): ?><a class="pg-btn pg-step" href="<?= e($lvPageUrl($lvPage + 1)) ?>" aria-label="Next page" rel="next"><span class="pg-tx">Next</span><?= icon('chevron-right') ?></a><?php else: ?><span class="pg-btn pg-step is-disabled" aria-disabled="true"><span class="pg-tx">Next</span><?= icon('chevron-right') ?></span><?php endif; ?>
  </nav>
  <?php endif; ?>
  <p class="lb-err" id="lb-err" role="alert" hidden></p>

  <?php if ($lvRelated !== []): $lvRel = App\Database::select("SELECT id, title, slug FROM articles WHERE status = 'published' AND id IN (" . implode(',', $lvRelated) . ")"); ?>
  <?php if ($lvRel !== []): ?>
  <aside class="lb-related" aria-labelledby="lb-rel-h"><h2 class="lb-h" id="lb-rel-h">Related coverage</h2>
    <ul><?php foreach ($lvRel as $r): ?><li><a href="<?= e(article_url((string) $r['slug'])) ?>"><?= e((string) $r['title']) ?></a></li><?php endforeach; ?></ul></aside>
  <?php endif; endif; ?>
</section>
<script src="<?= e(asset('js/live.js')) ?>?v=<?= (int) @filemtime(APP_ROOT . '/assets/js/live.js') ?>" defer></script>
