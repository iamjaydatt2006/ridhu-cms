<?php
/**
 * Public reader-comments section for the article page.
 *
 * Rendered inside <article> at the #comments anchor. Expects these variables
 * from the including scope (set in article.php): $article, $articleId,
 * $commentErrors, $commentOld, $commentFlash. Submission itself is handled in
 * article.php using the Post/Redirect/Get pattern, so this file only displays.
 */
$comments     = App\Comments::approvedFor($articleId, 100);
$commentCount = App\Comments::countApproved($articleId);
$formAction   = article_url((string) $article['slug']) . '#comments';
?>
<section class="comments" id="comments">
  <h2 class="comments-title">Comments<?= $commentCount > 0 ? ' (' . number_format($commentCount) . ')' : '' ?></h2>

  <?php if (!empty($commentFlash)): ?>
    <div class="notice notice--ok comment-note comment-note--ok" role="status"><?= e((string) $commentFlash) ?></div>
  <?php endif; ?>
  <?php if (!empty($commentErrors)): ?>
    <div class="notice notice--err comment-note comment-note--err" id="cmt-errors" role="alert">
      <?php foreach ($commentErrors as $er): ?><div><?= e((string) $er) ?></div><?php endforeach; ?>
    </div>
  <?php endif; ?>

  <form class="comment-form form" method="post" action="<?= e($formAction) ?>" novalidate>
    <?= csrf_field() ?>
    <?php
      $bad = static fn(bool $isBad): string => ($isBad && !empty($commentErrors)) ? ' aria-invalid="true" aria-describedby="cmt-errors"' : '';
      $oBody = trim((string) ($commentOld['body'] ?? ''));
      $oName = trim((string) ($commentOld['name'] ?? ''));
      $oMail = trim((string) ($commentOld['email'] ?? ''));
      $badBody = $bad($oBody === '');
      $badName = $bad($oName === '');
      $badMail = ($oMail === '' || !filter_var($oMail, FILTER_VALIDATE_EMAIL)) && !empty($commentErrors);
    ?>
    <div class="field">
      <label class="field-label" for="cmt-body">Comment <span class="req" aria-hidden="true">*</span></label>
      <textarea class="input" id="cmt-body" name="body" rows="4" required aria-required="true"<?= $badBody ?>><?= e($commentOld['body'] ?? '') ?></textarea>
    </div>
    <div class="cf-row">
      <div class="field">
        <label class="field-label" for="cmt-name">Name <span class="req" aria-hidden="true">*</span></label>
        <input class="input" id="cmt-name" type="text" name="name" value="<?= e($commentOld['name'] ?? '') ?>" maxlength="120" autocomplete="name" required aria-required="true"<?= $badName ?>>
      </div>
      <div class="field">
        <label class="field-label" for="cmt-email">Email <span class="req" aria-hidden="true">*</span></label>
        <input class="input" id="cmt-email" type="email" name="email" value="<?= e($commentOld['email'] ?? '') ?>" maxlength="160" autocomplete="email" required aria-required="true"<?= $badMail ? ' aria-invalid="true" aria-describedby="cmt-errors cmt-email-help"' : ' aria-describedby="cmt-email-help"' ?>>
        <p class="field-help" id="cmt-email-help">Never published.</p>
      </div>
    </div>
    <!-- honeypot: real users never see or fill this -->
    <div class="hp-field" aria-hidden="true">
      <label>Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label>
    </div>
    <div class="form-actions">
      <button class="btn btn-primary" type="submit" name="comment_submit" value="1">Post comment</button>
      <p class="field-help"><span class="req" aria-hidden="true">*</span> Required. Comments appear after review.</p>
    </div>
  </form>

  <?php if ($comments === []): ?>
    <p class="comment-empty">Be the first to comment on this story.</p>
  <?php else: ?>
    <div class="comment-list">
      <?php foreach ($comments as $c):
          $nm  = trim((string) ($c['guest_name'] ?? '')) ?: 'Guest';
          $ini = mb_strtoupper(mb_substr($nm, 0, 1)) ?: '?';
      ?>
      <div class="comment">
        <div class="avatar" aria-hidden="true"><?= e($ini) ?></div>
        <div>
          <div class="c-name"><?= e($nm) ?></div>
          <time class="c-time" datetime="<?= e(date('c', (int) strtotime((string) $c['created_at']))) ?>"><?= e(time_ago((string) $c['created_at'])) ?></time>
          <p><?= nl2br(e((string) $c['body'])) ?></p>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>
