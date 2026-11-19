<?php

declare(strict_types=1);

/**
 * Internal link, asset and page audit (App\SiteCrawler + App\PageAudit).
 *
 *   php tools/site-crawl.php http://127.0.0.1:8099 [--max=3000] [--audit] [--external] [--json=report.json]
 *
 * --audit     also run the metadata / structured-data checks on every page
 * --external  also check images on other hosts (slow: one request each, retried when rate-limited)
 * Exit code 0 = no problems.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/includes/bootstrap.php';

$opts = [];
$base = 'http://127.0.0.1:8099';
foreach (array_slice($argv, 1) as $a) {          // options may come before or after the base URL
    if (preg_match('/^--(max|json)=(.+)$/', $a, $m)) { $opts[$m[1]] = $m[2]; }
    elseif (in_array($a, ['--audit', '--external'], true)) { $opts[substr($a, 2)] = true; }
    else { $base = $a; }
}
$r = App\SiteCrawler::run($base, ['max' => (int) ($opts['max'] ?? 3000), 'audit' => !empty($opts['audit']), 'external' => !empty($opts['external'])]);
$codes = array_count_values($r['pages']);
ksort($codes);
echo 'Pages crawled: ' . count($r['pages']) . ' (' . implode(', ', array_map(static fn ($c, $n) => "$c: $n", array_keys($codes), $codes)) . ')' . ($r['audited'] ? ", audited: {$r['audited']}" : '') . "\n";
echo 'Assets checked: ' . $r['assets'] . (!empty($opts['external']) ? ', external images checked: ' . $r['external'] : '') . "\n";
echo 'Problems: ' . count($r['problems']) . "\n";
foreach ($r['problems'] as [$k, $u, $d]) {
    echo str_pad($k, 22) . ' ' . $u . ($d !== '' ? '  — ' . $d : '') . "\n";
}
if (!empty($opts['json'])) {
    file_put_contents((string) $opts['json'], json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}
exit($r['problems'] === [] ? 0 : 1);
