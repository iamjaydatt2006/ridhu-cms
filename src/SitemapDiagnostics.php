<?php

declare(strict_types=1);

namespace App;

/**
 * Admin → SEO → Sitemap Manager → Diagnostics: is /sitemap.xml really reachable and correct for crawlers?
 *
 * The public endpoints (/sitemap.xml, its first file, /robots.txt) are requested over HTTP like a crawler would
 * (App\Http: cURL or PHP streams). The content of every file is checked from the generated files themselves (no size
 * limit, no network): URL count, duplicates, invalid or foreign URLs, http on an https site, missing lastmod, the
 * protocol limits. Each check has a status (ok, warn, fail, skip), what was found and what to do.
 */
final class SitemapDiagnostics
{
    public const LABELS = [
        'endpoint' => 'Sitemap address', 'content_type' => 'Content type', 'served_by' => 'Answered by', 'xml' => 'XML validity',
        'child' => 'Sitemap files reachable', 'domain' => 'Canonical domain', 'urls' => 'URLs', 'duplicates' => 'Duplicate URLs',
        'invalid' => 'Invalid URLs', 'lastmod' => 'lastmod values', 'limits' => 'Protocol limits', 'robots' => 'robots.txt',
        'rewrite' => 'Rewrite configuration', 'static' => 'Static copies',
    ];

