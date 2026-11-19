<?php

declare(strict_types=1);

namespace App;

/**
 * Where a library file is used. Searches every place the site stores image addresses for the exact
 * file paths of an asset (delivered file, kept original, every derivative) and records the matches in
 * `media_usage`. A file counts as "live" when the thing using it is public (published article, live
 * update or web story; public gallery; active ad; profile photo; site setting such as the logo).
 * Live files are protected: they cannot be trashed, permanently deleted or overwritten.
 */
final class MediaUsage
{
    /**
     * type => [table, id column, label SQL, status SQL, fields, live statuses, admin link pattern]
     * Status SQL returns 'live' or the real status; fields are searched with LIKE for each path.
     */
    private const SOURCES = [
        'article'     => ['articles', 'id', 'title', 'status', ['featured_image', 'og_image', 'twitter_image', 'content'], ['published'], 'article-edit.php?id=%d'],
        'live_update' => ['live_updates', 'id', "COALESCE(heading, CONCAT('Live update #', id))", 'status', ['image', 'body'], ['published'], 'live-updates.php?id=%d'],
        'web_story'   => ['web_stories', 'id', 'title', 'status', ['cover_image', 'poster_portrait', 'poster_landscape', 'poster_square', 'publisher_logo', 'slides', 'background_audio'], ['published'], 'web-story-edit.php?id=%d'],
        'page'        => ['pages', 'id', 'title', "'live'", ['body'], ['live'], 'pages.php'],
        'ad'          => ['advertisements', 'id', 'title', "IF(is_active = 1, 'live', 'inactive')", ['image', 'html_code'], ['live'], 'ads.php'],
        'user'        => ['users', 'id', 'name', "'live'", ['avatar'], ['live'], 'reporter-edit.php?id=%d'],
        'team_member' => ['team_members', 'id', 'name', 'status', ['photo'], ['active', 'published', '1'], 'appearance.php'],
        'tv_show'     => ['tv_schedule', 'id', 'title', "'live'", ['image'], ['live'], 'live-tv.php'],
    ];

    /** All exact paths (no leading slash) that belong to an asset. @return list<string> */
    public static function paths(array $m): array
    {
        $p = [ltrim((string) $m['url'], '/')];
        if (!empty($m['original_url'])) {
            $p[] = ltrim((string) $m['original_url'], '/');
        }
        foreach (Database::select('SELECT url FROM media_derivatives WHERE media_id = :id', [':id' => (int) $m['id']]) as $d) {
            $p[] = ltrim((string) $d['url'], '/');
        }
        return array_values(array_unique(array_filter($p, static fn (string $x): bool => $x !== '' && !str_starts_with($x, 'storage/'))));
    }

    /**
     * Search the site for an asset now and store the result.
     * @return list<array{type:string,id:int,field:string,status:string,label:string,live:bool,link:string}>
     */
    public static function scan(array $m): array
    {
        $found = self::scanPaths(self::paths($m));
        foreach (Database::select('SELECT g.id, g.title, g.status FROM media_gallery_items i JOIN media_galleries g ON g.id = i.gallery_id WHERE i.media_id = :m', [':m' => (int) $m['id']]) as $g) {
            $found[] = ['type' => 'gallery', 'id' => (int) $g['id'], 'field' => 'item', 'status' => (string) $g['status'], 'label' => (string) $g['title'],
                        'live' => $g['status'] === 'public', 'link' => 'media-galleries.php?edit=' . (int) $g['id']];
        }
        foreach (Database::select("SELECT id, title, status FROM media_galleries WHERE cover_media_id = :m", [':m' => (int) $m['id']]) as $g) {
            $found[] = ['type' => 'gallery', 'id' => (int) $g['id'], 'field' => 'cover', 'status' => (string) $g['status'], 'label' => (string) $g['title'],
                        'live' => $g['status'] === 'public', 'link' => 'media-galleries.php?edit=' . (int) $g['id']];
        }
        self::store((int) $m['id'], $found);
        return $found;
    }

