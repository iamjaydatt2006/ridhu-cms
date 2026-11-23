<?php

declare(strict_types=1);

namespace App;

/**
 * News feeds: RSS 2.0, Atom 1.0 and JSON Feed 1.1 from one query, for the latest stories or
 * one category, author or tag.
 *
 *   /feed.xml (also /feed, /rss.xml, /feed/rss.xml)   RSS, latest
 *   /atom.xml                                          Atom, latest
 *   /feed.json                                         JSON Feed, latest
 *   /feed/{category|author|tag}/{slug}.xml|.atom|.json
 *
 * Items follow the same eligibility rule as the sitemaps (Sitemap::ELIGIBLE): published, public,
 * indexable, self-canonical. Dates are the original publication time and the editorial
 * modification time. Every item id/guid is a tag: URI built from the article id, so it stays the
 * same when a headline or URL changes. Full text is sent only when Admin → SEO → Feeds allows it,
 * and always through the HTML sanitiser.
 */
final class Feed
{
    public const FORMATS = ['rss' => ['application/rss+xml', 'xml'], 'atom' => ['application/atom+xml', 'atom'], 'json' => ['application/feed+json', 'json']];

    public static function limit(): int
    {
        return max(5, min(100, (int) SeoConfig::get('seo_feed_items')));
    }

    public static function fullText(): bool
    {
        return setting('seo_feed_full', '0') === '1';
    }

    /** Public URL of a feed. */
    public static function url(string $format = 'rss', string $type = '', string $key = ''): string
    {
        $o = Seo::origin();
        if ($type === '') {
            return $o . ['rss' => '/feed.xml', 'atom' => '/atom.xml', 'json' => '/feed.json'][$format];
        }
        if ($type === 'breaking') {
            return $o . '/feed/breaking.' . self::FORMATS[$format][1];
        }
        if ($type === 'web-stories') {
            return $o . '/feed/web-stories' . ($key === 'all' || $key === '' ? '' : '/' . rawurlencode($key)) . '.' . self::FORMATS[$format][1];
        }
        return $o . '/feed/' . $type . '/' . rawurlencode($key) . '.' . self::FORMATS[$format][1];
    }

