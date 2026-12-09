<?php

declare(strict_types=1);

namespace App;

/**
 * Content pages (Admin → Pages), stored in the `pages` table.
 *
 * Two kinds:
 *  - built-in pages (is_system = 1: About, Contact, Advertise and the policies) have their own PHP file at
 *    /{slug}.php, keep that address, are always published and cannot be deleted;
 *  - every other page lives at /page/{slug} (page.php) and can be a draft, published, or scheduled (published with a
 *    future published_at), duplicated and deleted.
 *
 * Saving checks the version the editor started from (two people editing the same page never overwrite each other
 * silently), sanitises the HTML (App\Html::forStorage), keeps the old address of a published page working (a 301 to
 * the new slug) and answers 410 Gone for a deleted public page. Autosave writes a private working copy per editor
 * (page_autosaves) and never changes the page itself.
 */
final class Pages
{
    public const SYSTEM = ['about-us', 'contact-us', 'advertise', 'privacy-policy', 'terms-of-use', 'cookie-policy', 'disclaimer'];
    public const STATES = ['published' => 'Published', 'draft' => 'Draft', 'scheduled' => 'Scheduled'];
    /** Slugs a custom page may not take (the built-in pages and public folders). */
    private const RESERVED = ['admin', 'api', 'assets', 'page', 'article', 'category', 'tag', 'live', 'author', 'search', 'feed', 'gallery', 'web-stories', 'web-story', 'sitemap', 'preview'];
    public const MAX_BODY = 2_000_000;   // characters of HTML

    // ------------------------------------------------------------------ reading

    /** @var array<string,array<string,mixed>|null>|null slug → row map for this request (one query for every slug) */
    private static ?array $slugMap = null;
    private static ?string $slugMapRequest = null;

    /** Forget the slug map (any write to the pages table calls this via Database::afterWrite). */
    public static function forgetBySlugCache(): void
    {
        self::$slugMap = null;
        self::$slugMapRequest = null;
    }

    /**
     * A page by slug, whatever its status (built-in templates and the API use it).
     * (1.9.1: the whole table loads once per request into a slug map — Seo::organization() resolves three
     * standards pages by slug on EVERY themed render and the footer more; distinct slugs defeated the statement
     * memo, costing a query each on every cold page and 404.)
     */
    public static function bySlug(string $slug): ?array
    {
        $req = AppErrors::requestId() . '|' . (string) ($_SERVER['REQUEST_TIME_FLOAT'] ?? '');
        if (self::$slugMap === null || self::$slugMapRequest !== $req) {
            self::$slugMapRequest = $req;
            self::$slugMap = [];
            foreach (Database::select('SELECT * FROM pages') as $row) {
                self::$slugMap[(string) $row['slug']] = $row;
            }
        }
        return self::$slugMap[$slug] ?? null;
    }

    public static function find(int $id): ?array
    {
        return $id > 0 ? Database::selectOne('SELECT * FROM pages WHERE id = :id', [':id' => $id]) : null;
    }

    /** The page if readers may see it now (published, and its publication time has come). */
    public static function visible(string $slug): ?array
    {
        $p = self::bySlug($slug);
        return $p !== null && self::isPublic($p) ? $p : null;
    }

    public static function isPublic(array $p): bool
    {
        return (int) ($p['is_system'] ?? 0) === 1 || (($p['status'] ?? 'published') === 'published' && self::due($p));
    }

    private static function due(array $p): bool
    {
        return empty($p['published_at']) || strtotime((string) $p['published_at']) <= time();
    }

    /** published | scheduled | draft */
    public static function state(array $p): string
    {
        if ((int) ($p['is_system'] ?? 0) === 1) {
            return 'published';
        }
        if (($p['status'] ?? '') !== 'published') {
            return 'draft';
        }
        return self::due($p) ? 'published' : 'scheduled';
    }

    /** The public address path of a page: /about-us.php for the built-in pages, /page/{slug} for the others. */
    public static function path(array $p): string
    {
        $slug = (string) $p['slug'];
        return (int) ($p['is_system'] ?? 0) === 1 ? '/' . $slug . '.php' : '/page/' . rawurlencode($slug);
    }

