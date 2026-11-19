<?php

declare(strict_types=1);

namespace App;

/**
 * Validation report for one web story. Every check ends in one of:
 *   valid | warning | error | na (not applicable) | untested (could not be run — never shown as valid)
 *
 * Checks before publishing (the story is not public yet): fields, pages, media files, AMP validator,
 * required amp-story markup, structured data, meta tags. Checks after publishing (live requests to the
 * site): HTTP status, indexability, sitemap and feed inclusion, links.
 */
final class StoryReport
{
    /** @var list<array{group:string,check:string,level:string,text:string,fix:string}> */
    private array $rows = [];

    private function add(string $group, string $check, string $level, string $text, string $fix = ''): void
    {
        $this->rows[] = ['group' => $group, 'check' => $check, 'level' => $level, 'text' => $text, 'fix' => $fix];
    }

    /**
     * @param bool $live also send requests to the public site (status, sitemap, feed, links)
     * @return array{rows:list<array<string,string>>,errors:int,warnings:int,untested:int,ran_at:string,blocking:list<string>}
     */
    public static function run(array $story, bool $live = true): array
    {
        $r = new self();
        $s = WebStories::findBySlug((string) $story['slug'], false) ?? $story;
        $published = $s['status'] === 'published' && !empty($s['published_at']) && strtotime((string) $s['published_at']) <= time();
        if (empty($s['published_at'])) {
            $s['published_at'] = date('Y-m-d H:i:s');      // checked as it would be published now
        }
        $pages = WebStories::pages($s);
        $r->fields($s, $pages);
        $r->pageChecks($s, $pages);
        $r->media($s, $pages);
        $html = StoryAmp::render($s, ['preview' => true]);
        $r->amp($html);
        $r->markup($html, $s);
        if ($live && $published) {
            $r->public($s);
        } else {
            foreach (['HTTP status', 'Indexability', 'Sitemap', 'Story feed'] as $c) {
                $r->add('Public page', $c, 'na', 'The story is not public yet; checked after it is published.');
            }
        }
        $r->links($pages, $live);
        $count = static fn (string $l): int => count(array_filter($r->rows, static fn (array $x): bool => $x['level'] === $l));
        $blocking = array_values(array_map(static fn (array $x): string => $x['check'] . ': ' . $x['text'],
            array_filter($r->rows, static fn (array $x): bool => $x['level'] === 'error' && $x['group'] !== 'Public page' && $x['group'] !== 'Links')));
        $out = ['rows' => $r->rows, 'errors' => $count('error'), 'warnings' => $count('warning'), 'untested' => $count('untested'), 'ran_at' => date('c'), 'blocking' => $blocking];
        Database::execute('UPDATE web_stories SET report = :r, report_at = NOW() WHERE id = :id', [':r' => (string) json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ':id' => (int) $s['id']]);
        return $out;
    }

    /* ---------------- fields ---------------- */

