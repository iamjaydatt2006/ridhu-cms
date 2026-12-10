<?php

declare(strict_types=1);

namespace App;

/**
 * Live blogs: an article of type "live_blog" (so it keeps the article's URL, category, tags,
 * SEO fields, workflow, sitemap and feed entries) plus a stream of short updates.
 *
 *   live_blogs   one row per live blog: coverage times, state, refresh interval, revision counter
 *   live_updates the updates. published_at is set once, when an update first goes public, and is
 *                never changed by an edit; edits set modified_at.
 *
 * Every public change (publish, edit, pin, delete) raises live_blogs.rev and stamps the update with
 * that number, so a reader's browser asks "what changed since rev N?" and gets only that.
 */
final class LiveBlogs
{
    public const TYPES = [
        'latest'     => 'Latest',
        'breaking'   => 'Breaking',
        'important'  => 'Important',
        'analysis'   => 'Analysis',
        'statement'  => 'Official statement',
        'photo'      => 'Photo update',
        'video'      => 'Video update',
        'correction' => 'Correction',
    ];

    /** Coverage states as editors see them. "Draft" is the live blog's own article status (not published yet). */
    public const STATES = ['upcoming' => 'Scheduled', 'live' => 'Live', 'paused' => 'Paused', 'ended' => 'Completed'];

    /** The same states as readers see them. */
    public const PUBLIC_STATES = ['upcoming' => 'Upcoming', 'live' => 'Live', 'paused' => 'Paused', 'ended' => 'Coverage ended'];

    /** Statuses of the admin list: the article status (draft) combined with the coverage state. */
    public const LIST_STATUSES = ['draft' => 'Draft', 'scheduled' => 'Scheduled', 'live' => 'Live', 'paused' => 'Paused', 'completed' => 'Completed'];

    public const UPDATE_STATUSES = ['draft' => 'Draft', 'pending' => 'Waiting for approval', 'scheduled' => 'Scheduled', 'published' => 'Published', 'deleted' => 'Deleted'];

    /* ===================== settings ===================== */

    /** @return array{refresh:int,schema_max:int,page_size:int,polling:bool} */
    public static function settings(): array
    {
        $g = static fn (string $k, string $d): string => (string) (Settings::raw('live_' . $k) ?? $d);
        $pick = static fn (string $k, array $allowed, string $d): string => in_array($g($k, $d), $allowed, true) ? $g($k, $d) : $d;
        return [
            'refresh'    => max(10, min(600, (int) $g('refresh', '30'))),
            'schema_max' => max(1, min(200, (int) $g('schema_max', '50'))),
            'page_size'  => max(5, min(100, (int) $g('page_size', '20'))),
            'polling'    => $g('polling', '1') === '1',
            'default_order'     => $pick('default_order', ['newest', 'oldest'], 'newest'),      // new live blogs
            'completed_order'   => $pick('completed_order', ['same', 'oldest'], 'same'),       // once coverage has ended
            'time_display'      => $pick('time_display', ['site', 'reader'], 'site'),          // update times: site time zone or the reader's
            'show_author'       => $g('show_author', '1') === '1',                             // "By …" under each update
            'auto_start'        => $g('auto_start', '1') === '1',                              // Scheduled → Live at the start time (cron)
            'badge_default'     => $g('badge_default', '1') === '1',
            'badge_style'       => $pick('badge_style', ['red', 'brand'], 'red'),
            'notify_default'    => $g('notify_default', '0') === '1',
            'index_per_page'    => max(6, min(48, (int) $g('index_per_page', '12'))),
            'completed_display' => $pick('completed_display', ['show', 'hide'], 'show'),     // "Recently completed" on /live/
            'index_title'       => mb_substr(trim($g('index_title', 'Live Updates')), 0, 70) ?: 'Live Updates',
            'index_description' => mb_substr(trim($g('index_description', '')), 0, 200),
        ];
    }

