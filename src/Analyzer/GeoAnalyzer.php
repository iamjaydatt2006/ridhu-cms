<?php

declare(strict_types=1);

namespace App\Analyzer;

use App\RobotsTxt;

/**
 * GEO / AI readiness: whether the page states its subject clearly, names its entities, attributes its
 * sources, exposes dates and authorship in the HTML, and lets search and AI crawlers fetch it.
 * Passing these checks makes content easier to understand and cite; it guarantees no AI citation.
 */
final class GeoAnalyzer
{
    /** Crawlers checked against robots.txt: token => purpose */
    public const BOTS = ['Googlebot' => 'search', 'Bingbot' => 'search', 'OAI-SearchBot' => 'ai-search', 'PerplexityBot' => 'ai-search', 'ClaudeBot' => 'training'];

    public static function run(Document $d, Context $c): array
    {
        $C = static fn (...$a) => Check::make('geo', ...$a);
        $out = [];
        $first = $d->paragraphs[0]['text'] ?? '';
        $fw = Document::wordCount($first);
        $out[] = $C('g-intro', 'Clear introduction', $first === '' ? 'fail' : ($fw >= 15 && $fw <= 70 ? 'pass' : 'warn'), 3, 'high',
            $first === '' ? 'No opening paragraph.' : 'The first paragraph has ' . $fw . ' words: “' . mb_strimwidth($first, 0, 120, '…') . '”',
            'AI answers and snippets usually quote the opening. A first paragraph of one or two sentences that says who did what, where and when is the easiest to understand and cite.',
            $fw > 70 ? 'Move background out of the first paragraph so it states the news in one or two sentences.' : 'Open with a sentence that states the main fact.',
            ['element' => 'first <p>', 'current' => mb_strimwidth($first, 0, 200, '…')]);

        $sent = [];
        foreach ($d->paragraphs as $p) { foreach (Document::sentences($p['text']) as $s) { $sent[] = Document::wordCount($s); } }
        $avg = $sent ? array_sum($sent) / count($sent) : 0;
        $longS = count(array_filter($sent, static fn ($n) => $n > 35));
        $out[] = $C('g-sentences', 'Sentence length', $sent === [] ? 'na' : ($avg <= 25 && $longS <= max(2, (int) (count($sent) * 0.1)) ? 'pass' : 'warn'), 1, 'low',
            $sent === [] ? 'No sentences found.' : count($sent) . ' sentences, ' . round($avg, 1) . ' words on average; ' . $longS . ' longer than 35 words.',
            'Short, single-fact sentences are easier to read, translate and extract correctly.', 'Split very long sentences.');

        // entities: proper names repeated in text, schema entities, consistent site name
        preg_match_all('/\b(\p{Lu}[\p{Ll}\p{M}]+(?:\s+(?:of|the|and|for|de)?\s*\p{Lu}[\p{Ll}\p{M}]+){0,3})\b/u', $d->text, $m);
        $stop = ['The', 'This', 'That', 'These', 'Those', 'He', 'She', 'They', 'It', 'In', 'On', 'At', 'A', 'An', 'But', 'And', 'Also', 'After', 'Before', 'Home', 'Read', 'Share', 'Tags', 'Source'];
        $names = array_count_values(array_filter($m[1], static fn ($n) => !in_array($n, $stop, true)));
        arsort($names);
        $top = array_slice(array_keys(array_filter($names, static fn ($n) => $n >= 2)), 0, 8);
        $ldText = implode(' ', $d->jsonld);
        $hasPublisher = (bool) preg_match('/"@type"\s*:\s*"(News)?(Media)?Organization"/', $ldText);
        $hasAuthor = (bool) preg_match('/"author"\s*:/', $ldText);
        $out[] = $C('g-entities', 'Named entities', $top !== [] || $hasPublisher ? 'pass' : 'warn', 2, 'medium',
            ($top !== [] ? 'Recurring names: ' . implode(', ', $top) . '. ' : 'No recurring proper names were detected (detection works for Latin script). ') . ($hasPublisher ? 'Publisher entity in structured data. ' : 'No publisher entity. ') . ($hasAuthor ? 'Author linked in structured data.' : ''),
            'Naming people, places and organisations in full, and consistently, lets search and AI systems connect the story to the right entities.',
            'Use full names on first mention (e.g. “Yogi Adityanath, Chief Minister of Uttar Pradesh”), then the same short form.', ['items' => $top]);

        // attribution
        $ext = array_values(array_filter($d->links, static fn ($l) => !$l['internal'] && $l['inMain'] && preg_match('#^https?://#', $l['abs'])));
        $official = array_values(array_filter($ext, static fn ($l) => preg_match('#\.(gov|gov\.in|nic\.in|gov\.uk|int|edu|ac\.in)(/|$)|(^|\.)who\.int|(^|\.)un\.org|(^|\.)pib\.gov\.in#i', (string) parse_url($l['abs'], PHP_URL_HOST))));
        $source = trim((string) ($c->article['source'] ?? ''));
        if ($source === '' && preg_match('#class="art-source"[^>]*>.*?</span>\s*([^<]+)<#s', $d->html, $sm)) { $source = trim($sm[1]); }
        $attributed = $ext !== [] || $source !== '' || preg_match('/\b(according to|said|told|reported|quoted|stated|ने कहा|के अनुसार|बताया)\b/iu', $d->text);
        $out[] = $C('g-sources', 'Source attribution', $ext !== [] || $source !== '' ? 'pass' : ($attributed ? 'warn' : 'fail'), 3, 'high',
            ($source !== '' ? 'Source line: ' . $source . '. ' : 'No source line. ') . count($ext) . ' external link(s) in the text' . ($official ? ', ' . count($official) . ' to official sources' : '') . '.',
            'Saying where facts come from (agency, document, official statement) is basic news practice and lets readers, search and AI systems check them.',
            'Name the source in the text and the Source field; link to the original document where one exists. Never add a source you did not use.',
            ['items' => array_map(static fn ($l) => $l['name'] . ' → ' . $l['abs'], array_slice($ext, 0, 10))]);

        $authorVisible = (bool) preg_match('#rel="author"|class="[^"]*(byline|author)[^"]*"|href="[^"]*/author/#i', $d->html) || !empty($c->article['author_name']);
        $out[] = $C('g-author', 'Author shown on the page', $c->pageType === 'article' || $c->mode === 'draft' ? ($authorVisible ? 'pass' : 'fail') : 'na', 2, 'high',
            $authorVisible ? 'The page shows the author with a link to the profile.' : 'No visible author.',
            'Readers and search systems judge reliability partly by who wrote the story and what else they have written.', 'Show the byline with a link to the author page.');

        $dates = $d->times;
        $pub = $d->meta('article:published_time') ?? ($c->article['published_at'] ?? null);
        $mod = $d->meta('article:modified_time');
        $isArt = $c->pageType === 'article' || $c->mode === 'draft';
        $out[] = $C('g-dates', 'Publication and update dates', !$isArt ? 'na' : ($dates !== [] || ($c->mode === 'draft' && $pub) ? 'pass' : ($pub ? 'warn' : 'fail')), 2, 'high',
            ($dates !== [] ? count($dates) . ' <time datetime> element(s). ' : 'No <time datetime> element in the article. ') . ($pub ? 'Published ' . $pub . '. ' : '') . ($mod && $mod !== $pub ? 'Updated ' . $mod . '.' : ''),
            'Clear, machine-readable dates show how current the information is; AI answers prefer recent, dated sources.',
            'Show the publication time (and the update time when the story changed) with <time datetime>.');

        $server = $d->words;
        $out[] = $C('g-render', 'Content in the server HTML', $c->mode !== 'url' ? 'na' : ($server >= 80 ? 'pass' : ($server > 0 ? 'warn' : 'fail')), 3, 'critical',
            $c->mode !== 'url' ? 'Checked on published pages.' : $server . ' words of article text are in the HTML the server sends.',
            'Crawlers, including most AI crawlers, read the HTML without running JavaScript; text added later by scripts may never be seen.',
            'Render the story text on the server (' . cms_name() . ' does).');

        // robots.txt for search and AI crawlers
        $txt = $c->robotsTxt;
        if ($txt === null) {
            $out[] = $C('g-robots', 'Search and AI crawler access', 'na', 2, 'medium', 'robots.txt was not checked (pasted content).', 'robots.txt decides which crawlers may fetch the page.');
        } else {
            $rows = [];
            $blockedSearch = [];
            foreach (self::BOTS as $bot => $purpose) {
                $ok = self::allowed($txt, $bot, $c->robotsPath);
                $rows[] = $bot . ' (' . ['search' => 'search', 'ai-search' => 'AI search', 'training' => 'training'][$purpose] . '): ' . ($ok ? 'allowed' : 'blocked');
                if (!$ok && $purpose !== 'training') { $blockedSearch[] = $bot; }
            }
            $out[] = $C('g-robots', 'Search and AI crawler access', $blockedSearch === [] ? 'pass' : (in_array('Googlebot', $blockedSearch, true) ? 'fail' : 'warn'), 2, in_array('Googlebot', $blockedSearch, true) ? 'critical' : 'medium',
                implode('; ', $rows) . ' for ' . $c->robotsPath . ($c->own && !\App\Seo::isLocalHost() ? '' : ($c->own ? ' (production rules; this development host blocks everything on purpose)' : '')) . '.',
                'Search crawlers and AI search crawlers must be allowed for the page to appear and be cited. Blocking training crawlers (ClaudeBot, GPTBot) does not affect search.',
                'Allow the blocked search crawlers (Admin → SEO → Robots.txt → Crawler policies).', ['items' => $rows]);
        }
        return $out;
    }

