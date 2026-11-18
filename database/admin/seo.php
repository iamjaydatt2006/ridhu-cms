<?php

declare(strict_types=1);

/**
 * Admin → SEO Management: dashboard, sitemaps, robots.txt, feeds, Google News, canonical
 * settings, indexing controls, validation and search engine tools.
 * Engines: App\Sitemap, App\SitemapStore, App\Feed, App\RobotsTxt, App\SeoValidator.
 */
require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Feed;
use App\RobotsTxt;
use App\Seo;
use App\SeoValidator;
use App\Settings;
use App\Sitemap;
use App\SitemapStore;

Auth::requirePermission('seo');

$tabs = [
    'dashboard'  => ['SEO Dashboard', 'fa-chart-line'],
    'sitemaps'   => ['Sitemaps', 'fa-sitemap'],
    'robots'     => ['Robots.txt', 'fa-robot'],
    'feeds'      => ['RSS & Feeds', 'fa-rss'],
    'news'       => ['Google News', 'fa-newspaper'],
    'canonical'  => ['Canonical', 'fa-link'],
    'indexing'   => ['Indexing', 'fa-filter'],
    'validation' => ['Validation', 'fa-list-check'],
    'tools'      => ['Search engine tools', 'fa-screwdriver-wrench'],
];
$tab     = array_key_exists((string) ($_GET['tab'] ?? ''), $tabs) ? (string) $_GET['tab'] : 'dashboard';
$isAdmin = Auth::isAdmin();
$origin  = Seo::origin();
$isAjax  = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';

/** Settings each form may change: key => [type, default, min, max] */
$settingForms = [
    'feeds'    => ['seo_feed_items' => ['int', '30', 5, 100], 'seo_feed_full' => ['bool', '0'], 'seo_feed_copyright' => ['text', '', 0, 200],
                   'seo_feed_editor' => ['person', ''], 'seo_feed_webmaster' => ['person', '']],
    'news'     => ['seo_sm_news' => ['bool', '1'], 'seo_news_name' => ['text', '', 0, 120]],
    'indexing' => ['seo_sitemap_per_file' => ['int', '10000', 500, 50000], 'seo_sm_tag' => ['bool', '1'], 'seo_sm_author' => ['bool', '1'],
                   'seo_sm_story' => ['bool', '1'], 'seo_sm_image' => ['bool', '1'], 'seo_sm_video' => ['bool', '1']],
];

// robots.txt download (GET)
if (($_GET['download'] ?? '') === 'robots') {
    header('Content-Type: text/plain; charset=UTF-8');
    header('Content-Disposition: attachment; filename="robots.txt"');
    header('Cache-Control: no-store');
    echo RobotsTxt::render();
    exit;
}

