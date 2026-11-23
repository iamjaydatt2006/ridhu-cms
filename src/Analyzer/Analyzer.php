<?php

declare(strict_types=1);

namespace App\Analyzer;

use App\Database;
use App\Seo;

/**
 * On-page SEO and AI readiness analyzer (Admin → SEO & Distribution → SEO Analyzer, and the editor sidebar).
 * Three inputs: a URL (fetched through Fetcher), an article draft (rendered with the real SEO engine,
 * App\Seo, exactly as the published page would be), or pasted HTML / Markdown. The checks live in the
 * *Analyzer classes; this class runs them, scores them and orders the fixes.
 */
final class Analyzer
{
    public const VERSION = '1.0.0';
    public const MAX_INPUT = 2 * 1024 * 1024;

    /** @return array{ok:bool,error?:string,...} */
    public static function url(string $url, string $keyword): array
    {
        $url = trim($url);
        $f = Fetcher::fetch($url);
        if (!$f['ok']) {
            return ['ok' => false, 'error' => $f['error'] ?: 'The page could not be analysed.', 'fetch' => self::fetchInfo($f)];
        }
        $final = $f['final'];
        // report the public address, even when an own page was fetched from the internal one
        if (Fetcher::isOwn($url) && !Fetcher::isOwn($final)) {
            $final = $url;
        } elseif (Fetcher::isOwn($final)) {
            $final = rtrim(base_url(), '/') . (string) parse_url($final, PHP_URL_PATH) . (parse_url($final, PHP_URL_QUERY) ? '?' . parse_url($final, PHP_URL_QUERY) : '');
        }
        $d = Document::fromHtml($f['html'], $final);
        $c = new Context();
        $c->mode = 'url';
        $c->keyword = $keyword;
        $c->fetch = self::fetchInfo($f);
        $c->own = Fetcher::isOwn($final);
        $path = (string) (parse_url($final, PHP_URL_PATH) ?: '/');
        $c->robotsPath = $path . (parse_url($final, PHP_URL_QUERY) ? '?' . parse_url($final, PHP_URL_QUERY) : '');
        if ($c->own) {
            $c->robotsTxt = \App\RobotsTxt::render();
            if (preg_match('#^/article/([A-Za-z0-9][A-Za-z0-9_-]*)$#', $path, $m)) {
                $c->pageType = 'article';
                $c->template = 'article.php';
                $a = Database::selectOne("SELECT a.*, c.name AS category_name, u.name AS author_name FROM articles a LEFT JOIN categories c ON c.id = a.category_id LEFT JOIN users u ON u.id = a.author_id WHERE a.slug = :s", [':s' => $m[1]]);
                if ($a !== null) {
                    $c->articleId = (int) $a['id'];
                    $c->article = $a;
                    $c->slug = (string) $a['slug'];
                    if ($c->keyword === '') { $c->keyword = trim((string) ($a['focus_keyword'] ?? '')); }
                }
            } elseif (preg_match('#^/(article|category|tag|web-stories)/#', $path) || preg_match('#^/gallery/#', $path)) {
                $c->pageType = 'archive';
                $c->template = ['article' => 'article-archive.php', 'category' => 'category.php / category-archive.php', 'tag' => 'tag.php / tag-archive.php', 'web-stories' => 'web-stories.php', 'gallery' => 'gallery.php'][explode('/', $path)[1]] ?? '';
            } elseif (str_starts_with($path, '/author/')) {
                $c->pageType = 'author';
                $c->template = 'author.php';
            } elseif ($path === '/') {
                $c->pageType = 'home';
                $c->template = 'index.php';
            }
        } else {
            $c->pageType = ($d->meta('og:type') === 'article' || preg_match('/"@type"\s*:\s*"(News|Blog)?(Posting|Article)"/', implode(' ', $d->jsonld))) ? 'article' : ($path === '/' ? 'home' : 'page');
            $rb = Fetcher::fetchText((string) preg_replace('#^(https?://[^/]+).*$#', '$1', $final) . '/robots.txt');
            $c->robotsTxt = $rb;
        }
        $c->isNews = $c->pageType === 'article';
        $c->slug = $c->slug !== '' ? $c->slug : (string) basename($path);
        return self::run($d, $c) + ['fetch' => $c->fetch, 'target' => $final, 'kind' => 'url', 'article_id' => $c->articleId];
    }

