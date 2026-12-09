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
    'dashboard'  => ['SEO Overview', 'fa-chart-line'],
    'sitemaps'   => ['Sitemap Manager', 'fa-sitemap'],
    'robots'     => ['Robots.txt Manager', 'fa-robot'],
    'feeds'      => ['RSS & Atom Feeds', 'fa-rss'],
    'news'       => ['Google News Sitemap', 'fa-newspaper'],
    'images'     => ['Image Sitemap', 'fa-images'],
    'canonical'  => ['Canonical URL Settings', 'fa-link'],
    'indexing'   => ['Indexing Controls', 'fa-filter'],
    'validation' => ['SEO Validation', 'fa-list-check'],
    'logs'       => ['SEO Activity Logs', 'fa-clock-rotate-left'],
    'tools'      => ['Search engine tools', 'fa-screwdriver-wrench'],
];
$tab     = array_key_exists((string) ($_GET['tab'] ?? ''), $tabs) ? (string) $_GET['tab'] : 'dashboard';
$isAdmin = Auth::isAdmin();
$origin  = Seo::origin();
$isAjax  = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';

/** Settings each form may change: key => [type, default, min, max] */
$settingForms = [
    'canonical' => ['site_url' => ['url', ''], 'seo_host_pref' => ['enum', 'asis', ['asis', 'www', 'bare']], 'seo_force_https' => ['bool', '1'],
                    'seo_redirect_host' => ['bool', '0'], 'seo_publisher_name' => ['text', '', 0, 120], 'seo_org_type' => ['enum', '', ['', 'Organization', 'NewsMediaOrganization']], 'seo_publisher_logo' => ['image', ''],
                    'site_lang' => ['lang', 'en']],
    'sitemaps' => ['seo_sitemap_per_file' => ['int', '10000', 500, 50000], 'seo_regen_hours' => ['int', '6', 1, 48]],
    'images'   => ['seo_sm_image' => ['bool', '1']],
    'feeds'    => ['seo_feed_items' => ['int', '30', 5, 100], 'seo_feed_full' => ['bool', '0'], 'seo_feed_copyright' => ['text', '', 0, 200],
                   'seo_feed_editor' => ['person', ''], 'seo_feed_webmaster' => ['person', '']],
    'news'     => ['seo_sm_news' => ['bool', '1'], 'seo_news_name' => ['text', '', 0, 120]],
    'indexing' => ['seo_index_tag_min' => ['int', '2', 1, 50], 'seo_index_category_min' => ['int', '3', 0, 50], 'seo_index_authors' => ['bool', '1'], 'seo_index_stories' => ['bool', '1'],
                   'seo_sm_author' => ['bool', '1'], 'seo_sm_story' => ['bool', '1'], 'seo_sm_video' => ['bool', '1']],
];

// Download a sitemap file (GET; same file the crawlers get).
if (isset($_GET['download_sitemap'])) {
    $name = strtolower((string) $_GET['download_sitemap']);
    $path = ($name === 'sitemap.xml' || Sitemap::find($name) !== null) && preg_match('/^[a-z0-9-]{1,60}\.xml$/', $name) ? Sitemap::file($name) : null;
    if ($path === null) {
        http_response_code(404);
        exit('Sitemap not found');
    }
    header('Content-Type: application/xml; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Cache-Control: no-store');
    readfile($path);
    exit;
}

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
                App\SeoLog::add('success', 'regenerate', 'Manual regeneration of ' . ($sec === '' ? 'all sitemaps and feeds' : Sitemap::SECTIONS[$sec][0] . ' sitemap') . ': ' . count($done) . ' files', ['files' => array_keys($done)]);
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
            case 'diagnose':
                if (!$throttle('diagnose')) {
                    throw new RuntimeException('Please wait a few seconds before running the diagnostics again.');
                }
                $d = App\SitemapDiagnostics::run();
                $bad = array_filter($d['checks'], static fn (array $c): bool => $c[0] === 'fail');
                $msg = $bad === [] ? 'Sitemap diagnostics: no problems found (' . count($d['checks']) . ' checks).' : '';
                $err = $bad === [] ? '' : 'Sitemap diagnostics: ' . count($bad) . ' problem(s) found. See Diagnostics below.';
                App\SeoLog::add($bad === [] ? 'success' : 'warning', 'sitemap', 'Diagnostics: ' . count($bad) . ' problem(s)', ['failed' => array_keys($bad)]);
                break;
            case 'static':
                if (!$isAdmin) {
                    throw new RuntimeException('Only administrators can change this.');
                }
                $on = ($_POST['to'] ?? '') === '1';
                if ($on || ($_POST['to'] ?? '') === 'sync') {
                    App\Settings::set(App\SitemapStatic::SETTING, '1');
                    $st = App\SitemapStatic::sync();
                    $msg = $st['errors'] === [] ? 'Static copies are on: ' . count($st['written']) . ' written, ' . $st['unchanged'] . ' unchanged' . ($st['removed'] ? ', ' . count($st['removed']) . ' removed' : '') . '. Cron keeps them current.' : '';
                    $err = $st['errors'] === [] ? '' : 'Static copies: ' . implode(' ', $st['errors']);
                } else {
                    App\Settings::set(App\SitemapStatic::SETTING, '0');
                    $gone = App\SitemapStatic::remove();
                    $msg = 'Static copies are off; ' . count($gone) . ' file(s) deleted. The CMS answers the sitemap addresses itself.';
                }
                App\SeoLog::add('info', 'sitemap', 'Static copies ' . ($on ? 'turned on' : (($_POST['to'] ?? '') === 'sync' ? 'refreshed' : 'turned off')));
                break;
            case 'clear':
                SitemapStore::clear();
                App\SeoLog::add('info', 'cache', 'Sitemap and feed cache cleared');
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
                        case 'enum':
                            $pairs[$k] = in_array((string) $v, $def[2], true) ? (string) $v : $def[1];
                            break;
                        case 'url':
                            $v = rtrim(trim((string) $v), '/');
                            if ($v !== '' && (!preg_match('#^https?://[a-z0-9.-]+(:\d+)?(/[A-Za-z0-9._~/-]*)?$#i', $v) || filter_var($v, FILTER_VALIDATE_URL) === false)) {
                                throw new RuntimeException('The production URL must look like https://www.example.com (no query string or spaces).');
                            }
                            $pairs[$k] = $v;
                            break;
                        case 'lang':
                            $v = strtolower(trim((string) $v));
                            if (!preg_match('/^[a-z]{2,3}$/', $v)) {
                                throw new RuntimeException('The language must be an ISO 639 code such as en or hi.');
                            }
                            $pairs[$k] = $v;
                            break;
                        case 'image':
                            $v = trim((string) $v);
                            if ($v !== '' && !preg_match('#^(/assets/[A-Za-z0-9._/-]+|https?://[^\s"<>]+)$#', $v)) {
                                throw new RuntimeException('The logo must be an uploaded image or an https:// address.');
                            }
                            $pairs[$k] = $v;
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
                // Safety: the host redirect may only be switched on from the production address itself,
                // otherwise a wrong URL would send every visitor elsewhere.
                if ($form === 'canonical' && ($pairs['seo_redirect_host'] ?? '0') === '1' && !Seo::isLocalHost()) {
                    $base   = App\SeoConfig::normalize($pairs['site_url'] !== '' ? $pairs['site_url'] : App\SeoConfig::productionUrl());
                    $reqHost = strtolower(explode(':', (string) ($_SERVER['HTTP_HOST'] ?? ''))[0]);
                    if ($reqHost !== strtolower((string) parse_url($base, PHP_URL_HOST))) {
                        throw new RuntimeException('Open the admin on ' . parse_url($base, PHP_URL_HOST) . ' before turning on the redirect, so you can confirm that address works.');
                    }
                }
                $old = [];
                foreach (array_keys($pairs) as $k) { $old[$k] = (string) (Settings::raw($k) ?? ''); }
                Settings::setMany($pairs);           // marks sitemaps and feeds for regeneration
                $changed = array_keys(array_diff_assoc($pairs, $old));
                App\SeoLog::add('info', 'settings', ucfirst($form) . ' settings changed' . ($changed ? ': ' . implode(', ', $changed) : ' (no differences)'), ['before' => array_intersect_key($old, array_flip($changed)), 'after' => array_intersect_key($pairs, array_flip($changed))]);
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
            case 'robots_crawlers':
                if (!$isAdmin) {
                    throw new RuntimeException('Only administrators can change robots.txt.');
                }
                RobotsTxt::saveCrawlerPolicies((array) ($_POST['crawler'] ?? []));
                $check = RobotsTxt::validate(RobotsTxt::render());
                $msg = 'Crawler policies saved.' . ($check['errors'] !== [] ? ' The served file now has problems: ' . implode(' ', $check['errors']) : '');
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
$cmV = (string) filemtime(APP_ROOT . '/assets/vendor/codemirror6/ridhu-codemirror.min.js');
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
<div class="alert" role="note"><i class="fa-solid fa-circle-info" aria-hidden="true"></i> You are on a development address (<?= e((string) parse_url($origin, PHP_URL_HOST)) ?>). Sitemaps here use this address and robots.txt blocks everything; on the live domain they use <?= e('https://' . (site_domain() ?: 'your domain')) ?>.</div>
<?php endif; ?>

