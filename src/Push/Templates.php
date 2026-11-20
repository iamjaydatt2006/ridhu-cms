<?php

declare(strict_types=1);

namespace App\Push;

use App\Database;

/**
 * Reusable notification templates with {placeholders} (Payload::PLACEHOLDERS). One template per kind can be the
 * default: automatic article notifications use the default "article", "breaking" and "scheduled" templates.
 */
final class Templates
{
    public const KINDS = [
        'article'      => 'New article published',
        'breaking'     => 'Breaking news',
        'trending'     => 'Trending article',
        'announcement' => 'Important announcement',
        'scheduled'    => 'Scheduled article',
        'custom'       => 'Custom notification',
    ];

    /** Built-in starting points (created once; the administrator can change or delete them). */
    private const SEED = [
        ['article', 'New article', '{category_name}', '{article_title}', '{article_image}', '{article_url}', [['title' => 'Read now', 'url' => '{article_url}']], ['urgency' => 'normal']],
        ['breaking', 'Breaking news', 'BREAKING · {category_name}', '{article_title}', '{article_image}', '{article_url}', [['title' => 'Read now', 'url' => '{article_url}']], ['urgency' => 'high', 'require_interaction' => true, 'tag' => 'breaking', 'renotify' => true]],
        ['trending', 'Trending now', 'Trending on {site_name}', '{article_title}', '{article_image}', '{article_url}', [['title' => 'Read', 'url' => '{article_url}']], ['urgency' => 'normal']],
        ['announcement', 'Announcement', '{site_name}', 'An important update from {site_name}.', '', '', [], ['urgency' => 'normal', 'require_interaction' => true]],
        ['scheduled', 'Scheduled article', '{category_name}', '{article_title}', '{article_image}', '{article_url}', [['title' => 'Read now', 'url' => '{article_url}']], ['urgency' => 'normal']],
        ['custom', 'Blank notification', '{site_name}', '', '', '', [], []],
    ];

    public static function seedDefaults(): void
    {
        if ((int) Database::scalar('SELECT COUNT(*) FROM push_templates') > 0) {
            return;
        }
        foreach (self::SEED as [$kind, $name, $title, $body, $image, $url, $actions, $opts]) {
            $spec = Payload::blank();
            $spec['options'] = array_merge($spec['options'], $opts);
            $spec['actions'] = array_map(static fn ($a, $i) => ['action' => 'a' . ($i + 1)] + $a, $actions, array_keys($actions));
            self::insert($kind, $name, ['title' => $title, 'body' => $body, 'image' => $image, 'url' => $url] + $spec, true);
        }
    }

    private static function insert(string $kind, string $name, array $spec, bool $default): int
    {
        Database::execute(
            'INSERT INTO push_templates (kind, name, title, body, icon, badge, image, url, actions, options, is_default, created_at, updated_at)
             VALUES (:k, :n, :t, :b, :ic, :bg, :im, :u, :a, :o, :d, NOW(), NOW())',
            [':k' => $kind, ':n' => $name, ':t' => $spec['title'], ':b' => $spec['body'], ':ic' => $spec['icon'] ?: null, ':bg' => $spec['badge'] ?: null,
             ':im' => $spec['image'] ?: null, ':u' => $spec['url'] ?: null, ':a' => json_encode($spec['actions'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
             ':o' => json_encode($spec['options'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ':d' => $default ? 1 : 0]
        );
        return (int) Database::pdo()->lastInsertId();
    }

    /** @return list<array<string,mixed>> */
    public static function all(): array
    {
        return array_map([self::class, 'hydrate'], Database::select('SELECT * FROM push_templates ORDER BY FIELD(kind, "article", "breaking", "trending", "announcement", "scheduled", "custom"), is_default DESC, name'));
    }

    public static function find(int $id): ?array
    {
        $r = Database::selectOne('SELECT * FROM push_templates WHERE id = :i', [':i' => $id]);
        return $r ? self::hydrate($r) : null;
    }

    /** The default template of a kind (or the first of that kind). */
    public static function forKind(string $kind): ?array
    {
        $r = Database::selectOne('SELECT * FROM push_templates WHERE kind = :k ORDER BY is_default DESC, id LIMIT 1', [':k' => $kind]);
        return $r ? self::hydrate($r) : null;
    }

    private static function hydrate(array $r): array
    {
        $spec = Payload::blank();
        $r['actions'] = json_decode((string) ($r['actions'] ?? ''), true) ?: [];
        $r['options'] = array_merge($spec['options'], json_decode((string) ($r['options'] ?? ''), true) ?: []);
        foreach (['icon', 'badge', 'image', 'url'] as $k) {
            $r[$k] = (string) ($r[$k] ?? '');
        }
        $r['id'] = (int) $r['id'];
        $r['is_default'] = (int) $r['is_default'];
        return $r;
    }

    /** @return array{ok:bool,id?:int,errors?:array<string,string>} */
    public static function save(int $id, array $in): array
    {
        $kind = isset(self::KINDS[$in['kind'] ?? '']) ? (string) $in['kind'] : 'custom';
        $name = trim(strip_tags((string) ($in['name'] ?? '')));
        [$spec, $e] = Payload::clean($in, true);
        if ($name === '' || mb_strlen($name) > 80) {
            $e['name'] = 'Give the template a name of up to 80 characters.';
        }
        if ($e !== []) {
            return ['ok' => false, 'errors' => $e];
        }
        $default = !empty($in['is_default']);
        Database::pdo()->beginTransaction();
        try {
            if ($id > 0) {
                Database::execute(
                    'UPDATE push_templates SET kind = :k, name = :n, title = :t, body = :b, icon = :ic, badge = :bg, image = :im, url = :u, actions = :a, options = :o, updated_at = NOW() WHERE id = :id',
                    [':k' => $kind, ':n' => $name, ':t' => $spec['title'], ':b' => $spec['body'], ':ic' => $spec['icon'] ?: null, ':bg' => $spec['badge'] ?: null, ':im' => $spec['image'] ?: null,
                     ':u' => $spec['url'] ?: null, ':a' => json_encode($spec['actions'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ':o' => json_encode($spec['options'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ':id' => $id]
                );
            } else {
                $id = self::insert($kind, $name, $spec, false);
            }
            if ($default) {
                Database::execute('UPDATE push_templates SET is_default = (id = :id) WHERE kind = :k', [':id' => $id, ':k' => $kind]);
            }
            Database::pdo()->commit();
        } catch (\Throwable $ex) {
            Database::pdo()->rollBack();
            throw $ex;
        }
        return ['ok' => true, 'id' => $id];
    }

    public static function duplicate(int $id): ?int
    {
        $t = self::find($id);
        if ($t === null) {
            return null;
        }
        return self::insert($t['kind'], mb_substr('Copy of ' . $t['name'], 0, 80), $t, false);
    }

    public static function delete(int $id): void
    {
        Database::execute('DELETE FROM push_templates WHERE id = :i', [':i' => $id]);
    }

    /** Template as a composer spec. */
    public static function spec(array $t): array
    {
        return ['title' => $t['title'], 'body' => $t['body'], 'icon' => $t['icon'], 'badge' => $t['badge'], 'image' => $t['image'], 'url' => $t['url'], 'actions' => $t['actions'], 'options' => $t['options']];
    }
}
