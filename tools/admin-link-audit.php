<?php

declare(strict_types=1);

/**
 * Admin link audit: signs in, opens every admin page reachable from the dashboard (links, pagination, filters, tabs,
 * breadcrumbs, edit / view buttons), and reports
 *   - links that answer 4xx / 5xx (and redirects that end on one),
 *   - form actions, data-endpoint / fetch() targets in the HTML and the admin JavaScript that point to missing files,
 *   - PHP warnings, notices or fatal errors printed into a page,
 *   - pages that take longer than 3 s.
 * Only GET requests are made. Links that could change something (sign out, delete, trash, empty, export, download,
 * restore, toggle, ?action=) are not followed, so it is safe on a copy; run it on a test copy anyway.
 *
 *   php tools/admin-link-audit.php --base=http://127.0.0.1:8188 --user=admin --pass=… [--max=600]
 * Exit 1 when a problem is found.
 */
if (PHP_SAPI !== 'cli') { exit(2); }
$o = getopt('', ['base:', 'user:', 'pass:', 'max:']);
$base = rtrim((string) ($o['base'] ?? ''), '/');
if ($base === '' || !isset($o['user'], $o['pass'])) { fwrite(STDERR, "usage: php tools/admin-link-audit.php --base=URL --user=U --pass=P\n"); exit(2); }
$max = (int) ($o['max'] ?? 600);
$root = dirname(__DIR__);
$jar = tempnam(sys_get_temp_dir(), 'ala');
$req = static function (string $url, ?array $post = null) use ($jar): array {
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60, CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar,
        CURLOPT_HEADER => false] + ($post !== null ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)] : []));
    $t = microtime(true);
    $body = (string) curl_exec($c);
    $r = ['code' => (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), 'loc' => (string) curl_getinfo($c, CURLINFO_REDIRECT_URL), 'body' => $body, 'ms' => (int) ((microtime(true) - $t) * 1000),
          'type' => (string) curl_getinfo($c, CURLINFO_CONTENT_TYPE)];
    curl_close($c);
    return $r;
};
$p = $req($base . '/admin/login.php');
preg_match('/name="_csrf" value="([^"]+)"/', $p['body'], $m);
$req($base . '/admin/login.php', ['_csrf' => $m[1] ?? '', 'identifier' => $o['user'], 'password' => $o['pass']]);
if ($req($base . '/admin/index.php')['code'] !== 200) { fwrite(STDERR, "Could not sign in.\n"); exit(2); }