    /** Analyse an unsaved draft: the page is rendered with the real SEO engine; nothing is stored. */
    public static function draft(array $in): array
    {
        $form = [];
        foreach (['title', 'subtitle', 'content', 'featured_image', 'image_caption', 'image_alt', 'image_credit', 'meta_keywords', 'type', 'video_url', 'source',
                  'meta_title', 'meta_desc', 'category_id', 'author_id', 'slug', 'focus_keyword', 'canonical_url', 'robots', 'schema_type', 'published_at', 'og_title', 'og_desc', 'og_image'] as $k) {
            $form[$k] = is_string($in[$k] ?? null) || is_numeric($in[$k] ?? null) ? (string) $in[$k] : '';
        }
        if (strlen($form['content']) > self::MAX_INPUT) {
            return ['ok' => false, 'error' => 'The article text is larger than 2 MB.'];
        }
        $id = (int) ($in['id'] ?? 0);
        $base = $id > 0 ? Database::selectOne('SELECT * FROM articles WHERE id = :id', [':id' => $id]) : null;
        $form['content'] = \App\Html::forStorage($form['content']);
        $rec = \App\Articles::previewRecord($form, $base);
        // previewRecord joins category and author in one query, so a draft without a category (or author) gets neither
        if (!array_key_exists('category_name', $rec)) {
            $cat = Database::selectOne('SELECT name, slug, color FROM categories WHERE id = :c', [':c' => (int) $form['category_id']]);
            $usr = Database::selectOne('SELECT name, avatar, username, designation, bio FROM users WHERE id = :u', [':u' => (int) ($form['author_id'] ?: \App\Auth::id())]);
            $rec += ['category_name' => (string) ($cat['name'] ?? ''), 'category_slug' => (string) ($cat['slug'] ?? ''), 'category_color' => (string) ($cat['color'] ?? ''),
                     'author_name' => (string) ($usr['name'] ?? ''), 'author_avatar' => (string) ($usr['avatar'] ?? ''), 'author_username' => (string) ($usr['username'] ?? ''),
                     'author_designation' => (string) ($usr['designation'] ?? ''), 'author_bio' => (string) ($usr['bio'] ?? '')];
        }
        foreach (['slug', 'canonical_url', 'robots', 'schema_type', 'focus_keyword', 'og_title', 'og_desc', 'og_image'] as $k) {
            if ($form[$k] !== '') { $rec[$k] = $form[$k]; }
        }
        $slug = $form['slug'] !== '' ? $form['slug'] : (string) ($base['slug'] ?? '');
        $rec['slug'] = $slug !== '' ? $slug : (slugify($form['title']) ?: 'preview');
        $published = (string) ($base['published_at'] ?? '');
        if ($form['published_at'] !== '' && strtotime($form['published_at'])) { $published = date('Y-m-d H:i:s', (int) strtotime($form['published_at'])); }
        $rec['published_at'] = $published !== '' ? $published : date('Y-m-d H:i:s');   // for the head only: shows the page as it will be published
        $rec['modified_at'] = $base['modified_at'] ?? $rec['published_at'];
        $tags = array_values(array_filter(array_map('trim', explode(',', $form['meta_keywords']))));
        $meta = Seo::forArticle($rec, $tags, array_filter([(string) ($rec['category_name'] ?? '')]), [], false);
        $body = \App\Html::clean((string) $rec['content'], (string) $rec['title']);
        $toc = article_toc($body);
        $fig = '';
        if ($rec['featured_image'] ?? '') {
            $fig = '<figure class="dyn-figure"><img src="' . e((string) $rec['featured_image']) . '"' . img_srcset((string) $rec['featured_image'], '100vw') . ' alt="' . e(Seo::articleImageAlt($rec)) . '"'
                . (($dims = seo_img_dims((string) $rec['featured_image'])) ? ' width="' . $dims[0] . '" height="' . $dims[1] . '"' : '') . ' fetchpriority="high" decoding="async">'
                . (Seo::articleImageCaption($rec) !== '' || Seo::articleImageCredit($rec) !== '' ? '<figcaption>' . e(Seo::articleImageCaption($rec)) . ' ' . e(Seo::articleImageCredit($rec)) . '</figcaption>' : '') . '</figure>';
        }
        $tocHtml = '';
        if ($toc['toc'] !== []) {
            $tocHtml = '<nav class="dyn-toc" aria-label="In this article"><ol>' . implode('', array_map(static fn ($t) => '<li><a href="#' . e($t['id']) . '">' . e($t['text']) . '</a></li>', $toc['toc'])) . '</ol></nav>';
        }
        $au = author_url((string) ($rec['author_username'] ?? ''));
        $author = $au !== '' ? '<a href="' . e($au) . '" rel="author">' . e((string) $rec['author_name']) . '</a>' : e((string) ($rec['author_name'] ?? ''));
        $html = '<!DOCTYPE html><html lang="' . e(Seo::inLanguage()) . '"><head>' . Seo::head($meta) . '</head><body><a class="skip-link" href="#content">Skip to content</a><main id="content">'
            . breadcrumb_html($meta['breadcrumbs']) . '<article><header><h1>' . e((string) $rec['title']) . '</h1>'
            . ($rec['subtitle'] ? '<p class="dek">' . e((string) $rec['subtitle']) . '</p>' : '')
            . '<p class="byline">' . $author . ' · <time datetime="' . e(date('c', (int) strtotime((string) $rec['published_at']))) . '">' . e((string) $rec['published_at']) . '</time></p></header>'
            . $fig . $tocHtml . $toc['html']
            . (trim($form['source']) !== '' ? '<p class="art-source"><span class="art-source-l">Source</span> ' . e($form['source']) . '</p>' : '')
            . '</article></main></body></html>';
        $d = Document::fromHtml($html, article_url((string) $rec['slug']));
        $c = new Context();
        $c->mode = 'draft';
        $c->own = true;
        $c->keyword = trim((string) ($in['keyword'] ?? '')) ?: trim($form['focus_keyword']);
        $c->pageType = 'article';
        $c->isNews = true;
        $c->slug = (string) $rec['slug'];
        $c->articleId = $id > 0 ? $id : null;
        $c->template = 'article.php';
        $c->article = $rec + ['source' => $form['source']];
        $c->article['published_at'] = $published;   // empty for an unpublished story
        $c->robotsTxt = \App\RobotsTxt::render();
        $c->robotsPath = (string) parse_url(article_url((string) $rec['slug']), PHP_URL_PATH);
        return self::run($d, $c) + ['target' => $id > 0 ? 'article #' . $id : 'unsaved draft', 'kind' => 'draft', 'article_id' => $c->articleId];
    }