<nav class="ap-tabs" aria-label="SEO sections">
  <?php foreach ($tabs as $k => [$l, $ic]): ?><a href="seo.php?tab=<?= e($k) ?>"<?= $k === $tab ? ' aria-current="page"' : '' ?>><i class="fa-solid <?= e($ic) ?>" aria-hidden="true"></i><?= e($l) ?></a><?php endforeach; ?>
</nav>

<?php if ($tab === 'dashboard'): ?>
<?php
  $published = (int) App\Database::scalar("SELECT COUNT(*) FROM articles WHERE status = 'published' AND published_at <= NOW()");
  $eligible  = (int) App\Database::scalar('SELECT COUNT(*) FROM articles a WHERE ' . Sitemap::ELIGIBLE);
  $catTotal  = (int) App\Database::scalar('SELECT COUNT(*) FROM categories WHERE is_active = 1');
  $authTotal = (int) App\Database::scalar("SELECT COUNT(DISTINCT a.author_id) FROM articles a WHERE " . Sitemap::ELIGIBLE);
  $robotsRes = RobotsTxt::validate(RobotsTxt::source());
  $failures  = array_filter($manifest, static fn (array $m): bool => !empty($m['error']) && (int) ($m['failed_at'] ?? 0) > (int) ($m['generated'] ?? 0));
  $feedBad   = $lastVal !== null && array_filter($lastVal['issues'], static fn (array $i): bool => $i['level'] === 'error' && in_array($i['where'], ['feed.xml', 'atom.xml', 'feed.json'], true));
?>
<?php if ($failures !== []): ?>
<div class="alert alert-danger" role="alert"><b>Generation problems.</b> The previous version of these files is still being served:
  <ul><?php foreach ($failures as $fn => $m): ?><li><code><?= e((string) $fn) ?></code> — <?= e((string) $m['error']) ?> (<?= e(date('M j, H:i', (int) $m['failed_at'])) ?>)</li><?php endforeach; ?></ul>
  Check that <code>storage/cache</code> is writable and the database is reachable, then press Regenerate all. Details are in the activity log.</div>