    private function fields(array $s, array $pages): void
    {
        $g = 'Story details';
        $t = trim((string) $s['title']);
        $this->add($g, 'Title', $t === '' ? 'error' : (mb_strlen($t) > 70 ? 'warning' : 'valid'), $t === '' ? 'No title.' : mb_strlen($t) . ' characters.', mb_strlen($t) > 70 ? 'Titles over 70 characters are often cut off; shorten it.' : '');
        $dup = $t !== '' ? (int) Database::scalar("SELECT COUNT(*) FROM web_stories WHERE title = :t AND id <> :id AND status IN ('published','scheduled')", [':t' => $t, ':id' => (int) $s['id']]) : 0;
        $this->add($g, 'Unique title', $dup > 0 ? 'warning' : 'valid', $dup > 0 ? 'Another published story has the same title.' : 'No other story has this title.', $dup > 0 ? 'Give each story its own title so search results can tell them apart.' : '');
        $d = trim((string) ($s['meta_desc'] ?? ''));
        $this->add($g, 'Description', $d === '' ? 'warning' : (mb_strlen($d) > 155 ? 'warning' : 'valid'), $d === '' ? 'No description; the subtitle or title is used.' : mb_strlen($d) . ' characters.', $d === '' ? 'Write one or two sentences about the story.' : (mb_strlen($d) > 155 ? 'Keep it to 155 characters.' : ''));
        $this->add($g, 'Author', empty($s['author_name']) ? 'error' : 'valid', empty($s['author_name']) ? 'No author.' : (string) $s['author_name'], empty($s['author_name']) ? 'Choose the author in Story information.' : '');
        $this->add($g, 'Publisher', 'valid', Seo::siteName() . ' (from Site Settings).');
        $this->add($g, 'Category', empty($s['category_id']) ? 'warning' : 'valid', empty($s['category_id']) ? 'No category.' : (string) ($s['category_name'] ?? ''), empty($s['category_id']) ? 'Without a category the story is missing from category pages and feeds.' : '');
        $n = count($pages);
        $this->add($g, 'Pages', $n === 0 ? 'error' : ($n < 4 ? 'warning' : ($n > 30 ? 'error' : 'valid')), $n . ' page(s).', $n < 4 ? 'Google recommends 4 to 30 pages.' : '');
        $pp = trim((string) ($s['poster_portrait'] ?? ''));
        if ($pp === '') {
            $this->add($g, 'Portrait poster', 'error', 'Not set.', 'Choose a 3:4 image of at least 640 x 853 px (no text on it) under Posters and logo.');
        } else {
            $this->img($g, 'Portrait poster', $pp, 'portrait');
        }
        foreach (['poster_square' => ['square', 'Square poster'], 'poster_landscape' => ['landscape', 'Landscape poster']] as $k => [$rule, $label]) {
            if (trim((string) ($s[$k] ?? '')) !== '') {
                $this->img($g, $label, (string) $s[$k], $rule);
            } else {
                $this->add($g, $label, 'warning', 'Not set (optional).', 'A ' . ($rule === 'square' ? '1:1, 640 x 640 px' : '4:3, 853 x 640 px') . ' poster lets more surfaces show the story.');
            }
        }
        $logo = trim((string) ($s['publisher_logo'] ?? '')) ?: trim((string) (Settings::raw('stories_logo') ?? ''));
        if ($logo === '') {
            $logo = brand_asset('brand_favicon', 'img/favicon-192.png');
            $this->img($g, 'Publisher logo', (string) parse_url($logo, PHP_URL_PATH), 'logo', 'Site icon used; set a square logo in Story Settings.');
        } else {
            $this->img($g, 'Publisher logo', $logo, 'logo');
        }
        if (($s['robots'] ?? '') === 'noindex') {
            $this->add($g, 'Search indexing', 'warning', 'Set to "do not index" for this story.', 'Untick "Ask search engines not to index this story" if it should appear in search.');
        }
    }

    private function img(string $g, string $label, string $url, string $rule, string $note = ''): void
    {
        $c = WebStories::checkImage($url, $rule, $label);
        $level = ['ok' => 'valid', 'error' => 'error', 'warning' => 'warning', 'unknown' => 'untested'][$c['level']];
        $this->add($g, $label, $level, $c['text'] . ($note !== '' ? ' ' . $note : ''), $level === 'error' ? 'Upload a larger image, or crop it to the right shape.' : ($level === 'untested' ? 'Upload the image to the media library so its size can be checked.' : ''));
    }

    /* ---------------- pages ---------------- */

    private function pageChecks(array $s, array $pages): void
    {
        $v = WebStories::validate($s, $pages);
        foreach ($v['errors'] as $m) { $this->add('Pages', 'Content', 'error', $m); }
        foreach ($v['publish'] as $m) { $this->add('Pages', 'Content', 'error', $m); }
        foreach ($v['warnings'] ?? [] as $m) { $this->add('Pages', 'Content', 'warning', $m); }
        if ($v['errors'] === [] && $v['publish'] === []) {
            $this->add('Pages', 'Content', 'valid', 'Every page has its required media, text and alternative text.');
        }
        $ids = array_column($pages, 'id');
        $this->add('Pages', 'Page ids', count($ids) === count(array_unique($ids)) ? 'valid' : 'error', count($ids) === count(array_unique($ids)) ? 'Every page has its own id.' : 'Two pages share an id.');
    }

    /* ---------------- media ---------------- */

