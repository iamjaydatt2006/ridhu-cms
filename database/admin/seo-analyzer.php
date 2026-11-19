<?php

declare(strict_types=1);

/** Admin → SEO & Distribution → SEO Analyzer: analyse a URL, a stored article or pasted HTML/Markdown; saved reports, history, comparison, export. */
require __DIR__ . '/includes/guard.php';

use App\Analyzer\Check;
use App\Analyzer\Reports;
use App\Auth;
use App\Database;

Auth::requirePermission('seo');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    csrf_check();
    Reports::delete((int) ($_POST['id'] ?? 0));
    $_SESSION['_admin_flash'] = 'Report deleted.';
    redirect(base_url('admin/seo-analyzer.php?tab=reports'));
}
$report = isset($_GET['report']) ? Reports::find((int) $_GET['report']) : null;
if (isset($_GET['report']) && $report === null) {
    App\ErrorPages::send(404, ['admin' => true, 'message' => 'This report does not exist.']);
}
if ($report !== null && in_array($_GET['export'] ?? '', ['json', 'pdf'], true)) {
    $name = 'seo-report-' . (int) $report['id'] . '-' . date('Ymd', strtotime((string) $report['created_at']));
    header('X-Content-Type-Options: nosniff');
    if ($_GET['export'] === 'json') {
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '.json"');
        echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } else {
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $name . '.pdf"');
        echo Reports::pdf($report);
    }
    exit;
}
$tab = $report !== null ? 'report' : (($_GET['tab'] ?? '') === 'reports' ? 'reports' : 'analyze');
$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);
$canFix = Auth::isAdmin() || Auth::can('publish');

$adminTitle  = $report !== null ? 'SEO report #' . (int) $report['id'] : 'SEO Analyzer';
$adminActive = 'seo-analyzer';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head"><div><h1><?= e($adminTitle) ?></h1><p>On-page SEO and AI readiness checks on real HTML: the published page, a stored article rendered by the SEO engine, or pasted HTML / Markdown. Every check explains what it found, why it matters and how to fix it.</p></div></div>
<nav class="tabs" aria-label="Analyzer sections">
  <a href="seo-analyzer.php"<?= $tab === 'analyze' ? ' class="on" aria-current="page"' : '' ?>><i class="fa-solid fa-magnifying-glass-chart" aria-hidden="true"></i>Analyze</a>
  <a href="seo-analyzer.php?tab=reports"<?= $tab !== 'analyze' ? ' class="on" aria-current="page"' : '' ?>><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i>Saved reports <span class="count"><?= (int) Database::scalar('SELECT COUNT(*) FROM seo_reports') ?></span></a>
</nav>
<?php if ($flash): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>

<?php if ($tab === 'analyze'):
    $articles = Database::select("SELECT id, title, status FROM articles WHERE status <> 'trash' ORDER BY COALESCE(published_at, created_at) DESC, id DESC LIMIT 300");
    $preUrl = is_string($_GET['url'] ?? null) ? (string) $_GET['url'] : '';
    $preArt = (int) ($_GET['article'] ?? 0);
    $preMode = $preArt > 0 ? 'draft' : 'url';