    /** @return array{at:string,origin:string,checks:array<string,array{0:string,1:string,2:string}>} status, detail, fix */
    public static function run(): array
    {
        $origin = Seo::origin();
        $host = strtolower((string) parse_url($origin, PHP_URL_HOST));
        $https = str_starts_with($origin, 'https://');
        $c = [];
        $set = static function (string $k, string $st, string $detail, string $fix = '') use (&$c): void { $c[$k] = [$st, $detail, $fix]; };
        $frontFix = 'The web server answered without running the CMS. On cPanel this is usually nginx (or LiteSpeed / a CDN) serving .xml files itself: '
            . 'turn on “Static copies” below (the CMS then writes the sitemap files into the website folder), or ask the host to pass .xml and .txt requests to Apache. '
            . 'With your own nginx, add the sitemap rules from INSTALL.md §6.';

        // ---- 1. the public endpoint, as a crawler sees it
        $url = $origin . '/sitemap.xml';
        $r = null;
        $hops = [];
        for ($i = 0; $i < 4; $i++) {
            $r = Http::get($url, 'GET', 15);
            if ($r === null || $r['code'] < 300 || $r['code'] >= 400 || empty($r['headers']['location'])) { break; }
            $hops[] = $r['code'] . ' → ' . $r['headers']['location'];
            $url = Http::resolve($url, $r['headers']['location']);
        }
        $body = $r['body'] ?? '';
        $ours = ($r['headers']['x-ridhu-sitemap'] ?? '') === 'generated';
        $static = !$ours && str_contains($body, '<?ridhu-generated');
        if ($r === null) {
            $set('endpoint', 'skip', 'The server could not request ' . $origin . '/sitemap.xml itself (' . Http::lastError() . ').',
                'Many hosts block requests to their own address. Open ' . $origin . '/sitemap.xml in a browser, or test it in Google Search Console. The file checks below still ran.');
        } elseif ($r['code'] !== 200) {
            $set('endpoint', 'fail', 'HTTP ' . $r['code'] . ($hops ? ' after ' . implode(', ', $hops) : '') . ($ours ? ' (from the CMS)' : ' (not from the CMS)'),
                $r['code'] === 404 && !$ours && !str_contains($body, 'Sitemap not found') ? $frontFix
                    : ($r['code'] >= 500 ? 'Look at the PHP error log and Admin → System → Health; the generator failed.' : 'Regenerate the sitemaps below, then run the diagnostics again.'));
        } else {
            $set('endpoint', $hops ? 'warn' : 'ok', 'HTTP 200 at ' . $url . ($hops ? ' after ' . implode(', ', $hops) : ''),
                $hops ? 'Submit ' . $url . ' to search engines (the address that answers without a redirect), or fix the site address in Settings.' : '');
            $type = (string) ($r['headers']['content-type'] ?? '');
            $set('content_type', preg_match('#^(application|text)/xml#i', $type) ? 'ok' : 'fail', $type !== '' ? $type : 'none',
                'The sitemap must be sent as application/xml. If a static copy is served, add “AddType application/xml .xml” for Apache or check the host\'s MIME settings.');
            $set('served_by', $ours ? 'ok' : ($static ? 'warn' : 'warn'), $ours ? 'The CMS (generated on request, always current)' : ($static ? 'A static copy written by the CMS (refreshed by cron)' : 'Something else (a cache or another file)'),
                $ours ? '' : ($static ? 'Fine on hosts that serve .xml files themselves; make sure tools/cron.php runs so the copy stays current.' : 'A cache or CDN may be serving an old file: purge it, or exclude /sitemap.xml from caching.'));
            libxml_use_internal_errors(true);
            $doc = new \DOMDocument();
            $okXml = $body !== '' && $doc->loadXML($body, LIBXML_NONET);
            $root = $okXml ? $doc->documentElement : null;
            $set('xml', $okXml && $root !== null && in_array($root->localName, ['sitemapindex', 'urlset'], true) && $root->namespaceURI === 'http://www.sitemaps.org/schemas/sitemap/0.9' ? 'ok' : 'fail',
                $okXml ? ($root !== null ? '<' . $root->localName . '> in ' . (string) $root->namespaceURI : 'empty document') : 'Not well-formed: ' . trim((string) (libxml_get_errors()[0]->message ?? 'unknown error')),
                'Something adds output to the XML (a PHP warning, a plugin, a BOM in a PHP file). See the PHP error log.');
            libxml_clear_errors();
            // first listed file (proves section files are reachable too)
            if ($okXml && $root !== null && $root->localName === 'sitemapindex') {
                $first = trim((string) ($doc->getElementsByTagName('loc')->item(0)?->textContent ?? ''));
                if ($first !== '') {
                    $cr = Http::get($first, 'HEAD', 10);
                    $set('child', $cr !== null && $cr['code'] === 200 ? 'ok' : 'fail', basename((string) parse_url($first, PHP_URL_PATH)) . ': ' . ($cr === null ? 'no answer (' . Http::lastError() . ')' : 'HTTP ' . $cr['code']),
                        ($cr['code'] ?? 0) === 404 ? $frontFix : 'Regenerate the sitemaps and check the PHP error log.');
                }
            }
        }

        // ---- 2. content of every generated file (in-process)
        $all = [];
        $files = 0;
        $missingLastmod = 0;
        $invalid = [];
        $foreign = [];
        $plain = 0;
        $tooBig = [];
        foreach (Sitemap::plan() as $f) {
            // news, image and video sitemaps list article URLs again with their extra data (allowed by the protocol):
            // their URLs are validated, but not counted as pages or duplicates
            $extension = in_array($f['section'], ['news', 'image', 'video'], true);
            $p = Sitemap::file((string) $f['name']);
            if ($p === null || !is_file($p)) { continue; }
            $files++;
            if (filesize($p) > 52428800) { $tooBig[] = $f['name'] . ' (' . round(filesize($p) / 1048576) . ' MB)'; }
            $x = @simplexml_load_file($p, \SimpleXMLElement::class, LIBXML_NONET);
            if ($x === false) { $invalid[] = $f['name'] . ' (not well-formed)'; continue; }
            $n = 0;
            foreach ($x->url as $u) {
                $loc = trim((string) $u->loc);
                $n++;
                if (!Sitemap::validUrl($loc)) { $invalid[] = $loc; }
                elseif (strtolower((string) parse_url($loc, PHP_URL_HOST)) !== $host) { $foreign[] = $loc; }
                elseif ($https && str_starts_with($loc, 'http://')) { $plain++; }
                if ($extension) { continue; }
                $all[$loc] = ($all[$loc] ?? 0) + 1;
                if (trim((string) $u->lastmod) === '') { $missingLastmod++; }
            }
            if ($n > 50000) { $tooBig[] = $f['name'] . ' (' . number_format($n) . ' URLs)'; }
        }
        $dups = array_keys(array_filter($all, static fn (int $k): bool => $k > 1));
        $set('urls', count($all) > 0 ? 'ok' : 'warn', number_format(count($all)) . ' pages in ' . $files . ' files (home page, published articles, pages, categories, indexable tags, authors, web stories; plus the image, video and news sitemaps)',
            count($all) > 0 ? '' : 'Publish a story or regenerate the sitemaps.');
        $set('duplicates', $dups === [] ? 'ok' : 'fail', $dups === [] ? 'None' : count($dups) . ', e.g. ' . implode(', ', array_slice($dups, 0, 3)), 'Two stories or pages share a canonical address: give one of them its own slug or a canonical URL.');
        $set('invalid', $invalid === [] && $foreign === [] && $plain === 0 ? 'ok' : 'fail',
            $invalid === [] && $foreign === [] && $plain === 0 ? 'Every URL is absolute and on ' . $host . ($https ? ' over https' : '')
                : trim(($invalid ? count($invalid) . ' invalid (' . implode(', ', array_slice($invalid, 0, 2)) . ') ' : '') . ($foreign ? count($foreign) . ' on another host (' . implode(', ', array_slice($foreign, 0, 2)) . ') ' : '') . ($plain ? $plain . ' use http on an https site' : '')),
            'Set the site address (Settings → Site URL) and Admin → SEO → Canonical URL to the real domain, then regenerate.');
        $set('domain', Seo::isLocalHost($host) ? 'warn' : 'ok', 'URLs use ' . $origin . ' (from the site address and the canonical settings, never from the request\'s Host header)',
            Seo::isLocalHost($host) ? 'This is a development address; set the real domain in Settings → Site URL.' : '');
        $set('lastmod', $missingLastmod === 0 ? 'ok' : 'warn', $missingLastmod === 0 ? 'Every URL has a lastmod' : $missingLastmod . ' URLs without lastmod', 'lastmod is optional; it is missing where a page has no update time.');
        $set('limits', $tooBig === [] ? 'ok' : 'fail', $tooBig === [] ? 'Every file below 50,000 URLs and 50 MB (files are split automatically; the index lists them)' : implode(', ', $tooBig),
            'Lower “URLs per article sitemap file” below and regenerate.');

        // ---- 3. robots.txt
        $rb = Http::get($origin . '/robots.txt', 'GET', 10);
        $want = $origin . '/sitemap.xml';
        if ($rb === null) {
            $has = stripos(RobotsTxt::render(), 'Sitemap: ' . $want) !== false;
            $set('robots', $has ? 'warn' : 'fail', 'Not requested (' . Http::lastError() . '); the generated robots.txt ' . ($has ? 'declares' : 'does NOT declare') . ' ' . $want,
                $has ? 'Open ' . $origin . '/robots.txt in a browser to confirm.' : 'Add “Sitemap: {{sitemap}}” in Admin → SEO → Robots.txt.');
        } elseif (Seo::isLocalHost($host) && $rb['code'] === 200 && preg_match('#^\s*Disallow:\s*/\s*$#m', $rb['body'])) {
            $set('robots', 'warn', 'Development address: robots.txt blocks everything on purpose. On the live domain it declares Sitemap: ' . $want,
                'Nothing to do here; run the diagnostics on the live site.');
        } elseif ($rb['code'] !== 200) {
            $set('robots', 'fail', 'HTTP ' . $rb['code'], $rb['code'] === 404 ? $frontFix : 'Check the PHP error log.');
        } else {
            $has = preg_match('#^\s*Sitemap:\s*' . preg_quote($want, '#') . '\s*$#mi', $rb['body']) === 1;
            $set('robots', $has ? 'ok' : 'fail', $has ? 'Declares Sitemap: ' . $want : 'No “Sitemap: ' . $want . '” line',
                'Add “Sitemap: {{sitemap}}” in Admin → SEO → Robots.txt (it becomes this site\'s address when served). A hand-made robots.txt file in the website folder replaces the CMS\'s: delete it or add the line there.');
        }

        // ---- 4. server and rewrite configuration
        $sw = (string) ($_SERVER['SERVER_SOFTWARE'] ?? (PHP_SAPI === 'cli' ? 'command line' : 'unknown'));
        $ht = (string) @file_get_contents(APP_ROOT . '/.htaccess');
        $rule = str_contains($ht, 'sitemap.php?file=');
        $mods = \function_exists('apache_get_modules') ? apache_get_modules() : null;
        $rewriteMod = $mods === null ? null : in_array('mod_rewrite', $mods, true);
        if (stripos($sw, 'nginx') !== false) {
            $set('rewrite', 'warn', 'nginx (' . $sw . '): .htaccess is not read.', 'Add the sitemap and robots.txt rules from INSTALL.md §6 to the server block, or turn on Static copies.');
        } else {
            $set('rewrite', $rule && $rewriteMod !== false ? 'ok' : 'fail',
                ($rule ? '.htaccess has the sitemap rule' : '.htaccess is missing the sitemap rule') . '; ' . ($rewriteMod === null ? 'mod_rewrite status unknown here (' . $sw . ')' : ($rewriteMod ? 'mod_rewrite loaded' : 'mod_rewrite NOT loaded')),
                !$rule ? 'Upload the .htaccess file from the CMS package (it may have been replaced by the host\'s default).' : 'Ask the host to enable mod_rewrite and AllowOverride for the website folder.');
        }
        $mine = SitemapStatic::written();
        $set('static', SitemapStatic::enabled() ? ($mine !== [] ? 'ok' : 'warn') : 'skip',
            SitemapStatic::enabled() ? count($mine) . ' files written, last refresh ' . (string) (Settings::raw('sitemap_static_synced') ?? 'never') : 'Off (not needed when the CMS answers /sitemap.xml itself)',
            SitemapStatic::enabled() && $mine === [] ? 'Press “Refresh static copies”; if it fails, make the website folder writable for PHP.' : '');

        $out = ['at' => date('c'), 'origin' => $origin, 'checks' => $c];
        Settings::set('sitemap_diagnostics', (string) json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $out;
    }

    public static function last(): ?array
    {
        $d = json_decode((string) (Settings::raw('sitemap_diagnostics') ?? ''), true);
        return is_array($d) ? $d : null;
    }
}
