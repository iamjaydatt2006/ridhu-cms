<?php

declare(strict_types=1);

namespace App\ArticleKit;

use App\Database;
use App\LiveView;

/**
 * HTML of the article experience components (used by article.php; assets/js/article.js adds the interactive parts).
 * Every component renders only from data the newsroom entered: nothing is invented or looked up elsewhere.
 */
final class View
{
    /** Shortcode editors place in the story: [read-also id="123" title="…" label="…" thumb="no"] */
    public const READ_ALSO_RE = '#<p>\s*\[read-also\s+([^\]]{1,600})\]\s*</p>#iu';

    /** Words and minutes of the story text only (no Read Also cards, ads, captions of embeds or markup). */
    public static function readingStats(string $html): array
    {
        $txt = (string) preg_replace(self::READ_ALSO_RE, ' ', $html);
        $txt = (string) preg_replace('#<(script|style|figcaption|template)\b.*?</\1>#is', ' ', $txt);
        $words = text_word_count(html_entity_decode(strip_tags($txt), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return ['words' => $words, 'minutes' => max(1, (int) ceil($words / Config::WPM))];
    }

    /** <time> with relative text for the first day (exact time in datetime and title). */
    public static function time(?string $dt, string $format = 'M j, Y, g:i A T', bool $relative = true): string
    {
        $ts = $dt ? (int) strtotime($dt) : 0;
        if ($ts <= 0) {
            return '';
        }
        $abs = date($format, $ts);
        $txt = $relative && time() - $ts < LiveView::RELATIVE_FOR ? LiveView::ago($ts) : $abs;
        return '<time datetime="' . e(date('c', $ts)) . '"' . ($relative ? ' class="ak-rel" data-ts="' . $ts . '" data-abs="' . e($abs) . '" title="' . e($abs) . '"' : '') . '>' . e($txt) . '</time>';
    }

    public static function takeaways(array $items): string
    {
        if ($items === []) {
            return '';
        }
        $li = '';
        foreach (array_slice($items, 0, Extras::MAX_TAKEAWAYS) as $t) {
            $li .= '<li>' . e($t) . '</li>';
        }
        return '<section class="ak-take" aria-labelledby="ak-take-h"><h2 class="ak-take-h" id="ak-take-h">Key takeaways</h2><ul>' . $li . '</ul></section>';
    }

    /** Text size buttons and the audio player, in one compact bar. */
    public static function tools(bool $font, bool $audio, string $audioUrl): string
    {
        if (!$font && !$audio) {
            return '';
        }
        $h = '<div class="ak-tools" role="group" aria-label="Reading tools">';
        if ($audio) {
            $src = trim($audioUrl);
            if ($src !== '') {
                $abs = preg_match('#^https://#i', $src) ? $src : base_url(ltrim($src, '/'));
                $h .= '<div class="ak-audio ak-audio-rec"><span class="ak-audio-l">' . icon('play') . 'Listen to this story</span>'
                    . '<audio controls preload="none" src="' . e($abs) . '">Your browser cannot play audio.</audio></div>';
            } else {
                // its space is kept from the start (no layout shift); article.js shows it when the browser can speak.
                // One player per page: Listen opens the controls; the status line names the state and the part being read.
                $h .= '<div class="ak-audio ak-wait" data-speech>'
                    . '<button type="button" class="ak-btn ak-listen" aria-expanded="false" aria-controls="ak-audio-ctl">' . icon('headphones') . '<span class="ak-listen-t">Listen to this story</span></button>'
                    . '<p class="ak-unsup" hidden>Listening is not available in this browser.</p>'
                    . '<div class="ak-audio-ctl" id="ak-audio-ctl" role="group" aria-label="Story audio" hidden>'
                    . '<span class="ak-audio-btns">'
                    . '<button type="button" class="ak-btn ak-play" data-a="toggle" aria-label="Pause reading"><span class="ak-i-pause">' . icon('pause') . '</span><span class="ak-i-play">' . icon('play') . '</span><span class="ak-play-t">Pause</span></button>'
                    . '<button type="button" class="ak-btn" data-a="stop" aria-label="Stop reading">' . icon('stop') . '<span>Stop</span></button>'
                    . '</span>'
                    . '<span class="ak-speed" role="group" aria-label="Reading speed">'
                    . implode('', array_map(static fn (string $r): string => '<button type="button" class="ak-btn" data-rate="' . $r . '" aria-pressed="' . ($r === '1' ? 'true' : 'false') . '" aria-label="Speed ' . $r . ' times">' . $r . '×</button>', ['0.75', '1', '1.25', '1.5', '2']))
                    . '</span>'
                    . '<label class="ak-voice" hidden><span class="ak-voice-l">Voice</span><select class="ak-voice-s" aria-label="Voice for reading aloud"></select></label>'
                    . '<span class="ak-prog" aria-hidden="true"><span></span></span>'
                    . '<span class="ak-audio-s" role="status" aria-live="polite"></span>'
                    . '<span class="ak-note">Read by a voice installed on your device, not a recorded narration.</span>'
                    . '</div></div>';
            }
        }
        if ($font) {
            $h .= '<div class="ak-font" role="group" aria-label="Text size">'
                . '<button type="button" class="ak-btn" data-font="-1" aria-label="A− smaller text">A−</button>'
                . '<button type="button" class="ak-btn" data-font="1" aria-label="A+ larger text">A+</button>'
                . '<button type="button" class="ak-btn" data-font="0" aria-label="Reset text size">Reset</button></div>';
        }
        return $h . '</div>';
    }

    /**
     * The story's source line (articles.source, written by the editor). Several sources may be separated by
     * "/", ",", ";", "|" or new lines; web addresses become links (the address shortened for display, the full
     * address in the link), everything else stays text. Nothing is guessed or added.
     */
    public static function source(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        $items = [];
        // addresses first, so their own slashes are never treated as separators
        $parts = preg_split('~(https?://[^\s,;|<>"]+)~i', $raw, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($parts as $p) {
            if (preg_match('~^https?://~i', $p)) {
                $url = safe_http_url(rtrim($p, '.)'));
                if ($url !== '') {
                    $show = (string) preg_replace('~^https?://(www\.)?~i', '', $url);
                    $show = mb_strlen($show) > 48 ? mb_substr($show, 0, 46) . '…' : rtrim($show, '/');
                    $items[] = '<a class="art-source-i" href="' . e($url) . '" target="_blank" rel="nofollow noopener noreferrer">' . e($show) . '<span class="sr-only"> (opens in a new tab)</span></a>';
                }
                continue;
            }
            foreach (preg_split('~\s*(?:[,;|\n]|\s/\s|(?<=[^\s/])/(?=[^\s/]))\s*~u', $p) ?: [] as $t) {
                $t = trim($t, " \t\r\n-–—:");
                if ($t !== '') {
                    $items[] = '<span class="art-source-i">' . e($t) . '</span>';
                }
            }
        }
        if ($items === []) {
            return '';
        }
        return '<p class="art-source"><span class="art-source-l">Source' . (count($items) > 1 ? 's' : '') . '</span>'
            . '<span class="art-source-v">' . implode('<span class="art-source-sep">, </span>', $items) . '</span></p>';
    }

    /** Corrections & updates log (visible entries, oldest first). */
    public static function corrections(array $rows, bool $relative): string
    {
        if ($rows === []) {
            return '';
        }
        $li = '';
        foreach ($rows as $c) {
            $kind = (string) $c['kind'];
            $li .= '<li class="ak-cor ak-cor-' . e($kind) . '"><p class="ak-cor-m"><span class="ak-cor-k">' . e(Extras::KINDS[$kind] ?? ucfirst($kind)) . '</span> '
                . self::time((string) $c['occurred_at'], 'j M Y, g:i A T', $relative)
                . (!empty($c['editor_name']) ? ' <span class="ak-cor-by">· ' . e((string) $c['editor_name']) . '</span>' : '') . '</p>'
                . '<p class="ak-cor-t">' . e((string) $c['title']) . '</p>'
                . (trim((string) ($c['body'] ?? '')) !== '' ? '<p class="ak-cor-b">' . nl2br(e((string) $c['body'])) . '</p>' : '') . '</li>';
        }
        return '<section class="ak-cors" id="corrections" aria-labelledby="ak-cors-h"><h2 class="ak-cors-h" id="ak-cors-h">Corrections and updates</h2>'
            . '<ol>' . $li . '</ol></section>';
    }

    /** Author box from the People & Reporters record (only fields that were filled in). */
    /** One box per publicly credited author (App\Collab\Credits::publicFor), in byline order. */
    public static function authorBoxes(array $article): string
    {
        $credits = isset($article['credits']) && is_array($article['credits']) ? $article['credits'] : null;
        if ($credits === null) {
            return self::authorBox($article);
        }
        $out = '';
        foreach (array_values($credits) as $i => $c) {
            $out .= self::authorBox(\App\Collab\Credits::asAuthor($c), $i);
        }
        return $out;
    }

    public static function authorBox(array $a, int $n = 0): string
    {
        $hid = 'ak-author-h' . ($n > 0 ? '-' . $n : '');
        $name = trim((string) ($a['author_name'] ?? ''));
        if ($name === '') {
            return '';
        }
        $url = !empty($a['author_username']) ? author_url((string) $a['author_username']) : '';
        $av = avatar_url((string) ($a['author_avatar'] ?? ''));
        $img = $av !== '' ? '<img src="' . e($av) . '" alt="' . e($name) . '" width="72" height="72" loading="lazy" decoding="async">' : '<span aria-hidden="true">' . e(mb_strtoupper(mb_substr($name, 0, 1))) . '</span>';
        $role = trim((string) ($a['author_designation'] ?? ''));
        $bio = trim((string) ($a['author_bio'] ?? ''));
        $exp = array_values(array_filter(array_map('trim', explode(',', (string) ($a['author_expertise'] ?? '')))));
        $social = [];
        foreach (['author_twitter' => ['x', 'X'], 'author_fb' => ['facebook', 'Facebook'], 'author_linkedin' => ['linkedin', 'LinkedIn'], 'author_instagram' => ['instagram', 'Instagram'], 'author_youtube' => ['youtube', 'YouTube'], 'author_website' => ['globe', 'Website']] as $k => [$ic, $label]) {
            $u = safe_http_url((string) ($a[$k] ?? ''));
            if ($u !== '') {
                $social[] = '<a href="' . e($u) . '" target="_blank" rel="noopener me" aria-label="' . e($name . ' on ' . $label) . ' (opens in a new tab)" title="' . e($label) . '">' . icon($ic) . '</a>';
            }
        }
        // two parts so the layout can change: header (avatar, label, name, role) and body (bio, topics, links)
        return '<section class="ak-author" aria-labelledby="' . $hid . '">'
            . ($url !== '' ? '<a class="ak-author-av" href="' . e($url) . '" tabindex="-1" aria-hidden="true">' . $img . '</a>' : '<div class="ak-author-av" aria-hidden="true">' . $img . '</div>')
            . '<div class="ak-author-hd"><p class="ak-author-k">About the author</p>'
            . '<h2 class="ak-author-n" id="' . $hid . '">' . ($url !== '' ? '<a href="' . e($url) . '" rel="author">' . e($name) . '</a>' : e($name)) . '</h2>'
            . ($role !== '' ? '<p class="ak-author-r">' . e($role) . '</p>' : '') . '</div>'
            . '<div class="ak-author-bd">'
            . ($bio !== '' ? '<p class="ak-author-b">' . e(excerpt($bio, 40)) . '</p>' : '')
            . ($exp !== [] ? '<p class="ak-author-e"><span>Covers:</span> ' . e(implode(', ', array_slice($exp, 0, 6))) . '</p>' : '')
            . ($social !== [] || $url !== '' ? '<div class="ak-author-l">' . ($social !== [] ? '<span class="ak-author-s">' . implode('', $social) . '</span>' : '')
                . ($url !== '' ? '<a class="ak-author-more" href="' . e($url) . '">All stories by ' . e($name) . '&nbsp;' . icon('arrow-right') . '</a>' : '') . '</div>' : '')
            . '</div></section>';
    }

    /** WhatsApp / Telegram channel invitation (official links only). */
    public static function channel(): string
    {
        $links = Config::channelLinks();
        if ($links === []) {
            return '';
        }
        $b = '';
        foreach ($links as $k => $l) {
            $b .= '<a class="ak-ch-btn ak-ch-' . $k . '" href="' . e($l['url']) . '" target="_blank" rel="noopener">' . icon($k) . e($l['label']) . '<span class="sr-only"> (opens in a new tab)</span></a>';
        }
        return '<aside class="ak-channel" aria-labelledby="ak-ch-h"><div class="ak-ch-tx"><h2 class="ak-ch-h" id="ak-ch-h">' . e(Config::option('ax_channel_title')) . '</h2>'
            . '<p>' . e(Config::option('ax_channel_text')) . '</p></div><div class="ak-ch-a">' . $b . '</div></aside>';
    }

    /**
     * The story body: Read Also shortcodes become cards (published stories only; others disappear), and with
     * click-to-load on, video iframes and social posts wait for a click.
     */
    public static function body(string $html, bool $readAlso, bool $facade, int $selfId): string
    {
        $html = (string) preg_replace_callback(self::READ_ALSO_RE, static fn (array $m): string => $readAlso ? self::readAlso(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), $selfId) : '', $html);
        return $facade ? self::facades($html) : $html;
    }

    /** One Read Also card from the shortcode attributes. */
    public static function readAlso(string $attrs, int $selfId): string
    {
        preg_match_all('/(\w+)\s*=\s*"([^"]*)"/u', $attrs, $m, PREG_SET_ORDER);
        $at = [];
        foreach ($m as $x) { $at[strtolower($x[1])] = trim($x[2]); }
        $id = (int) ($at['id'] ?? 0);
        if ($id <= 0 || $id === $selfId) {
            return '';
        }
        $a = Database::selectOne(
            "SELECT a.id, a.title, a.slug, a.featured_image, c.name AS category_name FROM articles a LEFT JOIN categories c ON c.id = a.category_id
              WHERE a.id = :i AND a.status = 'published' AND a.published_at <= NOW()",
            [':i' => $id]
        );
        if ($a === null) {
            return '';                                          // unpublished, deleted or never existed: no broken card
        }
        $title = mb_substr(trim(strip_tags($at['title'] ?? '')), 0, 160) ?: (string) $a['title'];
        $label = mb_substr(trim(strip_tags($at['label'] ?? '')), 0, 40) ?: (string) ($a['category_name'] ?? '');
        $thumb = strtolower($at['thumb'] ?? 'yes') !== 'no' && trim((string) $a['featured_image']) !== '';
        $url = article_url((string) $a['slug']);
        return '<aside class="ak-ra" aria-label="Read also"><a class="ak-ra-a" href="' . e($url) . '">'
            . ($thumb ? '<span class="ak-ra-img"><img src="' . e(article_image($a, '320/180')) . '"' . img_srcset($a, '160px') . ' alt="' . e(card_image_alt($a)) . '" width="160" height="90" loading="lazy" decoding="async"></span>' : '')
            . '<span class="ak-ra-tx"><span class="ak-ra-k">Read also' . ($label !== '' ? ' · ' . e($label) : '') . '</span><span class="ak-ra-t">' . e($title) . '</span></span></a></aside>';
    }

    /** Video iframes and social posts in the story become click-to-load placeholders (no third-party request first). */
    public static function facades(string $html): string
    {
        // videos: the iframe waits in an inert <template>; YouTube shows its thumbnail, others a neutral box
        $html = (string) preg_replace_callback('#<iframe\b[^>]*\bsrc="(https://(?:www\.)?(youtube(?:-nocookie)?\.com|player\.vimeo\.com|(?:geo\.)?dailymotion\.com)/[^"]+)"[^>]*>\s*</iframe>#i', static function (array $m): string {
            $tag = $m[0];
            $w = preg_match('/\bwidth="(\d{2,4})"/', $tag, $wm) ? (int) $wm[1] : 16;
            $hgt = preg_match('/\bheight="(\d{2,4})"/', $tag, $hm) ? (int) $hm[1] : 9;
            $title = preg_match('/\btitle="([^"]*)"/', $tag, $tm) ? html_entity_decode($tm[1], ENT_QUOTES) : 'Video';
            $host = strtolower($m[2]);
            $prov = str_contains($host, 'youtube') ? 'YouTube' : (str_contains($host, 'vimeo') ? 'Vimeo' : 'Dailymotion');
            $thumb = '';
            if ($prov === 'YouTube' && preg_match('#/embed/([A-Za-z0-9_-]{6,20})#', $m[1], $id)) {
                $thumb = '<img src="https://i.ytimg.com/vi/' . $id[1] . '/hqdefault.jpg" alt="' . e($title) . '" width="480" height="360" loading="lazy" decoding="async">';
                // play at once after the click, without cookies until then
                $tag = str_replace($m[1], 'https://www.youtube-nocookie.com/embed/' . $id[1] . '?autoplay=1', $tag);
            }
            if (!preg_match('/\ballow="[^"]*autoplay/', $tag)) {
                $tag = (string) preg_replace('/<iframe\b/', '<iframe allow="autoplay; encrypted-media; picture-in-picture; fullscreen"', $tag, 1);
            }
            return '<div class="ak-facade" style="aspect-ratio:' . $w . ' / ' . $hgt . '">' . $thumb
                . '<button type="button" class="ak-facade-btn" data-facade>' . icon('play') . '<span>Play video<span class="sr-only">: ' . e($title) . '</span> <small>' . $prov . '</small></span></button>'
                . '<template>' . $tag . '</template></div>';
        }, $html);
        // social posts: the quote with its link stays; the platform script loads on request
        return (string) preg_replace_callback('#(<blockquote class="(twitter-tweet|instagram-media|tiktok-embed)"[^>]*>.*?</blockquote>)\s*<script async src="(https://(?:platform\.twitter\.com/widgets\.js|www\.instagram\.com/embed\.js|www\.tiktok\.com/embed\.js))"></script>#is', static function (array $m): string {
            $name = ['twitter-tweet' => 'X', 'instagram-media' => 'Instagram', 'tiktok-embed' => 'TikTok'][$m[2]];
            return $m[1] . '<button type="button" class="ak-social-btn" data-embed-script="' . e($m[3]) . '">' . icon('play') . 'Show the post from ' . $name . '<span class="sr-only"> (loads content from ' . $name . ')</span></button>';
        }, $html);
    }
}
