<?php

declare(strict_types=1);

namespace App\Analyzer;

use App\Seo;

/** <head> checks: title, description, canonical, robots, viewport, charset, language, Open Graph, X/Twitter cards, hreflang. */
final class MetaAnalyzer
{
    public static function run(Document $d, Context $c): array
    {
        $C = static fn (...$a) => Check::make('technical', ...$a);
        $out = [];
        if (!$d->fullPage) {
            return [$C('head', 'Page head', 'na', 1, 'low', 'Pasted content without a <head>: metadata is not part of it.', 'Title, description and canonical live in the page head.')];
        }
        $tpl = $c->own ? 'includes/partials/header.php → App\Seo::head()' : '';
        // title
        $tl = count($d->titles);
        $title = $d->titles[0] ?? '';
        $len = mb_strlen($title);
        $out[] = $C('title', 'Title tag', $tl === 0 || $title === '' ? 'fail' : ($tl > 1 ? 'fail' : ($len > Seo::TITLE_MAX + 15 || $len < 15 ? 'warn' : 'pass')), 3, $tl === 1 && $title !== '' ? 'medium' : 'critical',
            $tl === 0 || $title === '' ? 'No <title>.' : ($tl > 1 ? $tl . ' <title> elements.' : $len . ' characters: “' . $title . '”.'),
            'The title is the clickable line in search results and the tab name. Google shows about ' . Seo::TITLE_MAX . ' characters and rewrites titles that are missing, very long or vague.',
            $tl > 1 ? 'Output a single <title>.' : 'Write a specific title of roughly 30–' . Seo::TITLE_MAX . ' characters (the site name is added automatically).',
            ['element' => '<title>', 'current' => $title, 'location' => $tpl]);
        // description
        $descs = $d->metas['description'] ?? [];
        $desc = (string) ($descs[0] ?? '');
        $dl = mb_strlen($desc);
        $html = $desc !== strip_tags(html_entity_decode($desc));
        $out[] = $C('desc', 'Meta description', $descs === [] || $desc === '' ? 'fail' : (count($descs) > 1 || $html ? 'fail' : ($dl < 70 || $dl > Seo::DESC_MAX + 20 ? 'warn' : 'pass')), 2, $descs === [] ? 'high' : 'medium',
            $descs === [] || $desc === '' ? 'No meta description.' : (count($descs) > 1 ? count($descs) . ' description tags.' : ($html ? 'The description contains HTML.' : $dl . ' characters.')),
            'The description is often used as the snippet under the title; a clear summary earns more clicks.',
            'Summarise the story in one or two sentences (about 120–' . Seo::DESC_MAX . ' characters).',
            ['element' => '<meta name="description">', 'current' => $desc, 'fixer' => $c->articleId && ($descs === [] || $desc === '') ? 'meta-desc' : '']);
        // canonical
        $cn = $d->canonicals;
        $canon = (string) ($cn[0] ?? '');
        $robots = mb_strtolower((string) ($d->meta('robots') ?? ''));
        $noindex = str_contains($robots, 'noindex');
        $cStatus = 'pass';
        $cFound = 'Canonical: ' . $canon;
        $cWhy = 'The canonical URL tells search engines which address is the original, so duplicates (tracking parameters, printed versions) are merged.';
        if ($cn === []) { [$cStatus, $cFound] = [$noindex ? 'warn' : 'fail', 'No canonical link.']; }
        elseif (count($cn) > 1) { [$cStatus, $cFound] = ['fail', count($cn) . ' canonical links: ' . implode(' | ', $cn)]; }
        elseif (!preg_match('#^https?://#i', $canon)) { [$cStatus, $cFound] = ['fail', 'Relative canonical “' . $canon . '”: it must be an absolute URL.']; }
        elseif (filter_var($canon, FILTER_VALIDATE_URL) === false) { [$cStatus, $cFound] = ['fail', 'Invalid canonical URL “' . $canon . '”.']; }
        elseif (preg_match('/[?&](utm_|fbclid|gclid)/', $canon)) { [$cStatus, $cFound] = ['fail', 'The canonical contains tracking parameters.']; }
        elseif ($c->mode === 'url' && $c->own) {
            $r = \App\Http::get(rtrim(base_url(), '/') . (string) parse_url($canon, PHP_URL_PATH) . (parse_url($canon, PHP_URL_QUERY) ? '?' . parse_url($canon, PHP_URL_QUERY) : ''), 'HEAD', 8);
            $code = (int) ($r['code'] ?? 0);
            if ($code >= 300 && $code < 400) { [$cStatus, $cFound] = ['fail', 'The canonical ' . $canon . ' redirects (' . $code . ').']; }
            elseif ($code !== 200 && $code !== 0) { [$cStatus, $cFound] = ['fail', 'The canonical ' . $canon . ' answers ' . $code . '.']; }
            elseif (rtrim((string) preg_replace('#^https?://[^/]+#', '', $canon), '/') !== rtrim((string) preg_replace('#^https?://[^/]+#', '', $d->url), '/')) { [$cStatus, $cFound] = ['warn', 'The canonical points to another page: ' . $canon]; }
        }
        $out[] = $C('canonical', 'Canonical URL', $cStatus, 3, $cStatus === 'fail' ? 'critical' : 'medium', $cFound, $cWhy,
            'Output exactly one absolute canonical URL that answers 200 without a redirect.', ['element' => '<link rel="canonical">', 'current' => $canon, 'location' => $tpl]);
        // robots
        $gb = mb_strtolower((string) ($d->meta('googlebot') ?? ''));
        $conflict = $gb !== '' && str_contains($gb, 'noindex') !== $noindex;
        $out[] = $C('robots', 'Robots directives', $conflict ? 'fail' : ($noindex ? ($c->pageType === 'article' && $c->mode === 'url' ? 'warn' : 'warn') : 'pass'), 3, $noindex ? 'high' : 'low',
            $robots === '' ? 'No robots meta (defaults to index, follow).' : 'robots: ' . $robots . ($gb !== '' ? '; googlebot: ' . $gb : '') . ($conflict ? ' — the two disagree.' : ''),
            'noindex removes a page from search results. It is right for search and utility pages, wrong for a story you want found.',
            $noindex ? 'If this page should be found, remove noindex (Article SEO → Search engines).' : 'Make robots and googlebot agree.',
            ['element' => '<meta name="robots">', 'current' => $robots]);
        // viewport, charset, language
        $vp = (string) ($d->meta('viewport') ?? '');
        $out[] = $C('viewport', 'Viewport', str_contains($vp, 'width=device-width') ? (preg_match('/user-scalable\s*=\s*no|maximum-scale\s*=\s*1(\.0)?\b/i', $vp) ? 'warn' : 'pass') : 'fail', 2, 'high',
            $vp === '' ? 'No viewport meta.' : 'viewport: ' . $vp, 'Without width=device-width phones show a shrunken desktop page; blocking zoom harms readers with low vision.',
            'Use <meta name="viewport" content="width=device-width, initial-scale=1">.', ['element' => '<meta name="viewport">']);
        $out[] = $C('charset', 'Character set', strtolower($d->charset) === 'utf-8' ? 'pass' : 'warn', 1, 'medium',
            $d->charset === '' ? 'No <meta charset>.' : 'charset ' . $d->charset . '.', 'UTF-8 declared early prevents garbled Hindi and other non-Latin text.', 'Add <meta charset="UTF-8"> first in the head.');
        $out[] = $C('lang', 'Page language', $d->lang !== '' ? 'pass' : 'fail', 2, 'medium',
            $d->lang !== '' ? 'lang="' . $d->lang . '"' . ($d->meta('og:locale') ? ', og:locale ' . $d->meta('og:locale') : '') . '.' : 'The <html> element has no lang attribute.',
            'The language tells search engines which audience to show the page to and screen readers how to pronounce it.', 'Set <html lang="…"> (Admin → Settings).');
        // Open Graph / X
        $og = ['og:title' => $d->meta('og:title'), 'og:description' => $d->meta('og:description'), 'og:type' => $d->meta('og:type'), 'og:url' => $d->meta('og:url'), 'og:image' => $d->meta('og:image')];
        $missingOg = array_keys(array_filter($og, static fn ($v) => $v === null || trim((string) $v) === ''));
        $ogUrlBad = $og['og:url'] !== null && $canon !== '' && $og['og:url'] !== $canon;
        $dupOg = array_filter(['og:title', 'og:url', 'og:image'], static fn ($k) => count($d->metas[$k] ?? []) > 1);
        $out[] = $C('og', 'Open Graph (Facebook, LinkedIn, WhatsApp)', $missingOg === [] && !$ogUrlBad && $dupOg === [] ? ($d->meta('og:image:alt') ? 'pass' : 'warn') : (in_array('og:image', $missingOg, true) || $ogUrlBad ? 'fail' : 'warn'), 2, 'medium',
            $missingOg === [] ? 'og:title, og:description, og:type, og:url and og:image are present' . ($ogUrlBad ? '; og:url (' . $og['og:url'] . ') differs from the canonical.' : '.') . ($d->meta('og:image:alt') ? '' : ' og:image:alt is missing.') . ($dupOg ? ' Duplicated: ' . implode(', ', $dupOg) . '.' : '') : 'Missing: ' . implode(', ', $missingOg) . '.',
            'Shared links use these tags for the preview card; without an image the share shows as a plain link.',
            'Set a lead image with alt text; og:url should equal the canonical.', ['element' => '<meta property="og:*">', 'current' => (string) $og['og:image'], 'location' => $tpl]);
        $tw = (string) ($d->meta('twitter:card') ?? '');
        $out[] = $C('twitter', 'X / Twitter card', $tw === '' ? 'warn' : ($tw === 'summary_large_image' && !$d->meta('twitter:image') && !$og['og:image'] ? 'warn' : 'pass'), 1, 'low',
            $tw === '' ? 'No twitter:card.' : 'twitter:card ' . $tw . ($d->meta('twitter:image') ? ' with image.' : ' (image taken from og:image).'),
            'X shows a large card only when twitter:card is summary_large_image and an image exists.', 'Add twitter:card = summary_large_image.');
        // hreflang
        if ($d->hreflang === []) {
            $out[] = $C('hreflang', 'Language alternates (hreflang)', 'na', 1, 'low', 'No hreflang links: the page exists in one language.', 'hreflang is needed only when translations exist.');
        } else {
            $bad = array_keys(array_filter($d->hreflang, static fn ($u) => !preg_match('#^https?://#', (string) $u)));
            $self = in_array($canon, $d->hreflang, true);
            $out[] = $C('hreflang', 'Language alternates (hreflang)', $bad === [] && $self ? 'pass' : 'fail', 1, 'medium',
                count($d->hreflang) . ' alternate(s): ' . implode(', ', array_keys($d->hreflang)) . ($bad ? '; relative URLs for ' . implode(', ', $bad) : '') . ($self ? '' : '; the page does not list itself.'),
                'Every language version must list all versions, itself included, with absolute URLs.', 'Use absolute URLs and include a self-reference.');
        }
        return $out;
    }
}
