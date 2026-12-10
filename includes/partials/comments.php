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
$cmtPagesN = max(1, (int) ($cmtPages ?? 1));
$cmtPageN  = max(1, min($cmtPageN ?? 1, $cmtPagesN));
// Numbered server pages are the only way through old comments: the pager below is a real link
// list (works without JavaScript, crawlable), built by article.php's $cmtPageUrl.
$_SESSION['_cmt_t'] ??= time();
$cmtClosed = (int) ($article['comments_closed'] ?? 0) === 1;   // closed for this story (All News → Disable Comments)
$canPost = !$cmtClosed && ($cmtActor['staff'] || $cmtCfg['guests']);
$cmtCtx['closed'] = $cmtClosed;
$sorts = ['newest' => 'Newest first', 'oldest' => 'Oldest first'] + ($cmtCfg['likes'] ? ['liked' => 'Most liked'] : []);
?>
<section class="comments cm-section" id="comments" aria-labelledby="comments-title"
         data-endpoint="<?= e(base_url('comment-action.php')) ?>" data-csrf="<?= e(csrf_token()) ?>"
         data-sort="<?= e((string) $cmtPage['sort']) ?>">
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
  <?php elseif ($cmtClosed): ?>
  <p class="notice notice--info comment-note">Comments are closed for this story.</p>
  <?php else: ?>
  <p class="notice notice--info comment-note">Please <a href="<?= e(base_url('admin/login.php')) ?>">sign in</a> to join the discussion.</p>
  <?php endif; ?>

  <div class="cm-bar"<?= $cmtTotal === 0 ? ' hidden' : '' ?>>
    <form class="cm-sort" method="get" action="<?= e($cmtUrl) ?>#comments">
      <?php // The form either carries the timeline's ?page= (no-JS path), or the JS sort handler
            // navigates via history state and preserves the current query itself. ?cpage= is not
            // carried: changing the sort always returns to comment page 1, by design. ?>
      <?php if (filter_var($_GET['page'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false): ?><input type="hidden" name="page" value="<?= (int) $_GET['page'] ?>"><?php endif; ?>
      <?php if (in_array($_GET['order'] ?? '', ['oldest', 'newest'], true)): ?><input type="hidden" name="order" value="<?= e((string) $_GET['order']) ?>"><?php endif; ?>
      <label for="cm-sort">Sort by</label>
      <select id="cm-sort" name="csort" class="input">
        <?php foreach ($sorts as $k => $lbl): ?><option value="<?= e($k) ?>"<?= $cmtPage['sort'] === $k ? ' selected' : '' ?>><?= e($lbl) ?></option><?php endforeach; ?>
      </select>
      <noscript><button class="btn btn-secondary" type="submit">Apply</button></noscript>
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
    <p class="cm-error" id="cm-error" role="alert" hidden></p>
  </div>
  <?php if ($cmtPagesN > 1 && isset($cmtPageUrl)): ?>
  <div class="cm-pager">
    <?= pager($cmtPageN, $cmtPagesN, $cmtPageUrl, 'Comment pages') ?>
  </div>
  <?php endif; ?>

  <?php if ($cmtCfg['replies'] && $canPost): ?>
  <template id="cm-reply-tpl"><?= CommentView::form($cmtCtx, ['suffix' => '__P__', 'old' => ['name' => '', 'email' => '', 'body' => '']]) ?></template>
  <?php endif; ?>

  <?php if ($cmtCfg['reports']): ?>
  <dialog class="cm-dialog" id="cm-report-dlg" data-modal="report-form" aria-labelledby="cm-report-title" aria-describedby="cm-report-desc">
    <div class="cm-dlg-box">
      <div class="cm-dlg-head">
        <h3 class="cm-dlg-title" id="cm-report-title"><?= icon('flag') ?>Report this comment</h3>
        <button type="button" class="cm-dlg-x" data-modal-close aria-label="Close the report dialog"><?= icon('close') ?></button>
      </div>
      <form class="cm-dlg-form" id="cm-report-form" novalidate>
        <p class="cm-dlg-desc" id="cm-report-desc">Tell our moderators what is wrong. The author is not told who reported it.</p>
        <blockquote class="cm-dlg-quote" data-modal-quote hidden></blockquote>
        <fieldset class="cm-reasons" aria-describedby="cm-report-err">
          <legend>Reason <span class="req" aria-hidden="true">*</span><span class="visually-hidden"> (required)</span></legend>
          <?php foreach (App\Comments::REASONS as $k => $lbl): ?>
          <label class="cm-radio"><input type="radio" name="reason" value="<?= e($k) ?>" required> <span><?= e($lbl) ?></span></label>
          <?php endforeach; ?>
        </fieldset>
        <div class="field">
          <label class="field-label" for="cm-report-note">Explanation <span class="cm-opt">(optional)</span></label>
          <textarea class="input" id="cm-report-note" name="note" rows="3" maxlength="<?= App\Comments::REPORT_NOTE_MAX ?>" data-count="cm-report-count" aria-describedby="cm-report-count"></textarea>
          <p class="cm-count" id="cm-report-count"><span class="cm-count-n">0</span> / <?= App\Comments::REPORT_NOTE_MAX ?> characters</p>
        </div>
        <p class="field-err" id="cm-report-err" role="alert"></p>
        <div class="cm-dlg-actions">
          <button type="submit" class="btn btn-primary" data-modal-submit><?= icon('flag') ?><span>Submit report</span></button>
          <button type="button" class="btn btn-secondary" data-modal-close>Cancel</button>
        </div>
      </form>
    </div>
  </dialog>
  <?php endif; ?>
  <dialog class="cm-dialog" id="cm-delete-dlg" data-modal="delete-confirmation" aria-labelledby="cm-delete-title" aria-describedby="cm-delete-desc">
    <div class="cm-dlg-box">
      <div class="cm-dlg-head">
        <h3 class="cm-dlg-title" id="cm-delete-title"><?= icon('trash') ?>Delete your comment?</h3>
        <button type="button" class="cm-dlg-x" data-modal-close aria-label="Close without deleting"><?= icon('close') ?></button>
      </div>
      <form class="cm-dlg-form" id="cm-delete-form" novalidate>
        <p class="cm-dlg-desc" id="cm-delete-desc">Replies to this comment may remain in the conversation. This cannot be undone.</p>
        <blockquote class="cm-dlg-quote" data-modal-quote hidden></blockquote>
        <p class="field-err" id="cm-delete-err" role="alert"></p>
        <div class="cm-dlg-actions">
          <button type="submit" class="btn btn-danger" data-modal-submit><?= icon('trash') ?><span>Delete</span></button>
          <button type="button" class="btn btn-secondary" data-modal-close>Cancel</button>
        </div>
      </form>
    </div>
  </dialog>
</section>
<script src="<?= e(asset('js/comments.js')) ?>" defer></script>
