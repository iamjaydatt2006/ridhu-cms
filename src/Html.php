<?php

declare(strict_types=1);

namespace App;

/**
 * Sanitiser for editor-supplied article HTML, built on HTML Purifier.
 *
 * Two layers:
 *  1. Trusted embeds. Media URLs (<oembed>), iframes from allow-listed video and
 *     social hosts, and the platforms' official embed scripts are pulled out first,
 *     rebuilt from scratch with a fixed attribute list, and parked behind random
 *     placeholders. Every other iframe, script, object and embed is dropped.
 *  2. Everything else goes through HTML Purifier with an explicit allow-list of
 *     elements, attributes, URL schemes and CSS properties (see purifier()).
 *
 * Native media (<video>, <audio>, <picture> with <source> and <track>) is rebuilt the same way as iframes: only
 * listed attributes, every URL checked (http(s) or a path on this site), no autoplay with sound. <object> and
 * <embed> are never output: one that points at a trusted video host becomes that host's iframe, anything else is
 * removed.
 *
 * clean()      is used on render (and in previews): oEmbed URLs become provider markup, and the cleaned HTML is
 *              prepared for display (tables and code blocks scroll in their own box, images load lazily with their
 *              size and responsive versions, iframes keep their aspect ratio). Stored HTML is never changed by this.
 * forStorage() is used before saving: oEmbed stays as <oembed> so the visual editor
 *              can load it again, and the result is still fully sanitised.
 *
 * NOTE: Instagram & Facebook embeds only render on a public HTTPS host.
 */
final class Html
{
    /** iframe src hosts allowed to embed (exact host or any subdomain). */
    public const IFRAME_HOSTS = [
        'youtube.com', 'youtube-nocookie.com', 'youtu.be',
        'player.vimeo.com', 'dailymotion.com',
        'twitter.com', 'x.com', 'platform.twitter.com',
        'instagram.com', 'facebook.com',
        'open.spotify.com', 'google.com', 'bing.com',
        'tiktok.com', 'redditmedia.com',
    ];

    /** Features an embedded player or map may use (the iframe allow="" attribute keeps only these). */
    private const IFRAME_FEATURES = ['accelerometer', 'autoplay', 'clipboard-write', 'encrypted-media', 'fullscreen', 'gyroscope',
        'picture-in-picture', 'web-share'];

    /**
     * Sandbox of every embedded frame: the provider's own scripts and storage run (players and maps need them) and
     * links may open new tabs, but the frame can never navigate this page, submit forms in it or open dialogs.
     */
    private const IFRAME_SANDBOX = 'allow-scripts allow-same-origin allow-popups allow-popups-to-escape-sandbox allow-presentation';

    /** Exact script URLs (scheme-less) the social platforms require for their embeds. */
    private const EMBED_SCRIPTS = [
        'platform.twitter.com/widgets.js',
        'www.instagram.com/embed.js',
        'www.tiktok.com/embed.js',
        'embed.redditmedia.com/widgets/platform.js',
        'connect.facebook.net/en_US/sdk.js',
        'telegram.org/js/telegram-widget.js',
    ];

