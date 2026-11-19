<?php

declare(strict_types=1);

namespace App;

/**
 * Checks one rendered page: the <head> tags, the single JSON-LD @graph (syntax, types, duplicate and
 * dangling @id references, required article properties, ISO dates, absolute URLs) and the match
 * between the visible breadcrumb and BreadcrumbList. Used by tools/seo-validate.php (CLI, whole site)
 * and Admin → SEO → Structured Data / SEO Audit (one page at a time). Read-only.
 */
final class PageAudit
{
    public const ARTICLE_TYPES = ['NewsArticle', 'OpinionNewsArticle', 'AnalysisNewsArticle', 'ReportageNewsArticle', 'Article', 'BlogPosting', 'LiveBlogPosting'];

    public const KNOWN = ['NewsMediaOrganization', 'Organization', 'WebSite', 'WebPage', 'CollectionPage', 'ProfilePage', 'AboutPage', 'ContactPage',
        'SearchResultsPage', 'BreadcrumbList', 'Person', 'ImageObject', 'VideoObject', 'ItemList', 'ImageGallery',
        'NewsArticle', 'OpinionNewsArticle', 'AnalysisNewsArticle', 'ReportageNewsArticle', 'Article', 'BlogPosting', 'LiveBlogPosting'];

    public static function isoOk(string $d): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}([+-]\d{2}:\d{2}|Z)$/', $d);
    }

    /**
     * @param bool $production also require public https URLs
     * @return array{findings:list<array{0:string,1:string}>,title:string,description:string,canonical:string,noindex:bool,graph:?array}
     */
    public static function inspect(string $html, string $path, bool $production = false, bool $expect404 = false): array
    {
        $f = [];
        $add = static function (string $level, string $msg) use (&$f): void { $f[] = [$level, $msg]; };
        $absOk = static function (string $u) use ($production): bool {
            if (!preg_match('#^https?://#', $u)) { return false; }
            return !$production || !preg_match('/^(localhost|127\.|192\.168\.|10\.)/', (string) parse_url($u, PHP_URL_HOST));
        };
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xp = new \DOMXPath($doc);
        $one = static fn (string $q): array => iterator_to_array($xp->query($q) ?: []);
        $meta = static function (string $attr, string $name) use ($xp): array {
            $out = [];
            foreach ($xp->query("//head/meta[@$attr='$name']") ?: [] as $n) { $out[] = (string) $n->getAttribute('content'); }
            return $out;
        };
        $isStory = str_starts_with($path, '/web-stories/') && !preg_match('#^/web-stories/($|\?|category/|tag/)#', $path);

        // ---- head
        $t = $one('//head/title');
        if (count($t) !== 1) { $add('ERROR', count($t) . ' <title> tags'); }
        $title = trim((string) ($t[0]->textContent ?? ''));
        $preNoindex = str_contains((string) ($meta('name', 'robots')[0] ?? ''), 'noindex');
        // utility pages that are noindex (HTML sitemap views, search, errors) need no social cards or structured data
        $required = $preNoindex ? [['name', 'description'], ['name', 'robots']]
            : [['name', 'description'], ['name', 'robots'], ['property', 'og:title'], ['property', 'og:type'], ['property', 'og:description'], ['name', 'twitter:card'], ['name', 'twitter:title']];
        foreach ($required as [$a, $n]) {
            $c = count($meta($a, $n));
            if ($c !== 1) { $add('ERROR', "$c × $n"); }
        }
        foreach ([['property', 'og:url'], ['property', 'og:image'], ['name', 'twitter:image'], ['property', 'article:published_time'], ['property', 'article:modified_time'], ['name', 'viewport']] as [$a, $n]) {
            if (count($meta($a, $n)) > 1) { $add('ERROR', "duplicate $n"); }
        }
        $desc = $meta('name', 'description')[0] ?? '';
        if ($desc !== '' && $desc !== strip_tags($desc)) { $add('ERROR', 'HTML in the meta description'); }
        $robots = $meta('name', 'robots')[0] ?? '';
        $noindex = str_contains($robots, 'noindex');
        $canon = $one("//head/link[@rel='canonical']");
        if (count($canon) > 1) { $add('ERROR', count($canon) . ' canonical links'); }
        $canonUrl = isset($canon[0]) ? (string) $canon[0]->getAttribute('href') : '';
        if (!$noindex && !$expect404 && $canonUrl === '') { $add('ERROR', 'indexable page without canonical'); }
        if ($canonUrl !== '' && !$absOk($canonUrl)) { $add('ERROR', "canonical not public/absolute: $canonUrl"); }
        if ($canonUrl !== '' && $production && !str_starts_with($canonUrl, 'https://')) { $add('ERROR', 'canonical is not https'); }
        if (preg_match('/[?&](utm_|fbclid|gclid)/', $canonUrl)) { $add('ERROR', 'tracking parameter in canonical'); }
        $ogUrl = $meta('property', 'og:url')[0] ?? '';
        if ($ogUrl !== '' && $canonUrl !== '' && $ogUrl !== $canonUrl) { $add('ERROR', 'og:url differs from canonical'); }
        foreach (array_merge($meta('property', 'og:image'), $meta('name', 'twitter:image')) as $img) {
            if (!$absOk($img)) { $add('ERROR', "image URL not absolute/public: $img"); }
        }
        if ($meta('property', 'og:image') !== [] && $meta('property', 'og:image:alt') === []) { $add('WARN', 'og:image without og:image:alt'); }
        if (str_starts_with($path, '/search') && !$noindex) { $add('ERROR', 'internal search page is indexable'); }
        if ($expect404 && !$noindex) { $add('ERROR', '404 page is indexable'); }
        if (!$isStory && count($one('//h1')) !== 1) { $add('WARN', count($one('//h1')) . ' <h1> elements'); }
        $prevLvl = 0;
        foreach ($one('//main//*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6]') as $h) {
            $lvl = (int) substr($h->nodeName, 1);
            if ($prevLvl > 0 && $lvl > $prevLvl + 1) { $add('WARN', 'heading level skipped: h' . $prevLvl . ' → h' . $lvl . ' “' . mb_substr(trim($h->textContent), 0, 40) . '”'); break; }
            $prevLvl = $lvl;
        }
        foreach ($one('//img[not(@alt)]') as $img) { $add('WARN', 'img without alt: ' . substr((string) $img->getAttribute('src'), 0, 60)); }
        $ids = [];
        foreach ($one('//*[@id]') as $el) {
            $id = (string) $el->getAttribute('id');
            if (isset($ids[$id])) { $add('ERROR', "duplicate HTML id \"$id\""); break; }
            $ids[$id] = true;
        }

        // ---- JSON-LD
        $graph = null;
        $ld = $one("//script[@type='application/ld+json']");
        if (count($ld) > 1 || (count($ld) === 0 && !$preNoindex)) { $add('ERROR', count($ld) . ' JSON-LD blocks (expected one @graph)'); }
        if ($ld !== []) {
            $data = json_decode((string) $ld[0]->textContent, true);
            if (!is_array($data) || !isset($data['@graph'])) {
                $add('ERROR', 'JSON-LD invalid or without @graph: ' . json_last_error_msg());
            } else {
                $graph = $data;
                self::graphChecks($data, $add, $absOk, $meta, $one);
            }
        }
        return ['findings' => $f, 'title' => $title, 'description' => $desc, 'canonical' => $canonUrl, 'noindex' => $noindex, 'graph' => $graph];
    }

    private static function graphChecks(array $data, callable $add, callable $absOk, callable $meta, callable $one): void
    {
        if (($data['@context'] ?? '') !== 'https://schema.org') { $add('ERROR', '@context is not https://schema.org'); }
        $nodes = [];
        $types = [];
        foreach ($data['@graph'] as $n) {
            $id = $n['@id'] ?? null;
            if ($id !== null && isset($nodes[$id])) { $add('ERROR', "duplicate entity $id"); }
            if ($id !== null) { $nodes[$id] = $n; }
            $ty = (string) ($n['@type'] ?? '');
            if (!in_array($ty, self::KNOWN, true)) { $add('ERROR', "unexpected @type '$ty'"); }
            $types[$ty] = ($types[$ty] ?? 0) + 1;
        }
        foreach (['BreadcrumbList', 'WebSite', 'NewsMediaOrganization', 'Organization'] as $single) {
            if (($types[$single] ?? 0) > 1) { $add('ERROR', "$single appears {$types[$single]} times"); }
        }
        $articles = array_values(array_filter($data['@graph'], static fn ($n): bool => in_array($n['@type'] ?? '', self::ARTICLE_TYPES, true)));
        if (count($articles) > 1) { $add('ERROR', count($articles) . ' article entities on one page'); }
        $empty = [];
        array_walk_recursive($data, static function ($v, $k) use ($add, &$empty): void {
            if (in_array($k, ['datePublished', 'dateModified', 'uploadDate', 'coverageStartTime', 'coverageEndTime'], true) && !self::isoOk((string) $v)) { $add('ERROR', "$k '$v' is not ISO 8601"); }
            if (is_string($v) && trim($v) === '') { $empty[] = (string) $k; }
        });
        if ($empty !== []) { $add('ERROR', 'empty properties: ' . implode(', ', array_slice(array_unique($empty), 0, 5))); }
        $refs = [];
        $walk = static function ($v) use (&$walk, &$refs): void {
            if (!is_array($v)) { return; }
            if (count($v) === 1 && isset($v['@id'])) { $refs[] = $v['@id']; return; }
            foreach ($v as $x) { $walk($x); }
        };
        foreach ($data['@graph'] as $n) { foreach ($n as $k => $v) { if ($k !== '@id') { $walk($v); } } }
        $defs = [];
        $collect = static function ($v) use (&$collect, &$defs): void {
            if (!is_array($v)) { return; }
            if (isset($v['@id']) && count($v) > 1) { $defs[$v['@id']] = true; }
            foreach ($v as $x) { $collect($x); }
        };
        $collect($data['@graph']);
        foreach (array_unique($refs) as $r) { if (!isset($nodes[$r]) && !isset($defs[$r])) { $add('ERROR', "dangling @id reference $r"); } }
        foreach ($nodes as $id => $n) { if (!$absOk((string) $id)) { $add('ERROR', "entity @id not public/absolute: $id"); } }

        if ($articles !== []) {
            $art = $articles[0];
            $ty = (string) $art['@type'];
            foreach (['headline', 'datePublished', 'dateModified', 'author', 'publisher', 'image', 'mainEntityOfPage'] as $req) {
                if (empty($art[$req])) { $add($req === 'image' ? 'WARN' : 'ERROR', "$ty without $req"); }
            }
            if (mb_strlen((string) ($art['headline'] ?? '')) > 110) { $add('ERROR', 'headline longer than 110 characters'); }
            if (!empty($art['datePublished']) && !empty($art['dateModified']) && strtotime((string) $art['dateModified']) < strtotime((string) $art['datePublished'])) {
                $add('ERROR', 'dateModified is before datePublished');
            }
            if (!empty($art['datePublished']) && strtotime((string) $art['datePublished']) > time() + 300) { $add('ERROR', 'datePublished is in the future'); }
            if (($meta('property', 'article:published_time')[0] ?? '') !== ($art['datePublished'] ?? '')) { $add('ERROR', 'article:published_time ≠ datePublished'); }
            if (($meta('property', 'article:modified_time')[0] ?? '') !== ($art['dateModified'] ?? '')) { $add('ERROR', 'article:modified_time ≠ dateModified'); }
            if (($meta('property', 'og:type')[0] ?? '') !== 'article') { $add('ERROR', 'og:type is not article'); }
            foreach ((array) ($art['author'] ?? []) as $au) {
                $an = $nodes[$au['@id'] ?? ''] ?? null;
                if (!$an || empty($an['name'])) { $add('ERROR', 'author reference has no named entity'); }
            }
            $pub = $nodes[$art['publisher']['@id'] ?? ''] ?? null;
            if (!$pub || empty($pub['logo'])) { $add('ERROR', 'publisher without logo'); }
        }
        $bl = array_values(array_filter($data['@graph'], static fn ($n): bool => ($n['@type'] ?? '') === 'BreadcrumbList'))[0] ?? null;
        $vis = array_map(static fn ($li) => trim((string) $li->textContent), $one("//nav[@aria-label='Breadcrumb']//li"));
        if ($bl !== null) {
            $names = array_column($bl['itemListElement'], 'name');
            foreach ($bl['itemListElement'] as $i => $it) {
                if (($it['position'] ?? 0) !== $i + 1) { $add('ERROR', 'breadcrumb positions not sequential'); break; }
                if (!$absOk((string) ($it['item'] ?? ''))) { $add('ERROR', 'breadcrumb item URL not absolute'); }
            }
            if ($vis === []) {
                $add('ERROR', 'BreadcrumbList without a visible breadcrumb');
            } elseif (count($vis) !== count($names) || array_slice($vis, 0, -1) !== array_slice($names, 0, -1)) {
                $add('ERROR', 'visible breadcrumb (' . implode(' > ', $vis) . ') ≠ BreadcrumbList (' . implode(' > ', $names) . ')');
            }
        }
    }
}
