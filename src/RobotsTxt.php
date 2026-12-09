<?php

declare(strict_types=1);

namespace App;

/**
 * robots.txt: generated default, admin-edited custom version, validation and history.
 *
 * The file is served by robots.php from the database (setting `robots_txt`); nothing is written
 * to the web root, so no path on disk can be targeted. {{origin}} and {{sitemap}} in the text
 * are replaced with the production URLs when served. Every save keeps the previous version in
 * robots_history (who, when, note) for rollback.
 *
 * Development hosts always get "Disallow: /" so a staging copy is never indexed.
 */
final class RobotsTxt
{
    public const MAX_BYTES = 500 * 1024;   // Google reads the first 500 KiB

    /** Paths that must stay crawlable for the news site to be indexed. */
    public const IMPORTANT = ['/', '/article/', '/category/', '/author/', '/tag/', '/web-stories/', '/assets/', '/sitemap.xml', '/news-sitemap.xml'];

    /**
     * Pages that carry "noindex, follow" (all paginated URLs, every tag archive, the directory
     * listings, search). They must stay crawlable so crawlers can read the noindex — blocking
     * them in robots.txt would hide the directive and keep the URLs indexed. A Disallow that
     * covers any of these is an error, unless it is the whole-site block of a named crawler
     * group (e.g. a training crawler set to "block", which opts out deliberately).
     */
    public const NOINDEX_DISCOVER = ['/article/', '/category/', '/tag/', '/search', '/search.php', '?page='];

    /** The generated default for this site (uses placeholders). */
    public static function defaultText(): string
    {
        return implode("\n", [
            '# robots.txt for ' . Seo::siteName(),
            '# The Sitemap addresses below follow the site URL set in Admin.',
            'User-agent: *',
            'Allow: /',
            'Disallow: /admin/',
            'Disallow: /api/',
            'Disallow: /install.php',
            'Disallow: /like.php',
            'Disallow: /share.php',
            'Disallow: /newsletter.php',
            'Disallow: /*?preview=',
            'Disallow: /*?ap_preview=',
            '# Search result pages, tag archives, directory listings and paginated (?page=) pages are',
            '# crawlable on purpose: they carry "noindex, follow", and a crawler must be able to read it.',
            '# Never Disallow /tag/, /article/, /category/ or ?page= URLs.',
            '',
            'Sitemap: {{sitemap}}',
            'Sitemap: {{origin}}/news-sitemap.xml',
            '',
        ]);
    }

    /** True when an admin saved a custom version. */
    public static function isCustom(): bool
    {
        return trim((string) (Settings::raw('robots_txt') ?? '')) !== '';
    }

    /** Stored text (custom or default), placeholders not yet filled in. */
    public static function source(): string
    {
        return self::isCustom() ? (string) Settings::raw('robots_txt') : self::defaultText();
    }

    /**
     * Known crawlers, grouped by what they do with the pages. Search crawlers index pages for results;
     * "AI search" crawlers fetch pages to cite them in AI answers; "user fetchers" load a page when a person
     * asks an assistant about it; "training" crawlers collect text to train models. Each has its own token,
     * so blocking training does not block search or citations.
     * token => [label, purpose, operator]
     */
    public const CRAWLERS = [
        'Googlebot'          => ['Googlebot', 'search', 'Google Search'],
        'Bingbot'            => ['Bingbot', 'search', 'Microsoft Bing'],
        'Applebot'           => ['Applebot', 'search', 'Apple (Siri, Spotlight)'],
        'OAI-SearchBot'      => ['OAI-SearchBot', 'ai-search', 'OpenAI (ChatGPT search results)'],
        'PerplexityBot'      => ['PerplexityBot', 'ai-search', 'Perplexity (search answers)'],
        'Claude-SearchBot'   => ['Claude-SearchBot', 'ai-search', 'Anthropic (Claude search)'],
        'ChatGPT-User'       => ['ChatGPT-User', 'ai-user', 'OpenAI (page opened for a user)'],
        'Claude-User'        => ['Claude-User', 'ai-user', 'Anthropic (page opened for a user)'],
        'Perplexity-User'    => ['Perplexity-User', 'ai-user', 'Perplexity (page opened for a user)'],
        'GPTBot'             => ['GPTBot', 'training', 'OpenAI (model training)'],
        'ClaudeBot'          => ['ClaudeBot', 'training', 'Anthropic (model training)'],
        'Google-Extended'    => ['Google-Extended', 'training', 'Google (Gemini training; not Search)'],
        'Applebot-Extended'  => ['Applebot-Extended', 'training', 'Apple (model training; not search)'],
        'CCBot'              => ['CCBot', 'training', 'Common Crawl (open dataset used for training)'],
        'meta-externalagent' => ['Meta-ExternalAgent', 'training', 'Meta (AI training)'],
        'Bytespider'         => ['Bytespider', 'training', 'ByteDance (AI training)'],
    ];
    public const PURPOSES = ['search' => 'Search engines', 'ai-search' => 'AI search and citations', 'ai-user' => 'Fetches for a user\'s question', 'training' => 'Model training'];