    /** Longest-match robots.txt evaluation (RFC 9309) for one crawler and path. */
    public static function allowed(string $txt, string $bot, string $path): bool
    {
        $groups = [];
        $agents = [];
        $rules = [];
        $flush = static function () use (&$groups, &$agents, &$rules): void { if ($agents) { $groups[] = [$agents, $rules]; } $agents = []; $rules = []; };
        $lastWasAgent = false;
        foreach (preg_split('/\r?\n/', $txt) ?: [] as $line) {
            $l = trim((string) preg_replace('/#.*/', '', $line));
            if (!preg_match('/^([a-z-]+)\s*:\s*(.*)$/i', $l, $m)) { continue; }
            $k = strtolower($m[1]);
            $v = trim($m[2]);
            if ($k === 'user-agent') {
                if (!$lastWasAgent) { $flush(); }
                $agents[] = strtolower($v);
                $lastWasAgent = true;
            } elseif ($k === 'allow' || $k === 'disallow') {
                $rules[] = [$k, $v];
                $lastWasAgent = false;
            }
        }
        $flush();
        $b = strtolower($bot);
        $pick = array_values(array_filter($groups, static fn ($g) => in_array($b, $g[0], true)));
        if ($pick === []) { $pick = array_values(array_filter($groups, static fn ($g) => in_array('*', $g[0], true))); }
        $best = ['allow', -1];
        foreach ($pick as [, $rs]) {
            foreach ($rs as [$k, $v]) {
                if ($v === '') { continue; }
                if (RobotsTxt::matches($v, $path) && (strlen($v) > $best[1] || (strlen($v) === $best[1] && $k === 'allow'))) { $best = [$k, strlen($v)]; }
            }
        }
        return $best[0] === 'allow';
    }
}