    /** @return list<array{0:string,1:string}> [address, what] */
    private static function mediaList(array $s, array $pages): array
    {
        $out = [];
        $push = static function (string $u, string $what) use (&$out): void { if (trim($u) !== '') { $out[] = [trim($u), $what]; } };
        foreach (['poster_portrait' => 'portrait poster', 'poster_square' => 'square poster', 'poster_landscape' => 'landscape poster', 'publisher_logo' => 'publisher logo', 'background_audio' => 'story sound'] as $k => $w) {
            $push((string) ($s[$k] ?? ''), $w);
        }
        foreach ($pages as $i => $p) {
            $n = 'page ' . ($i + 1) . ' ';
            if (WebStories::isV2($p)) {
                if ($p['bg']['type'] !== 'color') { $push($p['bg']['src'], $n . 'background'); $push($p['bg']['poster'], $n . 'video poster'); $push($p['bg']['captions'], $n . 'captions'); }
                $push($p['audio'], $n . 'sound');
                foreach ($p['elements'] as $e) {
                    if ($e['type'] === 'image') { $push($e['src'], $n . 'photo'); }
                    if ($e['type'] === 'video') { $push($e['src'], $n . 'video'); $push($e['poster'], $n . 'video poster'); $push($e['captions'], $n . 'captions'); }
                }
            } else {
                $push($p['bg'], $n . 'background'); $push($p['bg_poster'], $n . 'video poster'); $push($p['image'], $n . 'photo'); $push($p['captions'], $n . 'captions'); $push($p['audio'], $n . 'sound');
            }
        }
        return $out;
    }

    private function media(array $s, array $pages): void
    {
        $list = self::mediaList($s, $pages);
        $seen = [];
        $broken = $unreach = $insecure = 0;
        $https = str_starts_with(Seo::origin(), 'https://');
        foreach ($list as [$u, $what]) {
            if (isset($seen[$u])) { continue; }
            $seen[$u] = true;
            if (preg_match('#^/?assets/uploads/#', $u)) {
                $f = APP_ROOT . '/' . ltrim((string) parse_url($u, PHP_URL_PATH), '/');
                if (!is_file($f) || str_contains($u, '..')) {
                    $broken++;
                    $this->add('Media', 'File', 'error', ucfirst($what) . ': the file ' . $u . ' is missing from the server.', 'Upload it again or choose another file.');
                }
                continue;
            }
            if (str_starts_with($u, 'http://')) {
                $insecure++;
                $this->add('Media', 'HTTPS', 'error', ucfirst($what) . ' uses http:// (' . $u . ').', 'Use an https:// address: AMP and Google require secure media.');
                continue;
            }
            $code = Http::status($u);
            if ($code === 0) {
                $unreach++;
                $this->add('Media', 'Reachable', 'untested', ucfirst($what) . ': could not reach ' . (string) parse_url($u, PHP_URL_HOST) . '.', 'Check the address in a browser.');
            } elseif ($code >= 400) {
                $broken++;
                $this->add('Media', 'Reachable', 'error', ucfirst($what) . ' answers HTTP ' . $code . ' (' . $u . ').', 'The file is gone or private. Choose another one.');
            }
        }
        if ($broken === 0 && $insecure === 0) {
            $this->add('Media', 'Files', $unreach > 0 ? 'untested' : 'valid', count($seen) . ' media file(s)' . ($unreach > 0 ? ', ' . $unreach . ' could not be reached from the server' : ', all present') . '.');
        }
        if (!$https) {
            $this->add('Media', 'Absolute HTTPS addresses', 'untested', 'This site runs on ' . Seo::origin() . ', so media addresses are http://. On the live https:// site they are https://.');
        } else {
            $this->add('Media', 'Absolute HTTPS addresses', 'valid', 'Media addresses are absolute https:// URLs on ' . (string) parse_url(Seo::origin(), PHP_URL_HOST) . '.');
        }
    }

    /* ---------------- AMP ---------------- */

