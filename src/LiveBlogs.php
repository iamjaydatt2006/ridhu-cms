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

    public const STATES = ['upcoming' => 'Upcoming', 'live' => 'Live', 'paused' => 'Paused', 'ended' => 'Coverage ended'];

    public const UPDATE_STATUSES = ['draft' => 'Draft', 'pending' => 'Waiting for approval', 'scheduled' => 'Scheduled', 'published' => 'Published', 'deleted' => 'Deleted'];

    /* ===================== settings ===================== */

    /** @return array{refresh:int,schema_max:int,page_size:int,polling:bool} */
    public static function settings(): array
    {
        $g = static fn (string $k, string $d): string => (string) (Settings::raw('live_' . $k) ?? $d);
        return [
            'refresh'    => max(10, min(600, (int) $g('refresh', '30'))),
            'schema_max' => max(1, min(200, (int) $g('schema_max', '50'))),
            'page_size'  => max(5, min(100, (int) $g('page_size', '20'))),
            'polling'    => $g('polling', '1') === '1',
        ];
    }

    /* ===================== live blog meta ===================== */

    /** @return array<string,mixed> coverage details with defaults (no row yet = defaults) */
    public static function meta(int $articleId): array
    {
        $row = $articleId > 0 ? Database::selectOne('SELECT * FROM live_blogs WHERE article_id = :a', [':a' => $articleId]) : null;
        return ($row ?? []) + [
            'article_id' => $articleId, 'coverage_start' => null, 'coverage_end_expected' => null, 'coverage_end' => null,
            'state' => 'upcoming', 'refresh_seconds' => null, 'location' => '', 'language' => '', 'team' => '', 'related' => '',
            'show_badge' => 1, 'rev' => 0,
        ];
    }

    /**
     * Save coverage fields from the article editor. Returns error messages (empty = saved).
     * @param array<string,mixed> $in
     */
    public static function saveMeta(int $articleId, array $in): array
    {
        $errors = [];
        $dt = static function (string $v) use (&$errors, $in): ?string {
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
        $team = implode(',', array_slice(array_values(array_unique(array_filter(array_map('intval', (array) ($in['team'] ?? []))))), 0, 20));
        if ($errors !== []) {
            return $errors;
        }
        $old = self::meta($articleId);
        Database::execute(
            'INSERT INTO live_blogs (article_id, coverage_start, coverage_end_expected, coverage_end, state, refresh_seconds, location, language, team, related, show_badge, rev, updated_at)
             VALUES (:a, :s, :x, :e, :st, :r, :loc, :lang, :team, :rel, :b, 0, NOW())
             ON DUPLICATE KEY UPDATE coverage_start = VALUES(coverage_start), coverage_end_expected = VALUES(coverage_end_expected),
               coverage_end = VALUES(coverage_end), state = VALUES(state), refresh_seconds = VALUES(refresh_seconds), location = VALUES(location),
               language = VALUES(language), team = VALUES(team), related = VALUES(related), show_badge = VALUES(show_badge), updated_at = NOW()',
            [':a' => $articleId, ':s' => $start, ':x' => $exp, ':e' => $end, ':st' => $state, ':r' => $refresh,
             ':loc' => mb_substr(trim((string) ($in['location'] ?? '')), 0, 120), ':lang' => $lang, ':team' => $team, ':rel' => $related,
             ':b' => !empty($in['show_badge']) ? 1 : 0]
        );
        if ($old['state'] !== $state || (string) $old['coverage_end'] !== (string) $end) {
            self::bump($articleId);               // readers' pages learn the new state on their next poll
        }
        return [];
    }

    /** Raise the revision counter and return the new value. Must be called inside a transaction to be race-free. */
    private static function bump(int $articleId): int
    {
        Database::execute('INSERT INTO live_blogs (article_id, rev, updated_at) VALUES (:a, 1, NOW()) ON DUPLICATE KEY UPDATE rev = rev + 1, updated_at = NOW()', [':a' => $articleId]);
        // The story itself changed: sitemaps, Google News and feeds use modified_at.
        Database::execute("UPDATE articles SET modified_at = NOW() WHERE id = :a AND status = 'published'", [':a' => $articleId]);
        SitemapStore::dirtyArticle($articleId);
        Cache::forget('home_data_v1');
        return (int) Database::scalar('SELECT rev FROM live_blogs WHERE article_id = :a', [':a' => $articleId]);
    }

    /* ===================== reading ===================== */

    private const COLS = 'u.id, u.article_id, u.type, u.heading, u.body, u.image, u.image_alt, u.image_caption, u.image_credit, u.video_url,
                          u.source_url, u.source_label, u.is_pinned, u.is_important, u.status, u.published_at, u.modified_at, u.rev,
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
              WHERE u.article_id = :a AND u.status = 'published' AND u.is_pinned = 1 ORDER BY u.published_at DESC, u.id DESC LIMIT 5",
            [':a' => $articleId]
        ) : [];
        $rows = Database::select(
            'SELECT ' . self::COLS . " FROM live_updates u LEFT JOIN users us ON us.id = u.author_id
              WHERE u.article_id = :a AND u.status = 'published' AND u.is_pinned = 0
              ORDER BY u.published_at {$dir}, u.id {$dir} LIMIT " . ($limit + 1) . ' OFFSET ' . max(0, $offset),
            [':a' => $articleId]
        );
        return [
            'pinned' => $pinned,
            'items'  => array_slice($rows, 0, $limit),
            'more'   => count($rows) > $limit,
            'total'  => self::countPublished($articleId),
        ];
    }

    public static function countPublished(int $articleId): int
    {
        return (int) Database::scalar("SELECT COUNT(*) FROM live_updates WHERE article_id = :a AND status = 'published'", [':a' => $articleId]);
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
            "SELECT a.id, a.title, a.slug, a.status, a.published_at, a.modified_at, u.name AS author,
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

    /** All updates of one live blog except deleted ones, newest first. */
    public static function adminUpdates(int $articleId, bool $withDeleted = false): array
    {
        return Database::select(
            'SELECT ' . self::COLS . ', u.created_at, u.scheduled_for FROM live_updates u LEFT JOIN users us ON us.id = u.author_id
              WHERE u.article_id = :a' . ($withDeleted ? '' : " AND u.status <> 'deleted'") . '
              ORDER BY u.is_pinned DESC, COALESCE(u.published_at, u.scheduled_for, u.created_at) DESC, u.id DESC',
            [':a' => $articleId]
        );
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
                                               is_important, is_pinned, status, scheduled_for, published_at, modified_at, rev, created_at)
                     VALUES (:a, :u, :t, :h, :b, :img, :alt, :cap, :cr, :v, :su, :sl, :imp, 0, :st, :sch, ' . ($status === 'published' ? 'NOW()' : 'NULL') . ', NULL, :rev, NOW())',
                    $data + [':a' => $articleId, ':u' => $userId, ':rev' => $rev]
                );
                $id = Database::lastInsertId();
            } else {
                // published_at: set the first time the update goes public, never changed afterwards.
                Database::execute(
                    'UPDATE live_updates SET type = :t, heading = :h, body = :b, image = :img, image_alt = :alt, image_caption = :cap, image_credit = :cr,
                            video_url = :v, source_url = :su, source_label = :sl, is_important = :imp, status = :st, scheduled_for = :sch,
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
            throw $e;
        }
        self::log($articleId, $id, $userId, $old === null ? 'create_' . $action : 'edit_' . $action);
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
                'publish'   => "status = 'published', published_at = COALESCE(published_at, NOW()), scheduled_for = NULL",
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
                $n += Database::execute("UPDATE live_updates SET status = 'published', published_at = scheduled_for, rev = :r WHERE id = :id AND status = 'scheduled'", [':r' => $rev, ':id' => (int) $d['id']]);
                $pdo->commit();
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
            self::log($aid, (int) $d['id'], null, 'scheduled_publish');
        }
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