    /**
     * Elements article HTML may contain (everything else is removed, its text kept). h1 becomes h2 (the page headline
     * is the only h1); <main> and <dialog> are unwrapped (a page has one main landmark, and a dialog needs a script).
     */
    public const ALLOWED_ELEMENTS = ['p', 'br', 'wbr', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr',
        // text-level semantics
        'strong', 'b', 'em', 'i', 'u', 's', 'del', 'ins', 'mark', 'small', 'big', 'sub', 'sup', 'abbr', 'cite', 'q',
        'dfn', 'time', 'data', 'code', 'kbd', 'samp', 'var', 'bdi', 'bdo', 'ruby', 'rt', 'rp', 'span', 'a',
        // grouping
        'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'blockquote', 'pre', 'address', 'figure', 'figcaption', 'div',
        'details', 'summary', 'section', 'article', 'aside', 'header', 'footer', 'nav',
        // images (picture, video and audio are rebuilt separately, see MEDIA_ELEMENTS)
        'img',
        // tables
        'table', 'caption', 'colgroup', 'col', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td'];

    /** Native media elements: rebuilt outside HTML Purifier with their own attribute and URL checks (rebuildMedia). */
    public const MEDIA_ELEMENTS = ['video', 'audio', 'picture', 'source', 'track'];

    /** Attributes allowed (element.attribute, * = any allowed element). */
    public const ALLOWED_ATTRIBUTES = ['*.class', '*.id', '*.title', '*.style', '*.lang', '*.dir',
        'a.href', 'a.target', 'a.rel', 'img.src', 'img.alt', 'img.width', 'img.height', 'img.loading', 'img.decoding',
        'img.srcset', 'img.sizes',
        'blockquote.cite', 'q.cite', 'del.cite', 'del.datetime', 'ins.cite', 'ins.datetime', 'time.datetime', 'data.value',
        'ol.start', 'ol.type', 'ol.reversed', 'ul.type', 'li.value', 'details.open',
        'col.span', 'colgroup.span', 'td.colspan', 'td.rowspan', 'td.headers', 'th.colspan', 'th.rowspan', 'th.scope',
        'th.headers', 'th.abbr'];

    /** style="" is reduced to these properties only (editor alignment, indent, image size, list marker style, text
     *  colour, highlight, font, size and line spacing). HTML Purifier checks every value (colours, lengths, fonts). */
    public const ALLOWED_CSS = ['text-align', 'width', 'height', 'list-style-type', 'margin-left',
        'color', 'background-color', 'font-size', 'font-family', 'line-height'];

    /** font-family values the editor offers (and the generic families); any other font is removed. HTML Purifier
     *  compares names case-sensitively, so both spellings are listed. */
    public const ALLOWED_FONTS = ['Faustina', 'Montserrat', 'Georgia', 'Arial', 'Helvetica', 'Times New Roman', 'Times',
        'Consolas', 'faustina', 'montserrat', 'georgia', 'arial', 'helvetica', 'times new roman', 'times', 'consolas',
        'ui-monospace', 'serif', 'sans-serif', 'monospace'];

    /** Bump when the allow-list or the render preparation changes, so cached definitions and output are rebuilt. */
    private const DEFINITION_REV = 8;   // 8: Attr.DefaultImageAlt ''

    private static ?\HTMLPurifier $purifier = null;

    /**
     * Sanitise for display. Always use this when echoing stored article HTML.
     * @param string $altFallback when given, every <img> without a real alt text gets it.
     */
    public static function clean(string $html, string $altFallback = ''): string
    {
        // Purifying a long story costs tens of milliseconds; cache by content hash
        // (an edit changes the hash, so stale output is never served).
        if (strlen($html) > 1500 && defined('APP_ROOT') && class_exists(Cache::class)) {
            $src  = $html;
            $html = (string) Cache::remember('html_' . sha1(self::DEFINITION_REV . "\0" . $src), 86400, static fn (): string => self::run($src, true));
        } else {
            $html = self::run($html, true);
        }
        return $altFallback !== '' ? self::fillAlt($html, $altFallback) : $html;
    }

    /** Sanitise before saving: same allow-list, but <oembed> media stays editable. */
    public static function forStorage(string $html): string
    {
        return self::run($html, false);
    }

    /**
     * What sanitising removed, for editor feedback: element names and attribute names
     * that were present in $before and are gone from $after.
     * @return array{tags:list<string>,attributes:list<string>}
     */
    public static function removed(string $before, string $after): array
    {
        $count = static function (string $h): array {
            $tags = $attrs = [];
            if (preg_match_all('#<([a-z][a-z0-9]*)\b([^>]*)>#i', $h, $m, PREG_SET_ORDER)) {
                foreach ($m as $t) {
                    $n = strtolower($t[1]);
                    $tags[$n] = ($tags[$n] ?? 0) + 1;
                    if (preg_match_all('#\s([a-z][a-z0-9:-]*)\s*(?==)#i', $t[2], $am)) {
                        foreach ($am[1] as $a) { $a = strtolower($a); $attrs[$a] = ($attrs[$a] ?? 0) + 1; }
                    }
                }
            }
            return [$tags, $attrs];
        };
        [$t1, $a1] = $count($before);
        [$t2, $a2] = $count($after);
        $gone = static function (array $x, array $y): array {
            $out = [];
            foreach ($x as $k => $n) {
                if ($n > ($y[$k] ?? 0)) { $out[] = (string) $k; }
            }
            return $out;
        };
        // oEmbed and trusted iframes are rebuilt, not lost; target/rel/url are normalised.
        return [
            'tags'       => array_values(array_diff($gone($t1, $t2), ['oembed', 'h1'])),
            'attributes' => array_values(array_diff($gone($a1, $a2), ['rel', 'target', 'url'])),
        ];
    }

    private static function run(string $html, bool $render): string
    {
        if (trim($html) === '') {
            return '';
        }
        $kept  = [];
        $token = bin2hex(random_bytes(6));   // placeholders cannot be forged from the content

        // 0. Editor media embeds (<oembed url="…">).
        $html = $render ? self::convertOembeds($html, $kept, $token) : self::keepOembeds($html, $kept, $token);

        // 1. Trusted iframes / platform scripts → rebuilt markup behind placeholders; native media and plugin
        //    objects likewise (objects only as the iframe of a trusted host).
        $html = self::extractObjects($html);
        $html = self::extractEmbeds($html, $kept, $token);
        $html = self::extractMedia($html, $kept, $token);

        // 2. HTML Purifier with the article allow-list. h1 is reserved for the page headline. HTML 5 lets a
        //    description list group each term with its descriptions in a <div>; HTML Purifier knows HTML 4, where
        //    dt and dd are direct children, so the grouping div is removed (terms and descriptions stay).
        $html = (string) preg_replace(['#<h1(\s|>)#i', '#</h1>#i'], ['<h2$1', '</h2>'], $html);
        if (stripos($html, '<dl') !== false) {
            $html = (string) preg_replace_callback('#<dl\b[^>]*>.*?</dl>#is', static fn (array $m): string => (string) preg_replace('#</?div\b[^>]*>#i', '', $m[0]), $html);
        }
        $html = self::purifier()->purify($html);
        $html = self::cleanSrcset($html);

        // 3. Restore embeds; drop duplicate platform scripts.
        if ($kept !== []) {
            $html = strtr($html, $kept);
            $seen = [];
            $html = preg_replace_callback(
                '#<script async src="([^"]+)"></script>#',
                static function (array $m) use (&$seen): string {
                    if (isset($seen[$m[1]])) {
                        return '';
                    }
                    $seen[$m[1]] = true;
                    return $m[0];
                },
                $html
            ) ?? $html;
        }
        // 4. Render only: table regions, focusable code, image loading and sizes (after the restore, so the images of
        //    <picture> and native media get them too).
        return $render ? self::prepare($html) : $html;
    }

    private static function purifier(): \HTMLPurifier
    {
        if (self::$purifier !== null) {
            return self::$purifier;
        }
        if (!class_exists(\HTMLPurifier::class, false)) {
            require_once dirname(__DIR__) . '/lib/vendor/ezyang/htmlpurifier/library/HTMLPurifier.auto.php';
        }
        $c = \HTMLPurifier_Config::createDefault();
        $c->set('Core.Encoding', 'UTF-8');
        $c->set('HTML.Doctype', 'HTML 4.01 Transitional');
        $c->set('HTML.AllowedElements', self::ALLOWED_ELEMENTS);
        $c->set('HTML.AllowedAttributes', self::ALLOWED_ATTRIBUTES);
        $c->set('CSS.AllowedProperties', self::ALLOWED_CSS);
        $c->set('CSS.AllowedFonts', self::ALLOWED_FONTS);
        // editors' notes in HTML source (<!-- … -->) are kept; conditional comments (old Internet Explorer code) are not
        $c->set('HTML.AllowedCommentsRegexp', '/^(?![\s\S]*\[(?:end)?if)[\s\S]{0,2000}$/i');
        $c->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true, 'tel' => true]);
        $c->set('Attr.AllowedFrameTargets', ['_blank']);
        // an <img> without alt gets alt="", never the file name (HTMLPurifier's default): fillAlt() then describes it from
        // its caption or the headline; a file name is no description (search engines and audits flag it)
        $c->set('Attr.DefaultImageAlt', '');
        $c->set('Attr.AllowedRel', ['noopener', 'noreferrer', 'nofollow', 'sponsored', 'ugc']);
        $c->set('Attr.EnableID', true);
        $c->set('HTML.TargetNoopener', true);
        $c->set('HTML.TargetNoreferrer', false);
        $c->set('Output.Newline', "\n");
        $cacheDir = dirname(__DIR__) . '/storage/cache/htmlpurifier';
        if ((is_dir($cacheDir) || @mkdir($cacheDir, 0775, true)) && is_writable($cacheDir)) {
            $c->set('Cache.SerializerPath', $cacheDir);
        } else {
            $c->set('Cache.DefinitionImpl', null);
        }
        $c->set('HTML.DefinitionID', 'ridhu-article');
        $c->set('HTML.DefinitionRev', self::DEFINITION_REV);
        if ($def = $c->maybeGetRawHTMLDefinition()) {
            // HTML5 elements and attributes HTML Purifier (an HTML 4 sanitiser) does not know by default.
            $def->addElement('figure', 'Block', 'Optional: (figcaption, Flow) | (Flow, figcaption) | Flow', 'Common');
            $def->addElement('figcaption', 'Inline', 'Flow', 'Common');
            foreach (['section', 'article', 'aside', 'header', 'footer', 'nav'] as $el) {
                $def->addElement($el, 'Block', 'Flow', 'Common');
            }
            $def->addElement('details', 'Block', 'Flow', 'Common', ['open' => 'Bool#open']);
            $def->addElement('summary', 'Block', 'Inline', 'Common');   // the first child of details (browsers show it as the toggle)
            $def->addElement('mark', 'Inline', 'Inline', 'Common');
            $def->addElement('bdi', 'Inline', 'Inline', 'Common');
            $def->addElement('time', 'Inline', 'Inline', 'Common', ['datetime' => 'Text']);
            $def->addElement('data', 'Inline', 'Inline', 'Common', ['value' => 'Text']);
            $def->addElement('ruby', 'Inline', 'Inline', 'Common');
            $def->addElement('rt', 'Inline', 'Inline', 'Common');
            $def->addElement('rp', 'Inline', 'Inline', 'Common');
            $def->addElement('wbr', 'Inline', 'Empty', 'Core');
            $def->addAttribute('del', 'datetime', 'Text');
            $def->addAttribute('ins', 'datetime', 'Text');
            $def->addAttribute('img', 'loading', 'Enum#lazy,eager');
            $def->addAttribute('img', 'decoding', 'Enum#async,sync,auto');
            $def->addAttribute('img', 'srcset', 'Text');            // URLs checked afterwards (cleanSrcset)
            $def->addAttribute('img', 'sizes', 'Text');
            $def->addAttribute('ol', 'reversed', 'Bool#reversed');
            $def->addAttribute('td', 'headers', 'Text');
            $def->addAttribute('th', 'headers', 'Text');
        }
        return self::$purifier = new \HTMLPurifier($c);
    }

    /**
     * Gives every <img> that has no (or an empty) alt attribute a description: the caption of its <figure> when it has
     * one (the editor's words for that picture), else the fallback (the headline or page title); a second and later
     * picture without a caption gets "(image 2)", "(image 3)" … so no two pictures of one story share a description.
     * An alt the editor wrote always stays.
     */
    private static function fillAlt(string $html, string $fallback): string
    {
        $esc = static fn (string $s): string => htmlspecialchars(trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8'))), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $base = $esc($fallback);
        if ($base === '') {
            return $html;
        }
        $n = 0;
        // pictures in a figure with a caption: the caption describes them
        $html = (string) (preg_replace_callback('#<figure\b[^>]*>.*?</figure>#is', static function (array $f) use ($esc): string {
            if (!preg_match('#<figcaption\b[^>]*>(.*?)</figcaption>#is', $f[0], $c) || ($cap = $esc($c[1])) === '') {
                return $f[0];
            }
            return self::fillAltWith($f[0], static fn (): string => $cap);
        }, $html) ?? $html);
        return self::fillAltWith($html, static function () use ($base, &$n): string {
            return ++$n === 1 ? $base : $base . ' (image ' . $n . ')';
        });
    }

    /** Sets alt="$text()" on every <img> in $html without a real alt text (the text is already escaped). */
    private static function fillAltWith(string $html, callable $text): string
    {
        return preg_replace_callback('#<img\b[^>]*>#i', static function (array $m) use ($text): string {
            $tag = $m[0];
            if (preg_match('#\salt\s*=\s*(?:"([^"]*)"|\'([^\']*)\')#i', $tag, $a)) {
                if (trim(($a[1] ?? '') . ($a[2] ?? '')) !== '') {
                    return $tag;
                }
                $tag = (string) preg_replace('#\salt\s*=\s*(?:"[^"]*"|\'[^\']*\')#i', '', $tag, 1);
            } elseif (preg_match('#\salt\b#i', $tag)) {
                return $tag;
            }
            return (string) preg_replace('#\s*/?>$#', ' alt="' . $text() . '">', $tag, 1);
        }, $html) ?? $html;
    }

    /** Stash trusted HTML behind an inert placeholder; returns the placeholder token. */
    private static function keep(array &$kept, string $safe, string $token): string
    {
        // Random per-call token + index: unique, and cannot be typed into content in advance. The placeholder is
        // wrapped in a span: HTML Purifier drops bare text where only elements may stand (directly in <figure>),
        // and a span is allowed in every place an embed can be (paragraphs, figures, list items, cells).
        $key = 'KEEPEMBED' . $token . 'X' . count($kept) . 'Z';
        $kept['<span class="ridhu-keep">' . $key . '</span>'] = $safe;
        $kept[$key] = $safe;                                          // in case the wrapper did not survive
        return '<span class="ridhu-keep">' . $key . '</span>';
    }

    /**
     * Convert the editor's MediaEmbed output — <figure class="media"><oembed url="…">
     * — into real, renderable provider markup.
     */
    // groups: 1 the figure's classes, 2 the url, 3 the caption's inner HTML
    private const OEMBED_RE = '#(?:<figure[^>]*\bclass\s*=\s*"([^"]*\bmedia\b[^"]*)"[^>]*>\s*)?<oembed[^>]*\burl\s*=\s*"([^"]+)"[^>]*>(?:\s*</oembed>)?(?:\s*<figcaption[^>]*>(.*?)</figcaption>)?(?:\s*</figure>)?#is';

    /** The figure's width choice (media-w50, media-w75) and its caption as plain text, from an OEMBED_RE match. */
    private static function oembedParts(array $m): array
    {
        $w = preg_match('#\b(media-w(?:50|75))\b#', (string) ($m[1] ?? ''), $wm) ? ' ' . $wm[1] : '';
        $cap = trim(html_entity_decode(strip_tags((string) ($m[3] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return [$w, $cap !== '' ? '<figcaption>' . htmlspecialchars(mb_substr($cap, 0, 500), ENT_QUOTES) . '</figcaption>' : ''];
    }

    private static function convertOembeds(string $html, array &$kept, string $token): string
    {
        return preg_replace_callback(self::OEMBED_RE, static function (array $m) use (&$kept, $token): string {
            [$w, $cap] = self::oembedParts($m);
            $embed = self::buildEmbed(html_entity_decode($m[2], ENT_QUOTES));
            // the reader's width choice and the caption go on the provider's figure
            if (str_starts_with($embed, '<figure class="media')) {
                $embed = (string) preg_replace('#^<figure class="(media[^"]*)"#', '<figure class="$1' . $w . '"', $embed, 1);
                $embed = substr($embed, 0, -strlen('</figure>')) . $cap . '</figure>';
            }
            // Provider markup is generated here, but its iframes still get the strict rebuild (lazy, referrer policy).
            $embed = (string) preg_replace_callback('#<iframe\b[^>]*>(?:\s*</iframe>)?#i', static fn (array $f): string => self::rebuildIframe($f[0]) ?? '', $embed);
            return $embed === '' ? '' : self::keep($kept, $embed, $token);
        }, $html) ?? $html;
    }

    /** Storage mode: keep <oembed> for the editor, rebuilt with only a validated http(s) url. */
    private static function keepOembeds(string $html, array &$kept, string $token): string
    {
        return preg_replace_callback(self::OEMBED_RE, static function (array $m) use (&$kept, $token): string {
            $url = html_entity_decode($m[2], ENT_QUOTES);
            if (!preg_match('#^https?://[^\s<>"]+$#i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
                return '';
            }
            [$w, $cap] = self::oembedParts($m);
            return self::keep($kept, '<figure class="media' . $w . '"><oembed url="' . htmlspecialchars($url, ENT_QUOTES) . '"></oembed>' . $cap . '</figure>', $token);
        }, $html) ?? $html;
    }

    /** Provider markup for a media URL; unknown providers degrade to a plain link. */
    private static function buildEmbed(string $url): string
    {
        if (!preg_match('#^https?://#i', $url)) {
            return '';
        }
        $esc  = htmlspecialchars($url, ENT_QUOTES);
        $wrap = static fn (string $inner): string => '<figure class="media">' . $inner . '</figure>';

        // ---- Video / audio: iframes ----

        // YouTube (watch / share / shorts / embed)
        if (preg_match('#youtube\.com/shorts/([A-Za-z0-9_-]{6,20})#i', $url, $m)) {   // Shorts are vertical (9:16)
            return '<figure class="media media-vertical"><iframe width="405" height="720" src="https://www.youtube.com/embed/' . $m[1] . '" title="YouTube Short" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" allowfullscreen></iframe></figure>';
        }
        if (preg_match('#(?:youtube(?:-nocookie)?\.com/(?:watch\?[^"]*?v=|embed/|live/)|youtu\.be/)([A-Za-z0-9_-]{6,20})#i', $url, $m)) {
            return $wrap('<iframe width="720" height="405" src="https://www.youtube.com/embed/' . $m[1] . '" title="YouTube video" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" allowfullscreen></iframe>');
        }
        // Vimeo
        if (preg_match('#vimeo\.com/(?:video/)?(\d+)#i', $url, $m)) {
            return $wrap('<iframe width="720" height="405" src="https://player.vimeo.com/video/' . $m[1] . '" title="Vimeo video" allow="autoplay; fullscreen; picture-in-picture" allowfullscreen></iframe>');
        }
        // Dailymotion
        if (preg_match('#dailymotion\.com/video/([A-Za-z0-9]+)#i', $url, $m)) {
            return $wrap('<iframe width="720" height="405" src="https://www.dailymotion.com/embed/video/' . $m[1] . '" title="Dailymotion video" allowfullscreen></iframe>');
        }
        // Spotify
        if (preg_match('#^https?://open\.spotify\.com/(track|album|playlist|episode|show|artist)/([A-Za-z0-9]+)#i', $url, $m)) {
            return $wrap('<iframe width="100%" height="' . ($m[1] === 'track' ? '152' : '352') . '" src="https://open.spotify.com/embed/' . strtolower($m[1]) . '/' . $m[2] . '" title="Spotify" allow="autoplay; clipboard-write; encrypted-media; fullscreen; picture-in-picture"></iframe>');
        }

        // ---- Social posts: official platform embeds (show the real post on live HTTPS) ----

        // X / Twitter status
        if (preg_match('#^https?://(?:www\.)?(?:twitter|x)\.com/([^/]+)/status(?:es)?/(\d+)#i', $url, $m)) {
            $tweet = 'https://twitter.com/' . $m[1] . '/status/' . $m[2];
            $tEsc  = htmlspecialchars($tweet, ENT_QUOTES);
            return $wrap('<blockquote class="twitter-tweet"><a href="' . $tEsc . '">View this post on X</a></blockquote><script async src="https://platform.twitter.com/widgets.js"></script>');
        }
        // Instagram post / reel / tv
        if (preg_match('#^https?://(?:www\.)?instagram\.com/(?:[^/]+/)?(p|reel|tv)/([A-Za-z0-9_-]+)#i', $url, $m)) {
            $perma    = 'https://www.instagram.com/' . strtolower($m[1]) . '/' . $m[2] . '/';
            $permaEsc = htmlspecialchars($perma, ENT_QUOTES);
            return $wrap('<blockquote class="instagram-media" data-instgrm-permalink="' . $permaEsc . '" data-instgrm-version="14"><a href="' . $permaEsc . '" target="_blank" rel="noopener">View this post on Instagram</a></blockquote><script async src="https://www.instagram.com/embed.js"></script>');
        }
        // TikTok video
        if (preg_match('#^https?://(?:www\.)?tiktok\.com/@[^/]+/video/(\d+)#i', $url, $m)) {
            return $wrap('<blockquote class="tiktok-embed" cite="' . $esc . '" data-video-id="' . $m[1] . '"><a href="' . $esc . '" target="_blank" rel="noopener">View this video on TikTok</a></blockquote><script async src="https://www.tiktok.com/embed.js"></script>');
        }
        // Facebook video / post
        if (preg_match('#^https?://(?:www\.|m\.)?(?:facebook\.com|fb\.watch)/#i', $url)) {
            // A pasted FB iframe already carries a plugins/*.php embed URL — use it as-is.
            if (preg_match('#facebook\.com/plugins/#i', $url)) {
                return $wrap('<iframe width="500" height="600" src="' . $esc . '" title="Facebook" allow="encrypted-media" allowfullscreen scrolling="no"></iframe>');
            }
            $kind = preg_match('#/videos?/|/watch\b|fb\.watch#i', $url) ? 'video' : 'post';
            return $wrap('<iframe width="500" height="' . ($kind === 'video' ? '282' : '600') . '" src="https://www.facebook.com/plugins/' . $kind . '.php?href=' . urlencode($url) . '&show_text=true" title="Facebook ' . $kind . '" allow="encrypted-media" allowfullscreen scrolling="no"></iframe>');
        }

        // Unknown provider — degrade gracefully to a link.
        return '<p><a href="' . $esc . '" target="_blank" rel="noopener">' . $esc . '</a></p>';
    }

    /**
     * Replace trusted <iframe>/<script> embeds with placeholders and collect
     * their safe, rebuilt-from-scratch replacements in $kept.
     */
    private static function extractEmbeds(string $html, array &$kept, string $token): string
    {
        // Trusted-provider iframes → rebuilt with an attribute allow-list.
        $html = preg_replace_callback(
            '#<iframe\b[^>]*>(?:\s*</iframe>)?#i',
            static function (array $m) use (&$kept, $token): string {
                $safe = self::rebuildIframe($m[0]);
                return $safe === null ? '' : self::keep($kept, $safe, $token); // untrusted iframe: dropped
            },
            $html
        ) ?? $html;

        // Official platform embed scripts (Twitter/X, Instagram, TikTok, …).
        $html = preg_replace_callback(
            '#<script\b[^>]*\bsrc\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)[^>]*>\s*</script>#i',
            static function (array $m) use (&$kept, $token): string {
                $src  = trim($m[1], "\"' \t");
                $bare = strtolower((string) preg_replace('#^(https?:)?//#i', '', $src));
                if (!in_array($bare, self::EMBED_SCRIPTS, true)) {
                    return ''; // not an allow-listed embed script: dropped
                }
                return self::keep($kept, '<script async src="https://' . htmlspecialchars($bare, ENT_QUOTES) . '"></script>', $token);
            },
            $html
        ) ?? $html;

        return $html;
    }

    /** Rebuild an iframe tag keeping only safe attributes; null when the src host is untrusted. */
    private static function rebuildIframe(string $tag): ?string
    {
        if (!preg_match('#\bsrc\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i', $tag, $m)) {
            return null;
        }
        $src = trim($m[1], "\"' \t");
        if (str_starts_with($src, '//')) {
            $src = 'https:' . $src;
        }
        if (!preg_match('#^https?://#i', $src)) {
            return null;
        }
        $host = strtolower((string) parse_url($src, PHP_URL_HOST));
        $ok = false;
        foreach (self::IFRAME_HOSTS as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
                $ok = true;
                break;
            }
        }
        if (!$ok) {
            return null;
        }

        $val = static fn (string $a): ?string => preg_match('#\s' . $a . '\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i', $tag, $am) ? html_entity_decode(trim($am[1], "\"' \t"), ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
        $attrs = 'src="' . htmlspecialchars($src, ENT_QUOTES) . '"';
        $w = $val('width');
        $h = $val('height');
        foreach (['width' => $w, 'height' => $h] as $a => $v) {
            if ($v !== null && preg_match('/^\d{1,4}%?$/', $v)) {
                $attrs .= ' ' . $a . '="' . $v . '"';
            }
        }
        // a meaningful name for screen readers (WCAG 4.1.2): the author's title, else the host
        $title = trim((string) $val('title'));
        $attrs .= ' title="' . htmlspecialchars($title !== '' ? mb_substr($title, 0, 200) : 'Embedded content from ' . $host, ENT_QUOTES) . '"';
        // permissions policy: only features players and maps use (never camera, microphone, location, payment …)
        $allow = [];
        foreach (preg_split('/\s*;\s*/', strtolower((string) $val('allow'))) ?: [] as $feature) {
            $name = strtok(trim($feature), " \t");
            if (in_array($name, self::IFRAME_FEATURES, true)) {
                $allow[$name] = $name;
            }
        }
        if ($allow !== []) {
            $attrs .= ' allow="' . implode('; ', $allow) . '"';
        }
        if (preg_match('#\sallowfullscreen\b#i', $tag)) {
            $attrs .= ' allowfullscreen';
        }
        // the frame keeps its proportions at every width: from its width and height, or 4:3 for a map without them
        $ratio = '';
        if ($w !== null && $h !== null && ctype_digit($w) && ctype_digit($h) && (int) $w > 0 && (int) $h > 0) {
            $ratio = (int) $w . ' / ' . (int) $h;
        } elseif (preg_match('#^(?:www\.)?google\.[a-z.]+$#', $host) && str_contains($src, '/maps')) {
            $ratio = '4 / 3';
        }
        if ($ratio !== '') {
            $attrs .= ' style="aspect-ratio: ' . $ratio . '"';
        }

        return '<iframe ' . $attrs . ' loading="lazy" referrerpolicy="strict-origin-when-cross-origin" sandbox="' . self::IFRAME_SANDBOX . '"></iframe>';
    }

    // ------------------------------------------------------------------ native media and plugin objects

    /**
     * <object data> and <embed src> are plugin content and never output. One that shows a trusted video or map
     * (an old YouTube /v/ player, a host in IFRAME_HOSTS) becomes that host's iframe; any other is removed.
     */
    private static function extractObjects(string $html): string
    {
        if (stripos($html, '<object') === false && stripos($html, '<embed') === false) {
            return $html;
        }
        $toFrame = static function (string $tag): string {
            if (!preg_match('#\s(?:data|src)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i', $tag, $m)) {
                return '';
            }
            $url = html_entity_decode(trim($m[1], "\"' \t"), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (preg_match('#^(?:https?:)?//(?:www\.)?youtube(?:-nocookie)?\.com/v/([A-Za-z0-9_-]{6,20})#i', $url, $y)) {
                $url = 'https://www.youtube.com/embed/' . $y[1];
            }
            $dim = '';
            foreach (['width', 'height'] as $a) {
                if (preg_match('#\s' . $a . '\s*=\s*["\']?(\d{1,4})#i', $tag, $d)) {
                    $dim .= ' ' . $a . '="' . $d[1] . '"';
                }
            }
            // rebuildIframe() (next step) accepts it only from a trusted host
            return '<iframe src="' . htmlspecialchars($url, ENT_QUOTES) . '"' . $dim . ' allowfullscreen></iframe>';
        };
        $html = (string) preg_replace_callback('#<object\b[^>]*>.*?</object>#is', static fn (array $m): string => $toFrame((string) strtok($m[0], '>') . '>'), $html);
        $html = (string) preg_replace_callback('#<embed\b[^>]*>(?:\s*</embed>)?#i', static fn (array $m): string => $toFrame($m[0]), $html);
        return (string) preg_replace('#</?(?:object|embed|param)\b[^>]*>#i', '', $html);   // stray or unclosed tags
    }

    /** <video>, <audio> and <picture> (with their <source> and <track>) rebuilt from scratch behind placeholders. */
    private static function extractMedia(string $html, array &$kept, string $token): string
    {
        if (!preg_match('#<(?:video|audio|picture)\b#i', $html)) {
            return (string) preg_replace('#<(?:source|track)\b[^>]*>#i', '', $html);
        }
        $html = (string) preg_replace_callback('#<(video|audio|picture)\b[^>]*>.*?</\1\s*>#is', static function (array $m) use (&$kept, $token): string {
            $safe = self::rebuildMedia($m[0], strtolower($m[1]));
            return $safe === '' ? '' : self::keep($kept, $safe, $token);
        }, $html);
        return (string) preg_replace('#</?(?:video|audio|picture|source|track)\b[^>]*>#i', '', $html);   // unclosed or stray
    }

    private static function rebuildMedia(string $fragment, string $kind): string
    {
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadHTML('<?xml encoding="utf-8"?><div id="ridhu-media">' . $fragment . '</div>', LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $root = $ok ? $doc->getElementById('ridhu-media') : null;
        $el = null;
        foreach ($root?->getElementsByTagName($kind) ?? [] as $n) { $el = $n; break; }
        if (!$el instanceof \DOMElement) {
            return '';
        }
        $esc = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $attr = static function (\DOMElement $n, string $a): ?string {
            return $n->hasAttribute($a) ? trim($n->getAttribute($a)) : null;
        };
        $dims = static function (\DOMElement $n) use ($attr): string {
            $o = '';
            foreach (['width', 'height'] as $a) {
                $v = $attr($n, $a);
                if ($v !== null && preg_match('/^\d{1,4}$/', $v) && (int) $v > 0) { $o .= ' ' . $a . '="' . $v . '"'; }
            }
            return $o;
        };
        $classes = static function (\DOMElement $n) use ($attr): string {
            $c = array_slice(array_filter(preg_split('/\s+/', (string) $attr($n, 'class')) ?: [], static fn ($t) => preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,40}$/', $t) === 1), 0, 6);
            return $c !== [] ? ' class="' . implode(' ', $c) . '"' : '';
        };
        $title = static function (\DOMElement $n) use ($attr, $esc): string {
            $o = '';
            foreach (['title', 'aria-label'] as $a) {
                $v = trim((string) $attr($n, $a));
                if ($v !== '') { $o .= ' ' . $a . '="' . $esc(mb_substr($v, 0, 200)) . '"'; }
            }
            return $o;
        };

        if ($kind === 'picture') {
            $out = '';
            $img = null;
            foreach ($el->childNodes as $c) {
                if (!$c instanceof \DOMElement) { continue; }
                $t = strtolower($c->tagName);
                if ($t === 'source') {
                    $set = self::safeSrcset((string) $attr($c, 'srcset'));
                    if ($set === '') { continue; }
                    $s = '<source srcset="' . $esc($set) . '"';
                    $type = (string) $attr($c, 'type');
                    if (preg_match('#^image/[a-z0-9.+-]{1,40}$#i', $type)) { $s .= ' type="' . $esc(strtolower($type)) . '"'; }
                    foreach (['media', 'sizes'] as $a) {
                        $v = (string) $attr($c, $a);
                        if ($v !== '' && preg_match('#^[A-Za-z0-9 ():,.\-+/%]{1,300}$#', $v)) { $s .= ' ' . $a . '="' . $esc($v) . '"'; }
                    }
                    $out .= $s . $dims($c) . '>';
                } elseif ($t === 'img' && $img === null) {
                    $img = $c;
                }
            }
            if ($img === null || ($src = self::safeUrl((string) $attr($img, 'src'))) === null) {
                return '';
            }
            $i = '<img src="' . $esc($src) . '" alt="' . $esc((string) ($attr($img, 'alt') ?? '')) . '"' . $dims($img) . $classes($img);
            $set = self::safeSrcset((string) $attr($img, 'srcset'));
            if ($set !== '') { $i .= ' srcset="' . $esc($set) . '"'; }
            $sizes = (string) $attr($img, 'sizes');
            if ($sizes !== '' && preg_match('#^[A-Za-z0-9 ():,.\-+/%]{1,300}$#', $sizes)) { $i .= ' sizes="' . $esc($sizes) . '"'; }
            foreach (['loading' => ['lazy', 'eager'], 'decoding' => ['async', 'sync', 'auto']] as $a => $okv) {
                $v = strtolower((string) $attr($img, $a));
                if (in_array($v, $okv, true)) { $i .= ' ' . $a . '="' . $v . '"'; }
            }
            return '<picture' . $classes($el) . '>' . $out . $i . '></picture>';
        }

        // video / audio: always with controls; autoplay only without sound; every source and caption URL checked
        $o = '<' . $kind;
        $src = self::safeUrl((string) $attr($el, 'src'));
        if ($src !== null) { $o .= ' src="' . $esc($src) . '"'; }
        if ($kind === 'video') {
            $poster = self::safeUrl((string) $attr($el, 'poster'));
            if ($poster !== null) { $o .= ' poster="' . $esc($poster) . '"'; }
            $o .= $dims($el);
        }
        $o .= ' controls';
        $preload = strtolower((string) $attr($el, 'preload'));
        $o .= ' preload="' . (in_array($preload, ['none', 'metadata', 'auto'], true) ? $preload : 'metadata') . '"';
        $muted = $el->hasAttribute('muted');
        foreach (['loop', 'muted'] as $flag) {
            if ($el->hasAttribute($flag)) { $o .= ' ' . $flag; }
        }
        if ($kind === 'video') {
            $o .= ' playsinline';                                      // phones play it in the page, not full screen
        }
        if ($muted && $el->hasAttribute('autoplay')) {
            $o .= ' autoplay';
        }
        $o .= $classes($el) . $title($el) . '>';
        $sources = 0;
        $fallback = '';
        foreach ($el->childNodes as $c) {
            if ($c instanceof \DOMText) { $fallback .= $c->textContent; continue; }
            if (!$c instanceof \DOMElement) { continue; }
            $t = strtolower($c->tagName);
            if ($t === 'source') {
                $u = self::safeUrl((string) $attr($c, 'src'));
                if ($u === null) { continue; }
                $s = '<source src="' . $esc($u) . '"';
                $type = (string) $attr($c, 'type');
                if (preg_match('#^(?:video|audio)/[a-z0-9.+-]{1,40}(?:\s*;\s*codecs\s*=\s*"?[A-Za-z0-9., +-]{1,80}"?)?$#i', $type)) { $s .= ' type="' . $esc($type) . '"'; }
                $media = (string) $attr($c, 'media');
                if ($media !== '' && preg_match('#^[A-Za-z0-9 ():,.\-+/%]{1,200}$#', $media)) { $s .= ' media="' . $esc($media) . '"'; }
                $o .= $s . '>';
                $sources++;
            } elseif ($t === 'track') {
                $u = self::safeUrl((string) $attr($c, 'src'));
                if ($u === null) { continue; }
                $k = strtolower((string) $attr($c, 'kind'));
                $s = '<track src="' . $esc($u) . '" kind="' . (in_array($k, ['subtitles', 'captions', 'descriptions', 'chapters', 'metadata'], true) ? $k : 'subtitles') . '"';
                $lang = (string) $attr($c, 'srclang');
                if (preg_match('/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/', $lang)) { $s .= ' srclang="' . $esc($lang) . '"'; }
                $label = trim((string) $attr($c, 'label'));
                if ($label !== '') { $s .= ' label="' . $esc(mb_substr($label, 0, 80)) . '"'; }
                if ($c->hasAttribute('default')) { $s .= ' default'; }
                $o .= $s . '>';
            } else {
                $fallback .= ' ' . $c->textContent;
            }
        }
        if ($src === null && $sources === 0) {
            return '';                                                 // nothing to play
        }
        $fallback = trim((string) preg_replace('/\s+/u', ' ', $fallback));
        return $o . ($fallback !== '' ? $esc(mb_substr($fallback, 0, 300)) : '') . '</' . $kind . '>';
    }

    /** A media URL: https or http, or a path on this site; null for anything else (javascript:, data:, //host …). */
    private static function safeUrl(string $u): ?string
    {
        $u = trim($u);
        if ($u === '' || strlen($u) > 2000 || preg_match('/[\s<>"\'\\\\\x00-\x1F\x7F]/', $u)) {
            return null;
        }
        if (preg_match('#^https?://#i', $u)) {
            return filter_var($u, FILTER_VALIDATE_URL) !== false ? $u : null;
        }
        return preg_match('#^/(?!/)#', $u) ? $u : null;                // root-relative only
    }

    /** srcset with every candidate's URL checked; '' when none is valid. */
    private static function safeSrcset(string $v): string
    {
        $out = [];
        foreach (preg_split('/,\s+|,(?=\s*(?:https?:\/\/|\/))/', trim($v)) ?: [] as $cand) {
            $parts = preg_split('/\s+/', trim($cand)) ?: [];
            $url = self::safeUrl((string) ($parts[0] ?? ''));
            $desc = (string) ($parts[1] ?? '');
            if ($url === null || count($parts) > 2 || ($desc !== '' && !preg_match('/^\d{1,5}(?:\.\d{1,3})?[wx]$/', $desc))) {
                continue;
            }
            $out[] = $url . ($desc !== '' ? ' ' . $desc : '');
            if (count($out) >= 12) { break; }
        }
        return implode(', ', $out);
    }

    /** img srcset after HTML Purifier (it only knows the attribute as text): each URL checked, else removed. */
    private static function cleanSrcset(string $html): string
    {
        if (stripos($html, 'srcset=') === false) {
            return $html;
        }
        return (string) preg_replace_callback('#\ssrcset="([^"]*)"#i', static function (array $m): string {
            $set = self::safeSrcset(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            return $set === '' ? '' : ' srcset="' . htmlspecialchars($set, ENT_QUOTES) . '"';
        }, $html);
    }

    // ------------------------------------------------------------------ display preparation (render only)

    /**
     * Cleaned HTML made ready for the page, without changing what is stored:
     *  - every table scrolls sideways in its own box (div.table-wrap, a named, keyboard-focusable region), so a
     *    wide table keeps readable columns and never widens the page;
     *  - code blocks can be scrolled with the keyboard;
     *  - images load lazily and decode off the main thread, and images from the media library get their size (no
     *    layout shift) and their responsive versions (srcset).
     */
    private static function prepare(string $html): string
    {
        if (stripos($html, '<table') !== false) {
            $html = (string) preg_replace_callback('#<table\b[^>]*>#i', static function (array $m): string {
                return '<div class="table-wrap" role="region" tabindex="0" aria-label="Table">' . $m[0];
            }, $html);
            $html = str_ireplace('</table>', '</table></div>', $html);
            // name each region after its table's caption (the first caption inside it)
            $html = (string) preg_replace_callback('#(<div class="table-wrap" role="region" tabindex="0" aria-label=")Table(">\s*<table\b[^>]*>\s*<caption\b[^>]*>)(.*?)</caption>#is', static function (array $m): string {
                $name = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($m[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                return $m[1] . ($name !== '' ? htmlspecialchars('Table: ' . mb_substr($name, 0, 120), ENT_QUOTES) : 'Table') . $m[2] . $m[3] . '</caption>';
            }, $html);
        }
        $html = (string) preg_replace('#<pre(?=[\s>])#i', '<pre tabindex="0"', $html);
        // <source srcset="… 300w"> without sizes would be shown as wide as the window: give it the slot, at most
        // the width of its largest copy
        $html = (string) preg_replace_callback('#<source\b(?![^>]*\ssizes=)[^>]*\ssrcset="([^"]*\d+w[^"]*)"[^>]*>#i', static function (array $m): string {
            preg_match_all('#\s(\d+)w\b#', ' ' . str_replace(',', ' ,', $m[1]), $ws);
            $max = $ws[1] !== [] ? max(array_map('intval', $ws[1])) : 0;
            $slot = $max > 0 && $max < 720 ? $max : 720;
            return (string) preg_replace('#\s*/?>$#', ' sizes="(max-width: ' . ($slot === 720 ? 760 : $slot) . 'px) 100vw, ' . $slot . 'px">', $m[0], 1);
        }, $html);
        // paragraphs an editor left empty take no space
        $html = (string) preg_replace('#<p>(?:\s|&nbsp;|\x{00A0}|<br\s*/?>)*</p>\s*#iu', '', $html);
        // photos in a gallery are shown at a column's width, not the text's
        if (stripos($html, 'class="gallery') !== false) {
            $out = '';
            $pos = 0;
            while (preg_match('#<figure class="gallery[ "]#i', $html, $gm, PREG_OFFSET_CAPTURE, $pos)) {
                $start = (int) $gm[0][1];
                $depth = 0;
                $end = null;
                if (preg_match_all('#<(/?)figure\b#i', $html, $fm, PREG_OFFSET_CAPTURE, $start)) {
                    foreach ($fm[1] as $k => $slash) {
                        $depth += $slash[0] === '' ? 1 : -1;
                        if ($depth === 0) { $end = (int) $fm[0][$k][1] + 9; break; }
                    }
                }
                if ($end === null) { break; }
                $out .= substr($html, $pos, $start - $pos) . self::prepareImages(substr($html, $start, $end - $start), '(max-width: 359px) 100vw, (max-width: 599px) 50vw, 260px', false);
                $pos = $end;
            }
            $html = $out . substr($html, $pos);
        }
        return str_replace(' data-rp', '', self::prepareImages($html, '(max-width: 760px) 100vw, 720px', true));
    }

    /**
     * Images: lazy loading (not for the first image near the top of the text, which may be in view at once),
     * asynchronous decoding, the file's size (no layout shift) and the responsive copies (srcset). A tag is prepared
     * once (data-rp marks it until prepare() ends).
     */
    private static function prepareImages(string $html, string $sizes, bool $eagerFirst): string
    {
        $first = $eagerFirst;
        return (string) preg_replace_callback('#<img\b[^>]*>#i', static function (array $m) use ($sizes, &$first): string {
            $tag = $m[0][0];
            $near = $first && $m[0][1] < 1200;
            $first = false;
            if (str_contains($tag, ' data-rp')) { return $tag; }
            $add = ' data-rp';
            if (!preg_match('#\sloading=#i', $tag)) { $add .= $near ? ' loading="eager"' : ' loading="lazy"'; }
            if (!preg_match('#\sdecoding=#i', $tag)) { $add .= ' decoding="async"'; }
            if (preg_match('~\ssrc="(/assets/uploads/[^"?#]+)"~i', $tag, $s)) {
                $path = html_entity_decode($s[1], ENT_QUOTES);
                if (!preg_match('#\swidth=#i', $tag) && !preg_match('#\sheight=#i', $tag) && !str_contains($path, '..')) {
                    $file = (defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__)) . $path;
                    $dim = is_file($file) ? @getimagesize($file) : false;
                    if (is_array($dim) && $dim[0] > 0 && $dim[1] > 0) { $add .= ' width="' . (int) $dim[0] . '" height="' . (int) $dim[1] . '"'; }
                }
                if (!preg_match('#\ssrcset=#i', $tag) && function_exists('img_srcset')) {
                    // an image narrower than the slot is shown at its own width: say so, or the browser would treat
                    // the copy as that wide and enlarge it
                    $w = preg_match('#\swidth="(\d+)"#i', $tag . $add, $wm) ? (int) $wm[1] : 0;
                    $slot = preg_match('#(\d+)px$#', $sizes, $sm) ? (int) $sm[1] : 0;
                    $add .= img_srcset($path, $w > 0 && $slot > 0 && $w < $slot ? '(max-width: ' . $w . 'px) 100vw, ' . $w . 'px' : $sizes);
                }
            }
            return (string) preg_replace('#\s*/?>$#', $add . '>', $tag, 1);
        }, $html, -1, $count, PREG_OFFSET_CAPTURE);
    }
}
