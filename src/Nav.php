<?php

declare(strict_types=1);

namespace App;

/**
 * Admin-managed menus (table nav_items).
 *
 * Menus: header (main navigation, one level of drop-downs), footer (footer
 * "Sections" column), company (footer "Company" column), legal (bottom bar).
 * Item types: internal (a path on this site), external (https:// link),
 * category (follows the category's slug, so renames never break the link).
 * A menu with no active items falls back to the built-in default.
 */
final class Nav
{
    public const MENUS = [
        'header'  => 'Main menu (header)',
        'footer'  => 'Footer: sections column',
        'company' => 'Footer: company column',
        'legal'   => 'Footer: bottom bar links',
    ];

    public const TYPES = ['internal' => 'Page on this site', 'category' => 'Category', 'external' => 'External link'];

    /** Every item of a menu (admin), parents first, in display order. */
    public static function all(string $menu): array
    {
        return Database::select(
            'SELECT n.*, c.name AS category_name, c.slug AS category_slug
               FROM nav_items n LEFT JOIN categories c ON c.id = n.category_id
              WHERE n.menu = :m
              ORDER BY COALESCE(n.parent_id, n.id), n.parent_id IS NOT NULL, n.position, n.id',
            [':m' => $menu]
        );
    }

    /**
     * Active items as a tree for rendering: [{label,url,new_tab,external,children:[…]}].
     * Returns [] when the menu has no active items (callers use their default).
     * Cached per request.
     */
    public static function tree(string $menu): array
    {
        static $memo = [];
        if (isset($memo[$menu])) {
            return $memo[$menu];
        }
        try {
            $rows = Database::select(
                'SELECT n.id, n.parent_id, n.label, n.type, n.url, n.new_tab, c.slug AS category_slug, c.is_active AS category_active
                   FROM nav_items n LEFT JOIN categories c ON c.id = n.category_id
                  WHERE n.menu = :m AND n.is_active = 1
                  ORDER BY n.position, n.id',
                [':m' => $menu]
            );
        } catch (\Throwable) {
            return $memo[$menu] = [];   // table not migrated yet
        }
        $byId = [];
        foreach ($rows as $r) {
            $url = self::href($r);
            if ($url === null) {
                continue;
            }
            $byId[(int) $r['id']] = ['id' => (int) $r['id'], 'parent' => (int) ($r['parent_id'] ?? 0), 'label' => (string) $r['label'], 'url' => $url,
                'new_tab' => (int) $r['new_tab'] === 1, 'external' => $r['type'] === 'external', 'slug' => (string) ($r['category_slug'] ?? ''), 'children' => []];
        }
        $tree = [];
        foreach ($byId as $id => $item) {
            if ($item['parent'] > 0) {
                if (isset($byId[$item['parent']]) && $byId[$item['parent']]['parent'] === 0) {
                    $byId[$item['parent']]['children'][] = $item;
                }
                continue;
            }
        }
        foreach ($byId as $item) {
            if ($item['parent'] === 0) {
                $tree[] = $item;
            }
        }
        return $memo[$menu] = $tree;
    }

    /** Final href for a row, or null when its target no longer exists. */
    private static function href(array $r): ?string
    {
        switch ($r['type']) {
            case 'category':
                return !empty($r['category_slug']) && (int) ($r['category_active'] ?? 1) === 1 ? category_url((string) $r['category_slug']) : null;
            case 'external':
                return (string) $r['url'];
            default:
                return base_url(ltrim((string) $r['url'], '/'));
        }
    }

