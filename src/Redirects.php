<?php

declare(strict_types=1);

namespace App;

/**
 * Admin-managed redirects (Admin → SEO & Distribution → Redirects), table `redirects`.
 * Looked up only when a request would otherwise be a 404 (404.php), so normal pages pay nothing.
 * Saving collapses chains (A → B when B → C stores A → C) and refuses loops, redirects of admin/API
 * paths and targets that point back at the source.
 */
final class Redirects
{
    public const CODES = [301 => '301 Moved permanently', 302 => '302 Found (temporary)', 307 => '307 Temporary redirect', 308 => '308 Permanent redirect'];

    /** "/old-page/?x=1" → "/old-page/?x=1" normalised: leading slash, no host, no fragment, decoded once. */
    public static function normalise(string $path): string
    {
        $path = trim($path);
        if (preg_match('#^https?://#i', $path)) {
            $p = parse_url($path);
            $path = ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
        }
        $path = (string) preg_replace('/#.*$/', '', $path);
        $path = '/' . ltrim($path, '/');
        return mb_substr((string) preg_replace('#/{2,}#', '/', rawurldecode($path)), 0, 255);
    }

    /** Matching redirect for a request path (exact, with query, then without query). */
    public static function find(string $requestUri): ?array
    {
        $full = self::normalise($requestUri);
        $bare = (string) strtok($full, '?');
        try {
            return Database::selectOne('SELECT * FROM redirects WHERE is_active = 1 AND from_path IN (:a, :b) ORDER BY from_path = :c DESC LIMIT 1',
                [':a' => $full, ':b' => $bare, ':c' => $full]);
        } catch (\Throwable) {
            return null;   // table not created yet
        }
    }

    /** Send the redirect for this request if one exists (called from 404.php). */
    public static function dispatch(): void
    {
        $r = self::find((string) ($_SERVER['REQUEST_URI'] ?? '/'));
        if ($r === null) {
            return;
        }
        Database::execute('UPDATE redirects SET hits = hits + 1, last_hit = NOW() WHERE id = :id', [':id' => (int) $r['id']]);
        $to = (string) $r['to_url'];
        header('Location: ' . (str_starts_with($to, '/') ? rtrim(base_url(), '/') . $to : $to), true, (int) $r['code']);
        header('Cache-Control: ' . ((int) $r['code'] === 301 || (int) $r['code'] === 308 ? 'public, max-age=3600' : 'no-store'));
        exit;
    }

    /** @return array{0:int,1:list<string>} id, errors */
    public static function save(array $d, int $id, ?int $by): array
    {
        $from = self::normalise((string) ($d['from_path'] ?? ''));
        $toRaw = trim((string) ($d['to_url'] ?? ''));
        $code = (int) ($d['code'] ?? 301);
        $errors = [];
        if ($from === '/' || $from === '') {
            $errors[] = 'Enter the old address (a path such as /old-story).';
        }
        if (preg_match('#^/(admin|api|assets|storage|src|includes|config|tools)(/|$)#i', $from)) {
            $errors[] = 'Admin, API and asset paths cannot be redirected.';
        }
        $origin = rtrim(base_url(), '/');
        if (preg_match('#^https?://#i', $toRaw)) {
            if (safe_http_url($toRaw) === '') {
                $errors[] = 'The new address is not a valid URL.';
            }
            $to = str_starts_with($toRaw, $origin) ? self::normalise(substr($toRaw, strlen($origin))) : $toRaw;   // same site → store the path
        } else {
            $to = $toRaw !== '' ? self::normalise($toRaw) : '';
        }
        if ($to === '') {
            $errors[] = 'Enter the new address.';
        }
        if (!isset(self::CODES[$code])) {
            $code = 301;
        }
        // collapse chains and refuse loops
        $seen = [$from => true];
        for ($i = 0; $i < 10 && str_starts_with($to, '/'); $i++) {
            if (isset($seen[$to]) || isset($seen[(string) strtok($to, '?')])) {
                $errors[] = 'This would create a redirect loop.';
                break;
            }
            $seen[$to] = true;
            $next = Database::selectOne('SELECT to_url FROM redirects WHERE is_active = 1 AND from_path = :p AND id <> :id', [':p' => $to, ':id' => $id]);
            if ($next === null) {
                break;
            }
            $to = (string) $next['to_url'];
        }
        if ((int) Database::scalar('SELECT COUNT(*) FROM redirects WHERE from_path = :p AND id <> :id', [':p' => $from, ':id' => $id]) > 0) {
            $errors[] = 'A redirect from ' . $from . ' already exists.';
        }
        if ($errors === [] && ($live = Http::get(rtrim(base_url(), '/') . $from, 'GET', 8)) !== null && $live['code'] === 200) {
            $errors[] = $from . ' is a working page (HTTP 200). Redirects apply only to addresses that no longer exist.';
        }
        if ($errors !== []) {
            return [$id, $errors];
        }
        $p = [':f' => $from, ':t' => mb_substr($to, 0, 500), ':c' => $code, ':n' => mb_substr(trim(strip_tags((string) ($d['note'] ?? ''))), 0, 255) ?: null, ':a' => !empty($d['is_active']) || !array_key_exists('is_active', $d) ? 1 : 0];
        if ($id > 0) {
            Database::execute('UPDATE redirects SET from_path = :f, to_url = :t, code = :c, note = :n, is_active = :a, updated_at = NOW() WHERE id = :id', $p + [':id' => $id]);
        } else {
            Database::execute('INSERT INTO redirects (from_path, to_url, code, note, is_active, created_by, created_at) VALUES (:f, :t, :c, :n, :a, :by, NOW())', $p + [':by' => $by]);
            $id = Database::lastInsertId();
        }
        // existing redirects that pointed at the new source now point straight at its target (no chains)
        Database::execute('UPDATE redirects SET to_url = :t, updated_at = NOW() WHERE to_url = :f AND id <> :id', [':t' => mb_substr($to, 0, 500), ':f' => $from, ':id' => $id]);
        SeoLog::add('info', 'redirect', 'Redirect saved: ' . $from . ' → ' . $to . ' (' . $code . ')');
        return [$id, []];
    }

    public static function delete(int $id): void
    {
        $r = Database::selectOne('SELECT from_path, to_url FROM redirects WHERE id = :id', [':id' => $id]);
        Database::execute('DELETE FROM redirects WHERE id = :id', [':id' => $id]);
        if ($r !== null) {
            SeoLog::add('info', 'redirect', 'Redirect deleted: ' . $r['from_path'] . ' → ' . $r['to_url']);
        }
    }

    /** @return array{0:list<array>,1:int} */
    public static function page(string $q, int $limit, int $offset): array
    {
        $w = $q !== '' ? 'WHERE from_path LIKE :q OR to_url LIKE :q2' : '';
        $p = $q !== '' ? [':q' => '%' . addcslashes($q, '%_\\') . '%', ':q2' => '%' . addcslashes($q, '%_\\') . '%'] : [];
        return [Database::select("SELECT * FROM redirects $w ORDER BY id DESC LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset), $p),
                (int) Database::scalar("SELECT COUNT(*) FROM redirects $w", $p)];
    }

    /** Status of each active redirect's target (local targets are requested over HTTP). */
    public static function check(array $r): array
    {
        $to = (string) $r['to_url'];
        $url = str_starts_with($to, '/') ? rtrim(base_url(), '/') . $to : $to;
        $code = Http::status($url);
        return ['url' => $url, 'status' => $code];
    }
}