    public static function url(array $p): string
    {
        return rtrim(base_url(), '/') . self::path($p);
    }

    /** (columns of the pages table, alias p) */
    private const STATE_SQL = [
        'published' => "(p.is_system = 1 OR (p.status = 'published' AND (p.published_at IS NULL OR p.published_at <= NOW())))",
        'scheduled' => "(p.is_system = 0 AND p.status = 'published' AND p.published_at > NOW())",
        'draft'     => "(p.is_system = 0 AND p.status <> 'published')",
    ];

    /** @return array{0:string,1:array<string,string>} WHERE clause and parameters for the admin list */
    private static function where(string $q, string $state): array
    {
        $w = ['1 = 1'];
        $p = [];
        if (isset(self::STATE_SQL[$state])) {
            $w[] = self::STATE_SQL[$state];
        }
        if (($q = trim($q)) !== '') {
            $w[] = '(p.title LIKE :q1 OR p.slug LIKE :q2 OR p.meta_desc LIKE :q3 OR p.excerpt LIKE :q4 OR p.body LIKE :q5)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $p = [':q1' => $like, ':q2' => $like, ':q3' => $like, ':q4' => $like, ':q5' => $like];
        }
        return [implode(' AND ', $w), $p];
    }

    public static function count(string $q = '', string $state = ''): int
    {
        [$w, $p] = self::where($q, $state);
        return (int) Database::scalar("SELECT COUNT(*) FROM pages p WHERE $w", $p);
    }

