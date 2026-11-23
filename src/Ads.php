<?php

declare(strict_types=1);

namespace App;

/**
 * Advertisements — served from the `advertisements` table by placement (App\Integrations\Render::ad draws them).
 * Types: image (one or more images, rotating), html (custom code), adsense (an AdSense ad unit: client + slot),
 * script (third-party ad script), iframe (an https:// ad page in a sandboxed frame). Code types are admin-only.
 */
final class Ads
{
    public const TYPES = ['image' => 'Image / banner', 'adsense' => 'Google AdSense ad unit', 'html' => 'Custom HTML', 'script' => 'Third-party ad script', 'iframe' => 'Ad page in an iframe'];
    public const CODE_TYPES = ['html', 'script', 'adsense', 'iframe'];
    public const FORMATS = ['auto' => 'Responsive (auto)', 'fluid' => 'In-article (fluid)', 'rectangle' => 'Rectangle', 'horizontal' => 'Horizontal', 'vertical' => 'Vertical'];

    /**
     * Active, date-valid ads of a placement for the visitor's page, highest priority first. Every placement's ads are
     * read with one query on the first call of the request (a page has about a dozen slots).
     */
    public static function eligible(string $placement): array
    {
        static $byPlacement = null;
        if ($byPlacement === null) {
            $byPlacement = [];
            try {
                foreach (Database::select(
                    "SELECT id, title, ad_type, ad_client, ad_slot, ad_format, image, html_code, target_url, devices, priority, min_height, session_cap, placement
                       FROM advertisements
                      WHERE is_active = 1
                        AND (start_date IS NULL OR start_date <= CURDATE())
                        AND (end_date   IS NULL OR end_date   >= CURDATE())
                   ORDER BY priority DESC, id DESC"
                ) as $row) {
                    $p = (string) $row['placement'];
                    unset($row['placement']);
                    $byPlacement[$p][] = $row;
                }
            } catch (\Throwable) {
                $byPlacement = [];
            }
        }
        return $byPlacement[$placement] ?? [];
    }

    /** One active, date-valid ad for a placement (random pick if several). */
    public static function forPlacement(string $placement): ?array
    {
        return Database::selectOne(
            "SELECT id, title, image, html_code, target_url
               FROM advertisements
              WHERE placement = :p
                AND is_active = 1
                AND (start_date IS NULL OR start_date <= CURDATE())
                AND (end_date   IS NULL OR end_date   >= CURDATE())
           ORDER BY RAND()
              LIMIT 1",
            [':p' => $placement]
        );
    }

    /** ALL active, date-valid ads for a placement (for the rotating slider). */
    public static function allForPlacement(string $placement): array
    {
        return Database::select(
            "SELECT id, title, image, html_code, target_url
               FROM advertisements
              WHERE placement = :p
                AND is_active = 1
                AND (start_date IS NULL OR start_date <= CURDATE())
                AND (end_date   IS NULL OR end_date   >= CURDATE())
           ORDER BY id DESC",
            [':p' => $placement]
        );
    }

    /** Allowed placements (matches the table's enum). */
    public static function placements(): array
    {
        return array_keys(self::PLACEMENTS);
    }

    /** placement => [area, label, preferred size] */
    public const PLACEMENTS = [
        'header_leaderboard' => ['Header', 'Header leaderboard (every page)', '970 × 90'],
        'below_nav'          => ['Header', 'Below the navigation (every page)', '970 × 90'],
        'below_hero'         => ['Homepage', 'Homepage: below the top stories', '970 × 90'],
        'home_mid_1'         => ['Homepage', 'Homepage: after the 2nd section', '970 × 90'],
        'home_mid_2'         => ['Homepage', 'Homepage: after the 5th section', '970 × 90'],
        'home_mid_3'         => ['Homepage', 'Homepage: above web stories', '970 × 90'],
        'home_box_1'         => ['Homepage', 'Homepage box 1', '300 × 250'],
        'home_box_2'         => ['Homepage', 'Homepage box 2', '300 × 250'],
        'home_box_3'         => ['Homepage', 'Homepage box 3', '300 × 250'],
        'showbiz_side'       => ['Homepage', 'Homepage: entertainment side box', '300 × 250'],
        'article_top'        => ['Article', 'Article top (above the story, full width)', '970 × 90'],
        'above_title'        => ['Article', 'Above the headline', '728 × 90'],
        'below_title'        => ['Article', 'Below the headline and byline', '728 × 90'],
        'below_image'        => ['Article', 'Below the featured image', '728 × 90'],
        'in_article'         => ['Article', 'Inside the story, between paragraphs (Integrations → Advertising)', '728 × 90'],
        'after_article'      => ['Article', 'After the story', '728 × 90'],
        'related'            => ['Article', 'Above the related stories', '728 × 90'],
        'sidebar_top'        => ['Sidebar', 'Sidebar top (articles, categories)', '300 × 250'],
        'sidebar_300x250'    => ['Sidebar', 'Sidebar middle (rectangle)', '300 × 250'],
        'sidebar_bottom'     => ['Sidebar', 'Sidebar bottom (articles, categories)', '300 × 250'],
        'sidebar_300x600'    => ['Sidebar', 'Sidebar half page', '300 × 600'],
        'category_top'       => ['Lists', 'Category and tag pages: above the stories', '970 × 90'],
        'search_top'         => ['Lists', 'Search page: above the results', '970 × 90'],
        'footer'             => ['Footer', 'Above the footer (every page)', '970 × 90'],
        'sticky_mobile'      => ['Footer', 'Sticky bar on phones', '320 × 50'],
    ];

