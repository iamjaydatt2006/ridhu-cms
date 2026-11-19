<?php

declare(strict_types=1);

namespace App\Analyzer;

/** Link counts, rel types, anchor text, accessible names, link volume and (own site) broken internal links. */
final class LinkAnalyzer
{
    public const GENERIC = ['click here', 'here', 'read more', 'learn more', 'more', 'view more', 'know more', 'see more', 'link', 'this', 'this link',
                            'details', 'continue', 'continue reading', 'go', 'यहाँ', 'यहां', 'यहां क्लिक करें', 'और पढ़ें', 'अधिक जानें', 'पूरी खबर'];

    public static function run(Document $d, Context $c): array
    {
        $C = static fn (...$a) => Check::make('links', ...$a);
        $out = [];
        $links = array_values(array_filter($d->links, static fn ($l) => !preg_match('#^(javascript:|mailto:|tel:)#i', $l['href'])));
        $int = array_values(array_filter($links, static fn ($l) => $l['internal']));
        $ext = array_values(array_filter($links, static fn ($l) => !$l['internal']));
        $rel = static fn (string $r) => count(array_filter($links, static fn ($l) => preg_match('/\b' . $r . '\b/', $l['rel'])));
        $main = array_values(array_filter($links, static fn ($l) => $l['inMain']));
        $out[] = $C('l-summary', 'Link summary', $links === [] ? 'warn' : 'pass', 1, 'low',
            count($links) . ' links: ' . count($int) . ' internal, ' . count($ext) . ' external; ' . $rel('nofollow') . ' nofollow, ' . $rel('sponsored') . ' sponsored, ' . $rel('ugc') . ' ugc; '
            . (count($links) - $rel('nofollow') - $rel('sponsored') - $rel('ugc')) . ' followed. ' . count($main) . ' in the article area.',
            'Links connect the story to related coverage (internal) and to its sources (external).',
            'Add links to related coverage and to sources where they help the reader.');

        $mainInt = array_values(array_filter($main, static fn ($l) => $l['internal'] && !str_starts_with($l['href'], '#')));
        if ($c->pageType === 'article' || in_array($c->mode, ['draft', 'html', 'markdown'], true)) {
            $out[] = $C('l-internal', 'Contextual internal links', $mainInt !== [] ? 'pass' : 'warn', 2, 'medium',
                $mainInt !== [] ? count($mainInt) . ' internal link(s) inside the article.' : 'The article text has no links to other pages of the site.',
                'Links from the text to related stories, topics or explainers help readers continue and help search engines understand which pages belong together.',
                'Link a phrase in the text to an earlier report or a topic page, using the subject as the anchor text.');
        }
        $generic = [];
        foreach ($links as $l) {
            if (!$l['hidden'] && in_array(mb_strtolower(trim($l['name'], " .…:›»→")), self::GENERIC, true)) { $generic[] = '“' . $l['name'] . '” → ' . $l['href']; }
        }
        $out[] = $C('l-generic', 'Descriptive anchor text', $generic === [] ? 'pass' : (count($generic) > 3 ? 'warn' : 'warn'), 1, 'low',
            $generic === [] ? 'No generic anchors such as “click here” or “read more”.' : count($generic) . ' generic anchor(s).',
            'Anchor text tells readers and search engines what the linked page is about; “click here” says nothing out of context.',
            'Use the subject as the anchor, e.g. “the full election results” instead of “click here”.', ['items' => $generic, 'recommended' => 'Name the destination in the link text']);

        $nameless = [];
        foreach ($links as $l) {
            if ($l['name'] === '' && !$l['hidden']) { $nameless[] = ($l['image'] ? 'image link ' : 'link ') . $l['href']; }
        }
        $out[] = $C('l-empty', 'Links have accessible names', $nameless === [] ? 'pass' : 'fail', 2, 'high',
            $nameless === [] ? 'Every link has text, an image with alt text or an aria-label.' : count($nameless) . ' link(s) without any name.',
            'A link with no name is read as “link” by screen readers and gives search engines no anchor text.',
            'Add link text, alt text to the linked image, or an aria-label.', ['items' => $nameless]);

        $out[] = $C('l-count', 'Number of links', count($links) <= $c->linkLimit ? 'pass' : 'warn', 1, 'low',
            count($links) . ' links on the page (threshold ' . $c->linkLimit . ').',
            'Very many links dilute attention and make navigation harder. This is a diagnostic threshold, not a search-engine rule.',
            'Remove repeated or low-value links (duplicated menus, long tag lists).');

        // broken internal links (own site only: the site's own server is asked, never the open network)
        if ($c->own || in_array($c->mode, ['draft'], true)) {
            $origin = rtrim(base_url(), '/');
            $targets = [];
            foreach ($main as $l) {
                if (!$l['internal'] || str_starts_with($l['href'], '#')) { continue; }
                $path = (string) parse_url($l['abs'] !== '' && preg_match('#^https?://#', $l['abs']) ? $l['abs'] : $origin . '/' . ltrim($l['href'], '/'), PHP_URL_PATH);
                $qy = (string) parse_url($l['abs'], PHP_URL_QUERY);
                if ($path !== '' && !preg_match('#^/(admin|api)/#', $path)) { $targets[$path . ($qy !== '' ? '?' . $qy : '')] = true; }
            }
            $broken = [];
            foreach (array_slice(array_keys($targets), 0, 40) as $t) {
                $code = \App\Http::status($origin . $t);
                if ($code !== 200) { $broken[] = $t . ' → ' . ($code ?: 'no answer'); }
            }
            $anchors = [];
            foreach ($links as $l) {
                if (str_starts_with($l['href'], '#') && strlen($l['href']) > 1 && !isset($d->ids[substr($l['href'], 1)])) { $anchors[] = $l['href']; }
            }
            $all = array_merge($broken, array_map(static fn ($a) => $a . ' → no element with this id', array_unique($anchors)));
            $out[] = $C('l-broken', 'Broken internal links', $all === [] ? ($targets === [] && $anchors === [] ? 'na' : 'pass') : 'fail', 3, 'high',
                $all === [] ? ($targets === [] ? 'No internal links in the article to test.' : count($targets) . ' internal link target(s) tested; all answer 200.') : count($all) . ' broken internal link(s).',
                'Broken links waste the reader’s click and the search engine’s crawl.', 'Correct or remove each broken link.', ['items' => $all]);
        } else {
            $out[] = $C('l-broken', 'Broken internal links', 'na', 3, 'high', 'Only links of this site are tested (other sites are not crawled).', 'Broken links waste clicks and crawl budget.');
        }
        return $out;
    }
}
