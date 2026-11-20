<?php

declare(strict_types=1);

namespace App\ArticleKit;

use App\Articles;
use App\Cache;
use App\Database;

/**
 * Breaking-news ticker under the header (shown when Appearance → Header → "Breaking news bar" is on).
 *
 *   1. Headlines entered in Settings → Article Experience → Ticker that are active and inside their time window,
 *      highest priority first, at most five.
 *   2. Otherwise stories marked "Breaking" published within the last N hours (default 24): an old breaking story
 *      never stays in the bar.
 *   3. Otherwise the latest headlines, labelled "Latest" (can be switched off; then the bar is hidden).
 */
final class Ticker
{
    public const MAX = 5;
    public const CACHE = 'breaking_ticker_v3';

    /** @return array{live:bool,updated:string,sig:string,items:list<array{url:string,title:string}>} */
    public static function forHeader(): array
    {
        return Cache::remember(self::CACHE, 60, static function (): array {
            $items = [];
            $live = true;
            try {
                foreach (self::active() as $r) {
                    $items[] = ['url' => self::href((string) ($r['url'] ?? '')), 'title' => (string) $r['headline']];
                }
            } catch (\Throwable) {
            }
            if ($items === []) {
                $hours = max(1, (int) Config::option('ax_ticker_max_hours'));
                foreach (Articles::breaking(10) as $a) {
                    if (strtotime((string) $a['published_at']) >= time() - $hours * 3600) {
                        $items[] = ['url' => article_url((string) $a['slug']), 'title' => (string) $a['title']];
                    }
                }
                $items = array_slice($items, 0, self::MAX);
            }
            if ($items === [] && Config::option('ax_ticker_latest') === '1') {
                $live = false;
                foreach (Articles::latest(self::MAX) as $a) {
                    $items[] = ['url' => article_url((string) $a['slug']), 'title' => (string) $a['title']];
                }
            }
            $newest = Articles::latest(1)[0]['published_at'] ?? null;
            return ['live' => $live && $items !== [], 'updated' => $newest ? (string) $newest : '', 'items' => $items,
                    'sig' => substr(sha1(json_encode($items)), 0, 12)];
        });
    }

    /** Active entries inside their window. */
    public static function active(): array
    {
        return Database::select(
            'SELECT * FROM breaking_items WHERE is_active = 1 AND (starts_at IS NULL OR starts_at <= NOW()) AND (ends_at IS NULL OR ends_at > NOW())
              ORDER BY priority DESC, COALESCE(starts_at, created_at) DESC, id DESC LIMIT ' . self::MAX
        );
    }

    public static function all(): array
    {
        return Database::select('SELECT * FROM breaking_items ORDER BY is_active DESC, priority DESC, id DESC LIMIT 200');
    }

    public static function state(array $r): string
    {
        if (!(int) $r['is_active']) { return 'off'; }
        if (!empty($r['starts_at']) && strtotime((string) $r['starts_at']) > time()) { return 'scheduled'; }
        if (!empty($r['ends_at']) && strtotime((string) $r['ends_at']) <= time()) { return 'ended'; }
        return 'live';
    }

    /** Internal path or https:// address; anything else is no link. */
    public static function href(string $u): string
    {
        $u = trim($u);
        if ($u === '') { return ''; }
        if (str_starts_with($u, '/') && !str_starts_with($u, '//')) { return base_url(ltrim($u, '/')); }
        return safe_http_url($u);
    }

    /** @return array{0:array,1:list<string>} [row, errors] */
    public static function clean(array $in): array
    {
        $e = [];
        $head = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($in['headline'] ?? ''))));
        $url = trim((string) ($in['url'] ?? ''));
        if ($head === '') { $e[] = 'Write the headline.'; }
        if (mb_strlen($head) > 200) { $e[] = 'The headline is longer than 200 characters.'; }
        if ($url !== '' && self::href($url) === '') { $e[] = 'The link must start with / (a page of this site) or https://.'; }
        $s = \App\Workflow::parseLocal((string) ($in['starts_at'] ?? ''));
        $t = \App\Workflow::parseLocal((string) ($in['ends_at'] ?? ''));
        if (($in['starts_at'] ?? '') !== '' && $s === null) { $e[] = 'Start is not a valid date and time.'; }
        if (($in['ends_at'] ?? '') !== '' && $t === null) { $e[] = 'End is not a valid date and time.'; }
        if ($s && $t && $t <= $s) { $e[] = 'The end must be after the start.'; }
        return [['id' => (int) ($in['id'] ?? 0), 'headline' => mb_substr($head, 0, 200), 'url' => $url, 'priority' => max(0, min(999, (int) ($in['priority'] ?? 100))),
                 'starts_at' => $s ? date('Y-m-d H:i:s', $s) : null, 'ends_at' => $t ? date('Y-m-d H:i:s', $t) : null, 'is_active' => !empty($in['is_active']) ? 1 : 0], $e];
    }

    public static function save(array $r, int $userId): int
    {
        $p = [':h' => $r['headline'], ':u' => $r['url'] !== '' ? $r['url'] : null, ':p' => $r['priority'], ':s' => $r['starts_at'], ':e' => $r['ends_at'], ':a' => $r['is_active']];
        if ($r['id'] > 0) {
            Database::execute('UPDATE breaking_items SET headline = :h, url = :u, priority = :p, starts_at = :s, ends_at = :e, is_active = :a, updated_at = NOW() WHERE id = :id', $p + [':id' => $r['id']]);
            $id = $r['id'];
        } else {
            Database::execute('INSERT INTO breaking_items (headline, url, priority, starts_at, ends_at, is_active, created_by, created_at, updated_at) VALUES (:h, :u, :p, :s, :e, :a, :by, NOW(), NOW())', $p + [':by' => $userId]);
            $id = Database::lastInsertId();
        }
        Cache::forget(self::CACHE);
        return $id;
    }

    public static function delete(int $id): void
    {
        Database::execute('DELETE FROM breaking_items WHERE id = :id', [':id' => $id]);
        Cache::forget(self::CACHE);
    }
}
