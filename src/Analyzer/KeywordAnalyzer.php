<?php

declare(strict_types=1);

namespace App\Analyzer;

/**
 * Target-keyword checks. Matching is case-insensitive, ignores punctuation and treats hyphens and
 * spaces alike ("Lok Sabha" = "lok-sabha"). There is no density target: repetition is only reported
 * when it is far above what natural writing produces.
 */
final class KeywordAnalyzer
{
    public static function norm(string $s): string
    {
        $s = mb_strtolower(html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $s));
    }

    /** Positions (in words) where the phrase occurs. @return list<int> */
    public static function find(string $phrase, string $text): array
    {
        $p = self::norm($phrase);
        if ($p === '') {
            return [];
        }
        // one pass over word tokens (linear; the old substring scan was quadratic on large pages)
        $needle = explode(' ', $p);
        $m = count($needle);
        $words = explode(' ', self::norm($text));
        $out = [];
        for ($i = 0, $n = count($words) - $m; $i <= $n; $i++) {
            if ($words[$i] === $needle[0] && array_slice($words, $i, $m) === $needle) { $out[] = $i; }
        }
        return $out;
    }

    public static function run(Document $d, Context $c): array
    {
        $k = trim($c->keyword);
        $C = static fn (...$a) => Check::make('keyword', ...$a);
        if ($k === '') {
            return [$C('kw-set', 'Target keyword', 'warn', 1, 'low', 'No target keyword was given, so keyword placement was not checked.',
                'A target keyword is the phrase readers search for. Checking where it appears helps the headline, address and introduction match that search.',
                'Enter the main search phrase for this story in “Target keyword”.')];
        }
        $out = [];
        $title = (string) ($d->titles[0] ?? ($c->article['meta_title'] ?? '') ?: ($c->article['title'] ?? ''));
        $site = (string) setting('site_name', 'Blue Tick News');
        $titleCore = trim((string) preg_replace('/\s+[—|–-]\s+' . preg_quote($site, '/') . '$/u', '', $title));
        $tpos = self::find($k, $titleCore);
        $tWords = max(1, Document::wordCount($titleCore));
        $out[] = $C('kw-title', 'Keyword in the SEO title', $titleCore === '' ? 'fail' : ($tpos === [] ? 'fail' : ($tpos[0] <= max(3, (int) floor($tWords / 2)) ? 'pass' : 'warn')), 3, 'high',
            $titleCore === '' ? 'There is no title.' : ($tpos === [] ? '“' . $k . '” is not in the title.' : '“' . $k . '” starts at word ' . ($tpos[0] + 1) . ' of ' . $tWords . '.'),
            'Search results show the title first; a title that contains the searched phrase near its start is easier to recognise as relevant.',
            'Put the keyword early in the SEO title, in a sentence that still reads naturally.', ['element' => '<title>', 'current' => $titleCore]);

        $h1 = array_values(array_filter($d->headings, static fn ($h) => $h['level'] === 1));
        $h1text = $h1[0]['text'] ?? '';
        $out[] = $C('kw-h1', 'Keyword in the H1 headline', $h1 === [] ? 'fail' : (self::find($k, $h1text) !== [] ? 'pass' : 'warn'), 2, 'medium',
            $h1 === [] ? 'The page has no H1.' : (self::find($k, $h1text) !== [] ? 'The H1 contains the keyword.' : 'The H1 “' . mb_strimwidth($h1text, 0, 90, '…') . '” does not contain it.'),
            'The H1 is the visible headline; it should describe the same subject people search for.',
            'Use the keyword (or a close natural variant) in the headline if it fits the story.', ['element' => '<h1>', 'current' => $h1text]);

        $slug = $c->slug !== '' ? $c->slug : (string) basename((string) parse_url($d->url, PHP_URL_PATH));
        if ($slug === '' || $c->mode === 'html' || $c->mode === 'markdown') {
            $out[] = $C('kw-slug', 'Keyword in the URL slug', 'na', 1, 'low', 'There is no address to check.', 'The address is shown in results and shared links.');
        } else {
            $ks = slugify($k);
            $words = array_filter(explode('-', $ks));
            $has = $ks !== '' && (str_contains($slug, $ks) || array_filter($words, static fn ($w) => !str_contains($slug, $w)) === []);
            $issues = [];
            if ($slug !== strtolower($slug)) { $issues[] = 'has capital letters'; }
            if (str_contains($slug, '_') || str_contains($slug, ' ') || str_contains($slug, '%20')) { $issues[] = 'uses underscores or spaces instead of hyphens'; }
            if (str_contains((string) parse_url($d->url, PHP_URL_QUERY), '=') && $c->mode === 'url') { $issues[] = 'has query parameters'; }
            $out[] = $C('kw-slug', 'Keyword in the URL slug', $has && $issues === [] ? 'pass' : 'warn', 1, 'low',
                ($has ? 'The slug “' . $slug . '” contains the keyword.' : 'The slug “' . $slug . '” does not contain “' . $ks . '”.') . ($issues ? ' It ' . implode(', ', $issues) . '.' : ''),
                'A short, readable, lowercase address with hyphens tells people and search engines what the page is about. Published addresses should not change only for SEO.',
                $has ? 'Use lowercase words separated by hyphens.' : 'For new stories, include the keyword in the slug. For published stories keep the address (the CMS would add a 301).',
                ['element' => 'URL', 'current' => $slug, 'recommended' => $ks]);
        }

        $intro = implode(' ', array_slice(preg_split('/\s+/u', implode(' ', array_column(array_slice($d->paragraphs, 0, 3), 'text'))) ?: [], 0, 25));
        $out[] = $C('kw-intro', 'Keyword in the first 25 words', $intro === '' ? 'fail' : (self::find($k, $intro) !== [] ? 'pass' : 'warn'), 2, 'medium',
            $intro === '' ? 'No introduction paragraph was found.' : (self::find($k, $intro) !== [] ? 'The opening words contain the keyword.' : 'The first 25 words do not mention “' . $k . '”.'),
            'The opening sentence is what readers, search snippets and AI summaries use first; it should state the subject plainly.',
            'Name the subject in the first sentence, as reporting normally does.', ['element' => 'first paragraph', 'current' => $intro]);

        $desc = (string) ($d->meta('description') ?? '');
        $out[] = $C('kw-desc', 'Keyword in the meta description', $desc === '' ? 'fail' : (self::find($k, $desc) !== [] ? 'pass' : 'warn'), 1, 'low',
            $desc === '' ? 'There is no meta description.' : (self::find($k, $desc) !== [] ? 'The description contains the keyword.' : 'The description does not contain the keyword.'),
            'Search engines often bold the searched words in the snippet, which makes the result easier to pick.',
            'Mention the keyword once in the description if it reads naturally.', ['element' => '<meta name="description">', 'current' => $desc]);

        $body = implode(' ', array_column($d->paragraphs, 'text'));
        $pos = self::find($k, $body);
        $n = count($pos);
        $words = max(1, Document::wordCount($body));
        $kwWords = max(1, count(explode(' ', self::norm($k))));
        $share = $n * $kwWords / $words * 100;
        $thirds = [0, 0, 0];
        foreach ($pos as $p) { $thirds[min(2, (int) floor($p / ($words / 3)))]++; }
        $stuffing = $n >= 8 && $share > 4.0;
        $out[] = $C('kw-body', 'Keyword use in the text', $n === 0 ? 'fail' : ($stuffing ? 'warn' : 'pass'), 2, $stuffing ? 'medium' : 'high',
            $n === 0 ? 'The text never uses “' . $k . '”.' : $n . ' use(s) in ' . $words . ' words (' . round($share, 1) . '% of words); beginning / middle / end: ' . implode(' / ', $thirds) . '.' . ($stuffing ? ' That is far more repetition than natural writing.' : ''),
            'Using the phrase where it belongs confirms the subject; repeating it unnaturally reads badly and can be treated as spam. There is no ideal percentage.',
            $n === 0 ? 'Use the phrase where the story actually discusses it.' : 'Replace some repetitions with pronouns or natural variants.', ['element' => 'article text']);

        $subs = array_values(array_filter($d->headings, static fn ($h) => $h['level'] === 2 || $h['level'] === 3));
        $out[] = $subs === []
            ? $C('kw-sub', 'Keyword in a sub-heading', 'na', 1, 'low', 'The text has no H2/H3 sub-headings.', 'Sub-headings structure longer stories.')
            : $C('kw-sub', 'Keyword in a sub-heading', array_filter($subs, static fn ($h) => self::find($k, $h['text']) !== []) !== [] ? 'pass' : 'warn', 1, 'low',
                array_filter($subs, static fn ($h) => self::find($k, $h['text']) !== []) !== [] ? 'At least one sub-heading mentions the subject.' : 'None of the ' . count($subs) . ' sub-headings mention it.',
                'Sub-headings that name the subject help readers scan and help search engines understand each section.',
                'Where a section is about the keyword, say so in its heading.');
        return $out;
    }
}
