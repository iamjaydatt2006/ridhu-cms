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
 * clean()      is used on render (and in previews): oEmbed URLs become provider markup.
 * forStorage() is used before saving: oEmbed stays as <oembed> so the visual editor
 *              can load it again, and the result is still fully sanitised.
 *
 * NOTE: Instagram & Facebook embeds only render on a public HTTPS host.
 */
final class Html
{
    /** iframe src hosts allowed to embed (exact host or any subdomain). */
    private const IFRAME_HOSTS = [
        'youtube.com', 'youtube-nocookie.com', 'youtu.be',
        'player.vimeo.com', 'dailymotion.com',
        'twitter.com', 'x.com', 'platform.twitter.com',
        'instagram.com', 'facebook.com',
        'open.spotify.com', 'google.com', 'bing.com',
        'tiktok.com', 'redditmedia.com',
    ];

    /** Exact script URLs (scheme-less) the social platforms require for their embeds. */
    private const EMBED_SCRIPTS = [
        'platform.twitter.com/widgets.js',
        'www.instagram.com/embed.js',
        'www.tiktok.com/embed.js',
        'embed.redditmedia.com/widgets/platform.js',
        'connect.facebook.net/en_US/sdk.js',
        'telegram.org/js/telegram-widget.js',
    ];

    /** Elements article HTML may contain (everything else is removed, text kept). */
    public const ALLOWED_ELEMENTS = ['p', 'br', 'h2', 'h3', 'h4', 'h5', 'h6', 'strong', 'b', 'em', 'i', 'u', 's',
        'ul', 'ol', 'li', 'blockquote', 'figure', 'figcaption', 'img', 'a', 'table', 'thead', 'tbody', 'tfoot',
        'tr', 'th', 'td', 'caption', 'hr', 'pre', 'code', 'sub', 'sup', 'div', 'span'];

    /** Attributes allowed (element.attribute, * = any allowed element). */
    public const ALLOWED_ATTRIBUTES = ['*.class', '*.id', '*.title', '*.style',
        'a.href', 'a.target', 'a.rel', 'img.src', 'img.alt', 'img.width', 'img.height', 'img.loading', 'img.decoding',
        'td.colspan', 'td.rowspan', 'th.colspan', 'th.rowspan', 'th.scope'];

    /** style="" is reduced to these properties only (editor alignment and image size). */
    public const ALLOWED_CSS = ['text-align', 'width', 'height'];

    /** Bump when the allow-list changes so cached Purifier definitions are rebuilt. */
    private const DEFINITION_REV = 3;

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

        // 1. Trusted iframes / platform scripts → rebuilt markup behind placeholders.
        $html = self::extractEmbeds($html, $kept, $token);