    /**
     * Describe a feed source, or null when it does not exist (→ 404).
     * @return array{type:string,key:string,title:string,description:string,home:string,where:string,params:array<string,mixed>}|null
     */
    public static function source(string $type = '', string $key = ''): ?array
    {
        $site = Seo::siteName();
        $desc = (string) (setting('default_meta_desc', '') ?: (SeoConfig::isNews() ? 'Latest news from ' : 'Latest from ') . $site);
        if ($type === '') {
            return ['type' => '', 'key' => '', 'title' => $site . (SeoConfig::isNews() ? ' — Latest News' : ''), 'description' => $desc, 'home' => Seo::origin() . '/', 'where' => '', 'params' => []];
        }
        $key = (string) preg_replace('/[^A-Za-z0-9_.-]/', '', $key);
        if ($key === '') {
            return null;
        }
        switch ($type) {
            case 'breaking':
                return $key !== 'all' ? null : ['type' => 'breaking', 'key' => 'all', 'title' => $site . ' — Breaking News', 'description' => 'Stories marked as breaking news on ' . $site,
                    'home' => Seo::canonical(articles_archive_url(['show' => 'breaking'])), 'where' => ' AND a.is_breaking = 1', 'params' => []];
            case 'web-stories':
                if ($key === 'all') {
                    return ['type' => 'web-stories', 'key' => 'all', 'title' => $site . ' — Web Stories', 'description' => 'Web stories from ' . $site, 'home' => Seo::canonical('web-stories/'), 'where' => '', 'params' => []];
                }
                $c = Categories::findBySlug($key);
                return $c === null ? null : ['type' => 'web-stories', 'key' => (string) $c['slug'], 'title' => $site . ' — ' . $c['name'] . ' Web Stories', 'description' => 'Web stories in ' . $c['name'] . ' from ' . $site,
                    'home' => Seo::canonical('web-stories/category/' . rawurlencode((string) $c['slug'])), 'where' => '', 'params' => ['cat' => (int) $c['id']]];
            case 'category':
                $c = Categories::findBySlug($key);
                if ($c === null) {
                    return null;
                }
                return ['type' => 'category', 'key' => (string) $c['slug'], 'title' => $site . ' — ' . $c['name'],
                    'description' => trim((string) ($c['meta_desc'] ?: $c['description'])) ?: 'Latest ' . $c['name'] . ' news from ' . $site,
                    'home' => Seo::canonical(category_url((string) $c['slug'])),
                    'where' => ' AND (a.category_id = :cid OR a.id IN (SELECT article_id FROM article_category WHERE category_id = :cid2))',
                    'params' => [':cid' => (int) $c['id'], ':cid2' => (int) $c['id']]];
            case 'author':
                // the public address (/feed/author/{slug}.xml); older feed links used the login name: still answered
                $u = Database::selectOne('SELECT u.id, u.name, u.username, u.author_slug FROM users u WHERE (u.author_slug = :s OR u.username = :u) AND ' . Authors::eligibleSql()
                    . ' ORDER BY u.author_slug = :s2 DESC LIMIT 1', [':s' => strtolower($key), ':u' => $key, ':s2' => strtolower($key)]);
                if ($u === null) {
                    return null;
                }
                return ['type' => 'author', 'key' => (string) $u['author_slug'], 'title' => $site . ' — ' . $u['name'],
                    'description' => 'Stories by ' . $u['name'] . ' on ' . $site, 'home' => Seo::canonical(author_url((string) $u['username'])),
                    'where' => ' AND ' . Collab\Credits::creditsSql((int) $u['id']), 'params' => []];
            case 'tag':
                $t = Tags::bySlug(strtolower($key));
                if ($t === null) {
                    return null;
                }
                return ['type' => 'tag', 'key' => (string) $t['slug'], 'title' => $site . ' — #' . $t['name'],
                    'description' => 'Stories tagged ' . $t['name'] . ' on ' . $site, 'home' => Seo::canonical('tag/' . rawurlencode((string) $t['slug'])),
                    'where' => ' AND a.id IN (SELECT article_id FROM article_tag WHERE tag_id = :tid)', 'params' => [':tid' => (int) $t['id']]];
        }
        return null;
    }

    /** Newest eligible stories of a source. */
    public static function items(array $src): array
    {
        if ($src['type'] === 'web-stories') {
            return self::storyItems((int) ($src['params']['cat'] ?? 0));
        }
        return Database::select(
            'SELECT a.id, a.slug, a.title, a.subtitle, a.content, a.featured_image, a.image_alt, a.image_caption, a.meta_keywords,
                    a.published_at, a.modified_at, c.name AS category_name, u.name AS author_name, u.username AS author_username
               FROM articles a JOIN categories c ON c.id = a.category_id JOIN users u ON u.id = a.author_id
              WHERE ' . Sitemap::ELIGIBLE . $src['where'] . '
              ORDER BY a.published_at DESC, a.id DESC LIMIT ' . self::limit(),
            $src['params']
        );
    }

    /** Published stories shaped like feed items: link to the AMP page, poster as the image. */
    private static function storyItems(int $catId): array
    {
        $out = [];
        foreach (WebStories::published(max(1, min(60, self::limit())), $catId) as $s) {
            $row = WebStories::find((int) $s['id']);
            $au = Database::selectOne('SELECT name, username FROM users WHERE id = :id', [':id' => (int) ($row['author_id'] ?? 0)]);
            $desc = trim((string) ($row['meta_desc'] ?: $row['sub'])) ?: (string) $row['title'];
            $out[] = [
                'kind' => 'story', 'id' => (int) $s['id'], 'slug' => (string) $s['slug'], 'url' => Seo::canonical('web-stories/' . rawurlencode((string) $s['slug'])), 'title' => (string) $s['title'],
                'subtitle' => $desc, 'content' => '', 'featured_image' => WebStories::cardImage($row), 'image_alt' => (string) $s['title'], 'image_caption' => '',
                'meta_keywords' => (string) ($row['tags'] ?? ''), 'published_at' => (string) $s['published_at'], 'modified_at' => (string) ($row['modified_at'] ?? $s['published_at']),
                'category_name' => (string) ($s['category_name'] ?? ''), 'author_name' => (string) ($au['name'] ?? ''), 'author_username' => (string) ($au['username'] ?? ''),
            ];
        }
        return $out;
    }

