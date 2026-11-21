<?php

declare(strict_types=1);

namespace App;

/**
 * Database relationships and data integrity (Admin → System → Health → Data integrity).
 *
 * Most relationships already have foreign keys (database/install.sql, src/*Schema). KEYS lists the ones that were
 * missing: they are added by the migration integrity_keys_2026_11, but only where no row would break them. A table
 * that already has broken references is never changed automatically; the health page lists it and an administrator
 * can repair it: link rows that point to nothing are removed (article_category), a reference in a record that is kept
 * is cleared (SET NULL), so no article, story, comment or file is ever deleted by a repair.
 */
final class Integrity
{
    /** constraint => [table, column, referenced table, ON DELETE, what it links] */
    public const KEYS = [
        'fk_acat_article'  => ['article_category', 'article_id', 'articles', 'CASCADE', 'article-category links → articles'],
        'fk_acat_category' => ['article_category', 'category_id', 'categories', 'CASCADE', 'article-category links → categories'],
        'fk_ws_author'     => ['web_stories', 'author_id', 'users', 'SET NULL', 'web stories → authors'],
        'fk_ws_category'   => ['web_stories', 'category_id', 'categories', 'SET NULL', 'web stories → categories'],
        'fk_media_article' => ['media', 'article_id', 'articles', 'SET NULL', 'media files → the article they were uploaded for'],
        'fk_cm_user'       => ['comments', 'user_id', 'users', 'SET NULL', 'reader comments → staff accounts'],
        'fk_push_template' => ['push_notifications', 'template_id', 'push_templates', 'SET NULL', 'push notifications → templates'],
    ];

    private static function tableExists(string $t): bool
    {
        return (int) Database::scalar('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t', [':t' => $t]) > 0;
    }

    /** The table and the column exist (older installs add some columns in later migrations). */
    private static function columnExists(string $t, string $c): bool
    {
        return (int) Database::scalar('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = :t AND column_name = :c', [':t' => $t, ':c' => $c]) > 0;
    }

    public static function keyExists(string $name, string $table): bool
    {
        return (int) Database::scalar("SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND table_name = :t AND constraint_name = :n AND constraint_type = 'FOREIGN KEY'",
            [':t' => $table, ':n' => $name]) > 0;
    }

    /** The column already has a foreign key to that table (whatever its name). */
    private static function covered(string $t, string $c, string $ref): bool
    {
        return (int) Database::scalar('SELECT COUNT(*) FROM information_schema.key_column_usage WHERE table_schema = DATABASE() AND table_name = :t AND column_name = :c AND referenced_table_name = :r',
            [':t' => $t, ':c' => $c, ':r' => $ref]) > 0;
    }

    /** Rows whose reference points to a record that does not exist. */
    public static function orphans(string $key): int
    {
        [$t, $c, $ref] = self::KEYS[$key];
        return (int) Database::scalar("SELECT COUNT(*) FROM `$t` x LEFT JOIN `$ref` r ON r.id = x.`$c` WHERE x.`$c` IS NOT NULL AND r.id IS NULL");
    }

    /**
     * Add every missing key that the data allows. @return array{added:list<string>,pending:array<string,int>,present:list<string>}
     * pending = constraint => broken rows (left for an administrator, see repair()).
     */
    public static function addMissingKeys(): array
    {
        $out = ['added' => [], 'pending' => [], 'present' => []];
        foreach (self::KEYS as $name => [$t, $c, $ref, $rule]) {
            try {                                                  // one relationship never stops the others (or the upgrade)
                if (!self::columnExists($t, $c) || !self::tableExists($ref)) { continue; }
                if (self::keyExists($name, $t) || self::covered($t, $c, $ref)) { $out['present'][] = $name; continue; }   // also an older key under another name
                $n = self::orphans($name);
                if ($n > 0) { $out['pending'][$name] = $n; continue; }
                Database::execute("ALTER TABLE `$t` ADD CONSTRAINT `$name` FOREIGN KEY (`$c`) REFERENCES `$ref` (`id`) ON DELETE $rule");
                $out['added'][] = $name;
            } catch (\Throwable $e) {
                $out['pending'][$name] = -1;                       // e.g. a column type that differs on an old install
                error_log('[integrity] ' . $name . ': ' . $e->getMessage());
            }
        }
        Settings::set('integrity_pending', (string) json_encode($out['pending']));
        return $out;
    }

    /**
     * Repair one relationship, then add its key. CASCADE keys belong to link rows (removed: they link nothing);
     * SET NULL keys belong to records that stay (the broken reference is cleared). In one transaction.
     * @return int rows changed
     */
    public static function repair(string $key): int
    {
        if (!isset(self::KEYS[$key])) { throw new \InvalidArgumentException('Unknown relationship.'); }
        [$t, $c, $ref, $rule] = self::KEYS[$key];
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $n = $rule === 'CASCADE'
                ? (int) $pdo->exec("DELETE x FROM `$t` x LEFT JOIN `$ref` r ON r.id = x.`$c` WHERE r.id IS NULL")
                : (int) $pdo->exec("UPDATE `$t` x LEFT JOIN `$ref` r ON r.id = x.`$c` SET x.`$c` = NULL WHERE x.`$c` IS NOT NULL AND r.id IS NULL");
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        SeoLog::add('warning', 'integrity', "Repaired $key: $n row(s) " . ($rule === 'CASCADE' ? 'removed (links to nothing)' : 'cleared (reference to a deleted record)'));
        self::addMissingKeys();
        return $n;
    }