    /** Validate and save the Settings form (admins). @return list<string> errors (nothing saved when not empty) */
    public static function saveSettings(array $in): array
    {
        $errors = [];
        $int = static function (string $k, int $min, int $max, string $label) use ($in, &$errors): string {
            $v = trim((string) ($in[$k] ?? ''));
            if (!preg_match('/^\d{1,4}$/', $v) || (int) $v < $min || (int) $v > $max) { $errors[] = "$label must be a whole number from $min to $max."; return ''; }
            return (string) (int) $v;
        };
        $one = static function (string $k, array $allowed, string $label) use ($in, &$errors): string {
            $v = (string) ($in[$k] ?? '');
            if (!in_array($v, $allowed, true)) { $errors[] = "Choose a valid value for $label."; return ''; }
            return $v;
        };
        $title = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($in['index_title'] ?? ''))));
        $desc  = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($in['index_description'] ?? ''))));
        if ($title === '' || mb_strlen($title) > 70) { $errors[] = 'The Live Updates page title needs 1 to 70 characters.'; }
        if (mb_strlen($desc) > 200) { $errors[] = 'The Live Updates page description can have at most 200 characters.'; }
        $v = [
            'live_refresh' => $int('refresh', 10, 600, 'The check interval'), 'live_page_size' => $int('page_size', 5, 100, 'Updates per page'),
            'live_schema_max' => $int('schema_max', 1, 200, 'Updates in structured data'), 'live_index_per_page' => $int('index_per_page', 6, 48, 'Live blogs per page'),
            'live_default_order' => $one('default_order', ['newest', 'oldest'], 'the default order'), 'live_completed_order' => $one('completed_order', ['same', 'oldest'], 'the order of completed coverage'),
            'live_time_display' => $one('time_display', ['site', 'reader'], 'the time display'), 'live_badge_style' => $one('badge_style', ['red', 'brand'], 'the badge colour'),
            'live_completed_display' => $one('completed_display', ['show', 'hide'], 'completed coverage on Live Updates'),
            'live_polling' => !empty($in['polling']) ? '1' : '0', 'live_show_author' => !empty($in['show_author']) ? '1' : '0', 'live_auto_start' => !empty($in['auto_start']) ? '1' : '0',
            'live_badge_default' => !empty($in['badge_default']) ? '1' : '0', 'live_notify_default' => !empty($in['notify_default']) ? '1' : '0',
            'live_index_title' => $title, 'live_index_description' => $desc,
        ];
        if ($errors !== []) { return $errors; }
        Settings::setMany($v);
        SitemapStore::dirty(['page']);                        // the Live Updates page is in the page sitemap
        return [];
    }

    /* ===================== live blog meta ===================== */

    /** @return array<string,mixed> coverage details with defaults (no row yet = defaults) */
    public static function meta(int $articleId): array
    {
        $row = $articleId > 0 ? Database::selectOne('SELECT * FROM live_blogs WHERE article_id = :a', [':a' => $articleId]) : null;
        return ($row ?? []) + [
            'article_id' => $articleId, 'coverage_start' => null, 'coverage_end_expected' => null, 'coverage_end' => null,
            'state' => 'upcoming', 'refresh_seconds' => null, 'location' => '', 'language' => '', 'team' => '', 'related' => '',
            'show_badge' => self::settings()['badge_default'] ? 1 : 0, 'rev' => 0, 'title' => '', 'description' => '', 'default_order' => self::settings()['default_order'],
            'auto_publish' => 1, 'notify' => self::settings()['notify_default'] ? 1 : 0,
        ];
    }

    /**
     * Save coverage fields from the article editor. Returns error messages (empty = saved).
     * @param array<string,mixed> $in
     */
    public static function saveMeta(int $articleId, array $in): array
    {
        $errors = [];
        $dt = static function (string $v): ?string {
            $v = trim($v);
            if ($v === '') {
                return null;
            }
            $ts = Workflow::parseLocal($v);
            return $ts ? date('Y-m-d H:i:s', $ts) : null;
        };
        $start = $dt((string) ($in['coverage_start'] ?? ''));
        $exp   = $dt((string) ($in['coverage_end_expected'] ?? ''));
        $end   = $dt((string) ($in['coverage_end'] ?? ''));
        $state = array_key_exists((string) ($in['state'] ?? ''), self::STATES) ? (string) $in['state'] : 'upcoming';
        if ($start !== null && $exp !== null && strtotime($exp) < strtotime($start)) {
            $errors[] = 'The expected end of coverage is before its start.';
        }
        if ($state === 'ended' && $end === null) {
            $end = date('Y-m-d H:i:s');          // ending coverage records when it ended
        }
        if ($state !== 'ended') {
            $end = null;
        }
        if ($start !== null && $end !== null && strtotime($end) < strtotime($start)) {
            $errors[] = 'Coverage cannot end before it starts.';
        }
        $refresh = trim((string) ($in['refresh_seconds'] ?? ''));
        $refresh = $refresh === '' ? null : max(10, min(600, (int) $refresh));
        $lang = trim((string) ($in['language'] ?? ''));
        if ($lang !== '' && !preg_match('/^[a-z]{2,3}(-[A-Za-z]{2,4})?$/', $lang)) {
            $errors[] = 'Language must be a code such as en, hi or en-IN.';
        }
        $related = implode(',', array_slice(array_values(array_unique(array_filter(array_map('intval', preg_split('/[\s,]+/', (string) ($in['related'] ?? '')) ?: []), static fn (int $i): bool => $i > 0 && $i !== $articleId))), 0, 10));
        // legacy column (user ids, before editorial teams): kept as it is unless a caller still sends it
        $team = array_key_exists('team', $in)
            ? implode(',', array_slice(array_values(array_unique(array_filter(array_map('intval', is_array($in['team']) ? $in['team'] : explode(',', (string) $in['team']))))), 0, 20))
            : (string) (self::meta($articleId)['team'] ?? '');
        $title = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($in['title'] ?? '')))), 0, 200);
        $desc  = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($in['description'] ?? '')))), 0, 500);
        $order = ($in['default_order'] ?? '') === 'oldest' ? 'oldest' : 'newest';
        if ($errors !== []) {
            return $errors;
        }
        $old = self::meta($articleId);
        Database::execute(
            'INSERT INTO live_blogs (article_id, title, description, coverage_start, coverage_end_expected, coverage_end, state, refresh_seconds, default_order, auto_publish, notify,
                                     location, language, team, related, show_badge, rev, updated_at)
             VALUES (:a, :ti, :de, :s, :x, :e, :st, :r, :o, :ap, :n, :loc, :lang, :team, :rel, :b, 0, NOW())
             ON DUPLICATE KEY UPDATE title = VALUES(title), description = VALUES(description), coverage_start = VALUES(coverage_start), coverage_end_expected = VALUES(coverage_end_expected),
               coverage_end = VALUES(coverage_end), state = VALUES(state), refresh_seconds = VALUES(refresh_seconds), default_order = VALUES(default_order),
               auto_publish = VALUES(auto_publish), notify = VALUES(notify), location = VALUES(location),
               language = VALUES(language), team = VALUES(team), related = VALUES(related), show_badge = VALUES(show_badge), updated_at = NOW()',
            [':a' => $articleId, ':ti' => $title !== '' ? $title : null, ':de' => $desc !== '' ? $desc : null, ':s' => $start, ':x' => $exp, ':e' => $end, ':st' => $state, ':r' => $refresh,
             ':o' => $order, ':ap' => !empty($in['auto_publish']) ? 1 : 0, ':n' => !empty($in['notify']) ? 1 : 0,
             ':loc' => mb_substr(trim((string) ($in['location'] ?? '')), 0, 120), ':lang' => $lang, ':team' => $team, ':rel' => $related,
             ':b' => !empty($in['show_badge']) ? 1 : 0]
        );
        if ($old['state'] !== $state || (string) $old['coverage_end'] !== (string) $end || (string) ($old['title'] ?? '') !== $title) {
            self::bump($articleId);               // readers' pages learn the new state on their next poll
        }
        return [];
    }

    /**
     * Raise the revision counter and return the new value. Must be called inside a transaction to be race-free.
     * $content = false for changes that only move updates around (the story's modified time stays).
     */
    private static function bump(int $articleId, bool $content = true): int
    {
        Database::execute('INSERT INTO live_blogs (article_id, rev, updated_at) VALUES (:a, 1, NOW()) ON DUPLICATE KEY UPDATE rev = rev + 1, updated_at = NOW()', [':a' => $articleId]);
        if ($content) {
            // The story itself changed: sitemaps, Google News and feeds use modified_at.
            Database::execute("UPDATE articles SET modified_at = NOW() WHERE id = :a AND status = 'published'", [':a' => $articleId]);
            SitemapStore::dirtyArticle($articleId);
        }
        Cache::forgetHome();
        return (int) Database::scalar('SELECT rev FROM live_blogs WHERE article_id = :a', [':a' => $articleId]);
    }

    /* ===================== reading ===================== */

    private const COLS = 'u.id, u.article_id, u.type, u.heading, u.body, u.image, u.image_alt, u.image_caption, u.image_credit, u.video_url,
                          u.source_url, u.source_label, u.is_pinned, u.is_important, u.status, u.published_at, u.modified_at, u.rev, u.sort_key, u.push_id,
                          u.author_id, COALESCE(NULLIF(us.name, \'\'), us.username) AS author_name, us.username AS author_username';

    /**
     * Published updates. Pinned ones are returned separately so a pinned update is shown once.
     * @return array{pinned:list<array>,items:list<array>,more:bool,total:int}
     */
    public static function feed(int $articleId, string $order = 'newest', int $offset = 0, ?int $limit = null): array
    {
        $limit = $limit ?? self::settings()['page_size'];
        $dir = $order === 'oldest' ? 'ASC' : 'DESC';
        $pinned = $offset === 0 ? Database::select(
            'SELECT ' . self::COLS . " FROM live_updates u LEFT JOIN users us ON us.id = u.author_id
              WHERE u.article_id = :a AND u.status = 'published' AND u.is_pinned = 1 ORDER BY u.sort_key DESC, u.id DESC LIMIT 5",
            [':a' => $articleId]
        ) : [];
        $rows = Database::select(
            'SELECT ' . self::COLS . " FROM live_updates u LEFT JOIN users us ON us.id = u.author_id
              WHERE u.article_id = :a AND u.status = 'published' AND u.is_pinned = 0
              ORDER BY u.sort_key {$dir}, u.id {$dir} LIMIT " . ($limit + 1) . ' OFFSET ' . max(0, $offset),
            [':a' => $articleId]
        );
        return [
            'pinned' => $pinned,
            'items'  => array_slice($rows, 0, $limit),
            'more'   => count($rows) > $limit,
            'total'  => self::countPublished($articleId),
        ];
    }

    /* ================================================================== public listing (/live/) */

    /** A live blog readers may open: a published story whose publication time has come (drafts never). */
    public const PUBLIC_SQL = "a.type = 'live_blog' AND a.status = 'published' AND a.published_at <= NOW() AND a.slug <> ''";

    /** Reader filters on /live/: status => coverage states. */
    public const PUBLIC_FILTERS = ['live' => ['live', 'paused'], 'scheduled' => ['upcoming'], 'completed' => ['ended']];

    /** Reader sorts on /live/ (allowlist: key => ORDER BY). */
    public const PUBLIC_SORTS = [
        'updated' => ['Recently updated', 'last_update DESC, a.id DESC'],
        'start'   => ['Newest coverage', 'start_at DESC, a.id DESC'],
        'oldest'  => ['Oldest coverage', 'start_at ASC, a.id ASC'],
        'title'   => ['Title (A–Z)', 'a.title ASC, a.id ASC'],
    ];

    private const PUBLIC_COLS = "a.id, a.title, a.slug, a.subtitle, a.featured_image, a.image_alt, a.published_at, a.modified_at, a.type, a.robots,
        COALESCE(l.state, 'upcoming') AS state, l.title AS coverage_title, l.description AS coverage_desc, l.coverage_start, l.coverage_end, l.location,
        COALESCE(l.show_badge, 1) AS show_badge, u.name AS author_name, u.username AS author_username, u.avatar AS author_avatar,
        COALESCE(l.coverage_start, a.published_at) AS start_at,
        (SELECT COUNT(*) FROM live_updates x WHERE x.article_id = a.id AND x.status = 'published') AS updates_n,
        GREATEST(COALESCE((SELECT MAX(GREATEST(x.published_at, COALESCE(x.modified_at, x.published_at))) FROM live_updates x WHERE x.article_id = a.id AND x.status = 'published'), a.published_at),
                 COALESCE(a.published_at, a.created_at)) AS last_update";

    /** @return array{0:string,1:array<string,mixed>} */
    private static function publicWhere(array $f): array
    {
        $w = [self::PUBLIC_SQL];
        $p = [];
        $q = mb_substr(trim((string) ($f['q'] ?? '')), 0, 100);
        if ($q !== '') {
            $w[] = '(a.title LIKE :q OR l.title LIKE :q2 OR a.subtitle LIKE :q3)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $p += [':q' => $like, ':q2' => $like, ':q3' => $like];
        }
        $st = (string) ($f['status'] ?? '');
        if (isset(self::PUBLIC_FILTERS[$st])) {
            $w[] = "COALESCE(l.state, 'upcoming') IN ('" . implode("','", self::PUBLIC_FILTERS[$st]) . "')";   // constants, not input
        }
        return [implode(' AND ', $w), $p];
    }

    public static function publicCount(array $f = []): int
    {
        [$w, $p] = self::publicWhere($f);
        return (int) Database::scalar("SELECT COUNT(*) FROM articles a LEFT JOIN live_blogs l ON l.article_id = a.id WHERE $w", $p);
    }

    /** One page of public live blogs (cards for /live/), with editorial team names. */
    public static function publicList(array $f, int $limit, int $offset, string $sort = 'updated'): array
    {
        [$w, $p] = self::publicWhere($f);
        $order = (self::PUBLIC_SORTS[$sort] ?? self::PUBLIC_SORTS['updated'])[1];
        $rows = Database::select('SELECT ' . self::PUBLIC_COLS . " FROM articles a LEFT JOIN live_blogs l ON l.article_id = a.id LEFT JOIN users u ON u.id = a.author_id
            WHERE $w ORDER BY $order LIMIT " . max(1, min(100, $limit)) . ' OFFSET ' . max(0, $offset), $p);
        $teams = EditorialTeams::namesFor(array_column($rows, 'id'));
        foreach ($rows as &$r) { $r['teams'] = $teams[(int) $r['id']] ?? []; }
        return $rows;
    }

    /** @return array{live:int,scheduled:int,completed:int,all:int} */
    public static function publicCounts(): array
    {
        $r = Database::selectOne("SELECT COUNT(*) AS n, SUM(COALESCE(l.state, 'upcoming') IN ('live','paused')) AS live, SUM(COALESCE(l.state, 'upcoming') = 'upcoming') AS sch,
                SUM(l.state = 'ended') AS done FROM articles a LEFT JOIN live_blogs l ON l.article_id = a.id WHERE " . self::PUBLIC_SQL) ?? [];
        return ['live' => (int) ($r['live'] ?? 0), 'scheduled' => (int) ($r['sch'] ?? 0), 'completed' => (int) ($r['done'] ?? 0), 'all' => (int) ($r['n'] ?? 0)];
    }

    public static function countPublished(int $articleId): int
    {
        return (int) Database::scalar("SELECT COUNT(*) FROM live_updates WHERE article_id = :a AND status = 'published'", [':a' => $articleId]);
    }

    /**
     * Published updates that sit in the paged timeline. Pinned updates are shown separately on
     * page 1 (see feed()), so the numbered pages are counted over the unpinned ones only —
     * otherwise a blog with pinned updates would claim a last page that doesn't exist.
     */
    public static function countPaged(int $articleId): int
    {
        return (int) Database::scalar("SELECT COUNT(*) FROM live_updates WHERE article_id = :a AND status = 'published' AND is_pinned = 0", [':a' => $articleId]);
    }

    /** Most recent published updates for structured data (newest first). */
    public static function forSchema(int $articleId): array
    {
        return Database::select(
            'SELECT ' . self::COLS . " FROM live_updates u LEFT JOIN users us ON us.id = u.author_id
              WHERE u.article_id = :a AND u.status = 'published' ORDER BY u.published_at DESC, u.id DESC LIMIT " . self::settings()['schema_max'],
            [':a' => $articleId]
        );
    }

    /**
     * The LiveBlogPosting node exactly as the public page will print it, with a list of problems found.
     * Drafts are included in the preview only through the live blog itself; unpublished updates never are.
     * @return array{node:?array,issues:list<array{level:string,text:string}>}
     */
    public static function schemaPreview(array $article): array
    {
        $full = Articles::findBySlugAnyStatus((string) $article['slug']);
        if ($full === null) {
            return ['node' => null, 'issues' => [['level' => 'error', 'text' => 'The live blog could not be loaded.']]];
        }
        $id = (int) $full['id'];
        $meta = Seo::forArticle($full, [], [(string) ($full['category_name'] ?? '')], [], true, null, ['meta' => self::meta($id), 'updates' => self::forSchema($id), 'last' => self::lastChange($id)]);
        $node = null;
        foreach ($meta['graph'] as $n) {
            if (($n['@type'] ?? '') === 'LiveBlogPosting') {
                $node = $n;
            }
        }
        $issues = [];
        if ($node === null) {
            return ['node' => null, 'issues' => [['level' => 'error', 'text' => 'No LiveBlogPosting was generated.']]];
        }
        foreach (['headline', 'datePublished', 'dateModified', 'coverageStartTime', 'author', 'publisher', 'liveBlogUpdate'] as $k) {
            if (empty($node[$k])) {
                $issues[] = ['level' => $k === 'liveBlogUpdate' ? 'warning' : 'error', 'text' => 'Missing "' . $k . '"' . ($k === 'liveBlogUpdate' ? ' (no published updates yet)' : '') . '.'];
            }
        }
        if (($full['status'] ?? '') !== 'published') {
            $issues[] = ['level' => 'warning', 'text' => 'The live blog is not published, so search engines cannot see this markup yet.'];
        }
        if (empty($full['featured_image'])) {
            $issues[] = ['level' => 'warning', 'text' => 'No featured image: Google recommends an image for live blog posts.'];
        }
        $n = count((array) ($node['liveBlogUpdate'] ?? []));
        if ($n >= self::settings()['schema_max']) {
            $issues[] = ['level' => 'warning', 'text' => 'Only the newest ' . $n . ' updates are included in the markup (Live blog settings).'];
        }
        if (self::meta($id)['state'] === 'live' && empty($node['coverageEndTime'])) {
            $issues[] = ['level' => 'warning', 'text' => 'Coverage is live and no end time is set. Add an expected end time.'];
        }
        return ['node' => $node, 'issues' => $issues];
    }

    /** Time of the newest public change (an update published or edited), or null. */
    public static function lastChange(int $articleId): ?string
    {
        $v = Database::scalar("SELECT MAX(GREATEST(published_at, COALESCE(modified_at, published_at))) FROM live_updates WHERE article_id = :a AND status = 'published'", [':a' => $articleId]);
        return $v ? (string) $v : null;
    }

    /**
     * What changed after revision $since: updates to add or replace, ids to remove.
     * @return array{rev:int,state:string,changed:list<array>,removed:list<int>}
     */
    public static function changes(int $articleId, int $since): array
    {
        $meta = self::meta($articleId);
        if ((int) $meta['rev'] <= $since) {
            return ['rev' => (int) $meta['rev'], 'state' => (string) $meta['state'], 'changed' => [], 'removed' => []];
        }
        $rows = Database::select(
            'SELECT ' . self::COLS . ' FROM live_updates u LEFT JOIN users us ON us.id = u.author_id
              WHERE u.article_id = :a AND u.rev > :r ORDER BY u.published_at ASC, u.id ASC LIMIT 200',
            [':a' => $articleId, ':r' => $since]
        );
        $changed = $removed = [];
        foreach ($rows as $r) {
            if ($r['status'] === 'published') {
                $changed[] = $r;
            } else {
                $removed[] = (int) $r['id'];     // unpublished or deleted since: take it off the page
            }
        }
        return ['rev' => (int) $meta['rev'], 'state' => (string) $meta['state'], 'changed' => $changed, 'removed' => $removed];
    }

    /* ===================== admin ===================== */

    /** @return list<array> live blogs with coverage state and counts, filtered by an admin tab */
    public static function adminList(string $tab = ''): array
    {
        $where = match ($tab) {
            'active'    => "a.status = 'published' AND COALESCE(l.state, 'upcoming') IN ('live','paused')",
            'scheduled' => "(a.status = 'scheduled' OR (a.status = 'published' AND COALESCE(l.state, 'upcoming') = 'upcoming'))",
            'drafts'    => "a.status IN ('draft','pending','approved','rejected')",
            'completed' => "(COALESCE(l.state, '') = 'ended' OR a.status = 'archived')",
            default     => "a.status <> 'trash'",
        };
        return Database::select(
            "SELECT a.id, a.title, a.slug, a.status, a.published_at, a.modified_at, a.author_id, u.name AS author,
                    COALESCE(l.state, 'upcoming') AS state, l.coverage_start, l.coverage_end,
                    (SELECT COUNT(*) FROM live_updates x WHERE x.article_id = a.id AND x.status = 'published') AS published_n,
                    (SELECT COUNT(*) FROM live_updates x WHERE x.article_id = a.id AND x.status IN ('draft','pending','scheduled')) AS waiting_n,
                    (SELECT MAX(x.published_at) FROM live_updates x WHERE x.article_id = a.id AND x.status = 'published') AS last_update
               FROM articles a LEFT JOIN live_blogs l ON l.article_id = a.id LEFT JOIN users u ON u.id = a.author_id
              WHERE a.type = 'live_blog' AND {$where}
              ORDER BY COALESCE(a.published_at, a.created_at) DESC LIMIT 200"
        );
    }

    /** @return array<string,int> */
    public static function adminCounts(): array
    {
        $out = [];
        foreach (['', 'active', 'scheduled', 'drafts', 'completed'] as $t) {
            $out[$t] = count(self::adminList($t));
        }
        return $out;
    }

    /**
     * All updates of one live blog except deleted ones: work in progress (drafts, waiting, scheduled) first,
     * then pinned, then the published ones in their display order (newest position first).
     */
    public static function adminUpdates(int $articleId, bool $withDeleted = false): array
    {
        return Database::select(
            'SELECT ' . self::COLS . ', u.created_at, u.scheduled_for FROM live_updates u LEFT JOIN users us ON us.id = u.author_id
              WHERE u.article_id = :a' . ($withDeleted ? '' : " AND u.status <> 'deleted'") . "
              ORDER BY u.status = 'published', u.is_pinned DESC, IF(u.status = 'published', u.sort_key, UNIX_TIMESTAMP(COALESCE(u.scheduled_for, u.created_at)) * 1000) DESC, u.id DESC",
            [':a' => $articleId]
        );
    }

    /* ===================== admin list (News → Live Blogs) ===================== */

    /** SQL for the list status (see LIST_STATUSES); aliases a = articles, l = live_blogs. */
    public const LIST_STATUS_SQL = "CASE WHEN a.status IN ('draft','pending','approved','rejected') THEN 'draft'
                                          WHEN a.status = 'archived' OR l.state = 'ended' THEN 'completed'
                                          WHEN a.status = 'scheduled' OR COALESCE(l.state, 'upcoming') = 'upcoming' THEN 'scheduled'
                                          ELSE l.state END";

    /**
     * WHERE clause for the admin list filters: q (title or ID), status (LIST_STATUSES), from / to (Y-m-d, creation date).
     * Contributors see the live blogs they wrote or are on the team of.
     * @return array{0:string,1:array<string,mixed>}
     */
    public static function adminWhere(array $f): array
    {
        $w = ["a.type = 'live_blog'", "a.status <> 'trash'"];
        $p = [];
        $q = mb_substr(trim((string) ($f['q'] ?? '')), 0, 100);
        if ($q !== '') {
            if (ctype_digit($q)) {
                $w[] = '(a.id = :qid OR a.title LIKE :q)';
                $p[':qid'] = (int) $q;
            } else {
                $w[] = '(a.title LIKE :q OR l.title LIKE :q2)';
                $p[':q2'] = '%' . addcslashes($q, '%_\\') . '%';
            }
            $p[':q'] = '%' . addcslashes($q, '%_\\') . '%';
        }
        $st = (string) ($f['status'] ?? '');
        if (isset(self::LIST_STATUSES[$st])) {
            $w[] = '(' . self::LIST_STATUS_SQL . ') = :st';
            $p[':st'] = $st;
        }
        foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
            $d = (string) ($f[$k] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d)) {
                $w[] = "a.created_at {$op} :{$k}";
                $p[':' . $k] = $d . ($k === 'from' ? ' 00:00:00' : ' 23:59:59');
            }
        }
        if (Auth::isContributor()) {
            $w[] = '(a.author_id = :me OR ' . EditorialTeams::memberSql((int) Auth::id()) . ')';   // their own, or their team's
            $p[':me'] = (int) Auth::id();
        }
        return [implode(' AND ', $w), $p];
    }

    public const ADMIN_SORTS = ['title' => 'a.title', 'status' => 'list_status', 'updates' => 'published_n', 'last' => 'last_update', 'created' => 'a.created_at', 'author' => 'author'];

    public static function adminTotal(array $f): int
    {
        [$w, $p] = self::adminWhere($f);
        return (int) Database::scalar("SELECT COUNT(*) FROM articles a LEFT JOIN live_blogs l ON l.article_id = a.id WHERE {$w}", $p);
    }

    /** One page of the admin list. */
    public static function adminSearch(array $f, int $limit, int $offset, string $sort = 'last', string $dir = 'desc'): array
    {
        [$w, $p] = self::adminWhere($f);
        $col = self::ADMIN_SORTS[$sort] ?? 'last_update';
        $dir = $dir === 'asc' ? 'ASC' : 'DESC';
        // "Last updated" = newest public update, or the live blog's own last change when it has none yet
        return Database::select(
            'SELECT a.id, a.title, a.slug, a.status, a.published_at, a.created_at, a.author_id, u.name AS author,
                    COALESCE(l.state, \'upcoming\') AS state, l.title AS coverage_title, l.coverage_start, l.coverage_end, (' . self::LIST_STATUS_SQL . ') AS list_status,
                    (SELECT COUNT(*) FROM live_updates x WHERE x.article_id = a.id AND x.status = \'published\') AS published_n,
                    (SELECT COUNT(*) FROM live_updates x WHERE x.article_id = a.id AND x.status IN (\'draft\',\'pending\',\'scheduled\')) AS waiting_n,
                    GREATEST(COALESCE((SELECT MAX(GREATEST(x.published_at, COALESCE(x.modified_at, x.published_at))) FROM live_updates x WHERE x.article_id = a.id AND x.status = \'published\'), \'1970-01-02\'),
                             COALESCE(a.modified_at, a.created_at)) AS last_update
               FROM articles a LEFT JOIN live_blogs l ON l.article_id = a.id LEFT JOIN users u ON u.id = a.author_id
              WHERE ' . $w . " ORDER BY {$col} {$dir}, a.id DESC LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $p
        );
    }

    /**
     * Dashboard numbers: total, live now, scheduled, completed, published updates, live blogs with a public update in the last 24 hours.
     * @return array{total:int,live:int,scheduled:int,completed:int,updates:int,recent:int}
     */
    public static function adminStats(): array
    {
        [$w, $p] = self::adminWhere([]);
        $r = Database::selectOne(
            'SELECT COUNT(*) AS total, SUM(s = \'live\') AS live, SUM(s = \'scheduled\') AS scheduled, SUM(s = \'completed\') AS completed
               FROM (SELECT (' . self::LIST_STATUS_SQL . ') AS s FROM articles a LEFT JOIN live_blogs l ON l.article_id = a.id WHERE ' . $w . ') t',
            $p
        ) ?? [];
        $u = Database::selectOne(
            "SELECT COUNT(*) AS updates, COUNT(DISTINCT CASE WHEN GREATEST(x.published_at, COALESCE(x.modified_at, x.published_at)) >= NOW() - INTERVAL 1 DAY THEN x.article_id END) AS recent
               FROM live_updates x JOIN articles a ON a.id = x.article_id LEFT JOIN live_blogs l ON l.article_id = a.id
              WHERE x.status = 'published' AND {$w}",
            $p
        ) ?? [];
        return ['total' => (int) ($r['total'] ?? 0), 'live' => (int) ($r['live'] ?? 0), 'scheduled' => (int) ($r['scheduled'] ?? 0),
                'completed' => (int) ($r['completed'] ?? 0), 'updates' => (int) ($u['updates'] ?? 0), 'recent' => (int) ($u['recent'] ?? 0)];
    }

    /**
     * Change the coverage state from the dashboard or a bulk action. Ending records coverage_end (coverageEndTime);
     * leaving "ended" clears it. Returns '' or an error.
     */
    public static function setState(int $articleId, string $state, int $userId): string
    {
        if (!isset(self::STATES[$state])) {
            return 'Unknown coverage state.';
        }
        $old = self::meta($articleId);
        if ($old['state'] === $state) {
            return '';
        }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            Database::execute(
                'INSERT INTO live_blogs (article_id, state, coverage_start, coverage_end, rev, updated_at) VALUES (:a, :s, :cs, :e, 0, NOW())
                 ON DUPLICATE KEY UPDATE state = VALUES(state), coverage_end = VALUES(coverage_end),
                   coverage_start = COALESCE(coverage_start, VALUES(coverage_start)), updated_at = NOW()',
                [':a' => $articleId, ':s' => $state, ':e' => $state === 'ended' ? date('Y-m-d H:i:s') : null,
                 ':cs' => $state === 'live' ? date('Y-m-d H:i:s') : null]
            );
            self::bump($articleId);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        self::log($articleId, 0, $userId, 'state_' . $state);
        return '';
    }

    /**
     * Scheduled coverage whose start time has come goes live (the live blog must be published).
     * Nothing ever ends coverage automatically: only an editor does, however long it has been quiet.
     */
    public static function startDue(): int
    {
        if (!self::settings()['auto_start']) {
            return 0;                                         // Settings: scheduled coverage is started by hand
        }
        $due = Database::select("SELECT l.article_id FROM live_blogs l JOIN articles a ON a.id = l.article_id
                                  WHERE l.state = 'upcoming' AND l.coverage_start IS NOT NULL AND l.coverage_start <= NOW()
                                    AND a.status = 'published' AND a.type = 'live_blog' LIMIT 50");
        $n = 0;
        foreach ($due as $d) {
            $aid = (int) $d['article_id'];
            $pdo = Database::pdo();
            $pdo->beginTransaction();
            try {
                if (Database::execute("UPDATE live_blogs SET state = 'live', updated_at = NOW() WHERE article_id = :a AND state = 'upcoming'", [':a' => $aid]) === 1) {
                    self::bump($aid);
                    $n++;
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
            self::log($aid, 0, null, 'state_live_scheduled');
        }
        return $n;
    }

    /**
     * Move a published, unpinned update one place up (towards the top in "newest first") or down, by swapping its
     * position with the neighbour. Publish times never change. Returns '' or an error.
     */
    public static function move(int $id, string $dir, int $userId): string
    {
        $u = self::findUpdate($id);
        if ($u === null || $u['status'] !== 'published') {
            return 'Only published updates can be moved.';
        }
        if ((int) $u['is_pinned'] === 1) {
            return 'Pinned updates stay at the top. Unpin it first.';
        }
        $aid = (int) $u['article_id'];
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            Database::selectOne('SELECT article_id FROM live_blogs WHERE article_id = :a FOR UPDATE', [':a' => $aid]);
            $me = Database::selectOne('SELECT id, sort_key FROM live_updates WHERE id = :id', [':id' => $id]);
            $up = $dir === 'up';
            $nb = Database::selectOne(
                "SELECT id, sort_key FROM live_updates WHERE article_id = :a AND status = 'published' AND is_pinned = 0 AND id <> :id
                    AND (sort_key " . ($up ? '>' : '<') . ' :k OR (sort_key = :k2 AND id ' . ($up ? '>' : '<') . ' :id2))
                  ORDER BY sort_key ' . ($up ? 'ASC' : 'DESC') . ', id ' . ($up ? 'ASC' : 'DESC') . ' LIMIT 1',
                [':a' => $aid, ':id' => $id, ':k' => (int) $me['sort_key'], ':k2' => (int) $me['sort_key'], ':id2' => $id]
            );
            if ($nb === null) {
                $pdo->rollBack();
                return $up ? 'This update is already at the top.' : 'This update is already at the bottom.';
            }
            $mk = (int) $me['sort_key'];
            $nk = (int) $nb['sort_key'];
            if ($mk === $nk) {
                $mk = $up ? $nk + 1 : $nk - 1;      // equal positions: step past the neighbour
                $nk = (int) $me['sort_key'];
            } else {
                [$mk, $nk] = [$nk, $mk];
            }
            $rev = self::bump($aid, false);         // readers' pages re-place both; the story's modified time stays
            Database::execute('UPDATE live_updates SET sort_key = :k, rev = :r WHERE id = :id', [':k' => $mk, ':r' => $rev, ':id' => $id]);
            Database::execute('UPDATE live_updates SET sort_key = :k, rev = :r WHERE id = :id', [':k' => $nk, ':r' => $rev, ':id' => (int) $nb['id']]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        self::log($aid, $id, $userId, 'move_' . ($up ? 'up' : 'down'));
        return '';
    }

    /** An update created from the same quick-update submission (client token), if any. */
    private static function byToken(int $articleId, string $token): ?array
    {
        return Database::selectOne('SELECT id, status FROM live_updates WHERE article_id = :a AND client_token = :t', [':a' => $articleId, ':t' => $token]);
    }

    /* ===================== push notifications ===================== */

    /** Push for an important update that just went public, when the live blog has notifications turned on. */
    private static function autoPush(int $updateId): void
    {
        try {
            $u = self::findUpdate($updateId);
            if ($u === null || $u['status'] !== 'published' || ((int) $u['is_important'] !== 1 && $u['type'] !== 'breaking')) {
                return;
            }
            if ((int) self::meta((int) $u['article_id'])['notify'] !== 1) {
                return;
            }
            self::pushUpdate($updateId);
        } catch (\Throwable $e) {
            error_log('[live] push for update #' . $updateId . ': ' . $e->getMessage());   // a push problem never blocks publishing
        }
    }

    /**
     * Create the push notification for one published update: once per update (dedupe key "live-update:<id>"),
     * linking to the update's own address (#update-N). Follows Push → Settings → manual approval.
     * @return array{ok:bool,id:int,message:string}
     */
    public static function pushUpdate(int $updateId): array
    {
        if (!Push\Config::enabled()) {
            return ['ok' => false, 'id' => 0, 'message' => 'Push notifications are turned off (Push → Settings).'];
        }
        Push\Schema::ready();
        $u = self::findUpdate($updateId);
        if ($u === null || $u['status'] !== 'published') {
            return ['ok' => false, 'id' => 0, 'message' => 'Only published updates can be sent.'];
        }
        $a = Database::selectOne("SELECT id, slug, title, status FROM articles WHERE id = :a AND type = 'live_blog'", [':a' => (int) $u['article_id']]);
        if ($a === null || $a['status'] !== 'published') {
            return ['ok' => false, 'id' => 0, 'message' => 'The live blog is not published.'];
        }
        if (!empty($u['push_id'])) {
            return ['ok' => false, 'id' => (int) $u['push_id'], 'message' => 'A notification for this update already exists (#' . (int) $u['push_id'] . ').'];
        }
        $plain = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $u['body']), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $head = trim((string) ($u['heading'] ?? ''));
        $spec = Push\Payload::blank();
        $spec['title'] = mb_substr('LIVE: ' . (string) $a['title'], 0, Push\Payload::TITLE_MAX);
        $spec['body'] = mb_substr($head !== '' ? $head : $plain, 0, Push\Payload::BODY_MAX);
        if ($spec['body'] === '') {
            $spec['body'] = 'New update';
        }
        $spec['url'] = article_url((string) $a['slug']) . '#update-' . $updateId;
        $img = trim((string) ($u['image'] ?? ''));
        if ($img !== '') {
            $spec['image'] = $img;
        }
        $spec['options']['tag'] = 'live-' . (int) $a['id'];      // later updates of the same live blog replace earlier ones on the device
        $spec['options']['renotify'] = true;
        $approval = Push\Config::bool('push_require_approval');
        $id = Push\Notifications::create($spec, Push\Notifications::audience([]), $approval ? 'approval' : 'now', null,
            ['source' => 'live', 'article_id' => (int) $a['id'], 'dedupe_key' => 'live-update:' . $updateId, 'created_by' => Auth::id() ?: null]);
        if ($id === 0) {
            return ['ok' => false, 'id' => 0, 'message' => 'A notification for this update already exists.'];
        }
        Database::execute('UPDATE live_updates SET push_id = :p WHERE id = :id', [':p' => $id, ':id' => $updateId]);
        if (!$approval) {
            Push\Sender::kick();
        }
        return ['ok' => true, 'id' => $id, 'message' => $approval ? 'Notification #' . $id . ' is waiting for approval in Push → History.' : 'Notification #' . $id . ' is being sent.'];
    }

    /* ===================== public API ===================== */

    /** Plain text from the quick-update box as HTML: a blank line starts a paragraph, a single newline is a line break. */
    public static function textToHtml(string $text): string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if ($text === '') {
            return '';
        }
        $out = '';
        foreach (preg_split('/\n\s*\n/', $text) ?: [] as $para) {
            $para = trim($para);
            if ($para !== '') {
                $out .= '<p>' . str_replace("\n", '<br>', htmlspecialchars($para, ENT_QUOTES | ENT_HTML5, 'UTF-8')) . '</p>';
            }
        }
        return $out;
    }

    /**
     * Published updates as plain data (API /api/v1/live/{id}): newest first, pinned flagged, no drafts.
     * @return list<array<string,mixed>>
     */
    public static function apiItems(int $articleId, string $pageUrl, int $limit, int $offset): array
    {
        $rows = Database::select(
            'SELECT ' . self::COLS . " FROM live_updates u LEFT JOIN users us ON us.id = u.author_id
              WHERE u.article_id = :a AND u.status = 'published' ORDER BY u.sort_key DESC, u.id DESC LIMIT " . max(1, min(100, $limit)) . ' OFFSET ' . max(0, $offset),
            [':a' => $articleId]
        );
        return array_map(static fn (array $u): array => [
            'id'        => (int) $u['id'],
            'url'       => $pageUrl . '#update-' . (int) $u['id'],
            'type'      => (string) $u['type'],
            'headline'  => (string) ($u['heading'] ?? ''),
            'html'      => Html::clean((string) $u['body'], (string) ($u['heading'] ?? '')),
            'text'      => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $u['body']), ENT_QUOTES | ENT_HTML5, 'UTF-8'))),
            'image'     => trim((string) ($u['image'] ?? '')) !== '' ? (preg_match('#^https?://#i', (string) $u['image']) ? (string) $u['image'] : base_url(ltrim((string) $u['image'], '/'))) : null,
            'image_alt' => (string) ($u['image_alt'] ?? ''),
            'video_url' => (string) ($u['video_url'] ?? '') ?: null,
            'source'    => safe_http_url((string) ($u['source_url'] ?? '')) ?: null,
            'important' => (bool) $u['is_important'],
            'pinned'    => (bool) $u['is_pinned'],
            'author'    => (string) ($u['author_name'] ?? ''),
            'published' => date('c', (int) strtotime((string) $u['published_at'])),
            'modified'  => !empty($u['modified_at']) ? date('c', (int) strtotime((string) $u['modified_at'])) : null,
        ], $rows);
    }

    public static function findUpdate(int $id): ?array
    {
        return Database::selectOne('SELECT u.*, us.name AS author_name FROM live_updates u LEFT JOIN users us ON us.id = u.author_id WHERE u.id = :id', [':id' => $id]);
    }

    /**
     * Create or edit an update and apply the chosen action.
     *  draft     keep it private
     *  submit    send for approval (writers without the "publish live updates" right)
     *  publish   make it public now (needs the right); an already public update stays public, its time unchanged
     *  schedule  publish at $in['scheduled_for'] (needs the right)
     *
     * @param array<string,mixed> $in
     * @return array{ok:bool,id:int,errors:list<string>,status:string}
     */
    public static function saveUpdate(int $articleId, int $id, array $in, string $action, int $userId, bool $canPublish): array
    {
        $errors = [];
        $old = $id > 0 ? self::findUpdate($id) : null;
        if ($id > 0 && ($old === null || (int) $old['article_id'] !== $articleId || $old['status'] === 'deleted')) {
            return ['ok' => false, 'id' => 0, 'errors' => ['That update no longer exists.'], 'status' => ''];
        }
        $type = array_key_exists((string) ($in['type'] ?? ''), self::TYPES) ? (string) $in['type'] : 'latest';
        $heading = mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) ($in['heading'] ?? ''))), 0, 200);
        $body = Html::forStorage((string) ($in['body'] ?? ''));
        $plain = trim(strip_tags($body));
        if ($heading === '' && $plain === '' && trim((string) ($in['image'] ?? '')) === '' && trim((string) ($in['video_url'] ?? '')) === '') {
            $errors[] = 'Write a heading or some text, or add a photo or video.';
        }
        $img = trim((string) ($in['image'] ?? ''));
        if ($img !== '' && !preg_match('#^(https://[^\s"<>]+|/?assets/uploads/[A-Za-z0-9._/-]+)$#', $img)) {
            $errors[] = 'Image must be an https:// address or an image from the media library.';
        }
        $alt = mb_substr(trim((string) ($in['image_alt'] ?? '')), 0, 255);
        if ($img !== '' && $alt === '') {
            $errors[] = 'Please describe the photo in the alternative text.';
        }
        $video = trim((string) ($in['video_url'] ?? ''));
        if ($video !== '' && Seo::youtubeId($video) === '' && !preg_match('#^https://[^\s"<>]+\.(mp4|webm)$#i', $video)) {
            $errors[] = 'Video must be a YouTube link or an https:// .mp4 / .webm file.';
        }
        $src = trim((string) ($in['source_url'] ?? ''));
        if ($src !== '' && safe_http_url($src) === '') {
            $errors[] = 'Source link must start with http:// or https://.';
        }
        $sched = null;
        if ($action === 'schedule') {
            $ts = Workflow::parseLocal((string) ($in['scheduled_for'] ?? ''));
            if (!$ts || $ts <= time()) {
                $errors[] = 'Choose a future date and time to schedule the update.';
            } else {
                $sched = date('Y-m-d H:i:s', $ts);
            }
        }
        if (in_array($action, ['publish', 'schedule'], true) && !$canPublish) {
            $errors[] = 'You can save drafts and send updates for approval. Publishing needs the "Publish live updates" permission.';
        }
        if (!in_array($action, ['draft', 'submit', 'publish', 'schedule'], true)) {
            $errors[] = 'Unknown action.';
        }
        if ($errors !== []) {
            return ['ok' => false, 'id' => $id, 'errors' => $errors, 'status' => ''];
        }

        $token = strtolower(trim((string) ($in['client_token'] ?? '')));
        $token = $old === null && preg_match('/^[a-f0-9]{32}$/', $token) ? $token : null;
        if ($token !== null && ($dup = self::byToken($articleId, $token)) !== null) {
            return ['ok' => true, 'id' => (int) $dup['id'], 'errors' => [], 'status' => (string) $dup['status'], 'duplicate' => true];
        }

        $wasPublic = $old !== null && $old['status'] === 'published';
        $status = match ($action) {
            'publish'  => 'published',
            'schedule' => 'scheduled',
            'submit'   => 'pending',
            default    => $wasPublic ? 'published' : 'draft',   // "save" on a public update keeps it public
        };
        if ($wasPublic && $action === 'submit') {
            $status = 'published';                // a correction by a writer does not hide the published version
        }

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            Database::selectOne('SELECT article_id FROM live_blogs WHERE article_id = :a FOR UPDATE', [':a' => $articleId]);
            $data = [
                ':t' => $type, ':h' => $heading !== '' ? $heading : null, ':b' => $body, ':img' => $img !== '' ? $img : null, ':alt' => $alt !== '' ? $alt : null,
                ':cap' => mb_substr(trim((string) ($in['image_caption'] ?? '')), 0, 255) ?: null, ':cr' => mb_substr(trim((string) ($in['image_credit'] ?? '')), 0, 160) ?: null,
                ':v' => $video !== '' ? $video : null, ':su' => $src !== '' ? $src : null, ':sl' => mb_substr(trim((string) ($in['source_label'] ?? '')), 0, 120) ?: null,
                ':imp' => !empty($in['is_important']) || $type === 'important' || $type === 'breaking' ? 1 : 0,
                ':st' => $status, ':sch' => $sched,
            ];
            $public = $status === 'published' || $wasPublic;
            $rev = $public ? self::bump($articleId) : (int) self::meta($articleId)['rev'];
            if ($old === null) {
                Database::execute(
                    'INSERT INTO live_updates (article_id, author_id, type, heading, body, image, image_alt, image_caption, image_credit, video_url, source_url, source_label,
                                               is_important, is_pinned, status, scheduled_for, published_at, sort_key, modified_at, rev, client_token, created_at)
                     VALUES (:a, :u, :t, :h, :b, :img, :alt, :cap, :cr, :v, :su, :sl, :imp, 0, :st, :sch, ' . ($status === 'published' ? 'NOW()' : 'NULL') . ', UNIX_TIMESTAMP(NOW()) * 1000, NULL, :rev, :tok, NOW())',
                    $data + [':a' => $articleId, ':u' => $userId, ':rev' => $rev, ':tok' => $token]
                );
                $id = Database::lastInsertId();
            } else {
                // published_at: set the first time the update goes public, never changed afterwards.
                Database::execute(
                    'UPDATE live_updates SET type = :t, heading = :h, body = :b, image = :img, image_alt = :alt, image_caption = :cap, image_credit = :cr,
                            video_url = :v, source_url = :su, source_label = :sl, is_important = :imp, status = :st, scheduled_for = :sch,
                            sort_key = ' . ($status === 'published' ? 'IF(published_at IS NULL, UNIX_TIMESTAMP(NOW()) * 1000, sort_key)' : 'sort_key') . ',
                            published_at = ' . ($status === 'published' ? 'COALESCE(published_at, NOW())' : 'published_at') . ',
                            modified_at = ' . ($wasPublic ? 'NOW()' : 'modified_at') . ', rev = :rev, edited_by = :u
                      WHERE id = :id',
                    $data + [':rev' => $rev, ':id' => $id, ':u' => $userId]
                );
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // the same form submitted twice at once: the unique token lets only one through
            if ($token !== null && $e instanceof \PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062 && ($dup = self::byToken($articleId, $token)) !== null) {
                return ['ok' => true, 'id' => (int) $dup['id'], 'errors' => [], 'status' => (string) $dup['status'], 'duplicate' => true];
            }
            throw $e;
        }
        self::log($articleId, $id, $userId, $old === null ? 'create_' . $action : 'edit_' . $action);
        if ($status === 'published' && !$wasPublic) {
            self::autoPush($id);
        }
        return ['ok' => true, 'id' => $id, 'errors' => [], 'status' => $status];
    }

    /** pin | unpin | delete | unpublish | approve(=publish) on one update. */
    public static function act(int $id, string $action, int $userId, bool $canPublish): string
    {
        $u = self::findUpdate($id);
        if ($u === null || $u['status'] === 'deleted') {
            return 'That update no longer exists.';
        }
        if (in_array($action, ['pin', 'unpin', 'unpublish', 'publish'], true) && !$canPublish) {
            return 'This needs the "Publish live updates" permission.';
        }
        $aid = (int) $u['article_id'];
        $public = $u['status'] === 'published';
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            Database::selectOne('SELECT article_id FROM live_blogs WHERE article_id = :a FOR UPDATE', [':a' => $aid]);
            $set = match ($action) {
                'pin'       => 'is_pinned = 1',
                'unpin'     => 'is_pinned = 0',
                'delete'    => "status = 'deleted', is_pinned = 0",
                'unpublish' => "status = 'draft', is_pinned = 0",
                'publish'   => "status = 'published', sort_key = IF(published_at IS NULL, UNIX_TIMESTAMP(NOW()) * 1000, sort_key), published_at = COALESCE(published_at, NOW()), scheduled_for = NULL",
                default     => '',
            };
            if ($set === '') {
                $pdo->rollBack();
                return 'Unknown action.';
            }
            $rev = ($public || $action === 'publish') ? self::bump($aid) : (int) self::meta($aid)['rev'];
            Database::execute("UPDATE live_updates SET {$set}, rev = :r, edited_by = :u WHERE id = :id", [':r' => $rev, ':u' => $userId, ':id' => $id]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        self::log($aid, $id, $userId, $action);
        if ($action === 'publish' && !$public) {
            self::autoPush($id);
        }
        return '';
    }

    /** Scheduled updates whose time has come (runs with Workflow::tick and tools/cron.php). @return int published */
    public static function publishDue(): int
    {
        $due = Database::select("SELECT u.id FROM live_updates u JOIN articles a ON a.id = u.article_id
                                  WHERE u.status = 'scheduled' AND u.scheduled_for <= NOW() AND a.status = 'published' ORDER BY u.scheduled_for, u.id LIMIT 100");
        $n = 0;
        foreach ($due as $d) {
            $u = self::findUpdate((int) $d['id']);
            if ($u === null || $u['status'] !== 'scheduled') {
                continue;
            }
            $aid = (int) $u['article_id'];
            $pdo = Database::pdo();
            $pdo->beginTransaction();
            try {
                Database::selectOne('SELECT article_id FROM live_blogs WHERE article_id = :a FOR UPDATE', [':a' => $aid]);
                $rev = self::bump($aid);
                // The update's public time is the time it was scheduled for.
                $n += Database::execute("UPDATE live_updates SET status = 'published', sort_key = UNIX_TIMESTAMP(scheduled_for) * 1000, published_at = scheduled_for, rev = :r WHERE id = :id AND status = 'scheduled'", [':r' => $rev, ':id' => (int) $d['id']]);
                $pdo->commit();
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
            self::log($aid, (int) $d['id'], null, 'scheduled_publish');
            self::autoPush((int) $d['id']);
        }
        self::startDue();
        return $n;
    }

    public static function log(int $articleId, int $updateId, ?int $userId, string $action): void
    {
        try {
            Workflow::log($articleId, 'live_' . substr($action, 0, 20), '#' . $updateId, '#' . $updateId);
        } catch (\Throwable) {
        }
    }
}
