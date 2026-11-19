<?php

declare(strict_types=1);

namespace App;

/**
 * Media Trash: originals replaced by an optimised copy ("original") and whole assets deleted from the
 * library ("asset"). Files are moved to storage/media-trash (not web-accessible) and kept for the
 * retention period (Media Settings, 24 h by default). The cleanup job (tools/cron.php, and the request
 * scheduler as a fallback) deletes expired entries, but only after checking again that nothing uses
 * them and that the optimised file they belong to still exists. Every decision is logged.
 */
final class MediaTrash
{
    private static function dir(string $sub): string
    {
        $d = Media::abs(Media::TRASH . '/' . $sub);
        if (!is_dir($d)) {
            @mkdir($d, 0775, true);
        }
        $deny = Media::abs(Media::TRASH . '/.htaccess');
        if (!is_file($deny)) {
            @file_put_contents($deny, "Require all denied\n");
        }
        return $d;
    }

    /** Move a file; across file systems copy, verify and delete. */
    private static function move(string $from, string $to): bool
    {
        if (!is_dir(dirname($to)) && !@mkdir(dirname($to), 0775, true)) {
            return false;
        }
        if (@rename($from, $to)) {
            return true;
        }
        $h = sha1_file($from);
        if ($h !== false && @copy($from, $to) && sha1_file($to) === $h) {
            return @unlink($from);
        }
        @unlink($to);
        return false;
    }

    private static function expires(): string
    {
        return date('Y-m-d H:i:s', time() + MediaSettings::trashHours() * 3600);
    }