    /** Address of an item: the story page for a web story, the article page otherwise. */
    private static function itemUrl(array $a): string
    {
        return (string) ($a['url'] ?? '') !== '' ? (string) $a['url'] : Seo::canonical(article_url((string) $a['slug']));
    }

    /* ------------------------------------------------------------------ shared item data */

    /** Stable, unique id for an article in every feed format (RFC 4151 tag URI). */
    public static function itemId(array $a): string
    {
        // The authority is the brand domain (config/brand.php), not the request host, so ids survive
        // a move between www/non-www, staging and production.
        $host = strtolower((string) (brand('domain', '') ?: parse_url(Seo::origin(), PHP_URL_HOST)));
        return 'tag:' . $host . ',' . substr((string) $a['published_at'], 0, 4) . ':' . (($a['kind'] ?? '') === 'story' ? 'story-' : 'article-') . (int) $a['id'];
    }

    private static function summary(array $a): string
    {
        $s = trim(Seo::plain((string) ($a['subtitle'] ?? '')));
        return $s !== '' ? $s : Seo::trim(Seo::plain((string) $a['content']), 300);
    }

    /** Sanitised article HTML with absolute links, plus the lead image. */
    private static function html(array $a): string
    {
        if (($a['kind'] ?? '') === 'story') {
            $img = Seo::abs((string) $a['featured_image']);
            return ($img !== '' ? '<p><a href="' . htmlspecialchars(self::itemUrl($a), ENT_QUOTES) . '"><img src="' . htmlspecialchars($img, ENT_QUOTES) . '" alt="' . htmlspecialchars((string) $a['title'], ENT_QUOTES) . '"></a></p>' : '')
                . '<p>' . htmlspecialchars((string) $a['subtitle'], ENT_QUOTES) . '</p><p><a href="' . htmlspecialchars(self::itemUrl($a), ENT_QUOTES) . '">Open the web story</a></p>';
        }
        $body = Html::clean((string) $a['content'], (string) $a['title']);
        $body = (string) preg_replace_callback('#\b(src|href)="(/[^"/][^"]*)"#', static fn (array $m): string => $m[1] . '="' . htmlspecialchars(Seo::abs($m[2]), ENT_QUOTES) . '"', $body);
        $img  = Seo::abs((string) $a['featured_image']);
        if ($img !== '') {
            $body = '<figure><img src="' . htmlspecialchars($img, ENT_QUOTES) . '" alt="' . htmlspecialchars((string) ($a['image_alt'] ?: $a['title']), ENT_QUOTES) . '">'
                . (trim((string) $a['image_caption']) !== '' ? '<figcaption>' . htmlspecialchars((string) $a['image_caption'], ENT_QUOTES) . '</figcaption>' : '') . '</figure>' . $body;
        }
        return $body;
    }

    /** @return list<string> category + tags */
    private static function categories(array $a): array
    {
        $out = [];
        if (trim((string) $a['category_name']) !== '') {
            $out[] = trim((string) $a['category_name']);
        }
        foreach (explode(',', (string) ($a['meta_keywords'] ?? '')) as $t) {
            $t = trim($t);
            if ($t !== '' && !in_array(mb_strtolower($t), array_map('mb_strtolower', $out), true)) {
                $out[] = $t;
            }
        }
        return array_slice($out, 0, 10);
    }