?>
<form class="panel" id="anForm" data-canfix="<?= $canFix ? '1' : '0' ?>" novalidate>
  <div class="panel-body form-stack">
    <fieldset class="an-modes"><legend>What to analyse</legend>
      <?php foreach (['url' => ['Published URL', 'fa-globe'], 'draft' => ['Stored article (draft or published)', 'fa-file-pen'], 'html' => ['Paste HTML', 'fa-code'], 'markdown' => ['Paste Markdown', 'fa-brands fa-markdown']] as $k => [$l, $ic]): ?>
      <label class="an-mode"><input type="radio" name="mode" value="<?= $k ?>"<?= $k === $preMode ? ' checked' : '' ?>><i class="fa-solid <?= $ic === 'fa-brands fa-markdown' ? 'fa-file-lines' : $ic ?>" aria-hidden="true"></i><?= e($l) ?></label>
      <?php endforeach; ?>
    </fieldset>
    <div class="field" data-mode="url"><label for="anUrl">Address</label><input id="anUrl" name="url" type="url" inputmode="url" maxlength="2048" value="<?= e($preUrl) ?>" placeholder="<?= e(rtrim(base_url(), '/')) ?>/article/…" aria-describedby="anUrlH">
      <p class="hint" id="anUrlH">Pages of this site are read from the site itself. Other public sites can be analysed too; private, local and internal network addresses are refused.</p></div>
    <div class="field" data-mode="draft"><label for="anArt">Article</label><select id="anArt" name="article"><option value="">Choose an article…</option><?php foreach ($articles as $a): ?><option value="<?= (int) $a['id'] ?>"<?= $preArt === (int) $a['id'] ? ' selected' : '' ?>><?= e(mb_strimwidth((string) $a['title'], 0, 90, '…')) ?> (<?= e((string) $a['status']) ?>)</option><?php endforeach; ?></select>
      <p class="hint">The saved version is rendered with the SEO engine exactly as it will appear when published. Unsaved changes are analysed live in the editor sidebar.</p></div>
    <div class="field" data-mode="html markdown"><label for="anText">Content</label><textarea id="anText" name="text" rows="10" maxlength="2097152" spellcheck="false" placeholder="Paste HTML or Markdown"></textarea></div>
    <div class="field"><label for="anKw">Target keyword <small>(optional)</small></label><input id="anKw" name="keyword" maxlength="160" placeholder="e.g. Lok Sabha election results"></div>
    <div class="form-actions">
      <button type="submit" class="btn"><i class="fa-solid fa-magnifying-glass-chart" aria-hidden="true"></i>Analyze</button>
      <button type="button" class="btn ghost" id="anSave" hidden><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save report</button>
      <p class="hint" id="anStatus" role="status" aria-live="polite"></p>
    </div>
  </div>
</form>
<div id="anResult" class="an-result" aria-live="off"><div class="empty"><i class="fa-solid fa-magnifying-glass-chart" aria-hidden="true"></i><p>Choose what to analyse and press Analyze.</p></div></div>

<?php elseif ($tab === 'reports'):
    $q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
    $pg = paginate(Reports::page($q, 1, 0)[1], 25, [25, 50, 100]);
    [$rows] = Reports::page($q, $pg['per_page'], $pg['offset']);
?>
<section class="panel">
  <div class="panel-head"><h2 class="panel-title">Saved reports</h2><form method="get" class="filters" role="search"><input type="hidden" name="tab" value="reports"><label class="sr-only" for="rpQ">Search reports</label><input id="rpQ" type="search" name="q" value="<?= e($q) ?>" placeholder="Address or keyword"><button class="btn sm ghost" type="submit">Search</button></form></div>
  <?php if ($rows === []): ?><div class="empty-s">No saved reports yet. Run an analysis and press “Save report”.</div><?php else: ?>
  <div class="tbl-wrap"><table class="tbl-cards" data-nosort><thead><tr><th scope="col">Analysed</th><th scope="col">Page</th><th scope="col">Keyword</th><th scope="col">SEO</th><th scope="col">AI</th><th scope="col">Results</th><th scope="col">Actions</th></tr></thead><tbody>
    <?php foreach ($rows as $r): $cn = json_decode((string) $r['counts'], true) ?: []; ?>
    <tr><td><?= e(fmt_date((string) $r['created_at'], 'j M Y, H:i')) ?><br><small class="hint"><?= e((string) ($r['user_name'] ?? '')) ?> · v<?= e((string) $r['version']) ?></small></td>
      <td class="ls-title"><?= e((string) $r['target']) ?> <span class="pill"><?= e((string) $r['kind']) ?></span></td><td><?= e((string) ($r['keyword'] ?? '—')) ?></td>
      <td><b><?= $r['score'] ?? 'n/a' ?></b></td><td><?= $r['ai_score'] ?? 'n/a' ?></td>
      <td><span class="hint"><?= (int) ($cn['pass'] ?? 0) ?> pass · <?= (int) ($cn['warn'] ?? 0) ?> warn · <?= (int) ($cn['fail'] ?? 0) ?> fail</span></td>
      <td class="actions"><a class="btn sm ghost" href="seo-analyzer.php?report=<?= (int) $r['id'] ?>">Open<span class="sr-only"> report <?= (int) $r['id'] ?></span></a></td></tr>
    <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
