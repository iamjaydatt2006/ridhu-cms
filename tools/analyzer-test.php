<?php

declare(strict_types=1);

/**
 * SEO Analyzer test cases (App\Analyzer). Run against a running dev server:
 *   php tools/analyzer-test.php http://127.0.0.1:8099
 * Fixtures are built in memory; test rows (redirects) are removed again.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Analyzer\Analyzer;
use App\Analyzer\Fetcher;
use App\Analyzer\Markdown;
use App\Database;

$pass = $fail = 0;
$t = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($detail !== '' ? '  — ' . $detail : '') . "\n";
    $ok ? $pass++ : $fail++;
};
$check = static fn (array $r, string $id): ?array => array_values(array_filter($r['checks'] ?? [], static fn ($c) => $c['id'] === $id))[0] ?? null;
$st = static fn (array $r, string $id): string => $check($r, $id)['status'] ?? 'missing';

$origin = 'https://news.example';
$ld = static fn (array $graph): string => '<script type="application/ld+json">' . json_encode(['@context' => 'https://schema.org', '@graph' => $graph], JSON_UNESCAPED_SLASHES) . '</script>';
$graph = [
    ['@type' => 'NewsMediaOrganization', '@id' => "$origin/#organization", 'name' => 'Example News', 'url' => "$origin/", 'logo' => ['@type' => 'ImageObject', 'url' => "$origin/logo.png"]],
    ['@type' => 'WebSite', '@id' => "$origin/#website", 'name' => 'Example News', 'url' => "$origin/", 'publisher' => ['@id' => "$origin/#organization"]],
    ['@type' => 'WebPage', '@id' => "$origin/article/monsoon-rain-delhi#webpage", 'url' => "$origin/article/monsoon-rain-delhi", 'name' => 'Monsoon rain floods Delhi roads', 'isPartOf' => ['@id' => "$origin/#website"], 'breadcrumb' => ['@id' => "$origin/article/monsoon-rain-delhi#breadcrumb"]],
    ['@type' => 'BreadcrumbList', '@id' => "$origin/article/monsoon-rain-delhi#breadcrumb", 'itemListElement' => [['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => "$origin/"], ['@type' => 'ListItem', 'position' => 2, 'name' => 'Monsoon rain floods Delhi roads', 'item' => "$origin/article/monsoon-rain-delhi"]]],
    ['@type' => 'Person', '@id' => "$origin/author/asha#person", 'name' => 'Asha Verma', 'url' => "$origin/author/asha"],
    ['@type' => 'NewsArticle', '@id' => "$origin/article/monsoon-rain-delhi#article", 'headline' => 'Monsoon rain floods Delhi roads', 'datePublished' => '2025-07-01T08:00:00+05:30', 'dateModified' => '2025-07-01T10:00:00+05:30',
     'author' => [['@id' => "$origin/author/asha#person"]], 'publisher' => ['@id' => "$origin/#organization"], 'image' => ['@type' => 'ImageObject', 'url' => "$origin/rain.webp", 'width' => 1600, 'height' => 900],
     'mainEntityOfPage' => ['@id' => "$origin/article/monsoon-rain-delhi#webpage"], 'articleSection' => 'Delhi'],
];
$para = static fn (string $s): string => '<p>' . $s . '</p>';
$body = $para('Monsoon rain flooded several Delhi roads on Tuesday morning, the Delhi Traffic Police said, as 120 mm of rain fell in three hours.')
    . '<h2>What happened?</h2>' . $para('Water collected at Minto Bridge and ITO. Buses were diverted. The India Meteorological Department said more monsoon rain is likely.')
    . '<h2>What happens next?</h2>' . $para('The Delhi government said pumps are working. Schools stay open. Read the <a href="https://mausam.imd.gov.in/">IMD forecast</a> and our <a href="/category/delhi">Delhi coverage</a>.')
    . '<figure><img src="/rain.webp" alt="Cars wading through a flooded road near ITO" width="1600" height="900" fetchpriority="high"><figcaption>Flooded road near ITO. Photo: Staff</figcaption></figure>'
    . '<p><img src="/rain2.webp" alt="Traffic police directing buses" width="800" height="450" loading="lazy" decoding="async"></p>'
    . '<h2>Who was affected?</h2>' . $para('Commuters on the Ring Road waited for close to two hours near Pragati Maidan. Several office workers said they walked the last kilometre through ankle-deep water. Auto-rickshaw drivers raised fares as queues grew at metro stations.')
    . $para('The Delhi Metro said all lines ran normally, although entry gates at three busy stations were briefly closed to manage crowds. Officials asked passengers to keep extra time for their journeys during the week.')
    . '<h2>Why does Delhi flood so quickly?</h2>' . $para('Urban planners have long pointed to blocked storm drains, construction debris and paved-over natural channels. The city drainage master plan was drafted years ago but large parts of it have not been built.')
    . $para('Residents in low-lying colonies such as Kishanganj and Zakhira reported water entering ground-floor homes. Municipal teams were sent with portable pumps, and the corporation opened a helpline for complaints about waterlogging.')
    . $para('Weather scientists expect heavy spells to continue through the weekend, with a yellow alert for the capital and nearby districts of Haryana. Farmers in the region welcomed the showers after a dry June that had delayed sowing of paddy.')
    . '<p class="art-source"><time datetime="2025-07-01T08:00:00+05:30">1 July 2025</time>, by <a href="/author/asha" rel="author">Asha Verma</a>. Source: Delhi Traffic Police.</p>';
$page = static function (array $o = []) use ($origin, $ld, $graph, $body): string {
    $o += ['title' => '<title>Monsoon rain floods Delhi roads — Example News</title>', 'desc' => '<meta name="description" content="Monsoon rain flooded several Delhi roads on Tuesday; the Delhi Traffic Police diverted buses and the IMD expects more rain.">',
           'canon' => '<link rel="canonical" href="' . $origin . '/article/monsoon-rain-delhi">', 'h1' => '<h1>Monsoon rain floods Delhi roads</h1>', 'ld' => $ld($graph), 'body' => $body, 'extra' => ''];
    return '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">' . $o['title'] . $o['desc']
        . '<meta name="robots" content="index, follow">' . $o['canon'] . '<meta property="og:type" content="article"><meta property="og:title" content="Monsoon rain floods Delhi roads">'
        . '<meta property="og:description" content="Delhi roads flooded."><meta property="og:url" content="' . $origin . '/article/monsoon-rain-delhi"><meta property="og:image" content="' . $origin . '/rain.webp">'
        . '<meta property="og:image:alt" content="Flooded road"><meta property="article:published_time" content="2025-07-01T08:00:00+05:30"><meta property="article:modified_time" content="2025-07-01T10:00:00+05:30">'
        . '<meta name="twitter:card" content="summary_large_image"><meta name="twitter:title" content="Monsoon rain">' . $o['ld'] . '</head><body><a href="#content">Skip to content</a>'
        . '<nav aria-label="Breadcrumb"><ol><li><a href="/">Home</a></li><li>Monsoon rain floods Delhi roads</li></ol></nav><main id="content"><article>' . $o['h1'] . $o['body'] . $o['extra'] . '</article></main></body></html>';
};
$kw = 'monsoon rain';

// 1 perfectly optimised
$r = Analyzer::paste($page(), $kw, false);
$bad = array_values(array_filter($r['checks'], static fn ($c) => $c['status'] === 'fail'));
$t('1 optimised article: no failed check', $bad === [], implode(', ', array_map(static fn ($c) => $c['id'] . ': ' . $c['found'], $bad)) . ' score ' . $r['score']);
$t('1 optimised article: score ≥ 85', ($r['score'] ?? 0) >= 85, 'score ' . $r['score'] . ', AI ' . $r['ai_score']);
// 2 missing title
$r = Analyzer::paste($page(['title' => '']), $kw, false);
$t('2 missing title → title FAIL (critical)', $st($r, 'title') === 'fail' && $check($r, 'title')['priority'] === 'critical');
// 3 missing description
$r = Analyzer::paste($page(['desc' => '']), $kw, false);
$t('3 missing description → desc FAIL', $st($r, 'desc') === 'fail' && $st($r, 'kw-desc') === 'fail');
// 4 missing canonical
$r = Analyzer::paste($page(['canon' => '']), $kw, false);
$t('4 missing canonical → canonical FAIL (critical)', $st($r, 'canonical') === 'fail' && $check($r, 'canonical')['priority'] === 'critical');
$r = Analyzer::paste($page(['canon' => '<link rel="canonical" href="/article/x">']), $kw, false);
$t('4b relative canonical → FAIL', $st($r, 'canonical') === 'fail' && str_contains($check($r, 'canonical')['found'], 'Relative'));
$r = Analyzer::paste($page(['canon' => '<link rel="canonical" href="' . $origin . '/a"><link rel="canonical" href="' . $origin . '/b">']), $kw, false);
$t('4c two canonicals → FAIL', $st($r, 'canonical') === 'fail');
// 5 multiple H1
$r = Analyzer::paste($page(['h1' => '<h1>Monsoon rain floods Delhi roads</h1><h1>Second headline</h1>']), $kw, false);
$t('5 multiple H1 → h1-count FAIL', $st($r, 'h1-count') === 'fail' && str_contains($check($r, 'h1-count')['found'], '2 H1'));
// 6 missing keyword
$r = Analyzer::paste($page(), 'stock market crash', false);
$t('6 absent keyword → title/body FAIL', $st($r, 'kw-title') === 'fail' && $st($r, 'kw-body') === 'fail' && $st($r, 'kw-intro') === 'warn');
$r = Analyzer::paste($page(), '', false);
$t('6b no keyword given → one WARNING, not a pass', $st($r, 'kw-set') === 'warn' && $check($r, 'kw-title') === null);
// 7 long paragraphs
$long = $para(str_repeat('Monsoon rain kept falling across the city and officials kept watching the rivers closely. ', 6));
$r = Analyzer::paste($page(['body' => $body . $long]), $kw, false);
$t('7 long paragraph → p-long WARNING with location', $st($r, 'p-long') === 'warn' && str_contains(implode(' ', $check($r, 'p-long')['items']), 'Paragraph'));
// 8 missing TOC in a 1,600-word article
$words = '';
for ($i = 0; $i < 20; $i++) { $words .= '<h2>Section ' . ($i + 1) . ' about monsoon rain</h2>' . $para(str_repeat('Rain fell. ', 40)); }
$r = Analyzer::paste($page(['body' => $body . $words]), $kw, false);
$t('8 long article without TOC → toc WARNING', $st($r, 'toc') === 'warn', $check($r, 'toc')['found'] ?? '');
$r = Analyzer::paste($page(['body' => '<nav class="toc"><a href="#nope">Missing</a></nav>' . $body . $words]), $kw, false);
$t('8b TOC with a broken anchor → toc FAIL', $st($r, 'toc') === 'fail');
// 9 more than 150 links
$many = '<ul>' . str_repeat('<li><a href="/category/delhi">Delhi news</a></li>', 160) . '</ul>';
$r = Analyzer::paste($page(['extra' => $many]), $kw, false);
$t('9 >150 links → l-count WARNING', $st($r, 'l-count') === 'warn');
// 10 generic anchors
$r = Analyzer::paste($page(['extra' => $para('<a href="/x">Click here</a> and <a href="/y">Read more</a>.')]), $kw, false);
$t('10 generic anchors → l-generic WARNING (2)', $st($r, 'l-generic') === 'warn' && count($check($r, 'l-generic')['items']) === 2);
// 11 images without alt (decorative empty alt is fine)
$r = Analyzer::paste($page(['extra' => '<p><img src="/a.webp" width="10" height="10" loading="lazy"></p>']), $kw, false);
$t('11 image without alt → img-alt FAIL', $st($r, 'img-alt') === 'fail' && $st($r, 'a-alt') === 'fail');
$r = Analyzer::paste($page(['extra' => '<p><img src="/divider.webp" alt="" width="10" height="10" loading="lazy"></p>']), $kw, false);
$t('11b decorative alt="" → not a failure', $st($r, 'img-alt') === 'pass');
$r = Analyzer::paste($page(['extra' => '<p><img src="/b.webp" alt="b.webp" width="10" height="10" loading="lazy"></p>']), $kw, false);
$t('11c file-name alt → img-alt FAIL', $st($r, 'img-alt') === 'fail', $check($r, 'img-alt')['found'] ?? '');
// 12 images without dimensions
$r = Analyzer::paste($page(['extra' => '<p><img src="/b.webp" alt="Rain" loading="lazy"></p>']), $kw, false);
$t('12 image without width/height → img-dims WARNING', $st($r, 'img-dims') === 'warn');
// 13 missing JSON-LD
$r = Analyzer::paste($page(['ld' => '']), $kw, false);
$t('13 missing JSON-LD → ld-present FAIL', $st($r, 'ld-present') === 'fail');
// 14 invalid JSON-LD
$r = Analyzer::paste($page(['ld' => '<script type="application/ld+json">{"@context": "https://schema.org", "@type": "NewsArticle",}</script>']), $kw, false);
$t('14 invalid JSON-LD → FAIL with parser message', $st($r, 'ld-present') === 'fail' && str_contains($check($r, 'ld-present')['found'], 'invalid JSON'));
// 15 duplicate @id
$g2 = $graph;
$g2[] = ['@type' => 'Person', '@id' => "$origin/author/asha#person", 'name' => 'Another Person'];
$r = Analyzer::paste($page(['ld' => $ld($g2)]), $kw, false);
$t('15 duplicate @id → ld-ids FAIL', $st($r, 'ld-ids') === 'fail');
$g3 = $graph;
$g3[5]['author'] = [['@id' => "$origin/#nobody"]];
$r = Analyzer::paste($page(['ld' => $ld($g3)]), $kw, false);
$t('15b dangling reference → ld-refs FAIL', $st($r, 'ld-refs') === 'fail');
// 16 broken internal links (own site, real requests)
$slug = (string) Database::scalar("SELECT slug FROM articles WHERE status = 'published' AND type = 'article' AND published_at <= NOW() ORDER BY published_at DESC LIMIT 1");
$aid = (int) Database::scalar('SELECT id FROM articles WHERE slug = :s', [':s' => $slug]);
$row = Database::selectOne('SELECT * FROM articles WHERE id = :id', [':id' => $aid]);
$draft = ['id' => $aid] + array_map('strval', $row);
$draft['content'] .= '<p>See <a href="/article/this-story-does-not-exist-xyz">the earlier report</a> and <a href="/category/sports">sports</a>.</p>';
$r = Analyzer::draft($draft);
$t('16 broken internal link found by a real request', $st($r, 'l-broken') === 'fail' && str_contains(implode(' ', $check($r, 'l-broken')['items']), 'this-story-does-not-exist-xyz → 404'), implode('; ', $check($r, 'l-broken')['items'] ?? []));
$t('16b the stored article was not changed', Database::scalar('SELECT content FROM articles WHERE id = :id', [':id' => $aid]) === $row['content']);
// 17 invalid URLs and SSRF
foreach (['ftp://example.com/', 'javascript:alert(1)', 'not a url', 'http://user:pw@example.com/', 'http://localhost/', 'http://10.0.0.5/', 'http://192.168.1.1/', 'http://169.254.169.254/latest/meta-data/',
          'http://[::1]/', 'http://[fd00::1]/', 'http://0.0.0.0/', 'http://100.64.1.1/', 'http://example.com:22/', 'http://metadata.google.internal/', 'http://2130706433/', 'http://[::ffff:127.0.0.1]/'] as $u) {
    $chk = Fetcher::check($u);
    $own = Fetcher::isOwn($u);
    $t('17/23 refused: ' . $u, $chk['error'] !== '' || ($own && $chk['resolve'] === null && str_starts_with($chk['url'], rtrim(base_url(), '/'))), $chk['error'] ?: 'own site → ' . $chk['url']);
}
$t('23 public IP accepted by the guard', Fetcher::publicIp('93.184.216.34') && !Fetcher::publicIp('127.0.0.1') && !Fetcher::publicIp('fe80::1') && !Fetcher::publicIp('::ffff:10.0.0.1'));
// 18 malformed HTML
$r = Analyzer::paste('<html><head><title>Broken</title></head><body><main><h1>Unclosed <b>heading</h1><p>Text <div>inside <p>para</main>', 'broken', false);
$t('18 malformed HTML is parsed and flagged', $r['ok'] && $st($r, 'html-valid') === 'warn' && $st($r, 'h1-count') === 'pass');
// 19 empty Markdown, and Markdown parsing
$r = Analyzer::paste("   \n  ", '', true);
$t('19 empty Markdown → clear error', !$r['ok'] && str_contains($r['error'], 'empty'));
$md = Markdown::toHtml("# Title\n\nFirst para with [a link](https://example.org) and ![alt text](/x.webp).\n\n## Next?\n\n- one\n- two\n\n<script>alert(1)</script>\n\n[bad](javascript:alert(1))");
$t('19b Markdown → headings, links, images; script escaped', str_contains($md, '<h1>Title</h1>') && str_contains($md, '<h2>Next?</h2>') && str_contains($md, '<a href="https://example.org">') && str_contains($md, 'alt="alt text"') && !str_contains($md, '<script') && str_contains($md, 'href="#"'));
// 20 network timeout (a local endpoint that sleeps longer than the timeout)
$sleeper = APP_ROOT . '/storage/cache/an-sleep.php';
file_put_contents($sleeper, '<?php sleep(4); echo "late";');
$port = 8199;
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $sleeper], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
for ($i = 0; $i < 100 && !($probe = @fsockopen('127.0.0.1', $port, $eno, $estr, 0.2)); $i++) { usleep(50000); }   // up to 5 s for the server to listen
if ($probe ?? false) { fclose($probe); }
Fetcher::$timeout = 2;
$m = new ReflectionMethod(Fetcher::class, 'request');
$m->setAccessible(true);
$res = $m->invoke(null, 'http://127.0.0.1:' . $port . '/', null);
Fetcher::$timeout = Fetcher::TIMEOUT;
proc_terminate($proc);
@unlink($sleeper);
$t('20 timeout reported, not hung', str_contains($res['error'], 'timed out'), $res['error']);
// 21 redirect loop (own site, temporary redirect rows)
Database::execute("INSERT INTO redirects (from_path, to_url, code, created_at) VALUES ('/an-loop-a', '/an-loop-b', 301, NOW()), ('/an-loop-b', '/an-loop-a', 301, NOW())");
$f = Fetcher::fetch(rtrim(base_url(), '/') . '/an-loop-a');
Database::execute("DELETE FROM redirects WHERE from_path IN ('/an-loop-a', '/an-loop-b')");
$t('21 redirect loop detected', !$f['ok'] && str_contains($f['error'], 'loop'), $f['error']);
// 24 very large documents
$big = $page(['extra' => str_repeat($para('Monsoon rain data. '), 90000)]);
$r = Analyzer::paste($big, $kw, false);
$t('24 >2 MB paste refused', !$r['ok'] && str_contains($r['error'], '2 MB'), round(strlen($big) / 1048576, 1) . ' MB');
$big = $page(['extra' => str_repeat($para('Monsoon rain data. '), 55000)]);
$t0 = microtime(true);
$r = Analyzer::paste($big, $kw, false);
$t('24b 1.5 MB document analysed', $r['ok'], round(strlen($big) / 1048576, 1) . ' MB in ' . round(microtime(true) - $t0, 2) . ' s');
// real pages of this site
$r = Analyzer::url(rtrim(base_url(), '/') . '/article/' . $slug, '');
$t('real article URL analysed', $r['ok'] && $r['page_type'] === 'article' && $st($r, 'ld-pagetype') === 'pass' && $st($r, 'ld-validator') === 'pass', 'score ' . ($r['score'] ?? '?') . ', ' . json_encode($r['counts'] ?? []));
$r = Analyzer::url(rtrim(base_url(), '/') . '/no-such-page-an', '');
$t('404 URL reported as an error', !$r['ok'] && str_contains($r['error'], '404'));
$r = Analyzer::url(rtrim(base_url(), '/') . '/category/sports', '');
$t('category page typed as archive', $r['ok'] && $r['page_type'] === 'archive' && $st($r, 'ld-pagetype') === 'pass');
$r = Analyzer::draft(['title' => 'Draft about monsoon rain in Delhi', 'content' => '<p>Monsoon rain hit Delhi today, officials said.</p>', 'focus_keyword' => 'monsoon rain', 'category_id' => (string) $row['category_id'], 'author_id' => (string) $row['author_id']]);
$t('unsaved draft analysed without saving', $r['ok'] && $st($r, 'kw-title') === 'pass' && $st($r, 'c-dates') === 'na', 'score ' . ($r['score'] ?? '?'));
// GEO robots evaluation
$rb = "User-agent: *\nDisallow: /admin/\n\nUser-agent: GPTBot\nDisallow: /\n\nUser-agent: Bingbot\nDisallow: /article/\nAllow: /article/ok\n";
$t('robots: longest match and per-bot groups', App\Analyzer\GeoAnalyzer::allowed($rb, 'Googlebot', '/article/x') && !App\Analyzer\GeoAnalyzer::allowed($rb, 'GPTBot', '/article/x')
    && !App\Analyzer\GeoAnalyzer::allowed($rb, 'Bingbot', '/article/x') && App\Analyzer\GeoAnalyzer::allowed($rb, 'Bingbot', '/article/ok') && !App\Analyzer\GeoAnalyzer::allowed($rb, 'Googlebot', '/admin/x'));
// score: n/a never counts as passed
$s = Analyzer::score([App\Analyzer\Check::make('images', 'x', 'X', 'na', 3, 'high', '', ''), App\Analyzer\Check::make('links', 'y', 'Y', 'fail', 1, 'low', '', '')]);
$t('score: n/a category is excluded, failing category is 0', $s['categories']['images']['score'] === null && $s['overall'] === 0);
// PDF
$id = App\Analyzer\Reports::save(Analyzer::paste($page(), $kw, false), null);
$pdf = App\Analyzer\Reports::pdf((array) App\Analyzer\Reports::find($id));
App\Analyzer\Reports::delete($id);
$t('PDF export is a PDF document', str_starts_with($pdf, '%PDF-1.4') && str_contains($pdf, '%%EOF') && preg_match('/\/Count (\d+)/', $pdf, $mm) === 1, strlen($pdf) . ' bytes, ' . ($mm[1] ?? '?') . ' page(s)');

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
