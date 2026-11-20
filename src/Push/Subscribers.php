<?php

declare(strict_types=1);

namespace App\Push;

use App\Database;

/**
 * Push subscribers: classification, statistics, search, groups and CSV export. Nothing here ever returns the
 * endpoint URL or the encryption keys (p256dh, auth): they are only read by the Sender, server-side.
 */
final class Subscribers
{
    public const STATUSES = ['active' => 'Active', 'unsubscribed' => 'Unsubscribed', 'expired' => 'Expired', 'invalid' => 'Invalid'];
    public const BROWSERS = ['chrome' => 'Chrome', 'edge' => 'Edge', 'firefox' => 'Firefox', 'safari' => 'Safari', 'samsung' => 'Samsung Internet', 'opera' => 'Opera', 'other' => 'Other'];
    public const DEVICES  = ['desktop' => 'Desktop', 'mobile' => 'Mobile', 'tablet' => 'Tablet'];
    public const SERVICES = ['fcm' => 'Google (FCM)', 'mozilla' => 'Mozilla', 'apple' => 'Apple', 'windows' => 'Microsoft (WNS)', 'other' => 'Other'];

    /** Columns that may be shown or exported (never endpoint, p256dh or auth). */
    private const SAFE = 's.id, s.status, s.browser, s.device, s.os, s.service, s.lang, s.is_test, s.created_at, s.last_seen, s.last_sent_at, s.last_status, s.last_code, s.unsubscribed_at';

    /** @return array{browser:string,device:string,os:string,service:string} */
    public static function classify(string $ua, string $endpoint = ''): array
    {
        $u = $ua;
        $browser = match (true) {
            str_contains($u, 'Edg/') || str_contains($u, 'EdgA/') || str_contains($u, 'EdgiOS/') => 'edge',
            str_contains($u, 'OPR/') || str_contains($u, 'Opera') => 'opera',
            str_contains($u, 'SamsungBrowser/') => 'samsung',
            str_contains($u, 'Firefox/') || str_contains($u, 'FxiOS/') => 'firefox',
            str_contains($u, 'Chrome/') || str_contains($u, 'CriOS/') => 'chrome',
            str_contains($u, 'Safari/') && str_contains($u, 'Version/') => 'safari',
            default => 'other',
        };
        $device = match (true) {
            (bool) preg_match('/iPad|Tablet|Kindle|Silk|PlayBook/i', $u) || (str_contains($u, 'Android') && !str_contains($u, 'Mobile')) => 'tablet',
            (bool) preg_match('/Mobi|iPhone|iPod|Android|Windows Phone/i', $u) => 'mobile',
            default => 'desktop',
        };
        $os = match (true) {
            str_contains($u, 'Windows') => 'windows',
            (bool) preg_match('/iPhone|iPad|iPod/', $u) => 'ios',
            str_contains($u, 'Android') => 'android',
            str_contains($u, 'CrOS') => 'chromeos',
            str_contains($u, 'Mac OS X') || str_contains($u, 'Macintosh') => 'macos',
            str_contains($u, 'Linux') => 'linux',
            default => 'other',
        };
        $host = strtolower((string) parse_url($endpoint, PHP_URL_HOST));
        $service = match (true) {
            $host === 'fcm.googleapis.com' => 'fcm',
            str_contains($host, 'mozilla') || str_contains($host, 'mozaws') => 'mozilla',
            str_ends_with($host, 'push.apple.com') => 'apple',
            str_ends_with($host, 'notify.windows.com') => 'windows',
            default => 'other',
        };
        return ['browser' => $browser, 'device' => $device, 'os' => $os, 'service' => $service];
    }

