<?php

declare(strict_types=1);

namespace App;

/** HTML for live-blog updates. The page, the refresh endpoint and the admin preview use the same markup. */
final class LiveView
{
    public static function time(?string $dt): string
    {
        $ts = $dt ? (int) strtotime($dt) : 0;
        return $ts ? date('g:i A', $ts) . ' ' . date('T', $ts) : '';
    }

    /** Within a day the time is relative; older updates show the full date. assets/js/live.js uses the same rules. */
    public const RELATIVE_FOR = 86400;

    /** "Just now", "5 minutes ago", "3 hours ago", or "20 November 2026, 10:30 AM" (site timezone). */
    public static function ago(int $ts, ?int $now = null): string
    {
        $d = ($now ?? time()) - $ts;
        if ($d < 60) {
            return 'Just now';
        }
        if ($d < 3600) {
            $m = intdiv($d, 60);
            return $m . ($m === 1 ? ' minute ago' : ' minutes ago');
        }
        if ($d < self::RELATIVE_FOR) {
            $h = intdiv($d, 3600);
            return $h . ($h === 1 ? ' hour ago' : ' hours ago');
        }
        return date('j F Y, g:i A', $ts);
    }

    /** @param array<string,mixed> $u one live_updates row (with author_name) */
    public static function update(array $u, bool $preview = false): string
    {
        $id   = (int) ($u['id'] ?? 0);
        $type = (string) ($u['type'] ?? 'latest');
        $ts   = !empty($u['published_at']) ? (int) strtotime((string) $u['published_at']) : time();
        $mod  = !empty($u['modified_at']) ? (int) strtotime((string) $u['modified_at']) : 0;
        $cls  = 'lb-up lb-t-' . preg_replace('/[^a-z]/', '', $type) . (!empty($u['is_important']) ? ' is-important' : '') . (!empty($u['is_pinned']) ? ' is-pinned' : '');
        $sort = (int) ($u['sort_key'] ?? 0) ?: $ts * 1000;
        $old  = time() - $ts >= self::RELATIVE_FOR;
        $h  = '<article class="' . $cls . '" id="update-' . $id . '" data-id="' . $id . '" data-ts="' . $ts . '" data-sort="' . $sort . '" data-rev="' . (int) ($u['rev'] ?? 0) . '"'
            . ($id > 0 ? ' aria-labelledby="update-' . $id . '-t"' : '') . '>';
        $h .= '<header class="lb-up-head">';
        $h .= '<a class="lb-up-time" href="#update-' . $id . '" id="update-' . $id . '-t"><time class="lb-ago" datetime="' . e(date('c', $ts)) . '" data-ts="' . $ts . '">' . e(self::ago($ts)) . '</time>'
            . '<span class="visually-hidden">, ' . e(date('j F Y, g:i A T', $ts)) . '</span></a>';
        $h .= '<span class="lb-clock"' . ($old ? ' hidden' : '') . ' aria-hidden="true">' . e(date('g:i A', $ts)) . ' <span class="lb-tz">' . e(date('T', $ts)) . '</span></span>';
        if (!empty($u['is_pinned'])) {
            $h .= '<span class="lb-tag lb-tag-pin">' . icon('thumbtack') . 'Pinned</span>';
        }
        if ($type !== 'latest') {
            $h .= '<span class="lb-tag lb-tag-' . e($type) . '">' . ($type === 'breaking' ? icon('bolt') : '') . e(LiveBlogs::TYPES[$type] ?? ucfirst($type)) . '</span>';
        }
        $h .= '</header>';
        if (trim((string) ($u['heading'] ?? '')) !== '') {
            $h .= '<h3 class="lb-up-title">' . e((string) $u['heading']) . '</h3>';
        }
        $img = trim((string) ($u['image'] ?? ''));
        if ($img !== '') {
            $src = preg_match('#^https?://#i', $img) ? $img : base_url(ltrim($img, '/'));
            $cap = trim((string) ($u['image_caption'] ?? ''));
            // the editor's alt text, else the caption, else the update's heading, else its first words
            $alt = trim((string) ($u['image_alt'] ?? '')) ?: $cap ?: trim((string) ($u['heading'] ?? ''))
                ?: mb_strimwidth(trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) ($u['body'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'))), 0, 120, '…');
            $h .= '<figure class="lb-fig"><img src="' . e($src) . '" alt="' . e($alt) . '" loading="lazy" decoding="async">';
            $cr  = trim((string) ($u['image_credit'] ?? ''));
            if ($cap !== '' || $cr !== '') {
                $h .= '<figcaption>' . e($cap) . ($cr !== '' ? ' <span class="lb-credit">' . e($cr) . '</span>' : '') . '</figcaption>';
            }
            $h .= '</figure>';
        }
        $body = (string) ($u['body'] ?? '');
        if (trim(strip_tags($body, '<img><iframe>')) !== '') {
            $h .= '<div class="lb-up-body prose">' . Html::clean($body, trim((string) ($u['heading'] ?? ''))) . '</div>';
        }
        $v = trim((string) ($u['video_url'] ?? ''));
        if ($v !== '') {
            $yt = Seo::youtubeId($v);
            if ($yt !== '') {
                $h .= '<div class="lb-video"><iframe src="https://www.youtube-nocookie.com/embed/' . e($yt) . '" title="' . e(trim((string) ($u['heading'] ?? '')) ?: 'Video update') . '" loading="lazy" allow="accelerometer; encrypted-media; picture-in-picture" allowfullscreen></iframe></div>';
            } elseif (preg_match('#^https://#i', $v)) {
                $h .= '<div class="lb-video"><video controls preload="none" src="' . e($v) . '"></video></div>';
            }
        }
        $src = safe_http_url((string) ($u['source_url'] ?? ''));
        $foot = [];
        if (!empty($u['author_name']) && LiveBlogs::settings()['show_author']) {
            $au = author_url((string) ($u['author_username'] ?? ''));   // '' = no public profile: the name only
            $foot[] = '<span class="lb-by">By ' . ($au !== '' ? '<a href="' . e($au) . '">' . e((string) $u['author_name']) . '</a>' : e((string) $u['author_name'])) . '</span>';
        }
        if ($src !== '') {
            $foot[] = '<a class="lb-src" href="' . e($src) . '" rel="noopener nofollow" target="_blank">' . icon('arrow-up-right-from-square') . 'Source: ' . e(trim((string) ($u['source_label'] ?? '')) ?: (string) parse_url($src, PHP_URL_HOST)) . '<span class="visually-hidden"> (opens in a new tab)</span></a>';
        }
        if ($mod > $ts + 60) {
            $foot[] = '<span class="lb-edited">Updated <time datetime="' . e(date('c', $mod)) . '">' . e(date('g:i A T', $mod)) . '</time></span>';
        }
        if (!$preview && $id > 0) {
            $label = trim((string) ($u['heading'] ?? ''));
            $foot[] = '<button type="button" class="lb-share" data-share="#update-' . $id . '" aria-label="Copy link to this update">' . icon('link') . 'Copy link</button>'
                . '<button type="button" class="lb-share lb-native" data-native="#update-' . $id . '" data-title="' . e($label) . '" hidden aria-label="Share this update">' . icon('share') . 'Share</button>';
        }
        if ($foot !== []) {
            $h .= '<footer class="lb-up-foot">' . implode('', $foot) . '</footer>';
        }
        return $h . '</article>';
    }

    /**
     * Standalone HTML snapshot of a published live blog: heading, timeline of published updates (with #update-N anchors),
     * minimal inline CSS and a self-contained LiveBlogPosting JSON-LD (references resolved, no site-wide graph needed).
     */
    public static function snippet(int $articleId): string
    {
        $a = Database::selectOne("SELECT slug FROM articles WHERE id = :a AND type = 'live_blog' AND status = 'published'", [':a' => $articleId]);
        $full = $a ? Articles::findBySlug((string) $a['slug']) : null;
        if ($full === null) {
            return '';
        }
        $meta = LiveBlogs::meta($articleId);
        $updates = LiveBlogs::forSchema($articleId);
        $seo = Seo::forArticle($full, [], [(string) ($full['category_name'] ?? '')], [], false, null, ['meta' => $meta, 'updates' => $updates, 'last' => LiveBlogs::lastChange($articleId)]);
        $byId = [];
        $node = null;
        foreach ($seo['graph'] as $n) {
            if (isset($n['@id'])) {
                $byId[$n['@id']] = $n;
            }
            if (($n['@type'] ?? '') === 'LiveBlogPosting') {
                $node = $n;
            }
        }
        $url = Seo::canonical(article_url((string) $full['slug']));
        if ($node !== null) {
            $resolve = static function ($v) use ($byId) {
                if (is_array($v) && array_keys($v) === ['@id'] && isset($byId[$v['@id']])) {
                    $o = $byId[$v['@id']];
                    unset($o['sameAs'], $o['subjectOf'], $o['contactPoint']);
                    return $o;
                }
                return $v;
            };
            foreach (['publisher', 'image', 'copyrightHolder', 'video'] as $k) {
                if (isset($node[$k])) {
                    $node[$k] = $resolve($node[$k]);
                }
            }
            if (isset($node['author'])) {
                $node['author'] = array_map($resolve, (array) $node['author']);
            }
            unset($node['isPartOf']);
            $node['mainEntityOfPage'] = $url;
            $node = ['@context' => 'https://schema.org'] + $node;
        }
        $title = trim((string) ($meta['title'] ?? '')) ?: (string) $full['title'];
        $h = '<!-- ' . e(site_name()) . ' live blog snapshot, ' . date('j M Y, g:i A T') . ' -->' . "\n"
            . '<section class="rt-live" style="font-family:system-ui,sans-serif;max-width:720px;line-height:1.5">' . "\n"
            . '<h2 style="margin:0 0 4px"><a href="' . e($url) . '">' . e($title) . '</a></h2>' . "\n"
            . (($meta['state'] ?? '') === 'live' ? '<p style="margin:0 0 12px"><strong style="background:#c00;color:#fff;padding:1px 6px;font-size:12px;letter-spacing:.05em">LIVE</strong></p>' . "\n" : '')
            . '<ol style="list-style:none;margin:0;padding:0 0 0 16px;border-left:2px solid #ddd">' . "\n";
        foreach ($updates as $u) {
            $id = (int) $u['id'];
            $ts = (int) strtotime((string) $u['published_at']);
            $body = Html::clean((string) $u['body'], trim((string) ($u['heading'] ?? '')));
            $h .= '<li id="update-' . $id . '" style="margin:0 0 20px">'
                . '<a href="' . e($url . '#update-' . $id) . '" style="font-weight:700"><time datetime="' . e(date('c', $ts)) . '">' . e(date('j F Y, g:i A T', $ts)) . '</time></a>'
                . (trim((string) ($u['heading'] ?? '')) !== '' ? '<h3 style="margin:4px 0">' . e((string) $u['heading']) . '</h3>' : '')
                . ($body !== '' ? '<div>' . $body . '</div>' : '') . "</li>\n";
        }
        $h .= "</ol>\n</section>\n";
        if ($node !== null) {
            $h .= '<script type="application/ld+json">' . json_encode($node, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_PRETTY_PRINT) . "</script>\n";
        }
        return $h;
    }

    /** Schema.org BlogPosting for one published update. */
    public static function schema(array $u, string $pageUrl, string $lang): array
    {
        $plain = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $u['body']), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $o = [
            '@type'         => 'BlogPosting',
            '@id'           => $pageUrl . '#update-' . (int) $u['id'],
            'url'           => $pageUrl . '#update-' . (int) $u['id'],
            'datePublished' => date('c', (int) strtotime((string) $u['published_at'])),
            'dateModified'  => date('c', (int) strtotime((string) ($u['modified_at'] ?: $u['published_at']))),
            'inLanguage'    => $lang,
        ];
        $head = trim((string) ($u['heading'] ?? ''));
        if ($head === '' && $plain !== '') {
            // Google asks for a headline on every update: the start of the text when there is no heading
            $head = mb_strlen($plain) > 110 ? rtrim(mb_substr($plain, 0, 107)) . '…' : $plain;
        }
        if ($head !== '') {
            $o['headline'] = mb_substr($head, 0, 110);
        }
        if ($plain !== '') {
            $o['articleBody'] = $plain;
        }
        if (!empty($u['author_name'])) {
            $au = author_url((string) ($u['author_username'] ?? ''));
            $o['author'] = ['@type' => 'Person', 'name' => (string) $u['author_name']] + ($au !== '' ? ['url' => Seo::canonical($au)] : []);
        }
        $img = trim((string) ($u['image'] ?? ''));
        if ($img !== '') {
            $o['image'] = preg_match('#^https?://#i', $img) ? $img : Seo::canonical(base_url(ltrim($img, '/')));
        }
        if (!isset($o['headline']) && !isset($o['articleBody']) && !isset($o['image'])) {
            return [];
        }
        return $o;
    }
}
