<?php

declare(strict_types=1);

namespace App;

/**
 * Story readings counted while the page came from the page cache (no database connection). Each reading is one line
 * (the story id) appended to storage/cache/views.buf; cron adds them to articles.views in one UPDATE per story
 * (flush()). A reading is counted once per visitor and story, as before, and never for robots.
 */
final class ViewBuffer
{
    private static function file(): string
    {
        return dirname(__DIR__) . '/storage/cache/views.buf';
    }

    public static function add(int $articleId): void
    {
        if ($articleId > 0) {
            @file_put_contents(self::file(), $articleId . "\n", FILE_APPEND | LOCK_EX);
        }
    }

    /** Add the buffered readings to the database. @return int readings added */
    public static function flush(): int
    {
        $f = self::file();
        if (!is_file($f) || (int) @filesize($f) === 0) {
            return 0;
        }
        $work = $f . '.' . bin2hex(random_bytes(4));
        if (!@rename($f, $work)) {                         // atomic: readings added from now on go to a new file
            return 0;
        }
        $counts = [];
        foreach ((array) @file($work, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
            $id = (int) $l;
            if ($id > 0) {
                $counts[$id] = ($counts[$id] ?? 0) + 1;
            }
        }
        $n = 0;
        foreach ($counts as $id => $c) {
            try {
                Database::execute('UPDATE articles SET views = views + :n WHERE id = :id', [':n' => $c, ':id' => $id]);
                $n += $c;
                unset($counts[$id]);
            } catch (\Throwable $e) {
                // put back only what was not added (what was added must not be counted twice): the next run adds it
                $rest = '';
                foreach ($counts as $rid => $rc) {
                    $rest .= str_repeat($rid . "\n", $rc);
                }
                @file_put_contents($f, $rest, FILE_APPEND | LOCK_EX);
                @unlink($work);
                throw $e;
            }
        }
        @unlink($work);
        return $n;
    }
}
