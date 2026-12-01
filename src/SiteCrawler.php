<?php

declare(strict_types=1);

namespace App;

/**
 * Internal crawler: starts at the home page, the archive directories, robots.txt and every sitemap URL,
 * follows internal <a href> links (header, footer, drawer, cards, breadcrumbs, pagination), checks local
 * images, stylesheets and scripts, and runs PageAudit on every HTML page. Reports non-200 pages, redirect
 * chains and loops, broken assets, canonical mismatches and the structured-data / metadata findings.
 * Used by tools/site-crawl.php and Admin → SEO → SEO Audit (results stored in the setting seo_crawl_last).
 */
final class SiteCrawler
{
    /**
     * Pacing and protection of the live site (every crawled page is a full PHP request on a shared host):
     *   delay_ms   pause before each request (default 250 ms, so about 4 pages a second at most)
     *   stop_after consecutive failed answers (no answer or 5xx) after which the crawl stops instead of adding load to a struggling site (default 5)
     *
     * @param array{max?:int,seconds?:int,external?:bool,audit?:bool,host?:string,delay_ms?:int,stop_after?:int} $o
     * @return array{pages:array<string,int>,problems:list<array{0:string,1:string,2:string}>,assets:int,external:int,titles:array,descs:array,audited:int,seconds:float,complete:bool,stopped:string}
     */
    public static function run(string $base, array $o = []): array
    {
        if (!Http::curlUsable()) {
            throw new \RuntimeException('The site crawler needs PHP cURL (missing or disabled on this server).');
        }
        $start = microtime(true);
        $base = rtrim($base, '/');
        $max = (int) ($o['max'] ?? 3000);
        $limit = (int) ($o['seconds'] ?? 0);
        $host = (string) parse_url($base, PHP_URL_HOST);
        $prodHosts = array_filter([(string) ($o['host'] ?? ''), (string) parse_url(Seo::origin(), PHP_URL_HOST)]);
        $local = static function (string $u) use ($base, $prodHosts): string {   // canonical/sitemap URLs on the public host → the server under test
            foreach ($prodHosts as $h) {
                $u = (string) preg_replace('#^https?://' . preg_quote($h, '#') . '(?=/|$)#', $base, $u);
            }
            return $u;
        };
        $delay = max(0, (int) ($o['delay_ms'] ?? 250)) * 1000;
        $stopAfter = max(1, (int) ($o['stop_after'] ?? 5));
        $failStreak = 0;
        $stopped = '';
        $get = static function (string $url, bool $body = true) use ($delay, $stopAfter, &$failStreak, &$stopped): array {
            if ($stopped !== '') {
                return [0, '', '', ''];
            }
            if ($delay > 0) {
                usleep($delay);
            }
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
                CURLOPT_NOBODY => !$body, CURLOPT_USERAGENT => 'RidhuSiteCrawl/1.0', CURLOPT_ENCODING => '']);
            $html = (string) curl_exec($ch);
            $info = curl_getinfo($ch);
            curl_close($ch);
            $code = (int) $info['http_code'];
            $failStreak = ($code === 0 || $code >= 500) ? $failStreak + 1 : 0;
            if ($failStreak >= $stopAfter) {
                $stopped = $failStreak . ' requests in a row got no answer or a server error (last: ' . ($code ?: 'no response') . '); stopped to avoid loading a struggling site';
            }
            return [$code, (string) ($info['redirect_url'] ?? ''), $html, (string) ($info['content_type'] ?? '')];
        };
        $norm = static function (string $href, string $from) use ($base, $host, $local): ?string {
            $href = html_entity_decode(trim($href), ENT_QUOTES | ENT_HTML5);
            if ($href === '' || preg_match('#^(mailto:|tel:|javascript:|data:|\#|whatsapp:|sms:)#i', $href)) {
                return null;
            }
            if (str_starts_with($href, '//')) {
                $href = 'http:' . $href;
            } elseif (str_starts_with($href, '/')) {
                $href = $base . $href;
            } elseif (!preg_match('#^https?://#i', $href)) {
                $href = $base . preg_replace('#[^/]*$#', '', (string) parse_url($from, PHP_URL_PATH)) . $href;
            }
            $href = $local($href);
            $p = parse_url($href);
            if (($p['host'] ?? '') !== $host) {
                return null;
            }
            $u = $base . ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
            return preg_match('#^' . preg_quote($base, '#') . '/(admin|api)(/|$)#', $u) ? null : $u;   // login required
        };

        $queue = [$base . '/', $base . '/article/', $base . '/category/', $base . '/tag/', $base . '/robots.txt', $base . '/sitemap/', $base . '/search?q=news', $base . '/web-stories/', $base . '/no-such-page-' . substr(md5((string) mt_rand()), 0, 6)];
        [$c, , $xml] = $get($base . '/sitemap.xml');
        if ($c === 200 && preg_match_all('#<loc>([^<]+)</loc>#', $xml, $m)) {
            foreach ($m[1] as $child) {
                [, , $cx] = $get($local(html_entity_decode($child)));
                preg_match_all('#<loc>([^<]+)</loc>#', $cx, $mm);
                foreach ($mm[1] as $u) {
                    $queue[] = $local(html_entity_decode($u));
                }
            }
        }
        $seen = $pages = $assets = $from = $external = $titles = $descs = [];
        $problems = [];
        $audited = 0;
        while ($queue !== [] && $stopped === '' && count($pages) < $max && ($limit === 0 || microtime(true) - $start < $limit)) {
            $url = array_shift($queue);
            if (isset($seen[$url])) {
                continue;
            }
            $seen[$url] = true;
            [$code, $loc, $html, $type] = $get($url);
            $chain = [];
            $hop = $url;
            while (in_array($code, [301, 302, 307, 308], true) && count($chain) < 6) {
                $chain[] = $code . ' ' . $hop;
                $next = $norm($loc, $hop);
                if ($next === null) { break; }
                if (in_array($next, array_map(static fn ($c) => substr($c, 4), $chain), true)) { $problems[] = ['loop', $url, implode(' → ', $chain)]; break; }
                $hop = $next;
                [$code, $loc, $html, $type] = $get($hop);
            }
            if (count($chain) > 1) {
                $problems[] = ['redirect-chain', $url, implode(' → ', $chain) . ' → ' . $code . ' ' . $hop];
            }
            $pages[$url] = $code;
            $isProbe404 = str_contains($url, '/no-such-page-');
            if ($isProbe404 ? $code !== 404 : $code !== 200) {
                $problems[] = ['status-' . $code, $url, $isProbe404 ? 'a missing page must answer 404' : 'linked from ' . implode(', ', array_slice(array_keys($from[$url] ?? []), 0, 3))];
                continue;
            }
            if (!str_contains($type, 'html') || $isProbe404) {
                continue;
            }
            $path = (string) parse_url($hop, PHP_URL_PATH) . (parse_url($hop, PHP_URL_QUERY) ? '?' . parse_url($hop, PHP_URL_QUERY) : '');
            if (!empty($o['audit'])) {
                $res = PageAudit::inspect($html, $path);
                $audited++;
                foreach ($res['findings'] as [$lvl, $msg]) {
                    $problems[] = [$lvl === 'ERROR' ? 'seo-error' : 'seo-warning', $hop, $msg];
                }
                if (!$res['noindex']) {
                    $titles[$res['title']][$path] = $path;   // keyed: a redirect to an already crawled page is not a duplicate
                    if ($res['description'] !== '') { $descs[$res['description']][$path] = $path; }
                }
                if ($res['canonical'] !== '' && !$res['noindex'] && rtrim($local($res['canonical']), '/') !== rtrim($hop, '/')) {
                    $problems[] = ['canonical-differs', $hop, $res['canonical']];
                }
            }
            preg_match_all('#<a\s[^>]*href="([^"]+)"#i', $html, $am);
            foreach ($am[1] as $h) {
                $u = $norm($h, $hop);
                if ($u !== null) {
                    $from[$u][$hop] = true;
                    if (!isset($seen[$u])) { $queue[] = $u; }
                }
            }
            preg_match_all('#<(img|script|source|link)\s([^>]*)>#i', $html, $tm, PREG_SET_ORDER);
            foreach ($tm as $t) {
                $list = [];
                if (strtolower($t[1]) === 'link') {
                    if (!preg_match('#rel="(stylesheet|icon|preload|apple-touch-icon|manifest|modulepreload)"#i', $t[2]) || !preg_match('#href="([^"]+)"#', $t[2], $hm)) { continue; }
                    $list[] = $hm[1];
                } else {
                    if (preg_match('#\ssrc="([^"]+)"#', ' ' . $t[2], $hm)) { $list[] = $hm[1]; }
                    if (preg_match('#srcset="([^"]+)"#', $t[2], $ss)) {
                        foreach (explode(',', $ss[1]) as $x) { $list[] = preg_split('/\s+/', trim($x))[0]; }
                    }
                }
                foreach ($list as $a) {
                    $u = $norm($a, $hop);
                    if ($u !== null) { $assets[$u][$hop] = true; }
                    elseif (preg_match('#^https?://#i', $a)) { $external[$a][$hop] = true; }
                }
            }
        }
        foreach ($assets as $u => $refs) {
            if ($stopped !== '' || ($limit !== 0 && microtime(true) - $start >= $limit)) {
                break;
            }
            [$code] = $get($u, false);
            if ($code !== 200) {
                $problems[] = ['asset-' . $code, $u, 'used on ' . implode(', ', array_slice(array_keys($refs), 0, 3))];
            }
        }
        if (!empty($o['external'])) {
            foreach ($external as $u => $refs) {
                $ch = curl_init($u);
                curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 15, CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4, CURLOPT_USERAGENT => 'Mozilla/5.0 RidhuSiteCrawl/1.0']);
                curl_exec($ch);
                $c = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                for ($try = 0; $c === 429 && $try < 3; $try++) {   // rate-limited, not broken
                    sleep(2 + $try * 2);
                    curl_exec($ch);
                    $c = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                }
                usleep(300000);
                if ($c !== 200) {
                    $problems[] = ['external-' . $c, $u, 'used on ' . implode(', ', array_slice(array_keys($refs), 0, 2))];
                }
            }
        }
        foreach ($titles as $t => $ps) {
            if (count($ps) > 1) { $problems[] = ['duplicate-title', implode(', ', array_slice($ps, 0, 3)), count($ps) . ' pages: ' . $t]; }
        }
        foreach ($descs as $d => $ps) {
            if (count($ps) > 1) { $problems[] = ['duplicate-description', implode(', ', array_slice($ps, 0, 3)), count($ps) . ' pages']; }
        }
        return ['pages' => $pages, 'problems' => $problems, 'assets' => count($assets), 'external' => count($external), 'titles' => count($titles),
                'descs' => count($descs), 'audited' => $audited, 'seconds' => round(microtime(true) - $start, 1), 'complete' => $queue === [] && $stopped === '', 'stopped' => $stopped];
    }
}