        // 2. HTML Purifier with the article allow-list. h1 is reserved for the page headline.
        $html = (string) preg_replace(['#<h1(\s|>)#i', '#</h1>#i'], ['<h2$1', '</h2>'], $html);
        $html = self::purifier()->purify($html);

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
        return $html;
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
        $c->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true, 'tel' => true]);
        $c->set('Attr.AllowedFrameTargets', ['_blank']);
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
            // HTML5 elements and image attributes HTML Purifier does not know by default.
            $def->addElement('figure', 'Block', 'Optional: (figcaption, Flow) | (Flow, figcaption) | Flow', 'Common');
            $def->addElement('figcaption', 'Inline', 'Flow', 'Common');
            $def->addAttribute('img', 'loading', 'Enum#lazy,eager');
            $def->addAttribute('img', 'decoding', 'Enum#async,sync,auto');
        }
        return self::$purifier = new \HTMLPurifier($c);
    }

    /** Gives every <img> that has no (or an empty) alt attribute the fallback text. */
    private static function fillAlt(string $html, string $fallback): string
    {
        $alt = htmlspecialchars(trim((string) preg_replace('/\s+/u', ' ', strip_tags($fallback))), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        if ($alt === '') {
            return $html;
        }
        return preg_replace_callback('#<img\b[^>]*>#i', static function (array $m) use ($alt): string {
            $tag = $m[0];
            if (preg_match('#\salt\s*=\s*(?:"([^"]*)"|\'([^\']*)\')#i', $tag, $a)) {
                if (trim(($a[1] ?? '') . ($a[2] ?? '')) !== '') {
                    return $tag;
                }
                $tag = (string) preg_replace('#\salt\s*=\s*(?:"[^"]*"|\'[^\']*\')#i', '', $tag, 1);
            } elseif (preg_match('#\salt\b#i', $tag)) {
                return $tag;
            }
            return (string) preg_replace('#\s*/?>$#', ' alt="' . $alt . '">', $tag, 1);
        }, $html) ?? $html;
    }

    /** Stash trusted HTML behind an inert placeholder; returns the placeholder token. */
    private static function keep(array &$kept, string $safe, string $token): string
    {
        // Random per-call token + index: unique, and cannot be typed into content in advance.
        $key = 'KEEPEMBED' . $token . 'X' . count($kept) . 'Z';   // plain text, survives Purifier
        $kept[$key] = $safe;
        return $key;
    }

    /**
     * Convert the editor's MediaEmbed output — <figure class="media"><oembed url="…">
     * — into real, renderable provider markup.
     */
    private const OEMBED_RE = '#(?:<figure[^>]*\bclass\s*=\s*"[^"]*\bmedia\b[^"]*"[^>]*>\s*)?<oembed[^>]*\burl\s*=\s*"([^"]+)"[^>]*>(?:\s*</oembed>)?(?:\s*</figure>)?#i';

    private static function convertOembeds(string $html, array &$kept, string $token): string
    {
        return preg_replace_callback(self::OEMBED_RE, static function (array $m) use (&$kept, $token): string {
            $embed = self::buildEmbed(html_entity_decode($m[1], ENT_QUOTES));
            // Provider markup is generated here, but its iframes still get the strict rebuild (lazy, referrer policy).
            $embed = (string) preg_replace_callback('#<iframe\b[^>]*>(?:\s*</iframe>)?#i', static fn (array $f): string => self::rebuildIframe($f[0]) ?? '', $embed);
            return $embed === '' ? '' : self::keep($kept, $embed, $token);
        }, $html) ?? $html;
    }

    /** Storage mode: keep <oembed> for the editor, rebuilt with only a validated http(s) url. */
    private static function keepOembeds(string $html, array &$kept, string $token): string
    {
        return preg_replace_callback(self::OEMBED_RE, static function (array $m) use (&$kept, $token): string {
            $url = html_entity_decode($m[1], ENT_QUOTES);
            if (!preg_match('#^https?://[^\s<>"]+$#i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
                return '';
            }
            return self::keep($kept, '<figure class="media"><oembed url="' . htmlspecialchars($url, ENT_QUOTES) . '"></oembed></figure>', $token);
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
        if (preg_match('#(?:youtube(?:-nocookie)?\.com/(?:watch\?[^"]*?v=|embed/|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{6,20})#i', $url, $m)) {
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

        $attrs = 'src="' . htmlspecialchars($src, ENT_QUOTES) . '"';
        foreach (['width', 'height', 'title', 'allow', 'frameborder', 'scrolling'] as $a) {
            if (preg_match('#\b' . $a . '\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i', $tag, $am)) {
                $attrs .= ' ' . $a . '="' . htmlspecialchars(trim($am[1], "\"' \t"), ENT_QUOTES) . '"';
            }
        }
        if (preg_match('#\ballowfullscreen\b#i', $tag)) {
            $attrs .= ' allowfullscreen';
        }

        return '<iframe ' . $attrs . ' loading="lazy" referrerpolicy="strict-origin-when-cross-origin"></iframe>';
    }
}