    /** @return array{total:int,active:int,unsubscribed:int,expired:int,invalid:int,test:int,new_7d:int} */
    public static function stats(): array
    {
        $r = Database::selectOne("SELECT COUNT(*) total,
                SUM(status = 'active') active, SUM(status = 'unsubscribed') unsubscribed,
                SUM(status = 'expired') expired, SUM(status = 'invalid') invalid,
                SUM(status = 'active' AND is_test = 1) test,
                SUM(created_at >= NOW() - INTERVAL 7 DAY) new_7d
              FROM push_subscriptions") ?? [];
        return array_map('intval', $r + ['total' => 0, 'active' => 0, 'unsubscribed' => 0, 'expired' => 0, 'invalid' => 0, 'test' => 0, 'new_7d' => 0]);
    }

    /** Active subscribers by a column. @return array<string,int> */
    public static function distribution(string $col): array
    {
        if (!in_array($col, ['browser', 'device', 'os', 'service'], true)) {
            return [];
        }
        $out = [];
        foreach (Database::select("SELECT $col k, COUNT(*) n FROM push_subscriptions WHERE status = 'active' GROUP BY $col ORDER BY n DESC") as $r) {
            $out[(string) $r['k']] = (int) $r['n'];
        }
        return $out;
    }

    /** New subscriptions and unsubscriptions per day for the last $days days. @return list<array{day:string,new:int,lost:int}> */
    public static function growth(int $days = 30): array
    {
        $days = max(7, min(365, $days));
        $since = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
        $new = [];
        foreach (Database::select('SELECT DATE(created_at) d, COUNT(*) n FROM push_subscriptions WHERE created_at >= :s GROUP BY DATE(created_at)', [':s' => $since]) as $r) {
            $new[(string) $r['d']] = (int) $r['n'];
        }
        $lost = [];
        foreach (Database::select("SELECT DATE(unsubscribed_at) d, COUNT(*) n FROM push_subscriptions WHERE unsubscribed_at >= :s GROUP BY DATE(unsubscribed_at)", [':s' => $since]) as $r) {
            $lost[(string) $r['d']] = (int) $r['n'];
        }
        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $d = date('Y-m-d', strtotime($since . ' +' . $i . ' days'));
            $out[] = ['day' => $d, 'new' => $new[$d] ?? 0, 'lost' => $lost[$d] ?? 0];
        }
        return $out;
    }

    /** WHERE clause for the subscriber list filters. @return array{0:string,1:array} */
    private static function where(array $f): array
    {
        $w = ['1 = 1'];
        $p = [];
        if (isset(self::STATUSES[$f['status'] ?? ''])) { $w[] = 's.status = :st'; $p[':st'] = $f['status']; }
        if (isset(self::BROWSERS[$f['browser'] ?? ''])) { $w[] = 's.browser = :br'; $p[':br'] = $f['browser']; }
        if (isset(self::DEVICES[$f['device'] ?? ''])) { $w[] = 's.device = :dv'; $p[':dv'] = $f['device']; }
        if ((int) ($f['group'] ?? 0) > 0) { $w[] = 'EXISTS (SELECT 1 FROM push_group_members m WHERE m.subscription_id = s.id AND m.group_id = :g)'; $p[':g'] = (int) $f['group']; }
        if (!empty($f['test'])) { $w[] = 's.is_test = 1'; }
        $q = trim((string) ($f['q'] ?? ''));
        if ($q !== '') {
            if (ctype_digit(ltrim($q, '#'))) { $w[] = 's.id = :qid'; $p[':qid'] = (int) ltrim($q, '#'); }
            else { $w[] = '(s.ua LIKE :q OR s.os LIKE :q2 OR s.lang LIKE :q3)'; $p[':q'] = $p[':q2'] = $p[':q3'] = '%' . addcslashes($q, '%_\\') . '%'; }
        }
        return [implode(' AND ', $w), $p];
    }

    public static function count(array $f): int
    {
        [$w, $p] = self::where($f);
        return (int) Database::scalar("SELECT COUNT(*) FROM push_subscriptions s WHERE $w", $p);
    }

    /** @return list<array<string,mixed>> safe columns + group names */
    public static function search(array $f, int $limit, int $offset): array
    {
        [$w, $p] = self::where($f);
        $rows = Database::select('SELECT ' . self::SAFE . ", s.ua FROM push_subscriptions s WHERE $w ORDER BY s.created_at DESC, s.id DESC LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset), $p);
        if ($rows === []) {
            return [];
        }
        $ids = implode(',', array_map(static fn ($r) => (int) $r['id'], $rows));
        $groups = [];
        foreach (Database::select("SELECT m.subscription_id sid, g.name FROM push_group_members m JOIN push_groups g ON g.id = m.group_id WHERE m.subscription_id IN ($ids) ORDER BY g.name") as $g) {
            $groups[(int) $g['sid']][] = (string) $g['name'];
        }
        foreach ($rows as &$r) {
            $r['groups'] = $groups[(int) $r['id']] ?? [];
        }
        return $rows;
    }

    /** CSV of the filtered subscribers (no endpoint, no keys, no full user agent). */
    public static function exportCsv(array $f, $out): void
    {
        fputcsv($out, ['id', 'status', 'browser', 'device', 'os', 'push_service', 'language', 'test_device', 'groups', 'subscribed_at', 'last_seen', 'last_sent_at', 'last_delivery', 'last_http_code', 'unsubscribed_at']);
        $n = self::count($f);
        for ($off = 0; $off < $n; $off += 500) {
            foreach (self::search($f, 500, $off) as $r) {
                $safe = static fn ($v): string => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'" . $v : (string) $v;   // no spreadsheet formulas
                fputcsv($out, array_map($safe, [$r['id'], $r['status'], $r['browser'], $r['device'], $r['os'], $r['service'], $r['lang'], $r['is_test'], implode('; ', $r['groups']),
                    $r['created_at'], $r['last_seen'], $r['last_sent_at'], $r['last_status'], $r['last_code'], $r['unsubscribed_at']]));
            }
        }
    }

    // ------------------------------------------------------------------ management

    /** @param list<int> $ids */
    public static function setStatus(array $ids, string $status): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if ($ids === [] || !in_array($status, ['active', 'unsubscribed'], true)) {
            return 0;
        }
        $in = implode(',', $ids);
        // a reader's own unsubscription can not be undone by an administrator (only by the reader)
        return $status === 'unsubscribed'
            ? Database::execute("UPDATE push_subscriptions SET status = 'unsubscribed', unsubscribed_at = NOW() WHERE id IN ($in) AND status = 'active'")
            : Database::execute("UPDATE push_subscriptions SET status = 'active', fails = 0 WHERE id IN ($in) AND status = 'invalid'");
    }

