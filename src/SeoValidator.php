<?php

declare(strict_types=1);

namespace App;

/**
 * Validates the generated sitemaps and feeds in-process (no HTTP), for the admin dashboard,
 * tools/feeds-validate.php and cron.
 *
 * Sitemaps: well-formed XML, root element and namespaces, the official sitemaps.org XSD
 * (tools/xsd/), absolute URLs on the production host, ISO 8601 dates, no duplicate URLs within
 * or across files, protocol limits (50,000 URLs, 50 MB), index references that resolve to real
 * files, and the image / video / news extension rules.
 * Feeds: RSS 2.0 channel and item elements, unique guids, RFC 822 dates; Atom required elements,
 * ids and RFC 3339 timestamps; JSON Feed 1.1 version, required fields, URLs and dates.
 */
final class SeoValidator
{
    private const SM = 'http://www.sitemaps.org/schemas/sitemap/0.9';

    /** @var list<array{level:string,where:string,msg:string,fix:string}> */
    private array $issues = [];
    /** @var list<array{where:string,msg:string}> checks that passed */
    private array $passed = [];
    private int $checked = 0;
    /** @var array<string,string> loc => file (cross-file duplicate check) */
    private array $seen = [];

    /**
     * Run every check. @return array{ok:bool,errors:int,warnings:int,checked:int,issues:list<array{level:string,where:string,msg:string}>,at:string}
     */
    public static function run(bool $store = true, bool $http = false): array
    {
        $v = new self();
        $v->step('sitemaps', fn () => $v->sitemaps());
        $v->step('feeds', fn () => $v->feeds());
        $v->step('robots.txt', fn () => $v->robots());
        $v->step('canonical', fn () => $v->canonical($http));
        $v->step('articles', fn () => $v->metadata());
        $errors = count(array_filter($v->issues, static fn (array $i): bool => $i['level'] === 'error'));
        $out = ['ok' => $errors === 0, 'errors' => $errors, 'warnings' => count($v->issues) - $errors, 'checked' => $v->checked,
            'issues' => array_slice($v->issues, 0, 300), 'passed' => $v->passed, 'at' => date('c'), 'http' => $http];
        if ($store) {
            Settings::set('seo_validation', (string) json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            SeoLog::add($errors === 0 ? 'success' : 'error', 'validate',
                $errors === 0 ? "Validation passed ({$v->checked} files, {$out['warnings']} warnings)" : "Validation found $errors error(s), {$out['warnings']} warning(s)",
                ['errors' => array_slice(array_column(array_filter($v->issues, static fn (array $i): bool => $i['level'] === 'error'), 'msg'), 0, 10)]);
        }
        return $out;
    }

    /** Run one group of checks; an unexpected exception is reported as an error, never as a pass. */
    private function step(string $where, callable $fn): void
    {
        $before = count(array_filter($this->issues, static fn (array $i): bool => $i['level'] === 'error'));
        $passes = count($this->passed);
        try {
            $fn();
        } catch (\Throwable $e) {
            $this->add('error', $where, 'The check could not run: ' . $e->getMessage(), 'See the PHP error log; fix the cause and run validation again.');
            return;
        }
        $after = count(array_filter($this->issues, static fn (array $i): bool => $i['level'] === 'error'));
        if ($after === $before && count($this->passed) === $passes) {
            $this->passed[] = ['where' => $where, 'msg' => 'No errors'];
        } elseif ($after > $before) {
            $this->passed = array_slice($this->passed, 0, $passes);   // a group with errors is never listed as passed
        }
    }

    private function pass(string $where, string $msg): void
    {
        $this->passed[] = ['where' => $where, 'msg' => $msg];
    }

    /** Last stored result, or null. */
    public static function last(): ?array
    {
        $d = json_decode((string) (Settings::raw('seo_validation') ?? ''), true);
        return is_array($d) ? $d : null;
    }

    private function add(string $level, string $where, string $msg, string $fix = ''): void
    {
        $this->issues[] = ['level' => $level, 'where' => $where, 'msg' => $msg, 'fix' => $fix !== '' ? $fix : self::fixFor($msg)];
    }

    /** Recommended fix for common problems. */
    private static function fixFor(string $msg): string
    {
        return match (true) {
            str_contains($msg, 'another host'), str_contains($msg, 'Invalid URL') => 'Set the production URL and preferred hostname in SEO → Canonical URL settings, then regenerate.',
            str_contains($msg, 'Duplicate'), str_contains($msg, 'also listed') => 'Regenerate all sitemaps. If it repeats, two stories share a URL: change one slug.',
            str_contains($msg, 'lastmod'), str_contains($msg, 'RFC'), str_contains($msg, 'date') => 'Check the story dates in the editor (publish time) and the server time zone in config/config.php.',
            str_contains($msg, 'XML line'), str_contains($msg, 'Schema') => 'Regenerate the file. If it persists, a stored title or URL contains invalid characters: open the story and save it again.',
            str_contains($msg, 'missing from the index'), str_contains($msg, 'does not exist') => 'Regenerate all: the index is rebuilt from the current files.',
            str_contains($msg, '50 MB'), str_contains($msg, '50,000') => 'Lower “URLs per file” in SEO → Indexing controls.',
            str_contains($msg, 'Generation failed') => 'Check that storage/cache is writable and the database is reachable, then regenerate.',
            str_contains($msg, 'Older than 48 hours') => 'Nothing to fix: it disappears once a new story is published.',
            default => '',
        };
    }

    private function load(string $where, string $path): ?\DOMDocument
    {
        $this->checked++;
        $prev = libxml_use_internal_errors(true);
        $doc  = new \DOMDocument();
        $ok   = $doc->load($path, LIBXML_NONET | LIBXML_NOBLANKS);
        foreach (libxml_get_errors() as $e) {
            $this->add('error', $where, 'XML line ' . $e->line . ': ' . trim($e->message));
        }
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        return $ok ? $doc : null;
    }

    private function urlOk(string $where, string $u, string $what = 'URL'): void
    {
        if (!Sitemap::validUrl($u)) {
            $this->add('error', $where, "Invalid $what: $u");
            return;
        }
        $host = (string) parse_url($u, PHP_URL_HOST);
        $want = (string) parse_url(Seo::origin(), PHP_URL_HOST);
        if ($what === 'URL' && $host !== $want) {
            $this->add('error', $where, "$what on another host ($host, expected $want): $u");
        }
    }

    private function isoOk(string $d): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2}(\.\d+)?)?([+-]\d{2}:\d{2}|Z))?$/', $d);
    }

    /* ------------------------------------------------------------------ sitemaps */

    private function sitemaps(): void
    {
        $plan = Sitemap::plan();
        $xsdDir = APP_ROOT . '/tools/xsd';
        $idx = Sitemap::file('sitemap.xml');
        $doc = $idx !== null ? $this->load('sitemap.xml', $idx) : null;
        if ($doc === null) {
            $this->add('error', 'sitemap.xml', 'The sitemap index could not be generated or parsed.');
            return;
        }
        if ($doc->documentElement->namespaceURI !== self::SM || $doc->documentElement->localName !== 'sitemapindex') {
            $this->add('error', 'sitemap.xml', 'Root element must be <sitemapindex> in the sitemaps.org namespace.');
        }
        if (is_file($xsdDir . '/siteindex.xsd')) {
            $this->schema('sitemap.xml', $doc, $xsdDir . '/siteindex.xsd');
        }
        $refs = [];
        foreach ($doc->getElementsByTagNameNS(self::SM, 'sitemap') as $s) {
            $loc = trim((string) $s->getElementsByTagNameNS(self::SM, 'loc')->item(0)?->textContent);
            $lm  = $s->getElementsByTagNameNS(self::SM, 'lastmod')->item(0)?->textContent;
            $this->urlOk('sitemap.xml', $loc);
            if ($lm !== null && !$this->isoOk(trim($lm))) {
                $this->add('error', 'sitemap.xml', 'Bad lastmod “' . $lm . '” for ' . $loc);
            }
            if (isset($refs[$loc])) {
                $this->add('error', 'sitemap.xml', 'Listed twice: ' . $loc);
            }
            $refs[$loc] = true;
        }
        $planned = array_map(static fn (array $f): string => Seo::origin() . '/' . $f['name'], $plan);
        foreach (array_diff($planned, array_keys($refs)) as $miss) {
            $this->add('error', 'sitemap.xml', 'A sitemap file is missing from the index: ' . $miss);
        }
        foreach (array_diff(array_keys($refs), $planned) as $extra) {
            $this->add('error', 'sitemap.xml', 'The index references a file that does not exist: ' . $extra);
        }
        if (count($refs) > Sitemap::MAX_URLS) {
            $this->add('error', 'sitemap.xml', 'The index lists more than 50,000 sitemaps.');
        }
        foreach ($plan as $f) {
            $this->urlset($f, $xsdDir . '/sitemap.xsd');
        }
        $this->pass('sitemap.xml', count($refs) . ' sitemap files referenced; every reference resolves to a generated file');
        $this->pass('sitemaps', count($this->seen) . ' unique page URLs across all page sitemaps');
    }

    /* ------------------------------------------------------------------ robots, canonical, metadata */

    private function robots(): void
    {
        $this->checked++;
        $r = RobotsTxt::validate(RobotsTxt::source());
        foreach ($r['errors'] as $e) {
            $this->add('error', 'robots.txt', $e, 'Fix the line in SEO → Robots.txt Manager.');
        }
        foreach ($r['warnings'] as $w) {
            $this->add('warning', 'robots.txt', $w, 'Review the rule in SEO → Robots.txt Manager.');
        }
        $index = Seo::origin() . '/sitemap.xml';
        if (!in_array($index, $r['sitemaps'], true)) {
            $this->add('warning', 'robots.txt', 'robots.txt does not reference ' . $index, 'Add the line “Sitemap: {{sitemap}}”.');
        }
        foreach (['/article/x', '/category/x', '/sitemap.xml'] as $path) {
            if (self::robotsBlocks(RobotsTxt::render(), $path)) {
                $this->add('error', 'robots.txt', "robots.txt blocks $path for all crawlers", 'Remove the Disallow rule that matches it.');
            }
        }
    }

    /** Longest-match evaluation of the "*" group (Google's rule: the most specific rule wins, Allow wins ties). */
    public static function robotsBlocks(string $text, string $path): bool
    {
        $rules = [];
        $in = false;
        $agents = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $line = trim((string) preg_replace('/#.*$/', '', $line));
            if (!preg_match('/^([A-Za-z-]+)\s*:\s*(.*)$/', $line, $m)) { continue; }
            $d = strtolower($m[1]);
            if ($d === 'user-agent') { if ($in) { $agents = []; $in = false; } $agents[] = trim($m[2]); continue; }
            if (($d === 'allow' || $d === 'disallow') && in_array('*', $agents, true)) {
                $in = true;
                if (trim($m[2]) !== '' && RobotsTxt::matches(trim($m[2]), $path)) {
                    $rules[] = [strlen(trim($m[2])), $d];
                }
            } elseif ($d === 'allow' || $d === 'disallow') {
                $in = true;
            }
        }
        if ($rules === []) {
            return false;
        }
        usort($rules, static fn (array $a, array $b): int => $b[0] <=> $a[0] ?: ($a[1] === 'allow' ? -1 : 1));
        return $rules[0][1] === 'disallow';
    }

    /**
     * The same story must have the same URL in the sitemap, the feeds and (with $http, from
     * the CLI) in the page's own <link rel="canonical">.
     */
    private function canonical(bool $http): void
    {
        $rows = Database::select('SELECT a.id, a.slug FROM articles a WHERE ' . Sitemap::ELIGIBLE . ' ORDER BY a.published_at DESC, a.id DESC LIMIT 20');
        if ($rows === []) {
            return;
        }
        $feedLinks = [];
        $rss = @simplexml_load_file(Feed::file('rss', Feed::source()));
        foreach ($rss->channel->item ?? [] as $it) {
            $feedLinks[(string) $it->link] = true;
        }
        $checked = 0;
        foreach ($rows as $r) {
            $canon = Seo::canonical(article_url((string) $r['slug']));
            $f = Sitemap::find('post-sitemap-' . Sitemap::chunkOf('post', (int) $r['id']) . '.xml');
            $path = $f !== null ? Sitemap::file($f['name']) : null;
            if ($path === null || !str_contains((string) file_get_contents($path), '<loc>' . htmlspecialchars($canon, ENT_XML1) . '</loc>')) {
                $this->add('error', 'canonical', "Story #{$r['id']} is published but its canonical URL is not in the article sitemap: $canon", 'Regenerate the article sitemap.');
            }
            if (!isset($feedLinks[$canon]) && count($feedLinks) > 0 && $checked < Feed::limit()) {
                $this->add('error', 'canonical', "Story #{$r['id']} is among the newest but the RSS feed links elsewhere or omits it: $canon", 'Regenerate all (feeds are rebuilt with the sitemaps).');
            }
            $checked++;
        }
        if ($http) {
            foreach (array_slice($rows, 0, 5) as $r) {
                $canon = Seo::canonical(article_url((string) $r['slug']));
                $html  = @file_get_contents(rtrim(base_url(), '/') . '/article/' . rawurlencode((string) $r['slug']), false,
                    stream_context_create(['http' => ['timeout' => 15, 'ignore_errors' => true, 'header' => 'User-Agent: RidhuSEOValidator/1.0 (bot)']]));
                if ($html === false) {
                    $this->add('warning', 'canonical', 'Could not load the page of story #' . $r['id'] . ' to compare its canonical tag.', 'Run the link check from cron on the server.');
                    continue;
                }
                if (!preg_match('#<link rel="canonical" href="([^"]+)"#', $html, $m) || html_entity_decode($m[1]) !== $canon) {
                    $this->add('error', 'canonical', "The page of story #{$r['id']} declares " . ($m[1] ?? 'no canonical') . " but the sitemap lists $canon", 'Check the production URL settings; both must come from the same origin.');
                }
            }
        }
        $this->pass('canonical', "Sitemap and feed URLs agree for the $checked newest stories" . ($http ? ' (page canonical tags compared too)' : ''));
    }

    /** Published stories missing metadata that search and social results need. */
    private function metadata(): void
    {
        $e = Sitemap::ELIGIBLE;
        $checks = [
            ["(a.featured_image IS NULL OR a.featured_image = '')", 'have no featured image', 'Add a large lead image (1200 px wide or more); Google Discover and social cards need it.'],
            ["a.featured_image <> '' AND (a.image_alt IS NULL OR a.image_alt = '')", 'have a lead image without alt text', 'Describe what the photo shows in the editor (Featured image → Alt text).'],
            ["(a.subtitle IS NULL OR a.subtitle = '') AND (a.meta_desc IS NULL OR a.meta_desc = '')", 'have no summary or meta description', 'Write a one-sentence summary; it is used for the description, feeds and social cards.'],
            ['CHAR_LENGTH(a.title) > 110', 'have a headline longer than 110 characters', 'Shorten the headline or set a shorter SEO title.'],
            ['CHAR_LENGTH(a.title) < 20', 'have a headline shorter than 20 characters', 'Make the headline more descriptive.'],
        ];
        $total = (int) Database::scalar("SELECT COUNT(*) FROM articles a WHERE $e");
        foreach ($checks as [$cond, $what, $fix]) {
            $ids = array_map('intval', array_column(Database::select("SELECT a.id FROM articles a WHERE $e AND $cond ORDER BY a.id DESC LIMIT 6"), 'id'));
            if ($ids === []) {
                continue;
            }
            $n = (int) Database::scalar("SELECT COUNT(*) FROM articles a WHERE $e AND $cond");
            $this->add('warning', 'articles', "$n of $total published stories $what (e.g. #" . implode(', #', array_slice($ids, 0, 5)) . ')', $fix);
        }
        $this->pass('articles', "$total published stories checked for image, alt text, summary and headline length");
    }

    private function schema(string $where, \DOMDocument $doc, string $xsd): void
    {
        $prev = libxml_use_internal_errors(true);
        if (!$doc->schemaValidate($xsd)) {
            foreach (array_slice(libxml_get_errors(), 0, 5) as $e) {
                $this->add('error', $where, 'Schema line ' . $e->line . ': ' . trim($e->message));
            }
        }
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
    }

    private function urlset(array $f, string $xsd): void
    {
        $name = $f['name'];
        try {
            $path = Sitemap::file($name);
        } catch (\Throwable $e) {
            $this->add('error', $name, 'Generation failed: ' . $e->getMessage());
            return;
        }
        if ($path === null) {
            $this->add('error', $name, 'Listed in the plan but not generated.');
            return;
        }
        if (filesize($path) > Sitemap::MAX_BYTES) {
            $this->add('error', $name, 'Larger than 50 MB uncompressed; lower the URLs per file.');
        }
        $doc = $this->load($name, $path);
        if ($doc === null) {
            return;
        }
        $root = $doc->documentElement;
        if ($root->namespaceURI !== self::SM || $root->localName !== 'urlset') {
            $this->add('error', $name, 'Root element must be <urlset> in the sitemaps.org namespace.');
            return;
        }
        if (is_file($xsd)) {
            $this->schema($name, $doc, $xsd);
        }
        $urls = $root->getElementsByTagNameNS(self::SM, 'url');
        if ($urls->length > Sitemap::MAX_URLS) {
            $this->add('error', $name, 'More than 50,000 URLs in one file.');
        }
        if ($urls->length === 0) {
            $this->add('error', $name, 'The file has no URLs but is listed in the index.');
        }
        $local = [];
        $crossCheck = !in_array($f['section'], ['image', 'video', 'news'], true);   // these repeat article URLs on purpose
        foreach ($urls as $u) {
            $loc = trim((string) $u->getElementsByTagNameNS(self::SM, 'loc')->item(0)?->textContent);
            $this->urlOk($name, $loc);
            if (isset($local[$loc])) {
                $this->add('error', $name, 'Duplicate URL: ' . $loc);
            }
            $local[$loc] = true;
            if ($crossCheck) {
                if (isset($this->seen[$loc])) {
                    $this->add('error', $name, 'URL also listed in ' . $this->seen[$loc] . ': ' . $loc);
                }
                $this->seen[$loc] = $name;
            }
            $lm = $u->getElementsByTagNameNS(self::SM, 'lastmod')->item(0)?->textContent;
            if ($lm !== null) {
                if (!$this->isoOk(trim($lm))) {
                    $this->add('error', $name, 'Bad lastmod “' . $lm . '”: ' . $loc);
                } elseif (strtotime($lm) > time() + 300) {
                    $this->add('warning', $name, 'lastmod is in the future: ' . $loc);
                }
            }
            $this->extensions($name, $f['section'], $u, $loc);
        }
    }

    private function extensions(string $name, string $section, \DOMElement $u, string $loc): void
    {
        $NI = 'http://www.google.com/schemas/sitemap-image/1.1';
        $NV = 'http://www.google.com/schemas/sitemap-video/1.1';
        $NN = 'http://www.google.com/schemas/sitemap-news/0.9';
        if ($section === 'image') {
            $imgs = $u->getElementsByTagNameNS($NI, 'image');
            if ($imgs->length === 0) {
                $this->add('error', $name, 'URL without images in the image sitemap: ' . $loc);
            }
            if ($imgs->length > 1000) {
                $this->add('error', $name, 'More than 1,000 images for ' . $loc);
            }
            foreach ($u->getElementsByTagNameNS($NI, 'loc') as $l) {
                if (!Sitemap::validUrl(trim($l->textContent))) {
                    $this->add('error', $name, 'Invalid image URL ' . $l->textContent . ' on ' . $loc);
                }
            }
        }
        if ($section === 'video') {
            foreach ($u->getElementsByTagNameNS($NV, 'video') as $vid) {
                foreach (['thumbnail_loc', 'title', 'description'] as $req) {
                    if (trim((string) $vid->getElementsByTagNameNS($NV, $req)->item(0)?->textContent) === '') {
                        $this->add('error', $name, "video:$req is required: $loc");
                    }
                }
                if ($vid->getElementsByTagNameNS($NV, 'player_loc')->length === 0 && $vid->getElementsByTagNameNS($NV, 'content_loc')->length === 0) {
                    $this->add('error', $name, 'video:player_loc or video:content_loc is required: ' . $loc);
                }
            }
        }
        if ($section === 'news') {
            $n = $u->getElementsByTagNameNS($NN, 'news')->item(0);
            if ($n === null) {
                $this->add('error', $name, 'Missing news:news: ' . $loc);
                return;
            }
            $nm = trim((string) $n->getElementsByTagNameNS($NN, 'name')->item(0)?->textContent);
            $lg = trim((string) $n->getElementsByTagNameNS($NN, 'language')->item(0)?->textContent);
            $pd = trim((string) $n->getElementsByTagNameNS($NN, 'publication_date')->item(0)?->textContent);
            $tt = trim((string) $n->getElementsByTagNameNS($NN, 'title')->item(0)?->textContent);
            if ($nm === '' || $tt === '') {
                $this->add('error', $name, 'news:name and news:title are required: ' . $loc);
            }
            if (!preg_match('/^([a-z]{2,3}|zh-cn|zh-tw)$/', $lg)) {
                $this->add('error', $name, 'news:language must be an ISO 639 code: ' . $lg);
            }
            if (!$this->isoOk($pd)) {
                $this->add('error', $name, 'Bad news:publication_date “' . $pd . '”: ' . $loc);
            } elseif (strtotime($pd) < time() - Sitemap::NEWS_HOURS * 3600) {
                $this->add('warning', $name, 'Older than 48 hours (shown only because nothing newer exists; Google News ignores it): ' . $loc);
            }
        }
    }

    /* ------------------------------------------------------------------ feeds */

    private function feeds(): void
    {
        $src = Feed::source();
        foreach (['rss', 'atom', 'json'] as $fmt) {
            try {
                $path = Feed::file($fmt, $src);
            } catch (\Throwable $e) {
                $this->add('error', $fmt, 'Generation failed: ' . $e->getMessage());
                continue;
            }
            $where = basename(parse_url(Feed::url($fmt), PHP_URL_PATH) ?: $fmt);
            match ($fmt) { 'rss' => $this->rss($where, $path), 'atom' => $this->atom($where, $path), 'json' => $this->json($where, $path) };
            $this->pass($where, strtoupper($fmt) . ' structure, ids and dates checked');
        }
    }

    private function rss(string $where, string $path): void
    {
        $doc = $this->load($where, $path);
        if ($doc === null) {
            return;
        }
        $root = $doc->documentElement;
        if ($root->tagName !== 'rss' || $root->getAttribute('version') !== '2.0') {
            $this->add('error', $where, 'Root must be <rss version="2.0">.');
        }
        $ch = $doc->getElementsByTagName('channel')->item(0);
        if ($ch === null) {
            $this->add('error', $where, 'Missing <channel>.');
            return;
        }
        foreach (['title', 'link', 'description'] as $req) {
            if (trim((string) $ch->getElementsByTagName($req)->item(0)?->textContent) === '') {
                $this->add('error', $where, "Channel <$req> is required.");
            }
        }
        $guids = [];
        foreach ($doc->getElementsByTagName('item') as $it) {
            $t = trim((string) $it->getElementsByTagName('title')->item(0)?->textContent);
            $l = trim((string) $it->getElementsByTagName('link')->item(0)?->textContent);
            $g = trim((string) $it->getElementsByTagName('guid')->item(0)?->textContent);
            $d = trim((string) $it->getElementsByTagName('pubDate')->item(0)?->textContent);
            if ($t === '' && trim((string) $it->getElementsByTagName('description')->item(0)?->textContent) === '') {
                $this->add('error', $where, 'An item needs a title or a description.');
            }
            $this->urlOk($where, $l);
            if ($g === '' || isset($guids[$g])) {
                $this->add('error', $where, $g === '' ? 'Item without guid: ' . $l : 'Duplicate guid ' . $g);
            }
            $guids[$g] = true;
            if (!preg_match('/^[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} [+-]\d{4}$/', $d)) {
                $this->add('error', $where, 'pubDate is not RFC 822 (“' . $d . '”): ' . $l);
            }
        }
    }

    private function atom(string $where, string $path): void
    {
        $doc = $this->load($where, $path);
        if ($doc === null) {
            return;
        }
        $NA = 'http://www.w3.org/2005/Atom';
        $root = $doc->documentElement;
        if ($root->namespaceURI !== $NA || $root->localName !== 'feed') {
            $this->add('error', $where, 'Root must be <feed> in the Atom namespace.');
            return;
        }
        $child = static function (\DOMElement $el, string $n) use ($NA): string {
            foreach ($el->childNodes as $c) {
                if ($c instanceof \DOMElement && $c->namespaceURI === $NA && $c->localName === $n) {
                    return trim($c->textContent);
                }
            }
            return '';
        };
        foreach (['id', 'title', 'updated'] as $req) {
            if ($child($root, $req) === '') {
                $this->add('error', $where, "Feed <$req> is required.");
            }
        }
        if (!$this->isoOk($child($root, 'updated'))) {
            $this->add('error', $where, 'Feed <updated> is not an RFC 3339 timestamp.');
        }
        $ids = [];
        foreach ($root->getElementsByTagNameNS($NA, 'entry') as $e) {
            $id = $child($e, 'id');
            foreach (['id', 'title', 'updated'] as $req) {
                if ($child($e, $req) === '') {
                    $this->add('error', $where, "Entry <$req> is required ($id).");
                }
            }
            if (isset($ids[$id])) {
                $this->add('error', $where, 'Duplicate entry id ' . $id);
            }
            $ids[$id] = true;
            foreach (['updated', 'published'] as $dt) {
                if (($v = $child($e, $dt)) !== '' && !$this->isoOk($v)) {
                    $this->add('error', $where, "Entry <$dt> is not RFC 3339 ($id).");
                }
            }
        }
    }

    private function json(string $where, string $path): void
    {
        $this->checked++;
        $d = json_decode((string) file_get_contents($path), true);
        if (!is_array($d)) {
            $this->add('error', $where, 'Not valid JSON: ' . json_last_error_msg());
            return;
        }
        if (($d['version'] ?? '') !== 'https://jsonfeed.org/version/1.1') {
            $this->add('error', $where, 'version must be https://jsonfeed.org/version/1.1');
        }
        if (trim((string) ($d['title'] ?? '')) === '' || !is_array($d['items'] ?? null)) {
            $this->add('error', $where, 'title and items are required.');
            return;
        }
        foreach (['home_page_url', 'feed_url'] as $k) {
            if (isset($d[$k]) && !Sitemap::validUrl((string) $d[$k])) {
                $this->add('error', $where, "$k is not a valid URL.");
            }
        }
        $ids = [];
        foreach ($d['items'] as $i => $it) {
            $id = (string) ($it['id'] ?? '');
            if ($id === '' || isset($ids[$id])) {
                $this->add('error', $where, $id === '' ? "Item $i has no id." : 'Duplicate item id ' . $id);
            }
            $ids[$id] = true;
            if (!isset($it['content_html']) && !isset($it['content_text'])) {
                $this->add('error', $where, "Item $id needs content_html or content_text.");
            }
            foreach (['date_published', 'date_modified'] as $k) {
                if (isset($it[$k]) && !$this->isoOk((string) $it[$k])) {
                    $this->add('error', $where, "Item $id: $k is not RFC 3339.");
                }
            }
            if (isset($it['url'])) {
                $this->urlOk($where, (string) $it['url']);
            }
        }
    }
}
