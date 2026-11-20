<?php

declare(strict_types=1);

namespace App\Collab;

use App\Database;

/**
 * Autosaved working copies (table article_drafts): one per person and story (article_id NULL = a story not saved
 * yet). A working copy is private, never shown on the site and never changes the story; it exists so that nothing
 * typed is lost when a browser closes, a network drops or a session expires. It remembers the version it started
 * from, so restoring it later goes through the same merge as any other save.
 */
final class Drafts
{
    /** Largest working copy accepted (bytes of JSON). */
    public const MAX_BYTES = 3_000_000;

    /** Seconds between two stored autosaves of the same person and story. */
    public const MIN_INTERVAL = 4;

    /**
     * @param array<string,mixed> $fields form fields (strings and lists of strings)
     * @return array{saved:bool,updated_at:string,reason?:string}
     */
    public static function save(?int $articleId, int $userId, int $baseVersion, array $fields): array
    {
        $clean = self::clean($fields);
        $json = (string) json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (strlen($json) > self::MAX_BYTES) {
            return ['saved' => false, 'updated_at' => '', 'reason' => 'too_large'];
        }
        $hash = sha1($json);
        $cur = self::row($articleId, $userId);
        if ($cur !== null && $cur['fields_hash'] === $hash) {
            return ['saved' => true, 'updated_at' => (string) $cur['updated_at'], 'reason' => 'unchanged'];
        }
        if ($cur !== null && strtotime((string) $cur['updated_at']) > time() - self::MIN_INTERVAL) {
            return ['saved' => false, 'updated_at' => (string) $cur['updated_at'], 'reason' => 'throttled'];
        }
        if ($cur !== null) {
            Database::execute('UPDATE article_drafts SET base_version = :b, fields = :f, fields_hash = :h, updated_at = NOW() WHERE id = :id',
                [':b' => $baseVersion, ':f' => $json, ':h' => $hash, ':id' => (int) $cur['id']]);
        } else {
            Database::execute('INSERT INTO article_drafts (article_id, user_id, base_version, fields, fields_hash, updated_at) VALUES (:a, :u, :b, :f, :h, NOW())',
                [':a' => $articleId, ':u' => $userId, ':b' => $baseVersion, ':f' => $json, ':h' => $hash]);
        }
        return ['saved' => true, 'updated_at' => date('Y-m-d H:i:s')];
    }

    /** @return array<string,mixed>|null with 'data' = decoded fields */
    public static function get(?int $articleId, int $userId): ?array
    {
        $r = self::row($articleId, $userId);
        if ($r === null) {
            return null;
        }
        $r['data'] = json_decode((string) $r['fields'], true) ?: [];
        return $r;
    }

    public static function discard(?int $articleId, int $userId): void
    {
        if ($articleId === null) {
            Database::execute('DELETE FROM article_drafts WHERE article_id IS NULL AND user_id = :u', [':u' => $userId]);
        } else {
            Database::execute('DELETE FROM article_drafts WHERE article_id = :a AND user_id = :u', [':a' => $articleId, ':u' => $userId]);
        }
    }

    private static function row(?int $articleId, int $userId): ?array
    {
        return $articleId === null
            ? Database::selectOne('SELECT * FROM article_drafts WHERE article_id IS NULL AND user_id = :u ORDER BY id DESC LIMIT 1', [':u' => $userId])
            : Database::selectOne('SELECT * FROM article_drafts WHERE article_id = :a AND user_id = :u', [':a' => $articleId, ':u' => $userId]);
    }

    /** Keep strings and lists of strings with sane names only; never the CSRF token or button values. */
    private static function clean(array $fields): array
    {
        $out = [];
        foreach ($fields as $k => $v) {
            $k = (string) $k;
            if (!preg_match('/^[a-z][a-z0-9_]{0,40}(\[[a-z0-9_]{0,40}\]){0,3}$/i', $k) || in_array($k, ['_csrf', 'wf_action', 'base_version', 'confirm_duplicate'], true)) {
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
