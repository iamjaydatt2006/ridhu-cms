<?php
/**
 * Public reader comments (threaded) for the article page.
 *
 * Expects from article.php: $article, $articleId, $cmtCfg, $cmtActor, $cmtPage (null when comments
 * are off), $commentErrors, $commentFieldErrors, $commentOld, $commentFlash.
 * Everything shown comes from the database through App\Comments / App\CommentView.
 */
use App\CommentView;

$cmtUrl = article_url((string) $article['slug']);
if (!$cmtCfg['enabled'] || $cmtPage === null) {
    return;
}
$cmtCtx = ['article' => ['id' => $articleId, 'author_id' => (int) ($article['author_id'] ?? 0), 'slug' => (string) $article['slug']], 'url' => $cmtUrl, 'actor' => $cmtActor];
$cmtTotal = (int) $cmtPage['total'];
$_SESSION['_cmt_t'] ??= time();
$canPost = $cmtActor['staff'] || $cmtCfg['guests'];
$sorts = ['newest' => 'Newest first', 'oldest' => 'Oldest first'] + ($cmtCfg['likes'] ? ['liked' => 'Most liked'] : []);
?>
<section class="comments cm-section" id="comments" aria-labelledby="comments-title"
         data-endpoint="<?= e(base_url('comment-action.php')) ?>" data-csrf="<?= e(csrf_token()) ?>" data-article="<?= (int) $articleId ?>"
         data-sort="<?= e((string) $cmtPage['sort']) ?>" data-next="<?= (int) $cmtPage['next'] ?>" data-more="<?= $cmtPage['more'] ? '1' : '0' ?>">
  <?= CommentView::sprite() ?>
  <h2 class="comments-title" id="comments-title"><?= icon('comment') ?>Comments<span class="cm-total"> (<span id="cm-total-n"><?= number_format($cmtTotal) ?></span>)</span></h2>

  <div class="cm-live visually-hidden" id="cm-live" role="status" aria-live="polite" aria-atomic="true"></div>

  <?php if (!empty($commentFlash)): ?>
    <div class="notice notice--ok comment-note" role="status"><?= e((string) $commentFlash) ?></div>
  <?php endif; ?>
  <?php if (!empty($commentFieldErrors['form'])): ?>
    <div class="notice notice--err comment-note" role="alert"><?= e((string) $commentFieldErrors['form']) ?></div>
  <?php endif; ?>

  <?php if ($canPost): ?>
  <div class="cm-new" id="cm-new">
    <?= CommentView::form($cmtCtx, ['suffix' => '0', 'old' => $commentOld, 'errors' => array_diff_key($commentFieldErrors ?? [], ['form' => 1])]) ?>
  </div>
  <?php else: ?>
  <p class="notice notice--info comment-note">Please <a href="<?= e(base_url('admin/login.php')) ?>">sign in</a> to join the discussion.</p>
  <?php endif; ?>

  <div class="cm-bar"<?= $cmtTotal === 0 ? ' hidden' : '' ?>>
    <form class="cm-sort" method="get" action="<?= e($cmtUrl) ?>#comments">
      <label for="cm-sort">Sort by</label>
      <select id="cm-sort" name="csort" class="input">
        <?php foreach ($sorts as $k => $lbl): ?><option value="<?= e($k) ?>"<?= $cmtPage['sort'] === $k ? ' selected' : '' ?>><?= e($lbl) ?></option><?php endforeach; ?>
      </select>
      <noscript><button class="btn btn-ghost" type="submit">Apply</button></noscript>
    </form>
  </div>

  <div class="cm-list-wrap" id="cm-list-wrap" aria-busy="false">
    <ol class="cm-list" id="cm-list" aria-label="Comments"><?= CommentView::list($cmtPage['nodes'], $cmtCtx) ?></ol>
    <div class="cm-empty" id="cm-empty"<?= $cmtPage['nodes'] !== [] ? ' hidden' : '' ?>>
      <?= icon('comments') ?>
      <p class="cm-empty-t">Be the first to join the conversation.</p>
      <p class="cm-empty-s">Share what you think about this story.</p>
      <?php if ($canPost): ?><button type="button" class="btn" data-act="write"><?= icon('pen') ?>Write a comment</button><?php endif; ?>
    </div>
    <p class="cm-loading" id="cm-loading" hidden><?= icon('spinner') ?>Loading comments&hellip;</p>
    <p class="cm-error" id="cm-error" role="alert" hidden></p>
  </div>
  <div class="cm-pager"<?= $cmtPage['more'] ? '' : ' hidden' ?>>
    <button type="button" class="btn cm-load" id="cm-load" data-act="load"><?= icon('chevron-down') ?>Load more comments</button>
  </div>

  <?php if ($cmtCfg['replies'] && $canPost): ?>
  <template id="cm-reply-tpl"><?= CommentView::form($cmtCtx, ['suffix' => '__P__', 'old' => ['name' => '', 'email' => '', 'body' => '']]) ?></template>
  <?php endif; ?>

  <?php if ($cmtCfg['reports']): ?>
  <dialog class="cm-dialog" id="cm-report-dlg" aria-labelledby="cm-report-title">
    <form method="dialog" id="cm-report-form" novalidate>
      <h3 id="cm-report-title">Report this comment</h3>
      <fieldset class="cm-reasons">
        <legend>Why are you reporting it?</legend>
        <?php foreach (App\Comments::REASONS as $k => $lbl): ?>
        <label class="cm-radio"><input type="radio" name="reason" value="<?= e($k) ?>"> <?= e($lbl) ?></label>
        <?php endforeach; ?>
      </fieldset>
      <div class="field"><label class="field-label" for="cm-report-note">Details (optional)</label>
        <textarea class="input" id="cm-report-note" name="note" rows="3" maxlength="500"></textarea></div>
      <p class="field-err" id="cm-report-err" role="alert" hidden></p>
      <div class="form-actions"><button type="submit" class="btn btn-primary"><?= icon('flag') ?>Send report</button><button type="button" class="btn btn-ghost" data-act="dlg-cancel">Cancel</button></div>
    </form>
  </dialog>
  <?php endif; ?>
  <dialog class="cm-dialog" id="cm-delete-dlg" aria-labelledby="cm-delete-title">
    <form method="dialog" id="cm-delete-form">
      <h3 id="cm-delete-title">Delete your comment?</h3>
      <p>Replies to it stay in the conversation. This cannot be undone.</p>
      <div class="form-actions"><button type="submit" class="btn btn-danger"><?= icon('trash') ?>Delete</button><button type="button" class="btn btn-ghost" data-act="dlg-cancel">Cancel</button></div>
    </form>
  </dialog>
</section>
<script src="<?= e(asset('js/comments.js')) ?>" defer></script>
