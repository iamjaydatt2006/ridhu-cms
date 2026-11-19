<?php

declare(strict_types=1);

namespace App\Analyzer;

/**
 * Parsed page for the analyzer: everything the checks read, extracted once from real HTML with DOMDocument
 * (tolerant of malformed markup). Body text is taken from <main>/<article> when present, so navigation and
 * footer text do not count as article content.
 */
final class Document
{
    public string $html;
    public string $url;          // final URL ('' for pasted content)
    public bool $fullPage;       // has <head> (URL / full HTML) or only a body fragment (draft, Markdown)
    public array $titles = [];
    /** @var array<string,list<string>> name/property => contents */
    public array $metas = [];
    public array $canonicals = [];
    public string $lang = '';
    public string $charset = '';
    public array $hreflang = [];
    /** @var list<array{level:int,text:string,id:string,index:int}> */
    public array $headings = [];
    /** @var list<array{text:string,words:int,sentences:int,index:int}> */
    public array $paragraphs = [];
    /** @var list<array{href:string,text:string,name:string,rel:string,internal:bool,image:bool,index:int,abs:string}> */
    public array $links = [];
    /** @var list<array{src:string,alt:?string,width:string,height:string,loading:string,decoding:string,srcset:bool,sizes:bool,fetchpriority:string,title:string,caption:string,index:int,abs:string,inMain:bool}> */
    public array $images = [];
    /** @var list<string> raw JSON-LD blocks */
    public array $jsonld = [];
    public array $ids = [];
    public array $duplicateIds = [];
    public string $text = '';    // main content text
    public int $words = 0;
    public array $times = [];    // <time datetime>
    public bool $hasToc = false;
    public array $tocTargets = [];
    public int $bytes = 0;
    public bool $parseWarnings = false;