$unsafe = '#logout|delete|(?<!media-)trash|empty|purge|export|download|restore|toggle|approve|reject|publish|revoke|[?&]action=|[?&]do=|[?&]run=#i';
$queue = ['/admin/index.php' => 'start'];
$seen = [];
$problems = [];
$endpoints = [];
$pages = 0;
$variants = [];
$norm = static function (string $href, string $from) use ($base): ?string {
    $href = html_entity_decode(trim($href), ENT_QUOTES | ENT_HTML5);
    if ($href === '' || $href[0] === '#' || preg_match('#^(mailto:|tel:|javascript:|data:)#i', $href)) { return null; }
    if (str_starts_with($href, $base)) { $href = substr($href, strlen($base)) ?: '/'; }
    elseif (preg_match('#^https?://#i', $href)) { return null; }                          // other sites
    if ($href[0] !== '/') { $href = rtrim(dirname($from), '/') . '/' . $href; }       // relative to the page
    $href = (string) preg_replace('/#.*$/', '', $href);
    while (preg_match('#/[^/]+/\.\./#', $href)) { $href = (string) preg_replace('#/[^/]+/\.\./#', '/', $href, 1); }
    return str_starts_with($href, '/admin/') ? $href : null;
};
while ($queue !== [] && $pages < $max) {
    $url = (string) array_key_first($queue);
    $from = $queue[$url];
    unset($queue[$url]);
    if (isset($seen[$url])) { continue; }
    $seen[$url] = true;
    $r = $req($base . $url);
    $pages++;
    if ($r['code'] >= 300 && $r['code'] < 400) {
        $to = $norm($r['loc'], $url);
        if ($to !== null && !isset($seen[$to])) { $queue[$to] = $url; }
        if (str_contains($r['loc'], 'login.php')) { $problems[] = "redirected to sign-in (session lost?): $url (linked from $from)"; }
        continue;
    }
    if ($r['code'] >= 400) { $problems[] = "HTTP {$r['code']}: $url (linked from $from)"; continue; }
    if ($r['ms'] > 3000) { $problems[] = "slow ({$r['ms']} ms): $url"; }
    if (!str_contains($r['type'], 'html')) { continue; }
    if (preg_match('#<b>(Warning|Notice|Deprecated|Fatal error|Parse error)</b>:|(Warning|Notice|Deprecated|Fatal error): .+ in /.+ on line \d+#', $r['body'], $pm)) {
        $problems[] = "PHP {$pm[1]}{$pm[2]} printed on $url";
    }
    if (preg_match_all('#<a\b[^>]*\bhref="([^"]+)"#i', $r['body'], $mm)) {
        foreach ($mm[1] as $h) {
            $n = $norm($h, $url);
            if ($n === null || isset($seen[$n]) || isset($queue[$n])) { continue; }
            $path = (string) strtok($n, '?') . (preg_match('/[?&]tab=([a-z0-9_-]+)/', $n, $tm) ? '#' . $tm[1] : '');   // every tab of a screen
            $variants[$path] = ($variants[$path] ?? 0) + 1;
            if ($variants[$path] > 4) { continue; }            // a few filters / pages / ids per screen are enough
            if (preg_match($unsafe, $n)) { $endpoints[(string) strtok((string) strtok($n, '#'), '?')] = $url; continue; }   // not opened, but the file must exist
            $queue[$n] = $url;
        }
    }
    foreach (['#<form\b[^>]*\baction="([^"]*)"#i', '#\bdata-(?:endpoint|api|url|action)="([^"]+)"#i', '#<script\b[^>]*\bsrc="([^"]+)"#i', '#<link\b[^>]*\bhref="([^"]+\.css[^"]*)"#i'] as $rx) {
        if (preg_match_all($rx, $r['body'], $mm)) {
            foreach ($mm[1] as $h) {
                if ($h === '') { continue; }
                $n = str_starts_with($h, $base) ? substr($h, strlen($base)) : $h;
                if (preg_match('#^https?://#', $n)) { continue; }
                if ($n[0] !== '/') { $n = rtrim(dirname($url), '/') . '/' . $n; }
                $endpoints[(string) strtok((string) strtok($n, '#'), '?')] = $url;
            }
        }
    }
}
// endpoints named in the admin JavaScript (fetch('x.php'), url: 'x.php', '…-api.php')
foreach (glob($root . '/admin/*.js') ?: [] as $js) {
    if (preg_match_all("#['\"]([a-z0-9_-]+\\.php)(?:[?'\"])#i", (string) file_get_contents($js), $mm)) {
        foreach ($mm[1] as $f) { $endpoints['/admin/' . $f] = 'admin/' . basename($js); }
    }
}
foreach ($endpoints as $e => $where) {
    $file = $root . $e;
    if (str_starts_with($e, '/admin/') || str_starts_with($e, '/assets/')) {
        if (!is_file($file) && !is_dir($file)) { $problems[] = "missing file $e (used by $where)"; }
    }
}
// admin screens (files that render the admin layout) that no link reaches: hidden or orphaned modules
$reached = [];
foreach (array_keys($seen) as $u) { $reached[basename((string) strtok($u, '?'))] = true; }
$unlinked = [];
foreach (glob($root . '/admin/*.php') ?: [] as $f) {
    if (str_contains((string) file_get_contents($f), "includes/head.php") && !isset($reached[basename($f)])) { $unlinked[] = basename($f); }
}
@unlink($jar);
echo count($reached) . ' distinct admin screens reached' . ($unlinked ? '; not linked from any reached page: ' . implode(', ', $unlinked) : '; every admin screen is linked') . "\n";
echo "Admin link audit: $pages pages opened, " . count($endpoints) . " form / script / API targets checked\n";
foreach (array_unique($problems) as $pr) { echo "  PROBLEM $pr\n"; }
echo count(array_unique($problems)) === 0 ? "No problems found.\n" : count(array_unique($problems)) . " problem(s).\n";
exit($problems === [] ? 0 : 1);
