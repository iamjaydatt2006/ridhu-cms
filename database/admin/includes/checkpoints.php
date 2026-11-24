<?php
declare(strict_types=1);

defined('APP_ROOT') || exit;   // a page fragment: only included by admin pages (after includes/guard.php)

/**
 * Autosave checkpoints of the signed-in person (revisions.php): the list, or one checkpoint compared with the one
 * before it, with "Load into the editor" (collab.js offers it, and the current working copy is kept as a checkpoint).
 *
 * @var array $cpRows
 * @var ?array $cpView
 * @var array $cpSources
 * @var callable $cpLabel
 * @var int $id
 * @var ?string $draftKey
 */

use App\Collab\Merge;

$cpEditor = static fn (int $cpId): string => 'article-edit.php?' . ($id > 0 ? 'id=' . $id : 'draft=' . rawurlencode((string) $draftKey)) . '&checkpoint=' . $cpId;
$cpLink = static fn (int $cpId): string => 'revisions.php?' . ($id > 0 ? 'id=' . $id : 'draft=' . rawurlencode((string) $draftKey)) . '&cp=' . $cpId;
$cpWhen = static fn (string $t): string => date('M j, Y, H:i:s', (int) strtotime($t));
$cpShow = static function ($v): string {
    $v = is_array($v) ? implode(', ', array_filter(array_map('strval', $v), static fn (string $x): bool => $x !== '')) : (string) $v;
    return $v === '' ? '—' : $v;
};

if ($cpView !== null):
    $cp = $cpView['cp'];
    $L = $cpView['prev']['data'] ?? [];
    $R = $cp['data'];
    $keys = array_values(array_unique(array_merge(array_keys($L), array_keys($R))));
    $diff = array_values(array_filter($keys, static fn (string $k): bool => !in_array($k, ['resolved_rev', 'orig_push', 'orig_live', 'content'], true) && $cpShow($L[$k] ?? '') !== $cpShow($R[$k] ?? ''))); ?>
<section class="panel" aria-labelledby="cpH">
  <div class="panel-head"><h2 class="panel-title" id="cpH">Autosaved <?= e($cpWhen((string) $cp['created_at'])) ?></h2></div>
  <div class="panel-body">
    <dl class="as-facts">
      <dt>Saved by</dt><dd>You (private: nobody else sees your autosaved copies)</dd>
      <dt>Why</dt><dd><?= e($cpSources[(string) $cp['source']] ?? (string) $cp['source']) ?></dd>
      <dt>Story text</dt><dd><?= number_format((int) $cp['words']) ?> words</dd>
      <?php if ((int) $cp['base_version'] > 0): ?><dt>Started from</dt><dd>version <?= (int) $cp['base_version'] ?></dd><?php endif; ?>
      <dt>Compared with</dt><dd><?= $cpView['prev'] !== null ? e('the checkpoint of ' . $cpWhen((string) $cpView['prev']['created_at'])) : 'nothing (the first checkpoint)' ?></dd>
    </dl>
    <?php if ($diff === [] && $cpShow($L['content'] ?? '') === $cpShow($R['content'] ?? '')): ?>
    <p class="hint">Nothing differs from the checkpoint before it.</p>
    <?php else: ?>
    <?php if ($diff !== []): ?>
    <h3 class="panel-title" style="margin:var(--sp-4) 0 var(--sp-2)">Changed fields</h3>
    <div class="rv-grid" role="table" aria-label="Changed fields">
      <div class="rv-h" role="columnheader">Field</div><div class="rv-h" role="columnheader">Before</div><div class="rv-h" role="columnheader">This checkpoint</div>
      <?php foreach ($diff as $k): ?>
      <div class="rv-f" role="cell"><?= e($cpLabel($k)) ?></div>
      <div class="rv-val" role="cell"><?= nl2br(e(mb_strimwidth($cpShow($L[$k] ?? ''), 0, 1500, '…')), false) ?></div>
      <div class="rv-val" role="cell"><?= nl2br(e(mb_strimwidth($cpShow($R[$k] ?? ''), 0, 1500, '…')), false) ?></div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if ($cpShow($L['content'] ?? '') !== $cpShow($R['content'] ?? '')): $d = Merge::textDiff((string) ($L['content'] ?? ''), (string) ($R['content'] ?? '')); ?>
    <h3 class="panel-title" style="margin:var(--sp-5) 0 var(--sp-2)">Story text <small class="muted">+<?= number_format($d['added']) ?> / −<?= number_format($d['removed']) ?> words</small></h3>
    <div class="rv-diff"><?= $d['html'] /* escaped text with <ins>/<del> (Merge::textDiff) */ ?></div>
    <?php endif; ?>
    <?php endif; ?>
    <p style="margin-top:var(--sp-5)"><a class="btn" href="<?= e($cpEditor((int) $cp['id'])) ?>"><i class="fa-solid fa-file-import" aria-hidden="true"></i>Load into the editor</a>
      <a class="btn ghost" href="<?= e('revisions.php?' . ($id > 0 ? 'id=' . $id : 'draft=' . rawurlencode((string) $draftKey))) ?>">All checkpoints</a></p>
    <p class="hint">Loading puts this copy in the form; nothing changes on the site until you save. Your current working copy is kept as a checkpoint first.</p>
  </div>
</section>
<?php else: ?>
<section class="panel" aria-labelledby="cpList" style="margin-top:var(--sp-5)">
  <div class="panel-head"><h2 class="panel-title" id="cpList">Your autosaved copies</h2></div>
  <div class="panel-body tbl-wrap">
    <p class="hint">Snapshots of your working copy while you edit (about every few minutes, and before it is discarded or replaced). Only you see them; they never change the story.</p>
    <?php if ($cpRows === []): ?>
    <p class="hint">None yet.</p>
    <?php else: ?>
    <table class="rv-table tbl-cards">
      <thead><tr><th scope="col">When</th><th scope="col">Why</th><th scope="col">Story text</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
      <tbody>
      <?php foreach ($cpRows as $r): ?>
        <tr>
          <td><time datetime="<?= e(date('c', (int) strtotime((string) $r['created_at']))) ?>"><?= e($cpWhen((string) $r['created_at'])) ?></time></td>
          <td><?= e($cpSources[(string) $r['source']] ?? (string) $r['source']) ?></td>
          <td><?= number_format((int) $r['words']) ?> words</td>
          <td><div class="btn-group"><a class="btn ghost sm" href="<?= e($cpLink((int) $r['id'])) ?>">View</a><a class="btn ghost sm" href="<?= e($cpEditor((int) $r['id'])) ?>">Load into the editor</a></div></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
</section>
<?php endif;