    /**
     * Validate an item from the admin form.
     * @return array{0:array<string,mixed>,1:list<string>}
     */
    public static function validate(array $in): array
    {
        $err   = [];
        $menu  = array_key_exists((string) ($in['menu'] ?? ''), self::MENUS) ? (string) $in['menu'] : 'header';
        $type  = array_key_exists((string) ($in['type'] ?? ''), self::TYPES) ? (string) $in['type'] : 'internal';
        $label = trim(mb_substr((string) ($in['label'] ?? ''), 0, 80));
        $url   = trim((string) ($in['url'] ?? ''));
        $cat   = (int) ($in['category_id'] ?? 0);
        $par   = (int) ($in['parent_id'] ?? 0);
        if ($type === 'category') {
            $c = $cat > 0 ? Categories::find($cat) : null;
            if ($c === null) {
                $err[] = 'Choose a category.';
            } elseif ($label === '') {
                $label = (string) $c['name'];
            }
            $url = '';
        } elseif ($type === 'external') {
            if (!preg_match('#^https?://[^\s"<>]+$#i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
                $err[] = 'External links must be a full address starting with https://';
            }
            $cat = 0;
        } else {
            // Internal path: must start with "/", no scheme, no protocol-relative "//", no spaces.
            if ($url === '' || $url[0] !== '/' || str_starts_with($url, '//') || preg_match('#[\s"<>\\\\]|^/[a-z][a-z0-9+.-]*:#i', $url)) {
                $err[] = 'Pages on this site need a path that starts with / (for example /contact-us.php).';
            }
            $cat = 0;
        }
        if ($label === '') {
            $err[] = 'Give the link a label.';
        }
        if ($par > 0) {
            $p = Database::selectOne('SELECT id, menu, parent_id FROM nav_items WHERE id = :id', [':id' => $par]);
            if ($p === null || $p['menu'] !== $menu || !empty($p['parent_id'])) {
                $err[] = 'A drop-down item must sit under a top-level item of the same menu.';
            }
        }
        return [[
            'menu' => $menu, 'type' => $type, 'label' => $label, 'url' => $url !== '' ? mb_substr($url, 0, 500) : null,
            'category_id' => $cat > 0 ? $cat : null, 'parent_id' => $par > 0 ? $par : null,
            'is_active' => !empty($in['is_active']) ? 1 : 0, 'new_tab' => !empty($in['new_tab']) ? 1 : 0,
        ], $err];
    }

    public static function save(array $d, int $id = 0): int
    {
        if ($id > 0) {
            $cur = Database::selectOne('SELECT id FROM nav_items WHERE id = :id', [':id' => $id]);
            if ($cur === null) {
                throw new \RuntimeException('Menu item not found.');
            }
            if ((int) ($d['parent_id'] ?? 0) === $id) {
                $d['parent_id'] = null;
            }
            // An item that has children cannot itself become a child (menus are one level deep).
            if (!empty($d['parent_id']) && Database::scalar('SELECT COUNT(*) FROM nav_items WHERE parent_id = :id', [':id' => $id])) {
                throw new \RuntimeException('This item has drop-down items, so it must stay at the top level.');
            }
            Database::execute(
                'UPDATE nav_items SET menu = :menu, type = :type, label = :label, url = :url, category_id = :category_id, parent_id = :parent_id,
                        is_active = :is_active, new_tab = :new_tab, updated_at = NOW() WHERE id = :id',
                self::bind($d) + [':id' => $id]
            );
            return $id;
        }
        $pos = (int) Database::scalar('SELECT COALESCE(MAX(position), 0) + 10 FROM nav_items WHERE menu = :m AND parent_id <=> :p', [':m' => $d['menu'], ':p' => $d['parent_id']]);
        Database::execute(
            'INSERT INTO nav_items (menu, type, label, url, category_id, parent_id, is_active, new_tab, position, created_at)
             VALUES (:menu, :type, :label, :url, :category_id, :parent_id, :is_active, :new_tab, :pos, NOW())',
            self::bind($d) + [':pos' => $pos]
        );
        return Database::lastInsertId();
    }

    private static function bind(array $d): array
    {
        $o = [];
        foreach (['menu', 'type', 'label', 'url', 'category_id', 'parent_id', 'is_active', 'new_tab'] as $k) {
            $o[':' . $k] = $d[$k];
        }
        return $o;
    }

    public static function delete(int $id): void
    {
        Database::execute('DELETE FROM nav_items WHERE id = :id', [':id' => $id]);   // children cascade
    }

    public static function toggle(int $id): void
    {
        Database::execute('UPDATE nav_items SET is_active = 1 - is_active, updated_at = NOW() WHERE id = :id', [':id' => $id]);
    }

    /** Move an item one place up or down among its siblings (positions are renumbered). */
    public static function move(int $id, int $dir): void
    {
        $row = Database::selectOne('SELECT id, menu, parent_id FROM nav_items WHERE id = :id', [':id' => $id]);
        if ($row === null) {
            return;
        }
        $sib = array_map('intval', array_column(Database::select(
            'SELECT id FROM nav_items WHERE menu = :m AND parent_id <=> :p ORDER BY position, id',
            [':m' => $row['menu'], ':p' => $row['parent_id']]
        ), 'id'));
        $i = array_search($id, $sib, true);
        $j = $i === false ? false : $i + ($dir < 0 ? -1 : 1);
        if ($i === false || $j < 0 || $j >= count($sib)) {
            return;
        }
        [$sib[$i], $sib[$j]] = [$sib[$j], $sib[$i]];
        self::order($sib);
    }

    /** Persist an explicit order (list of ids, same parent). */
    public static function order(array $ids): void
    {
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            foreach (array_values($ids) as $n => $id) {
                Database::execute('UPDATE nav_items SET position = :p WHERE id = :id', [':p' => ($n + 1) * 10, ':id' => (int) $id]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Fill an empty menu with the site's current defaults so editing starts from what readers see. */
    public static function importDefaults(string $menu): int
    {
        if ((int) Database::scalar('SELECT COUNT(*) FROM nav_items WHERE menu = :m', [':m' => $menu]) > 0) {
            return 0;
        }
        $n = 0;
        $add = static function (array $d) use ($menu, &$n): int {
            $n++;
            return self::save($d + ['menu' => $menu, 'url' => null, 'category_id' => null, 'parent_id' => null, 'is_active' => 1, 'new_tab' => 0]);
        };
        if ($menu === 'header' || $menu === 'footer') {
            $subs = Categories::menuChildren();
            foreach (Categories::menu() as $c) {
                $pid = $add(['type' => 'category', 'label' => (string) $c['name'], 'category_id' => (int) $c['id']]);
                if ($menu === 'header') {
                    foreach ($subs[(int) $c['id']] ?? [] as $s) {
                        $add(['type' => 'category', 'label' => (string) $s['name'], 'category_id' => (int) $s['id'], 'parent_id' => $pid]);
                    }
                }
            }
        } elseif ($menu === 'company') {
            foreach (self::defaultLinks('company') as [$l, $u]) { $add(['type' => 'internal', 'label' => $l, 'url' => $u]); }
        } elseif ($menu === 'legal') {
            foreach (self::defaultLinks('legal') as [$l, $u]) { $add(['type' => 'internal', 'label' => $l, 'url' => $u]); }
        }
        return $n;
    }

    /** Built-in links used when a footer menu is empty. @return list<array{0:string,1:string}> */
    public static function defaultLinks(string $menu): array
    {
        return match ($menu) {
            'company' => [['About Us', '/about-us.php'], ['Contact Us', '/contact-us.php'], ['Advertise', '/advertise.php'], ['Web Stories', '/web-stories.php'],
                ['RSS Feed', '/feed.xml'], ['Privacy Policy', '/privacy-policy.php'], ['Terms of Use', '/terms-of-use.php'], ['Disclaimer', '/disclaimer.php']],
            'legal'   => [['Privacy Policy', '/privacy-policy.php'], ['Terms of Use', '/terms-of-use.php'], ['Cookie Policy', '/cookie-policy.php'], ['Disclaimer', '/disclaimer.php']],
            default   => [],
        };
    }
}