<?php endif; ?>
<div class="stats seo-stats">
  <?php foreach ([
      ['Published articles', number_format($published), 'fa-newspaper'],
      ['Eligible article URLs', number_format($eligible) . ' <small>indexable, self-canonical</small>', 'fa-circle-check'],
      ['Sitemap entries', number_format(Sitemap::totalUrls()), 'fa-link'],
      ['Sitemap files', number_format(count($plan)), 'fa-sitemap'],
      ['Categories', number_format($catTotal) . ' <small>' . number_format($sectionCount('category')) . ' in sitemap</small>', 'fa-folder-tree'],
      ['Authors', number_format($authTotal) . ' <small>' . number_format($sectionCount('author')) . ' in sitemap</small>', 'fa-user-pen'],
      ['Static pages', number_format($sectionCount('page')), 'fa-file-lines'],
      ['Google News entries', number_format($newsLive) . ' <small>last 48 h</small>', 'fa-bolt'],
      ['Last generated', e($fmtTime($lastGen)), 'fa-clock'],
      ['Last validation', $lastVal ? ($lastVal['ok'] ? '<span class="pill p-pub">Passed</span>' : '<span class="pill p-rej">' . (int) $lastVal['errors'] . ' errors</span>') . ' <small>' . e(date('M j, H:i', strtotime((string) $lastVal['at']))) . '</small>' : 'not run yet', 'fa-list-check'],
      ['Feeds', $lastVal === null ? 'not validated' : ($feedBad ? '<span class="pill p-rej">Errors</span>' : '<span class="pill p-pub">Valid</span>'), 'fa-rss'],
      ['robots.txt', ($robotsRes['errors'] !== [] ? '<span class="pill p-rej">Errors</span>' : ($robotsRes['warnings'] !== [] ? '<span class="pill p-pend">' . count($robotsRes['warnings']) . ' warnings</span>' : '<span class="pill p-pub">Valid</span>')) . ' <small>' . (RobotsTxt::isCustom() ? 'custom' : 'default') . '</small>', 'fa-robot'],
      ['Cron', ($c = (string) (Settings::raw('seo_cron_last') ?? '')) !== '' ? e(date('M j, H:i', strtotime($c))) . (strtotime($c) < time() - 600 ? ' <span class="pill p-pend">not running?</span>' : '') : '<span class="pill p-pend">never ran</span>', 'fa-gears'],
  ] as [$l, $v, $ic]): ?>
  <div class="stat"><span class="stat-ic"><i class="fa-solid <?= $ic ?>" aria-hidden="true"></i></span><div><div class="stat-l"><?= e($l) ?></div><div class="stat-v"><?= $v ?></div></div></div>
  <?php endforeach; ?>
</div>

<div class="grid2">
  <section class="panel">
    <div class="panel-head"><h2 class="panel-title">Feeds</h2></div>
    <div class="panel-body tbl-wrap">
      <table class="tbl-cards" data-nosort aria-label="Feeds">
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
    <form method="post" class="filter-row seo-regen-one">
      <?= csrf_field() ?><input type="hidden" name="action" value="regen">
      <label class="sr-only" for="regenSec">Sitemap to regenerate</label>
      <select id="regenSec" name="section"><?php foreach (Sitemap::SECTIONS as $sk => $sd): if (!Sitemap::enabled($sk)) { continue; } ?><option value="<?= e($sk) ?>"><?= e($sd[0]) ?> sitemap</option><?php endforeach; ?></select>
      <button class="btn" type="submit"><i class="fa-solid fa-arrows-rotate" aria-hidden="true"></i>Regenerate selected</button>
    </form>
    <div class="seo-actions">
      <?php foreach (['post' => 'Regenerate article sitemap', 'news' => 'Regenerate news sitemap', 'image' => 'Regenerate image sitemap'] as $sec => $lbl): ?>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="regen"><input type="hidden" name="section" value="<?= $sec ?>"><button class="btn ghost" type="submit"><i class="fa-solid fa-arrows-rotate" aria-hidden="true"></i><?= e($lbl) ?></button></form>
      <?php endforeach; ?>
      <a class="btn ghost" href="<?= e($origin) ?>/sitemap.xml" target="_blank" rel="noopener"><i class="fa-solid fa-sitemap" aria-hidden="true"></i>Open public sitemap</a>
      <a class="btn ghost" href="<?= e($origin) ?>/sitemap/" target="_blank" rel="noopener"><i class="fa-solid fa-table-list" aria-hidden="true"></i>Preview sitemap (HTML)</a>
      <a class="btn ghost" href="seo.php?download_sitemap=sitemap.xml"><i class="fa-solid fa-download" aria-hidden="true"></i>Download sitemap index</a>
      <a class="btn ghost" href="<?= e($origin) ?>/robots.txt" target="_blank" rel="noopener"><i class="fa-solid fa-robot" aria-hidden="true"></i>Open robots.txt</a>
      <a class="btn ghost" href="seo.php?tab=robots"><i class="fa-solid fa-pen" aria-hidden="true"></i>Edit robots.txt</a>
      <a class="btn ghost" href="<?= e(Feed::url('rss')) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-rss" aria-hidden="true"></i>Preview RSS</a>
      <a class="btn ghost" href="<?= e(Feed::url('atom')) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-rss" aria-hidden="true"></i>Preview Atom</a>
      <a class="btn ghost" href="<?= e(Feed::url('json')) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-code" aria-hidden="true"></i>Preview JSON Feed</a>
    </div>
    <p class="hint">Files rebuild by themselves after content changes (only the file that holds the changed story) and every <?= (int) (App\SeoConfig::maxAge() / 3600) ?> hours. Use Regenerate after changing the database outside the admin.</p>
  </section>
</div>