    /** Lead image as an RSS enclosure: only for local files, whose size and type are known. @return array{url:string,length:int,type:string}|null */
    private static function enclosure(string $src): ?array
    {
        $abs = Seo::abs($src);
        if ($abs === '' || !str_starts_with($abs, Seo::origin() . '/')) {
            return null;
        }
        $file = APP_ROOT . rawurldecode((string) parse_url($abs, PHP_URL_PATH));
        if (!str_starts_with((string) parse_url($abs, PHP_URL_PATH), '/assets/') || !is_file($file)) {
            return null;
        }
        $type = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'][strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? null;
        return $type === null ? null : ['url' => $abs, 'length' => (int) filesize($file), 'type' => $type];
    }

    /** "email (Name)" as RSS requires; '' when the setting is not a valid address. */
    private static function rssPerson(string $key): string
    {
        $v = trim((string) setting($key, ''));
        if (!preg_match('/^(\S+@\S+)(?:\s+\((.+)\))?$/', $v, $m) || !filter_var($m[1], FILTER_VALIDATE_EMAIL)) {
            return '';
        }
        return $m[1] . ' (' . ($m[2] ?? Seo::siteName()) . ')';
    }

    private static function updated(array $items): string
    {
        $max = '';
        foreach ($items as $a) {
            $d = (string) ($a['modified_at'] ?: $a['published_at']);
            $max = $d > $max ? $d : $max;
        }
        return $max !== '' ? $max : date('Y-m-d H:i:s');
    }

    /* ------------------------------------------------------------------ output */

    /** Write a feed to $tmp; returns the number of items. */
    public static function write(string $format, array $src, string $tmp): int
    {
        $items = self::items($src);
        if ($format === 'json') {
            return file_put_contents($tmp, self::json($src, $items)) === false ? throw new \RuntimeException('write failed') : count($items);
        }
        $w = new \XMLWriter();
        $w->openUri($tmp);
        $w->setIndent(true);
        $w->setIndentString('  ');
        $w->startDocument('1.0', 'UTF-8');
        $format === 'atom' ? self::atom($w, $src, $items) : self::rss($w, $src, $items);
        $w->endDocument();
        $w->flush();
        return count($items);
    }

    private static function rss(\XMLWriter $w, array $src, array $items): void
    {
        $self = self::url('rss', $src['type'], $src['key']);
        $w->startElement('rss');
        $w->writeAttribute('version', '2.0');
        foreach (['atom' => 'http://www.w3.org/2005/Atom', 'content' => 'http://purl.org/rss/1.0/modules/content/', 'dc' => 'http://purl.org/dc/elements/1.1/', 'media' => 'http://search.yahoo.com/mrss/'] as $p => $ns) {
            $w->writeAttribute('xmlns:' . $p, $ns);
        }
        $w->startElement('channel');
        $w->writeElement('title', $src['title']);
        $w->writeElement('link', $src['home']);
        $w->writeElement('description', $src['description']);
        $w->writeElement('language', Seo::inLanguage());
        if (($c = trim((string) setting('seo_feed_copyright', ''))) !== '') {
            $w->writeElement('copyright', strtr($c, ['{{year}}' => date('Y'), '{{site_name}}' => Seo::siteName()]));
        }
        foreach (['managingEditor' => 'seo_feed_editor', 'webMaster' => 'seo_feed_webmaster'] as $el => $key) {
            if (($p = self::rssPerson($key)) !== '') {
                $w->writeElement($el, $p);
            }
        }
        $w->writeElement('lastBuildDate', date(DATE_RSS, (int) strtotime(self::updated($items))));
        $w->writeElement('generator', 'Ridhu CMS');
        $w->writeElement('docs', 'https://www.rssboard.org/rss-specification');
        $w->writeElement('ttl', '15');
        $logo = SiteIcon::src(192);
        if (preg_match('#\.(png|jpe?g|gif)(\?.*)?$#i', $logo)) {          // RSS images must be GIF, JPEG or PNG
            $w->startElement('image');
            $w->writeElement('url', Seo::abs($logo));
            $w->writeElement('title', $src['title']);
            $w->writeElement('link', $src['home']);
            $w->endElement();
        }
        $w->startElement('atom:link');
        $w->writeAttribute('href', $self);
        $w->writeAttribute('rel', 'self');
        $w->writeAttribute('type', 'application/rss+xml');
        $w->endElement();
        $full = self::fullText();
        foreach ($items as $a) {
            $url = self::itemUrl($a);
            $w->startElement('item');
            $w->writeElement('title', Seo::plain((string) $a['title']));
            $w->writeElement('link', $url);
            $w->startElement('guid');
            $w->writeAttribute('isPermaLink', 'false');
            $w->text(self::itemId($a));
            $w->endElement();
            $w->writeElement('pubDate', date(DATE_RSS, (int) strtotime((string) $a['published_at'])));
            $w->writeElement('dc:creator', (string) ($a['author_name'] ?: Seo::siteName()));
            foreach (self::categories($a) as $c) {
                $w->writeElement('category', $c);
            }
            $w->writeElement('description', self::summary($a));
            if ($full) {
                $w->startElement('content:encoded');
                $w->writeCdata(str_replace(']]>', ']]]]><![CDATA[>', self::html($a)));
                $w->endElement();
            }
            if (($enc = self::enclosure((string) $a['featured_image'])) !== null) {
                $w->startElement('enclosure');
                $w->writeAttribute('url', $enc['url']);
                $w->writeAttribute('length', (string) $enc['length']);
                $w->writeAttribute('type', $enc['type']);
                $w->endElement();
            }
            if (($img = Seo::abs((string) $a['featured_image'])) !== '') {
                $w->startElement('media:content');
                $w->writeAttribute('url', $img);
                $w->writeAttribute('medium', 'image');
                $w->endElement();
            }
            $w->endElement();
        }
        $w->endElement();
        $w->endElement();
    }

