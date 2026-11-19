<?php

declare(strict_types=1);

namespace App\Analyzer;

/** Headings (one H1, order, empty, duplicate ids, descriptive), paragraphs, table of contents. */
final class StructureAnalyzer
{
    private const QUESTION = '/^(what|why|when|where|who|whom|whose|which|how|is|are|can|could|will|would|should|does|do|did|has|have|क्या|क्यों|कब|कहां|कहाँ|कौन|कैसे|किसने|कितन)\b|\?\s*$/iu';

    public static function run(Document $d, Context $c): array
    {
        $C = static fn (...$a) => Check::make('structure', ...$a);
        $out = [];
        $h1 = array_values(array_filter($d->headings, static fn ($h) => $h['level'] === 1));
        $out[] = $C('h1-count', 'Exactly one H1', count($h1) === 1 ? 'pass' : 'fail', 3, count($h1) === 0 ? 'critical' : 'high',
            count($h1) === 1 ? 'One H1: “' . mb_strimwidth($h1[0]['text'], 0, 90, '…') . '”.' : count($h1) . ' H1 elements found.',
            'The H1 is the page headline. One clear H1 tells readers, assistive technology and search engines what the page is about.',
            count($h1) === 0 ? 'Give the page one H1 headline.' : 'Keep one H1 and turn the others into H2.',
            ['element' => '<h1>', 'items' => array_map(static fn ($h) => $h['text'], $h1), 'location' => $c->template]);

        $skips = [];
        $prev = 0;
        foreach ($d->headings as $h) {
            if ($prev > 0 && $h['level'] > $prev + 1) { $skips[] = 'h' . $prev . ' → h' . $h['level'] . ' “' . mb_strimwidth($h['text'], 0, 50, '…') . '”'; }
            $prev = $h['level'];
        }
        $out[] = $C('h-order', 'Heading levels in order', $d->headings === [] ? 'na' : ($skips === [] ? 'pass' : 'warn'), 2, 'medium',
            $skips === [] ? 'No heading level is skipped.' : count($skips) . ' skipped level(s).',
            'Headings form an outline. Skipping from H2 to H4 breaks that outline for screen readers and for tools that summarise sections.',
            'Use the next level down (H2 → H3), not a bigger jump.', ['items' => $skips]);

        $empty = array_values(array_filter($d->headings, static fn ($h) => $h['text'] === ''));
        $out[] = $C('h-empty', 'No empty headings', $d->headings === [] ? 'na' : ($empty === [] ? 'pass' : 'fail'), 2, 'medium',
            $empty === [] ? 'Every heading has text.' : count($empty) . ' empty heading(s).', 'An empty heading is announced as a heading with nothing in it.',
            'Remove empty headings or give them text.');

        $dupIds = array_keys($d->duplicateIds);
        $out[] = $C('ids', 'Unique element ids', $dupIds === [] ? 'pass' : 'fail', 2, 'high',
            $dupIds === [] ? 'All ids are unique.' : 'Duplicate ids: ' . implode(', ', array_slice($dupIds, 0, 8)) . '.',
            'Anchors (table of contents, shared #links) and labels rely on unique ids; duplicates send readers to the wrong place.',
            'Give each heading and element its own id.', ['items' => $dupIds, 'fixer' => $c->articleId ? 'heading-ids' : '']);

        $subs = array_values(array_filter($d->headings, static fn ($h) => $h['level'] >= 2));
        $vague = array_values(array_filter($subs, static fn ($h) => preg_match('/^(introduction|details|more|update|updates|conclusion|other|misc|section \d+|part \d+|news|story|info)$/i', $h['text']) || Document::wordCount($h['text']) === 1 && mb_strlen($h['text']) < 6));
        $out[] = $C('h-desc', 'Descriptive sub-headings', $subs === [] ? 'na' : ($vague === [] ? 'pass' : 'warn'), 1, 'low',
            $subs === [] ? 'No sub-headings.' : ($vague === [] ? 'Sub-headings describe their sections.' : count($vague) . ' vague sub-heading(s).'),
            'A heading such as “Details” says nothing out of context; descriptive headings are easier to scan and to quote.',
            'Say what the section is about, e.g. “Why the vote was postponed”.', ['items' => array_map(static fn ($h) => $h['text'], $vague)]);

        $q = array_values(array_filter($subs, static fn ($h) => $h['level'] <= 3 && preg_match(self::QUESTION, $h['text'])));
        $out[] = $C('h-questions', 'Question-style sub-headings', $subs === [] ? 'na' : ($q !== [] ? 'pass' : 'warn'), 1, 'low',
            $q !== [] ? count($q) . ' question heading(s): ' . implode(' · ', array_map(static fn ($h) => $h['text'], array_slice($q, 0, 4))) : 'No H2/H3 is phrased as a question.',
            'Sections that answer a reader’s question (“What happened?”, “What happens next?”) are easy to find and to cite. Not every story needs them.',
            'Where it suits the story, phrase a section heading as the question it answers.', ['items' => array_map(static fn ($h) => $h['text'], $q)]);

        // paragraphs
        $long = [];
        $wall = [];
        foreach ($d->paragraphs as $p) {
            if ($p['sentences'] > 4 || $p['words'] > 120) { $long[] = 'Paragraph ' . ($p['index'] + 1) . ': ' . $p['sentences'] . ' sentences, ' . $p['words'] . ' words — “' . mb_strimwidth($p['text'], 0, 70, '…') . '”'; }
            if ($p['words'] > 200) { $wall[] = 'Paragraph ' . ($p['index'] + 1) . ' (' . $p['words'] . ' words)'; }
        }
        $out[] = $C('p-long', 'Paragraph length', $d->paragraphs === [] ? 'fail' : ($long === [] ? 'pass' : ($wall !== [] ? 'fail' : 'warn')), 2, 'medium',
            $d->paragraphs === [] ? 'No paragraphs (<p>) were found.' : ($long === [] ? 'All ' . count($d->paragraphs) . ' paragraphs have four sentences or fewer.' : count($long) . ' paragraph(s) longer than four sentences or 120 words.'),
            'Short paragraphs are easier to read on phones and each one can be understood (and quoted) on its own.',
            'Split long paragraphs where the thought changes. Keep the reporting itself unchanged.', ['items' => $long]);
        $short = array_values(array_filter($d->paragraphs, static fn ($p) => $p['words'] === 0));
        $out[] = $C('p-empty', 'No empty paragraphs', $d->paragraphs === [] ? 'na' : ($short === [] ? 'pass' : 'warn'), 1, 'low',
            $short === [] ? 'No empty paragraphs.' : count($short) . ' empty paragraph(s) (often extra line breaks).', 'Empty paragraphs add stray spacing and noise for screen readers.',
            'Remove the empty lines in the editor.');

        // table of contents
        if ($d->words < 1500) {
            $out[] = $C('toc', 'Table of contents', 'na', 1, 'low', 'The text has ' . $d->words . ' words; a table of contents is recommended above 1,500.', 'Long articles are easier to navigate with a table of contents.');
        } else {
            $missing = array_values(array_filter($d->tocTargets, static fn ($t) => !isset($d->ids[$t])));
            $h2ids = array_filter(array_map(static fn ($h) => $h['id'], array_filter($d->headings, static fn ($h) => $h['level'] === 2)));
            $notListed = array_values(array_diff($h2ids, $d->tocTargets));
            $out[] = $C('toc', 'Table of contents', !$d->hasToc ? ($c->own && $c->mode !== 'url' ? 'warn' : 'warn') : ($missing === [] ? ($notListed === [] ? 'pass' : 'warn') : 'fail'), 1, $missing === [] ? 'low' : 'medium',
                !$d->hasToc ? 'No table of contents in a ' . $d->words . '-word article.' : ($missing === [] ? 'Table of contents with ' . count($d->tocTargets) . ' link(s)' . ($notListed ? '; ' . count($notListed) . ' H2 not listed' : '; all H2 listed') . '.' : count($missing) . ' link(s) point to ids that do not exist: #' . implode(', #', $missing)),
                'A table of contents lets readers jump to the part they need and gives search engines section links.',
                !$d->hasToc ? 'Blue Tick News adds one automatically to published articles with at least three H2 sections; use H2 headings for the main sections.' : 'Make each link target an existing heading id.',
                ['items' => array_merge($missing, $notListed)]);
        }
        return $out;
    }
}
