<?php
declare(strict_types=1);

defined('APP_ROOT') || exit;   // a page fragment: only included by admin pages (after includes/guard.php)

/**
 * "Public author profile" fields (reporter-edit.php, profile.php): the address /author/{slug}/ (made from the name
 * while it was not edited by hand, App\Authors::validateSlug on save), and, for administrators, whether the profile
 * is public and whether structured data describes the person in full.
 *
 * @var array $form (author_slug, author_public, author_schema, name) @var bool $apCanSwitch @var string $apNameSel
 */

use App\Authors;

$apSlug = (string) ($form['author_slug'] ?? '');
$apPublic = !empty($form['author_public']);
?>
<fieldset class="ap-public">
  <legend class="f-label-above">Public author profile</legend>
  <input type="hidden" name="author_fields" value="1">
  <p class="hint">Readers see the name, photo, designation, bio, topics, website and social profiles. Email, username and role are never shown.</p>
  <label class="f-label" for="ap-slug">Profile address
    <span class="ap-slug"><span class="ap-slug-pre"><?= e(rtrim(Authors::directoryUrl(), '/')) ?>/</span><input id="ap-slug" name="author_slug" value="<?= e($apSlug) ?>" maxlength="<?= Authors::SLUG_MAX ?>"
      pattern="[a-z0-9]+(-[a-z0-9]+)*" spellcheck="false" autocomplete="off" placeholder="made from the name" data-auto="<?= $apSlug === '' ? '1' : '0' ?>" data-from="<?= e($apNameSel) ?>"
      aria-describedby="ap-slug-h"><span class="ap-slug-pre">/</span></span>
    <span class="hint" id="ap-slug-h">Lowercase letters, numbers and hyphens. Changing it keeps the old address working (it redirects here).</span></label>
  <?php if ($apCanSwitch): ?>
  <label class="check"><input type="checkbox" name="author_public" value="1"<?= $apPublic ? ' checked' : '' ?>> Public profile: listed under Authors, with its own page; bylines link to it</label>
  <label class="check"><input type="checkbox" name="author_schema" value="1"<?= !empty($form['author_schema']) ? ' checked' : '' ?>> Describe this person in structured data (page address, photo, job title, bio, profiles); off: only the name</label>
  <?php else: ?>
  <p class="hint"><?= $apPublic ? 'Your profile is public.' : 'Your profile is not public; an administrator can switch it on.' ?></p>
  <?php endif; ?>
  <?php if ($apPublic && $apSlug !== '' && !empty($form['author_slug_saved'])): ?>
  <p><a href="<?= e(Authors::url($apSlug)) ?>" target="_blank" rel="noopener">View the public profile<span class="sr-only"> (opens in a new tab)</span></a></p>
  <?php endif; ?>
</fieldset>
<script>
/* the address follows the name until someone edits it */
(function () {
  var s = document.getElementById('ap-slug'); if (!s) return;
  var n = document.querySelector(s.getAttribute('data-from'));
  var slug = function (t) { return String(t || '').normalize('NFKD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, <?= Authors::SLUG_MAX ?>); };
  if (n) n.addEventListener('input', function () { if (s.getAttribute('data-auto') === '1') s.value = slug(n.value); });
  s.addEventListener('input', function () { s.setAttribute('data-auto', s.value === '' ? '1' : '0'); s.value = s.value.toLowerCase().replace(/[^a-z0-9-]/g, '-').replace(/--+/g, '-'); });
})();
</script>