    /** Live / Scheduled / Expired / Off for the admin list. */
    public static function state(array $a): string
    {
        $today = date('Y-m-d');
        if (empty($a['is_active'])) { return 'off'; }
        if (!empty($a['start_date']) && $a['start_date'] > $today) { return 'scheduled'; }
        if (!empty($a['end_date']) && $a['end_date'] < $today) { return 'expired'; }
        return 'live';
    }

    /* ===================== Admin CRUD ===================== */

    public static function all(): array
    {
        return Database::select(
            "SELECT id, title, ad_type, ad_slot, placement, image, target_url, devices, priority, is_active, impressions, clicks, start_date, end_date, updated_at, (html_code IS NOT NULL AND html_code <> '') AS has_code
               FROM advertisements ORDER BY placement ASC, priority DESC, id DESC"
        );
    }

    public static function find(int $id): ?array
    {
        return Database::selectOne('SELECT * FROM advertisements WHERE id = :id', [':id' => $id]);
    }

    private const SAVE_COLS = ['title', 'ad_type', 'ad_client', 'ad_slot', 'ad_format', 'placement', 'image', 'html_code', 'target_url', 'devices', 'priority', 'min_height', 'session_cap', 'start_date', 'end_date', 'is_active'];

    /** @return array<string,mixed> PDO parameters from a form / log state */
    private static function params(array $d): array
    {
        $p = [];
        foreach (self::SAVE_COLS as $c) {
            $v = $d[$c] ?? null;
            $p[':' . $c] = match ($c) {
                'ad_type'    => isset(self::TYPES[(string) $v]) ? (string) $v : ((string) ($d['html_code'] ?? '') !== '' ? 'html' : 'image'),
                'ad_format'  => isset(self::FORMATS[(string) $v]) ? (string) $v : 'auto',
                'devices'    => (string) ($v ?: 'all'),
                'priority'   => (int) ($v ?? 100),
                'min_height', 'session_cap' => max(0, (int) $v),
                'is_active'  => (int) ($v ?? 1),
                'html_code', 'ad_client', 'ad_slot', 'start_date', 'end_date' => ($v ?? '') !== '' ? (string) $v : null,
                default      => (string) ($v ?? ''),
            };
        }
        return $p;
    }

    public static function create(array $d, ?int $userId = null): int
    {
        Database::execute(
            'INSERT INTO advertisements (' . implode(', ', self::SAVE_COLS) . ', created_at, updated_at) VALUES (' . implode(', ', array_map(static fn ($c) => ':' . $c, self::SAVE_COLS)) . ', NOW(), NOW())',
            self::params($d)
        );
        $id = Database::lastInsertId();
        self::log($userId, $id, 'created', null, self::find($id));
        return $id;
    }

    public static function update(int $id, array $d, ?int $userId = null): void
    {
        $old = self::find($id);
        Database::execute(
            'UPDATE advertisements SET ' . implode(', ', array_map(static fn ($c) => $c . ' = :' . $c, self::SAVE_COLS)) . ', updated_at = NOW() WHERE id = :id',
            self::params($d) + [':id' => $id]
        );
        $new = self::find($id);
        $action = $old !== null && (int) $old['is_active'] !== (int) ($new['is_active'] ?? 0) ? ((int) $new['is_active'] === 1 ? 'enabled' : 'disabled') : 'updated';
        self::log($userId, $id, $action, $old, $new);
    }

    /** Every change of an ad goes to the integrations activity log (Settings → Integrations → Activity logs). */
    private static function log(?int $userId, int $id, string $action, ?array $before, ?array $after): void
    {
        try {
            $strip = static fn (?array $r): ?array => $r === null ? null : array_intersect_key($r, array_flip(array_merge(['id'], self::SAVE_COLS)));
            $title = (string) (($after ?? $before)['title'] ?? ('#' . $id));
            Integrations\Log::write($userId, 'ad', $id, $action, 'Advertisement “' . $title . '” (' . (self::PLACEMENTS[(string) (($after ?? $before)['placement'] ?? '')][1] ?? '') . ')', $strip($before), $strip($after));
            Cache::forget('integrations_csp');
        } catch (\Throwable $e) {
            error_log('[ads] log: ' . $e->getMessage());
        }
    }

    /** Put an ad back to a logged version (re-creates a deleted one with its id). Restored ads start switched off. */
    public static function restore(int $id, array $state, ?int $userId, int $fromLogId): string
    {
        $state['is_active'] = 0;
        if (!isset(self::PLACEMENTS[(string) ($state['placement'] ?? '')])) {
            return 'That placement no longer exists.';
        }
        if (self::find($id) === null) {
            Database::execute("INSERT INTO advertisements (id, title, placement, created_at) VALUES (:i, :t, :p, NOW())", [':i' => $id, ':t' => (string) ($state['title'] ?? 'Restored ad'), ':p' => (string) $state['placement']]);
        }
        self::update($id, $state, $userId);
        Integrations\Log::write($userId, 'ad', $id, 'restored', 'Advertisement #' . $id . ' restored from log entry #' . $fromLogId . ' (switched off: check it, then turn it on)', null, null);
        return '';
    }

    public static function delete(int $id, ?int $userId = null): void
    {
        $old = self::find($id);
        Database::execute('DELETE FROM advertisements WHERE id = :id', [':id' => $id]);
        if ($old !== null) {
            self::log($userId, $id, 'deleted', $old, null);
        }
    }
}
