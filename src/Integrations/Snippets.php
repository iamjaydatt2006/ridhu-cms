<?php

declare(strict_types=1);

namespace App\Integrations;

use App\Database;

/**
 * Custom code entries (integration_snippets): code an admin pastes for the website's <head>, right after <body>
 * or right before </body>, with page, device and consent targeting, a priority (lower runs first) and a version
 * counter. The code is stored exactly as entered (it has to run), so only admins can manage it; every change is
 * logged with the full previous version (Log), which is what "Restore" puts back.
 */
final class Snippets
{
    public const PLACEMENTS = ['head' => 'Inside <head>', 'body_open' => 'Right after <body>', 'body_close' => 'Right before </body>'];
    public const PAGES = ['home' => 'Homepage', 'article' => 'Article pages', 'category' => 'Category pages', 'tag' => 'Tag pages', 'search' => 'Search pages',
                          'author' => 'Author pages', 'page' => 'Static pages (About, Contact, …)', 'stories' => 'Web story list', 'other' => 'Other pages (archives, galleries, sitemap page)'];
    public const DEVICES = ['desktop' => 'Desktop (1024px and wider)', 'tablet' => 'Tablet (768–1023px)', 'mobile' => 'Mobile (under 768px)'];
    public const CONSENTS = ['necessary' => 'Always (necessary, no consent needed)', 'analytics' => 'After consent to analytics', 'advertising' => 'After consent to advertising', 'functional' => 'After consent to functional cookies'];
    public const LOADING = ['as_is' => 'As written (recommended)', 'async' => 'Add async to external scripts', 'defer' => 'Add defer to external scripts'];
    private const MAX = 100000;

    public static function all(?string $placement = null): array
    {
        return Database::select(
            'SELECT s.*, COALESCE(NULLIF(u.name, \'\'), u.username) AS updated_name FROM integration_snippets s LEFT JOIN users u ON u.id = s.updated_by'
            . ($placement !== null ? ' WHERE s.placement = :p' : '') . ' ORDER BY s.placement, s.priority, s.id',
            $placement !== null ? [':p' => $placement] : []
        );
    }

    public static function find(int $id): ?array
    {
        return Database::selectOne('SELECT * FROM integration_snippets WHERE id = :i', [':i' => $id]);
    }

    /** @return array<string,int> placement => active count */
    public static function activeCounts(): array
    {
        $out = ['head' => 0, 'body_open' => 0, 'body_close' => 0];
        foreach (Database::select('SELECT placement, COUNT(*) n FROM integration_snippets WHERE is_active = 1 GROUP BY placement') as $r) {
            $out[(string) $r['placement']] = (int) $r['n'];
        }
        return $out;
    }

    /** Active entries for one placement, in run order (cached per request). */
    public static function active(string $placement): array
    {
        static $rows = null;
        if ($rows === null) {
            try {
                $rows = Database::select('SELECT * FROM integration_snippets WHERE is_active = 1 ORDER BY priority, id');
            } catch (\Throwable) {
                $rows = [];                                     // before the migration ran
            }
        }
        return array_values(array_filter($rows, static fn ($r) => $r['placement'] === $placement));
    }

    /* ---------------------------------------------------------------- input */

    /** @return array<string,mixed> */
    /** $code without <link rel="canonical"> tags (head code saved before they were refused). */
    public static function withoutCanonical(string $code): string
    {
        return (string) preg_replace('#<link\b(?=[^>]*\brel\s*=\s*["\']?canonical\b)[^>]*>\s*#i', '', $code);
    }

    public static function blank(string $placement = 'head'): array
    {
        return ['id' => 0, 'name' => '', 'description' => '', 'code' => '', 'placement' => isset(self::PLACEMENTS[$placement]) ? $placement : 'head', 'pages' => 'all',
                'article_ids' => '', 'category_ids' => '', 'devices' => 'all', 'consent' => 'necessary', 'loading' => 'as_is', 'priority' => 100, 'is_active' => 0, 'version' => 0];
    }

