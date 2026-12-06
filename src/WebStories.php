<?php

declare(strict_types=1);

namespace App;

/**
 * Web Stories: real AMP stories (<amp-story>), one public page per story at /web-stories/{slug}.
 *
 * A story row keeps its pages as JSON in `slides`. Two shapes are read:
 *  - new pages: id, layout, bg_type (image|video|color), bg, bg_alt, bg_poster, bg_color, heading, body,
 *    image, image_alt, caption, source, cta_label, cta_url, anim, audio, advance, captions, at
 *  - old slides: img, heading, body, source (stories made before the AMP editor); turned into new pages on read.
 *
 * Workflow: draft -> pending (sent for review) -> scheduled | published -> archived. Publishing and
 * scheduling need the "web_stories_publish" permission; nothing goes public without that choice.
 * published_at is the first publication time and is never changed by an edit; modified_at is set on edits.
 */
final class WebStories
{
    public const STATUSES = ['draft' => 'Draft', 'pending' => 'In review', 'scheduled' => 'Scheduled', 'published' => 'Published', 'archived' => 'Archived'];

    /** key => [label, accent colour, kicker shown on the first page] */
    public const TEMPLATES = [
        'photo'         => ['Photo Story', '#1a3e8c', ''],
        'breaking'      => ['Breaking News', '#c8102e', 'Breaking'],
        'election'      => ['Election Results', '#b45309', 'Election'],
        'sports'        => ['Sports Updates', '#0f7b3f', 'Sports'],
        'explainer'     => ['Explainer', '#1a3e8c', 'Explained'],
        'entertainment' => ['Entertainment', '#a21caf', 'Entertainment'],
        'business'      => ['Business News', '#0e6a8c', 'Business'],
        'event'         => ['Event Coverage', '#1a3e8c', 'Live from the event'],
        'special'       => ['Special Report', '#111111', 'Special report'],
    ];

    public const LAYOUTS = ['bottom' => 'Text at the bottom', 'center' => 'Text in the middle', 'top' => 'Text at the top', 'photo' => 'Photo only', 'quote' => 'Large quote'];

    public const ANIMATIONS = [
        '' => 'None', 'fade-in' => 'Fade in', 'fly-in-bottom' => 'Fly in from the bottom', 'fly-in-left' => 'Fly in from the left',
        'fly-in-right' => 'Fly in from the right', 'fly-in-top' => 'Fly in from the top', 'scale-fade-up' => 'Scale and fade up', 'pulse' => 'Pulse',
    ];

    /** Image rules from the Web Stories guidelines: [min width, min height, ratio w, ratio h]. */
    public const IMAGE_RULES = [
        'logo'      => [96, 96, 1, 1],
        'portrait'  => [640, 853, 3, 4],
        'square'    => [640, 640, 1, 1],
        'landscape' => [853, 640, 4, 3],
    ];

    public const MAX_PAGES = 30;

    /* ===================== settings ===================== */

    /** @return array{analytics:bool,index:bool,default_template:string,per_page:int} */
    public static function settings(): array
    {
        $g = static fn (string $k, string $d): string => (string) (Settings::raw('stories_' . $k) ?? $d);
        return [
            'analytics'        => $g('analytics', '1') === '1',
            'index'            => $g('index', '1') === '1',
            'default_template' => array_key_exists($g('template', 'photo'), self::TEMPLATES) ? $g('template', 'photo') : 'photo',
            'per_page'         => max(6, min(60, (int) $g('per_page', '24'))),
        ];
    }


    /* ===================== element pages (version 2) ===================== */

    public const EL_TYPES = ['text', 'image', 'shape', 'video'];
    public const MAX_ELEMENTS = 24;
    /** Text size is a percentage of the story width, so it scales with the story on every screen. */
    public const TEXT_SIZE = [1.5, 16.0];
    /** Canvas height is 16/9 of its width: 1% of the width is 0.5625% of the height. */
    private const H = 0.5625;

    public static function isV2(array $p): bool
    {
        return (int) ($p['v'] ?? 0) === 2;
    }

    private static function num(mixed $v, float $min, float $max, float $def, int $dec = 1): float
    {
        if (!is_numeric($v)) {
            return $def;
        }
        return round(max($min, min($max, (float) $v)), $dec);
    }

    private static function hex(mixed $v, string $def): string
    {
        return is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? strtolower($v) : $def;
    }

    private static function txt(mixed $v, int $max): string
    {
        $s = is_string($v) ? str_replace(["\r\n", "\r"], "\n", $v) : '';
        $s = (string) preg_replace('/[^\P{C}\n]+/u', '', $s);
        return trim(mb_substr($s, 0, $max));
    }

    /** @return array{0:float,1:float} focal point in percent */
    private static function focal(mixed $v): array
    {
        $v = is_array($v) ? array_values($v) : [50, 50];
        return [self::num($v[0] ?? 50, 0, 100, 50, 0), self::num($v[1] ?? 50, 0, 100, 50, 0)];
    }

    /** One element: unknown types are dropped, every number is clamped, every colour and address checked. */
    public static function normElement(mixed $e, int $i): ?array
    {
        if (!is_array($e) || !in_array($e['type'] ?? '', self::EL_TYPES, true)) {
            return null;
        }
        $t = (string) $e['type'];
        $o = [
            'id' => self::pageId((string) ($e['id'] ?? ''), $i) ?: 'el-' . ($i + 1), 'type' => $t,
            'x' => self::num($e['x'] ?? 10, -50, 150, 10), 'y' => self::num($e['y'] ?? 10, -50, 150, 10),
            'w' => self::num($e['w'] ?? 50, 1, 200, 50), 'h' => self::num($e['h'] ?? 20, 1, 200, 20),
            'rot' => self::num($e['rot'] ?? 0, -180, 180, 0, 0),
            'anim' => array_key_exists((string) ($e['anim'] ?? ''), self::ANIMATIONS) ? (string) ($e['anim'] ?? '') : '',
            'anim_dur' => self::num($e['anim_dur'] ?? 0.6, 0.2, 3, 0.6), 'anim_delay' => self::num($e['anim_delay'] ?? 0, 0, 5, 0),
            'link' => trim((string) ($e['link'] ?? '')),
            'opacity' => self::num($e['opacity'] ?? 1, 0, 1, 1, 2),
        ];
        if ($t === 'text') {
            $o += ['text' => self::txt($e['text'] ?? '', 300), 'size' => self::num($e['size'] ?? 5, self::TEXT_SIZE[0], self::TEXT_SIZE[1], 5),
                'weight' => in_array((int) ($e['weight'] ?? 400), [400, 600, 700], true) ? (int) ($e['weight'] ?? 400) : 400, 'color' => self::hex($e['color'] ?? '', '#ffffff'),
                'align' => in_array($e['align'] ?? '', ['left', 'center', 'right'], true) ? (string) $e['align'] : 'left', 'bg' => ($e['bg'] ?? '') === '' ? '' : self::hex($e['bg'], ''),
                'bg_opacity' => self::num($e['bg_opacity'] ?? 0.78, 0, 1, 0.78, 2), 'heading' => !empty($e['heading']), 'italic' => !empty($e['italic']), 'upper' => !empty($e['upper'])];
        } elseif ($t === 'image') {
            $o += ['src' => trim((string) ($e['src'] ?? '')), 'alt' => self::txt($e['alt'] ?? '', 255), 'caption' => self::txt($e['caption'] ?? '', 200), 'credit' => self::txt($e['credit'] ?? '', 160),
                'decorative' => !empty($e['decorative']), 'focal' => self::focal($e['focal'] ?? null), 'fit' => ($e['fit'] ?? '') === 'contain' ? 'contain' : 'cover', 'radius' => self::num($e['radius'] ?? 0, 0, 50, 0, 0)];
        } elseif ($t === 'shape') {
            $o += ['shape' => ($e['shape'] ?? '') === 'ellipse' ? 'ellipse' : 'rect', 'fill' => self::hex($e['fill'] ?? '', '#000000'), 'radius' => self::num($e['radius'] ?? 0, 0, 50, 0, 0)];
        } else {
            $o += ['src' => trim((string) ($e['src'] ?? '')), 'poster' => trim((string) ($e['poster'] ?? '')), 'captions' => trim((string) ($e['captions'] ?? '')), 'alt' => self::txt($e['alt'] ?? '', 255), 'loop' => !isset($e['loop']) || !empty($e['loop'])];
        }
        return $o;
    }

