<?php

declare(strict_types=1);

/**
 * Validate every generated sitemap and feed against the protocol rules (App\SeoValidator).
 *   php tools/sitemap-validate.php           exit 0 = no errors (warnings allowed)
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/includes/bootstrap.php';

App\Sitemap::regenerate();
$r = App\SeoValidator::run(false);
foreach ($r['issues'] as $i) {
    echo str_pad(strtoupper($i['level']), 8) . $i['where'] . ' — ' . $i['msg'] . PHP_EOL;
}
echo ($r['ok'] ? 'OK' : 'FAIL') . "    {$r['checked']} files, {$r['errors']} error(s), {$r['warnings']} warning(s)" . PHP_EOL;
exit($r['ok'] ? 0 : 1);