<?php elseif ($tab === 'sitemaps'): ?>
<section class="panel">
  <div class="panel-head"><h2 class="panel-title">Sitemap files</h2>
    <form method="post" data-confirm="Delete all cached sitemap and feed files? They are rebuilt on the next request."><?= csrf_field() ?><input type="hidden" name="action" value="clear"><button class="btn ghost sm" type="submit"><i class="fa-solid fa-broom" aria-hidden="true"></i>Clear cache</button></form></div>
  <div class="panel-body tbl-wrap">
    <table class="tbl-cards" data-nosort aria-label="Sitemap files">
      <thead><tr><th scope="col">File</th><th scope="col">Contents</th><th scope="col">URLs</th><th scope="col">Size</th><th scope="col">Generated</th><th scope="col">Status</th><th scope="col">Action</th></tr></thead>
      <tbody>
      <?php $rowsOut = array_merge([['name' => 'sitemap.xml', 'section' => 'index', 'count' => count($plan)]], $plan);
      foreach ($rowsOut as $f): $m = $manifest[$f['name']] ?? null; $deps = $f['section'] === 'index' ? ['index'] : Sitemap::deps($f); $fresh = SitemapStore::fresh($f['name'], $deps); $url = $origin . '/' . $f['name']; ?>
        <tr>
          <td class="cell-main nowrap"><a href="<?= e($url) ?>" target="_blank" rel="noopener"><b><?= e($f['name']) ?></b></a></td>
          <td><?= e($f['section'] === 'index' ? 'Index of all files' : Sitemap::SECTIONS[$f['section']][3]) ?></td>
          <td><?= number_format((int) $f['count']) ?><?= $f['section'] === 'index' ? ' files' : '' ?></td>
          <td class="nowrap"><?= $m ? e(number_format($m['bytes'] / 1024, 1)) . ' KB' : '—' ?></td>
          <td class="nowrap"><?= $m ? e($fmtTime((int) $m['generated'])) . ' <small class="muted">(' . (int) $m['ms'] . ' ms)</small>' : '—' ?></td>
          <td><?= $fresh ? '<span class="pill p-pub">Up to date</span>' : '<span class="pill p-pend">Rebuilds on next request</span>' ?></td>
          <td><div class="row-act">
            <a href="<?= e($url) ?>" target="_blank" rel="noopener" title="Open XML" aria-label="Open <?= e($f['name']) ?>"><i class="fa-solid fa-file-code" aria-hidden="true"></i></a>
            <a href="<?= e($origin . '/sitemap/' . ($f['section'] === 'index' ? '' : '?file=' . rawurlencode($f['name']))) ?>" target="_blank" rel="noopener" title="HTML view" aria-label="HTML view of <?= e($f['name']) ?>"><i class="fa-solid fa-table-list" aria-hidden="true"></i></a>
            <a href="seo.php?download_sitemap=<?= rawurlencode($f['name']) ?>" title="Download" aria-label="Download <?= e($f['name']) ?>"><i class="fa-solid fa-download" aria-hidden="true"></i></a>
            <?= $copyBtn($url) ?>
            <?php if ($f['section'] !== 'index'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="regen"><input type="hidden" name="section" value="<?= e($f['section']) ?>"><button type="submit" title="Regenerate" aria-label="Regenerate <?= e($f['name']) ?>"><i class="fa-solid fa-arrows-rotate" aria-hidden="true"></i></button></form><?php endif; ?>
          </div></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<section class="panel">
  <div class="panel-head"><h2 class="panel-title"><i class="fa-solid fa-stethoscope" aria-hidden="true"></i>Diagnostics</h2>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="diagnose"><button class="btn sm" type="submit"><i class="fa-solid fa-play" aria-hidden="true"></i>Run diagnostics</button></form></div>
  <div class="panel-body pad">
    <?php $diag = App\SitemapDiagnostics::last(); ?>
    <?php if ($diag === null): ?>
    <p class="hint">Requests <?= e($origin) ?>/sitemap.xml and robots.txt like a crawler, and checks every sitemap file: status, content type, XML, domain, URL count, duplicates, invalid URLs, lastmod, limits and the server's rewrite setup.</p>
    <?php else: ?>
    <p class="hint">Last run <?= e($fmtTime((int) strtotime((string) $diag['at']))) ?> for <?= e((string) $diag['origin']) ?>.</p>
    <ul class="sd-list">
      <?php foreach ((array) $diag['checks'] as $k => [$st, $detail, $fix]): ?>
      <li class="sd-<?= e((string) $st) ?>"><span class="pill <?= ['ok' => 'p-pub', 'warn' => 'p-pend', 'fail' => 'p-rej'][$st] ?? '' ?>"><?= e(['ok' => 'OK', 'warn' => 'Check', 'fail' => 'Problem', 'skip' => 'Not run'][$st] ?? $st) ?></span>
        <div><b><?= e(App\SitemapDiagnostics::LABELS[$k] ?? $k) ?>:</b> <?= e((string) $detail) ?><?php if ($fix !== '' && $st !== 'ok'): ?><small class="sd-fix"><?= e((string) $fix) ?></small><?php endif; ?></div></li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <div class="sd-static">
      <p><b>Static copies</b> <?= App\SitemapStatic::enabled() ? '<span class="pill p-pub">On</span>' : '<span class="pill">Off</span>' ?> — for hosts whose front server (nginx, LiteSpeed cache, a CDN) answers <code>.xml</code> and <code>.txt</code> addresses itself and shows its own 404 page. The CMS then also writes <code>sitemap.xml</code>, every sitemap file, <code>sitemap.xsl</code> and <code>robots.txt</code> into the website folder; cron keeps them current. Where Apache or your nginx rules route these addresses, the generated answer still wins.</p>
      <?php if ($isAdmin): ?>
      <div class="sd-acts">
        <?php if (App\SitemapStatic::enabled()): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="static"><input type="hidden" name="to" value="sync"><button class="btn ghost sm" type="submit"><i class="fa-solid fa-arrows-rotate" aria-hidden="true"></i>Refresh static copies</button></form>
        <form method="post" data-confirm="Turn static copies off and delete the files the CMS wrote?"><?= csrf_field() ?><input type="hidden" name="action" value="static"><input type="hidden" name="to" value="0"><button class="btn ghost sm" type="submit">Turn off</button></form>
        <?php else: ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="static"><input type="hidden" name="to" value="1"><button class="btn ghost sm" type="submit"><i class="fa-solid fa-file-export" aria-hidden="true"></i>Turn on static copies</button></form>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>
  </div>
</section>
<div class="grid2">
<section class="panel ae-sec">
  <h2 class="panel-title"><i class="fa-solid fa-sliders" aria-hidden="true"></i>Generation settings</h2>
  <form method="post" class="form-stack">
    <?= csrf_field() ?><input type="hidden" name="action" value="settings"><input type="hidden" name="form" value="sitemaps">
    <div class="field"><label for="sPer">URLs per article sitemap file</label><input id="sPer" type="number" name="seo_sitemap_per_file" min="500" max="50000" step="500" value="<?= e((string) Sitemap::perFile()) ?>">
      <p class="hint">Protocol limit 50,000 URLs and 50 MB. Files are cut by article id; changing this renumbers them.</p></div>
    <div class="field"><label for="sHours">Rebuild unchanged files every (hours)</label><input id="sHours" type="number" name="seo_regen_hours" min="1" max="48" value="<?= e((string) (App\SeoConfig::maxAge() / 3600)) ?>">
      <p class="hint">Content changes rebuild the affected file right away; this is the safety net for edits made outside the admin.</p></div>
    <div class="form-actions"><button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save</button></div>
  </form>
</section>
<section class="panel pad">
  <h2 class="panel-title side-title">How the files are built</h2>
  <ul class="plain-list">
    <li>Only published, public stories without noindex or a canonical to another site are listed. Drafts, pending, scheduled, rejected and archived stories never appear.</li>
    <li><code>lastmod</code> is the editorial update time. Views, likes and comments do not change it.</li>
    <li>Article file <i>k</i> holds article ids <?= number_format(Sitemap::perFile()) ?>×(<i>k</i>−1)+1 to <?= number_format(Sitemap::perFile()) ?>×<i>k</i> (image sitemap: <?= number_format(Sitemap::perFile('image')) ?> per file). A story is always in the same file, so publishing or editing it rebuilds only that file, and no URL can appear twice.</li>
    <li>Sections without URLs get no file and are left out of the index. Files that are no longer needed are deleted when you regenerate.</li>
    <li>Old addresses (<code>sitemap-pages.xml</code>, <code>sitemap-articles-1.xml</code>, <code>post-sitemap.xml</code>…) redirect to the current ones.</li>
  </ul>
</section>
</div>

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
        <button class="btn ghost" type="button" id="robotsSitemaps" data-lines="<?= e(json_encode(array_values(array_filter(['Sitemap: {{sitemap}}', Sitemap::enabled('news') ? 'Sitemap: {{origin}}/news-sitemap.xml' : null])))) ?>"><i class="fa-solid fa-sitemap" aria-hidden="true"></i>Add sitemap lines</button>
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
    <section class="panel ae-sec" aria-labelledby="crawlH">
      <h2 class="panel-title" id="crawlH"><i class="fa-solid fa-robot" aria-hidden="true"></i>Crawler policies</h2>
      <p class="hint">Each crawler has its own purpose. “Follow the rules above” uses the <code>User-agent: *</code> group; “Allow” and “Block” add a group for that crawler (Allow keeps the areas closed by the * group closed). A crawler that already has a group in the editor is controlled by that group. robots.txt is a request, not access control: private areas are protected by sign-in.</p>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="robots_crawlers">
        <?php $pol = RobotsTxt::crawlerPolicies(); $manual = RobotsTxt::groupsIn(RobotsTxt::source()); foreach (RobotsTxt::PURPOSES as $pk => $pl): ?>
        <fieldset class="crawl-set"><legend><?= e($pl) ?></legend>
          <?php foreach (RobotsTxt::CRAWLERS as $tok => [$cl, $cp, $op]): if ($cp !== $pk) { continue; } $cid = 'cr-' . preg_replace('/[^a-z0-9]/i', '', $tok); ?>
          <div class="crawl-row"><label for="<?= e($cid) ?>"><b><?= e($cl) ?></b> <small><?= e($op) ?></small></label>
            <?php if (in_array(strtolower($tok), $manual, true)): ?><span class="pill">Set in the editor</span>
            <?php else: ?><select id="<?= e($cid) ?>" name="crawler[<?= e($tok) ?>]"<?= $isAdmin ? '' : ' disabled' ?>><?php foreach (['default' => 'Follow the rules above', 'allow' => 'Allow', 'block' => 'Block'] as $v => $vl): ?><option value="<?= $v ?>"<?= $pol[$tok] === $v ? ' selected' : '' ?>><?= $vl ?></option><?php endforeach; ?></select><?php endif; ?></div>
          <?php endforeach; ?>
        </fieldset>
        <?php endforeach; ?>
        <?php if ($isAdmin): ?><button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save crawler policies</button><?php endif; ?>
      </form>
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
<script src="<?= e(base_url('assets/vendor/codemirror6/ridhu-codemirror.min.js')) ?>?v=<?= $cmV ?>"></script>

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
      <div class="field"><label for="nName">Publication name</label><input id="nName" name="seo_news_name" maxlength="120" value="<?= e((string) setting('seo_news_name', '')) ?>" placeholder="<?= e(App\SeoConfig::publisherName()) ?>">
        <p class="hint">Must match the name in Google Publisher Center exactly. Blank = the publisher name (Canonical URL settings).</p></div>
      <dl class="pub-facts"><dt>Language</dt><dd><code><?= e(Seo::lang()) ?></code> (Site Settings → Site language)</dd><dt>Window</dt><dd>stories first published in the last <?= Sitemap::NEWS_HOURS ?> hours</dd><dt>Limit</dt><dd><?= number_format(Sitemap::NEWS_MAX) ?> URLs</dd></dl>
      <div class="form-actions"><button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save</button>
        <a class="btn ghost" href="<?= e($origin) ?>/news-sitemap.xml" target="_blank" rel="noopener"><i class="fa-solid fa-file-code" aria-hidden="true"></i>Open</a><?= $copyBtn($origin . '/news-sitemap.xml') ?></div>
    </form>
    <p class="hint">Publication dates are the original times and never move when a story is edited. When nothing was published in the last 48 hours the newest story is listed, because an empty file does not validate; Google News ignores it.</p>
  </section>
  <section class="panel">
    <div class="panel-head"><h2 class="panel-title">Current entries <small>(<?= number_format($newsLive) ?> in the window)</small></h2></div>
    <div class="panel-body tbl-wrap">
      <table class="tbl-cards" data-nosort aria-label="Current news sitemap entries">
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
  $siteUrl = trim((string) (Settings::raw('site_url') ?? ''));
  $sample  = App\Articles::latest(1)[0] ?? null;
  $reqUrl  = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '');
  $pref    = App\SeoConfig::get('seo_host_pref');