    public static function fromHtml(string $html, string $url = ''): self
    {
        $d = new self();
        $d->html = $html;
        $d->url = $url;
        $d->bytes = strlen($html);
        $d->fullPage = (bool) preg_match('/<head[\s>]/i', $html);
        $dom = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>' . ($d->fullPage ? $html : '<!DOCTYPE html><html><body><main>' . $html . '</main></body></html>'), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        // libxml's HTML parser predates HTML5: "unknown tag" (801) for <main>, <nav>, <figure>… is not an error
        $d->parseWarnings = array_filter(libxml_get_errors(), static fn ($e) => $e->code !== 801) !== [];
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $xp = new \DOMXPath($dom);
        $q = static fn (string $e, ?\DOMNode $ctx = null): array => iterator_to_array($xp->query($e, $ctx) ?: []);

        foreach ($q('//head/title') as $t) { $d->titles[] = trim($t->textContent); }
        foreach ($q('//head/meta') as $m) {
            /** @var \DOMElement $m */
            $k = strtolower($m->getAttribute('name') ?: $m->getAttribute('property') ?: $m->getAttribute('http-equiv'));
            if ($m->hasAttribute('charset')) { $d->charset = $m->getAttribute('charset'); }
            if ($k !== '') { $d->metas[$k][] = $m->getAttribute('content'); }
        }
        foreach ($q("//head/link[@rel='canonical']") as $l) { $d->canonicals[] = trim($l->getAttribute('href')); }
        foreach ($q("//head/link[@rel='alternate'][@hreflang]") as $l) { $d->hreflang[$l->getAttribute('hreflang')] = $l->getAttribute('href'); }
        $htmlEl = $q('//html')[0] ?? null;
        $d->lang = $htmlEl instanceof \DOMElement ? $htmlEl->getAttribute('lang') : '';
        foreach ($q("//script[@type='application/ld+json']") as $s) { $d->jsonld[] = (string) $s->textContent; }

        // main content: the story body when the page marks it (data-article-body), its <article>, else <main>/<body>
        $bodyRoot = $q('//*[@data-article-body]')[0] ?? null;
        $main = null;
        if ($bodyRoot !== null) {
            for ($n = $bodyRoot->parentNode; $n instanceof \DOMElement; $n = $n->parentNode) {
                if ($n->nodeName === 'article') { $main = $n; break; }
            }
        }
        // The story's own <article> (the one carrying the H1) beats <main>, so links and images inside it count as content.
        $main ??= $q('//main//article[.//h1]')[0] ?? $q('//article[.//h1]')[0] ?? $q('//main')[0] ?? $q('//article')[0] ?? $q('//body')[0] ?? null;
        $origin = $url !== '' ? (string) preg_replace('#^(https?://[^/]+).*$#i', '$1', $url) : '';
        $host = $url !== '' ? strtolower((string) parse_url($url, PHP_URL_HOST)) : '';
        $abs = static function (string $u) use ($url, $origin): string {
            $u = trim($u);
            if ($u === '' || preg_match('#^(https?:)?//#i', $u)) { return str_starts_with($u, '//') ? 'https:' . $u : $u; }
            if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $u)) { return $u; }
            if ($origin === '') { return $u; }
            if ($u[0] === '/') { return $origin . $u; }
            if ($u[0] === '#' || $u[0] === '?') { return (string) preg_replace('/[#?].*$/', '', $url) . $u; }
            return (string) preg_replace('#/[^/]*$#', '/', (string) preg_replace('/[#?].*$/', '', $url)) . $u;
        };
        $index = 0;
        foreach ($q('//*') as $el) {
            /** @var \DOMElement $el */
            $index++;
            if ($el->hasAttribute('id')) {
                $id = $el->getAttribute('id');
                if (isset($d->ids[$id])) { $d->duplicateIds[$id] = true; }
                $d->ids[$id] = true;
            }
        }
        if ($main !== null) {
            $i = 0;
            foreach ($q('.//h1|.//h2|.//h3|.//h4|.//h5|.//h6', $main) as $h) {
                $d->headings[] = ['level' => (int) substr($h->nodeName, 1), 'text' => self::clean($h->textContent), 'id' => $h instanceof \DOMElement ? $h->getAttribute('id') : '', 'index' => $i++];
            }
            $i = 0;
            foreach ($q('.//p', $bodyRoot ?? $main) as $p) {
                $t = self::clean($p->textContent);
                $d->paragraphs[] = ['text' => $t, 'words' => self::wordCount($t), 'sentences' => self::sentenceCount($t), 'index' => $i++];
            }
            $d->text = self::clean(($bodyRoot ?? $main)->textContent);
            $d->words = self::wordCount(implode(' ', array_column($d->paragraphs, 'text')) ?: $d->text);
            foreach ($q('.//time[@datetime]', $main) as $t) { $d->times[] = $t->getAttribute('datetime'); }
            foreach ($q(".//nav[.//a[starts-with(@href,'#')]]|.//*[contains(concat(' ',@class,' '),' toc ') or contains(@class,'-toc')][.//a[starts-with(@href,'#')]]", $main) as $toc) {
                $d->hasToc = true;
                foreach ($q(".//a[starts-with(@href,'#')]", $toc) as $a) { $d->tocTargets[] = substr($a->getAttribute('href'), 1); }
            }
        }
        $i = 0;
        foreach ($q('//body//a[@href]') as $a) {
            /** @var \DOMElement $a */
            $href = trim($a->getAttribute('href'));
            $imgs = $q('.//img', $a);
            $name = self::clean($a->getAttribute('aria-label') ?: $a->textContent);
            if ($name === '' && $imgs !== []) { $name = self::clean($imgs[0]->getAttribute('alt')); }
            $absHref = $abs($href);
            $lh = strtolower((string) parse_url($absHref, PHP_URL_HOST));
            $d->links[] = ['href' => $href, 'text' => self::clean($a->textContent), 'name' => $name, 'rel' => strtolower($a->getAttribute('rel')),
                'internal' => $href !== '' && ($href[0] === '/' || $href[0] === '#' || $lh === '' || $lh === $host), 'image' => $imgs !== [],
                'index' => $i++, 'abs' => $absHref, 'hidden' => strtolower($a->getAttribute('aria-hidden')) === 'true' || $a->getAttribute('tabindex') === '-1',
                'inMain' => $main !== null && self::within($a, $main)];
        }
        $i = 0;
        foreach ($q('//body//img') as $img) {
            /** @var \DOMElement $img */
            $fig = $img->parentNode;
            $caption = '';
            for ($n = $img->parentNode, $g = 0; $n instanceof \DOMElement && $g < 3; $n = $n->parentNode, $g++) {
                if ($n->nodeName === 'figure') { $cap = $q('.//figcaption', $n)[0] ?? null; $caption = $cap ? self::clean($cap->textContent) : ''; break; }
            }
            $d->images[] = ['src' => $img->getAttribute('src'), 'alt' => $img->hasAttribute('alt') ? $img->getAttribute('alt') : null,
                'width' => $img->getAttribute('width'), 'height' => $img->getAttribute('height'), 'loading' => strtolower($img->getAttribute('loading')),
                'decoding' => strtolower($img->getAttribute('decoding')), 'srcset' => $img->hasAttribute('srcset') || ($fig instanceof \DOMElement && $fig->nodeName === 'picture'),
                'sizes' => $img->hasAttribute('sizes'), 'fetchpriority' => strtolower($img->getAttribute('fetchpriority')), 'title' => $img->getAttribute('title'),
                'caption' => $caption, 'index' => $i++, 'abs' => $abs($img->getAttribute('src')), 'inMain' => $main !== null && self::within($img, $main),
                'hidden' => self::ariaHidden($img)];
        }
        return $d;
    }

    /** Inside the content root, but not inside a nested card (<article>), <aside>, <nav> or <footer> of it. */
    private static function within(\DOMNode $n, \DOMNode $ancestor): bool
    {
        for ($p = $n->parentNode; $p !== null; $p = $p->parentNode) {
            if ($p->isSameNode($ancestor)) { return true; }
            if ($p instanceof \DOMElement && in_array($p->nodeName, ['article', 'aside', 'nav', 'footer'], true)) { return false; }
        }
        return false;
    }

    private static function ariaHidden(\DOMNode $n): bool
    {
        for ($p = $n; $p instanceof \DOMElement; $p = $p->parentNode) {
            if (strtolower($p->getAttribute('aria-hidden')) === 'true') { return true; }
        }
        return false;
    }

    public static function clean(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    public static function wordCount(string $s): int
    {
        return count(preg_split('/[^\p{L}\p{M}\p{N}\'’-]+/u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    /** Sentences end with . ! ? or the Devanagari danda (।), followed by space or the end. */
    public static function sentences(string $s): array
    {
        $parts = preg_split('/(?<=[.!?।])\s+(?=[\p{Lu}\p{Lo}"“‘(0-9])/u', trim($s), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return array_values(array_filter(array_map('trim', $parts), static fn (string $x): bool => self::wordCount($x) > 0));
    }

    public static function sentenceCount(string $s): int
    {
        return count(self::sentences($s));
    }

    public function meta(string $key): ?string
    {
        return $this->metas[strtolower($key)][0] ?? null;
    }
}