    private function amp(string $html): void
    {
        $v = AmpValidator::validateHtml($html);
        if ($v['status'] === 'PASS') {
            $this->add('AMP', 'Official AMP validator', 'valid', 'The page is valid AMP (amphtml-validator).');
        } elseif ($v['status'] === 'FAIL') {
            foreach ($v['errors'] as $e) {
                $m = (string) ($e['message'] ?? '');
                $fix = (string) ($e['specUrl'] ?? '');
                if (!str_starts_with(Seo::origin(), 'https://') && (str_contains($m, "protocol 'http:'") || str_contains($m, 'relative URL'))) {
                    $fix = 'AMP needs https:// addresses for videos and caption files. This site runs on ' . Seo::origin() . ' (plain http), so this cannot pass here; on the https:// site it does.';
                }
                $this->add('AMP', 'Official AMP validator', 'error', 'Line ' . (int) ($e['line'] ?? 0) . ': ' . $m, $fix);
            }
        } else {
            $this->add('AMP', 'Official AMP validator', 'untested', 'Not run: ' . $v['reason'], 'Install Node.js and run npm install in tools/amp, or run node tools/amp/validate.mjs from another computer.');
        }
        $bytes = 0;
        if (preg_match('#<style amp-custom>(.*?)</style>#s', $html, $m)) {
            $bytes = strlen($m[1]);
        }
        $this->add('AMP', 'Style size', $bytes > 75000 ? 'error' : ($bytes > 60000 ? 'warning' : 'valid'), number_format($bytes) . ' of 75,000 bytes of CSS.', $bytes > 60000 ? 'Use fewer elements or fewer different styles.' : '');
    }

    /* ---------------- markup: amp-story, structured data, meta ---------------- */

    private function markup(string $html, array $s): void
    {
        $doc = new \DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NONET);
        libxml_clear_errors();
        $x = new \DOMXPath($doc);
        $story = $x->query('//amp-story')->item(0);
        $g = 'AMP story markup';
        if (!$story instanceof \DOMElement) {
            $this->add($g, 'amp-story', 'error', 'No <amp-story> element.');
            return;
        }
        foreach (['standalone', 'title', 'publisher', 'publisher-logo-src', 'poster-portrait-src'] as $a) {
            $ok = $story->hasAttribute($a) && ($a === 'standalone' || trim($story->getAttribute($a)) !== '');
            $this->add($g, $a, $ok ? 'valid' : 'error', $ok ? ($a === 'standalone' ? 'Present.' : mb_strimwidth($story->getAttribute($a), 0, 90, '…')) : 'Missing.');
        }
        foreach (['publisher-logo-src', 'poster-portrait-src'] as $a) {
            $u = $story->getAttribute($a);
            if ($u !== '' && !preg_match('#^https?://#', $u)) {
                $this->add($g, $a . ' address', 'error', 'Not an absolute address: ' . $u);
            }
        }
        $pages = $x->query('//amp-story-page');
        $this->add($g, 'Pages in the document', $pages->length > 0 ? 'valid' : 'error', $pages->length . ' amp-story-page element(s), including the closing page.');

