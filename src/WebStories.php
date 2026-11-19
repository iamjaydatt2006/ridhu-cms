<?php

declare(strict_types=1);

namespace App;

/**
 * Web Stories: real AMP stories (<amp-story>), one public page per story at /web-story/{slug}.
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

    /** Old API: one entry per page with an `img` (background photo or video poster). */
    public static function slides(array $story): array
    {
        $out = [];
        foreach (self::visiblePages($story) as $p) {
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
        if ($u === '' || preg_match('#^https?://#i', $u) || !preg_match('#^/?assets/uploads/[A-Za-z0-9._/-]+$#', $u) || str_contains($u, '..')) {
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
    private const COLS = 's.id, s.title, s.slug, s.sub, s.cover_image, s.slides, s.views, s.published_at, s.modified_at, s.poster_portrait, s.category_id, s.template, s.is_featured, s.live_mode, s.language';

    public static function published(int $limit = 12, int $categoryId = 0, int $offset = 0): array
    {
        $limit = max(1, min(60, $limit));
        return Database::select(
            'SELECT ' . self::COLS . ", c.name AS category_name, c.slug AS category_slug FROM web_stories s LEFT JOIN categories c ON c.id = s.category_id
              WHERE " . self::PUB . ($categoryId > 0 ? ' AND s.category_id = ' . $categoryId : '') . '
              ORDER BY s.published_at DESC, s.id DESC LIMIT ' . $limit . ' OFFSET ' . max(0, $offset)
        );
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
        return base_url('web-story/' . rawurlencode($slug));
    }

    /** Poster used on cards: portrait poster, else cover, else the first page photo. */
    public static function cardImage(array $s): string
    {
        foreach ([(string) ($s['poster_portrait'] ?? ''), (string) ($s['cover_image'] ?? '')] as $u) {
            if (trim($u) !== '') {
                return $u;
            }
        }
        foreach (self::pages($s) as $p) {
            $u = $p['bg_type'] === 'image' ? $p['bg'] : $p['bg_poster'];
            if ($u !== '') {
                return $u;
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
        $r = Database::selectOne("SELECT COUNT(*) AS a, SUM(status = 'published') AS p, SUM(status = 'scheduled') AS s, SUM(status IN ('draft','pending')) AS d FROM web_stories") ?? [];
        return ['' => (int) ($r['a'] ?? 0), 'published' => (int) ($r['p'] ?? 0), 'scheduled' => (int) ($r['s'] ?? 0), 'drafts' => (int) ($r['d'] ?? 0)];
    }

    public static function adminList(string $tab = '', string $q = '', int $limit = 100, int $offset = 0): array
    {
        $where = match ($tab) {
            'published' => "s.status = 'published'", 'scheduled' => "s.status = 'scheduled'", 'drafts' => "s.status IN ('draft','pending')", default => '1=1',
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
        foreach ($pages as $i => $p) {
            $n = 'Page ' . ($i + 1) . ': ';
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
        return ['errors' => $e, 'publish' => $pub];
    }

    private static function safeMedia(string $u, bool $audio = false): bool
    {
        return (bool) preg_match('#^(https://[^\s"<>]+|/?assets/uploads/[A-Za-z0-9._/-]+)$#', $u) && !str_contains($u, '..');
    }

    /** @param array<string,mixed> $f @param list<array<string,mixed>> $pages */
    public static function save(?int $id, array $f, array $pages, ?int $userId): int
    {
        $slug = self::uniqueSlug((string) $f['slug'], (string) $f['title'], (int) $id);
        $cover = trim((string) ($f['poster_portrait'] ?? '')) ?: trim((string) ($f['cover_image'] ?? ''));
        if ($cover === '') {
            foreach ($pages as $p) {
                $u = $p['bg_type'] === 'image' ? $p['bg'] : $p['bg_poster'];
                if ($u !== '') { $cover = $u; break; }
            }
        }
        $params = [
            ':title' => mb_substr(trim((string) $f['title']), 0, 200), ':slug' => $slug, ':sub' => (string) ($f['sub'] ?? '') ?: null,
            ':cover' => $cover ?: null, ':slides' => (string) json_encode(array_values($pages), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':feat' => !empty($f['is_featured']) ? 1 : 0, ':mt' => (string) ($f['meta_title'] ?? '') ?: null, ':md' => (string) ($f['meta_desc'] ?? '') ?: null,
            ':cat' => (int) ($f['category_id'] ?? 0) ?: null, ':au' => (int) ($f['author_id'] ?? 0) ?: $userId, ':lang' => (string) ($f['language'] ?? '') ?: null,
            ':pp' => (string) ($f['poster_portrait'] ?? '') ?: null, ':ps' => (string) ($f['poster_square'] ?? '') ?: null, ':pl' => (string) ($f['poster_landscape'] ?? '') ?: null,
            ':logo' => (string) ($f['publisher_logo'] ?? '') ?: null, ':tpl' => array_key_exists((string) ($f['template'] ?? ''), self::TEMPLATES) ? (string) $f['template'] : null,
            ':aud' => (string) ($f['background_audio'] ?? '') ?: null, ':rob' => ($f['robots'] ?? '') === 'noindex' ? 'noindex' : null,
            ':can' => (string) ($f['canonical_url'] ?? '') ?: null,
            ':live' => in_array($f['live_mode'] ?? 'off', ['off', 'live', 'ended'], true) ? (string) $f['live_mode'] : 'off', ':poll' => max(15, min(600, (int) ($f['live_poll'] ?? 30))),
        ];
        if ($id) {
            Database::execute(
                'UPDATE web_stories SET title = :title, slug = :slug, sub = :sub, cover_image = :cover, slides = :slides, is_featured = :feat, meta_title = :mt, meta_desc = :md,
                        category_id = :cat, author_id = :au, language = :lang, poster_portrait = :pp, poster_square = :ps, poster_landscape = :pl, publisher_logo = :logo,
                        template = :tpl, background_audio = :aud, robots = :rob, canonical_url = :can, live_mode = :live, live_poll = :poll,
                        modified_at = NOW(), amp_status = NULL, amp_report = NULL, amp_hash = NULL, amp_checked_at = NULL, updated_at = NOW()
                  WHERE id = :id',
                $params + [':id' => $id]
            );
        } else {
            Database::execute(
                "INSERT INTO web_stories (title, slug, sub, cover_image, slides, status, is_featured, position, meta_title, meta_desc, category_id, author_id, language,
                        poster_portrait, poster_square, poster_landscape, publisher_logo, template, background_audio, robots, canonical_url, live_mode, live_poll, modified_at, created_at)
                 VALUES (:title, :slug, :sub, :cover, :slides, 'draft', :feat, :pos, :mt, :md, :cat, :au, :lang, :pp, :ps, :pl, :logo, :tpl, :aud, :rob, :can, :live, :poll, NOW(), NOW())",
                $params + [':pos' => self::nextPosition()]
            );
            $id = Database::lastInsertId();
        }
        self::changed((int) $id);
        SeoLog::add('info', 'story_save', ($id === null ? 'Story saved: ' : 'Story saved: ') . mb_substr((string) $f['title'], 0, 80), ['id' => (int) $id, 'pages' => count($pages)]);
        return (int) $id;
    }

    /** Anything public may have changed: refresh sitemaps and caches. */
    public static function changed(int $id = 0): void
    {
        SitemapStore::dirty(['story', 'page']);
        Cache::forget('home_data_v1');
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
                $chk = self::validate($s, self::pages($s));
                if ($chk['errors'] !== [] || $chk['publish'] !== []) { return 'Fix first: ' . implode(' ', array_slice(array_merge($chk['errors'], $chk['publish']), 0, 3)); }
                Database::execute("UPDATE web_stories SET status = 'published', published_at = COALESCE(published_at, NOW()), modified_at = NOW() WHERE id = :id", [':id' => $id]);
                Gone::remove('/web-story/' . $s['slug']);
                break;
            case 'schedule':
                $ts = Workflow::parseLocal((string) $when);
                if (!$ts || $ts <= time()) { return 'Choose a future date and time.'; }
                $chk = self::validate($s, self::pages($s));
                if ($chk['errors'] !== [] || $chk['publish'] !== []) { return 'Fix first: ' . implode(' ', array_slice(array_merge($chk['errors'], $chk['publish']), 0, 3)); }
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

    public static function delete(int $id): void
    {
        $s = self::find($id);
        Database::execute('DELETE FROM web_stories WHERE id = :id', [':id' => $id]);
        SeoLog::add('warning', 'story_delete', 'Story deleted: ' . mb_substr((string) ($s['title'] ?? $id), 0, 80), ['id' => $id, 'was' => $s['status'] ?? '']);
        if ($s !== null && $s['status'] === 'published') {
            Gone::add('/web-story/' . $s['slug'], 'story deleted');
        }
        self::changed($id);
    }

    /** Scheduled stories whose time has come. @return int published */
    public static function publishDue(): int
    {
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