    /** @return array<string,string> token => default|allow|block */
    public static function crawlerPolicies(): array
    {
        $saved = json_decode((string) (Settings::raw('robots_crawlers') ?? ''), true);
        $out = [];
        foreach (self::CRAWLERS as $tok => $c) {
            $v = is_array($saved) ? (string) ($saved[$tok] ?? 'default') : 'default';
            $out[$tok] = in_array($v, ['default', 'allow', 'block'], true) ? $v : 'default';
        }
        return $out;
    }

    public static function saveCrawlerPolicies(array $in): void
    {
        $out = [];
        foreach (self::CRAWLERS as $tok => $c) {
            $v = (string) ($in[$tok] ?? 'default');
            if (in_array($v, ['allow', 'block'], true)) {
                $out[$tok] = $v;
            }
        }
        Settings::set('robots_crawlers', json_encode($out));
        SeoLog::add('info', 'robots', 'Crawler policies saved', $out);
    }

    /** User-agent tokens that already have their own group in the text (the admin's own rules win). */
    public static function groupsIn(string $text): array
    {
        preg_match_all('/^\s*user-agent\s*:\s*(\S+)/im', $text, $m);
        return array_map('strtolower', $m[1]);
    }

    /**
     * Groups for crawlers set to allow or block. A crawler that matches its own group ignores the "*" group,
     * so "allow" repeats the "*" Disallow lines (admin, API…) to keep those areas closed.
     */
    public static function crawlerBlock(string $text): string
    {
        $have = self::groupsIn($text);
        $disallow = [];
        $inStar = false;
        foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
            $l = trim((string) preg_replace('/#.*/', '', $line));
            if (preg_match('/^user-agent\s*:\s*(\S+)/i', $l, $m)) { $inStar = $m[1] === '*'; continue; }
            if ($inStar && preg_match('/^disallow\s*:\s*(\S+)/i', $l, $m)) { $disallow[] = 'Disallow: ' . $m[1]; }
        }
        $lines = [];
        foreach (self::crawlerPolicies() as $tok => $policy) {
            if ($policy === 'default' || in_array(strtolower($tok), $have, true)) {
                continue;
            }
            $lines[] = 'User-agent: ' . self::CRAWLERS[$tok][0];
            if ($policy === 'block') {
                $lines[] = 'Disallow: /';
            } else {
                $lines[] = 'Allow: /';
                array_push($lines, ...$disallow);
            }
            $lines[] = '';
        }
        return $lines === [] ? '' : "\n# Crawler policies (Admin → SEO → Robots.txt Manager)\n" . implode("\n", $lines);
    }

    /** The text robots.php serves on the production host. */
    public static function render(?string $text = null): string
    {
        $o = Seo::origin();
        $text ??= self::source();
        return strtr(rtrim($text) . "\n" . self::crawlerBlock($text), ['{{origin}}' => $o, '{{sitemap}}' => $o . '/sitemap.xml']);
    }

    /**
     * Check a robots.txt. Errors block saving; warnings need confirmation.
     * @return array{errors:list<string>,warnings:list<string>,groups:int,sitemaps:list<string>}
     */
    public static function validate(string $text): array
    {
        $errors = $warnings = $sitemaps = [];
        if (strlen($text) > self::MAX_BYTES) {
            $errors[] = 'The file is larger than 500 KiB; Google ignores everything after that.';
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            $errors[] = 'The file must be UTF-8 text.';
        }
        $lines   = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $agents  = [];      // current group's user-agents
        $groups  = [];      // agent => list<[directive, path, line]>
        $inRules = false;
        $known   = ['user-agent', 'allow', 'disallow', 'sitemap', 'crawl-delay', 'host', 'clean-param'];
        foreach ($lines as $i => $raw) {
            $n    = $i + 1;
            $line = trim((string) preg_replace('/#.*$/', '', $raw));
            if ($line === '') {
                continue;
            }
            if (!preg_match('/^([A-Za-z-]+)\s*:\s*(.*)$/', $line, $m)) {
                $errors[] = "Line $n: expected “Directive: value”, found “" . mb_substr($line, 0, 60) . '”.';
                continue;
            }
            $dir = strtolower($m[1]);
            $val = trim($m[2]);
            if (!in_array($dir, $known, true)) {
                $warnings[] = "Line $n: “{$m[1]}” is not a standard directive; most crawlers ignore it.";
                continue;
            }
            switch ($dir) {
                case 'user-agent':
                    if ($val === '') {
                        $errors[] = "Line $n: User-agent needs a value (use * for all crawlers).";
                    }
                    if ($inRules) {
                        $agents = [];       // a new group starts
                        $inRules = false;
                    }
                    $agents[] = strtolower($val);
                    $groups[strtolower($val)] ??= [];
                    break;
                case 'allow':
                case 'disallow':
                    $inRules = true;
                    if ($agents === []) {
                        $errors[] = "Line $n: {$m[1]} must come after a User-agent line.";
                        break;
                    }
                    if ($val !== '' && $val[0] !== '/' && $val[0] !== '*') {
                        $errors[] = "Line $n: paths must start with / or * (found “{$val}”).";
                        break;
                    }
                    foreach ($agents as $a) {
                        foreach ($groups[$a] as [$d2, $p2, $l2]) {
                            if ($p2 === $val && $d2 === $dir) {
                                $warnings[] = "Line $n: duplicate rule “{$m[1]}: {$val}” for “{$a}” (also on line $l2).";
                            } elseif ($p2 === $val && $val !== '') {
                                $warnings[] = "Line $n: “{$m[1]}: {$val}” conflicts with line $l2 for “{$a}”; Google applies the least restrictive (Allow).";
                            }
                        }
                        $groups[$a][] = [$dir, $val, $n];
                    }
                    if ($dir === 'disallow' && in_array($val, ['/', '/*'], true)) {
                        $warnings[] = "Line $n: “Disallow: {$val}” blocks the WHOLE site for " . implode(', ', $agents) . '.';
                    } elseif ($dir === 'disallow' && $val !== '') {
                        foreach (self::IMPORTANT as $imp) {
                            if ($imp !== '/' && self::matches($val, $imp)) {
                                $warnings[] = "Line $n: “Disallow: {$val}” blocks {$imp}, which search engines need to index the news.";
                                break;
                            }
                        }
                        // A block of a noindex page type hides the noindex itself: the URL stays
                        // indexed with no content. Error for the general group; a named crawler
                        // blocked wholesale (e.g. a training bot) is a deliberate warning.
                        $hits = [];
                        foreach (self::NOINDEX_DISCOVER as $probe) {
                            if (self::matches($val, $probe) || str_contains($val, '?page=')) {
                                $hits[] = $probe;
                            }
                        }
                        if ($hits !== [] && !in_array('*', $agents, true)) {
                            $warnings[] = "Line $n: “Disallow: {$val}” blocks " . implode(', ', $hits) . " for " . implode(', ', $agents)
                                . '; those pages say noindex, follow and must stay crawlable so the directive is read.';
                        } elseif ($hits !== [] && in_array('*', $agents, true)) {
                            $errors[] = "Line $n: “Disallow: {$val}” blocks " . implode(', ', $hits)
                                . '; paginated, tag, directory and search pages must stay crawlable so crawlers can read their noindex.';
                        }
                    }
                    break;
                case 'sitemap':
                    $u = strtr($val, ['{{origin}}' => Seo::origin(), '{{sitemap}}' => Seo::origin() . '/sitemap.xml']);
                    if (!preg_match('#^https?://[^\s]+$#i', $u) || filter_var($u, FILTER_VALIDATE_URL) === false) {
                        $errors[] = "Line $n: Sitemap must be a full URL (https://…), found “{$val}”.";
                    } else {
                        if (in_array($u, $sitemaps, true)) {
                            $warnings[] = "Line $n: the sitemap {$u} is listed twice.";
                        }
                        $sitemaps[] = $u;
                        $host = (string) parse_url($u, PHP_URL_HOST);
                        if ($host !== (string) parse_url(Seo::origin(), PHP_URL_HOST)) {
                            $warnings[] = "Line $n: the sitemap is on {$host}, not on this site's domain.";
                        }
                    }
                    break;
                case 'crawl-delay':
                    if (!is_numeric($val)) {
                        $errors[] = "Line $n: Crawl-delay must be a number of seconds.";
                    } else {
                        $warnings[] = "Line $n: Google ignores Crawl-delay (Bing and Yandex use it).";
                    }
                    break;
            }
        }
        if ($groups === []) {
            $errors[] = 'There is no User-agent group. Start with “User-agent: *”.';
        }
        if ($sitemaps === []) {
            $warnings[] = 'No Sitemap line: add “Sitemap: {{sitemap}}” so crawlers find the sitemap index.';
        }
        return ['errors' => array_values(array_unique($errors)), 'warnings' => array_values(array_unique($warnings)), 'groups' => count($groups), 'sitemaps' => $sitemaps];
    }

    /** Does a robots path pattern (with * and $) match the start of $path? */
    public static function matches(string $pattern, string $path): bool
    {
        $re = '#^' . str_replace(['\*', '\$'], ['.*', '$'], preg_quote($pattern, '#')) . '#';
        return (bool) preg_match($re, $path);
    }

    /** Save a new version (null = back to the generated default) and keep the old one in history. */
    public static function save(?string $text, string $note = ''): void
    {
        $prev = self::source();
        Database::execute(
            'INSERT INTO robots_history (content, was_custom, user_id, note, created_at) VALUES (:c, :w, :u, :n, NOW())',
            [':c' => $prev, ':w' => self::isCustom() ? 1 : 0, ':u' => Auth::id() ?: null, ':n' => mb_substr($note, 0, 190)]
        );
        Settings::set('robots_txt', $text === null ? '' : $text);
        // keep the last 50 versions
        Database::execute('DELETE FROM robots_history WHERE id NOT IN (SELECT id FROM (SELECT id FROM robots_history ORDER BY id DESC LIMIT 50) k)');
        SeoLog::add('info', 'robots', 'robots.txt ' . ($text === null ? 'reset to the default' : 'saved') . ($note !== '' ? ': ' . $note : ''), ['previous' => mb_substr($prev, 0, 2000)]);
    }

    /** @return list<array<string,mixed>> */
    public static function history(int $limit = 20): array
    {
        return Database::select(
            'SELECT h.id, h.content, h.was_custom, h.note, h.created_at, u.name AS user_name FROM robots_history h
               LEFT JOIN users u ON u.id = h.user_id ORDER BY h.id DESC LIMIT ' . max(1, $limit)
        );
    }

    public static function version(int $id): ?array
    {
        return Database::selectOne('SELECT * FROM robots_history WHERE id = :id', [':id' => $id]);
    }
}