    /**
     * Normalise posted fields. @return array{0:array<string,mixed>,1:list<string>,2:list<string>} [entry, errors, warnings]
     */
    public static function clean(array $in, int $id = 0): array
    {
        $e = self::blank((string) ($in['placement'] ?? 'head'));
        $e['id'] = $id;
        $e['name'] = mb_substr(trim(strip_tags((string) ($in['name'] ?? ''))), 0, 120);
        $e['description'] = mb_substr(trim(strip_tags((string) ($in['description'] ?? ''))), 0, 255);
        $e['code'] = str_replace("\r\n", "\n", (string) ($in['code'] ?? ''));
        $e['code'] = trim($e['code']);
        $pages = array_values(array_intersect(array_keys(self::PAGES), (array) ($in['pages'] ?? [])));
        $e['pages'] = $pages === [] || !empty($in['pages_all']) ? 'all' : implode(',', $pages);
        $ids = static fn ($v): string => implode(',', array_slice(array_values(array_unique(array_filter(array_map('intval', preg_split('/[\s,]+/', (string) $v) ?: [])))), 0, 100));
        $e['article_ids'] = $ids($in['article_ids'] ?? '');
        $e['category_ids'] = $ids($in['category_ids'] ?? '');
        $dev = array_values(array_intersect(array_keys(self::DEVICES), (array) ($in['devices'] ?? [])));
        $e['devices'] = $dev === [] || count($dev) === 3 ? 'all' : implode(',', $dev);
        $e['consent'] = isset(self::CONSENTS[$in['consent'] ?? '']) ? (string) $in['consent'] : 'necessary';
        $e['loading'] = isset(self::LOADING[$in['loading'] ?? '']) ? (string) $in['loading'] : 'as_is';
        $e['priority'] = max(0, min(999, (int) ($in['priority'] ?? 100)));
        $e['is_active'] = !empty($in['is_active']) ? 1 : 0;
        $errors = [];
        if ($e['name'] === '') {
            $errors[] = 'Give the code a name, e.g. “Meta Pixel”.';
        }
        [$cErr, $warn] = self::analyse($e['code'], $e['placement'], $id);
        return [$e, array_merge($errors, $cErr), $warn];
    }