    /** Pasted HTML (a fragment or a full page) or Markdown. */
    public static function paste(string $text, string $keyword, bool $markdown): array
    {
        if (strlen($text) > self::MAX_INPUT) {
            return ['ok' => false, 'error' => 'The pasted content is larger than 2 MB.'];
        }
        if (trim($text) === '') {
            return ['ok' => false, 'error' => $markdown ? 'The Markdown is empty.' : 'The HTML is empty.'];
        }
        $html = $markdown ? Markdown::toHtml($text) : $text;
        $d = Document::fromHtml($html, '');
        $c = new Context();
        $c->mode = $markdown ? 'markdown' : 'html';
        $c->keyword = $keyword;
        $c->pageType = $d->fullPage && ($d->meta('og:type') !== 'article') ? 'page' : 'article';
        return self::run($d, $c) + ['target' => $markdown ? 'pasted Markdown' : 'pasted HTML', 'kind' => $c->mode, 'article_id' => null];
    }

    private static function fetchInfo(array $f): array
    {
        return ['status' => $f['status'], 'final' => $f['final'], 'chain' => $f['chain'], 'ms' => $f['ms'], 'truncated' => $f['truncated']];
    }

    /** Run every analyzer, score and order the fixes. */
    public static function run(Document $d, Context $c): array
    {
        $checks = array_merge(
            KeywordAnalyzer::run($d, $c), StructureAnalyzer::run($d, $c), ContentAnalyzer::run($d, $c), LinkAnalyzer::run($d, $c),
            ImageAnalyzer::run($d, $c), MetaAnalyzer::run($d, $c), SchemaAnalyzer::run($d, $c), GeoAnalyzer::run($d, $c), A11yAnalyzer::run($d, $c)
        );
        if ($d->parseWarnings && $d->fullPage) {
            $checks[] = Check::make('technical', 'html-valid', 'Well-formed HTML', 'warn', 1, 'low', 'The HTML parser had to repair the markup (unclosed or misplaced tags).',
                'Browsers repair broken HTML in different ways, so crawlers may read the page differently from readers.', 'Validate the template with the W3C validator.');
        }
        if (!empty($c->fetch['truncated'])) {
            $checks[] = Check::make('technical', 'size', 'Page size', 'warn', 1, 'medium', 'The page is larger than ' . (Fetcher::MAX_BYTES / 1048576) . ' MiB; only the first part was analysed.',
                'Very large HTML is slow to download and parse.', 'Reduce inline scripts, styles and repeated markup.');
        }
        if (count($c->fetch['chain'] ?? []) > 1) {
            $checks[] = Check::make('technical', 'redirects', 'Redirects before the page', count($c->fetch['chain']) > 2 ? 'warn' : 'pass', 1, 'medium',
                'Redirect chain: ' . implode(' → ', array_map(static fn ($h) => $h[0] . ' ' . $h[1], $c->fetch['chain'])) . '.',
                'Each redirect costs a round trip; link to the final address.', 'Update links to point at the final URL.');
        }
        $score = self::score($checks);
        return ['ok' => true, 'version' => self::VERSION, 'keyword' => $c->keyword, 'page_type' => $c->pageType, 'mode' => $c->mode,
                'words' => $d->words, 'reading_minutes' => max(1, (int) ceil($d->words / 200)),
                'score' => $score['overall'], 'ai_score' => $score['categories']['geo']['score'] ?? null, 'categories' => $score['categories'],
                'counts' => $score['counts'], 'checks' => $checks, 'recommendations' => self::recommendations($checks), 'analyzed_at' => date('c')];
    }