        // structured data
        $g = 'Structured data';
        $blocks = $x->query('//script[@type="application/ld+json"]');
        $this->add($g, 'JSON-LD blocks', $blocks->length === 1 ? 'valid' : 'error', $blocks->length . ' block(s).', $blocks->length !== 1 ? 'There must be exactly one connected graph.' : '');
        $graph = [];
        foreach ($blocks as $b) {
            $j = json_decode((string) $b->textContent, true);
            if (!is_array($j)) {
                $this->add($g, 'JSON', 'error', 'A block is not valid JSON.');
                continue;
            }
            $graph = array_merge($graph, $j['@graph'] ?? [$j]);
        }
        $types = array_count_values(array_map(static fn ($n) => is_array($n['@type'] ?? '') ? implode('/', $n['@type']) : (string) ($n['@type'] ?? ''), $graph));
        $art = array_values(array_filter($graph, static fn ($n) => in_array($n['@type'] ?? '', ['Article', 'NewsArticle', 'BlogPosting'], true)));
        if (count($art) !== 1) {
            $this->add($g, 'Article', 'error', count($art) . ' article nodes (need exactly one).');
        } else {
            $a = $art[0];
            $this->add($g, 'Article type', 'valid', (string) $a['@type'] . ', one node, no conflicting article types.');
            foreach (['headline', 'description', 'image', 'datePublished', 'dateModified', 'author', 'publisher', 'mainEntityOfPage'] as $k) {
                $this->add($g, $k, empty($a[$k]) ? 'error' : 'valid', empty($a[$k]) ? 'Missing.' : (is_string($a[$k]) ? mb_strimwidth($a[$k], 0, 80, '…') : 'Present.'));
            }
            foreach ((array) ($a['image'] ?? []) as $im) {
                if (!is_string($im) || !preg_match('#^https?://#', $im)) {
                    $this->add($g, 'image address', 'error', 'Not an absolute URL: ' . (is_string($im) ? $im : json_encode($im)));
                }
            }
            foreach (['datePublished', 'dateModified'] as $k) {
                if (!empty($a[$k]) && !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})$/', (string) $a[$k])) {
                    $this->add($g, $k . ' format', 'error', 'Not an ISO 8601 time with a timezone: ' . $a[$k]);
                }
            }
            if (!empty($a['datePublished']) && !empty($a['dateModified']) && strtotime((string) $a['dateModified']) < strtotime((string) $a['datePublished'])) {
                $this->add($g, 'Dates', 'error', 'dateModified is before datePublished.');
            }
            $h = trim((string) ($a['headline'] ?? ''));
            if ($h !== '' && $h !== mb_substr(trim((string) $s['title']), 0, mb_strlen($h))) {
                $this->add($g, 'Matches the story', 'warning', 'The headline differs from the story title.');
            }
        }
        $org = array_values(array_filter($graph, static fn ($n) => in_array($n['@type'] ?? '', ['Organization', 'NewsMediaOrganization'], true) && str_ends_with((string) ($n['@id'] ?? ''), '#organization')));
        $this->add($g, 'Publisher with logo', $org !== [] && !empty($org[0]['logo']) ? 'valid' : 'error', $org !== [] && !empty($org[0]['logo']) ? (string) $org[0]['name'] . ', logo present.' : 'The publisher node or its logo is missing.');
        $dupes = array_filter($types, static fn ($n, $t) => $n > 1 && in_array($t, ['WebSite', 'NewsArticle', 'Article', 'WebPage'], true), ARRAY_FILTER_USE_BOTH);
        $this->add($g, 'No duplicates', $dupes === [] ? 'valid' : 'error', $dupes === [] ? 'One WebSite, one WebPage, one article.' : 'Duplicated: ' . implode(', ', array_keys($dupes)));

        // meta tags
        $g = 'Meta tags';
        $one = static function (string $q) use ($x): array { $r = []; foreach ($x->query($q) as $n) { $r[] = $n instanceof \DOMElement ? ($n->getAttribute('content') ?: $n->getAttribute('href') ?: $n->textContent) : ''; } return $r; };
        $want = Seo::canonical('web-stories/' . rawurlencode((string) $s['slug']));
        $canon = $one('//link[@rel="canonical"]');
        $cu = trim((string) ($s['canonical_url'] ?? ''));
        $this->add($g, 'Canonical', count($canon) === 1 && ($canon[0] === $want || ($cu !== '' && $canon[0] === Seo::canonical($cu))) ? 'valid' : 'error', count($canon) . ' canonical tag(s)' . ($canon ? ': ' . $canon[0] : '') . '.', count($canon) !== 1 ? 'Exactly one canonical is needed.' : '');
        foreach (['//title' => 'Title tag', '//meta[@name="description"]' => 'Meta description', '//meta[@property="og:title"]' => 'og:title', '//meta[@property="og:description"]' => 'og:description',
                  '//meta[@property="og:image"]' => 'og:image', '//meta[@property="og:type"]' => 'og:type', '//meta[@name="twitter:card"]' => 'twitter:card', '//meta[@name="twitter:title"]' => 'twitter:title',
                  '//meta[@name="twitter:description"]' => 'twitter:description', '//meta[@name="twitter:image"]' => 'twitter:image', '//meta[@name="author"]' => 'author'] as $q => $label) {
            $v = $one($q);
            $this->add($g, $label, count($v) === 1 && trim($v[0]) !== '' ? 'valid' : (count($v) > 1 ? 'error' : 'error'), count($v) === 1 ? mb_strimwidth(trim($v[0]), 0, 90, '…') : (count($v) > 1 ? 'Appears ' . count($v) . ' times.' : 'Missing.'));
        }
        $lang = $doc->documentElement instanceof \DOMElement ? $doc->documentElement->getAttribute('lang') : '';
        $this->add($g, 'Language', $lang !== '' ? 'valid' : 'error', $lang !== '' ? 'lang="' . $lang . '"' : 'The page has no language.');
    }

    /* ---------------- public site ---------------- */

    private function public(array $s): void
    {
        $g = 'Public page';
        $url = WebStories::storyUrl((string) $s['slug']);
        $r = Http::get($url);
        if ($r === null) {
            $this->add($g, 'HTTP status', 'untested', 'The site did not answer ' . $url . '.');
            return;
        }
        $this->add($g, 'HTTP status', $r['code'] === 200 ? 'valid' : 'error', 'HTTP ' . $r['code'] . ' for ' . $url . '.', $r['code'] !== 200 ? 'The published story must answer 200.' : '');
        $xr = strtolower($r['headers']['x-robots-tag'] ?? '');
        $meta = preg_match('#<meta name="robots" content="([^"]*)"#', $r['body'], $m) ? strtolower($m[1]) : '';
        $noindex = str_contains($xr, 'noindex') || str_contains($meta, 'noindex');
        $this->add($g, 'Indexability', $noindex ? (($s['robots'] ?? '') === 'noindex' || !WebStories::settings()['index'] ? 'warning' : 'error') : 'valid', $noindex ? 'The page says noindex (' . trim($meta . ' ' . $xr) . ').' : 'Indexable: robots "' . $meta . '".', $noindex ? 'Published stories should be indexable unless you chose otherwise.' : '');
        $sm = Http::get(Seo::origin() . '/story-sitemap.xml');
        $loc = Seo::canonical('web-stories/' . rawurlencode((string) $s['slug']));
        if ($sm === null) {
            $this->add($g, 'Sitemap', 'untested', 'Could not read the story sitemap.');
        } else {
            $n = substr_count($sm['body'], '<loc>' . htmlspecialchars($loc, ENT_XML1) . '</loc>');
            $this->add($g, 'Sitemap', $n === 1 ? 'valid' : 'error', $n === 1 ? 'Listed once in story-sitemap.xml.' : 'Listed ' . $n . ' times in story-sitemap.xml.', $n === 0 ? 'Wait a minute for the sitemap to be rebuilt, or run tools/cron.php.' : '');
        }
        $f = Http::get(Seo::origin() . '/feed/web-stories.xml');
        $this->add($g, 'Story feed', $f === null ? 'untested' : (str_contains($f['body'], '<link>' . htmlspecialchars($loc, ENT_XML1) . '</link>') ? 'valid' : 'warning'),
            $f === null ? 'Could not read the feed.' : (str_contains($f['body'], '<link>' . htmlspecialchars($loc, ENT_XML1) . '</link>') ? 'In /feed/web-stories.xml.' : 'Not in the newest items of /feed/web-stories.xml.'));
    }

    private function links(array $pages, bool $live): void
    {
        $urls = [];
        foreach ($pages as $p) {
            if (WebStories::isV2($p)) {
                if ($p['cta']['url'] !== '') { $urls[] = $p['cta']['url']; }
                foreach ($p['elements'] as $e) { if ($e['link'] !== '') { $urls[] = $e['link']; } }
            } elseif ($p['cta_url'] !== '') {
                $urls[] = $p['cta_url'];
            }
        }
        $urls = array_values(array_unique($urls));
        if ($urls === []) {
            $this->add('Links', 'Links in the story', 'na', 'The story has no links.');
            return;
        }
        if (!$live) {
            $this->add('Links', 'Links in the story', 'untested', count($urls) . ' link(s) not checked.');
            return;
        }
        $bad = 0;
        foreach (array_slice($urls, 0, 20) as $u) {
            $c = Http::status($u);
            if ($c === 0) {
                $this->add('Links', 'Link', 'untested', 'Could not reach ' . $u . '.');
            } elseif ($c >= 400) {
                $bad++;
                $this->add('Links', 'Link', 'warning', $u . ' answers HTTP ' . $c . '.', 'Fix or remove the broken link.');
            }
        }
        if ($bad === 0) {
            $this->add('Links', 'Links in the story', 'valid', count($urls) . ' link(s) checked, none broken.');
        }
    }
}