/** Expensive actions: at most once per 15 seconds per user and action. */
$throttle = static function (string $key): bool {
    $last = (int) ($_SESSION['_seo_rl'][$key] ?? 0);
    if (time() - $last < 15) {
        return false;
    }
    $_SESSION['_seo_rl'][$key] = time();
    return true;
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    $msg = '';
    $err = '';
    $json = [];
    try {
        switch ($action) {
            case 'regen':
                $sec = (string) ($_POST['section'] ?? '');
                if ($sec !== '' && !isset(Sitemap::SECTIONS[$sec])) {
                    throw new RuntimeException('Unknown sitemap section.');
                }
                if (!$throttle('regen' . $sec)) {
                    throw new RuntimeException('Please wait a few seconds before regenerating again.');
                }
                $t0   = microtime(true);
                $done = Sitemap::regenerate($sec);
                if ($sec === '') {
                    foreach (['rss', 'atom', 'json'] as $fmt) { Feed::file($fmt, Feed::source(), true); }
                }
                $msg = 'Regenerated ' . count($done) . ' file' . (count($done) === 1 ? '' : 's') . ' (' . number_format(array_sum($done)) . (array_sum($done) === 1 ? ' URL' : ' URLs') . ') in ' . round(microtime(true) - $t0, 2) . ' s.';
                break;
            case 'validate':
                if (!$throttle('validate')) {
                    throw new RuntimeException('Please wait a few seconds before validating again.');
                }
                $r   = SeoValidator::run();
                $msg = $r['ok'] ? 'Validation passed: ' . $r['checked'] . ' files, ' . $r['warnings'] . ' warning(s).' : '';
                $err = $r['ok'] ? '' : 'Validation found ' . $r['errors'] . ' error(s). See the Validation tab.';
                break;
            case 'clear':
                SitemapStore::clear();
                $msg = 'Cache cleared. Files are rebuilt on the next request.';
                break;
            case 'settings':
                $form = (string) ($_POST['form'] ?? '');
                if (!isset($settingForms[$form])) {
                    throw new RuntimeException('Unknown form.');
                }
                $pairs = [];
                foreach ($settingForms[$form] as $k => $def) {
                    $v = $_POST[$k] ?? '';
                    switch ($def[0]) {
                        case 'bool':
                            $pairs[$k] = !empty($v) ? '1' : '0';
                            break;
                        case 'int':
                            $n = filter_var($v, FILTER_VALIDATE_INT);
                            if ($n === false || $n < $def[2] || $n > $def[3]) {
                                throw new RuntimeException("Enter a number from {$def[2]} to {$def[3]}.");
                            }
                            $pairs[$k] = (string) $n;
                            break;
                        case 'person':
                            $v = trim((string) $v);
                            if ($v !== '' && (!preg_match('/^(\S+@\S+)(?:\s+\((.+)\))?$/', $v, $m) || !filter_var($m[1], FILTER_VALIDATE_EMAIL))) {
                                throw new RuntimeException('Use an email address, optionally followed by a name in brackets: desk@example.com (News Desk).');
                            }
                            $pairs[$k] = mb_substr($v, 0, 160);
                            break;
                        default:
                            $pairs[$k] = trim(mb_substr((string) preg_replace('/[\x00-\x1F\x7F]/', '', (string) $v), 0, (int) $def[3]));
                    }
                }
                Settings::setMany($pairs);           // marks sitemaps and feeds for regeneration
                $msg = 'Settings saved. Sitemaps and feeds are rebuilt with them.';
                break;
            case 'robots_check':
            case 'robots_save':
                if (!$isAdmin) {
                    throw new RuntimeException('Only administrators can change robots.txt.');
                }
                $text = (string) ($_POST['robots'] ?? '');
                // Keep the line endings the file already uses (browsers send CRLF from a textarea).
                $text = str_contains(RobotsTxt::source(), "\r\n") ? (string) preg_replace("/\r?\n/", "\r\n", $text) : str_replace("\r\n", "\n", $text);
                $res  = RobotsTxt::validate($text);
                if ($action === 'robots_check') {
                    $json = $res + ['preview' => RobotsTxt::render($text)];
                    break;
                }
                if ($res['errors'] !== []) {
                    $_SESSION['_seo_robots_draft'] = $text;
                    throw new RuntimeException('Not saved: ' . implode(' ', $res['errors']));
                }
                if ($res['warnings'] !== [] && empty($_POST['confirm'])) {
                    $_SESSION['_seo_robots_draft'] = $text;
                    throw new RuntimeException('Not saved: review the warnings and tick “I understand the warnings” to save anyway.');
                }
                RobotsTxt::save($text === RobotsTxt::defaultText() ? null : $text, (string) ($_POST['note'] ?? ''));
                $msg = 'robots.txt saved. The previous version is in the history.';
                break;
            case 'robots_reset':
                if (!$isAdmin) {
                    throw new RuntimeException('Only administrators can change robots.txt.');
                }
                RobotsTxt::save(null, 'Reset to the generated default');
                $msg = 'robots.txt reset to the generated default.';
                break;
            case 'robots_restore':
                if (!$isAdmin) {
                    throw new RuntimeException('Only administrators can change robots.txt.');
                }
                $v = RobotsTxt::version((int) ($_POST['id'] ?? 0));
                if ($v === null) {
                    throw new RuntimeException('That version no longer exists.');
                }
                RobotsTxt::save((int) $v['was_custom'] === 1 ? (string) $v['content'] : null, 'Restored version #' . (int) $v['id']);
                $msg = 'Version #' . (int) $v['id'] . ' restored.';
                break;
            default:
                throw new RuntimeException('Unknown action.');
        }
    } catch (Throwable $e) {
        $err = $e->getMessage();
        if (!$e instanceof RuntimeException) {
            error_log('[seo admin] ' . $action . ': ' . $e->getMessage());
            $err = 'The action failed. Details were written to the error log.';
        }
    }
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $err === '', 'message' => $msg, 'error' => $err] + $json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    if ($msg !== '') { $_SESSION['_admin_flash'] = $msg; }
    if ($err !== '') { $_SESSION['_admin_flash_err'] = $err; }
    redirect(base_url('admin/seo.php?tab=' . $tab));
}

$flash    = $_SESSION['_admin_flash'] ?? null;
$flashErr = $_SESSION['_admin_flash_err'] ?? null;
$robotsDraft = $_SESSION['_seo_robots_draft'] ?? null;
unset($_SESSION['_admin_flash'], $_SESSION['_admin_flash_err'], $_SESSION['_seo_robots_draft']);

// ---- data shared by the tabs
$plan     = Sitemap::plan();
$manifest = SitemapStore::manifest();
$lastVal  = SeoValidator::last();
$lastGen  = 0;
foreach ($manifest as $k => $m) {
    if (!str_starts_with($k, 'feed')) { $lastGen = max($lastGen, (int) ($m['generated'] ?? 0)); }
}
$sectionCount = static function (string $s) use ($plan): int {
    return array_sum(array_column(array_filter($plan, static fn (array $f): bool => $f['section'] === $s), 'count'));
};
$newsLive = (int) App\Database::scalar('SELECT COUNT(*) FROM articles a WHERE ' . Sitemap::ELIGIBLE . ' AND a.published_at >= NOW() - INTERVAL ' . Sitemap::NEWS_HOURS . ' HOUR');
$fmtTime  = static fn (int $t): string => $t > 0 ? date('M j, Y, H:i', $t) : 'never';
$copyBtn  = static fn (string $url): string => '<button type="button" class="btn ghost sm" data-copy="' . e($url) . '" title="Copy URL"><i class="fa-solid fa-copy" aria-hidden="true"></i><span class="sr-only">Copy ' . e($url) . '</span></button>';
$feedInfo = static function (string $fmt) use ($manifest): array {
    $m = $manifest['feed-' . $fmt . '-latest.' . ($fmt === 'json' ? 'json' : 'xml')] ?? null;
    return ['items' => (int) ($m['urls'] ?? 0), 'generated' => (int) ($m['generated'] ?? 0)];
};
$issuesFor = static function (string $where) use ($lastVal): array {
    return array_values(array_filter($lastVal['issues'] ?? [], static fn (array $i): bool => $i['where'] === $where));
};