</section>
<?= admin_pager_bar($pg, 'seo-analyzer.php', 'reports', [25, 50, 100]) ?>

<?php else:
    $hist = Reports::history($report);
    $cmp = null;
    $prevId = (int) ($_GET['compare'] ?? 0);
    if ($prevId === 0) { foreach ($hist as $h) { if ((int) $h['id'] < (int) $report['id']) { $prevId = (int) $h['id']; break; } } }
    $prev = $prevId > 0 ? Reports::find($prevId) : null;
    if ($prev !== null && $prev['id'] !== $report['id']) { $cmp = Reports::compare($prev, $report); }
    $rerun = $report['kind'] === 'url' ? 'seo-analyzer.php?url=' . rawurlencode((string) $report['target']) : ($report['article_id'] ? 'seo-analyzer.php?article=' . (int) $report['article_id'] : '');
    $stl = ['pass' => ['PASS', 'fa-circle-check', 'st-pass'], 'warn' => ['WARNING', 'fa-triangle-exclamation', 'st-warn'], 'fail' => ['FAIL', 'fa-circle-xmark', 'st-fail'], 'na' => ['NOT APPLICABLE', 'fa-circle-minus', 'st-na']];
    $badge = static fn (string $s): string => '<span class="an-st ' . $stl[$s][2] . '"><i class="fa-solid ' . $stl[$s][1] . '" aria-hidden="true"></i>' . $stl[$s][0] . '</span>';
?>
<section class="panel">
  <div class="panel-head"><h2 class="panel-title"><?= e((string) $report['target']) ?></h2>
    <span class="btn-group">
      <?php if ($rerun !== ''): ?><a class="btn sm" href="<?= e($rerun) ?>"><i class="fa-solid fa-rotate" aria-hidden="true"></i>Re-run</a><?php endif; ?>
      <a class="btn sm ghost" href="seo-analyzer.php?report=<?= (int) $report['id'] ?>&amp;export=pdf"><i class="fa-solid fa-file-pdf" aria-hidden="true"></i>PDF</a>
      <a class="btn sm ghost" href="seo-analyzer.php?report=<?= (int) $report['id'] ?>&amp;export=json"><i class="fa-solid fa-file-code" aria-hidden="true"></i>JSON</a>
      <form method="post" data-confirm="Delete this report?"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $report['id'] ?>"><button class="btn sm danger" type="submit">Delete</button></form>
    </span></div>
  <div class="panel-body">
    <div class="an-overview">
      <?php foreach ([['SEO score', $report['score']], ['AI readiness', $report['ai_score']]] as [$l, $v]): $cls = $v === null ? 'na' : ((int) $v >= 80 ? 'good' : ((int) $v >= 50 ? 'mid' : 'bad')); ?>
      <div class="an-score an-<?= $cls ?>"><span class="an-score-n"><?= $v ?? 'n/a' ?></span><span class="an-score-l"><?= $l ?></span></div>
      <?php endforeach; ?>
      <ul class="an-counts" aria-label="Check results"><?php foreach (['pass', 'warn', 'fail', 'na'] as $s): ?><li><?= $badge($s) ?> <?= (int) ($report['counts'][$s] ?? 0) ?></li><?php endforeach; ?></ul>
      <p class="an-sum"><?= e(fmt_date((string) $report['created_at'], 'j M Y, H:i')) ?> · <?= e((string) ($report['user_name'] ?? '')) ?> · analyzer <?= e((string) $report['version']) ?><?= $report['keyword'] ? ' · keyword “' . e((string) $report['keyword']) . '”' : '' ?></p>
    </div>
    <div class="tbl-wrap"><table data-nosort><thead><tr><th scope="col">Category</th><th scope="col">Weight</th><th scope="col">Score</th><th scope="col">Pass / warn / fail / n/a</th></tr></thead><tbody>
      <?php foreach (Check::CATEGORIES as $k => [$l, $w]): $x = $report['categories'][$k] ?? null; if ($x === null) { continue; } ?>
      <tr><td><?= e($l) ?></td><td><?= $w ?></td><td><?= $x['score'] === null ? 'n/a' : (int) $x['score'] ?></td><td><?= (int) $x['pass'] ?> / <?= (int) $x['warn'] ?> / <?= (int) $x['fail'] ?> / <?= (int) $x['na'] ?></td></tr>
      <?php endforeach; ?>
    </tbody></table></div>
  </div>
