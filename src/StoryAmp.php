<?php

declare(strict_types=1);

namespace App;

/**
 * Renders a web story as a valid AMP document: <amp-story> with <amp-story-page> pages, built from
 * the stored pages only (no scripts of its own, no inline styles, one <style amp-custom>).
 *
 * The result is checked with the official AMP validator (tools/amp/validate.mjs); see docs/WEB-STORIES.md.
 */
final class StoryAmp
{
    private const BOILERPLATE = '<style amp-boilerplate>body{-webkit-animation:-amp-start 8s steps(1,end) 0s 1 normal both;-moz-animation:-amp-start 8s steps(1,end) 0s 1 normal both;-ms-animation:-amp-start 8s steps(1,end) 0s 1 normal both;animation:-amp-start 8s steps(1,end) 0s 1 normal both}@-webkit-keyframes -amp-start{from{visibility:hidden}to{visibility:visible}}@-moz-keyframes -amp-start{from{visibility:hidden}to{visibility:visible}}@-ms-keyframes -amp-start{from{visibility:hidden}to{visibility:visible}}@-o-keyframes -amp-start{from{visibility:hidden}to{visibility:visible}}@keyframes -amp-start{from{visibility:hidden}to{visibility:visible}}</style><noscript><style amp-boilerplate>body{-webkit-animation:none;-moz-animation:none;-ms-animation:none;animation:none}</style></noscript>';

    /** The publisher logo (square) used when the story has none of its own. */
    public static function logo(array $s): string
    {
        $own = trim((string) ($s['publisher_logo'] ?? ''));
        if ($own !== '') {
            return WebStories::url($own);
        }
        $site = trim((string) (Settings::raw('stories_logo') ?? ''));
        if ($site !== '') {
            return WebStories::url($site);
        }
        return WebStories::url(SiteIcon::src(192));
    }

    /** @return array{portrait:string,square:string,landscape:string} absolute URLs ('' when not set) */
    public static function posters(array $s): array
    {
        $portrait = trim((string) ($s['poster_portrait'] ?? ''));
        if ($portrait === '') {
            $portrait = WebStories::cardImage($s);
        }
        return [
            'portrait'  => WebStories::url($portrait),
            'square'    => WebStories::url((string) ($s['poster_square'] ?? '')),
            'landscape' => WebStories::url((string) ($s['poster_landscape'] ?? '')),
        ];
    }

    /**
     * Address for amp-video sources and caption tracks. AMP only accepts https:// or relative addresses there,
     * so our own files are root-relative while the site itself runs on plain http (development).
     */
    private static function vurl(string $u): string
    {
        $abs = WebStories::url($u);
        if (!str_starts_with(Seo::origin(), 'https://') && str_starts_with($abs, Seo::origin() . '/')) {
            return substr($abs, strlen(Seo::origin()));
        }
        return $abs;
    }

    /** Text with line breaks kept, nothing else: no HTML ever reaches a story page. */
    private static function text(string $s): string
    {
        return nl2br(e($s), false);
    }

    private static function safeLink(string $u): string
    {
        return safe_http_url($u);
    }


    /** @var array<string,string> declaration => class name, for the story being rendered */
    private static array $rules = [];

    /** One class per distinct set of declarations, so equal styles are written once (AMP allows 75,000 bytes of CSS). */
    private static function cls(string $decl): string
    {
        return self::$rules[$decl] ??= 'r' . count(self::$rules);
    }

    private static function px(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') ?: '0';
    }

    private static function rgba(string $hex, float $a): string
    {
        return 'rgba(' . hexdec(substr($hex, 1, 2)) . ',' . hexdec(substr($hex, 3, 2)) . ',' . hexdec(substr($hex, 5, 2)) . ',' . self::px($a) . ')';
    }

    private static function objPos(array $f): string
    {
        return (int) $f[0] . '% ' . (int) $f[1] . '%';
    }

    /** Animation attributes for an element (AMP presets only). */
    private static function anim(array $e): string
    {
        return $e['anim'] === '' ? '' : ' animate-in="' . e($e['anim']) . '" animate-in-duration="' . self::px((float) $e['anim_dur']) . 's" animate-in-delay="' . self::px((float) $e['anim_delay']) . 's"';
    }

