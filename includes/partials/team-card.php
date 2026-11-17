<?php
declare(strict_types=1);

/**
 * One team-member card (corporate "leadership" style: photo, name, designation).
 * Used by about-us.php. Expects $m — a `team_members` row.
 *
 * @var array<string,mixed> $m
 */
$tcName  = (string) ($m['name'] ?? '');
$tcDesig = (string) ($m['designation'] ?? '');
$tcPhoto = trim((string) ($m['photo'] ?? ''));
$tcUser  = trim((string) ($m['user_username'] ?? ''));
$tcUrl   = $tcUser !== '' ? author_url($tcUser) : '';
$tcInit  = $tcName !== '' ? e(mb_strtoupper(mb_substr($tcName, 0, 1))) : '?';
?>
<article class="team-card">
  <?php if ($tcUrl !== ''): ?>
  <a class="team-av" href="<?= e($tcUrl) ?>" aria-label="<?= e($tcName) ?>">
    <?php if ($tcPhoto !== ''): ?><img loading="lazy" src="<?= e($tcPhoto) ?>" alt="<?= e($tcName) ?>" title="<?= e($tcName) ?>"><?php else: ?><span><?= $tcInit ?></span><?php endif; ?>
  </a>
  <?php else: ?>
  <span class="team-av">
    <?php if ($tcPhoto !== ''): ?><img loading="lazy" src="<?= e($tcPhoto) ?>" alt="<?= e($tcName) ?>" title="<?= e($tcName) ?>"><?php else: ?><span><?= $tcInit ?></span><?php endif; ?>
  </span>
  <?php endif; ?>

  <h3 class="team-name"><?php if ($tcUrl !== ''): ?><a href="<?= e($tcUrl) ?>"><?= e($tcName) ?></a><?php else: ?><?= e($tcName) ?><?php endif; ?></h3>
  <?php if ($tcDesig !== ''): ?><p class="team-desig"><?= e($tcDesig) ?></p><?php endif; ?>

  <?= team_social_icons($m) ?>
</article>