    private static function atom(\XMLWriter $w, array $src, array $items): void
    {
        $self = self::url('atom', $src['type'], $src['key']);
        $w->startElement('feed');
        $w->writeAttribute('xmlns', 'http://www.w3.org/2005/Atom');
        $w->writeAttribute('xml:lang', Seo::inLanguage());
        $w->writeElement('id', $self);
        $w->writeElement('title', $src['title']);
        $w->writeElement('subtitle', $src['description']);
        $w->writeElement('updated', (string) Seo::iso(self::updated($items)));
        foreach ([['self', $self, 'application/atom+xml'], ['alternate', $src['home'], 'text/html']] as [$rel, $href, $type]) {
            $w->startElement('link');
            $w->writeAttribute('rel', $rel);
            $w->writeAttribute('type', $type);
            $w->writeAttribute('href', $href);
            $w->endElement();
        }
        $w->startElement('author');
        $w->writeElement('name', SeoConfig::publisherName());
        $w->writeElement('uri', Seo::origin() . '/');
        $w->endElement();
        $w->startElement('generator');
        $w->writeAttribute('uri', 'https://github.com/iamjaydatt2006/ridhu-cms');
        $w->text('Ridhu CMS');
        $w->endElement();
        $w->writeElement('icon', Seo::abs(SiteIcon::src(192)));
        if (($c = trim((string) setting('seo_feed_copyright', ''))) !== '') {
            $w->writeElement('rights', strtr($c, ['{{year}}' => date('Y'), '{{site_name}}' => Seo::siteName()]));
        }
        $full = self::fullText();
        foreach ($items as $a) {
            $url = self::itemUrl($a);
            $w->startElement('entry');
            $w->writeElement('id', self::itemId($a));
            $w->writeElement('title', Seo::plain((string) $a['title']));
            $w->startElement('link');
            $w->writeAttribute('rel', 'alternate');
            $w->writeAttribute('type', 'text/html');
            $w->writeAttribute('href', $url);
            $w->endElement();
            $w->writeElement('published', (string) Seo::iso((string) $a['published_at']));
            $w->writeElement('updated', (string) Seo::iso((string) ($a['modified_at'] ?: $a['published_at'])));
            $w->startElement('author');
            $w->writeElement('name', (string) ($a['author_name'] ?: Seo::siteName()));
            if (($au = author_url((string) ($a['author_username'] ?? ''))) !== '') {
                $w->writeElement('uri', Seo::canonical($au));
            }
            $w->endElement();
            foreach (self::categories($a) as $c) {
                $w->startElement('category');
                $w->writeAttribute('term', $c);
                $w->endElement();
            }
            $w->startElement('summary');
            $w->writeAttribute('type', 'text');
            $w->text(self::summary($a));
            $w->endElement();
            if ($full) {
                $w->startElement('content');
                $w->writeAttribute('type', 'html');
                $w->text(self::html($a));
                $w->endElement();
            }
            $w->endElement();
        }
        $w->endElement();
    }

