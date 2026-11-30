<?php

declare(strict_types=1);

namespace App\ArticleKit;

use App\Database;

/**
 * Per-story data of the article experience kit: switches (inherit / on / off), key takeaways, recorded audio,
 * ad placements switched off, and the corrections log. Saved with the story by admin/article-edit.php in one
 * transaction; the public page reads it through load().
 */
final class Extras
{
    public const KINDS = ['correction' => 'Correction', 'clarification' => 'Clarification', 'update' => 'Update'];
    public const MAX_TAKEAWAYS = 5;

    /** @return array{settings:array<string,string>,takeaways:list<string>,takeaways_reviewed:bool,audio_url:string,ads_off:list<string>} */
    public static function load(int $articleId): array
    {
        $r = null;
        if ($articleId > 0) {
            try {
                $r = Database::selectOne('SELECT * FROM article_extras WHERE article_id = :a', [':a' => $articleId]);
            } catch (\Throwable) {
                $r = null;                                      // before the migration
            }
        }
        $settings = json_decode((string) ($r['settings'] ?? ''), true);
        $take = json_decode((string) ($r['takeaways'] ?? ''), true);
        return [
            'settings' => is_array($settings) ? array_filter($settings, static fn ($v, $k) => isset(Config::FEATURES[$k]) && in_array($v, ['on', 'off'], true), ARRAY_FILTER_USE_BOTH) : [],
            'takeaways' => is_array($take) ? array_values(array_filter(array_map(static fn ($t): string => is_scalar($t) ? (string) $t : '', $take), static fn ($t) => trim($t) !== '')) : [],
            'takeaways_reviewed' => $r === null || (int) $r['takeaways_reviewed'] === 1,
            'audio_url' => (string) ($r['audio_url'] ?? ''),
            'ads_off' => array_values(array_intersect(Config::AD_PLACEMENTS, explode(',', (string) ($r['ads_off_placements'] ?? '')))),
        ];
    }