?>
<div class="grid2">
  <section class="panel ae-sec">
    <h2 class="panel-title"><i class="fa-solid fa-sliders" aria-hidden="true"></i>Production SEO configuration</h2>
    <form method="post" class="form-stack" novalidate>
      <?= csrf_field() ?><input type="hidden" name="action" value="settings"><input type="hidden" name="form" value="canonical">
      <div class="field"><label for="cUrl">Production website URL</label><input id="cUrl" type="url" name="site_url" value="<?= e($siteUrl) ?>" placeholder="https://<?= e((site_domain() ?: 'example.com')) ?>" maxlength="200">
        <p class="hint">Used by every page, sitemap, feed and robots.txt. Blank = the URL in config/config.php (<?= e(rtrim((string) config('app.base_url', ''), '/') ?: 'not set') ?>).</p></div>
      <div class="field"><label for="cHost">Preferred hostname</label>
        <select id="cHost" name="seo_host_pref"><option value="asis"<?= $pref === 'asis' ? ' selected' : '' ?>>As entered above</option><option value="www"<?= $pref === 'www' ? ' selected' : '' ?>>With www (www.example.com)</option><option value="bare"<?= $pref === 'bare' ? ' selected' : '' ?>>Without www (example.com)</option></select></div>
      <label class="check"><input type="checkbox" name="seo_force_https" value="1"<?= App\SeoConfig::get('seo_force_https') === '1' ? ' checked' : '' ?>> Always use https:// in canonical URLs</label>
      <label class="check"><input type="checkbox" name="seo_redirect_host" value="1"<?= App\SeoConfig::get('seo_redirect_host') === '1' ? ' checked' : '' ?>> Redirect other hostnames and http:// to this address (301)</label>
      <p class="hint">The redirect never applies to /admin/, /api/ or development hosts, and can only be switched on while you are on the production address. If the server sits behind a proxy, it must send <code>X-Forwarded-Proto</code>.</p>
      <div class="row">
        <div class="field"><label for="cPub">Publisher name</label><input id="cPub" name="seo_publisher_name" maxlength="120" value="<?= e(App\SeoConfig::get('seo_publisher_name')) ?>" placeholder="<?= e(Seo::siteName()) ?>"></div>
        <div class="field"><label for="cOrg">Publisher type</label><select id="cOrg" name="seo_org_type"><?php foreach (['' => 'Site default (' . App\SeoConfig::orgType() . ')', 'Organization' => 'Organization (business, blog, institution)', 'NewsMediaOrganization' => 'News publisher (NewsMediaOrganization)'] as $ov => $ol): ?><option value="<?= e($ov) ?>"<?= App\SeoConfig::get('seo_org_type') === $ov ? ' selected' : '' ?>><?= e($ol) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="cLang">Default language</label><input id="cLang" name="site_lang" maxlength="3" value="<?= e(Seo::lang()) ?>" placeholder="en" pattern="[a-z]{2,3}"></div>
      </div>
      <div class="field"><label for="cLogo">Publisher logo <small>(structured data; at least 112 px, ideally 600×60)</small></label>
        <div class="btn-group" style="flex-wrap:nowrap"><input id="cLogo" name="seo_publisher_logo" value="<?= e(App\SeoConfig::get('seo_publisher_logo')) ?>" placeholder="Site logo" style="flex:1;min-width:0">
          <button type="button" class="btn ghost media-pick-btn" data-target="#cLogo" aria-label="Choose from media"><i class="fa-solid fa-images" aria-hidden="true"></i></button>
          <button type="button" class="btn ghost media-upload-btn" data-target="#cLogo" aria-label="Upload"><i class="fa-solid fa-upload" aria-hidden="true"></i></button></div></div>
      <div class="form-actions"><button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save</button></div>
    </form>
  </section>
  <section class="panel ae-sec">
    <h2 class="panel-title"><i class="fa-solid fa-link" aria-hidden="true"></i>Result</h2>
    <dl class="pub-facts canon-facts">
      <dt>Canonical origin</dt><dd><code><?= e($origin) ?></code><?= !str_starts_with($origin, 'https://') && !Seo::isLocalHost() ? ' <span class="pill p-rej">not https</span>' : '' ?></dd>
      <dt>This request</dt><dd><code><?= e($reqUrl) ?></code><?= !Seo::isLocalHost() && strtolower((string) parse_url($reqUrl, PHP_URL_HOST)) !== strtolower((string) parse_url($origin, PHP_URL_HOST)) ? ' <span class="pill p-pend">other host</span>' : '' ?></dd>
      <dt>Publisher</dt><dd><?= e(App\SeoConfig::publisherName()) ?></dd>
      <dt>Publisher logo</dt><dd><code><?= e(App\SeoConfig::publisherLogo()) ?></code></dd>
      <dt>Google News name</dt><dd><?= e(App\SeoConfig::newsName()) ?></dd>
      <dt>Language</dt><dd><code><?= e(Seo::lang()) ?></code> · <code><?= e(Seo::inLanguage()) ?></code></dd>
      <?php if ($sample): ?><dt>Example story</dt><dd><code><?= e(Seo::canonical(article_url((string) $sample['slug']))) ?></code></dd><?php endif; ?>
    </dl>
    <h3 class="sub-h">Canonical URL rules</h3>
    <ul class="plain-list">
      <li>One function builds every URL (<code>Seo::canonical()</code>): absolute, the origin above, lowercase host, no fragment, tracking parameters (utm_*, fbclid, gclid…) removed, other parameters sorted.</li>
      <li>On a public domain a development address is never used, even when the config still points at localhost.</li>
      <li>Stories with a canonical to another site and noindex stories are left out of sitemaps and feeds (editor → Search &amp; social → Indexing).</li>
      <li>Changed story URLs answer with a 301 from the old address; only the current address is listed.</li>
    </ul>
  </section>
