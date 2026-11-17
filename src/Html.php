<?php

declare(strict_types=1);

namespace App;

/**
 * Lightweight allow-list sanitiser for editor-supplied article HTML.
 *
 * Strips executable/dangerous tags and attributes so stored content cannot
 * inject scripts when rendered. Article authors are trusted admin users, so
 * this is defence-in-depth; for fully untrusted input use HTML Purifier.
 *
 * Embeds: video/audio render as iframes; social posts render as the platforms'
 * official embeds (Instagram/TikTok/X blockquote + their embed script, Facebook
 * iframe) so the real post shows on the live site. Trusted iframes/scripts are
 * extracted into placeholders, rebuilt from scratch with a safe attribute
 * allow-list, and restored after the generic pass.
 *
 * NOTE: Instagram & Facebook embeds only render on a public HTTPS host — on
 * localhost/HTTP the platforms refuse and show their own "post unavailable"
 * box. The visible fallback <a> inside each blockquote keeps it clickable.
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

    /**
     * @param string $altFallback when given, every <img> without a real alt text gets it
     *                            (the article title), so inline images never go out unlabelled.
     */
    public static function clean(string $html, string $altFallback = ''): string
    {
        $kept = [];

        // 0. Editor media embeds: <oembed url="…"> → provider markup
        //    (iframe / blockquote+script) so they render on the public site.
        $html = self::convertOembeds($html, $kept);

        // 1. Pull trusted iframes/scripts out into inert placeholders so the
        //    generic pass below cannot touch them.
        $html = self::extractEmbeds($html, $kept);

        // 2. Generic sanitisation (unchanged behaviour for everything else).
        $prev = null;
        // Loop until output stabilises — a single pass can re-expose overlapping patterns.
        while ($prev !== $html) {
            $prev = $html;

            // Remove dangerous element blocks (with their content).
            $html = preg_replace(
                '#<(script|style|iframe|object|embed|form|input|button|svg|math)\b[^>]*>.*?</\1>#is',
                '',
                $html
            ) ?? $html;

            // Remove standalone/self-closing dangerous tags.
            $html = preg_replace(
                '#<(script|style|iframe|object|embed|input|meta|link|base)\b[^>]*/?>#i',
                '',
                $html
            ) ?? $html;

            // Strip inline event handlers. The attribute boundary may be whitespace, /, " or '
            // (not just whitespace) — keep the boundary char, drop the handler+value.
            $html = preg_replace('#([\s/"\'])on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i', '$1', $html) ?? $html;

            // Neutralise javascript:/vbscript:/data: URLs in href/src — quoted OR unquoted.
            $html = preg_replace(
                '#\b(href|src)\s*=\s*("|\')?\s*(?:javascript|vbscript|data):[^\s"\'>]*("|\')?#i',
                '$1=$2#$3',
                $html
            ) ?? $html;
        }

        // 2b. Structural pass: parse the HTML and keep only safe tags, attributes, URL schemes and
        //     styles. Catches what regexes miss (entity-encoded "javascript&colon;", tabs inside the
        //     scheme, SVG/animate tricks, full-page overlay styles...).
        $html = self::sanitizeDom($html);

        // 3. Put the rebuilt embeds back; drop duplicate platform scripts.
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

        return $altFallback !== '' ? self::fillAlt($html, $altFallback) : $html;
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
                    return $tag;                                   // already has a real alt
                }
                $tag = (string) preg_replace('#\salt\s*=\s*(?:"[^"]*"|\'[^\']*\')#i', '', $tag, 1);   // empty alt: replace it
            } elseif (preg_match('#\salt\b#i', $tag)) {
                return $tag;                                       // unusual form: leave untouched
            }
            return (string) preg_replace('#\s*/?>$#', ' alt="' . $alt . '">', $tag, 1);
        }, $html) ?? $html;
    }

    /** Elements removed together with their content. */
    private const DROP_TAGS = ['script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'form',
        'input', 'button', 'select', 'textarea', 'svg', 'math', 'meta', 'link', 'base', 'template', 'noscript', 'animate', 'set'];

    /** CSS properties allowed in style="..." (image size/alignment and simple text styling). */
    private const STYLE_PROPS = ['width', 'max-width', 'height', 'text-align', 'float', 'vertical-align', 'color',
        'background-color', 'font-weight', 'font-style', 'text-decoration', 'margin', 'margin-left', 'margin-right',
        'margin-top', 'margin-bottom', 'padding', 'border', 'border-collapse', 'list-style-type'];

    private static function sanitizeDom(string $html): string
    {
        if (trim($html) === '' || !class_exists(\DOMDocument::class)) {
            return $html;
        }
        $doc  = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><div id="__clean_root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $root = $doc->getElementById('__clean_root');
        if ($root === null) {
            return $html;
        }
        $xp = new \DOMXPath($doc);
        foreach (iterator_to_array($xp->query('.//*', $root)) as $el) {
            /** @var \DOMElement $el */
            if (!$el->parentNode) {
                continue;
            }
            if (in_array(strtolower($el->nodeName), self::DROP_TAGS, true)) {
                $el->parentNode->removeChild($el);
                continue;
            }
            foreach (iterator_to_array($el->attributes) as $attr) {
                $name = strtolower($attr->nodeName);
                $val  = (string) $attr->nodeValue;   // entities already decoded by the parser
                if (str_starts_with($name, 'on') || (str_contains($name, ':') && $name !== 'xml:lang')
                    || in_array($name, ['formaction', 'action', 'srcdoc', 'background', 'dynsrc', 'lowsrc'], true)) {
                    $el->removeAttribute($attr->nodeName);
                } elseif (in_array($name, ['href', 'src', 'poster', 'cite', 'data-src'], true) && !self::safeUrl($val)) {
                    $el->removeAttribute($attr->nodeName);
                } elseif ($name === 'srcset') {
                    foreach (explode(',', $val) as $part) {
                        if (!self::safeUrl(explode(' ', trim($part))[0])) {
                            $el->removeAttribute('srcset');
                            break;
                        }
                    }
                } elseif ($name === 'style') {
                    $css = self::safeStyle($val);
                    $css === '' ? $el->removeAttribute('style') : $el->setAttribute('style', $css);
                }
            }
        }
        $out = '';
        foreach (iterator_to_array($root->childNodes) as $child) {
            $out .= $doc->saveHTML($child);
        }
        return $out;
    }

    /** Relative URLs, #anchors and http(s)/mailto/tel only - after removing control chars and spaces. */
    private static function safeUrl(string $url): bool
    {
        $u = strtolower((string) preg_replace('/[\x00-\x20\x7f]+/', '', html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($u === '' || in_array($u[0], ['/', '#', '?', '.'], true)) {
            return true;
        }
        if (preg_match('/^([a-z][a-z0-9+.-]*):/', $u, $m)) {
            return in_array($m[1], ['http', 'https', 'mailto', 'tel'], true);
        }
        return true;   // no scheme -> relative path
    }

    /** Keep only allow-listed CSS properties with plain values (no url(), expression(), etc.). */
    private static function safeStyle(string $css): string
    {
        $keep = [];
        foreach (explode(';', $css) as $decl) {
            if (!str_contains($decl, ':')) {
                continue;
            }
            [$prop, $value] = array_map('trim', explode(':', $decl, 2));
            $prop = strtolower($prop);
            if (in_array($prop, self::STYLE_PROPS, true) && $value !== ''
                && !preg_match('/url\s*\(|expression|javascript|behavio|@import|[<>\\\\]/i', $value)) {
                $keep[] = $prop . ':' . $value;
            }
        }
        return implode(';', $keep);
    }

    /** Stash trusted HTML behind an inert placeholder; returns the placeholder token. */
    private static function keep(array &$kept, string $safe): string
    {
        // Count-based index keeps keys unique across every caller sharing $kept.
        $key = '[[KEEPEMBED' . count($kept) . ']]';   // plain text, survives the DOM pass
        $kept[$key] = $safe;
        return $key;
    }

    /**
     * Convert the editor's MediaEmbed output — <figure class="media"><oembed url="…">
     * — into real, renderable provider markup.
     */
    private static function convertOembeds(string $html, array &$kept): string
    {
        return preg_replace_callback(
            '#(?:<figure[^>]*\bclass\s*=\s*"[^"]*\bmedia\b[^"]*"[^>]*>\s*)?<oembed[^>]*\burl\s*=\s*"([^"]+)"[^>]*>(?:\s*</oembed>)?(?:\s*</figure>)?#i',
            static function (array $m): string {
                return self::buildEmbed(html_entity_decode($m[1], ENT_QUOTES));
            },
            $html
        ) ?? $html;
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
    private static function extractEmbeds(string $html, array &$kept): string
    {
        // Trusted-provider iframes → rebuilt with an attribute allow-list.
        $html = preg_replace_callback(
            '#<iframe\b[^>]*>(?:\s*</iframe>)?#i',
            static function (array $m) use (&$kept): string {
                $safe = self::rebuildIframe($m[0]);
                return $safe === null ? $m[0] : self::keep($kept, $safe); // untrusted → sanitiser strips
            },
            $html
        ) ?? $html;

        // Official platform embed scripts (Twitter/X, Instagram, TikTok, …).
        $html = preg_replace_callback(
            '#<script\b[^>]*\bsrc\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)[^>]*>\s*</script>#i',
            static function (array $m) use (&$kept): string {
                $src  = trim($m[1], "\"' \t");
                $bare = strtolower((string) preg_replace('#^(https?:)?//#i', '', $src));
                if (!in_array($bare, self::EMBED_SCRIPTS, true)) {
                    return $m[0]; // not an allow-listed embed script — sanitiser strips it
                }
                return self::keep($kept, '<script async src="https://' . htmlspecialchars($bare, ENT_QUOTES) . '"></script>');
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