    /** A page of the element model, cleaned. Page ids are made unique by the caller. */
    public static function normPageV2(array $p, int $i): array
    {
        $bg = is_array($p['bg'] ?? null) ? $p['bg'] : [];
        $type = in_array($bg['type'] ?? '', ['color', 'image', 'video'], true) ? (string) $bg['type'] : 'color';
        $els = [];
        $used = [];
        foreach (array_slice((array) ($p['elements'] ?? []), 0, self::MAX_ELEMENTS) as $k => $e) {
            $n = self::normElement($e, $k);
            if ($n === null) {
                continue;
            }
            for ($j = 2; isset($used[$n['id']]); $j++) {
                $n['id'] = preg_replace('/-\d+$/', '', $n['id']) . '-' . $j;
            }
            $used[$n['id']] = true;
            $els[] = $n;
        }
        return [
            'v' => 2, 'id' => self::pageId((string) ($p['id'] ?? ''), $i),
            'bg' => ['type' => $type, 'color' => self::hex($bg['color'] ?? '', '#111111'), 'src' => trim((string) ($bg['src'] ?? '')), 'alt' => self::txt($bg['alt'] ?? '', 255),
                     'poster' => trim((string) ($bg['poster'] ?? '')), 'captions' => trim((string) ($bg['captions'] ?? '')), 'focal' => self::focal($bg['focal'] ?? null), 'decorative' => !empty($bg['decorative'])],
            'duration' => (int) self::num($p['duration'] ?? 0, 0, 60, 0, 0), 'audio' => trim((string) ($p['audio'] ?? '')),
            'cta' => ['label' => self::txt($p['cta']['label'] ?? '', 40), 'url' => trim((string) ($p['cta']['url'] ?? ''))],
            'at' => trim((string) ($p['at'] ?? '')), 'elements' => $els,
        ];
    }

    private static function lines(string $t, float $size, float $widthPct): int
    {
        $cpl = max(4, (int) floor($widthPct / ($size * 0.56)));
        $n = 0;
        foreach (explode("\n", $t) as $ln) {
            $n += max(1, (int) ceil(mb_strlen($ln) / $cpl));
        }
        return $n;
    }

    /** Estimated height of a text element, in percent of the story height. */
    public static function textHeight(array $e): float
    {
        return round(self::lines((string) $e['text'], (float) $e['size'], (float) $e['w'] - 4) * (float) $e['size'] * 1.25 * self::H + 3 * self::H, 1);
    }

    /** Turn an old-style page (layout, heading, text, photo) into an element page of the same look. */
    public static function toV2(array $p, string $title = ''): array
    {
        if (self::isV2($p)) {
            return $p;
        }
        $bg = ['type' => $p['bg_type'], 'color' => $p['bg_color'], 'src' => $p['bg'], 'alt' => $p['bg_alt'], 'poster' => $p['bg_poster'], 'captions' => $p['captions'], 'focal' => [50, 50]];
        $els = [];
        $stack = [];
        $first = false;
        if ($p['heading'] !== '') { $stack[] = ['text', $p['heading'], 7.0, 700, true]; }
        if ($p['image'] !== '') { $stack[] = ['image', $p['image'], 0, 0, false]; }
        if ($p['body'] !== '') { $stack[] = ['text', $p['body'], $p['layout'] === 'quote' ? 5.4 : 4.6, $p['layout'] === 'quote' ? 600 : 400, false]; }
        if ($p['source'] !== '') { $stack[] = ['text', $p['source'], 3.0, 400, false]; }
        if ($p['layout'] !== 'photo' && $stack !== []) {
            $heights = [];
            foreach ($stack as $s) {
                $heights[] = $s[0] === 'image' ? 92 * 0.75 * self::H : self::textHeight(['text' => $s[1], 'size' => $s[2], 'w' => 88]);
            }
            $total = array_sum($heights) + 4;
            $top = match ($p['layout']) { 'top' => 6.0, 'center', 'quote' => max(4.0, (100 - $total) / 2), default => max(4.0, 94 - $total) };
            $els[] = ['type' => 'shape', 'id' => 'panel', 'x' => 4, 'y' => $top - 2, 'w' => 92, 'h' => $total + 3, 'shape' => 'rect', 'fill' => '#000000', 'opacity' => 0.78];
            $y = $top;
            foreach ($stack as $k => $s) {
                if ($s[0] === 'image') {
                    $els[] = ['type' => 'image', 'id' => 'photo', 'x' => 6, 'y' => $y, 'w' => 88, 'h' => $heights[$k], 'src' => $s[1], 'alt' => $p['image_alt'], 'caption' => $p['caption'], 'fit' => 'cover'];
                } else {
                    $els[] = ['type' => 'text', 'id' => 'text-' . ($k + 1), 'x' => 6, 'y' => $y, 'w' => 88, 'h' => $heights[$k], 'text' => $s[1], 'size' => $s[2], 'weight' => $s[3], 'color' => $s[1] === $p['source'] ? '#d4d4d4' : '#ffffff', 'heading' => $s[4], 'anim' => $p['anim']];
                }
                $y += $heights[$k];
            }
        }
        $out = self::normPageV2(['id' => $p['id'], 'bg' => $bg, 'duration' => $p['advance'], 'audio' => $p['audio'], 'cta' => ['label' => $p['cta_label'], 'url' => $p['cta_url']], 'at' => $p['at'], 'elements' => $els], 0);
        $out['id'] = $p['id'];
        return $out;
    }