</div>

<?php elseif ($tab === 'indexing'): ?>
<?php
  $noindex = App\Database::select("SELECT id, title, status FROM articles WHERE robots = 'noindex' ORDER BY id DESC LIMIT 50");
  $canon   = App\Database::select("SELECT id, title, canonical_url FROM articles WHERE canonical_url IS NOT NULL AND canonical_url <> '' ORDER BY id DESC LIMIT 50");
  $thinTags = (int) App\Database::scalar('SELECT COUNT(*) FROM tags');
?>
<div class="grid2">
  <section class="panel ae-sec">
    <h2 class="panel-title"><i class="fa-solid fa-sliders" aria-hidden="true"></i>Default indexing policy</h2>
    <form method="post" class="form-stack">
      <?= csrf_field() ?><input type="hidden" name="action" value="settings"><input type="hidden" name="form" value="indexing">
      <p class="hint">Tag pages are always <code>noindex, follow</code> and never appear in a sitemap, whatever their story count; the old “minimum stories” setting is kept only for compatibility. Paginated pages (<code>?page=2</code> and up), the <code>/article/</code>, <code>/category/</code> and <code>/tag/</code> listings and search results are likewise <code>noindex, follow</code>.</p>
      <div class="field"><label for="iCat">Minimum published stories for a category page to be indexed</label><input id="iCat" type="number" name="seo_index_category_min" min="0" max="50" value="<?= App\SeoConfig::categoryMin() ?>">
        <p class="hint">Category pages below it get <code>noindex, follow</code> and stay out of the category sitemap. 0 indexes every category.</p></div>
      <label class="check"><input type="checkbox" name="seo_index_authors" value="1"<?= App\SeoConfig::indexAuthors() ? ' checked' : '' ?>> Index author pages</label>
      <label class="check"><input type="checkbox" name="seo_index_stories" value="1"<?= App\SeoConfig::indexStories() ? ' checked' : '' ?>> Index web stories</label>
      <h3 class="sub-h">Sitemaps to publish</h3>
      <?php foreach (['author' => 'Author sitemap', 'story' => 'Web story sitemap', 'video' => 'Video sitemap (video stories with a YouTube link)'] as $k => $l): ?>
      <label class="check"><input type="checkbox" name="seo_sm_<?= $k ?>" value="1"<?= setting('seo_sm_' . $k, '1') !== '0' ? ' checked' : '' ?>> <?= e($l) ?></label>
      <?php endforeach; ?>
      <p class="hint">Pages set to noindex are never put in a sitemap, whatever is ticked here. Article, page, category, image and news sitemaps are configured on their own pages.</p>
      <div class="form-actions"><button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save</button></div>
    </form>
  </section>
  <section class="panel ae-sec">
    <h2 class="panel-title"><i class="fa-solid fa-ban" aria-hidden="true"></i>Left out on purpose</h2>
    <ul class="plain-list">
      <li>Drafts, pending, approved-but-unpublished, scheduled, rejected, archived and deleted stories.</li>
      <li>Admin, login, API, preview, search result and internal pages.</li>
      <li>Every tag page (<?= number_format($thinTags) ?>), the <code>/article/</code>, <code>/category/</code> and <code>/tag/</code> listings, and pages 2 and up of every listing — all <code>noindex, follow</code>.</li>
      <li><?= count($noindex) ?> stor<?= count($noindex) === 1 ? 'y' : 'ies' ?> marked noindex and <?= count($canon) ?> with a canonical to another site<?= $noindex !== [] || $canon !== [] ? ':' : '.' ?></li>
    </ul>
    <?php if ($noindex !== [] || $canon !== []): ?>
    <ul class="url-list">
      <?php foreach ($noindex as $a): ?><li><span><a href="article-edit.php?id=<?= (int) $a['id'] ?>"><?= e((string) $a['title']) ?></a><span class="u-sub">noindex · <?= e((string) $a['status']) ?></span></span></li><?php endforeach; ?>
      <?php foreach ($canon as $a): ?><li><span><a href="article-edit.php?id=<?= (int) $a['id'] ?>"><?= e((string) $a['title']) ?></a><span class="u-sub">canonical: <?= e((string) $a['canonical_url']) ?></span></span></li><?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </section>