$adminTitle  = $tabs[$tab][0];
$adminActive = 'seo-' . $tab;
require __DIR__ . '/includes/head.php';
$cmV = (string) filemtime(APP_ROOT . '/assets/vendor/codemirror/codemirror.min.js');
?>
<div class="page-head">
  <div><h1><?= e($tabs[$tab][0]) ?></h1><p>Sitemaps, feeds and robots.txt are built from the live database and follow every publish, edit and deletion.</p></div>
  <div class="page-actions">
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="regen"><button class="btn" type="submit"><i class="fa-solid fa-arrows-rotate" aria-hidden="true"></i>Regenerate all</button></form>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="validate"><button class="btn ghost" type="submit"><i class="fa-solid fa-list-check" aria-hidden="true"></i>Validate all</button></form>
  </div>
</div>

<?php if ($flash !== null): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($flashErr !== null): ?><div class="alert alert-danger" role="alert"><?= e((string) $flashErr) ?></div><?php endif; ?>
<?php if (Seo::isLocalHost()): ?>
<div class="alert" role="note"><i class="fa-solid fa-circle-info" aria-hidden="true"></i> You are on a development address (<?= e((string) parse_url($origin, PHP_URL_HOST)) ?>). Sitemaps here use this address and robots.txt blocks everything; on the live domain they use <?= e('https://' . brand('domain', 'your domain')) ?>.</div>
<?php endif; ?>

<nav class="ap-tabs" aria-label="SEO sections">
  <?php foreach ($tabs as $k => [$l, $ic]): ?><a href="seo.php?tab=<?= e($k) ?>"<?= $k === $tab ? ' aria-current="page"' : '' ?>><i class="fa-solid <?= e($ic) ?>" aria-hidden="true"></i><?= e($l) ?></a><?php endforeach; ?>
</nav>

<?php if ($tab === 'dashboard'): ?>
<?php $published = (int) App\Database::scalar("SELECT COUNT(*) FROM articles WHERE status = 'published' AND published_at <= NOW()"); ?>
<div class="stats seo-stats">
  <?php foreach ([
      ['Published articles', number_format($published), 'fa-newspaper'],
      ['URLs in sitemaps', number_format(Sitemap::totalUrls()), 'fa-link'],
      ['Sitemap files', number_format(count($plan)), 'fa-sitemap'],
      ['Category URLs', number_format($sectionCount('category')), 'fa-folder-tree'],
      ['Author URLs', number_format($sectionCount('author')), 'fa-user-pen'],
      ['Static pages', number_format($sectionCount('page')), 'fa-file-lines'],
      ['Google News entries', number_format($newsLive) . ' <small>last 48 h</small>', 'fa-bolt'],
      ['Last generated', e($fmtTime($lastGen)), 'fa-clock'],
      ['Last validation', $lastVal ? ($lastVal['ok'] ? '<span class="pill p-pub">Passed</span>' : '<span class="pill p-rej">' . (int) $lastVal['errors'] . ' errors</span>') . ' <small>' . e(date('M j, H:i', strtotime((string) $lastVal['at']))) . '</small>' : 'not run yet', 'fa-list-check'],
  ] as [$l, $v, $ic]): ?>
  <div class="stat"><span class="stat-ic"><i class="fa-solid <?= $ic ?>" aria-hidden="true"></i></span><div><div class="stat-l"><?= e($l) ?></div><div class="stat-v"><?= $v ?></div></div></div>
  <?php endforeach; ?>
</div>

<div class="grid2">
  <section class="panel">
    <div class="panel-head"><h2 class="panel-title">Feeds</h2></div>
    <div class="panel-body tbl-wrap">
      <table class="tbl-cards" data-nosort>
        <thead><tr><th scope="col">Feed</th><th scope="col">Status</th><th scope="col">Entries</th><th scope="col">Updated</th><th scope="col">Action</th></tr></thead>
        <tbody>
        <?php foreach (['rss' => 'RSS 2.0', 'atom' => 'Atom 1.0', 'json' => 'JSON Feed 1.1'] as $fmt => $fl): $fi = $feedInfo($fmt); $where = basename((string) parse_url(Feed::url($fmt), PHP_URL_PATH)); $iss = $issuesFor($where); ?>
          <tr>
            <td class="cell-main"><b><?= e($fl) ?></b><div class="u-sub"><?= e(Feed::url($fmt)) ?></div></td>
            <td><?= $lastVal === null ? '<span class="pill">Not validated</span>' : (array_filter($iss, static fn ($i) => $i['level'] === 'error') ? '<span class="pill p-rej">Errors</span>' : '<span class="pill p-pub">Valid</span>') ?></td>
            <td><?= $fi['generated'] ? number_format($fi['items']) : '—' ?></td>
            <td class="nowrap"><?= e($fmtTime($fi['generated'])) ?></td>
            <td><div class="row-act"><a href="<?= e(Feed::url($fmt)) ?>" target="_blank" rel="noopener" title="Preview" aria-label="Preview <?= e($fl) ?>"><i class="fa-solid fa-eye" aria-hidden="true"></i></a><?= $copyBtn(Feed::url($fmt)) ?></div></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
  <section class="panel pad">
    <h2 class="panel-title side-title">Quick actions</h2>
    <div class="seo-actions">
      <?php foreach (['post' => 'Regenerate article sitemap', 'news' => 'Regenerate news sitemap', 'image' => 'Regenerate image sitemap'] as $sec => $lbl): ?>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="regen"><input type="hidden" name="section" value="<?= $sec ?>"><button class="btn ghost" type="submit"><i class="fa-solid fa-arrows-rotate" aria-hidden="true"></i><?= e($lbl) ?></button></form>
      <?php endforeach; ?>
      <a class="btn ghost" href="<?= e($origin) ?>/sitemap.xml" target="_blank" rel="noopener"><i class="fa-solid fa-sitemap" aria-hidden="true"></i>Open public sitemap</a>
      <a class="btn ghost" href="<?= e($origin) ?>/sitemap/" target="_blank" rel="noopener"><i class="fa-solid fa-table-list" aria-hidden="true"></i>Preview sitemap (HTML)</a>
      <a class="btn ghost" href="<?= e($origin) ?>/robots.txt" target="_blank" rel="noopener"><i class="fa-solid fa-robot" aria-hidden="true"></i>Open robots.txt</a>
      <a class="btn ghost" href="<?= e(Feed::url('rss')) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-rss" aria-hidden="true"></i>Preview RSS</a>
      <a class="btn ghost" href="<?= e(Feed::url('atom')) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-rss" aria-hidden="true"></i>Preview Atom</a>
      <a class="btn ghost" href="<?= e(Feed::url('json')) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-code" aria-hidden="true"></i>Preview JSON Feed</a>
    </div>
    <p class="hint">Files rebuild by themselves after content changes and every <?= (int) (SitemapStore::MAX_AGE / 3600) ?> hours. Use Regenerate after changing the database outside the admin.</p>
  </section>
