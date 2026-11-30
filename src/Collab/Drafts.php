<?php

declare(strict_types=1);

namespace App\Collab;

use App\Database;

/**
 * Autosaved working copies (table article_drafts) and their checkpoints (article_draft_checkpoints).
 *
 * A working copy holds the whole editor form of one person for one story: every field, not only the text. It is
 * private, never shown on the site and never changes the story: publishing, scheduling, notifications, sitemaps and
 * caches only follow an explicit Save / Update / Publish. A new story's copy (article_id NULL) is identified by a
 * draft key the server issues on the first autosave; every new story has its own.
 *
 * Every write is ordered: the client sends its tab id and a sequence number, and the revision of the copy it last saw.
 *  - an older request of the same tab that arrives late is ignored ("stale");
 *  - a copy written meanwhile by another tab or device is never overwritten silently ("conflict"), unless the person
 *    chose to keep this tab's version ("force"), and then the other version is kept as a checkpoint first.
 * The copy remembers the story version it started from, so applying it later goes through the normal merge.
 *
 * Checkpoints: the first write, then at most one every Config::checkpointMinutes() while the text changes, plus one
 * before a copy is discarded or replaced by a recovery. Config::checkpointKeep() are kept per person and story; the
 * newest is never removed.
 *
 * New stories, lifecycle of the key:
 *  - the editor page issues a key (issueKey(): random part + HMAC of the person), so even the first autosave, also one
 *    sent while the page closes, and the form's Save use the same key: a new story never gets two copies;
 *  - Save turns the copy into the story (settle()), Discard removes it (discard(), discardForever()); either way the key
 *    is closed (table article_draft_closed), and a late autosave with a closed or unknown key is refused ("gone")
 *    instead of creating a new copy;
 *  - newStories() lists only copies with something to recover; a copy whose headline became one of the person's saved
 *    stories after the copy was started (left behind by older versions) is moved into that story's history.
 */
final class Drafts
{
    /** Largest working copy accepted (bytes of JSON). */
    public const MAX_BYTES = 3_000_000;

    /** What triggered a save (recorded on checkpoints). */
    public const SOURCES = ['auto', 'blur', 'section', 'leave', 'recover', 'retry', 'manual', 'discard', 'replaced'];

    /** Closed keys are remembered this long (late autosaves arrive within seconds; this covers tabs left open). */
    private const CLOSED_DAYS = 90;

    /** Empty copies (nothing typed) are hidden from the list and removed after this many hours. */
    private const EMPTY_HOURS = 24;

    /** A draft key for a new story, issued by the editor page for this person (nothing is stored until an autosave). */
    public static function issueKey(int $userId): string
    {
        $nonce = bin2hex(random_bytes(8));
        return $nonce . self::sign($userId, $nonce);
    }

    /** The key was issued by issueKey() for this person. */
    public static function issued(string $key, int $userId): bool
    {
        return preg_match('/^[a-f0-9]{32}$/', $key) === 1 && hash_equals(self::sign($userId, substr($key, 0, 16)), substr($key, 16));
    }