</div>

<?php elseif ($tab === 'images'): ?>
<?php
  $imgFiles = array_values(array_filter($plan, static fn (array $f): bool => $f['section'] === 'image'));
  $withLead = (int) App\Database::scalar("SELECT COUNT(*) FROM articles a WHERE " . Sitemap::ELIGIBLE . " AND a.featured_image IS NOT NULL AND a.featured_image <> ''");
  $withCap  = (int) App\Database::scalar("SELECT COUNT(*) FROM articles a WHERE " . Sitemap::ELIGIBLE . " AND a.featured_image <> '' AND a.image_caption IS NOT NULL AND a.image_caption <> ''");
?>
<div class="grid2">
  <section class="panel ae-sec">
    <h2 class="panel-title"><i class="fa-solid fa-images" aria-hidden="true"></i>Image sitemap</h2>
    <form method="post" class="form-stack">
      <?= csrf_field() ?><input type="hidden" name="action" value="settings"><input type="hidden" name="form" value="images">
      <label class="check"><input type="checkbox" name="seo_sm_image" value="1"<?= setting('seo_sm_image', '1') !== '0' ? ' checked' : '' ?>> Publish the image sitemap</label>
      <div class="form-actions"><button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save</button></div>
    </form>
    <dl class="pub-facts"><dt>Pages with images</dt><dd><?= number_format($sectionCount('image')) ?></dd><dt>Stories with a lead image</dt><dd><?= number_format($withLead) ?></dd><dt>…with a stored caption</dt><dd><?= number_format($withCap) ?></dd><dt>Files</dt><dd><?= count($imgFiles) ?></dd></dl>
    <ul class="url-list">
      <?php foreach ($imgFiles as $f): $u = $origin . '/' . $f['name']; ?>
      <li><span><b><?= e($f['name']) ?></b><a class="u-sub" href="<?= e($origin) ?>/sitemap/?file=<?= rawurlencode($f['name']) ?>" target="_blank" rel="noopener">HTML view</a></span>
        <span class="row-act"><a href="<?= e($u) ?>" target="_blank" rel="noopener" title="Open XML" aria-label="Open <?= e($f['name']) ?>"><i class="fa-solid fa-file-code" aria-hidden="true"></i></a><a href="seo.php?download_sitemap=<?= rawurlencode($f['name']) ?>" title="Download" aria-label="Download <?= e($f['name']) ?>"><i class="fa-solid fa-download" aria-hidden="true"></i></a><?= $copyBtn($u) ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="regen"><input type="hidden" name="section" value="image"><button type="submit" title="Regenerate" aria-label="Regenerate the image sitemap"><i class="fa-solid fa-arrows-rotate" aria-hidden="true"></i></button></form></span></li>
      <?php endforeach; ?>
    </ul>
  </section>
  <section class="panel ae-sec">
    <h2 class="panel-title"><i class="fa-solid fa-circle-info" aria-hidden="true"></i>What is included</h2>
    <ul class="plain-list">
      <li>The lead image and up to <?= Sitemap::IMAGES_PER_PAGE ?> images from the text of every published, indexable story.</li>
      <li><code>image:caption</code>: the lead image caption stored in the editor, a <code>&lt;figcaption&gt;</code> in the text, or the media library caption. <code>image:title</code>: an image's title attribute or media library title. <code>image:license</code>: the media library source when it is a URL. Nothing is generated or guessed.</li>
      <li>Google has ignored caption, title and licence since August 2022 and uses only <code>image:loc</code>; other search engines may still read them.</li>
      <li>Left out: data URIs, tracking pixels, non-http addresses, and files on this site that no longer exist.</li>
    </ul>
  </section>
</div>