    /* ===================== pages ===================== */

    public static function pageId(string $s, int $i): string
    {
        $s = strtolower((string) preg_replace('/[^a-z0-9-]+/i', '-', trim($s)));
        $s = trim($s, '-');
        return $s !== '' && preg_match('/^[a-z]/', $s) ? substr($s, 0, 40) : 'page-' . ($i + 1);
    }

    /**
     * Pages in the new shape, in order. Old-shaped slides are converted. Every page has a unique id.
     * @return list<array<string,mixed>>
     */
    public static function pages(array $story): array
    {
        $raw = json_decode((string) ($story['slides'] ?? '[]'), true);
        if (!is_array($raw)) {
            return [];
        }
        $title = (string) ($story['title'] ?? '');
        $out = [];
        $used = [];
        foreach (array_values($raw) as $i => $p) {
            if (!is_array($p)) {
                continue;
            }
            if (self::isV2($p)) {                                  // element page
                $n = self::normPageV2($p, $i);
                for ($k = 2; isset($used[$n['id']]); $k++) {
                    $n['id'] = self::pageId((string) ($p['id'] ?? ''), $i) . '-' . $k;
                }
                $used[$n['id']] = true;
                $out[] = $n;
                continue;
            }
            if (isset($p['img']) && !isset($p['bg'])) {          // old slide
                $img = trim((string) $p['img']);
                if ($img === '') {
                    continue;
                }
                $p = ['bg_type' => 'image', 'bg' => $img, 'bg_alt' => trim((string) ($p['heading'] ?? '')) ?: $title, 'heading' => (string) ($p['heading'] ?? ''),
                      'body' => (string) ($p['body'] ?? ''), 'source' => (string) ($p['source'] ?? ''), 'layout' => 'bottom'];
            }
            $id = self::pageId((string) ($p['id'] ?? ''), $i);
            for ($k = 2; isset($used[$id]); $k++) {
                $id = self::pageId((string) ($p['id'] ?? ''), $i) . '-' . $k;
            }
            $used[$id] = true;
            $type = in_array($p['bg_type'] ?? 'image', ['image', 'video', 'color'], true) ? (string) ($p['bg_type'] ?? 'image') : 'image';
            $out[] = [
                'id'        => $id,
                'layout'    => array_key_exists((string) ($p['layout'] ?? ''), self::LAYOUTS) ? (string) $p['layout'] : 'bottom',
                'bg_type'   => $type,
                'bg'        => trim((string) ($p['bg'] ?? '')),
                'bg_alt'    => trim((string) ($p['bg_alt'] ?? '')),
                'bg_poster' => trim((string) ($p['bg_poster'] ?? '')),
                'bg_color'  => preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($p['bg_color'] ?? '')) ? strtolower((string) $p['bg_color']) : '#111111',
                'heading'   => trim((string) ($p['heading'] ?? '')),
                'body'      => trim((string) ($p['body'] ?? '')),
                'caption'   => trim((string) ($p['caption'] ?? '')),
                'source'    => trim((string) ($p['source'] ?? '')),
                'image'     => trim((string) ($p['image'] ?? '')),
                'image_alt' => trim((string) ($p['image_alt'] ?? '')),
                'cta_label' => trim((string) ($p['cta_label'] ?? '')),
                'cta_url'   => trim((string) ($p['cta_url'] ?? '')),
                'anim'      => array_key_exists((string) ($p['anim'] ?? ''), self::ANIMATIONS) ? (string) ($p['anim'] ?? '') : '',
                'audio'     => trim((string) ($p['audio'] ?? '')),
                'advance'   => max(0, min(60, (int) ($p['advance'] ?? 0))),
                'captions'  => trim((string) ($p['captions'] ?? '')),
                'at'        => trim((string) ($p['at'] ?? '')),
            ];
        }
        return array_slice($out, 0, self::MAX_PAGES);
    }

    /** Pages readers may see now: live pages with a future time stay hidden until it comes. */
    public static function visiblePages(array $story): array
    {
        $now = time();
        return array_values(array_filter(self::pages($story), static fn (array $p): bool => $p['at'] === '' || (int) strtotime($p['at']) <= $now));
    }

    /** One entry per page with an `img`, a heading and a text: used by cards, counts and old callers. */
    public static function slides(array $story): array
    {
        $out = [];
        foreach (self::visiblePages($story) as $p) {
            if (self::isV2($p)) {
                $img = $p['bg']['type'] === 'image' ? $p['bg']['src'] : ($p['bg']['type'] === 'video' ? $p['bg']['poster'] : '');
                $heading = $body = '';
                foreach ($p['elements'] as $e) {
                    if ($e['type'] === 'text') {
                        if ($heading === '' && !empty($e['heading'])) { $heading = $e['text']; } elseif ($body === '') { $body = $e['text']; }
                    }
                    if ($img === '' && $e['type'] === 'image') { $img = $e['src']; }
                }
                $out[] = ['img' => $img, 'heading' => $heading, 'body' => $body, 'source' => ''];
                continue;
            }
            $img = $p['bg_type'] === 'image' ? $p['bg'] : ($p['bg_type'] === 'video' ? $p['bg_poster'] : '');
            if ($img !== '' || $p['heading'] !== '' || $p['body'] !== '') {
                $out[] = ['img' => $img, 'heading' => $p['heading'], 'body' => $p['body'], 'source' => $p['source']];
            }
        }
        return $out;
    }

    /* ===================== image facts ===================== */

    /** Absolute public URL of a stored image address. */
    public static function url(string $u): string
    {
        $u = trim($u);
        if ($u === '') {
            return '';
        }
        return preg_match('#^https?://#i', $u) ? $u : Seo::canonical(ltrim($u, '/'));
    }

    /** [width, height] of an uploaded image, or null when it is external or unreadable. */
    public static function imageSize(string $u): ?array
    {
        $u = trim($u);
        $u = (string) parse_url($u, PHP_URL_PATH) === '' ? $u : (preg_match('#^https?://#i', $u) && str_starts_with($u, Seo::origin() . '/') ? (string) parse_url($u, PHP_URL_PATH) : (preg_match('#^https?://#i', $u) ? $u : (string) parse_url($u, PHP_URL_PATH)));
        if ($u === '' || preg_match('#^https?://#i', $u) || !preg_match('#^/?assets/(uploads|img)/[A-Za-z0-9._/-]+$#', $u) || str_contains($u, '..')) {
            return null;
        }
        $f = APP_ROOT . '/' . ltrim($u, '/');
        $i = is_file($f) ? @getimagesize($f) : false;
        return $i ? [(int) $i[0], (int) $i[1]] : null;
    }

    /**
     * Compare an image with a Web Stories rule.
     * @return array{level:string,text:string} level: ok | warning | error | unknown
     */
    public static function checkImage(string $u, string $rule, string $label): array
    {
        [$minW, $minH, $rw, $rh] = self::IMAGE_RULES[$rule];
        if (trim($u) === '') {
            return ['level' => 'unknown', 'text' => $label . ': not set.'];
        }
        $s = self::imageSize($u);
        if ($s === null) {
            return ['level' => 'unknown', 'text' => $label . ': external image, size not checked. It must be at least ' . $minW . ' x ' . $minH . ' px (' . $rw . ':' . $rh . ').'];
        }
        [$w, $h] = $s;
        $problems = [];
        if ($w < $minW || $h < $minH) {
            $problems[] = 'is ' . $w . ' x ' . $h . ' px, minimum ' . $minW . ' x ' . $minH;
        }
        if (abs($w / max(1, $h) - $rw / $rh) > 0.03) {
            $problems[] = 'has ratio ' . round($w / max(1, $h), 2) . ', needs ' . $rw . ':' . $rh . ' (crop it)';
        }
        return $problems === [] ? ['level' => 'ok', 'text' => $label . ': ' . $w . ' x ' . $h . ' px, OK.'] : ['level' => 'error', 'text' => $label . ' ' . implode(' and ', $problems) . '.'];
    }

    /* ===================== reading (public) ===================== */

    private const PUB = "s.status = 'published' AND (s.published_at IS NULL OR s.published_at <= NOW())";
    private const COLS = 's.id, s.title, s.slug, s.sub, s.cover_image, s.slides, s.views, s.published_at, s.modified_at, s.poster_portrait, s.category_id, s.template, s.is_featured, s.live_mode, s.language, s.tags, s.author_id';

    public static function published(int $limit = 12, int $categoryId = 0, int $offset = 0): array
    {
        $limit = max(1, min(60, $limit));
        return Database::select(
            'SELECT ' . self::COLS . ", c.name AS category_name, c.slug AS category_slug FROM web_stories s LEFT JOIN categories c ON c.id = s.category_id
              WHERE " . self::PUB . ($categoryId > 0 ? ' AND s.category_id = ' . $categoryId : '') . '
              ORDER BY s.published_at DESC, s.id DESC LIMIT ' . $limit . ' OFFSET ' . max(0, $offset)
        );
    }

    /**
     * Published stories a reader can open now (at least one page already visible), newest first: the same query as
     * published(), minus stories whose story page would answer 404 (no page yet, or every page scheduled for later).
     */
    public static function viewable(int $limit = 12): array
    {
        $out = [];
        foreach (self::published(min(60, $limit * 3)) as $s) {
            if (self::visiblePages($s) !== []) {
                $out[] = $s;
                if (count($out) >= $limit) {
                    break;
                }
            }
        }
        return $out;
    }

    public static function countPublished(int $categoryId = 0): int
    {
        return (int) Database::scalar('SELECT COUNT(*) FROM web_stories s WHERE ' . self::PUB . ($categoryId > 0 ? ' AND s.category_id = ' . $categoryId : ''));
    }

    public static function featured(int $limit = 6): array
    {
        return Database::select(
            'SELECT ' . self::COLS . ", c.name AS category_name, c.slug AS category_slug FROM web_stories s LEFT JOIN categories c ON c.id = s.category_id
              WHERE " . self::PUB . ' AND s.is_featured = 1 ORDER BY s.position ASC, s.published_at DESC LIMIT ' . max(1, min(20, $limit))
        );
    }

    /** Categories that have published stories, with counts. */
    public static function categoriesInUse(): array
    {
        return Database::select(
            'SELECT c.id, c.name, c.slug, COUNT(*) AS n FROM web_stories s JOIN categories c ON c.id = s.category_id WHERE ' . self::PUB . ' GROUP BY c.id, c.name, c.slug ORDER BY n DESC, c.name'
        );
    }

    public static function mostViewed(int $limit = 40): array
    {
        $limit = max(1, min(60, $limit));
        return Database::select('SELECT ' . self::COLS . ' FROM web_stories s WHERE ' . self::PUB . " ORDER BY s.views DESC, s.published_at DESC, s.id DESC LIMIT {$limit}");
    }

    /** Public story by slug (published and not scheduled for later), with category and author. */
    public static function findBySlugPublished(string $slug): ?array
    {
        return self::findBySlug($slug, true);
    }

    public static function findBySlug(string $slug, bool $publishedOnly): ?array
    {
        return Database::selectOne(
            "SELECT s.*, c.name AS category_name, c.slug AS category_slug, u.name AS author_name, u.username AS author_username
               FROM web_stories s LEFT JOIN categories c ON c.id = s.category_id LEFT JOIN users u ON u.id = s.author_id
              WHERE s.slug = :s" . ($publishedOnly ? ' AND ' . self::PUB : '') . ' LIMIT 1',
            [':s' => $slug]
        );
    }

    public static function latestPublished(): ?array
    {
        return Database::selectOne('SELECT s.* FROM web_stories s WHERE ' . self::PUB . ' ORDER BY s.published_at DESC, s.id DESC LIMIT 1');
    }

    public static function incrementViews(int $id): void
    {
        Database::execute('UPDATE web_stories SET views = views + 1, updated_at = updated_at WHERE id = :id', [':id' => $id]);
    }

    public static function storyUrl(string $slug): string
    {
        return base_url('web-stories/' . rawurlencode($slug));
    }

    /** Poster used on cards: portrait poster, else cover, else the first page photo. */
    public static function cardImage(array $s): string
    {
        foreach ([(string) ($s['poster_portrait'] ?? ''), (string) ($s['cover_image'] ?? '')] as $u) {
            if (trim($u) !== '') {
                return $u;
            }
        }
        foreach (self::slides($s) as $sl) {
            if ($sl['img'] !== '') {
                return $sl['img'];
            }
        }
        return '';
    }

    /* ===================== admin reading ===================== */

    public static function all(): array
    {
        return Database::select('SELECT * FROM web_stories ORDER BY position ASC, id DESC');
    }

    public static function find(int $id): ?array
    {
        return Database::selectOne('SELECT * FROM web_stories WHERE id = :id', [':id' => $id]);
    }

    public static function adminCount(?string $status = null): int
    {
        return $status === null ? (int) Database::scalar('SELECT COUNT(*) FROM web_stories')
                                : (int) Database::scalar('SELECT COUNT(*) FROM web_stories WHERE status = :s', [':s' => $status]);
    }

    /** @return array<string,int> tab => count */
    public static function adminCounts(): array
    {
        $r = Database::selectOne("SELECT COUNT(*) AS a, SUM(status = 'published') AS p, SUM(status = 'scheduled') AS s, SUM(status IN ('draft','pending')) AS d, SUM(status = 'archived') AS ar FROM web_stories") ?? [];
        return ['' => (int) ($r['a'] ?? 0), 'published' => (int) ($r['p'] ?? 0), 'scheduled' => (int) ($r['s'] ?? 0), 'drafts' => (int) ($r['d'] ?? 0), 'archived' => (int) ($r['ar'] ?? 0)];
    }

    public static function adminList(string $tab = '', string $q = '', int $limit = 100, int $offset = 0): array
    {
        $where = match ($tab) {
            'published' => "s.status = 'published'", 'scheduled' => "s.status = 'scheduled'", 'drafts' => "s.status IN ('draft','pending')", 'archived' => "s.status = 'archived'", default => '1=1',
        };
        $params = [];
        if ($q !== '') {
            $where .= ' AND s.title LIKE :q';
            $params[':q'] = '%' . addcslashes($q, '%_\\') . '%';
        }
        return Database::select(
            "SELECT s.*, c.name AS category_name, u.name AS author_name FROM web_stories s LEFT JOIN categories c ON c.id = s.category_id LEFT JOIN users u ON u.id = s.author_id
              WHERE {$where} ORDER BY COALESCE(s.modified_at, s.created_at) DESC, s.id DESC LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $params
        );
    }

    public static function slugTaken(string $slug, int $exceptId = 0): bool
    {
        return (int) Database::scalar('SELECT COUNT(*) FROM web_stories WHERE slug = :s AND id <> :ex', [':s' => $slug, ':ex' => $exceptId]) > 0;
    }

    public static function uniqueSlug(string $wanted, string $title, int $exceptId): string
    {
        $base = slugify($wanted !== '' ? $wanted : $title);
        $base = $base !== '' ? mb_substr($base, 0, 150) : 'story';
        if (in_array($base, self::RESERVED, true)) {
            $base .= '-story';
        }
        $slug = $base;
        for ($k = 2; self::slugTaken($slug, $exceptId); $k++) {
            $slug = $base . '-' . $k;
        }
        return $slug;
    }

    public static function nextPosition(): int
    {
        return (int) Database::scalar('SELECT COALESCE(MAX(position), 0) + 1 FROM web_stories');
    }

    /* ===================== saving and workflow ===================== */

    /**
     * Check a story before it is saved. Errors block saving; "publish" errors block only publishing.
     * @param array<string,mixed> $f form fields  @param list<array<string,mixed>> $pages
     * @return array{errors:list<string>,publish:list<string>}
     */
    public static function validate(array $f, array $pages): array
    {
        $e = $pub = [];
        if (trim((string) $f['title']) === '') {
            $e[] = 'The title is required.';
        } elseif (mb_strlen((string) $f['title']) > 90) {
            $e[] = 'Keep the title to 90 characters or fewer; longer titles are cut off in search results and on cards.';
        }
        if ($pages === []) {
            $e[] = 'Add at least one page.';
        }
        if (count($pages) > self::MAX_PAGES) {
            $e[] = 'A story can have at most ' . self::MAX_PAGES . ' pages.';
        }
        foreach (['poster_portrait', 'poster_square', 'poster_landscape', 'publisher_logo', 'background_audio'] as $k) {
            $v = trim((string) ($f[$k] ?? ''));
            if ($v !== '' && !self::safeMedia($v, $k === 'background_audio')) {
                $e[] = 'The ' . str_replace('_', ' ', $k) . ' must be an https:// address or a file from the media library.';
            }
        }
        $desc = trim((string) ($f['meta_desc'] ?? ''));
        if ($desc !== '' && mb_strlen($desc) > 155) {
            $e[] = 'The description is ' . mb_strlen($desc) . ' characters; keep it to 155 or fewer.';
        }
        $canon = trim((string) ($f['canonical_url'] ?? ''));
        if ($canon !== '' && !preg_match('#^https://[^\s"<>]+$#i', $canon)) {
            $e[] = 'The canonical address must be a full https:// address.';
        }
        if (!empty($f['language']) && !preg_match('/^[a-z]{2,3}(-[A-Za-z]{2,4})?$/', (string) $f['language'])) {
            $e[] = 'Language must be a code such as en, hi or en-IN.';
        }
        $warn = [];
        $elCount = 0;
        foreach ($pages as $i => $p) {
            $n = 'Page ' . ($i + 1) . ': ';
            if (self::isV2($p)) {
                $elCount += count($p['elements']);
                [$e2, $pub2, $w2] = self::validateV2($p, $n);
                $e = array_merge($e, $e2); $pub = array_merge($pub, $pub2); $warn = array_merge($warn, $w2);
                continue;
            }
            if ($p['bg_type'] === 'image') {
                if ($p['bg'] === '') { $pub[] = $n . 'choose a background photo.'; }
                elseif (!self::safeMedia($p['bg'])) { $e[] = $n . 'the background photo must be an https:// address or a file from the media library.'; }
                elseif ($p['bg_alt'] === '') { $pub[] = $n . 'describe the background photo in the alternative text.'; }
            } elseif ($p['bg_type'] === 'video') {
                if (!preg_match('#^(https://[^\s"<>]+|/?assets/uploads/[A-Za-z0-9._/-]+)\.(mp4|webm)$#i', $p['bg'])) { $e[] = $n . 'the background video must be an .mp4 or .webm file (https:// or media library).'; }
                if ($p['bg_poster'] === '') { $pub[] = $n . 'a video needs a poster image.'; }
                elseif (!self::safeMedia($p['bg_poster'])) { $e[] = $n . 'the video poster must be an https:// address or a file from the media library.'; }
                if ($p['captions'] !== '' && !preg_match('#^(https://[^\s"<>]+|/?assets/uploads/[A-Za-z0-9._/-]+)\.vtt$#i', $p['captions'])) { $e[] = $n . 'captions must be a .vtt file.'; }
                if ($p['captions'] === '') { $pub[] = $n . 'a video should have captions (.vtt) so it can be followed without sound.'; }
            }
            if ($p['image'] !== '') {
                if (!self::safeMedia($p['image'])) { $e[] = $n . 'the photo must be an https:// address or a file from the media library.'; }
                elseif ($p['image_alt'] === '') { $pub[] = $n . 'describe the photo in the alternative text.'; }
            }
            if (mb_strlen($p['heading']) > 120) { $e[] = $n . 'the heading is longer than 120 characters.'; }
            if (mb_strlen($p['body']) > 400) { $e[] = $n . 'the text is longer than 400 characters; a story page should be short.'; }
            if ($p['cta_url'] !== '' && safe_http_url($p['cta_url']) === '') { $e[] = $n . 'the button link must start with http:// or https://.'; }
            if ($p['cta_url'] !== '' && $p['cta_label'] === '') { $e[] = $n . 'the button needs a label.'; }
            if ($p['audio'] !== '' && !self::safeMedia($p['audio'], true)) { $e[] = $n . 'audio must be an https:// address or a file from the media library.'; }
            if ($p['at'] !== '' && !strtotime($p['at'])) { $e[] = $n . 'the live time is not a valid date.'; }
        }
        if ($elCount > 400) {
            $e[] = 'This story has ' . $elCount . ' elements; 400 or fewer keeps the page within AMP\'s style limit.';
        }
        return ['errors' => $e, 'publish' => $pub, 'warnings' => $warn];
    }

    /**
     * Checks for one element page.
     * @return array{0:list<string>,1:list<string>,2:list<string>} errors, publish blockers, warnings
     */
    private static function validateV2(array $p, string $n): array
    {
        $e = $pub = $w = [];
        $bg = $p['bg'];
        if ($bg['type'] === 'image') {
            if ($bg['src'] === '') { $pub[] = $n . 'choose a background photo, or change the background to a colour.'; }
            elseif (!self::safeMedia($bg['src'])) { $e[] = $n . 'the background photo must be an https:// address or a file from the media library.'; }
            elseif ($bg['alt'] === '' && !$bg['decorative']) { $pub[] = $n . 'describe the background photo, or mark it as decoration.'; }
        } elseif ($bg['type'] === 'video') {
            if (!preg_match('#^(https://[^\s"<>]+|/?assets/uploads/[A-Za-z0-9._/-]+)\.(mp4|webm)$#i', $bg['src'])) { $e[] = $n . 'the background video must be an .mp4 or .webm file.'; }
            if ($bg['poster'] === '') { $pub[] = $n . 'a background video needs a poster image.'; }
            elseif (!self::safeMedia($bg['poster'])) { $e[] = $n . 'the video poster must be an https:// address or a file from the media library.'; }
            if ($bg['captions'] !== '' && !preg_match('#^(https://[^\s"<>]+|/?assets/uploads/[A-Za-z0-9._/-]+)\.vtt$#i', $bg['captions'])) { $e[] = $n . 'captions must be a .vtt file.'; }
            if ($bg['captions'] === '') { $w[] = $n . 'the background video has no captions.'; }
        }
        if ($p['cta']['url'] !== '' && safe_http_url($p['cta']['url']) === '') { $e[] = $n . 'the page button link must start with http:// or https://.'; }
        if ($p['cta']['url'] !== '' && $p['cta']['label'] === '') { $e[] = $n . 'the page button needs a label.'; }
        if ($p['audio'] !== '' && !self::safeMedia($p['audio'])) { $e[] = $n . 'sound must be an https:// address or a file from the media library.'; }
        if ($p['at'] !== '' && !strtotime($p['at'])) { $e[] = $n . 'the live time is not a valid date.'; }
        foreach ($p['elements'] as $k => $el) {
            $m = $n . 'element ' . ($k + 1) . ' (' . $el['type'] . '): ';
            if ($el['link'] !== '' && safe_http_url($el['link']) === '') { $e[] = $m . 'the link must start with http:// or https://.'; }
            if ($el['x'] + $el['w'] <= 0 || $el['y'] + $el['h'] <= 0 || $el['x'] >= 100 || $el['y'] >= 100) { $w[] = $m . 'it lies outside the page and will not be seen.'; }
            switch ($el['type']) {
                case 'text':
                    if ($el['text'] === '') { $pub[] = $m . 'the text box is empty.'; }
                    elseif (self::textHeight($el) > $el['h'] + 1.5) { $w[] = $m . 'the text probably does not fit its box and would be cut off. Make the box taller or the text smaller.'; }
                    break;
                case 'image':
                    if ($el['src'] === '') { $pub[] = $m . 'choose a photo.'; }
                    elseif (!self::safeMedia($el['src'])) { $e[] = $m . 'the photo must be an https:// address or a file from the media library.'; }
                    elseif ($el['alt'] === '' && !$el['decorative']) { $pub[] = $m . 'describe the photo, or mark it as decoration.'; }
                    break;
                case 'video':
                    if (!preg_match('#^(https://[^\s"<>]+|/?assets/uploads/[A-Za-z0-9._/-]+)\.(mp4|webm)$#i', $el['src'])) { $e[] = $m . 'the video must be an .mp4 or .webm file.'; }
                    if ($el['poster'] === '') { $pub[] = $m . 'a video needs a poster image.'; }
                    elseif (!self::safeMedia($el['poster'])) { $e[] = $m . 'the poster must be an https:// address or a file from the media library.'; }
                    if ($el['captions'] !== '' && !preg_match('#^(https://[^\s"<>]+|/?assets/uploads/[A-Za-z0-9._/-]+)\.vtt$#i', $el['captions'])) { $e[] = $m . 'captions must be a .vtt file.'; }
                    if ($el['captions'] === '') { $w[] = $m . 'the video has no captions.'; }
                    break;
            }
        }
        return [$e, $pub, $w];
    }

    private static function safeMedia(string $u, bool $audio = false): bool
    {
        return (bool) preg_match('#^(https://[^\s"<>]+|/?assets/uploads/[A-Za-z0-9._/-]+)$#', $u) && !str_contains($u, '..');
    }

    /** Slugs that would collide with a fixed address under /web-stories/. */
    private const RESERVED = ['category', 'tag', 'feed', 'page', 'amp'];

    /** Tags as a clean list: lowercase-insensitive duplicates removed, at most 10. @return list<string> */
    public static function tagList(string $csv): array
    {
        $out = [];
        foreach (preg_split('/[,\n]+/', $csv) ?: [] as $t) {
            $t = trim((string) preg_replace('/\s+/u', ' ', strip_tags($t)));
            if ($t !== '' && mb_strlen($t) <= 40 && !in_array(mb_strtolower($t), array_map('mb_strtolower', $out), true)) {
                $out[] = $t;
            }
        }
        return array_slice($out, 0, 10);
    }

    /** What a reader or a search engine can see. The modification time moves only when this changes. */
    public static function contentHash(array $f, array $pages): string
    {
        $keep = ['title', 'sub', 'meta_title', 'meta_desc', 'category_id', 'language', 'template', 'poster_portrait', 'poster_square', 'poster_landscape', 'publisher_logo',
                 'background_audio', 'robots', 'canonical_url', 'live_mode', 'tags'];
        $pick = [];
        foreach ($keep as $k) {
            $pick[$k] = (string) ($f[$k] ?? '');
        }
        $pick['author_id'] = (int) ($f['author_id'] ?? 0);
        return sha1((string) json_encode([$pick, $pages], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Save a story. New stories get the address {title-words}-{id}; an existing story keeps its address unless
     * the editor changes the slug, and then the old address is remembered and answers a 301.
     * @param array<string,mixed> $f @param list<array<string,mixed>> $pages
     */
    public static function save(?int $id, array $f, array $pages, ?int $userId): int
    {
        $old = $id ? self::find((int) $id) : null;
        $wanted = trim((string) ($f['slug'] ?? ''));
        $slug = $old !== null ? (string) $old['slug'] : '';
        if ($old !== null && $wanted !== '' && slugify($wanted) !== $slug) {
            $slug = self::uniqueSlug($wanted, (string) $f['title'], (int) $id);
        } elseif ($old === null && $wanted !== '') {
            $slug = self::uniqueSlug($wanted, (string) $f['title'], 0);
        } elseif ($old === null) {
            $slug = 'pending-' . bin2hex(random_bytes(6));      // replaced by {title}-{id} right after the insert
        }
        $cover = trim((string) ($f['poster_portrait'] ?? '')) ?: trim((string) ($f['cover_image'] ?? ''));
        $tags = implode(', ', self::tagList((string) ($f['tags'] ?? '')));
        $f['tags'] = $tags;
        $hash = self::contentHash($f, $pages);
        $params = [
            ':title' => mb_substr(trim((string) $f['title']), 0, 200), ':slug' => $slug, ':sub' => (string) ($f['sub'] ?? '') ?: null,
            ':cover' => $cover ?: null, ':slides' => (string) json_encode(array_values($pages), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':feat' => !empty($f['is_featured']) ? 1 : 0, ':mt' => (string) ($f['meta_title'] ?? '') ?: null, ':md' => (string) ($f['meta_desc'] ?? '') ?: null,
            ':cat' => (int) ($f['category_id'] ?? 0) ?: null, ':au' => (int) ($f['author_id'] ?? 0) ?: $userId, ':lang' => (string) ($f['language'] ?? '') ?: null,
            ':pp' => (string) ($f['poster_portrait'] ?? '') ?: null, ':ps' => (string) ($f['poster_square'] ?? '') ?: null, ':pl' => (string) ($f['poster_landscape'] ?? '') ?: null,
            ':logo' => (string) ($f['publisher_logo'] ?? '') ?: null, ':tpl' => array_key_exists((string) ($f['template'] ?? ''), self::TEMPLATES) ? (string) $f['template'] : null,
            ':aud' => (string) ($f['background_audio'] ?? '') ?: null, ':rob' => ($f['robots'] ?? '') === 'noindex' ? 'noindex' : null,
            ':can' => (string) ($f['canonical_url'] ?? '') ?: null, ':tags' => $tags !== '' ? $tags : null,
            ':live' => in_array($f['live_mode'] ?? 'off', ['off', 'live', 'ended'], true) ? (string) $f['live_mode'] : 'off', ':poll' => max(15, min(600, (int) ($f['live_poll'] ?? 30))),
        ];
        $changed = $old === null || (string) ($old['content_hash'] ?? '') !== $hash;
        if ($old !== null) {
            Database::execute(
                'UPDATE web_stories SET title = :title, slug = :slug, sub = :sub, cover_image = :cover, slides = :slides, is_featured = :feat, meta_title = :mt, meta_desc = :md,
                        category_id = :cat, author_id = :au, language = :lang, poster_portrait = :pp, poster_square = :ps, poster_landscape = :pl, publisher_logo = :logo,
                        template = :tpl, background_audio = :aud, robots = :rob, canonical_url = :can, tags = :tags, live_mode = :live, live_poll = :poll, content_hash = :hash'
                . ($changed ? ', modified_at = NOW(), amp_status = NULL, amp_report = NULL, amp_hash = NULL, amp_checked_at = NULL, report = NULL, report_at = NULL' : '') . '
                  WHERE id = :id',
                $params + [':hash' => $hash, ':id' => $id]
            );
            if ($slug !== (string) $old['slug'] && $old['published_at'] !== null && in_array($old['status'], ['published', 'archived', 'scheduled'], true)) {
                Database::execute('REPLACE INTO story_redirects (old_slug, story_id, created_at) VALUES (:o, :i, NOW())', [':o' => (string) $old['slug'], ':i' => (int) $id]);
            }
            Database::execute('DELETE FROM story_redirects WHERE old_slug = :s', [':s' => $slug]);      // the new address is not an alias of itself
        } else {
            Database::execute(
                "INSERT INTO web_stories (title, slug, sub, cover_image, slides, status, is_featured, position, meta_title, meta_desc, category_id, author_id, language,
                        poster_portrait, poster_square, poster_landscape, publisher_logo, template, background_audio, robots, canonical_url, tags, live_mode, live_poll, content_hash, modified_at, created_at)
                 VALUES (:title, :slug, :sub, :cover, :slides, 'draft', :feat, :pos, :mt, :md, :cat, :au, :lang, :pp, :ps, :pl, :logo, :tpl, :aud, :rob, :can, :tags, :live, :poll, :hash, NOW(), NOW())",
                $params + [':pos' => self::nextPosition(), ':hash' => $hash]
            );
            $id = Database::lastInsertId();
            if ($wanted === '') {
                $base = trim(mb_substr(slugify((string) $f['title']), 0, 80), '-') ?: 'story';
                Database::execute('UPDATE web_stories SET slug = :s WHERE id = :id', [':s' => $base . '-' . $id, ':id' => $id]);
            }
        }
        self::changed((int) $id);
        SeoLog::add('info', 'story_save', 'Story saved: ' . mb_substr((string) $f['title'], 0, 80), ['id' => (int) $id, 'pages' => count($pages), 'content_changed' => $changed]);
        return (int) $id;
    }

    /** Copy a story as a new draft. */
    public static function duplicate(int $id, ?int $userId): int
    {
        $s = self::find($id);
        if ($s === null) {
            return 0;
        }
        $f = $s;
        $f['title'] = 'Copy of ' . $s['title'];
        $f['slug'] = '';
        $f['is_featured'] = 0;
        $f['live_mode'] = 'off';
        $new = self::save(null, $f, self::pages($s), $userId ?? (int) $s['author_id']);
        SeoLog::add('info', 'story_duplicate', 'Story duplicated: ' . mb_substr((string) $s['title'], 0, 80), ['from' => $id, 'to' => $new]);
        return $new;
    }

    /** Where an old address now lives: the story's current slug, or null. */
    public static function redirectTarget(string $oldSlug): ?string
    {
        $r = Database::selectOne(
            "SELECT s.slug FROM story_redirects r JOIN web_stories s ON s.id = r.story_id WHERE r.old_slug = :o AND s.status = 'published' AND s.published_at <= NOW()",
            [':o' => $oldSlug]
        );
        return $r === null ? null : (string) $r['slug'];
    }

    /* ===================== tags, trending, related ===================== */

    public static function tagSlug(string $tag): string
    {
        return slugify($tag);
    }

    /** @return list<array{name:string,slug:string,n:int}> tags of published stories with counts */
    public static function tagsInUse(int $limit = 40): array
    {
        $count = [];
        foreach (Database::select('SELECT s.tags FROM web_stories s WHERE ' . self::PUB . " AND s.tags IS NOT NULL AND s.tags <> ''") as $r) {
            foreach (self::tagList((string) $r['tags']) as $t) {
                $k = self::tagSlug($t);
                if ($k === '') { continue; }
                $count[$k] = ['name' => $count[$k]['name'] ?? $t, 'slug' => $k, 'n' => ($count[$k]['n'] ?? 0) + 1];
            }
        }
        usort($count, static fn (array $a, array $b): int => $b['n'] <=> $a['n'] ?: strcmp($a['name'], $b['name']));
        return array_slice(array_values($count), 0, $limit);
    }

    public static function byTag(string $slug, int $limit, int $offset = 0): array
    {
        $out = [];
        foreach (self::published(500) as $s) {
            $row = Database::selectOne('SELECT tags FROM web_stories WHERE id = :id', [':id' => (int) $s['id']]);
            foreach (self::tagList((string) ($row['tags'] ?? '')) as $t) {
                if (self::tagSlug($t) === $slug) { $out[] = $s; break; }
            }
        }
        return array_slice($out, $offset, $limit);
    }

    /** Most viewed among stories published in the last 30 days (views are counted by this site only). */
    public static function trending(int $limit = 6): array
    {
        return Database::select(
            'SELECT ' . self::COLS . ', c.name AS category_name, c.slug AS category_slug FROM web_stories s LEFT JOIN categories c ON c.id = s.category_id
              WHERE ' . self::PUB . ' AND s.published_at >= (NOW() - INTERVAL 30 DAY) AND s.views > 0 ORDER BY s.views DESC, s.published_at DESC LIMIT ' . max(1, min(20, $limit))
        );
    }

    /** Stories like this one: same category first, then shared tags, then newest. */
    public static function related(array $story, int $limit = 4): array
    {
        $rows = Database::select(
            'SELECT ' . self::COLS . ', c.name AS category_name, c.slug AS category_slug FROM web_stories s LEFT JOIN categories c ON c.id = s.category_id
              WHERE ' . self::PUB . ' AND s.id <> :id ORDER BY (s.category_id <=> :cat) DESC, s.published_at DESC LIMIT 30',
            [':id' => (int) $story['id'], ':cat' => $story['category_id'] ?? null]
        );
        return array_slice($rows, 0, max(1, $limit));
    }

    /** Anything public may have changed: refresh sitemaps and caches. */
    public static function changed(int $id = 0): void
    {
        SitemapStore::dirty(['story', 'page']);
        Cache::forgetHome();
    }

    /** actions: submit, publish, schedule, unpublish, archive, restore. Returns an error text or ''. */
    public static function apply(int $id, string $action, ?string $when, bool $canPublish): string
    {
        $s = self::find($id);
        if ($s === null) {
            return 'Story not found.';
        }
        $from = (string) $s['status'];
        $needs = ['publish', 'schedule', 'unpublish', 'archive', 'restore'];
        if (in_array($action, $needs, true) && !$canPublish) {
            return 'Publishing needs the "Publish web stories" permission. Send the story for review instead.';
        }
        switch ($action) {
            case 'submit':
                if (!in_array($from, ['draft', 'pending'], true)) { return 'Only a draft can be sent for review.'; }
                Database::execute("UPDATE web_stories SET status = 'pending' WHERE id = :id", [':id' => $id]);
                break;
            case 'publish':
                if (($why = self::gate($s)) !== '') { return $why; }
                Database::execute("UPDATE web_stories SET status = 'published', published_at = COALESCE(published_at, NOW()), modified_at = NOW() WHERE id = :id", [':id' => $id]);
                Gone::remove('/web-stories/' . $s['slug']);
                break;
            case 'schedule':
                $ts = Workflow::parseLocal((string) $when);
                if (!$ts || $ts <= time()) { return 'Choose a future date and time.'; }
                if (($why = self::gate($s)) !== '') { return $why; }
                Database::execute("UPDATE web_stories SET status = 'scheduled', published_at = :t WHERE id = :id", [':t' => date('Y-m-d H:i:s', $ts), ':id' => $id]);
                break;
            case 'unpublish':
                Database::execute("UPDATE web_stories SET status = 'draft' WHERE id = :id", [':id' => $id]);
                break;
            case 'archive':
                Database::execute("UPDATE web_stories SET status = 'archived' WHERE id = :id", [':id' => $id]);
                break;
            case 'restore':
                Database::execute("UPDATE web_stories SET status = 'draft' WHERE id = :id", [':id' => $id]);
                break;
            default:
                return 'Unknown action.';
        }
        self::changed($id);
        SeoLog::add('success', 'story_' . $action, 'Story ' . $action . ': ' . mb_substr((string) $s['title'], 0, 80), ['id' => $id, 'from' => $from]);
        return '';
    }

    /**
     * Everything that must pass before a story may go public: fields, pages, media, the official AMP
     * validator (when it can run), amp-story markup, structured data and meta tags. '' when it may publish.
     */
    public static function gate(array $s): string
    {
        $r = StoryReport::run($s, false);
        if ($r['blocking'] === []) {
            return '';
        }
        return 'Not published. Fix ' . count($r['blocking']) . ' problem(s) first (see Checks): ' . implode(' ', array_slice($r['blocking'], 0, 3));
    }

    public static function delete(int $id): void
    {
        $s = self::find($id);
        Database::execute('DELETE FROM web_stories WHERE id = :id', [':id' => $id]);
        SeoLog::add('warning', 'story_delete', 'Story deleted: ' . mb_substr((string) ($s['title'] ?? $id), 0, 80), ['id' => $id, 'was' => $s['status'] ?? '']);
        if ($s !== null && $s['status'] === 'published') {
            Gone::add('/web-stories/' . $s['slug'], 'story deleted');
        }
        self::changed($id);
    }

    /** Scheduled stories whose time has come. @return int published */
    public static function publishDue(): int
    {
        $due = Database::select("SELECT id FROM web_stories WHERE status = 'scheduled' AND published_at <= NOW() LIMIT 50");
        if ($due === []) {
            return 0;
        }
        $n = Database::execute("UPDATE web_stories SET status = 'published', modified_at = NOW() WHERE status = 'scheduled' AND published_at <= NOW()");
        if ($n > 0) {
            self::changed();
        }
        return $n;
    }

    /* ===================== old API kept for callers outside this class ===================== */

    public static function create(array $d): int
    {
        return self::save(null, $d, self::pages(['slides' => is_array($d['slides'] ?? null) ? json_encode($d['slides']) : (string) ($d['slides'] ?? '[]'), 'title' => $d['title'] ?? '']), null);
    }
}