    /**
     * Store a working copy.
     *
     * @param array<string,mixed> $fields form fields (strings and lists of strings)
     * @param array{id?:string,seq?:int,rev?:int,hash?:string,source?:string,force?:bool,replace?:bool} $client
     * @return array{status:string,rev:int,updated_at:string,draft_key:?string,draft_id:int,checkpoint_id:?int,server?:array}
     *         status: saved | unchanged | stale | conflict | throttled | too_large | gone (a new story's key that was
     *         saved, discarded or never issued: nothing is written)
     */
    public static function save(?int $articleId, ?string $draftKey, int $userId, int $baseVersion, array $fields, array $client = []): array
    {
        $clean = self::clean($fields);
        $json = (string) json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $none = ['rev' => 0, 'updated_at' => '', 'draft_key' => $draftKey, 'draft_id' => 0, 'checkpoint_id' => null];
        if (strlen($json) > self::MAX_BYTES) {
            return ['status' => 'too_large'] + $none;
        }
        $hash   = sha1($json);
        $tab    = substr(preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($client['id'] ?? '')) ?? '', 0, 24);
        $seq    = max(0, (int) ($client['seq'] ?? 0));
        $known  = max(0, (int) ($client['rev'] ?? 0));
        $chash  = substr(preg_replace('/[^A-Za-z0-9]/', '', (string) ($client['hash'] ?? '')) ?? '', 0, 40);
        $source = in_array($client['source'] ?? '', self::SOURCES, true) ? (string) $client['source'] : 'auto';
        $force  = !empty($client['force']);
        $draftKey = $articleId === null && is_string($draftKey) && preg_match('/^[a-f0-9]{32}$/', $draftKey) ? $draftKey : null;

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $cur = self::row($articleId, $draftKey, $userId, true);
            if ($cur !== null) {
                $base = ['rev' => (int) $cur['rev'], 'updated_at' => (string) $cur['updated_at'], 'draft_key' => $cur['draft_key'], 'draft_id' => (int) $cur['id'], 'checkpoint_id' => null];
                if ($tab !== '' && $cur['client_id'] === $tab && $seq > 0 && $seq <= (int) $cur['client_seq']) {
                    $pdo->commit();
                    return ['status' => 'stale'] + $base;          // an older request of this tab, overtaken by a newer one
                }
                if ($cur['client_id'] !== '' && $cur['client_id'] !== $tab && (int) $cur['rev'] > $known && $cur['fields_hash'] !== $hash) {
                    if (!$force) {
                        $pdo->commit();
                        return ['status' => 'conflict', 'server' => ['rev' => (int) $cur['rev'], 'at' => (string) $cur['updated_at']]] + $base;
                    }
                    self::checkpoint($cur, 'replaced');            // keep the other tab's version before this one wins
                } elseif (!empty($client['replace']) && $cur['fields_hash'] !== $hash) {
                    self::checkpoint($cur, 'replaced');            // a copy this page did not take over (not restored): kept, not lost
                }
                if ($cur['fields_hash'] === $hash) {
                    Database::execute('UPDATE article_drafts SET client_id = :c, client_seq = :s, client_hash = :h WHERE id = :id',
                        [':c' => $tab, ':s' => $seq, ':h' => $chash, ':id' => (int) $cur['id']]);
                    $pdo->commit();
                    return ['status' => 'unchanged'] + $base;
                }
                if ((int) Database::scalar('SELECT TIMESTAMPDIFF(SECOND, updated_at, NOW()) FROM article_drafts WHERE id = :id', [':id' => (int) $cur['id']]) < 1
                    && $cur['client_id'] === $tab && !in_array($source, ['leave', 'recover'], true)) {
                    $pdo->commit();
                    return ['status' => 'throttled'] + $base;      // at most one write a second per copy
                }
                Database::execute(
                    'UPDATE article_drafts SET base_version = :b, rev = rev + 1, fields = :f, fields_hash = :h, client_id = :c, client_seq = :s, client_hash = :ch, updated_at = NOW() WHERE id = :id',
                    [':b' => $baseVersion, ':f' => $json, ':h' => $hash, ':c' => $tab, ':s' => $seq, ':ch' => $chash, ':id' => (int) $cur['id']]
                );
                $id = (int) $cur['id'];
            } else {
                if ($articleId === null && $draftKey !== null) {
                    // FOR UPDATE also locks the gap: a settle/discard closing this key waits until this write is
                    // committed (and then removes it), so a late autosave can never leave a copy behind
                    $closed = Database::scalar('SELECT 1 FROM article_draft_closed WHERE user_id = :u AND draft_key = :k FOR UPDATE', [':u' => $userId, ':k' => $draftKey]);
                    if ($closed || !self::issued($draftKey, $userId)) {
                        $pdo->commit();
                        return ['status' => 'gone'] + $none;
                    }
                }
                // a new story: the key the editor page issued, or (older pages) a new one; never a key the client made up
                $key = $articleId === null ? ($draftKey ?? bin2hex(random_bytes(16))) : null;
                Database::execute(
                    'INSERT INTO article_drafts (article_id, user_id, draft_key, base_version, rev, fields, fields_hash, client_id, client_seq, client_hash, updated_at)
                     VALUES (:a, :u, :k, :b, 1, :f, :h, :c, :s, :ch, NOW())',
                    [':a' => $articleId, ':u' => $userId, ':k' => $key, ':b' => $baseVersion, ':f' => $json, ':h' => $hash, ':c' => $tab, ':s' => $seq, ':ch' => $chash]
                );
                $id = Database::lastInsertId();
            }
            $row = (array) Database::selectOne('SELECT * FROM article_drafts WHERE id = :id', [':id' => $id]);
            $cp = self::checkpointIfDue($row, $source);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return ['status' => 'saved', 'rev' => (int) $row['rev'], 'updated_at' => (string) $row['updated_at'], 'draft_key' => $row['draft_key'], 'draft_id' => (int) $row['id'], 'checkpoint_id' => $cp];
    }

    /** @return array<string,mixed>|null the copy with 'data' = decoded fields */
    public static function get(?int $articleId, ?string $draftKey, int $userId): ?array
    {
        $r = self::row($articleId, $draftKey, $userId);
        if ($r === null) {
            return null;
        }
        $r['data'] = json_decode((string) $r['fields'], true) ?: [];
        return $r;
    }

    /**
     * A person's recoverable working copies of stories not saved yet, newest first: id, draft_key, title, words,
     * updated_at. Copies with nothing typed are left out, and copies that already became one of the person's stories
     * are moved into that story's history (see reconcile()), so only genuine unsaved work is listed.
     */
    public static function newStories(int $userId, int $limit = 20): array
    {
        $out = [];
        $rows = Database::select('SELECT * FROM article_drafts WHERE article_id IS NULL AND user_id = :u AND draft_key IS NOT NULL ORDER BY updated_at DESC, id DESC LIMIT 100', [':u' => $userId]);
        foreach ($rows as $r) {
            $f = json_decode((string) $r['fields'], true) ?: [];
            if (self::reconcile($r, $f)) {
                continue;
            }
            if (self::isEmpty($f)) {
                continue;
            }
            if (count($out) < $limit) {
                $out[] = ['id' => (int) $r['id'], 'draft_key' => (string) $r['draft_key'], 'title' => trim((string) ($f['title'] ?? '')),
                    'words' => self::words($f), 'updated_at' => (string) $r['updated_at']];
            }
        }
        return $out;
    }

    /** Remove a working copy; its last state stays recoverable as a checkpoint ("discard"). */
    public static function discard(?int $articleId, ?string $draftKey, int $userId): void
    {
        $r = self::row($articleId, $draftKey, $userId);
        if ($r === null) {
            return;
        }
        self::checkpoint($r, 'discard');
        if ($r['article_id'] === null) {
            self::close($userId, (string) $r['draft_key'], 'discarded');
        }
        Database::execute('DELETE FROM article_drafts WHERE id = :id', [':id' => (int) $r['id']]);
    }

    /**
     * Discard unsaved new stories for good (the "Unsaved new stories" list): the working copy and its autosave
     * checkpoints are deleted and the key is closed. Only this person's new-story copies are touched; saved stories
     * and other people's copies never are. $keys null = all of them. Returns how many copies were removed.
     *
     * @param list<string>|null $keys
     */
    public static function discardForever(int $userId, ?array $keys): int
    {
        if ($keys !== null) {
            $keys = array_values(array_unique(array_filter(array_map('strval', $keys), static fn (string $k): bool => preg_match('/^[a-f0-9]{32}$/', $k) === 1)));
            if ($keys === []) {
                return 0;
            }
        }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $p = [':u' => $userId];
            $in = '';
            if ($keys !== null) {
                $ph = [];
                foreach ($keys as $i => $k) {
                    $ph[] = ':k' . $i;
                    $p[':k' . $i] = $k;
                }
                $in = ' AND draft_key IN (' . implode(',', $ph) . ')';
            }
            $rows = Database::select('SELECT id, draft_key FROM article_drafts WHERE article_id IS NULL AND user_id = :u AND draft_key IS NOT NULL' . $in . ' FOR UPDATE', $p);
            foreach ($rows as $r) {
                self::close($userId, (string) $r['draft_key'], 'discarded');
                Database::execute('DELETE FROM article_draft_checkpoints WHERE user_id = :u AND article_id IS NULL AND draft_key = :k', [':u' => $userId, ':k' => (string) $r['draft_key']]);
                Database::execute('DELETE FROM article_drafts WHERE id = :id AND user_id = :u', [':id' => (int) $r['id'], ':u' => $userId]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return count($rows);
    }

    /** The copy became a saved story (or the story was saved): remove it without a checkpoint (the save is the record). */
    public static function settle(?int $articleId, ?string $draftKey, int $userId, ?int $newArticleId = null): void
    {
        if ($articleId === null && $draftKey !== null) {
            // closed first: an autosave of this key still running finishes before this, and is removed below
            self::close($userId, $draftKey, 'saved', $newArticleId);
        }
        $r = self::row($articleId, $draftKey, $userId);
        if ($r !== null) {
            Database::execute('DELETE FROM article_drafts WHERE id = :id', [':id' => (int) $r['id']]);
        }
        if ($articleId === null && $draftKey !== null && $newArticleId !== null) {   // the new story's checkpoints now belong to it
            Database::execute('UPDATE article_draft_checkpoints SET article_id = :a, draft_key = NULL WHERE user_id = :u AND draft_key = :k',
                [':a' => $newArticleId, ':u' => $userId, ':k' => $draftKey]);
        }
    }

    /** A person's checkpoints of one story (or one new story), newest first. */
    public static function checkpoints(?int $articleId, ?string $draftKey, int $userId, int $limit = 50): array
    {
        [$w, $p] = self::scope($articleId, $draftKey, $userId);
        return Database::select('SELECT id, source, base_version, fields_hash, words, created_at FROM article_draft_checkpoints WHERE ' . $w . ' ORDER BY id DESC LIMIT ' . max(1, min(200, $limit)), $p);
    }

    /** One checkpoint of this person (null for anyone else's), with 'data' = decoded fields. */
    public static function checkpointGet(int $id, int $userId): ?array
    {
        $r = Database::selectOne('SELECT * FROM article_draft_checkpoints WHERE id = :id AND user_id = :u', [':id' => $id, ':u' => $userId]);
        if ($r !== null) {
            $r['data'] = json_decode((string) $r['fields'], true) ?: [];
        }
        return $r;
    }

    // ------------------------------------------------------------------ internals

    private static function sign(int $userId, string $nonce): string
    {
        $s = (string) (\App\Settings::raw('draft_key_secret') ?? '');
        if (strlen($s) < 32) {
            $s = bin2hex(random_bytes(32));
            \App\Settings::set('draft_key_secret', $s);
        }
        return substr(hash_hmac('sha256', 'draft|' . $userId . '|' . $nonce, $s), 0, 16);
    }

    /** Record that a new story's key is finished (saved | discarded | empty); later autosaves of it are refused. */
    private static function close(int $userId, string $key, string $reason, ?int $articleId = null): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $key)) {
            return;
        }
        Database::execute(
            'INSERT INTO article_draft_closed (user_id, draft_key, reason, article_id, closed_at) VALUES (:u, :k, :r, :a, NOW())
             ON DUPLICATE KEY UPDATE reason = VALUES(reason), article_id = COALESCE(VALUES(article_id), article_id)',
            [':u' => $userId, ':k' => $key, ':r' => $reason, ':a' => $articleId]
        );
        if (random_int(1, 50) === 1) {
            Database::execute('DELETE FROM article_draft_closed WHERE closed_at < NOW() - INTERVAL ' . self::CLOSED_DAYS . ' DAY');
        }
    }

    /** Nothing a person typed: no headline, summary, text or tags. */
    private static function isEmpty(array $f): bool
    {
        foreach (['title', 'subtitle', 'tags'] as $k) {
            if (trim((string) ($f[$k] ?? '')) !== '') {
                return false;
            }
        }
        return trim(strip_tags((string) ($f['content'] ?? ''), '<img><iframe><video><figure>')) === '';
    }

    /**
     * Tidy one new-story copy before it is listed. Returns true when it was removed:
     *  - nothing typed and untouched for EMPTY_HOURS (a copy being started in another tab right now is left alone);
     *  - its headline is one of this person's stories (written, credited or created by them) created after the copy was
     *    started: the copy became that story, with the key lost by an older version of the editor. Its last state and
     *    its checkpoints are moved into that story's history (revisions.php), so nothing is lost.
     */
    private static function reconcile(array $r, array $f): bool
    {
        $userId = (int) $r['user_id'];
        $key = (string) $r['draft_key'];
        if (self::isEmpty($f)) {
            if (strtotime((string) $r['updated_at']) < time() - self::EMPTY_HOURS * 3600) {
                self::discardForever($userId, [$key]);
                return true;
            }
            return false;
        }
        $title = trim((string) ($f['title'] ?? ''));
        if ($title === '') {
            return false;
        }
        $first = (string) (Database::scalar('SELECT MIN(created_at) FROM article_draft_checkpoints WHERE user_id = :u AND draft_key = :k', [':u' => $userId, ':k' => $key]) ?: '');
        $since = $first !== '' && strtotime($first) < strtotime((string) $r['updated_at']) ? $first : (string) $r['updated_at'];
        $art = Database::scalar(
            "SELECT a.id FROM articles a
             WHERE a.title = :t AND a.created_at >= :s
               AND (a.author_id = :u1
                    OR EXISTS (SELECT 1 FROM article_authors aa WHERE aa.article_id = a.id AND aa.user_id = :u2)
                    OR EXISTS (SELECT 1 FROM article_events ev WHERE ev.article_id = a.id AND ev.user_id = :u3 AND ev.action = 'create'))
             ORDER BY a.id LIMIT 1",
            [':t' => $title, ':s' => $since, ':u1' => $userId, ':u2' => $userId, ':u3' => $userId]
        );
        if ($art === null || $art === false) {
            return false;
        }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $cur = Database::selectOne('SELECT * FROM article_drafts WHERE id = :id AND user_id = :u AND article_id IS NULL FOR UPDATE', [':id' => (int) $r['id'], ':u' => $userId]);
            if ($cur !== null) {
                Database::execute('UPDATE article_draft_checkpoints SET article_id = :a, draft_key = NULL WHERE user_id = :u AND article_id IS NULL AND draft_key = :k',
                    [':a' => (int) $art, ':u' => $userId, ':k' => $key]);
                self::checkpoint(['article_id' => (int) $art] + $cur, 'saved');   // its last state, in the story's history
                self::close($userId, $key, 'saved', (int) $art);
                Database::execute('DELETE FROM article_drafts WHERE id = :id', [':id' => (int) $cur['id']]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[Drafts] reconcile ' . (int) $r['id'] . ': ' . $e->getMessage());
            return false;
        }
        return true;
    }

    private static function row(?int $articleId, ?string $draftKey, int $userId, bool $lock = false): ?array
    {
        if ($articleId === null && $draftKey === null) {
            return null;                                           // a new story without a key has no copy yet
        }
        [$w, $p] = self::scope($articleId, $draftKey, $userId);
        return Database::selectOne('SELECT * FROM article_drafts WHERE ' . $w . ' LIMIT 1' . ($lock ? ' FOR UPDATE' : ''), $p);
    }

    /** @return array{0:string,1:array<string,mixed>} WHERE clause and parameters for one person's copy of one story */
    private static function scope(?int $articleId, ?string $draftKey, int $userId): array
    {
        return $articleId !== null
            ? ['article_id = :a AND user_id = :u', [':a' => $articleId, ':u' => $userId]]
            : ['article_id IS NULL AND user_id = :u AND draft_key = :k', [':u' => $userId, ':k' => (string) $draftKey]];
    }

    private static function checkpointIfDue(array $row, string $source): ?int
    {
        [$w, $p] = self::scope($row['article_id'] !== null ? (int) $row['article_id'] : null, $row['draft_key'], (int) $row['user_id']);
        $last = Database::selectOne('SELECT fields_hash, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age FROM article_draft_checkpoints WHERE ' . $w . ' ORDER BY id DESC LIMIT 1', $p);
        if ($last !== null && $last['fields_hash'] === $row['fields_hash']) {
            return null;
        }
        $due = $last === null || (int) $last['age'] >= Config::checkpointMinutes() * 60 || in_array($source, ['recover', 'leave', 'manual'], true);
        return $due ? self::checkpoint($row, $source) : null;
    }

    private static function checkpoint(array $row, string $source): int
    {
        $f = json_decode((string) $row['fields'], true) ?: [];
        Database::execute(
            'INSERT INTO article_draft_checkpoints (user_id, article_id, draft_key, source, base_version, fields, fields_hash, words, created_at)
             VALUES (:u, :a, :k, :s, :b, :f, :h, :w, NOW())',
            [':u' => (int) $row['user_id'], ':a' => $row['article_id'], ':k' => $row['article_id'] === null ? $row['draft_key'] : null, ':s' => $source,
             ':b' => (int) $row['base_version'], ':f' => (string) $row['fields'], ':h' => (string) $row['fields_hash'], ':w' => self::words($f)]
        );
        $id = Database::lastInsertId();
        Database::execute('UPDATE article_drafts SET checkpoint_at = NOW() WHERE id = :id', [':id' => (int) $row['id']]);
        // retention: the newest Config::checkpointKeep() of this person and story (the one just written is the newest)
        [$w, $p] = self::scope($row['article_id'] !== null ? (int) $row['article_id'] : null, $row['draft_key'], (int) $row['user_id']);
        $cut = Database::scalar('SELECT id FROM article_draft_checkpoints WHERE ' . $w . ' ORDER BY id DESC LIMIT 1 OFFSET ' . (Config::checkpointKeep() - 1), $p);
        if ($cut !== null && $cut !== false) {
            Database::execute('DELETE FROM article_draft_checkpoints WHERE ' . $w . ' AND id < :cut', $p + [':cut' => (int) $cut]);
        }
        return $id;
    }

    private static function words(array $f): int
    {
        $t = trim(html_entity_decode(strip_tags((string) ($f['content'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return $t === '' ? 0 : count(preg_split('/\s+/u', $t) ?: []);
    }

    /** Keep strings and lists of strings with sane names only; never the CSRF token, button values or control fields. */
    private static function clean(array $fields): array
    {
        $out = [];
        foreach ($fields as $k => $v) {
            $k = (string) $k;
            if (!preg_match('/^[a-z][a-z0-9_]{0,40}(\[[a-z0-9_]{0,40}\]){0,3}$/i', $k)
                || in_array($k, ['_csrf', 'wf_action', 'base_version', 'confirm_duplicate', 'draft_key'], true)) {
                continue;
            }
            if (is_string($v)) {
                $out[$k] = $v;
            } elseif (is_array($v)) {
                $out[$k] = array_values(array_map('strval', array_filter($v, 'is_scalar')));
            }
        }
        return $out;
    }
}