<?php elseif ($tab === 'validation'): ?>
<section class="panel">
  <div class="panel-head"><h2 class="panel-title">Last validation <?= $lastVal ? '<small>(' . e(date('M j, Y, H:i', strtotime((string) $lastVal['at']))) . ', ' . (int) $lastVal['checked'] . ' files' . (!empty($lastVal['http']) ? ', page tags compared' : '') . ')</small>' : '' ?></h2>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="validate"><button class="btn sm" type="submit"><i class="fa-solid fa-play" aria-hidden="true"></i>Run validation</button></form></div>
  <div class="panel-body pad">
    <?php if ($lastVal === null): ?><p>Not run yet.</p>
    <?php else: $errs = array_filter($lastVal['issues'], static fn (array $i): bool => $i['level'] === 'error'); $warns = array_filter($lastVal['issues'], static fn (array $i): bool => $i['level'] !== 'error'); ?>
    <p><?= $lastVal['ok'] ? '<span class="pill p-pub">Passed</span>' : '<span class="pill p-rej">Failed</span>' ?> <?= count($errs) ?> error<?= count($errs) === 1 ? '' : 's' ?>, <?= count($warns) ?> warning<?= count($warns) === 1 ? '' : 's' ?>, <?= count($lastVal['passed'] ?? []) ?> passed check<?= count($lastVal['passed'] ?? []) === 1 ? '' : 's' ?>.</p>
    <?php foreach (['Errors' => [$errs, 'error', 'fa-circle-xmark'], 'Warnings' => [$warns, 'warn', 'fa-triangle-exclamation']] as $hd => [$list, $cls, $ic]): if ($list === []) { continue; } ?>
    <h3 class="sub-h"><?= $hd ?></h3>
    <ul class="seo-checks">
      <?php foreach ($list as $i): ?><li class="sc-<?= $cls ?>"><i class="fa-solid <?= $ic ?>" aria-hidden="true"></i><span><b><?= e($i['where']) ?></b> — <?= e($i['msg']) ?><?php if (($i['fix'] ?? '') !== ''): ?><span class="u-sub"><b>Fix:</b> <?= e((string) $i['fix']) ?></span><?php endif; ?></span></li><?php endforeach; ?>
    </ul>
    <?php endforeach; ?>
    <?php if (!empty($lastVal['passed'])): ?>
    <h3 class="sub-h">Passed</h3>
    <ul class="seo-checks">
      <?php foreach ($lastVal['passed'] as $p): ?><li class="sc-ok"><i class="fa-solid fa-circle-check" aria-hidden="true"></i><span><b><?= e($p['where']) ?></b> — <?= e($p['msg']) ?></span></li><?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <?php endif; ?>
    <p class="hint">Checks every sitemap against the sitemaps.org schema and Google's image, video and news rules; the index references; URL uniqueness and canonical consistency between sitemaps, feeds and (from cron) the pages themselves; lastmod values; RSS, Atom and JSON Feed structure; robots.txt syntax and blocking; missing story metadata. Broken URLs are checked by cron (<code>tools/cron.php --check-links=50</code>); results appear in the activity log.</p>
  </div>
</section>

<?php elseif ($tab === 'logs'): ?>
<?php
  $lvl = (string) ($_GET['level'] ?? ''); $evt = (string) ($_GET['event'] ?? '');
  $lvl = in_array($lvl, App\SeoLog::LEVELS, true) ? $lvl : '';
  $events = App\SeoLog::events();
  $evt = in_array($evt, $events, true) ? $evt : '';
  $first = App\SeoLog::page(1, 0, $lvl, $evt);
  $pg = paginate($first['total'], 50, [25, 50, 100]);
  $logRows = App\SeoLog::page($pg['per_page'], $pg['offset'], $lvl, $evt)['rows'];
?>
<section class="panel">
  <div class="panel-head list-filters">
    <form method="get" action="seo.php" class="filter-row">
      <input type="hidden" name="tab" value="logs">
      <label class="sr-only" for="lgLevel">Level</label>
      <select id="lgLevel" name="level" data-autosubmit-field><option value="">All levels</option><?php foreach (App\SeoLog::LEVELS as $l): ?><option value="<?= $l ?>"<?= $lvl === $l ? ' selected' : '' ?>><?= ucfirst($l) ?></option><?php endforeach; ?></select>
      <label class="sr-only" for="lgEvent">Event</label>
      <select id="lgEvent" name="event" data-autosubmit-field><option value="">All events</option><?php foreach ($events as $ev): ?><option value="<?= e($ev) ?>"<?= $evt === $ev ? ' selected' : '' ?>><?= e($ev) ?></option><?php endforeach; ?></select>
      <noscript><button class="btn ghost sm" type="submit">Filter</button></noscript>
    </form>
  </div>
  <div class="panel-body tbl-wrap">
    <table class="tbl-cards" data-nosort aria-label="SEO activity log">
      <thead><tr><th scope="col">Time</th><th scope="col">Level</th><th scope="col">Event</th><th scope="col">Message</th><th scope="col">By</th></tr></thead>
      <tbody>
      <?php if ($logRows === []): ?><tr><td colspan="5" class="tbl-empty">No activity recorded yet.</td></tr><?php endif; ?>
      <?php foreach ($logRows as $r): $cls = ['success' => 'p-pub', 'warning' => 'p-pend', 'error' => 'p-rej'][$r['level']] ?? ''; ?>
        <tr>
          <td class="nowrap"><?= e(date('M j, H:i:s', strtotime((string) $r['created_at']))) ?></td>
          <td><span class="pill <?= $cls ?>"><?= e(ucfirst((string) $r['level'])) ?></span></td>
          <td><code><?= e((string) $r['event']) ?></code></td>
          <td class="cell-main"><?= e((string) $r['message']) ?><?php if (!empty($r['context'])): ?><details><summary>Details</summary><pre class="robots-preview"><?= e((string) json_encode(json_decode((string) $r['context'], true), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?></pre></details><?php endif; ?></td>
          <td><?= e((string) ($r['user_name'] ?? ($r['user_id'] ? '#' . $r['user_id'] : 'System'))) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?= admin_pager_bar($pg, 'seo.php', 'entries', [25, 50, 100]) ?>
<p class="hint">Kept for 90 days. Generation failures, validation results, robots.txt and settings changes, manual actions, scheduled publishing, cron runs and broken links are recorded.</p>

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
