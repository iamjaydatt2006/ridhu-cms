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

    /** @var list<array{level:string,where:string,msg:string}> */
    private array $issues = [];
    private int $checked = 0;
    /** @var array<string,string> loc => file (cross-file duplicate check) */
    private array $seen = [];

    /**
     * Run every check. @return array{ok:bool,errors:int,warnings:int,checked:int,issues:list<array{level:string,where:string,msg:string}>,at:string}
     */
    public static function run(bool $store = true): array
    {
        $v = new self();
        $v->sitemaps();
        $v->feeds();
        $errors = count(array_filter($v->issues, static fn (array $i): bool => $i['level'] === 'error'));
        $out = ['ok' => $errors === 0, 'errors' => $errors, 'warnings' => count($v->issues) - $errors, 'checked' => $v->checked,
            'issues' => array_slice($v->issues, 0, 300), 'at' => date('c')];
        if ($store) {
            Settings::set('seo_validation', (string) json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
        return $out;
    }

    /** Last stored result, or null. */
    public static function last(): ?array
    {
        $d = json_decode((string) (Settings::raw('seo_validation') ?? ''), true);
        return is_array($d) ? $d : null;
    }

    private function add(string $level, string $where, string $msg): void
    {
        $this->issues[] = ['level' => $level, 'where' => $where, 'msg' => $msg];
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