</div>

<?php elseif ($tab === 'sitemaps'): ?>
<section class="panel">
  <div class="panel-head"><h2 class="panel-title">Sitemap files</h2>
    <form method="post" data-confirm="Delete all cached sitemap and feed files? They are rebuilt on the next request."><?= csrf_field() ?><input type="hidden" name="action" value="clear"><button class="btn ghost sm" type="submit"><i class="fa-solid fa-broom" aria-hidden="true"></i>Clear cache</button></form></div>
  <div class="panel-body tbl-wrap">
    <table class="tbl-cards" data-nosort>
      <thead><tr><th scope="col">File</th><th scope="col">Contents</th><th scope="col">URLs</th><th scope="col">Size</th><th scope="col">Generated</th><th scope="col">Status</th><th scope="col">Action</th></tr></thead>
      <tbody>
      <?php $rowsOut = array_merge([['name' => 'sitemap.xml', 'section' => 'index', 'count' => count($plan)]], $plan);
      foreach ($rowsOut as $f): $m = $manifest[$f['name']] ?? null; $deps = $f['section'] === 'index' ? ['index'] : Sitemap::SECTIONS[$f['section']][2]; $fresh = SitemapStore::fresh($f['name'], $deps); $url = $origin . '/' . $f['name']; ?>
        <tr>
          <td class="cell-main"><a href="<?= e($url) ?>" target="_blank" rel="noopener"><b><?= e($f['name']) ?></b></a></td>
          <td><?= e($f['section'] === 'index' ? 'Index of all files' : Sitemap::SECTIONS[$f['section']][3]) ?></td>
          <td><?= number_format((int) $f['count']) ?><?= $f['section'] === 'index' ? ' files' : '' ?></td>
          <td class="nowrap"><?= $m ? e(number_format($m['bytes'] / 1024, 1)) . ' KB' : '—' ?></td>
          <td class="nowrap"><?= $m ? e($fmtTime((int) $m['generated'])) . ' <small class="muted">(' . (int) $m['ms'] . ' ms)</small>' : '—' ?></td>
          <td><?= $fresh ? '<span class="pill p-pub">Up to date</span>' : '<span class="pill p-pend">Rebuilds on next request</span>' ?></td>
          <td><div class="row-act">
            <a href="<?= e($url) ?>" target="_blank" rel="noopener" title="Open XML" aria-label="Open <?= e($f['name']) ?>"><i class="fa-solid fa-file-code" aria-hidden="true"></i></a>
            <a href="<?= e($origin . '/sitemap/' . ($f['section'] === 'index' ? '' : '?file=' . rawurlencode($f['name']))) ?>" target="_blank" rel="noopener" title="HTML view" aria-label="HTML view of <?= e($f['name']) ?>"><i class="fa-solid fa-table-list" aria-hidden="true"></i></a>
            <?= $copyBtn($url) ?>
            <?php if ($f['section'] !== 'index'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="regen"><input type="hidden" name="section" value="<?= e($f['section']) ?>"><button type="submit" title="Regenerate" aria-label="Regenerate <?= e($f['name']) ?>"><i class="fa-solid fa-arrows-rotate" aria-hidden="true"></i></button></form><?php endif; ?>
          </div></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<section class="panel pad">
  <h2 class="panel-title side-title">How the files are built</h2>
  <ul class="plain-list">
    <li>Only published, public stories without noindex or a canonical to another site are listed. Drafts, pending, scheduled, rejected and archived stories never appear.</li>
    <li><code>lastmod</code> is the editorial update time. Views, likes and comments do not change it.</li>
    <li>Articles are split every <?= number_format(Sitemap::perFile()) ?> URLs (image sitemap every <?= number_format(Sitemap::perFile('image')) ?>), cut by article id, so a URL is in one file only and older files rarely change. The protocol limit is 50,000 URLs or 50 MB per file.</li>
    <li>Sections without URLs get no file and are left out of the index. Files that are no longer needed are deleted when you regenerate.</li>
    <li>Old addresses (<code>sitemap-pages.xml</code>, <code>sitemap-articles-1.xml</code>…) redirect to the new ones.</li>
  </ul>
</section>

<?php elseif ($tab === 'robots'): ?>
<?php $robotsText = $robotsDraft ?? RobotsTxt::source(); $hist = RobotsTxt::history(); ?>
<div class="ap-grid seo-robots">
  <section class="panel ae-sec">
    <h2 class="panel-title"><i class="fa-solid fa-pen" aria-hidden="true"></i>Editor <?= RobotsTxt::isCustom() ? '<span class="pill">Custom</span>' : '<span class="pill">Generated default</span>' ?></h2>
    <?php if (!$isAdmin): ?><p class="alert" role="note">Only administrators can change robots.txt. You can read it here.</p><?php endif; ?>
    <form method="post" id="robotsForm" novalidate>
      <?= csrf_field() ?>
      <label class="sr-only" for="robotsText">robots.txt</label>
      <textarea id="robotsText" name="robots" rows="18" spellcheck="false"<?= $isAdmin ? '' : ' readonly' ?>><?= e($robotsText) ?></textarea>
      <p class="hint"><code>{{origin}}</code> becomes <?= e($origin) ?> and <code>{{sitemap}}</code> becomes <?= e($origin) ?>/sitemap.xml when the file is served.</p>
      <div id="robotsIssues" class="robots-issues" aria-live="polite"></div>
      <?php if ($isAdmin): ?>
      <div class="field"><label for="robotsNote">Note for the history <small>(optional)</small></label><input id="robotsNote" name="note" maxlength="190" placeholder="Why this change?"></div>
      <label class="check" id="robotsConfirmRow" hidden><input type="checkbox" name="confirm" value="1"> I understand the warnings and want to save anyway</label>
      <div class="ap-actions">
        <button class="btn" type="submit" name="action" value="robots_save"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save</button>
        <button class="btn ghost" type="button" id="robotsCheck"><i class="fa-solid fa-list-check" aria-hidden="true"></i>Validate</button>
        <a class="btn ghost" href="seo.php?tab=robots&amp;download=robots"><i class="fa-solid fa-download" aria-hidden="true"></i>Download</a>
      </div>
      <?php endif; ?>
    </form>
    <?php if ($isAdmin && RobotsTxt::isCustom()): ?>
    <form method="post" class="ap-reset" data-confirm="Replace the custom robots.txt with the generated default? The current version is kept in the history."><?= csrf_field() ?><input type="hidden" name="action" value="robots_reset"><button class="btn ghost sm" type="submit"><i class="fa-solid fa-arrow-rotate-left" aria-hidden="true"></i>Reset to default</button></form>
    <?php endif; ?>
  </section>
  <div class="ap-form">
    <section class="panel ae-sec">
      <h2 class="panel-title"><i class="fa-solid fa-eye" aria-hidden="true"></i>Preview <small>(as served on <?= e((string) parse_url($origin, PHP_URL_HOST)) ?>)</small></h2>
      <pre class="robots-preview" id="robotsPreview"><?= e(RobotsTxt::render($robotsText)) ?></pre>
    </section>
    <section class="panel ae-sec">
      <h2 class="panel-title"><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i>History</h2>
      <?php if ($hist === []): ?><p class="hint">No changes yet.</p><?php else: ?>
      <ol class="robots-hist">
        <?php foreach ($hist as $h): ?>
        <li>
          <div><b>#<?= (int) $h['id'] ?></b> <?= e(date('M j, Y, H:i', strtotime((string) $h['created_at']))) ?> · <?= e((string) ($h['user_name'] ?? 'System')) ?> · <?= (int) $h['was_custom'] ? 'custom' : 'default' ?><?php if (!empty($h['note'])): ?><span class="u-sub"><?= e((string) $h['note']) ?></span><?php endif; ?></div>
          <details><summary>Show version</summary><pre class="robots-preview"><?= e((string) $h['content']) ?></pre></details>
          <?php if ($isAdmin): ?><form method="post" data-confirm="Restore version #<?= (int) $h['id'] ?>? The current version goes into the history."><?= csrf_field() ?><input type="hidden" name="action" value="robots_restore"><input type="hidden" name="id" value="<?= (int) $h['id'] ?>"><button class="btn ghost sm" type="submit"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i>Restore</button></form><?php endif; ?>
        </li>
        <?php endforeach; ?>
      </ol>
      <?php endif; ?>
    </section>
  </div>
</div>
<link rel="stylesheet" href="<?= e(base_url('assets/vendor/codemirror/codemirror.css')) ?>?v=<?= $cmV ?>">
<script src="<?= e(base_url('assets/vendor/codemirror/codemirror.min.js')) ?>?v=<?= $cmV ?>"></script>

<?php elseif ($tab === 'feeds'): ?>
<div class="grid2">
  <section class="panel ae-sec">
    <h2 class="panel-title"><i class="fa-solid fa-sliders" aria-hidden="true"></i>Feed settings</h2>
    <form method="post" class="form-stack">
      <?= csrf_field() ?><input type="hidden" name="action" value="settings"><input type="hidden" name="form" value="feeds">
      <div class="field"><label for="fItems">Stories per feed</label><input id="fItems" type="number" name="seo_feed_items" min="5" max="100" value="<?= e((string) Feed::limit()) ?>"></div>
      <label class="check"><input type="checkbox" name="seo_feed_full" value="1"<?= Feed::fullText() ? ' checked' : '' ?>> Full story text in feeds <small>(off = summary with a link to the story)</small></label>
      <div class="field"><label for="fCopy">Copyright <small>({{year}} and {{site_name}} are filled in)</small></label><input id="fCopy" name="seo_feed_copyright" maxlength="200" value="<?= e((string) setting('seo_feed_copyright', '')) ?>" placeholder="© {{year}} {{site_name}}"></div>
      <div class="row">
        <div class="field"><label for="fEd">Managing editor <small>(RSS)</small></label><input id="fEd" name="seo_feed_editor" maxlength="160" value="<?= e((string) setting('seo_feed_editor', '')) ?>" placeholder="desk@example.com (News Desk)"></div>
        <div class="field"><label for="fWm">Webmaster <small>(RSS)</small></label><input id="fWm" name="seo_feed_webmaster" maxlength="160" value="<?= e((string) setting('seo_feed_webmaster', '')) ?>" placeholder="web@example.com (Web Team)"></div>
      </div>
      <p class="hint">Email addresses entered here are published in the RSS feed. Leave them blank to keep them private.</p>
      <div class="form-actions"><button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save</button></div>
    </form>
  </section>
  <section class="panel ae-sec">
    <h2 class="panel-title"><i class="fa-solid fa-rss" aria-hidden="true"></i>Feed addresses</h2>
    <ul class="url-list">
      <?php foreach ([['RSS 2.0', Feed::url('rss')], ['Atom', Feed::url('atom')], ['JSON Feed', Feed::url('json')]] as [$l, $u]): ?>
      <li><span><b><?= e($l) ?></b><a class="u-sub" href="<?= e($u) ?>" target="_blank" rel="noopener"><?= e($u) ?></a></span><?= $copyBtn($u) ?></li>
      <?php endforeach; ?>
    </ul>
    <p class="hint">Also available: <code>/feed</code>, <code>/rss.xml</code> and <code>/feed/rss.xml</code> (same RSS feed). Every category, author and tag has its own feed:</p>
    <ul class="url-list">
      <?php foreach (array_slice(App\Categories::menu(), 0, 4) as $c): $u = Feed::url('rss', 'category', (string) $c['slug']); ?>
      <li><span><b><?= e((string) $c['name']) ?></b><a class="u-sub" href="<?= e($u) ?>" target="_blank" rel="noopener"><?= e($u) ?></a></span><?= $copyBtn($u) ?></li>
      <?php endforeach; ?>
      <li><span><b>Pattern</b><span class="u-sub"><?= e($origin) ?>/feed/{category|author|tag}/{slug}.xml · .atom · .json</span></span></li>
    </ul>
    <p class="hint">Pages advertise their feeds with <code>&lt;link rel="alternate"&gt;</code>; category, author and tag pages add their own RSS feed.</p>
  </section>
</div>

<?php elseif ($tab === 'news'): ?>
<?php $newsRows = Sitemap::newsRows(); ?>
<div class="grid2">
  <section class="panel ae-sec">
    <h2 class="panel-title"><i class="fa-solid fa-sliders" aria-hidden="true"></i>Google News sitemap</h2>
    <form method="post" class="form-stack">
      <?= csrf_field() ?><input type="hidden" name="action" value="settings"><input type="hidden" name="form" value="news">
      <label class="check"><input type="checkbox" name="seo_sm_news" value="1"<?= Sitemap::enabled('news') ? ' checked' : '' ?>> Publish <code>/news-sitemap.xml</code></label>
      <div class="field"><label for="nName">Publication name</label><input id="nName" name="seo_news_name" maxlength="120" value="<?= e((string) setting('seo_news_name', '')) ?>" placeholder="<?= e(Seo::siteName()) ?>">
        <p class="hint">Must match the name in Google Publisher Center exactly. Blank = the site name.</p></div>
      <dl class="pub-facts"><dt>Language</dt><dd><code><?= e(Seo::lang()) ?></code> (Site Settings → Site language)</dd><dt>Window</dt><dd>stories first published in the last <?= Sitemap::NEWS_HOURS ?> hours</dd><dt>Limit</dt><dd><?= number_format(Sitemap::NEWS_MAX) ?> URLs</dd></dl>
      <div class="form-actions"><button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save</button>
        <a class="btn ghost" href="<?= e($origin) ?>/news-sitemap.xml" target="_blank" rel="noopener"><i class="fa-solid fa-file-code" aria-hidden="true"></i>Open</a><?= $copyBtn($origin . '/news-sitemap.xml') ?></div>
    </form>
    <p class="hint">Publication dates are the original times and never move when a story is edited. When nothing was published in the last 48 hours the newest story is listed, because an empty file does not validate; Google News ignores it.</p>
  </section>
  <section class="panel">
    <div class="panel-head"><h2 class="panel-title">Current entries <small>(<?= number_format($newsLive) ?> in the window)</small></h2></div>
    <div class="panel-body tbl-wrap">
      <table class="tbl-cards" data-nosort>
        <thead><tr><th scope="col">Story</th><th scope="col">Published</th></tr></thead>
        <tbody>
        <?php foreach (array_slice($newsRows, 0, 50) as $n): ?>
          <tr><td class="cell-main"><a href="<?= e(Seo::canonical(article_url((string) $n['slug']))) ?>" target="_blank" rel="noopener"><?= e((string) $n['title']) ?></a></td><td class="nowrap"><?= e(date('M j, H:i', strtotime((string) $n['published_at']))) ?><?= strtotime((string) $n['published_at']) < time() - Sitemap::NEWS_HOURS * 3600 ? ' <span class="pill p-pend">older than 48 h</span>' : '' ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>

<?php elseif ($tab === 'canonical'): ?>
<?php
  $cfgBase = rtrim(base_url(), '/');
  $siteUrl = trim((string) (Settings::raw('site_url') ?? ''));
  $sample  = App\Articles::latest(1)[0] ?? null;
  $checks  = [
      ['Production origin used in sitemaps, feeds and canonicals', $origin, true],
      ['Uses HTTPS', str_starts_with($origin, 'https://') ? 'yes' : 'no', str_starts_with($origin, 'https://') || Seo::isLocalHost()],
      ['Configured base URL (config/config.php)', $cfgBase, true],
      ['Site URL setting (Site Settings)', $siteUrl !== '' ? $siteUrl : 'blank, the config is used', true],
      ['Brand domain (config/brand.php)', brand('domain', '—'), true],
      ['This request', (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? ''), true],
  ];
?>
<section class="panel ae-sec">
  <h2 class="panel-title"><i class="fa-solid fa-link" aria-hidden="true"></i>Canonical URLs</h2>
  <dl class="pub-facts canon-facts">
    <?php foreach ($checks as [$l, $v, $ok]): ?><dt><?= e($l) ?></dt><dd><?= $ok ? '' : '<span class="pill p-rej">Check</span> ' ?><code><?= e((string) $v) ?></code></dd><?php endforeach; ?>
    <?php if ($sample): ?><dt>Example article canonical</dt><dd><code><?= e(Seo::canonical(article_url((string) $sample['slug']))) ?></code></dd><?php endif; ?>
  </dl>
  <ul class="plain-list">
    <li>Every page, sitemap and feed builds its URLs through one function (<code>Seo::canonical()</code>): absolute, production host, no tracking parameters, no fragments.</li>
    <li>On a public domain a development address is never used, even if the config still points at localhost.</li>
    <li>Stories with a canonical to another site (syndicated copies) are left out of sitemaps and feeds; set it per story in the editor's <i>Indexing</i> tab.</li>
    <li>Changed story URLs redirect permanently (301) from the old address; only the current address is listed.</li>
  </ul>
  <p><a class="btn ghost" href="settings.php"><i class="fa-solid fa-gear" aria-hidden="true"></i>Change the site URL in Site Settings</a></p>
</section>

<?php elseif ($tab === 'indexing'): ?>
<?php
  $noindex = App\Database::select("SELECT id, title, status FROM articles WHERE robots = 'noindex' ORDER BY id DESC LIMIT 50");
  $canon   = App\Database::select("SELECT id, title, canonical_url FROM articles WHERE canonical_url IS NOT NULL AND canonical_url <> '' ORDER BY id DESC LIMIT 50");
  $thinTags = (int) App\Database::scalar('SELECT COUNT(*) FROM tags') - $sectionCount('tag');
?>
<div class="grid2">
  <section class="panel ae-sec">
    <h2 class="panel-title"><i class="fa-solid fa-sliders" aria-hidden="true"></i>What the sitemaps include</h2>
    <form method="post" class="form-stack">
      <?= csrf_field() ?><input type="hidden" name="action" value="settings"><input type="hidden" name="form" value="indexing">
      <div class="field"><label for="iPer">URLs per sitemap file</label><input id="iPer" type="number" name="seo_sitemap_per_file" min="500" max="50000" step="500" value="<?= e((string) Sitemap::perFile()) ?>">
        <p class="hint">Protocol limit 50,000. Smaller files are quicker to fetch; the image sitemap uses at most 2,000.</p></div>
      <?php foreach (['tag' => 'Tag pages (with at least ' . App\Seo::TAG_MIN_ARTICLES . ' stories)', 'author' => 'Author pages', 'story' => 'Web stories', 'image' => 'Image sitemap', 'video' => 'Video sitemap (video stories with a YouTube link)'] as $k => $l): ?>
      <label class="check"><input type="checkbox" name="seo_sm_<?= $k ?>" value="1"<?= Sitemap::enabled($k) ? ' checked' : '' ?>> <?= e($l) ?></label>
      <?php endforeach; ?>
      <div class="form-actions"><button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save</button></div>
    </form>
  </section>
  <section class="panel ae-sec">
    <h2 class="panel-title"><i class="fa-solid fa-ban" aria-hidden="true"></i>Left out on purpose</h2>
    <ul class="plain-list">
      <li>Drafts, pending, approved-but-unpublished, scheduled, rejected, archived and deleted stories.</li>
      <li>Admin, login, API, preview, search result and internal pages.</li>
      <li><?= number_format(max(0, $thinTags)) ?> tag page<?= $thinTags === 1 ? '' : 's' ?> with fewer than <?= App\Seo::TAG_MIN_ARTICLES ?> stories (they are <code>noindex</code>).</li>
      <li><?= count($noindex) ?> stor<?= count($noindex) === 1 ? 'y' : 'ies' ?> marked noindex and <?= count($canon) ?> with a canonical to another site (below).</li>
    </ul>
    <?php if ($noindex !== [] || $canon !== []): ?>
    <ul class="url-list">
      <?php foreach ($noindex as $a): ?><li><span><a href="article-edit.php?id=<?= (int) $a['id'] ?>"><?= e((string) $a['title']) ?></a><span class="u-sub">noindex · <?= e((string) $a['status']) ?></span></span></li><?php endforeach; ?>
      <?php foreach ($canon as $a): ?><li><span><a href="article-edit.php?id=<?= (int) $a['id'] ?>"><?= e((string) $a['title']) ?></a><span class="u-sub">canonical: <?= e((string) $a['canonical_url']) ?></span></span></li><?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </section>
</div>

<?php elseif ($tab === 'validation'): ?>
<section class="panel">
  <div class="panel-head"><h2 class="panel-title">Last validation <?= $lastVal ? '<small>(' . e(date('M j, Y, H:i', strtotime((string) $lastVal['at']))) . ', ' . (int) $lastVal['checked'] . ' files)</small>' : '' ?></h2>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="validate"><button class="btn sm" type="submit"><i class="fa-solid fa-play" aria-hidden="true"></i>Run validation</button></form></div>
  <div class="panel-body pad">
    <?php if ($lastVal === null): ?><p>Not run yet. It checks every sitemap file against the sitemaps.org schema and Google's extension rules, plus the RSS, Atom and JSON feeds.</p>
    <?php elseif ($lastVal['issues'] === []): ?><p class="seo-ok"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Everything is valid.</p>
    <?php else: ?>
    <ul class="seo-checks">
      <?php foreach ($lastVal['issues'] as $i): ?><li class="sc-<?= $i['level'] === 'error' ? 'error' : 'warn' ?>"><i class="fa-solid <?= $i['level'] === 'error' ? 'fa-circle-xmark' : 'fa-triangle-exclamation' ?>" aria-hidden="true"></i><span><b><?= e($i['where']) ?></b> — <?= e($i['msg']) ?></span></li><?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <p class="hint">Checks: XML well-formedness and root element, sitemaps.org XSD, absolute production URLs, ISO 8601 dates, duplicates within and across files, index references, 50,000 URL / 50 MB limits, image/video/news rules; RSS channel, items, guids and RFC 822 dates; Atom ids and timestamps; JSON Feed 1.1 fields. Cron runs it daily (<code>tools/cron.php</code>).</p>
  </div>
</section>

<?php elseif ($tab === 'tools'): ?>
<?php $host = (string) parse_url($origin, PHP_URL_HOST); $gscProp = 'sc-domain:' . preg_replace('/^www\./', '', $host); ?>
<div class="grid2">
  <section class="panel ae-sec">
    <h2 class="panel-title"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>Google Search Console</h2>
    <p class="hint">This site has no Search Console API connection, so statuses below come from your own account, not from here.</p>
    <ol class="plain-list">
      <li><b>Submit the sitemap index</b> once: Search Console → Sitemaps → “Add a new sitemap” → <code>sitemap.xml</code>. Google then reads every file listed in it.</li>
      <li><b>Submit the Google News sitemap</b> the same way (<code>news-sitemap.xml</code>) if the site is in Google News / Publisher Center.</li>
      <li><b>Check robots.txt</b> under Settings → robots.txt report.</li>
      <li><b>Inspect a URL</b> with URL Inspection to see the canonical Google chose; it should equal the one in the page.</li>
    </ol>
    <ul class="url-list">
      <?php foreach ([['Sitemap index', $origin . '/sitemap.xml'], ['Google News sitemap', $origin . '/news-sitemap.xml'], ['robots.txt', $origin . '/robots.txt'], ['RSS feed', Feed::url('rss')]] as [$l, $u]): ?>
      <li><span><b><?= e($l) ?></b><span class="u-sub"><?= e($u) ?></span></span><?= $copyBtn($u) ?></li>
      <?php endforeach; ?>
    </ul>
    <p><a class="btn ghost" href="https://search.google.com/search-console/sitemaps?resource_id=<?= rawurlencode($gscProp) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-up-right-from-square" aria-hidden="true"></i>Open Sitemaps report</a>
       <a class="btn ghost" href="https://search.google.com/search-console/settings/robots-txt?resource_id=<?= rawurlencode($gscProp) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-up-right-from-square" aria-hidden="true"></i>robots.txt report</a></p>
  </section>
  <section class="panel ae-sec">
    <h2 class="panel-title"><i class="fa-solid fa-bolt" aria-hidden="true"></i>Other engines and pings</h2>
    <ul class="plain-list">
      <li><b>Bing Webmaster Tools</b>: add <code>sitemap.xml</code> under Sitemaps. Verification code: Site Settings → Tracking.</li>
      <li><b>IndexNow</b> (Bing, Yandex, Seznam, Naver): <?= setting('indexnow_enabled', '0') === '1' ? '<span class="pill p-pub">on</span> — new and updated stories are submitted automatically.' : '<span class="pill">off</span> — turn it on in Site Settings → Tracking.' ?></li>
      <li>Google no longer accepts sitemap “ping” URLs; it rereads submitted sitemaps by itself, using <code>lastmod</code>.</li>
    </ul>
    <p><a class="btn ghost" href="https://www.bing.com/webmasters/sitemaps" target="_blank" rel="noopener"><i class="fa-solid fa-up-right-from-square" aria-hidden="true"></i>Bing sitemaps</a>
       <a class="btn ghost" href="settings.php"><i class="fa-solid fa-gear" aria-hidden="true"></i>Verification codes</a></p>
  </section>
</div>
<?php endif; ?>

<script src="seo.js?v=<?= filemtime(__DIR__ . '/seo.js') ?>"></script>
<?php require __DIR__ . '/includes/foot.php';