    /** @return list<array<string,mixed>> */
    public static function list(string $q, string $state, int $limit, int $offset): array
    {
        [$w, $p] = self::where($q, $state);
        return Database::select(
            "SELECT p.id, p.slug, p.title, p.status, p.published_at, p.updated_at, p.created_at, p.is_system, p.author_id, p.editor_mode, u.name AS author_name
               FROM pages p LEFT JOIN users u ON u.id = p.author_id
              WHERE $w ORDER BY p.is_system DESC, p.updated_at DESC, p.id DESC LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset), $p);
    }

    /** @return array{all:int,published:int,scheduled:int,draft:int} */
    public static function counts(): array
    {
        $out = ['all' => self::count()];
        foreach (array_keys(self::STATE_SQL) as $s) {
            $out[$s] = self::count('', $s);
        }
        return $out;
    }

    /** All pages (legacy list used by older callers). */
    public static function all(): array
    {
        return Database::select('SELECT id, slug, title, meta_desc, status, updated_at FROM pages ORDER BY title ASC');
    }

    /** @return list<array{id:int,name:string}> people who may be named as a page's author */
    public static function authors(): array
    {
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name']],
            Database::select("SELECT id, name FROM users WHERE status = 'active' ORDER BY name"));
    }

    // ------------------------------------------------------------------ slugs

    public static function uniqueSlug(string $wanted, int $exceptId = 0): string
    {
        $base = mb_substr(slugify($wanted), 0, 150, 'UTF-8');
        $base = trim($base, '-') !== '' ? trim($base, '-') : 'page';
        $slug = $base;
        for ($n = 2; self::slugTaken($slug, $exceptId); $n++) {
            $slug = $base . '-' . $n;
        }
        return $slug;
    }

    public static function slugTaken(string $slug, int $exceptId = 0): bool
    {
        return in_array($slug, self::RESERVED, true) || in_array($slug, self::SYSTEM, true) && $exceptId === 0
            || (int) Database::scalar('SELECT COUNT(*) FROM pages WHERE slug = :s AND id <> :id', [':s' => $slug, ':id' => $exceptId]) > 0;
    }

    // ------------------------------------------------------------------ saving

    /**
     * Check and normalise submitted fields.
     * @return array{0:array<string,mixed>,1:list<string>} the row to store, errors (field-specific messages)
     */
    public static function validate(array $in, ?array $cur): array
    {
        $err = [];
        $sys = $cur !== null && (int) $cur['is_system'] === 1;
        $str = static fn (string $k, int $max): string => mb_substr(trim(str_replace("\0", '', (string) ($in[$k] ?? ''))), 0, $max, 'UTF-8');
        $title = $str('title', 400);
        if ($title === '') {
            $err['title'] = 'Enter a title.';
        } elseif (mb_strlen($title) > 160) {
            $err['title'] = 'The title is longer than 160 characters.';
        }
        // slug: the built-in pages keep theirs; otherwise the one typed (checked) or one made from the title (unique)
        $id = $cur !== null ? (int) $cur['id'] : 0;
        if ($sys) {
            $slug = (string) $cur['slug'];
        } else {
            $typed = trim((string) ($in['slug'] ?? ''));
            if ($typed === '') {
                $slug = self::uniqueSlug($title !== '' ? $title : 'page', $id);
            } else {
                $slug = mb_substr(trim(slugify($typed), '-'), 0, 160, 'UTF-8');
                if ($slug === '') {
                    $err['slug'] = 'The address may contain letters, digits and hyphens.';
                } elseif (in_array($slug, self::RESERVED, true) || in_array($slug, self::SYSTEM, true)) {
                    $err['slug'] = '“' . $slug . '” is reserved by the site. Choose another address.';
                } elseif (self::slugTaken($slug, $id)) {
                    $other = Database::selectOne('SELECT title FROM pages WHERE slug = :s AND id <> :id', [':s' => $slug, ':id' => $id]);
                    $err['slug'] = 'The address “' . $slug . '” is already used' . ($other ? ' by “' . $other['title'] . '”' : '') . '. Suggested: ' . self::uniqueSlug($slug, $id) . '.';
                }
            }
        }
        $raw = (string) ($in['body'] ?? '');
        if (mb_strlen($raw) > self::MAX_BODY) {
            $err['body'] = 'The text is too long to store (over ' . number_format(self::MAX_BODY) . ' characters).';
        }
        $body = isset($err['body']) ? '' : Html::forStorage($raw);
        $url = static function (string $k, bool $site) use ($in, &$err): ?string {
            $v = trim((string) ($in[$k] ?? ''));
            if ($v === '') { return null; }
            if (mb_strlen($v) > 255) { $err[$k] = 'This address is longer than 255 characters.'; return null; }
            if ($site && preg_match('#^/(?!/)[^\s"\'<>]*$#', $v)) { return $v; }   // an image on this site
            if (safe_http_url($v) === '') { $err[$k] = 'Enter a full address starting with https:// (or a site path starting with /).'; return null; }
            return $v;
        };
        $mode = ($in['editor_mode'] ?? $in['body_mode'] ?? 'visual') === 'html' ? 'html' : 'visual';
        $status = $sys ? 'published' : (($in['status'] ?? 'draft') === 'published' ? 'published' : 'draft');
        $pubAt = null;
        if (($v = trim((string) ($in['published_at'] ?? ''))) !== '') {
            $ts = strtotime($v);
            if ($ts === false || $ts < 0) { $err['published_at'] = 'Enter a valid publication date and time.'; }
            else { $pubAt = date('Y-m-d H:i:s', $ts); }
        }
        if ($status === 'published' && $pubAt === null) {
            $pubAt = $cur !== null && !empty($cur['published_at']) && $cur['status'] === 'published' ? (string) $cur['published_at'] : date('Y-m-d H:i:s');
        }
        $author = (int) ($in['author_id'] ?? 0);
        if ($author > 0 && (int) Database::scalar("SELECT COUNT(*) FROM users WHERE id = :id AND status = 'active'", [':id' => $author]) === 0) {
            $err['author_id'] = 'Choose an active user as the author.';
        }
        $len = static function (string $k, int $max, string $label) use ($str, &$err): string {
            $v = $str($k, $max + 1);
            if (mb_strlen($v) > $max) { $err[$k] = $label . ' is longer than ' . $max . ' characters.'; }
            return mb_substr($v, 0, $max);
        };
        $row = [
            'title' => mb_substr($title, 0, 160), 'slug' => $slug, 'body' => $body,
            'excerpt' => $len('excerpt', 500, 'The excerpt'), 'meta_desc' => $len('meta_desc', 255, 'The meta description'),
            'seo_title' => $len('seo_title', 160, 'The SEO title') ?: null,
            'og_title' => $len('og_title', 160, 'The social title') ?: null, 'og_desc' => $len('og_desc', 300, 'The social description') ?: null,
            'image_alt' => $len('image_alt', 255, 'The image description') ?: null,
            'featured_image' => $url('featured_image', true), 'og_image' => $url('og_image', true), 'canonical_url' => $url('canonical_url', false),
            'robots' => ($in['robots'] ?? '') === 'noindex' ? 'noindex' : null,
            'author_id' => $author > 0 ? $author : null, 'status' => $status, 'published_at' => $pubAt, 'editor_mode' => $mode,
        ];
        foreach (['excerpt', 'meta_desc', 'og_desc', 'image_alt'] as $k) {
            $row[$k] = $row[$k] === null ? null : strip_tags((string) $row[$k]);
        }
        return [$row, $err];
    }

    /**
     * Create ($id = 0) or update a page.
     * @return array{id:int,errors:array<string,string>,conflict:?array,row:array<string,mixed>}
     */
    public static function store(array $in, int $id, ?int $by, int $baseVersion): array
    {
        $cur = $id > 0 ? self::find($id) : null;
        if ($id > 0 && $cur === null) {
            return ['id' => 0, 'errors' => ['page' => 'This page no longer exists. It may have been deleted. Your text is still in the form: copy it before leaving.'], 'conflict' => null, 'row' => []];
        }
        [$row, $errors] = self::validate($in, $cur);
        if ($errors !== []) {
            return ['id' => $id, 'errors' => $errors, 'conflict' => null, 'row' => $row];
        }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            if ($cur !== null) {
                // the version this editor started from must still be the current one (row locked until commit)
                $now = Database::selectOne('SELECT version, updated_at, updated_by FROM pages WHERE id = :id FOR UPDATE', [':id' => $id]);
                if ($now === null || (int) $now['version'] !== $baseVersion) {
                    $pdo->rollBack();
                    $who = $now && $now['updated_by'] ? (string) Database::scalar('SELECT name FROM users WHERE id = :u', [':u' => (int) $now['updated_by']]) : '';
                    return ['id' => $id, 'errors' => ['version' => 'This page was changed by ' . ($who !== '' ? $who : 'someone else') . ' at ' . fmt_date((string) ($now['updated_at'] ?? ''), 'g:i A') . ' after you opened it. Nothing was overwritten: your version is still in the form. Copy what you need, reload the page to see theirs, then apply your changes again.'],
                        'conflict' => $now, 'row' => $row];
                }
                $set = [];
                $p = [':id' => $id, ':by' => $by];
                foreach ($row as $k => $v) { $set[] = "`$k` = :$k"; $p[":$k"] = $v; }
                Database::execute('UPDATE pages SET ' . implode(', ', $set) . ', version = version + 1, updated_by = :by, updated_at = NOW() WHERE id = :id', $p);
                if ($cur['slug'] !== $row['slug'] && self::isPublic($cur)) {
                    self::moved(self::path($cur), self::path($row + ['is_system' => $cur['is_system']]), $by);
                }
            } else {
                $cols = array_keys($row);
                $p = [];
                foreach ($row as $k => $v) { $p[":$k"] = $v; }
                Database::execute('INSERT INTO pages (`' . implode('`, `', $cols) . '`, is_system, version, created_at, updated_at, updated_by) VALUES (:'
                    . implode(', :', $cols) . ', 0, 1, NOW(), NOW(), :by)', $p + [':by' => $by]);
                $id = Database::lastInsertId();
            }
            $saved = $row + ['is_system' => $cur['is_system'] ?? 0];
            if (self::isPublic($saved)) {                                 // readers see a page at this address now:
                $path = self::path($saved);
                Gone::remove($path);                                      // it is no longer gone,
                Database::execute('DELETE FROM redirects WHERE from_path = :p', [':p' => $path]);   // and no redirect hides it
            }
            $pdo->commit();
            PageCache::flush('pages');
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            error_log('[Pages] save failed: ' . $e->getMessage());
            return ['id' => $id, 'errors' => ['db' => 'The page could not be saved (a database error). Nothing was changed; your text is still in the form. Try again in a moment.'], 'conflict' => null, 'row' => $row];
        }
        SitemapStore::dirty(['page']);
        Nav::flush();                       // menus link pages by id: titles, addresses and status follow
        return ['id' => $id, 'errors' => [], 'conflict' => null, 'row' => $row];
    }

    /** A published page changed its address: the old one sends readers to the new one (no chains). */
    private static function moved(string $from, string $to, ?int $by): void
    {
        Database::execute('UPDATE redirects SET to_url = :t, updated_at = NOW() WHERE to_url = :f', [':t' => $to, ':f' => $from]);
        Database::execute(
            'INSERT INTO redirects (from_path, to_url, code, note, is_active, created_by, created_at) VALUES (:f, :t, 301, :n, 1, :by, NOW())
             ON DUPLICATE KEY UPDATE to_url = VALUES(to_url), code = 301, is_active = 1, updated_at = NOW()',
            [':f' => $from, ':t' => $to, ':n' => 'Page address changed', ':by' => $by]
        );
    }

    /** Legacy: update a page's title, meta description and text by slug (installer, upgrades). */
    public static function save(string $slug, array $d): void
    {
        SitemapStore::dirty(['page']);
        Nav::flush();                       // menus link pages by id: titles, addresses and status follow
        Database::execute(
            'UPDATE pages SET title = :t, meta_desc = :m, body = :b, version = version + 1 WHERE slug = :s',
            [':t' => $d['title'], ':m' => $d['meta_desc'] ?? '', ':b' => $d['body'] ?? '', ':s' => $slug]
        );
    }

    /** A copy of a page as a new draft ("Title (copy)", its own address). */
    public static function duplicate(int $id, ?int $by): int
    {
        $p = self::find($id);
        if ($p === null) {
            return 0;
        }
        $title = mb_substr((string) $p['title'] . ' (copy)', 0, 160);
        $slug = self::uniqueSlug($p['slug'] . '-copy');
        $cols = ['title', 'slug', 'body', 'excerpt', 'meta_desc', 'seo_title', 'og_title', 'og_desc', 'og_image', 'image_alt', 'featured_image', 'canonical_url', 'robots', 'author_id', 'editor_mode'];
        $vals = [];
        foreach ($cols as $c) { $vals[":$c"] = $p[$c] ?? null; }
        $vals[':title'] = $title;
        $vals[':slug'] = $slug;
        $vals[':canonical_url'] = null;                                  // the copy is its own page
        Database::execute('INSERT INTO pages (`' . implode('`, `', $cols) . '`, status, is_system, version, created_at, updated_at, updated_by) VALUES (:'
            . implode(', :', $cols) . ", 'draft', 0, 1, NOW(), NOW(), :by)", $vals + [':by' => $by]);
        return Database::lastInsertId();
    }

    /** @return string '' when deleted, else why not */
    public static function delete(int $id): string
    {
        $p = self::find($id);
        if ($p === null) {
            return 'This page no longer exists.';
        }
        if ((int) $p['is_system'] === 1) {
            return '“' . $p['title'] . '” is a built-in page of the site and cannot be deleted. You can change its text.';
        }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            Database::execute('DELETE FROM page_autosaves WHERE page_id = :id', [':id' => $id]);
            Database::execute('DELETE FROM pages WHERE id = :id', [':id' => $id]);
            if (self::isPublic($p)) {
                Gone::add(self::path($p), 'page deleted');                // it was public: answer 410 from now on
            }
            $pdo->commit();
            PageCache::flush('pages');
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            error_log('[Pages] delete failed: ' . $e->getMessage());
            return 'The page could not be deleted (a database error). Nothing was changed.';
        }
        SitemapStore::dirty(['page']);
        Nav::flush();                       // menus link pages by id: titles, addresses and status follow
        return '';
    }

    /** Publish now or return to draft (from the list). @return string '' or why not */
    public static function setStatus(int $id, string $status, ?int $by): string
    {
        $p = self::find($id);
        if ($p === null) { return 'This page no longer exists.'; }
        if ((int) $p['is_system'] === 1) { return 'Built-in pages are always published.'; }
        $pub = $status === 'published';
        Database::execute('UPDATE pages SET status = :s, published_at = ' . ($pub ? 'IF(published_at IS NULL OR status <> \'published\', NOW(), published_at)' : 'published_at')
            . ', version = version + 1, updated_by = :by, updated_at = NOW() WHERE id = :id', [':s' => $pub ? 'published' : 'draft', ':by' => $by, ':id' => $id]);
        if ($pub) { Gone::remove(self::path($p)); Database::execute('DELETE FROM redirects WHERE from_path = :p', [':p' => self::path($p)]); }
        SitemapStore::dirty(['page']);
        Nav::flush();                       // menus link pages by id: titles, addresses and status follow
        return '';
    }

    // ------------------------------------------------------------------ autosave (private working copies)

    public static function draftKey(int $pageId, string $clientKey): string
    {
        return $pageId > 0 ? md5('page:' . $pageId) : (preg_match('/^[a-f0-9]{32}$/', $clientKey) ? $clientKey : '');
    }

    /**
     * Store this editor's working copy. A request older than the stored one (a lower sequence number from the same
     * editor) is ignored. @return array{status:string,saved_at?:string,seq?:int}
     */
    public static function autosave(int $userId, int $pageId, string $key, int $baseVersion, array $fields, int $seq): array
    {
        $key = self::draftKey($pageId, $key);
        if ($key === '') { return ['status' => 'error', 'error' => 'Missing draft key.']; }
        if ($pageId > 0 && self::find($pageId) === null) { return ['status' => 'gone', 'error' => 'This page no longer exists.']; }
        $json = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false || strlen($json) > 4_000_000) { return ['status' => 'too_large', 'error' => 'Too large to autosave: press Save to keep your work.']; }
        $cur = Database::selectOne('SELECT client_seq FROM page_autosaves WHERE draft_key = :k AND user_id = :u', [':k' => $key, ':u' => $userId]);
        if ($cur !== null && (int) $cur['client_seq'] > $seq) {
            return ['status' => 'stale'];
        }
        Database::execute(
            'INSERT INTO page_autosaves (draft_key, page_id, user_id, base_version, fields, fields_hash, client_seq, updated_at) VALUES (:k, :p, :u, :v, :f, :h, :s, NOW())
             ON DUPLICATE KEY UPDATE page_id = VALUES(page_id), base_version = VALUES(base_version), fields = VALUES(fields), fields_hash = VALUES(fields_hash), client_seq = VALUES(client_seq), updated_at = NOW()',
            [':k' => $key, ':p' => $pageId > 0 ? $pageId : null, ':u' => $userId, ':v' => $baseVersion, ':f' => $json, ':h' => sha1($json), ':s' => $seq]
        );
        return ['status' => 'saved', 'saved_at' => date('c'), 'seq' => $seq];
    }

    /** This editor's working copy of a page (or of a new page by key), when there is one. */
    public static function autosaved(int $userId, int $pageId, string $key = ''): ?array
    {
        $key = self::draftKey($pageId, $key);
        if ($key === '') { return null; }
        $r = Database::selectOne('SELECT * FROM page_autosaves WHERE draft_key = :k AND user_id = :u', [':k' => $key, ':u' => $userId]);
        if ($r === null) { return null; }
        $r['fields'] = json_decode((string) $r['fields'], true) ?: [];
        return $r;
    }

    public static function clearAutosave(int $userId, int $pageId, string $key = ''): void
    {
        $key = self::draftKey($pageId, $key);
        if ($key !== '') {
            Database::execute('DELETE FROM page_autosaves WHERE draft_key = :k AND user_id = :u', [':k' => $key, ':u' => $userId]);
        }
    }

    /** Working copies of new pages that were never saved (this editor's), newest first. */
    public static function unsavedNew(int $userId): array
    {
        return Database::select('SELECT draft_key, fields, updated_at FROM page_autosaves WHERE user_id = :u AND page_id IS NULL ORDER BY updated_at DESC LIMIT 10', [':u' => $userId]);
    }
}