    /**
     * Weighted score. Within a category each applicable check counts with its weight (pass 1, warning 0.5,
     * fail 0); "not applicable" checks are left out, never counted as passed. A category without applicable
     * checks is left out of the total.
     */
    public static function score(array $checks): array
    {
        $cats = [];
        $counts = ['pass' => 0, 'warn' => 0, 'fail' => 0, 'na' => 0];
        foreach ($checks as $ch) {
            $counts[$ch['status']]++;
            $cat = $ch['cat'];
            $cats[$cat] ??= ['earned' => 0.0, 'possible' => 0, 'pass' => 0, 'warn' => 0, 'fail' => 0, 'na' => 0];
            $cats[$cat][$ch['status']]++;
            if ($ch['status'] === 'na') { continue; }
            $cats[$cat]['possible'] += $ch['weight'];
            $cats[$cat]['earned'] += $ch['weight'] * ['pass' => 1.0, 'warn' => 0.5, 'fail' => 0.0][$ch['status']];
        }
        $out = [];
        $sum = 0.0;
        $wsum = 0;
        foreach (Check::CATEGORIES as $k => [$label, $weight, $icon]) {
            $x = $cats[$k] ?? ['earned' => 0, 'possible' => 0, 'pass' => 0, 'warn' => 0, 'fail' => 0, 'na' => 0];
            $s = $x['possible'] > 0 ? (int) round($x['earned'] / $x['possible'] * 100) : null;
            $out[$k] = ['label' => $label, 'weight' => $weight, 'icon' => $icon, 'score' => $s, 'pass' => $x['pass'], 'warn' => $x['warn'], 'fail' => $x['fail'], 'na' => $x['na']];
            if ($s !== null) { $sum += $s * $weight; $wsum += $weight; }
        }
        return ['overall' => $wsum > 0 ? (int) round($sum / $wsum) : null, 'categories' => $out, 'counts' => $counts];
    }

    public static function recommendations(array $checks): array
    {
        $rank = ['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];
        $down = ['critical' => 'high', 'high' => 'medium', 'medium' => 'low', 'low' => 'low'];
        $out = [];
        foreach ($checks as $ch) {
            if ($ch['status'] !== 'fail' && $ch['status'] !== 'warn') { continue; }
            $p = $ch['status'] === 'warn' ? $down[$ch['priority']] : $ch['priority'];
            $out[] = ['priority' => $p, 'title' => $ch['title'], 'cat' => $ch['cat'], 'id' => $ch['id'], 'found' => $ch['found'], 'fix' => $ch['fix'], 'why' => $ch['why'],
                      'element' => $ch['element'], 'current' => $ch['current'], 'recommended' => $ch['recommended'], 'location' => $ch['location'], 'fixer' => $ch['fixer'], 'weight' => $ch['weight']];
        }
        usort($out, static fn ($a, $b) => [$rank[$a['priority']], -$a['weight']] <=> [$rank[$b['priority']], -$b['weight']]);
        return $out;
    }
}
