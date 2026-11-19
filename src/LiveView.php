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

    /** @param array<string,mixed> $u one live_updates row (with author_name) */
    public static function update(array $u, bool $preview = false): string
    {
        $id   = (int) ($u['id'] ?? 0);
        $type = (string) ($u['type'] ?? 'latest');
        $ts   = !empty($u['published_at']) ? (int) strtotime((string) $u['published_at']) : time();
        $mod  = !empty($u['modified_at']) ? (int) strtotime((string) $u['modified_at']) : 0;
        $cls  = 'lb-up lb-t-' . preg_replace('/[^a-z]/', '', $type) . (!empty($u['is_important']) ? ' is-important' : '') . (!empty($u['is_pinned']) ? ' is-pinned' : '');
        $h  = '<article class="' . $cls . '" id="update-' . $id . '" data-id="' . $id . '" data-ts="' . $ts . '" data-rev="' . (int) ($u['rev'] ?? 0) . '"'
            . ($id > 0 ? ' aria-labelledby="update-' . $id . '-t"' : '') . '>';
        $h .= '<header class="lb-up-head">';
        $h .= '<a class="lb-up-time" href="#update-' . $id . '" id="update-' . $id . '-t"><time datetime="' . e(date('c', $ts)) . '">' . e(date('g:i A', $ts)) . ' <span class="lb-tz">' . e(date('T', $ts)) . '</span></time>'
            . '<span class="visually-hidden">, ' . e(date('j F Y', $ts)) . '</span></a>';
        $h .= '<span class="lb-up-date">' . e(date('j M', $ts)) . '</span>';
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
            $h .= '<figure class="lb-fig"><img src="' . e($src) . '" alt="' . e((string) ($u['image_alt'] ?? '')) . '" loading="lazy" decoding="async">';
            $cap = trim((string) ($u['image_caption'] ?? ''));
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
        if (!empty($u['author_name'])) {
            $foot[] = '<span class="lb-by">By ' . (!empty($u['author_username']) ? '<a href="' . e(author_url((string) $u['author_username'])) . '">' . e((string) $u['author_name']) . '</a>' : e((string) $u['author_name'])) . '</span>';
        }
        if ($src !== '') {
            $foot[] = '<a class="lb-src" href="' . e($src) . '" rel="noopener nofollow" target="_blank">' . icon('arrow-up-right-from-square') . 'Source: ' . e(trim((string) ($u['source_label'] ?? '')) ?: (string) parse_url($src, PHP_URL_HOST)) . '<span class="visually-hidden"> (opens in a new tab)</span></a>';
        }
        if ($mod > $ts + 60) {
            $foot[] = '<span class="lb-edited">Updated <time datetime="' . e(date('c', $mod)) . '">' . e(date('g:i A T', $mod)) . '</time></span>';
        }
        if (!$preview && $id > 0) {
            $foot[] = '<button type="button" class="lb-share" data-share="#update-' . $id . '" aria-label="Copy link to this update">' . icon('link') . 'Copy link</button>';
        }
        if ($foot !== []) {
            $h .= '<footer class="lb-up-foot">' . implode('', $foot) . '</footer>';
        }
        return $h . '</article>';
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
        if ($head !== '') {
            $o['headline'] = mb_substr($head, 0, 110);
        }
        if ($plain !== '') {
            $o['articleBody'] = $plain;
        }
        if (!empty($u['author_name'])) {
            $o['author'] = ['@type' => 'Person', 'name' => (string) $u['author_name']] + (!empty($u['author_username']) ? ['url' => Seo::canonical(author_url((string) $u['author_username']))] : []);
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