    /** All corrections (admin), or only the visible ones, oldest first. */
    public static function corrections(int $articleId, bool $visibleOnly = true): array
    {
        if ($articleId <= 0) {
            return [];
        }
        try {
            return Database::select(
                'SELECT c.*, COALESCE(NULLIF(u.name, \'\'), u.username) AS editor_name FROM article_corrections c LEFT JOIN users u ON u.id = c.editor_id
                  WHERE c.article_id = :a' . ($visibleOnly ? ' AND c.is_visible = 1' : '') . ' ORDER BY c.occurred_at ASC, c.id ASC',
                [':a' => $articleId]
            );
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Read the editor's "Article experience" fields. Returns [extras, corrections, errors]; nothing is written.
     * @return array{0:array,1:list<array>,2:list<string>}
     */
    public static function fromPost(array $in, int $userId): array
    {
        $errors = [];
        $settings = [];
        foreach ((array) ($in['ax'] ?? []) as $f => $v) {
            if (isset(Config::FEATURES[$f]) && in_array($v, ['on', 'off'], true)) { $settings[$f] = $v; }
        }
        $take = [];
        foreach ((array) ($in['ax_take'] ?? []) as $t) {
            $t = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $t)));
            if ($t === '') { continue; }
            if (mb_strlen($t) > 220) { $errors[] = 'A key takeaway is longer than 220 characters: “' . mb_substr($t, 0, 40) . '…”.'; }
            $take[] = mb_substr($t, 0, 220);
        }
        if (count($take) > self::MAX_TAKEAWAYS) {
            $errors[] = 'Key takeaways: at most ' . self::MAX_TAKEAWAYS . ' points.';
            $take = array_slice($take, 0, self::MAX_TAKEAWAYS);
        }
        // suggested from the text: only shown on the website once an editor ticks "checked"
        $reviewed = empty($in['ax_take_suggested']) || !empty($in['ax_take_reviewed']);
        $audio = trim((string) ($in['ax_audio_url'] ?? ''));
        if ($audio !== '' && !preg_match('#^(https://[^\s"<>]+|/?assets/uploads/[A-Za-z0-9._/-]+)\.(mp3|m4a|aac|ogg|oga|opus|wav)(\?[^\s"<>]*)?$#i', $audio)) {
            $errors[] = 'Recorded audio must be an https:// address or a media library file ending in .mp3, .m4a, .ogg, .opus or .wav.';
        }
        $ads = array_values(array_intersect(Config::AD_PLACEMENTS, (array) ($in['ax_ads_off'] ?? [])));
        $cor = [];
        foreach ((array) ($in['ax_cor'] ?? []) as $i => $c) {
            if (!is_array($c)) { continue; }
            $title = trim(strip_tags((string) ($c['title'] ?? '')));
            $body = trim(strip_tags((string) ($c['body'] ?? '')));
            if ($title === '' && $body === '') { continue; }           // an empty row: ignored
            $n = count($cor) + 1;
            if ($title === '') { $errors[] = "Correction / update $n needs a title."; }
            if (mb_strlen($title) > 200) { $errors[] = "Correction / update $n: the title is longer than 200 characters."; }
            if (mb_strlen($body) > 2000) { $errors[] = "Correction / update $n: the description is longer than 2,000 characters."; }
            $ts = \App\Workflow::parseLocal((string) ($c['at'] ?? ''));
            if ($ts === null) { $errors[] = "Correction / update $n needs a valid date and time."; }
            elseif ($ts > time() + 300) { $errors[] = "Correction / update $n: the time is in the future."; }
            $cor[] = [
                'id' => max(0, (int) ($c['id'] ?? 0)), 'kind' => isset(self::KINDS[$c['kind'] ?? '']) ? (string) $c['kind'] : 'update',
                'title' => mb_substr($title, 0, 200), 'body' => mb_substr($body, 0, 2000), 'occurred_at' => $ts ? date('Y-m-d H:i:s', $ts) : '',
                'editor_id' => max(0, (int) ($c['editor'] ?? 0)) ?: $userId, 'is_visible' => !empty($c['visible']) ? 1 : 0,
            ];
        }
        return [['settings' => $settings, 'takeaways' => $take, 'takeaways_reviewed' => $reviewed, 'audio_url' => $audio, 'ads_off' => $ads], $cor, $errors];
    }

    /**
     * Store the extras and the corrections log of a story in one transaction. A new or changed visible correction
     * of a published story moves its modified time (dateModified, sitemaps), because the story changed.
     */
    public static function save(int $articleId, array $x, array $corrections, int $userId): void
    {
        $pdo = Database::pdo();
        $own = !$pdo->inTransaction();
        if ($own) { $pdo->beginTransaction(); }
        try {
            Database::execute(
                'INSERT INTO article_extras (article_id, settings, takeaways, takeaways_reviewed, audio_url, ads_off_placements, updated_by, updated_at)
                 VALUES (:a, :s, :t, :r, :au, :ad, :u, NOW())
                 ON DUPLICATE KEY UPDATE settings = VALUES(settings), takeaways = VALUES(takeaways), takeaways_reviewed = VALUES(takeaways_reviewed),
                   audio_url = VALUES(audio_url), ads_off_placements = VALUES(ads_off_placements), updated_by = VALUES(updated_by), updated_at = NOW()',
                [':a' => $articleId, ':s' => $x['settings'] === [] ? null : json_encode($x['settings']), ':t' => $x['takeaways'] === [] ? null : json_encode($x['takeaways'], JSON_UNESCAPED_UNICODE),
                 ':r' => $x['takeaways_reviewed'] ? 1 : 0, ':au' => $x['audio_url'] !== '' ? $x['audio_url'] : null, ':ad' => $x['ads_off'] === [] ? null : implode(',', $x['ads_off']), ':u' => $userId]
            );
            $old = [];
            foreach (self::corrections($articleId, false) as $c) { $old[(int) $c['id']] = $c; }
            $keep = [];
            $touched = false;
            foreach ($corrections as $c) {
                $p = [':k' => $c['kind'], ':t' => $c['title'], ':b' => $c['body'] !== '' ? $c['body'] : null, ':o' => $c['occurred_at'], ':e' => $c['editor_id'] ?: null, ':v' => $c['is_visible']];
                if ($c['id'] > 0 && isset($old[$c['id']])) {
                    $o = $old[$c['id']];
                    $changed = $o['kind'] !== $c['kind'] || $o['title'] !== $c['title'] || (string) $o['body'] !== $c['body'] || $o['occurred_at'] !== $c['occurred_at'] || (int) $o['is_visible'] !== $c['is_visible'] || (int) $o['editor_id'] !== (int) $c['editor_id'];
                    if ($changed) {
                        Database::execute('UPDATE article_corrections SET kind = :k, title = :t, body = :b, occurred_at = :o, editor_id = :e, is_visible = :v, updated_at = NOW() WHERE id = :id AND article_id = :a', $p + [':id' => $c['id'], ':a' => $articleId]);
                        $touched = $touched || $c['is_visible'] || (int) $o['is_visible'];
                    }
                    $keep[] = $c['id'];
                } else {
                    Database::execute('INSERT INTO article_corrections (article_id, kind, title, body, occurred_at, editor_id, is_visible, created_by, created_at, updated_at)
                                       VALUES (:a, :k, :t, :b, :o, :e, :v, :u, NOW(), NOW())', $p + [':a' => $articleId, ':u' => $userId]);
                    $keep[] = Database::lastInsertId();
                    $touched = $touched || $c['is_visible'];
                }
            }
            foreach ($old as $id => $o) {
                if (!in_array($id, $keep, true)) {
                    Database::execute('DELETE FROM article_corrections WHERE id = :id AND article_id = :a', [':id' => $id, ':a' => $articleId]);
                    $touched = $touched || (int) $o['is_visible'];
                }
            }
            if ($touched) {
                Database::execute("UPDATE articles SET modified_at = NOW() WHERE id = :a AND status = 'published'", [':a' => $articleId]);
                \App\SitemapStore::dirtyArticle($articleId);
            }
            if ($own) { $pdo->commit(); }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) { $pdo->rollBack(); }
            throw $e;
        }
    }
}