</section>
<?php if (count($hist) > 1): ?>
<section class="panel" aria-labelledby="hiH"><div class="panel-head"><h2 class="panel-title" id="hiH">Score history</h2></div>
  <ol class="an-hist"><?php foreach (array_reverse($hist) as $h): ?><li><a href="seo-analyzer.php?report=<?= (int) $h['id'] ?>"<?= (int) $h['id'] === (int) $report['id'] ? ' aria-current="page"' : '' ?>><span class="an-hist-bar" style="height:<?= max(4, (int) ($h['score'] ?? 0)) ?>%"></span><span class="an-hist-v"><?= $h['score'] ?? 'n/a' ?></span><span class="sr-only">, AI <?= $h['ai_score'] ?? 'n/a' ?>, </span><span class="an-hist-d"><?= e(fmt_date((string) $h['created_at'], 'j M')) ?></span></a></li><?php endforeach; ?></ol>
</section>
<?php endif; ?>
<?php if ($cmp !== null): ?>
<section class="panel" aria-labelledby="cmpH"><div class="panel-head"><h2 class="panel-title" id="cmpH">Compared with report #<?= (int) $prev['id'] ?> (<?= e(fmt_date((string) $prev['created_at'], 'j M Y, H:i')) ?>)</h2><span class="hint">Score <?= $cmp['delta'] >= 0 ? '+' : '' ?><?= (int) $cmp['delta'] ?></span></div>
  <div class="panel-body grid2">
    <div><h3 class="an-h3">Fixed or improved (<?= count($cmp['fixed']) ?>)</h3><ul class="an-items"><?php foreach ($cmp['fixed'] as $i): ?><li><?= e($i['title']) ?>: <?= e(strtoupper($i['before'])) ?> → <?= e(strtoupper($i['status'])) ?></li><?php endforeach; ?><?php if (!$cmp['fixed']): ?><li>None.</li><?php endif; ?></ul></div>
    <div><h3 class="an-h3">New or worse (<?= count($cmp['worse']) ?>)</h3><ul class="an-items"><?php foreach ($cmp['worse'] as $i): ?><li><?= e($i['title']) ?>: <?= e(strtoupper($i['before'])) ?> → <?= e(strtoupper($i['status'])) ?></li><?php endforeach; ?><?php if (!$cmp['worse']): ?><li>None.</li><?php endif; ?></ul></div>
  </div>
</section>
<?php endif; ?>
<section class="panel" aria-labelledby="isH"><div class="panel-head"><h2 class="panel-title" id="isH">Checks</h2></div>
  <ul class="an-checks"><?php
    $order = ['fail' => 0, 'warn' => 1, 'pass' => 2, 'na' => 3];
    $issues = $report['issues'];
    usort($issues, static fn ($a, $b) => $order[$a['status']] <=> $order[$b['status']]);
    foreach ($issues as $i): ?>
    <li class="an-check an-<?= e($i['status']) ?>"><details<?= $i['status'] === 'fail' ? ' open' : '' ?>><summary><?= $badge($i['status']) ?><span class="an-ct"><?= e($i['title']) ?></span><span class="hint"><?= e(Check::CATEGORIES[$i['cat']][0] ?? $i['cat']) ?><?= in_array($i['status'], ['fail', 'warn'], true) ? ' · ' . e(ucfirst((string) $i['priority'])) : '' ?></span></summary>
      <div class="an-cb"><p><b>Found:</b> <?= e($i['found']) ?></p><?php if ($i['fix'] !== ''): ?><p><b>How to fix:</b> <?= e($i['fix']) ?></p><?php endif; ?></div></details></li>
  <?php endforeach; ?></ul>
</section>
<?php endif; ?>
<script src="seo-analyzer.js?v=<?= filemtime(__DIR__ . '/seo-analyzer.js') ?>"></script>
<?php require __DIR__ . '/includes/foot.php';
