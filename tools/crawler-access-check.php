<?php

declare(strict_types=1);

/**
 * Asks for robots.txt, the sitemap index and every sitemap it lists as an ordinary visitor, Googlebot and Bingbot, and prints
 * the status each gets. Run it from a machine OUTSIDE the host (your laptop, a CI runner): from the server itself the request
 * never passes the CDN or the host's firewall, which is where an unexplained 403 comes from.
 *
 *   php tools/crawler-access-check.php https://theridhutimes.com
 *
 * It sends the User-Agent that a crawler sends, nothing else. A firewall that verifies crawlers by address (Cloudflare "Verified
 * Bots", Google's published ranges) will refuse this test from your address even though the real crawler is let in: that is a
 * correct result, not a fault. The report therefore says which layer answered (the headers `server`, `cf-ray`, `x-ridhu-*`):
 * an answer with no `X-Request-Id` header did not come from this application.
 * Exit code: 0 when every address answered 200 for the ordinary visitor, 1 otherwise, 2 for wrong usage.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$base = rtrim((string) ($argv[1] ?? ''), '/');
if (!preg_match('#^https://[a-z0-9.-]+$#i', $base)) {
    fwrite(STDERR, "Usage: php tools/crawler-access-check.php https://example.com\n");
    exit(2);
}
$agents = [
    'visitor'   => 'Mozilla/5.0 (X11; Linux x86_64) CrawlerAccessCheck/1.0',
    'googlebot' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
    'bingbot'   => 'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)',
];

/** @return array{code:int,headers:array<string,string>,body:string} */
$fetch = static function (string $url, string $agent): array {
    $ctx = stream_context_create(['http' => ['method' => 'GET', 'header' => "User-Agent: $agent\r\nAccept: */*\r\n", 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 15]]);
    $body = @file_get_contents($url, false, $ctx);
    $headers = [];
    $code = 0;
    foreach ((array) ($http_response_header ?? []) as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $line, $m)) {
            $code = (int) $m[1];
        } elseif (str_contains((string) $line, ':')) {
            [$k, $v] = explode(':', (string) $line, 2);
            $headers[strtolower(trim($k))] = trim($v);
        }
    }
    return ['code' => $code, 'headers' => $headers, 'body' => $body === false ? '' : $body];
};

$urls = ['/robots.txt', '/sitemap.xml'];
$index = $fetch($base . '/sitemap.xml', $agents['visitor']);
if ($index['code'] === 200 && preg_match_all('#<loc>\s*' . preg_quote($base, '#') . '(/[^<\s]+)\s*</loc>#', $index['body'], $m)) {
    $urls = array_values(array_unique(array_merge($urls, array_slice($m[1], 0, 40))));
}
$failed = false;
printf("%-34s %-10s %-5s %-12s %s\n", 'address', 'as', 'code', 'layer', 'note');
foreach ($urls as $path) {
    foreach ($agents as $who => $agent) {
        $r = $fetch($base . $path, $agent);
        $layer = isset($r['headers']['x-request-id']) || isset($r['headers']['x-ridhu-cache']) || isset($r['headers']['x-ridhu-route']) ? 'application' : (isset($r['headers']['cf-ray']) ? 'cloudflare' : 'host/other');
        $note = $r['code'] === 200 ? '' : ($r['code'] === 403 && $layer !== 'application' ? 'refused before the application (firewall, CDN or host)' : '');
        printf("%-34s %-10s %-5d %-12s %s\n", $path, $who, $r['code'], $layer, $note);
        $failed = $failed || ($who === 'visitor' && $r['code'] !== 200);
    }
}
exit($failed ? 1 : 0);