    /** Remove records for good (only subscriptions that no longer receive anything, or test devices). */
    public static function delete(array $ids): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if ($ids === []) {
            return 0;
        }
        $in = implode(',', $ids);
        return Database::execute("DELETE FROM push_subscriptions WHERE id IN ($in) AND (status <> 'active' OR is_test = 1)");
    }

    public static function setTest(array $ids, bool $on): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        return $ids === [] ? 0 : Database::execute('UPDATE push_subscriptions SET is_test = ' . ($on ? 1 : 0) . ' WHERE id IN (' . implode(',', $ids) . ')');
    }

    /** @return list<array{id:int,name:string,slug:string,type:string,description:?string,members:int}> */
    public static function groups(): array
    {
        return array_map(static fn ($r) => ['id' => (int) $r['id'], 'members' => (int) $r['members']] + $r,
            Database::select("SELECT g.id, g.name, g.slug, g.type, g.description,
                    (SELECT COUNT(*) FROM push_group_members m JOIN push_subscriptions s ON s.id = m.subscription_id AND s.status = 'active' WHERE m.group_id = g.id) members
               FROM push_groups g ORDER BY g.type, g.name"));
    }

    public static function saveGroup(int $id, string $name, string $description = ''): array
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '' || mb_strlen($name) > 80) {
            return ['ok' => false, 'error' => 'Give the group a name of up to 80 characters.'];
        }
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(slugify($name))), '-') ?: 'group';
        $clash = (int) Database::scalar('SELECT id FROM push_groups WHERE slug = :s AND id <> :i', [':s' => $slug, ':i' => $id]);
        if ($clash > 0) {
            return ['ok' => false, 'error' => 'A group with this name already exists.'];
        }
        if ($id > 0) {
            Database::execute('UPDATE push_groups SET name = :n, slug = :s, description = :d WHERE id = :i', [':n' => $name, ':s' => $slug, ':d' => mb_substr($description, 0, 255), ':i' => $id]);
            return ['ok' => true, 'id' => $id];
        }
        Database::execute("INSERT INTO push_groups (name, slug, type, description, created_at) VALUES (:n, :s, 'group', :d, NOW())", [':n' => $name, ':s' => $slug, ':d' => mb_substr($description, 0, 255)]);
        return ['ok' => true, 'id' => (int) Database::pdo()->lastInsertId()];
    }

    public static function deleteGroup(int $id): void
    {
        Database::execute('DELETE FROM push_groups WHERE id = :i', [':i' => $id]);
    }

    /** @param list<int> $ids */
    public static function addToGroup(int $group, array $ids): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if ($group <= 0 || $ids === [] || (int) Database::scalar('SELECT COUNT(*) FROM push_groups WHERE id = :g', [':g' => $group]) === 0) {
            return 0;
        }
        return Database::execute('INSERT IGNORE INTO push_group_members (group_id, subscription_id, added_at) SELECT :g, id, NOW() FROM push_subscriptions WHERE id IN (' . implode(',', $ids) . ')', [':g' => $group]);
    }

    public static function removeFromGroup(int $group, array $ids): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        return $ids === [] ? 0 : Database::execute('DELETE FROM push_group_members WHERE group_id = :g AND subscription_id IN (' . implode(',', $ids) . ')', [':g' => $group]);
    }

    /** Last deliveries of one subscriber (for the detail view). */
    public static function deliveries(int $id, int $limit = 10): array
    {
        return Database::select('SELECT d.status, d.http_code, d.error, d.sent_at, d.clicked_at, d.created_at, n.id nid, n.title
              FROM push_deliveries d JOIN push_notifications n ON n.id = d.notification_id WHERE d.subscription_id = :s ORDER BY d.id DESC LIMIT ' . max(1, $limit), [':s' => $id]);
    }
}