    /**
     * Alt text of a slide image: the editor's own text; else the slide's heading (the text on that slide); else the
     * story title and the slide number, so no two images of one story share a description. An image marked as
     * decorative keeps alt="".
     */
    private static function slideAlt(string $alt, bool $decorative, string $heading, array $s, int $i): string
    {
        if ($decorative) {
            return '';
        }
        $alt = trim($alt);
        if ($alt !== '') {
            return $alt;
        }
        $heading = trim((string) preg_replace('/\s+/u', ' ', strip_tags($heading)));
        return $heading !== '' ? $heading : trim((string) $s['title']) . ' (slide ' . ($i + 1) . ')';
    }

    /** The first text element of an element page (its heading), for the alt text of the page's images. */
    private static function pageHeading(array $p): string
    {
        foreach ((array) ($p['elements'] ?? []) as $e) {
            if (($e['type'] ?? '') === 'text' && trim((string) ($e['text'] ?? '')) !== '') {
                return (string) $e['text'];
            }
        }
        return '';
    }

    /** An element page: a background layer and one layer that holds every element at its own position. */
    private static function pageV2(array $p, int $i, array $s, string $lang, bool &$hasVideo, int &$headings): string
    {
        $live = ($s['live_mode'] ?? 'off') !== 'off';
        $attrs = ' id="' . e($p['id']) . '"';
        if ($p['duration'] > 0) { $attrs .= ' auto-advance-after="' . (int) $p['duration'] . 's"'; }
        if ($p['audio'] !== '') { $attrs .= ' background-audio="' . e(WebStories::url($p['audio'])) . '"'; }
        if ($live) { $attrs .= ' data-sort-time="' . (int) ($p['at'] !== '' ? strtotime($p['at']) : strtotime((string) ($s['published_at'] ?? 'now')) + $i) . '"'; }
        $h = '<amp-story-page' . $attrs . '><amp-story-grid-layer template="fill">';
        $bg = $p['bg'];
        $heading = self::pageHeading($p);
        if ($bg['type'] === 'video' && $bg['src'] !== '') {
            $hasVideo = true;
            $h .= '<amp-video autoplay loop layout="fill" poster="' . e(WebStories::url($bg['poster'])) . '" aria-label="' . e($bg['alt'] ?: 'Video') . '"><source src="' . e(self::vurl($bg['src'])) . '" type="' . (str_ends_with(strtolower($bg['src']), '.webm') ? 'video/webm' : 'video/mp4') . '">'
                . ($bg['captions'] !== '' ? '<track kind="captions" srclang="' . e(substr($lang, 0, 2)) . '" label="Captions" src="' . e(self::vurl($bg['captions'])) . '" default>' : '') . '</amp-video>';
        } elseif ($bg['type'] === 'image' && $bg['src'] !== '') {
            $h .= '<amp-img src="' . e(WebStories::url($bg['src'])) . '" alt="' . e(self::slideAlt((string) $bg['alt'], (bool) $bg['decorative'], $heading, $s, $i)) . '" layout="fill" object-fit="cover" object-position="' . self::objPos($bg['focal']) . '"></amp-img>';
        } else {
            $h .= '<div class="' . self::cls('width:100%;height:100%;background-color:' . $bg['color']) . '"></div>';
        }
        $h .= '</amp-story-grid-layer>';
        if ($p['elements'] !== []) {
            // One 9:16 layer whose single child holds every element at its own position (a "fill" layer shows only its first child).
            $h .= '<amp-story-grid-layer template="vertical" aspect-ratio="9:16" class="cvl"><div class="cv">';
            foreach ($p['elements'] as $e) {
                $pos = 'left:' . self::px($e['x']) . '%;top:' . self::px($e['y']) . '%;width:' . self::px($e['w']) . '%;height:' . self::px($e['h']) . '%'
                     . ($e['rot'] != 0 ? ';transform:rotate(' . (int) $e['rot'] . 'deg)' : '') . ($e['opacity'] < 1 ? ';opacity:' . self::px($e['opacity']) : '');
                $wrap = '<div class="el ' . self::cls($pos) . '"' . self::anim($e) . '>';
                $link = safe_http_url($e['link']);
                $open = $link !== '' ? '<a class="la" href="' . e($link) . '" target="_blank" rel="noopener">' : '';
                $close = $link !== '' ? '</a>' : '';
                switch ($e['type']) {
                    case 'text':
                        // Size in % of the 9:16 layer width (cqw); older browsers use the page width instead.
                        $st = 'font-size:calc(var(--story-page-vw,1vw)*' . self::px($e['size']) . ');font-size:' . self::px($e['size']) . 'cqw;font-weight:' . $e['weight'] . ';color:' . $e['color'] . ';text-align:' . $e['align']
                            . ($e['bg'] !== '' ? ';background-color:' . self::rgba($e['bg'], (float) $e['bg_opacity']) : '') . ($e['italic'] ? ';font-style:italic' : '') . ($e['upper'] ? ';text-transform:uppercase' : '');
                        $tag = !empty($e['heading']) ? ($headings++ === 0 ? 'h1' : 'h2') : 'p';
                        $h .= $wrap . $open . '<' . $tag . ' class="tx ' . self::cls($st) . '">' . nl2br(e((string) $e['text']), false) . '</' . $tag . '>' . $close . '</div>';
                        break;
                    case 'image':
                        $r = $e['radius'] > 0 ? ';border-radius:' . (int) $e['radius'] . '%' : '';
                        $cap = trim($e['caption'] . ($e['caption'] !== '' && $e['credit'] !== '' ? ' · ' : '') . ($e['credit'] !== '' ? $e['credit'] : ''));
                        $h .= '<div class="el im ' . self::cls($pos . $r) . '"' . self::anim($e) . '>' . $open
                            . '<amp-img src="' . e(WebStories::url($e['src'])) . '" alt="' . e(self::slideAlt((string) $e['alt'], (bool) $e['decorative'], $heading, $s, $i)) . '" layout="fill" object-fit="' . $e['fit'] . '" object-position="' . self::objPos($e['focal']) . '"></amp-img>'
                            . ($cap !== '' ? '<span class="cap">' . e($cap) . '</span>' : '') . $close . '</div>';
                        break;
                    case 'shape':
                        $st = 'background-color:' . $e['fill'] . ($e['shape'] === 'ellipse' ? ';border-radius:50%' : ($e['radius'] > 0 ? ';border-radius:' . (int) $e['radius'] . '%' : ''));
                        $h .= '<div class="el ' . self::cls($pos . ';' . $st) . '"' . self::anim($e) . '>' . $open . '<span class="fillbox"></span>' . $close . '</div>';
                        break;
                    case 'video':
                        $hasVideo = true;
                        $h .= '<div class="el ' . self::cls($pos) . '"' . self::anim($e) . '><amp-video autoplay' . ($e['loop'] ? ' loop' : '') . ' layout="fill" poster="' . e(WebStories::url($e['poster'])) . '" aria-label="' . e($e['alt'] ?: 'Video') . '">'
                            . '<source src="' . e(self::vurl($e['src'])) . '" type="' . (str_ends_with(strtolower($e['src']), '.webm') ? 'video/webm' : 'video/mp4') . '">'
                            . ($e['captions'] !== '' ? '<track kind="captions" srclang="' . e(substr($lang, 0, 2)) . '" label="Captions" src="' . e(self::vurl($e['captions'])) . '" default>' : '') . '</amp-video></div>';
                        break;
                }
            }
            $h .= '</div></amp-story-grid-layer>';
        }
        $link = safe_http_url($p['cta']['url']);
        if ($link !== '' && $p['cta']['label'] !== '') {
            $h .= '<amp-story-page-outlink layout="nodisplay" cta-image="' . e(self::logo($s)) . '"><a href="' . e($link) . '">' . e($p['cta']['label']) . '</a></amp-story-page-outlink>';
        }
        return $h . '</amp-story-page>';
    }