    /**
     * Structure checks. Executable code cannot be "made safe" without breaking it, so this checks that it is
     * well formed and placed where it can work, and reports duplicates.
     * @return array{0:list<string>,1:list<string>}
     */
    public static function analyse(string $code, string $placement, int $selfId = 0): array
    {
        $err = $warn = [];
        if ($code === '') {
            return [['Paste the code.'], []];
        }
        if (strlen($code) > self::MAX) {
            $err[] = 'The code is too long (100 KB at most).';
        }
        if (preg_match('/<\?(php|=)/i', $code)) {
            $err[] = 'PHP code is not run here. Paste the HTML or JavaScript the service gives you.';
        }
        if (preg_match('#</?(html|head|body)\b#i', $code)) {
            $err[] = 'Remove the <html>, <head> and <body> tags: the website already has them; paste only what goes inside.';
        }
        $open = preg_match_all('#<script\b#i', $code);
        $close = preg_match_all('#</script\s*>#i', $code);
        if ($open !== $close) {
            $err[] = 'The number of <script> and </script> tags does not match (' . $open . ' opening, ' . $close . ' closing).';
        }
        if (preg_match_all('#<script\b[^>]*type\s*=\s*["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $code, $m)) {
            foreach ($m[1] as $i => $json) {
                if (json_decode(trim($json)) === null) {
                    $err[] = 'JSON-LD block ' . ($i + 1) . ' is not valid JSON (' . json_last_error_msg() . ').';
                }
            }
        }
        if ($placement === 'head' && Snippets::withoutCanonical($code) !== $code) {
            $err[] = 'A <link rel="canonical"> cannot be added here: every page prints its own canonical address, and a second one makes search engines ignore both.';
        }
        if ($placement === 'head') {
            // anything that is not head content ends <head> early in the browser, and what follows (SEO tags) lands in <body>
            $stripped = (string) preg_replace('#<(script|style|noscript|template)\b.*?</\1\s*>#is', '', $code);
            if (preg_match('#<(div|span|p|img|iframe|a|ins|section|button|h[1-6]|ul|ol|table|form|input|video|svg)\b#i', $stripped, $bm)) {
                $err[] = 'A <' . strtolower($bm[1]) . '> element cannot be inside <head>: the browser would end the head there. Use “Right after <body>” for HTML (for example the Tag Manager <noscript> part).';
            }
            if (preg_match('#<noscript\b[^>]*>\s*<(iframe|img)#i', $code)) {
                $err[] = 'A <noscript> with an iframe or image belongs right after <body>, not in <head>.';
            }
        }
        if (stripos($code, 'document.write') !== false) {
            $warn[] = 'The code uses document.write, which browsers block or delay on slow connections.';
        }
        if (preg_match('#<script\b(?![^>]*\bsrc=)[^>]*>\s*</script>#i', $code)) {
            $warn[] = 'There is an empty <script></script>.';
        }
        // the same vendor ID somewhere else = scripts counted or loaded twice
        $ids = self::vendorIds($code);
        foreach ($ids as $vid) {
            $where = self::idUsedElsewhere($vid, $selfId);
            if ($where !== '') {
                $warn[] = $vid . ' is already used by ' . $where . '. Loading it twice counts visits or shows ads twice.';
            }
        }
        return [$err, $warn];
    }

    /** Google / Meta IDs found in code (for duplicate warnings). @return list<string> */
    public static function vendorIds(string $code): array
    {
        preg_match_all('/\b(G-[A-Z0-9]{6,15}|GTM-[A-Z0-9]{4,12}|AW-\d{6,15}|ca-pub-\d{16})\b/', $code, $m);
        $ids = $m[1];
        if (preg_match_all("/fbq\\(\\s*['\"]init['\"]\\s*,\\s*['\"](\\d{6,20})['\"]/", $code, $f)) {
            foreach ($f[1] as $px) { $ids[] = 'Meta Pixel ' . $px; }
        }
        return array_values(array_unique($ids));
    }

    private static function idUsedElsewhere(string $id, int $selfId): string
    {
        if ($id === Config::gaId() && Config::gaOn()) { return 'the built-in Google Analytics tag'; }
        if ($id === Config::gtmId() && Config::gtmOn()) { return 'the built-in Tag Manager container'; }
        if ($id === Config::adsenseClient() && Config::adsenseOn()) { return 'the built-in AdSense code (its loader script is added once; a second copy in custom code is skipped)'; }
        if ($id === Config::adsId() && Config::adsId() !== '') { return 'the built-in Google Ads tag'; }
        $raw = str_starts_with($id, 'Meta Pixel ') ? substr($id, 11) : $id;
        foreach (Database::select('SELECT id, name, code FROM integration_snippets WHERE is_active = 1 AND id <> :i', [':i' => $selfId]) as $s) {
            if (str_contains((string) $s['code'], $raw)) {
                return 'custom code “' . $s['name'] . '”';
            }
        }
        return '';
    }

    /** Hosts of external scripts and frames in the code (for the Content Security Policy). @return array{script:list<string>,frame:list<string>} */
    public static function hosts(string $code): array
    {
        $out = ['script' => [], 'frame' => []];
        foreach (['script' => '#<script\b[^>]*\bsrc\s*=\s*["\']?(https://[^"\'\s>/]+)#i', 'frame' => '#<iframe\b[^>]*\bsrc\s*=\s*["\']?(https://[^"\'\s>/]+)#i'] as $k => $re) {
            if (preg_match_all($re, $code, $m)) {
                $out[$k] = array_values(array_unique(array_map('strtolower', $m[1])));
            }
        }
        return $out;
    }

    /** What the code contains, for the list. @return list<string> */
    public static function kinds(string $code): array
    {
        $k = [];
        if (preg_match('#<script\b[^>]*type\s*=\s*["\']application/ld\+json#i', $code)) { $k[] = 'JSON-LD'; }
        if (preg_match('#<script\b[^>]*\bsrc=#i', $code)) { $k[] = 'External script'; }
        if (preg_match('#<script\b(?![^>]*\bsrc=)(?![^>]*ld\+json)[^>]*>#i', $code)) { $k[] = 'Inline script'; }
        if (preg_match('#<style\b|<link\b[^>]*stylesheet#i', $code)) { $k[] = 'CSS'; }
        if (preg_match('#<meta\b#i', $code)) { $k[] = 'Meta tag'; }
        if (preg_match('#<link\b[^>]*rel=["\']?(preconnect|dns-prefetch|preload)#i', $code)) { $k[] = 'Resource hint'; }
        if (preg_match('#<noscript\b#i', $code)) { $k[] = 'noscript'; }
        if (preg_match('#<iframe\b#i', $code)) { $k[] = 'iframe'; }
        if (preg_match('#<(div|span|p|img|a|ins|section|button)\b#i', preg_replace('#<(script|style|noscript)\b.*?</\1>#is', '', $code) ?? '')) { $k[] = 'HTML'; }
        return $k ?: ['Text'];
    }

    /* ---------------------------------------------------------------- saving */

    private const COLS = ['name', 'description', 'code', 'placement', 'pages', 'article_ids', 'category_ids', 'devices', 'consent', 'loading', 'priority', 'is_active'];

    /** Insert or update (version + 1), and log the full previous and new version. Returns the id. */
    public static function save(array $e, ?int $userId, string $note = ''): int
    {
        $old = $e['id'] > 0 ? self::find((int) $e['id']) : null;
        $p = [];
        foreach (self::COLS as $c) {
            $p[':' . $c] = $e[$c] === '' && in_array($c, ['description', 'article_ids', 'category_ids'], true) ? null : $e[$c];
        }
        if ($old === null) {
            Database::execute(
                'INSERT INTO integration_snippets (' . implode(', ', self::COLS) . ', version, created_by, updated_by, created_at, updated_at)
                 VALUES (' . implode(', ', array_map(static fn ($c) => ':' . $c, self::COLS)) . ', 1, :u, :u2, NOW(), NOW())',
                $p + [':u' => $userId, ':u2' => $userId]
            );
            $id = Database::lastInsertId();
            $action = 'created';
        } else {
            $id = (int) $old['id'];
            Database::execute(
                'UPDATE integration_snippets SET ' . implode(', ', array_map(static fn ($c) => $c . ' = :' . $c, self::COLS)) . ', version = version + 1, updated_by = :u, updated_at = NOW() WHERE id = :id',
                $p + [':u' => $userId, ':id' => $id]
            );
            $action = (int) $old['is_active'] !== (int) $e['is_active'] ? ((int) $e['is_active'] === 1 ? 'enabled' : 'disabled') : 'updated';
        }
        $new = self::find($id);
        \App\Cache::forget('integrations_csp');
        Log::write($userId, 'snippet', $id, $action, 'Custom code “' . $e['name'] . '” (' . self::PLACEMENTS[$e['placement']] . ')' . ($note !== '' ? ': ' . $note : '') . ', version ' . (int) $new['version'],
            $old !== null ? self::state($old) : null, self::state($new));
        return $id;
    }

    public static function setActive(int $id, bool $on, ?int $userId): bool
    {
        $s = self::find($id);
        if ($s === null) {
            return false;
        }
        $s['is_active'] = $on ? 1 : 0;
        foreach (['description', 'article_ids', 'category_ids'] as $c) { $s[$c] = (string) ($s[$c] ?? ''); }
        self::save($s, $userId);
        return true;
    }

    public static function delete(int $id, ?int $userId): bool
    {
        $s = self::find($id);
        if ($s === null) {
            return false;
        }
        Database::execute('DELETE FROM integration_snippets WHERE id = :i', [':i' => $id]);
        \App\Cache::forget('integrations_csp');
        Log::write($userId, 'snippet', $id, 'deleted', 'Custom code “' . $s['name'] . '” deleted (version ' . (int) $s['version'] . ' kept in this log)', self::state($s), null);
        return true;
    }

    /** Fields kept in the log (the whole entry: code is not a secret, it is published on the website). */
    private static function state(array $r): array
    {
        $o = [];
        foreach (array_merge(['id'], self::COLS, ['version']) as $c) {
            $o[$c] = $r[$c] ?? null;
        }
        return $o;
    }

    /** Put back a logged version (re-creates a deleted entry with the same id). Restored code starts switched off. */
    public static function restore(int $id, array $state, ?int $userId, int $fromLogId): string
    {
        $e = self::blank((string) ($state['placement'] ?? 'head'));
        foreach (self::COLS as $c) {
            if (array_key_exists($c, $state)) {
                $e[$c] = $state[$c] ?? '';
            }
        }
        $e['is_active'] = 0;                                   // check it before it runs again
        if (self::find($id) === null) {
            Database::execute(
                'INSERT INTO integration_snippets (id, name, code, placement, created_by, updated_by, created_at, updated_at) VALUES (:i, :n, :c, :p, :u, :u2, NOW(), NOW())',
                [':i' => $id, ':n' => (string) $e['name'], ':c' => (string) $e['code'], ':p' => (string) $e['placement'], ':u' => $userId, ':u2' => $userId]
            );
        }
        $e['id'] = $id;
        foreach (['description', 'article_ids', 'category_ids'] as $c) { $e[$c] = (string) ($e[$c] ?? ''); }
        self::save($e, $userId, 'restored from log entry #' . $fromLogId . ' (switched off: check it, then turn it on)');
        return '';
    }

    /* ---------------------------------------------------------------- targeting */

    /** Does an entry apply to this page? $ctx = [type, article_id, category_ids] */
    public static function matches(array $s, array $ctx): bool
    {
        if ($s['pages'] !== 'all' && !in_array(self::pageGroup((string) $ctx['type']), explode(',', (string) $s['pages']), true)) {
            return false;
        }
        $arts = array_filter(array_map('intval', explode(',', (string) ($s['article_ids'] ?? ''))));
        $cats = array_filter(array_map('intval', explode(',', (string) ($s['category_ids'] ?? ''))));
        if ($arts === [] && $cats === []) {
            return true;
        }
        if ($arts !== [] && in_array((int) ($ctx['article_id'] ?? 0), $arts, true)) {
            return true;
        }
        return $cats !== [] && array_intersect($cats, array_map('intval', (array) ($ctx['category_ids'] ?? []))) !== [];
    }

    /** App\Seo page type → targeting group. */
    public static function pageGroup(string $type): string
    {
        return match ($type) {
            'home', 'article', 'category', 'tag', 'search', 'author', 'page', 'stories' => $type,
            default => 'other',
        };
    }
}
