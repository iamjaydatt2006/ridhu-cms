<?php

declare(strict_types=1);

/**
 * Page-cost measurement harness (1.9.1 WP-A): per URL type, records SQL statements, PDO connections,
 * HTTP status and time — cold (first request) and warm (repeat). Reads the site's own DbStats log lines
 * (storage/logs/dbstats-*.log), so it adds no instrumentation to the measured requests.
 *
 *   php tools/perf-probe.php [base URL] [--rounds=N]
 *
 * Run it against a disposable copy (demo data or a scaled synthetic copy). It only reads.
 */
if (PHP_SAPI !== 'cli') { exit(2); }
$base = rtrim((string) ($argv[1] ?? 'http://127.0.0.1:8099'), '/');
$rounds = 3;
foreach ($argv as $a) { if (str_starts_with($a, '--rounds=')) { $rounds = max(2, (int) substr($a, 9)); } }

require dirname(__DIR__) . '/includes/bootstrap.php';
use App\Database;

$statsFile = static function (): array {
    $files = glob(dirname(__DIR__) . '/storage/logs/dbstats-*.log') ?: [];
    usort($files, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
    return $files;
};
$readStats = static function () use ($statsFile): array {
    $out = [];
    foreach ($statsFile() as $f) {
        foreach ((array) @file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
            $p = explode('|', $l);
            if (count($p) >= 14) { $out[] = ['t' => (int) $p[0], 'outcome' => $p[1], 'conn' => (int) $p[2], 'queries' => (int) $p[6], 'cache' => $p[9], 'endpoint' => $p[11], 'status' => (int) $p[12]]; }
        }
    }
    return $out;
};

$slug = (string) Database::scalar("SELECT slug FROM articles WHERE status = 'published' ORDER BY id LIMIT 1");
$cat = (string) Database::scalar('SELECT slug FROM categories WHERE is_active = 1 ORDER BY id LIMIT 1');
$tag = (string) Database::scalar('SELECT t.slug FROM tags t JOIN article_tag x ON x.tag_id = t.id GROUP BY t.id ORDER BY COUNT(*) DESC LIMIT 1');
$author = (string) Database::scalar("SELECT author_slug FROM users WHERE author_slug <> '' AND author_public = 1 LIMIT 1");
$live = (string) Database::scalar("SELECT slug FROM articles WHERE type = 'live_blog' AND status = 'published' LIMIT 1");

$urls = [
    'home' => '/',
    'article' => '/article/' . $slug,
    'article-dir' => '/article/',
    'category' => '/category/' . $cat,
    'category-p2' => '/category/' . $cat . '?page=2',
    'tag' => $tag !== '' ? '/tag/' . $tag : '/tag/',
    'tag-p2' => $tag !== '' ? '/tag/' . $tag . '?page=2' : '/tag/?page=2',
    'tag-404' => '/tag/no-such-tag-xyz',
    'author' => $author !== '' ? '/author/' . $author : '/author/',
    'live-index' => '/live/',
    'live-post' => $live !== '' ? '/live/' . $live : '/live/',
    'stories' => '/web-stories/',
    'feed' => '/feed.php',
    'sitemap' => '/sitemap.xml',
    'robots' => '/robots.txt',
    'search' => '/search?q=test',
    '404' => '/no-such-page-xyz',
];
$urls = array_filter($urls, static fn (string $u): bool => $u !== '');

$get = static function (string $path) use ($base): array {
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (X11; Linux) PerfProbe']);
    $t0 = microtime(true);
    $raw = (string) curl_exec($ch);
    $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $r = ['code' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'time' => microtime(true) - $t0, 'headers' => substr($raw, 0, $hs)];
    curl_close($ch);
    return $r;
};

echo "Ridhu CMS perf probe — $base (rounds=$rounds)\n";
echo str_pad('URL', 14) . str_pad('path', 38) . str_pad('status', 8) . str_pad('cold q/conn', 14) . str_pad('warm q/conn', 14) . "cache\n";
foreach ($urls as $label => $path) {
    $t0 = time();
    $cold = $get($path);
    $warm = [$cold];
    for ($i = 1; $i < $rounds; $i++) { $warm[] = $get($path); }
    usleep(400000);                                   // let the DbStats shutdown lines land
    $rows = array_values(array_filter($readStats(), static fn (array $r): bool => $r['t'] >= $t0));
    $q = static fn (array $r): string => (string) ($r['queries'] ?? '?') . '/' . (string) ($r['conn'] ?? '?');
    $coldRow = $rows[0] ?? [];
    $warmRow = $rows[count($rows) - 1] ?? [];
    $cache = preg_match('/X-Ridhu-Cache: (\S+)/', $warm[count($warm) - 1]['headers'] ?? '', $m) ? $m[1] : '-';
    echo str_pad((string) $label, 14) . str_pad((string) $path, 38) . str_pad((string) $cold['code'], 8)
        . str_pad($q($coldRow), 14) . str_pad($q($warmRow), 14) . $cache . "\n";
}
echo "\nNote: one DbStats line per request; a cache HIT writes conn=0 queries=0 (no database touched).\n";