    /**
     * @param array<string,mixed> $s     story row from WebStories::findBySlug()
     * @param array{preview?:bool,others?:list<array>} $o
     */
    public static function render(array $s, array $o = []): string
    {
        $preview  = !empty($o['preview']);
        $pages    = $preview ? WebStories::pages($s) : WebStories::visiblePages($s);
        $url      = Seo::canonical('web-stories/' . rawurlencode((string) $s['slug']));
        $posters  = self::posters($s);
        $tpl      = WebStories::TEMPLATES[(string) ($s['template'] ?? '')] ?? WebStories::TEMPLATES[WebStories::settings()['default_template']];
        $accent   = $tpl[1];
        $kicker   = $tpl[2];
        $site     = Seo::siteName();
        $lang     = trim((string) ($s['language'] ?? '')) ?: Seo::lang();
        $live     = ($s['live_mode'] ?? 'off') !== 'off';
        $ended    = ($s['live_mode'] ?? '') === 'ended';
        $audio    = trim((string) ($s['background_audio'] ?? ''));
        $hasVideo = false;
        $colors   = [];
        $body     = '';
        $n        = count($pages);

        self::$rules = [];
        $headings = 0;
        foreach ($pages as $i => $p) {
            if (WebStories::isV2($p)) {
                $body .= self::pageV2($p, $i, $s, $lang, $hasVideo, $headings);
                continue;
            }
            $pid = $p['id'];
            $attrs = ' id="' . e($pid) . '"';
            if ($p['advance'] > 0) {
                $attrs .= ' auto-advance-after="' . (int) $p['advance'] . 's"';
            }
            if ($p['audio'] !== '') {
                $attrs .= ' background-audio="' . e(WebStories::url($p['audio'])) . '"';
            }
            if ($live) {
                // Pages without their own time keep document order: published time plus the page number.
                $attrs .= ' data-sort-time="' . (int) ($p['at'] !== '' ? strtotime($p['at']) : strtotime((string) ($s['published_at'] ?? 'now')) + $i) . '"';
            }
            $h = '<amp-story-page' . $attrs . '>';
            // background layer
            $h .= '<amp-story-grid-layer template="fill">';
            if ($p['bg_type'] === 'video' && $p['bg'] !== '') {
                $hasVideo = true;
                $vt = str_ends_with(strtolower($p['bg']), '.webm') ? 'video/webm' : 'video/mp4';
                $h .= '<amp-video autoplay loop layout="fill" poster="' . e(WebStories::url($p['bg_poster'])) . '" aria-label="' . e($p['bg_alt'] ?: 'Video') . '">'
                    . '<source src="' . e(self::vurl($p['bg'])) . '" type="' . $vt . '">'
                    . ($p['captions'] !== '' ? '<track kind="captions" srclang="' . e(substr($lang, 0, 2)) . '" label="Captions" src="' . e(self::vurl($p['captions'])) . '" default>' : '')
                    . '</amp-video>';
            } elseif ($p['bg_type'] === 'image' && $p['bg'] !== '') {
                $h .= '<amp-img src="' . e(WebStories::url($p['bg'])) . '" alt="' . e(self::slideAlt((string) $p['bg_alt'], false, (string) $p['heading'], $s, $i)) . '" layout="fill" object-fit="cover"></amp-img>';
            } else {
                $key = ltrim($p['bg_color'], '#');
                $colors[$key] = true;
                $h .= '<div class="bgc bgc-' . e($key) . '"></div>';
            }
            $h .= '</amp-story-grid-layer>';

            // text layer
            $hasText = $p['heading'] !== '' || $p['body'] !== '' || $p['image'] !== '' || ($i === 0 && $kicker !== '');
            if ($p['layout'] !== 'photo' && $hasText) {
                $anim = $p['anim'] !== '' ? ' animate-in="' . e($p['anim']) . '"' : '';
                $h .= '<amp-story-grid-layer template="vertical" class="lay lay-' . e($p['layout']) . '"><div class="panel panel-' . e($p['layout']) . '"' . $anim . '>';
                if ($i === 0 && $kicker !== '') {
                    $h .= '<p class="kicker">' . e($kicker) . '</p>';
                }
                if ($p['heading'] !== '') {
                    $h .= ($i === 0 ? '<h1 class="hd">' : '<h2 class="hd">') . self::text($p['heading']) . ($i === 0 ? '</h1>' : '</h2>');
                }
                if ($p['image'] !== '') {
                    $h .= '<div class="fg"><amp-img src="' . e(WebStories::url($p['image'])) . '" alt="' . e(self::slideAlt((string) $p['image_alt'], false, (string) $p['heading'], $s, $i)) . '" layout="fill" object-fit="cover"></amp-img></div>';
                    if ($p['caption'] !== '') {
                        $h .= '<p class="cap">' . self::text($p['caption']) . '</p>';
                    }
                }
                if ($p['body'] !== '') {
                    $h .= '<p class="tx' . ($p['layout'] === 'quote' ? ' tx-quote' : '') . '">' . self::text($p['body']) . '</p>';
                }
                if ($p['source'] !== '') {
                    $h .= '<p class="src">' . self::text($p['source']) . '</p>';
                }
                $h .= '</div></amp-story-grid-layer>';
            } elseif ($p['source'] !== '' || ($p['image'] === '' && $p['caption'] !== '')) {
                $h .= '<amp-story-grid-layer template="vertical" class="lay lay-bottom"><div class="panel panel-bottom"><p class="src">' . self::text($p['source'] ?: $p['caption']) . '</p></div></amp-story-grid-layer>';
            }
            $link = self::safeLink($p['cta_url']);
            if ($link !== '' && $p['cta_label'] !== '') {
                $h .= '<amp-story-page-outlink layout="nodisplay" cta-image="' . e(self::logo($s)) . '"><a href="' . e($link) . '">' . e($p['cta_label']) . '</a></amp-story-page-outlink>';
            }
            $body .= $h . '</amp-story-page>';
        }

        // Closing page with a way out. A live story that is still running has none, so new pages append cleanly.
        $endPage = '';
        if (!$live || $ended) {
            $more = base_url('web-stories/');
            $rel = self::relatedArticles($s);
            $relHtml = '';
            if ($rel !== []) {
                $relHtml = '<ul class="rel">';
                foreach ($rel as $a) {
                    $relHtml .= '<li><a href="' . e(Seo::canonical(article_url((string) $a['slug']))) . '">' . e((string) $a['title']) . '</a></li>';
                }
                $relHtml .= '</ul>';
            }
            $endPage = '<amp-story-page id="end-of-story">'
                . '<amp-story-grid-layer template="fill"><div class="bgc bgc-' . ltrim($accent, '#') . '"></div></amp-story-grid-layer>'
                . '<amp-story-grid-layer template="vertical" class="lay lay-center"><div class="panel panel-center end">'
                . '<amp-img class="end-logo" src="' . e(self::logo($s)) . '" width="96" height="96" layout="fixed" alt="' . e($site) . '"></amp-img>'
                . '<h2 class="hd">More from ' . e($site) . '</h2>' . ($relHtml !== '' ? '<p class="tx">Related news:</p>' . $relHtml : '<p class="tx">Read the latest news and watch more web stories.</p>') . '</div></amp-story-grid-layer>'
                . '<amp-story-page-outlink layout="nodisplay"><a href="' . e($more) . '">More web stories</a></amp-story-page-outlink>'
                . '</amp-story-page>';
            $colors[ltrim($accent, '#')] = true;
        }

        $css = self::css($accent, $colors);
        $meta = Seo::forStory($s, $posters['portrait'], $n, $preview);
        $ga = (string) setting('ga_measurement_id', '');
        $ga = WebStories::settings()['analytics'] && preg_match('/^G-[A-Z0-9]{4,}$/', $ga) ? $ga : '';

        $d  = '<!doctype html>' . "\n" . '<html amp lang="' . e($lang) . '">' . "\n<head>\n<meta charset=\"utf-8\">\n";
        $d .= '<meta name="viewport" content="width=device-width,minimum-scale=1,initial-scale=1">' . "\n";
        $d .= Seo::head($meta);
        $d .= '<link rel="icon" href="' . e(WebStories::url(SiteIcon::src(192))) . '">' . "\n";
        $d .= '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' . "\n";
        $d .= '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&amp;display=swap">' . "\n";
        $d .= '<meta name="amp-story-generator-name" content="Ridhu CMS">' . "\n";
        $d .= self::BOILERPLATE . "\n";
        $d .= '<script async src="https://cdn.ampproject.org/v0.js"></script>' . "\n";
        $d .= '<script async custom-element="amp-story" src="https://cdn.ampproject.org/v0/amp-story-1.0.js"></script>' . "\n";
        if ($hasVideo) {
            $d .= '<script async custom-element="amp-video" src="https://cdn.ampproject.org/v0/amp-video-0.1.js"></script>' . "\n";
        }
        if ($ga !== '') {
            $d .= '<script async custom-element="amp-analytics" src="https://cdn.ampproject.org/v0/amp-analytics-0.1.js"></script>' . "\n";
        }
        $d .= '<style amp-custom>' . $css . "</style>\n</head>\n<body>\n";
        $d .= '<amp-story standalone id="story" title="' . e((string) $s['title']) . '" publisher="' . e($site) . '" publisher-logo-src="' . e(self::logo($s)) . '"'
            . ' poster-portrait-src="' . e($posters['portrait']) . '"'
            . ($posters['square'] !== '' ? ' poster-square-src="' . e($posters['square']) . '"' : '')
            . ($posters['landscape'] !== '' ? ' poster-landscape-src="' . e($posters['landscape']) . '"' : '')
            . ($audio !== '' ? ' background-audio="' . e(WebStories::url($audio)) . '"' : '')
            . ($live ? ' live-story data-poll-interval="' . max(15, (int) ($s['live_poll'] ?? 30)) * 1000 . '"' . ($ended ? ' live-story-disabled' : '') : '')
            . '>' . "\n" . $body . $endPage . "\n";
        if ($ga !== '') {
            $d .= '<amp-analytics type="gtag" data-credentials="include"><script type="application/json">' . json_encode([
                'vars' => ['gtag_id' => $ga, 'config' => [$ga => ['groups' => 'default']]],
                'triggers' => ['storyPage' => ['on' => 'story-page-visible', 'vars' => ['event_name' => 'custom', 'event_action' => 'story_page_view', 'event_category' => 'web_story', 'event_label' => '${storyPageId}']]],
            ], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . '</script></amp-analytics>' . "\n";
        }
        return $d . "</amp-story>\n</body>\n</html>\n";
    }

    /** Up to three published articles from the story's category (newest first), for the closing page. */
    private static function relatedArticles(array $s): array
    {
        if (empty($s['category_id'])) {
            return [];
        }
        return Database::select(
            "SELECT a.title, a.slug FROM articles a WHERE " . Sitemap::ELIGIBLE . " AND a.category_id = :c ORDER BY a.published_at DESC LIMIT 3",
            [':c' => (int) $s['category_id']]
        );
    }

    private static function css(string $accent, array $colors): string
    {
        $c = 'amp-story{font-family:Inter,system-ui,-apple-system,"Segoe UI",Roboto,"Noto Sans Devanagari",sans-serif;color:#fff}'
           . 'amp-story-page{background-color:#111}'
           . '.bgc{width:100%;height:100%}'
           . '.lay{padding:0 0 0 0}.lay-bottom{align-content:end}.lay-center{align-content:center}.lay-top{align-content:start}.lay-quote{align-content:center}'
           . '.panel{margin:0 16px;padding:16px 16px 18px;background-color:rgba(0,0,0,.78);color:#fff}'
           . '.panel-bottom{margin-bottom:52px}.panel-top{margin-top:56px}.panel-center,.panel-quote{margin-top:0}'
           . '.panel-quote{border-left:4px solid ' . $accent . ';background-color:rgba(0,0,0,.82)}'
           . '.kicker{margin:0 0 8px;display:inline-block;padding:2px 8px;background-color:' . $accent . ';color:#fff;font-size:12px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;line-height:1.5}'
           . '.hd{margin:0 0 8px;font-size:26px;font-weight:700;line-height:1.2;color:#fff}'
           . '.tx{margin:0;font-size:17px;line-height:1.45;color:#fff}.tx-quote{font-size:22px;font-weight:600;line-height:1.35}'
           . '.src{margin:8px 0 0;font-size:12px;line-height:1.4;color:#d4d4d4}.cap{margin:6px 0 10px;font-size:13px;line-height:1.4;color:#e5e5e5}'
           . '.fg{position:relative;width:100%;aspect-ratio:4/3;margin:4px 0 8px;background-color:#222}'
           . '.end{text-align:center}.end-logo{margin:0 auto 12px;background-color:#fff}';
        foreach (array_keys($colors) as $k) {
            if (preg_match('/^[0-9a-f]{6}$/', $k)) {
                $c .= '.bgc-' . $k . '{background-color:#' . $k . '}';
            }
        }
        // element pages
        $c .= '.cvl{padding:0;gap:0}.cv{position:absolute;left:0;top:0;width:100%;height:100%;container-type:size}.el{position:absolute;box-sizing:border-box;overflow:hidden}.im{background-color:#222}'
            . '.tx{box-sizing:border-box;width:100%;height:100%;margin:0;padding:calc(var(--story-page-vw,1vw)*1.5);padding:1.5cqw;line-height:1.2;overflow:hidden;overflow-wrap:anywhere}'
            . '.la{display:block;width:100%;height:100%;color:inherit;text-decoration:none}.fillbox{display:block;width:100%;height:100%}'
            . '.cap{position:absolute;left:0;right:0;bottom:0;padding:1cqw 2cqw;font-size:2.8cqw;line-height:1.25;background-color:rgba(0,0,0,.66);color:#fff}'
            . '.rel{margin:12px 0 0;padding:0;list-style:none;text-align:left}.rel li{margin:0 0 8px}.rel a{color:#fff;font-size:15px;line-height:1.3;text-decoration:underline}';
        foreach (self::$rules as $decl => $name) {
            $c .= '.' . $name . '{' . $decl . '}';
        }
        return $c;
    }

    /**
     * Checks the editor can do without the AMP validator: poster sizes, logo, alt text, ids, text length.
     * @return list<array{level:string,text:string}> level: ok | warning | error | unknown
     */
    public static function quality(array $s): array
    {
        $out = [];
        $pages = WebStories::pages($s);
        $out[] = count($pages) >= 4 ? ['level' => 'ok', 'text' => count($pages) . ' pages.'] : ['level' => 'warning', 'text' => 'Only ' . count($pages) . ' page(s). Google recommends stories of at least 4 pages.'];
        $posterUrl = trim((string) ($s['poster_portrait'] ?? '')) ?: WebStories::cardImage($s);
        $out[] = trim((string) ($s['poster_portrait'] ?? '')) === ''
            ? ['level' => 'warning', 'text' => 'No portrait poster chosen; the first photo is used. Choose one 3:4 image (640 x 853 px or larger).']
            : WebStories::checkImage($posterUrl, 'portrait', 'Portrait poster');
        foreach (['poster_square' => ['square', 'Square poster'], 'poster_landscape' => ['landscape', 'Landscape poster']] as $k => [$rule, $label]) {
            if (trim((string) ($s[$k] ?? '')) !== '') {
                $out[] = WebStories::checkImage((string) $s[$k], $rule, $label);
            }
        }
        $logo = trim((string) ($s['publisher_logo'] ?? '')) ?: trim((string) (Settings::raw('stories_logo') ?? ''));
        $out[] = $logo !== '' ? WebStories::checkImage($logo, 'logo', 'Publisher logo') : ['level' => 'warning', 'text' => 'Publisher logo: the site icon is used. A square logo of at least 96 x 96 px is required; set one in Story Settings.'];
        $noAlt = $noCap = 0;
        foreach ($pages as $p) {
            // pages saved by older versions (or seeded) may lack some keys: a missing key counts as empty
            $v = static fn (string $k): string => trim((string) ($p[$k] ?? ''));
            if (($v('bg_type') === 'image' && $v('bg') !== '' && $v('bg_alt') === '') || ($v('image') !== '' && $v('image_alt') === '')) { $noAlt++; }
            if ($v('bg_type') === 'video' && $v('captions') === '') { $noCap++; }
        }
        $out[] = $noAlt === 0 ? ['level' => 'ok', 'text' => 'Every photo has alternative text.'] : ['level' => 'error', 'text' => $noAlt . ' photo(s) have no alternative text.'];
        if ($noCap > 0) {
            $out[] = ['level' => 'warning', 'text' => $noCap . ' video page(s) have no captions.'];
        }
        $d = trim((string) ($s['meta_desc'] ?? ''));
        $out[] = $d === '' ? ['level' => 'warning', 'text' => 'No description; the subtitle or title is used.'] : (mb_strlen($d) > 155 ? ['level' => 'warning', 'text' => 'The description is ' . mb_strlen($d) . ' characters (155 or fewer is best).'] : ['level' => 'ok', 'text' => 'Description is ' . mb_strlen($d) . ' characters.']);
        $ids = array_column($pages, 'id');
        $out[] = count($ids) === count(array_unique($ids)) ? ['level' => 'ok', 'text' => 'Every page has a unique id.'] : ['level' => 'error', 'text' => 'Duplicate page ids.'];
        if (empty($s['category_id'])) {
            $out[] = ['level' => 'warning', 'text' => 'No category: the story will not appear on a category page.'];
        }
        return $out;
    }
}
