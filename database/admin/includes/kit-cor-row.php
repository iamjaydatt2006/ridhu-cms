<?php
defined('APP_ROOT') || exit;   // a page fragment: only included by admin pages (after includes/guard.php)
/** One row of the corrections & updates editor (article-edit.php). Expects $ci (index or "__I__"), $c (row), $authors. */
$cid = 'cor-' . $ci;
$at = !empty($c['occurred_at']) ? date('Y-m-d\TH:i', (int) strtotime((string) $c['occurred_at'])) : date('Y-m-d\TH:i');
?>
<div class="kit-cor" data-cor-row>
  <input type="hidden" name="ax_cor[<?= $ci ?>][id]" value="<?= (int) ($c['id'] ?? 0) ?>">
  <div class="kit-cor-g">
    <div class="field"><label class="f-label-above" for="<?= $cid ?>-k">Type</label><select id="<?= $cid ?>-k" name="ax_cor[<?= $ci ?>][kind]"><?php foreach (App\ArticleKit\Extras::KINDS as $kk => $kl): ?><option value="<?= $kk ?>"<?= ($c['kind'] ?? '') === $kk ? ' selected' : '' ?>><?= e($kl) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label class="f-label-above" for="<?= $cid ?>-at">Time</label><input id="<?= $cid ?>-at" type="datetime-local" name="ax_cor[<?= $ci ?>][at]" value="<?= e($at) ?>"></div>
    <div class="field"><label class="f-label-above" for="<?= $cid ?>-e">Editor</label><select id="<?= $cid ?>-e" name="ax_cor[<?= $ci ?>][editor]"><?php foreach ($authors as $au): ?><option value="<?= (int) $au['id'] ?>"<?= (int) ($c['editor_id'] ?? 0) === (int) $au['id'] ? ' selected' : '' ?>><?= e((string) $au['name']) ?></option><?php endforeach; ?></select></div>
  </div>
  <div class="field"><label class="f-label-above" for="<?= $cid ?>-t">Title</label><input id="<?= $cid ?>-t" name="ax_cor[<?= $ci ?>][title]" maxlength="200" value="<?= e((string) ($c['title'] ?? '')) ?>" placeholder="e.g. An earlier version gave the wrong date of the hearing"></div>
  <div class="field"><label class="f-label-above" for="<?= $cid ?>-b">Description (optional)</label><textarea id="<?= $cid ?>-b" name="ax_cor[<?= $ci ?>][body]" rows="2" maxlength="2000"><?= e((string) ($c['body'] ?? '')) ?></textarea></div>
  <div class="kit-row"><label class="ep-check"><input type="checkbox" name="ax_cor[<?= $ci ?>][visible]" value="1"<?= !empty($c['is_visible']) ? ' checked' : '' ?>> Visible on the story</label>
    <button type="button" class="btn sm ghost danger" data-cor-remove><i class="fa-solid fa-trash" aria-hidden="true"></i>Remove</button></div>
</div>