    /**
     * Every check for the health page: status ok / warn / bad, detail, and the key to repair when there is one.
     * @return list<array{0:string,1:string,2:string,3:string}> label, status, detail, repair key
     */
    public static function report(): array
    {
        $rows = [];
        foreach (self::KEYS as $name => [$t, $c, $ref, $rule, $what]) {
            if (!self::columnExists($t, $c) || !self::tableExists($ref)) { continue; }
            $has = self::keyExists($name, $t) || self::covered($t, $c, $ref);
            $n = self::orphans($name);
            $rows[] = [ucfirst($what), $n > 0 ? 'bad' : ($has ? 'ok' : 'warn'),
                $n > 0 ? number_format($n) . " row(s) in $t point to a missing $ref record" . ($rule === 'CASCADE' ? ' (repair removes these links; no article or category is deleted)' : ' (repair clears the reference; the records stay)')
                       : ($has ? 'Foreign key in place (ON DELETE ' . $rule . ')' : 'No broken rows; the foreign key is added on the next update'),
                $n > 0 ? $name : ''];
        }
        // relationships that already have keys, compared with what the site shows
        $f = Backup\Catalog::facts();
        $broken = array_sum(array_filter($f['orphans'], 'is_int'));
        $rows[] = ['Articles, categories, tags and authors', $broken === 0 ? 'ok' : 'bad', $broken === 0 ? 'Every article-category, article-tag, author and main-category link points to an existing record' : $broken . ' links point to missing records: ' . json_encode(array_filter($f['orphans'])), ''];
        $noCredit = (int) Database::scalar('SELECT COUNT(*) FROM articles a WHERE a.author_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM article_authors x WHERE x.article_id = a.id AND x.user_id = a.author_id)');
        $rows[] = ['Primary authors credited', $noCredit === 0 ? 'ok' : 'warn', $noCredit === 0 ? 'Every story credits its primary author in its byline' : $noCredit . ' stories do not list their primary author in the byline (the byline falls back to the primary author)', $noCredit > 0 ? 'credits' : ''];
        $dupLead = (int) Database::scalar("SELECT COUNT(*) FROM (SELECT article_id FROM article_authors WHERE position = 0 GROUP BY article_id HAVING COUNT(*) > 1) d");
        $rows[] = ['One first-listed author per story', $dupLead === 0 ? 'ok' : 'warn', $dupLead === 0 ? 'No story has two people in the first byline position' : $dupLead . ' stories have two people in the first position (the order is repaired when the story is saved)', ''];
        $badAv = 0;
        $badAvEx = [];
        foreach (Database::select("SELECT id, username, avatar FROM users WHERE avatar IS NOT NULL AND avatar <> ''") as $u) {
            if (avatar_url((string) $u['avatar']) === '') { $badAv++; if (count($badAvEx) < 3) { $badAvEx[] = '@' . $u['username']; } }
        }
        $rows[] = ['Profile pictures', $badAv === 0 ? 'ok' : 'warn', $badAv === 0 ? 'Every profile picture points to an existing image' : $badAv . ' profile picture(s) are missing or not images (' . implode(', ', $badAvEx) . '); those people show their initial until a new photo is chosen', ''];
        $m = $f['media'];
        $rows[] = ['Media references', $m['missing'] === 0 ? 'ok' : 'warn', $m['missing'] === 0 ? number_format($m['total']) . ' files referenced by articles, the media library, avatars and branding; all exist' : $m['missing'] . ' referenced files are missing, e.g. ' . implode(', ', $m['examples']), ''];
        // indexes the joins and listings use
        $need = ['article_category' => 'category_id', 'article_tag' => 'tag_id', 'article_authors' => 'user_id', 'articles' => 'author_id', 'web_stories' => 'author_id', 'comments' => 'article_id'];
        $missing = [];
        foreach ($need as $t => $c) {
            if (self::tableExists($t) && (int) Database::scalar('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = :t AND column_name = :c AND seq_in_index = 1', [':t' => $t, ':c' => $c]) === 0) {
                $missing[] = "$t.$c";
            }
        }
        $rows[] = ['Indexes for joins', $missing === [] ? 'ok' : 'warn', $missing === [] ? 'Every relationship column used in joins and lists is indexed' : 'Not indexed: ' . implode(', ', $missing), ''];
        return $rows;
    }

    /** Add the primary author's credit where it is missing (the same backfill as the collaboration schema). */
    public static function repairCredits(): int
    {
        return Database::execute("INSERT IGNORE INTO article_authors (article_id, user_id, role, position, added_by, added_at)
            SELECT a.id, a.author_id, 'lead', 0, NULL, COALESCE(a.created_at, NOW()) FROM articles a
             WHERE a.author_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM article_authors x WHERE x.article_id = a.id AND x.user_id = a.author_id)");
    }
}
