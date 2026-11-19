<?php

declare(strict_types=1);

namespace App\Analyzer;

/** Accessibility basics visible in the HTML (a full audit needs a browser: see tools/a11y). */
final class A11yAnalyzer
{
    public static function run(Document $d, Context $c): array
    {
        $C = static fn (...$a) => Check::make('a11y', ...$a);
        $out = [];
        $noAlt = count(array_filter($d->images, static fn ($i) => $i['alt'] === null));
        $out[] = $C('a-alt', 'Every image has an alt attribute', $d->images === [] ? 'na' : ($noAlt === 0 ? 'pass' : 'fail'), 3, 'high',
            $noAlt === 0 ? 'All ' . count($d->images) . ' images have alt (empty for decorative ones).' : $noAlt . ' image(s) without alt.',
            'Screen readers read the file name of an image without alt.', 'Add alt text, or alt="" for decorative images.');
        $nameless = count(array_filter($d->links, static fn ($l) => $l['name'] === '' && !$l['hidden']));
        $out[] = $C('a-links', 'Links have names', $d->links === [] ? 'na' : ($nameless === 0 ? 'pass' : 'fail'), 2, 'high',
            $nameless === 0 ? 'Every link has an accessible name.' : $nameless . ' link(s) without a name.', 'Unnamed links are announced only as “link”.', 'Add text or aria-label.');
        if ($d->fullPage) {
            $out[] = $C('a-lang', 'Document language', $d->lang !== '' ? 'pass' : 'fail', 2, 'medium', $d->lang !== '' ? 'lang="' . $d->lang . '".' : 'No lang attribute.',
                'Screen readers choose the pronunciation from the page language.', 'Set <html lang>.');
            $hasMain = (bool) preg_match('/<main[\s>]/i', $d->html);
            $skip = (bool) preg_match('#<a[^>]+href="\#(main|content|main-content)"#i', $d->html);
            $out[] = $C('a-landmarks', 'Main landmark and skip link', $hasMain && $skip ? 'pass' : ($hasMain ? 'warn' : 'fail'), 1, 'medium',
                ($hasMain ? 'Has <main>.' : 'No <main> element.') . ($skip ? ' Has a skip link.' : ' No skip link.'),
                'Keyboard and screen-reader users jump straight to the content with the main landmark and the skip link.', 'Wrap the content in <main> and add a “Skip to content” link.');
        }
        $out[] = $C('a-order', 'Heading outline', $d->headings === [] ? 'na' : (count(array_filter($d->headings, static fn ($h) => $h['level'] === 1)) === 1 ? 'pass' : 'warn'), 1, 'low',
            count($d->headings) . ' headings; ' . count(array_filter($d->headings, static fn ($h) => $h['level'] === 1)) . ' H1.', 'Screen-reader users navigate by headings.', 'Use one H1 and nested H2/H3.');
        return $out;
    }
}