    /**
     * Content and settings that contain any of these exact paths (galleries are not included).
     * @param list<string> $paths paths without a leading slash
     */
    public static function scanPaths(array $paths): array
    {
        $paths = array_values(array_filter(array_map(static fn ($p) => ltrim((string) $p, '/'), $paths), static fn (string $p): bool => $p !== ''));
        $found = [];
        if ($paths === []) {
            return $found;
        }
        foreach (self::SOURCES as $type => [$table, $idCol, $label, $status, $fields, $liveSt, $link]) {
            foreach ($fields as $f) {
                $where = [];
                $params = [];
                foreach ($paths as $i => $p) {
                    $where[] = "`$f` LIKE :p$i";
                    $params[":p$i"] = '%' . self::like($p) . '%';
                }
                try {
                    $rows = Database::select("SELECT `$idCol` AS id, $label AS label, $status AS st FROM `$table` WHERE " . implode(' OR ', $where) . ' LIMIT 200', $params);
                } catch (\Throwable) {
                    continue;   // an optional table or column is missing on this install
                }
                foreach ($rows as $r) {
                    $st = (string) $r['st'];
                    $found[] = ['type' => $type, 'id' => (int) $r['id'], 'field' => $f, 'status' => $st, 'label' => mb_substr((string) $r['label'], 0, 250),
                                'live' => in_array($st, $liveSt, true), 'link' => sprintf($link, (int) ($type === 'live_update' ? self::liveArticle((int) $r['id']) : $r['id']))];
                }
            }
        }
        // site settings (logo, favicon, default share image, error-page images…)
        $where = [];
        $params = [];
        foreach ($paths as $i => $p) {
            $where[] = "setting_value LIKE :p$i";
            $params[":p$i"] = '%' . self::like($p) . '%';
        }
        foreach (Database::select('SELECT setting_key FROM settings WHERE (' . implode(' OR ', $where) . ") AND setting_key NOT LIKE 'media\\_%' LIMIT 50", $params) as $r) {
            $found[] = ['type' => 'setting', 'id' => 0, 'field' => mb_substr((string) $r['setting_key'], 0, 40), 'status' => 'live',
                        'label' => 'Site setting: ' . $r['setting_key'], 'live' => true, 'link' => 'settings.php'];
        }
        return $found;
    }

    private static function liveArticle(int $updateId): int
    {
        return (int) Database::scalar('SELECT article_id FROM live_updates WHERE id = :id', [':id' => $updateId]);
    }

    private static function like(string $s): string
    {
        return addcslashes($s, '%_\\');
    }

    private static function store(int $mediaId, array $found): void
    {
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            Database::execute('DELETE FROM media_usage WHERE media_id = :m', [':m' => $mediaId]);
            $seen = [];
            foreach ($found as $f) {
                $k = $f['type'] . '|' . $f['id'] . '|' . $f['field'];
                if (isset($seen[$k])) { continue; }
                $seen[$k] = true;
                Database::execute('INSERT INTO media_usage (media_id, entity_type, entity_id, field, entity_status, label, scanned_at) VALUES (:m, :t, :i, :f, :s, :l, NOW())',
                    [':m' => $mediaId, ':t' => $f['type'], ':i' => $f['id'], ':f' => $f['field'], ':s' => mb_substr($f['status'], 0, 20), ':l' => $f['label']]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Uses that make an asset untouchable (fresh scan). */
    public static function liveUses(array $m): array
    {
        return array_values(array_filter(self::scan($m), static fn (array $u): bool => $u['live']));
    }

    /** "Used by 2 published articles and the site logo" style summary for messages. */
    public static function summary(array $uses): string
    {
        $names = ['article' => 'article', 'live_update' => 'live update', 'web_story' => 'web story', 'page' => 'page', 'ad' => 'ad',
                  'user' => 'profile photo', 'team_member' => 'team member', 'tv_show' => 'TV schedule entry', 'setting' => 'site setting', 'gallery' => 'gallery'];
        $c = [];
        foreach ($uses as $u) {
            $c[$u['type']][$u['id'] . $u['field']] = true;
        }
        $parts = [];
        foreach ($c as $t => $ids) {
            $n = count($ids);
            $parts[] = $n . ' ' . ($names[$t] ?? $t) . ($n === 1 ? '' : 's');
        }
        return implode(', ', $parts);
    }

    /** Stored result (from the last scan) for list badges: media_id => [total, live]. */
    public static function counts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_map('intval', $ids));
        $out = [];
        foreach (Database::select("SELECT media_id, COUNT(*) n, SUM(entity_status IN ('published','live','public','active')) l FROM media_usage WHERE media_id IN ($in) GROUP BY media_id") as $r) {
            $out[(int) $r['media_id']] = [(int) $r['n'], (int) $r['l']];
        }
        return $out;
    }
}