    private static function json(array $src, array $items): string
    {
        $full = self::fullText();
        $feed = [
            'version'       => 'https://jsonfeed.org/version/1.1',
            'title'         => $src['title'],
            'home_page_url' => $src['home'],
            'feed_url'      => self::url('json', $src['type'], $src['key']),
            'description'   => $src['description'],
            'language'      => Seo::inLanguage(),
            'icon'          => Seo::abs(SiteIcon::src(512)),
            'favicon'       => Seo::abs(SiteIcon::src(32)),
            'authors'       => [['name' => SeoConfig::publisherName(), 'url' => Seo::origin() . '/']],
            'items'         => [],
        ];
        foreach ($items as $a) {
            $it = [
                'id'             => self::itemId($a),
                'url'            => self::itemUrl($a),
                'title'          => Seo::plain((string) $a['title']),
                'summary'        => self::summary($a),
                'date_published' => Seo::iso((string) $a['published_at']),
                'date_modified'  => Seo::iso((string) ($a['modified_at'] ?: $a['published_at'])),
                'authors'        => [array_filter(['name' => (string) ($a['author_name'] ?: Seo::siteName()),
                    'url' => ($au = author_url((string) ($a['author_username'] ?? ''))) !== '' ? Seo::canonical($au) : null])],
                'tags'           => self::categories($a),
            ];
            if ($full) {
                $it['content_html'] = self::html($a);
            } else {
                $it['content_text'] = self::summary($a);
            }
            if (($img = Seo::abs((string) $a['featured_image'])) !== '') {
                $it['image'] = $img;
            }
            $feed['items'][] = $it;
        }
        return (string) json_encode($feed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** Cached file for a feed (regenerated after content changes). */
    public static function file(string $format, array $src, bool $force = false): string
    {
        $name = 'feed-' . $format . '-' . ($src['type'] ?: 'latest') . ($src['key'] !== '' ? '-' . strtolower((string) preg_replace('/[^a-z0-9-]/i', '-', $src['key'])) : '') . '.' . ($format === 'json' ? 'json' : 'xml');
        return SitemapStore::get($name, ['feed'], static fn (string $tmp): int => self::write($format, $src, $tmp), $force);
    }

    /** <link rel="alternate"> tags for a page head (site feeds + an optional section feed). */
    public static function discovery(string $type = '', string $key = '', string $label = ''): string
    {
        $site = htmlspecialchars(Seo::siteName(), ENT_QUOTES);
        $out  = '<link rel="alternate" type="application/rss+xml" title="' . $site . ' — RSS" href="' . htmlspecialchars(self::url('rss'), ENT_QUOTES) . '">' . "\n"
              . '<link rel="alternate" type="application/atom+xml" title="' . $site . ' — Atom" href="' . htmlspecialchars(self::url('atom'), ENT_QUOTES) . '">' . "\n"
              . '<link rel="alternate" type="application/feed+json" title="' . $site . ' — JSON Feed" href="' . htmlspecialchars(self::url('json'), ENT_QUOTES) . '">' . "\n"
              . '<link rel="alternate" type="application/rss+xml" title="' . $site . ' — Breaking News RSS" href="' . htmlspecialchars(self::url('rss', 'breaking', 'all'), ENT_QUOTES) . '">' . "\n";
        if ($type !== '' && $key !== '') {
            $out .= '<link rel="alternate" type="application/rss+xml" title="' . $site . ' — ' . htmlspecialchars($label, ENT_QUOTES) . ' RSS" href="' . htmlspecialchars(self::url('rss', $type, $key), ENT_QUOTES) . '">' . "\n";
        }
        return $out;
    }
}
