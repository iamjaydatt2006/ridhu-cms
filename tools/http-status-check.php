<?php

declare(strict_types=1);

/**
 * Checks that error responses carry the right HTTP status and headers (no soft 404s,
 * no redirects, noindex, Retry-After). Run against a running site:
 *   php tools/http-status-check.php http://127.0.0.1:8099 [--json]
 * Exit code 1 when a check fails. Admin → Error Pages runs the same checks.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/includes/bootstrap.php';

$base = rtrim((string) ($argv[1] ?? base_url()), '/');
$json = in_array('--json', $argv, true);
$results = App\ErrorChecks::run($base);
if ($json) {
    echo json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
} else {
    foreach ($results['checks'] as $c) {
        printf("%-7s %-46s expected %s, got %s%s\n", strtoupper($c['state']), $c['name'], $c['expect'], $c['got'], $c['note'] !== '' ? '  (' . $c['note'] . ')' : '');
    }
    printf("\n%d passed, %d failed, %d not tested\n", $results['pass'], $results['fail'], $results['skip']);
}
exit($results['fail'] > 0 ? 1 : 0);