    /**
     * Keep a replaced original. Returns the trash id, or null when the file could not be moved (it then stays where it was).
     */
    public static function trashOriginal(array $m, string $abs, string $optimizedRel, string $note = 'Replaced by the optimised copy'): ?int
    {
        if (!is_file($abs)) {
            return null;
        }
        $rel = ltrim(substr($abs, strlen(APP_ROOT)), '/');
        $p = ImageEngine::probe($abs);
        $bytes = (int) filesize($abs);
        $sha = sha1_file($abs) ?: null;
        $destRel = Media::TRASH . '/originals/' . date('Y-m') . '/' . (int) $m['id'] . '-' . bin2hex(random_bytes(3)) . '-' . basename($abs);
        self::dir('originals/' . date('Y-m'));
        if (!self::move($abs, Media::abs($destRel))) {
            Media::log((int) $m['id'], 'trash', 'Could not move the original ' . basename($abs) . ' to the Trash.', [], 'error');
            return null;
        }
        Database::execute('INSERT INTO media_trash (media_id, kind, path, restore_url, original_name, format, mime, width, height, bytes, sha1, optimized_url, note, trashed_by, trashed_at, expires_at)
                           VALUES (:m, \'original\', :p, :r, :on, :f, :mi, :w, :h, :b, :s, :o, :n, :by, NOW(), :e)', [
            ':m' => (int) $m['id'], ':p' => $destRel, ':r' => str_starts_with($rel, 'assets/') ? $rel : null, ':on' => $m['original_name'] ?: basename($abs),
            ':f' => $p['format'] ?? null, ':mi' => $p['mime'] ?? null, ':w' => $p['width'] ?? null, ':h' => $p['height'] ?? null, ':b' => $bytes, ':s' => $sha,
            ':o' => $optimizedRel, ':n' => mb_substr($note, 0, 500), ':by' => Auth::id(), ':e' => self::expires(),
        ]);
        $id = Database::lastInsertId();
        Media::log((int) $m['id'], 'trash', 'Original ' . basename($abs) . ' (' . Media::humanBytes($bytes) . ') moved to the Trash; kept for ' . MediaSettings::trashHours() . ' h.', ['trash_id' => $id]);
        return $id;
    }

    /**
     * Move a library asset (delivered file, sizes, kept original) to the Trash.
     * Refused while published content, a public gallery or a site setting uses it.
     * @return array{ok:bool,message:string,uses?:list<array>}
     */
    public static function trashAsset(int $id, ?int $by): array
    {
        $m = Media::find($id);
        if ($m === null || $m['status'] !== 'active') {
            return ['ok' => false, 'message' => 'Not found (or already in the Trash).'];
        }
        $uses = MediaUsage::scan($m);
        $live = array_values(array_filter($uses, static fn (array $u): bool => $u['live']));
        if ($live !== []) {
            return ['ok' => false, 'message' => '“' . ($m['filename'] ?: basename((string) $m['url'])) . '” is used by ' . MediaUsage::summary($live) . ' and was not moved to the Trash.', 'uses' => $live];
        }
        $files = [];
        foreach (array_unique(array_merge([(string) $m['url']], array_column(Media::derivatives($id), 'url'), $m['original_url'] ? [(string) $m['original_url']] : [])) as $rel) {
            $rel = ltrim((string) $rel, '/');
            if ($rel !== '' && is_file(Media::abs($rel))) {
                $files[] = $rel;
            }
        }
        Database::execute('INSERT INTO media_trash (media_id, kind, path, restore_url, original_name, format, mime, width, height, bytes, sha1, note, trashed_by, trashed_at, expires_at)
                           VALUES (:m, \'asset\', \'\', :r, :on, :f, :mi, :w, :h, :b, :s, :n, :by, NOW(), :e)', [
            ':m' => $id, ':r' => (string) $m['url'], ':on' => $m['filename'] ?: basename((string) $m['url']), ':f' => $m['format'], ':mi' => $m['mime'],
            ':w' => $m['width'], ':h' => $m['height'], ':b' => (int) ($m['bytes'] ?? 0), ':s' => $m['sha1'],
            ':n' => $uses !== [] ? 'Was used by unpublished content: ' . MediaUsage::summary($uses) : null, ':by' => $by, ':e' => self::expires(),
        ]);
        $tid = Database::lastInsertId();
        $sub = 'assets/' . $tid;
        self::dir($sub);
        $moved = [];
        foreach ($files as $rel) {
            $to = Media::TRASH . '/' . $sub . '/' . basename($rel);
            if (!self::move(Media::abs($rel), Media::abs($to))) {
                foreach ($moved as $mv) {                           // roll back: put back what was moved
                    self::move(Media::abs($mv['to']), Media::abs($mv['from']));
                }
                Database::execute('DELETE FROM media_trash WHERE id = :id', [':id' => $tid]);
                Media::log($id, 'trash', 'Could not move ' . basename($rel) . ' to the Trash; nothing was changed.', [], 'error', $by);
                return ['ok' => false, 'message' => 'Could not move the files to the Trash; nothing was changed.'];
            }
            $moved[] = ['from' => $rel, 'to' => $to];
        }
        Database::execute('UPDATE media_trash SET path = :p, files = :f WHERE id = :id', [':p' => Media::TRASH . '/' . $sub, ':f' => json_encode($moved, JSON_UNESCAPED_SLASHES), ':id' => $tid]);
        Database::execute("UPDATE media SET status = 'trashed', trashed_at = NOW(), trashed_by = :by, updated_at = NOW() WHERE id = :id", [':by' => $by, ':id' => $id]);
        Media::log($id, 'trash', 'Moved to the Trash (' . count($moved) . ' file(s)).' . ($uses !== [] ? ' It was used by unpublished content: ' . MediaUsage::summary($uses) . '.' : ''), ['trash_id' => $tid], 'info', $by);
        SitemapStore::dirty(['image']);
        return ['ok' => true, 'message' => 'Moved to the Trash.' . ($uses !== [] ? ' Note: it is still linked from unpublished content (' . MediaUsage::summary($uses) . ').' : '')];
    }

    /** @return array{ok:bool,message:string} */
    public static function restore(int $trashId, ?int $by): array
    {
        $t = self::find($trashId);
        if ($t === null || $t['status'] !== 'trashed') {
            return ['ok' => false, 'message' => 'This item is no longer in the Trash.'];
        }
        if ($t['kind'] === 'original') {
            $dest = (string) ($t['restore_url'] ?? '');
            if ($dest === '' || is_file(Media::abs($dest))) {
                $dest = dirname((string) $t['optimized_url'] ?: Media::ROOT . '/' . date('Y/m')) . '/' . preg_replace('/^\d+-[0-9a-f]{6}-/', 'original-', basename((string) $t['path']));
            }
            if (is_file(Media::abs($dest)) || !is_file(Media::abs((string) $t['path'])) || !self::move(Media::abs((string) $t['path']), Media::abs($dest))) {
                return ['ok' => false, 'message' => 'The original could not be restored (the file is missing or its address is taken).'];
            }
            if ($t['media_id'] !== null) {
                Database::execute('UPDATE media SET original_url = :u, updated_at = NOW() WHERE id = :id', [':u' => $dest, ':id' => (int) $t['media_id']]);
            }
            self::finish($trashId, 'restored', 'Restored to /' . $dest);
            Media::log($t['media_id'] !== null ? (int) $t['media_id'] : null, 'restore', 'Original restored to /' . $dest . '. The optimised copy is still the delivered file.', [], 'info', $by);
            return ['ok' => true, 'message' => 'Original restored to /' . $dest . '. The optimised file is still the one delivered.'];
        }
        $moved = json_decode((string) $t['files'], true) ?: [];
        foreach ($moved as $mv) {
            if (is_file(Media::abs($mv['from']))) {
                return ['ok' => false, 'message' => 'Not restored: a different file now uses the address /' . $mv['from'] . '.'];
            }
        }
        foreach ($moved as $mv) {
            if (!self::move(Media::abs($mv['to']), Media::abs($mv['from']))) {
                Media::log((int) $t['media_id'], 'restore', 'Could not restore ' . basename($mv['from']) . '.', [], 'error', $by);
                return ['ok' => false, 'message' => 'Could not restore ' . basename($mv['from']) . '. Files restored so far stay in place; try again.'];
            }
        }
        if ($t['media_id'] !== null) {
            Database::execute("UPDATE media SET status = 'active', trashed_at = NULL, trashed_by = NULL, updated_at = NOW() WHERE id = :id", [':id' => (int) $t['media_id']]);
        }
        self::finish($trashId, 'restored', 'Restored');
        @rmdir(Media::abs((string) $t['path']));
        Media::log($t['media_id'] !== null ? (int) $t['media_id'] : null, 'restore', 'Restored from the Trash.', [], 'info', $by);
        SitemapStore::dirty(['image']);
        return ['ok' => true, 'message' => 'Restored to the library.'];
    }

    /**
     * Delete permanently. Re-checks usage first: anything still live blocks it; with $auto (the cleanup
     * job) any use at all blocks it. The optimised file of an original must exist, or the original is kept.
     * @return array{ok:bool,message:string}
     */
    public static function purge(int $trashId, ?int $by, bool $auto = false): array
    {
        $t = self::find($trashId);
        if ($t === null || $t['status'] !== 'trashed') {
            return ['ok' => false, 'message' => 'This item is no longer in the Trash.'];
        }
        if ($t['kind'] === 'original') {
            // when the optimised copy took over the same address (WebP → WebP), that address is not the original's any more
            $paths = ($t['restore_url'] ?? '') !== '' && $t['restore_url'] !== ($t['optimized_url'] ?? '') ? [(string) $t['restore_url']] : [];
            $uses = MediaUsage::scanPaths($paths);
            if ($uses !== []) {
                return self::keep($t, 'kept: the original address is still linked from ' . MediaUsage::summary($uses), $by);
            }
            $opt = (string) ($t['optimized_url'] ?? '');
            if ($t['media_id'] !== null && ($m = Media::find((int) $t['media_id'])) !== null && !is_file(Media::abs((string) $m['url']))) {
                return self::keep($t, 'kept: the delivered file of #' . (int) $m['id'] . ' is missing, so this original is the only copy', $by);
            }
            if ($opt === '' && $t['media_id'] !== null) {
                return self::keep($t, 'kept: no optimised file is recorded for it', $by);
            }
        } else {
            $m = $t['media_id'] !== null ? Media::find((int) $t['media_id']) : null;
            if ($m !== null) {
                $uses = MediaUsage::scan($m);
                $live = array_filter($uses, static fn (array $u): bool => $u['live']);
                if ($live !== [] || ($auto && $uses !== [])) {
                    return self::keep($t, 'kept: used by ' . MediaUsage::summary($auto ? $uses : $live), $by);
                }
            }
        }
        $failed = [];
        $abs = Media::abs((string) $t['path']);
        if ($t['kind'] === 'original') {
            if (is_file($abs) && !@unlink($abs)) { $failed[] = basename($abs); }
        } else {
            foreach (json_decode((string) $t['files'], true) ?: [] as $mv) {
                $f = Media::abs($mv['to']);
                if (is_file($f) && !@unlink($f)) { $failed[] = basename($f); }
            }
            @rmdir($abs);
        }
        if ($failed !== []) {
            Database::execute("UPDATE media_trash SET note = :n WHERE id = :id", [':n' => 'Delete failed for: ' . implode(', ', $failed), ':id' => $trashId]);
            Media::log($t['media_id'] !== null ? (int) $t['media_id'] : null, 'purge', 'Permanent delete failed for ' . implode(', ', $failed) . ' (file permissions?).', [], 'error', $by);
            return ['ok' => false, 'message' => 'Could not delete ' . implode(', ', $failed) . '.'];
        }
        $mid = $t['media_id'] !== null ? (int) $t['media_id'] : null;
        self::finish($trashId, 'purged', $auto ? 'Deleted by the retention cleanup' : 'Deleted permanently');
        if ($t['kind'] === 'asset' && $mid !== null) {
            Database::execute("DELETE FROM media WHERE id = :id AND status = 'trashed'", [':id' => $mid]);   // cascades to sizes, metadata, usage, jobs
        }
        Media::log($mid, 'purge', ($auto ? 'Retention cleanup deleted ' : 'Permanently deleted ') . ($t['kind'] === 'original' ? 'the original ' : '') . ($t['original_name'] ?? '') . '.', ['trash_id' => $trashId], 'info', $by);
        SitemapStore::dirty(['image']);
        return ['ok' => true, 'message' => 'Deleted permanently.'];
    }

    private static function keep(array $t, string $why, ?int $by): array
    {
        Database::execute('UPDATE media_trash SET note = :n, expires_at = :e WHERE id = :id', [':n' => mb_substr(ucfirst($why), 0, 500), ':e' => self::expires(), ':id' => (int) $t['id']]);
        Media::log($t['media_id'] !== null ? (int) $t['media_id'] : null, 'purge', 'Not deleted, ' . $why . '.', ['trash_id' => (int) $t['id']], 'warning', $by);
        return ['ok' => false, 'message' => 'Not deleted: ' . $why . '.'];
    }

    private static function finish(int $id, string $status, string $note): void
    {
        Database::execute('UPDATE media_trash SET status = :s, note = :n, finished_at = NOW() WHERE id = :id', [':s' => $status, ':n' => $note, ':id' => $id]);
    }

    public static function find(int $id): ?array
    {
        return Database::selectOne('SELECT * FROM media_trash WHERE id = :id', [':id' => $id]);
    }

    /** Expired entries, oldest first. Runs from cron and the scheduler. @return array{purged:int,kept:int} */
    public static function cleanup(int $max = 100): array
    {
        $out = ['purged' => 0, 'kept' => 0];
        if (Backup\Lock::active()) {
            return $out;   // paused while a backup or restore runs
        }
        foreach (Database::select("SELECT id FROM media_trash WHERE status = 'trashed' AND expires_at <= NOW() ORDER BY expires_at LIMIT " . max(1, $max)) as $r) {
            try {
                $res = self::purge((int) $r['id'], null, true);
                $out[$res['ok'] ? 'purged' : 'kept']++;
            } catch (\Throwable $e) {
                $out['kept']++;
                Media::log(null, 'purge', 'Cleanup error for trash #' . (int) $r['id'] . ': ' . $e->getMessage(), [], 'error');
            }
        }
        Settings::set('media_cleanup_last', date('c'));
        return $out;
    }

    /** Whether the cleanup is due (its own interval, Media Settings). */
    public static function due(): bool
    {
        $last = strtotime((string) (Settings::raw('media_cleanup_last') ?? '')) ?: 0;
        return $last < time() - MediaSettings::int('media_cleanup_minutes') * 60;
    }

    /** @return array{0:list<array>,1:int} */
    public static function page(string $kind, int $limit, int $offset): array
    {
        $w = "t.status = 'trashed'" . (in_array($kind, ['original', 'asset'], true) ? ' AND t.kind = :k' : '');
        $p = in_array($kind, ['original', 'asset'], true) ? [':k' => $kind] : [];
        $total = (int) Database::scalar("SELECT COUNT(*) FROM media_trash t WHERE $w", $p);
        $rows = Database::select("SELECT t.*, u.name AS trashed_by_name, m.title AS media_title, m.url AS media_url FROM media_trash t
                                    LEFT JOIN users u ON u.id = t.trashed_by LEFT JOIN media m ON m.id = t.media_id
                                   WHERE $w ORDER BY t.trashed_at DESC, t.id DESC LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset), $p);
        return [$rows, $total];
    }

    /** Absolute path of a trash entry's main file (for preview and download). */
    public static function mainFile(array $t): ?string
    {
        if ($t['kind'] === 'original') {
            $f = Media::abs((string) $t['path']);
            return is_file($f) ? $f : null;
        }
        $files = json_decode((string) $t['files'], true) ?: [];
        $first = $files[0]['to'] ?? null;
        return $first !== null && is_file(Media::abs($first)) ? Media::abs($first) : null;
    }
}
