<?php

declare(strict_types=1);

namespace App\Analyzer;

/**
 * Content quality (structure category) and news essentials. Facts are never judged: HTML analysis cannot
 * verify accuracy, so these checks only report what is present.
 */
final class ContentAnalyzer
{
    public static function run(Document $d, Context $c): array
    {
        $S = static fn (...$a) => Check::make('structure', ...$a);
        $G = static fn (...$a) => Check::make('geo', ...$a);
        $out = [];
        $w = $d->words;
        $isArt = $c->pageType === 'article' || $c->mode !== 'url';
        $out[] = $S('c-words', 'Length', !$isArt ? 'na' : ($w >= 300 ? 'pass' : ($w >= 120 ? 'warn' : 'fail')), 2, 'medium',
            $w . ' words, about ' . max(1, (int) ceil($w / 200)) . ' min to read.',
            'Very short items rarely answer a reader’s question in full. Breaking news may start short and grow; there is no ideal length.',
            'Add the context readers need (what happened, who is affected, what happens next) as it becomes known.');

        // repeated phrases (5-word sequences used 3+ times) and duplicate headings
        $tokens = preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower(implode(' ', array_column($d->paragraphs, 'text'))), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $grams = [];
        for ($i = 0; $i + 5 <= count($tokens); $i++) { $g = implode(' ', array_slice($tokens, $i, 5)); $grams[$g] = ($grams[$g] ?? 0) + 1; }
        $rep = array_keys(array_filter($grams, static fn ($n) => $n >= 3));
        $headTexts = array_count_values(array_map(static fn ($h) => mb_strtolower($h['text']), array_filter($d->headings, static fn ($h) => $h['text'] !== '')));
        $dupH = array_keys(array_filter($headTexts, static fn ($n) => $n > 1));
        $out[] = $S('c-repeat', 'Repeated phrases and headings', $rep === [] && $dupH === [] ? 'pass' : 'warn', 1, 'low',
            ($rep === [] ? 'No five-word phrase is repeated three times. ' : count($rep) . ' phrase(s) repeated 3+ times. ') . ($dupH === [] ? 'No duplicate headings.' : count($dupH) . ' duplicate heading(s).'),
            'Copy-pasted passages and repeated headings usually mean an editing slip and make the text harder to follow.',
            'Remove the repetition.', ['items' => array_merge(array_slice($rep, 0, 8), array_map(static fn ($h) => 'heading: ' . $h, $dupH))]);

        // empty sections: a heading directly followed by a heading of the same or higher level
        $empty = [];
        if (preg_match_all('#<h([2-6])[^>]*>(.*?)</h\1>\s*(?:<(?:div|section)[^>]*>\s*)*<h([1-6])#is', $d->html, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) { if ((int) $x[3] <= (int) $x[1]) { $empty[] = Document::clean(strip_tags($x[2])); } }
        }
        $out[] = $S('c-empty-sec', 'No empty sections', $d->headings === [] ? 'na' : ($empty === [] ? 'pass' : 'warn'), 1, 'low',
            $empty === [] ? 'Every heading is followed by content.' : count($empty) . ' heading(s) with no content before the next heading.',
            'A heading without text under it is a broken section.', 'Write the section or remove the heading.', ['items' => $empty]);

        if (!$isArt) {
            return $out;
        }
        // news essentials (from the article fields when known, else from the page)
        $a = $c->article;
        $ld = implode(' ', $d->jsonld);
        // the article's own fields when known (draft / stored article); the rendered page only for URL and pasted input,
        // because the page carries fallbacks (site default og:image, an empty articleSection) that would hide a missing field
        $has = static fn (string $k, string $re = ''): bool => $a !== [] ? trim((string) ($a[$k] ?? '')) !== '' : ($re !== '' && (bool) preg_match($re, $ld . $d->html));
        $items = [
            'author' => [$has('author_name', '/"author"\s*:/'), 'Author'],
            'category' => [$has('category_name', '/"articleSection"\s*:\s*"[^"]/'), 'Category / section'],
            'published' => [$has('published_at', '/"datePublished"\s*:\s*"[^"]+"/'), 'Publication time'],
            'image' => [$has('featured_image', '/<meta property="og:image"/'), 'Featured image'],
            'source' => [$has('source', '/class="art-source"/'), 'Source line'],
        ];
        $miss = array_values(array_map(static fn ($x) => $x[1], array_filter($items, static fn ($x) => !$x[0])));
        $critical = array_intersect($miss, ['Author', 'Category / section', 'Featured image']);
        $out[] = $G('c-news', 'News essentials', $miss === [] ? 'pass' : ($critical ? 'fail' : 'warn'), 3, $critical ? 'high' : 'medium',
            $miss === [] ? 'Author, section, publication time, featured image and source are all set.' : 'Missing: ' . implode(', ', $miss) . '.' . ($c->mode === 'draft' && in_array('Publication time', $miss, true) ? ' (The time is set when the story is published.)' : ''),
            'News readers and Google News expect a named author, a section, the publication time, a lead image and the source of the facts.',
            'Fill in the missing fields in the editor. Leave the source empty only if the reporting is entirely your own.', ['items' => $miss]);

        $mod = (string) ($a['modified_at'] ?? ($d->meta('article:modified_time') ?? ''));
        $pubT = (string) ($a['published_at'] ?? ($d->meta('article:published_time') ?? ''));
        if ($pubT === '') {
            $out[] = $G('c-dates', 'Original and updated times', 'na', 2, 'medium', 'Not published yet.', 'The original time is kept for good once the story is published.');
        } else {
            $future = strtotime($pubT) > time() + 300;
            $order = $mod === '' || strtotime($mod) >= strtotime($pubT);
            $out[] = $G('c-dates', 'Original and updated times', $future || !$order ? 'fail' : 'pass', 2, 'high',
                'Published ' . $pubT . ($mod !== '' && $mod !== $pubT ? ', updated ' . $mod : ', not updated since') . '.' . ($future ? ' The publication time is in the future.' : '') . ($order ? '' : ' The update time is before the publication time.'),
                'datePublished must stay the first publication time; dateModified changes only when the text meaningfully changes (the CMS ignores SEO-only edits).',
                'Correct the publication time in the editor.');
        }
        return $out;
    }
}
