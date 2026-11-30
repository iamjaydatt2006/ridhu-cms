<?php

declare(strict_types=1);

namespace App;

/**
 * Navigation (Admin → Navigation): menus, their nested items, and the locations that show them.
 *
 *   nav_menus        a named menu; can be disabled; max_visible = how many items the desktop bar shows before "More"
 *   nav_items        the links of a menu, nested without a depth limit (parent_id), in order (position)
 *   nav_locations    a place on the site that shows a menu: the built-in places of the theme (header bar, drawer,
 *                    footer columns …) and places admins add (shown under the main menu, above the footer, as a footer
 *                    column or at the end of the drawer)
 *   nav_assignments  the menu of a location for all devices, or a different one on desktop, tablet or phone
 *
 * An item links to a category, a CMS page or an article by id, so it follows renames and new addresses, and it is
 * left out while its target is unavailable (an inactive or deleted category, an unpublished page or article). Other
 * items are a path on this site, an external link, an action (open the menu drawer), or "all menu categories": it
 * becomes, on the site, every active top-level category marked "Show in menu" (Admin → Categories, in their order),
 * optionally with sub-categories, so a new category appears in that menu without editing it.
 *
 * Templates never define links: they ask for a location (Nav::location) and render it with App\NavView. The resolved
 * navigation of the whole site is read with one query per table and cached (Cache key nav_v2), and the cache is
 * cleared on every change to menus, locations, categories, pages and stories (Nav::flush).
 */
final class Nav
{
    public const TYPES = [
        'categories' => 'All menu categories (automatic)',
        'category' => 'Category',
        'page'     => 'CMS page',
        'article'  => 'Article',
        'internal' => 'Address on this site',
        'external' => 'External link',
        'action'   => 'Action',
    ];

    public const ACTIONS = ['drawer' => 'Open the menu drawer', 'search' => 'Open search'];

    /** The automatic category list: top-level menu categories, or with their sub-categories as drop-downs. */
    public const CATEGORY_LISTS = ['top' => 'Top-level categories only', 'subs' => 'With their sub-categories as drop-downs'];

    /** Which screens an item appears on (site.css: phones ≤ 768 px, tablets 769–1024 px, desktops ≥ 1025 px). */
    public const VISIBILITY = [
        'all'          => 'All screens',
        'hide_mobile'  => 'Tablets and desktops',
        'desktop'      => 'Desktops only',
        'hide_desktop' => 'Phones and tablets',
        'mobile'       => 'Phones only',
    ];

    public const DEVICES = ['all' => 'All devices', 'desktop' => 'Desktop', 'tablet' => 'Tablet', 'mobile' => 'Phone'];

    /** Where a location added by an admin appears (built-in locations are placed by the theme). */
    public const PLACEMENTS = [
        'below_nav'     => 'A row under the main menu',
        'above_footer'  => 'A row above the footer',
        'footer_column' => 'An extra footer column',
        'drawer_end'    => 'At the end of the menu drawer',
        'none'          => 'Not shown yet',
    ];

    /** Classes the site's scripts and styles rely on: never accepted as custom classes. */
    private const RESERVED_CLASSES = ['mi', 'has-sub', 'sub', 'drop', 'drop-item', 'tp-more', 'active', 'open', 'show', 'nav-dev', 'hidden'];

    /** Safety limits against malformed requests (not editorial limits). */
    private const MAX_ITEMS = 2000;
    private const MAX_DEPTH = 40;

    private const CACHE = 'nav_v2';

    /** @var array<string,mixed>|null */
    private static ?array $data = null;

    // ================================================================== reading (public site)

    /**
     * What a location shows: one entry per distinct menu, with the devices it is for. Usually a single entry for all
     * devices; when admins assigned other menus to desktop, tablet or phone, one entry per menu (NavView wraps each in
     * a class that shows it only on its devices). [] when nothing (enabled, with items) is assigned.
     *
     * @return list<array{devices:list<string>,menu:array}>
     */
    public static function location(string $slug): array
    {
        $d = self::data();
        $loc = $d['locations'][$slug] ?? null;
        if ($loc === null) {
            return [];
        }
        $by = [];
        foreach (['desktop', 'tablet', 'mobile'] as $dev) {
            $mid = (int) ($loc['assign'][$dev] ?? $loc['assign']['all'] ?? 0);
            $menu = $d['menus'][$mid] ?? null;
            if ($menu === null || !$menu['active'] || $menu['items'] === []) {
                continue;
            }
            $by[$mid] ??= ['devices' => [], 'menu' => $menu];
            $by[$mid]['devices'][] = $dev;
        }
        return array_values($by);
    }

    /** The items a location shows on every device, or [] (for simple places that show one menu). */
    public static function items(string $slug): array
    {
        $v = self::location($slug);
        return $v[0]['menu']['items'] ?? [];
    }

    /** The menu name of a location's first menu ('' when none): used as a row label (e.g. "Trending"). */
    public static function title(string $slug): string
    {
        $v = self::location($slug);
        return (string) ($v[0]['menu']['name'] ?? '');
    }

    /** Locations added by admins for one placement, in order: [{slug,name}]. */
    public static function placed(string $placement): array
    {
        $out = [];
        foreach (self::data()['locations'] as $slug => $l) {
            if ($l['placement'] === $placement && !$l['system']) {
                $out[] = ['slug' => $slug, 'name' => $l['name']];
            }
        }
        return $out;
    }

    /** Whether any shown item uses a Font Awesome icon that the site's own icon set does not have. */
    public static function usesFontAwesome(): bool
    {
        return (bool) self::data()['fa'];
    }

    /** Clear the cached navigation (after any change to menus, locations, categories, pages or stories). */
    public static function flush(): void
    {
        self::$data = null;
        Cache::forget(self::CACHE);
    }

    /** @return array{menus:array<int,array>,locations:array<string,array>,fa:bool} */
    private static function data(): array
    {
        if (self::$data !== null) {
            return self::$data;
        }
        try {
            return self::$data = Cache::remember(self::CACHE, 300, [self::class, 'build']);
        } catch (\Throwable $e) {
            error_log('[Nav] ' . $e->getMessage());   // tables not migrated yet, or the database is down
            return self::$data = ['menus' => [], 'locations' => [], 'fa' => false];
        }
    }

    /** The whole site's navigation, resolved (cached by data()). @internal */
    public static function build(): array
    {
        $menus = [];
        foreach (Database::select('SELECT id, slug, name, is_active, max_visible FROM nav_menus') as $m) {
            $menus[(int) $m['id']] = ['id' => (int) $m['id'], 'slug' => (string) $m['slug'], 'name' => (string) $m['name'],
                'active' => (int) $m['is_active'] === 1, 'max' => (int) $m['max_visible'], 'items' => []];
        }
        $byParent = [];
        foreach (self::rows('n.menu_id IS NOT NULL AND n.is_active = 1') as $r) {
            $byParent[(int) $r['menu_id']][(int) ($r['parent_id'] ?? 0)][] = $r;
        }
        $fa = false;
        $cats = ['top' => [], 'kids' => []];
        foreach (Database::select('SELECT id, parent_id, name, slug, show_in_menu FROM categories WHERE is_active = 1 ORDER BY position, name') as $c) {
            if (empty($c['parent_id'])) {
                if ((int) $c['show_in_menu'] === 1) {
                    $cats['top'][] = $c;
                }
            } else {
                $cats['kids'][(int) $c['parent_id']][] = $c;
            }
        }
        $grow = static function (int $menuId, int $parent, int $depth) use (&$grow, $byParent, &$fa, $cats): array {
            $out = [];
            if ($depth > self::MAX_DEPTH) {
                return $out;
            }
            foreach ($byParent[$menuId][$parent] ?? [] as $r) {
                if ($r['type'] === 'categories') {           // the automatic list: one item per menu category
                    $one = static fn (array $c, array $kids): array => ['id' => 0, 'label' => (string) $c['name'], 'url' => category_url((string) $c['slug']), 'type' => 'category',
                        'external' => false, 'new_tab' => (int) $r['new_tab'] === 1, 'action' => '', 'slug' => (string) $c['slug'], 'icon' => '', 'description' => '',
                        'class' => (string) ($r['css_class'] ?? ''), 'visibility' => (string) ($r['visibility'] ?? 'all'), 'children' => $kids];
                    foreach ($cats['top'] as $c) {
                        $kids = $r['url'] === 'subs' ? array_map(static fn (array $k): array => $one($k, []), $cats['kids'][(int) $c['id']] ?? []) : [];
                        $out[] = $one($c, $kids);
                    }
                    continue;
                }
                $t = self::target($r);
                if ($t === null) {
                    continue;                              // target unavailable: the item and its children are left out
                }
                $icon = (string) ($r['icon'] ?? '');
                if ($icon !== '' && !self::builtinIcon($icon)) {
                    $fa = true;
                }
                $out[] = [
                    'id' => (int) $r['id'], 'label' => $t['label'], 'url' => $t['url'], 'type' => (string) $r['type'],
                    'external' => $t['external'], 'new_tab' => (int) $r['new_tab'] === 1, 'action' => $t['action'],
                    'slug' => $t['slug'], 'icon' => $icon, 'description' => (string) ($r['description'] ?? ''),
                    'class' => (string) ($r['css_class'] ?? ''), 'visibility' => (string) ($r['visibility'] ?? 'all'),
                    'children' => $grow($menuId, (int) $r['id'], $depth + 1),
                ];
            }
            return $out;
        };
        foreach ($menus as $id => &$m) {
            $m['items'] = $grow($id, 0, 0);
        }
        unset($m);
        $locations = [];
        foreach (Database::select('SELECT l.id, l.slug, l.name, l.placement, l.is_system, a.device, a.menu_id
                                     FROM nav_locations l LEFT JOIN nav_assignments a ON a.location_id = l.id
                                    ORDER BY l.position, l.id') as $r) {
            $s = (string) $r['slug'];
            $locations[$s] ??= ['name' => (string) $r['name'], 'placement' => (string) $r['placement'], 'system' => (int) $r['is_system'] === 1, 'assign' => []];
            if ($r['device'] !== null) {
                $locations[$s]['assign'][(string) $r['device']] = (int) $r['menu_id'];
            }
        }
        return ['menus' => $menus, 'locations' => $locations, 'fa' => $fa];
    }

    /** Items joined with their targets (one query). */
    private static function rows(string $where, array $p = []): array
    {
        return Database::select(
            "SELECT n.*, c.name AS cat_name, c.slug AS cat_slug, c.is_active AS cat_active,
                    p.title AS page_title, p.slug AS page_slug, p.status AS page_status, p.is_system AS page_system, p.published_at AS page_published,
                    a.title AS art_title, a.slug AS art_slug, a.type AS art_type, a.status AS art_status, a.published_at AS art_published
               FROM nav_items n
               LEFT JOIN categories c ON c.id = n.category_id
               LEFT JOIN pages p ON p.id = n.page_id
               LEFT JOIN articles a ON a.id = n.article_id
              WHERE $where
              ORDER BY n.menu_id, n.parent_id, n.position, n.id",
            $p
        );
    }

    /**
     * Where an item points and what it is called, or null while its target is unavailable.
     * @return array{url:string,label:string,external:bool,action:string,slug:string}|null
     */
    private static function target(array $r): ?array
    {
        $label = trim((string) $r['label']);
        $out = ['external' => false, 'action' => '', 'slug' => ''];
        switch ((string) $r['type']) {
            case 'category':
                if (empty($r['cat_slug']) || (int) $r['cat_active'] !== 1) {
                    return null;
                }
                return ['url' => category_url((string) $r['cat_slug']), 'label' => $label !== '' ? $label : (string) $r['cat_name'], 'slug' => (string) $r['cat_slug']] + $out;
            case 'page':
                if (empty($r['page_slug'])) {
                    return null;
                }
                $pg = ['slug' => $r['page_slug'], 'status' => $r['page_status'], 'is_system' => $r['page_system'], 'published_at' => $r['page_published']];
                if (!Pages::isPublic($pg)) {
                    return null;
                }
                return ['url' => Pages::url($pg), 'label' => $label !== '' ? $label : (string) $r['page_title']] + $out;
            case 'article':
                if (empty($r['art_slug']) || $r['art_status'] !== 'published' || ($r['art_published'] !== null && strtotime((string) $r['art_published']) > time())) {
                    return null;
                }
                return ['url' => article_url((string) $r['art_slug'], (string) $r['art_type']), 'label' => $label !== '' ? $label : (string) $r['art_title']] + $out;
            case 'external':
                $u = (string) $r['url'];
                return self::safeExternal($u) && $label !== '' ? ['url' => $u, 'label' => $label, 'external' => true] + $out : null;
            case 'action':
                $a = (string) $r['url'];
                if (!isset(self::ACTIONS[$a]) || $label === '') {
                    return null;
                }
                return ['url' => $a === 'drawer' ? '#drawer' : base_url('search'), 'label' => $label, 'action' => $a] + $out;
            default:
                $u = (string) $r['url'];
                return self::safeInternal($u) && $label !== '' ? ['url' => base_url(ltrim($u, '/')), 'label' => $label] + $out : null;
        }
    }

    /** The site's own (inline SVG) icon set has this icon: no Font Awesome stylesheet needed. */
    public static function builtinIcon(string $icon): bool
    {
        return !str_contains($icon, ':') && icon($icon) !== '';
    }

    // ================================================================== validation

    /** A path on this site: starts with one "/", no scheme, no spaces, quotes, angle brackets or backslashes. */
    public static function safeInternal(string $u): bool
    {
        return $u !== '' && $u[0] === '/' && !str_starts_with($u, '//') && strlen($u) <= 500
            && !preg_match('#[\s"\'<>\\\\`]|^/[a-z][a-z0-9+.-]*:#i', $u);
    }

    /** http(s), mailto: or tel: only (never javascript:, data: …), well formed, no spaces or quotes. */
    public static function safeExternal(string $u): bool
    {
        if ($u === '' || strlen($u) > 500 || preg_match('#[\s"\'<>`\\\\]#', $u)) {
            return false;
        }
        if (preg_match('#^https?://#i', $u)) {
            $host = (string) parse_url($u, PHP_URL_HOST);
            return filter_var($u, FILTER_VALIDATE_URL) !== false && $host !== '' && preg_match('/^[a-z0-9.-]+$/i', $host) === 1;
        }
        return (bool) preg_match('#^mailto:[^@\s]+@[^@\s]+\.[a-z]{2,}$#i', $u) || (bool) preg_match('#^tel:\+?[0-9 ().-]{3,30}$#', $u);
    }

    /** "fa-solid fa-house", "fa-house", "regular:bell" … → "house" / "regular:bell"; '' when not a valid icon name. */
    public static function cleanIcon(string $in): string
    {
        $in = strtolower(trim($in));
        if ($in === '') {
            return '';
        }
        $style = '';
        if (preg_match('/^(?:fa-|fa\s+)?(solid|regular)\s+(.+)$/', $in, $m) || preg_match('/^(solid|regular):(.+)$/', $in, $m)) {
            [$style, $in] = [$m[1], trim($m[2])];
        }
        $in = preg_replace('/^fa-/', '', $in) ?? '';
        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $in) || strlen($in) > 40) {
            return '';
        }
        return ($style === 'regular' ? 'regular:' : '') . $in;
    }

    /** Space-separated CSS classes: letters, digits, "-" and "_", not starting with a digit; never a reserved class. */
    public static function cleanClasses(string $in, ?string &$error = null): string
    {
        $out = [];
        foreach (preg_split('/\s+/', trim($in)) ?: [] as $c) {
            if ($c === '') {
                continue;
            }
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_-]{0,39}$/', $c) || in_array(strtolower($c), self::RESERVED_CLASSES, true)) {
                $error = 'CSS class “' . mb_substr($c, 0, 40) . '” is not allowed (letters, digits, - and _ only; not a class the site uses itself).';
                return '';
            }
            $out[strtolower($c)] = $c;
        }
        if (count($out) > 6) {
            $error = 'Use at most 6 CSS classes.';
            return '';
        }
        return implode(' ', $out);
    }

    private static function plain(string $s, int $max): string
    {
        $s = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', strip_tags($s)));
        return mb_substr($s, 0, $max);
    }

    /**
     * One item from the editor, checked on the server.
     * @return array{0:array<string,mixed>,1:list<string>} clean row, errors
     */
    private static function cleanItem(array $in, array $refs, string $where): array
    {
        $err = [];
        $type = (string) ($in['type'] ?? '');
        if (!isset(self::TYPES[$type])) {
            return [[], [$where . ': unknown link type.']];
        }
        $row = ['type' => $type, 'url' => null, 'category_id' => null, 'page_id' => null, 'article_id' => null,
            'label' => self::plain((string) ($in['label'] ?? ''), 120), 'description' => self::plain((string) ($in['description'] ?? ''), 255) ?: null,
            'is_active' => !empty($in['is_active']) ? 1 : 0, 'new_tab' => !empty($in['new_tab']) ? 1 : 0,
            'visibility' => isset(self::VISIBILITY[(string) ($in['visibility'] ?? '')]) ? (string) $in['visibility'] : 'all'];
        $rawIcon = (string) ($in['icon'] ?? '');
        $row['icon'] = self::cleanIcon($rawIcon) ?: null;
        if (trim($rawIcon) !== '' && $row['icon'] === null) {
            $err[] = $where . ': the icon must be a Font Awesome name such as “house” or “fa-solid fa-newspaper”.';
        }
        $cls = self::cleanClasses((string) ($in['css_class'] ?? ''), $clsErr);
        if ($clsErr !== null) {
            $err[] = $where . ': ' . $clsErr;
        }
        $row['css_class'] = $cls !== '' ? $cls : null;
        $id = (int) ($in['target'] ?? 0);
        switch ($type) {
            case 'categories':
                $row['url'] = ($in['url'] ?? '') === 'subs' ? 'subs' : 'top';
                if (!empty($in['children'])) {
                    $err[] = $where . ': the automatic category list cannot hold sub-items (its categories are added for you).';
                }
                break;
            case 'category':
                // an item whose category was deleted keeps no target: it is saved, and never shown until one is chosen
                if ($id > 0 && !isset($refs['categories'][$id])) {
                    $err[] = $where . ': that category does not exist any more.';
                }
                $row['category_id'] = $id > 0 ? $id : null;
                if ($id <= 0 && empty($in['id'])) {
                    $err[] = $where . ': choose a category.';
                }
                break;
            case 'page':
                if ($id > 0 && !isset($refs['pages'][$id])) {
                    $err[] = $where . ': that page does not exist any more.';
                }
                $row['page_id'] = $id > 0 ? $id : null;
                if ($id <= 0 && empty($in['id'])) {
                    $err[] = $where . ': choose a page.';
                }
                break;
            case 'article':
                if ($id > 0 && !Database::scalar('SELECT 1 FROM articles WHERE id = :id', [':id' => $id])) {
                    $err[] = $where . ': that article does not exist any more.';
                }
                $row['article_id'] = $id > 0 ? $id : null;
                if ($id <= 0 && empty($in['id'])) {
                    $err[] = $where . ': choose an article.';
                }
                break;
            case 'external':
                $u = trim((string) ($in['url'] ?? ''));
                if (!self::safeExternal($u)) {
                    $err[] = $where . ': external links must be a full address starting with https:// (or mailto: / tel:).';
                }
                $row['url'] = $u;
                break;
            case 'action':
                $u = (string) ($in['url'] ?? '');
                if (!isset(self::ACTIONS[$u])) {
                    $err[] = $where . ': choose what the button does.';
                }
                $row['url'] = $u;
                break;
            default:
                $u = trim((string) ($in['url'] ?? ''));
                if (!self::safeInternal($u)) {
                    $err[] = $where . ': addresses on this site start with / (for example /contact-us.php or /category/india).';
                }
                $row['url'] = $u;
        }
        if ($row['label'] === '' && in_array($type, ['internal', 'external', 'action'], true)) {
            $err[] = $where . ': give the link a label.';
        }
        return [$row, $err];
    }

    // ================================================================== admin: reading

    /** Menus with their item counts and the locations that show them. */
    public static function menus(): array
    {
        $menus = Database::select('SELECT m.*, (SELECT COUNT(*) FROM nav_items n WHERE n.menu_id = m.id) AS items FROM nav_menus m ORDER BY m.name, m.id');
        $used = [];
        foreach (Database::select('SELECT a.menu_id, a.device, l.name FROM nav_assignments a JOIN nav_locations l ON l.id = a.location_id ORDER BY l.position, l.id') as $a) {
            $used[(int) $a['menu_id']][] = $a['name'] . ($a['device'] !== 'all' ? ' (' . (self::DEVICES[$a['device']] ?? $a['device']) . ')' : '');
        }
        return array_map(static fn (array $m): array => [
            'id' => (int) $m['id'], 'slug' => (string) $m['slug'], 'name' => (string) $m['name'], 'description' => (string) $m['description'],
            'is_active' => (int) $m['is_active'] === 1, 'max_visible' => (int) $m['max_visible'], 'rev' => (int) $m['rev'],
            'items' => (int) $m['items'], 'locations' => $used[(int) $m['id']] ?? [],
        ], $menus);
    }

    public static function menu(int $id): ?array
    {
        foreach (self::menus() as $m) {
            if ($m['id'] === $id) {
                return $m;
            }
        }
        return null;
    }

    /** The items of a menu for the editor, flat in tree order, with what each points to and whether it is shown. */
    public static function adminItems(int $menuId): array
    {
        return array_map(static function (array $r): array {
            $t = self::target($r);
            $name = match ((string) $r['type']) {
                'category' => $r['cat_name'] !== null ? (string) $r['cat_name'] : '',
                'page'     => $r['page_title'] !== null ? (string) $r['page_title'] : '',
                'article'  => $r['art_title'] !== null ? (string) $r['art_title'] : '',
                default    => '',
            };
            $problem = '';
            if ($t === null && $r['type'] !== 'categories') {
                $problem = match ((string) $r['type']) {
                    'category' => $r['cat_slug'] === null ? 'The category was deleted. Choose another or remove this item.' : 'The category is inactive, so readers do not see this item.',
                    'page'     => $r['page_slug'] === null ? 'The page was deleted. Choose another or remove this item.' : 'The page is not published, so readers do not see this item.',
                    'article'  => $r['art_slug'] === null ? 'The article was deleted. Choose another or remove this item.' : 'The article is not published, so readers do not see this item.',
                    default    => 'This link is not valid, so readers do not see it.',
                };
            }
            return [
                'id' => (int) $r['id'], 'parent_id' => (int) ($r['parent_id'] ?? 0), 'type' => (string) $r['type'], 'label' => (string) $r['label'],
                'url' => (string) ($r['url'] ?? ''), 'target' => (int) ($r['category_id'] ?? $r['page_id'] ?? $r['article_id'] ?? 0),
                'target_name' => $name, 'icon' => (string) ($r['icon'] ?? ''), 'description' => (string) ($r['description'] ?? ''),
                'css_class' => (string) ($r['css_class'] ?? ''), 'visibility' => (string) $r['visibility'],
                'is_active' => (int) $r['is_active'] === 1, 'new_tab' => (int) $r['new_tab'] === 1,
                'href' => $t['url'] ?? '', 'problem' => $problem,
            ];
        }, self::rows('n.menu_id = :m', [':m' => $menuId]));
    }

    /** Locations with their assignments. */
    public static function locations(): array
    {
        $out = [];
        foreach (Database::select('SELECT * FROM nav_locations ORDER BY position, id') as $l) {
            $out[(int) $l['id']] = ['id' => (int) $l['id'], 'slug' => (string) $l['slug'], 'name' => (string) $l['name'], 'description' => (string) $l['description'],
                'placement' => (string) $l['placement'], 'system' => (int) $l['is_system'] === 1, 'assign' => (object) []];
        }
        foreach (Database::select('SELECT location_id, device, menu_id FROM nav_assignments') as $a) {
            if (isset($out[(int) $a['location_id']])) {
                $out[(int) $a['location_id']]['assign']->{(string) $a['device']} = (int) $a['menu_id'];
            }
        }
        return array_values($out);
    }

    /** Categories for the editor (with hierarchy and whether readers can open them). */
    public static function categoryChoices(): array
    {
        return array_map(static fn (array $c): array => ['id' => (int) $c['id'], 'name' => (string) $c['name'], 'slug' => (string) $c['slug'],
            'parent' => (int) ($c['parent_id'] ?? 0), 'active' => (int) $c['is_active'] === 1, 'in_menu' => (int) $c['show_in_menu'] === 1],
            Database::select('SELECT id, name, slug, parent_id, is_active, show_in_menu FROM categories ORDER BY position, name'));
    }

    /** CMS pages for the editor. */
    public static function pageChoices(): array
    {
        return array_map(static fn (array $p): array => ['id' => (int) $p['id'], 'title' => (string) $p['title'], 'path' => Pages::path($p), 'public' => Pages::isPublic($p)],
            Database::select('SELECT id, slug, title, status, is_system, published_at FROM pages ORDER BY is_system DESC, title'));
    }

    // ================================================================== admin: writing

    public static function createMenu(string $name, string $description = ''): int
    {
        $name = self::plain($name, 80);
        if ($name === '') {
            throw new \RuntimeException('Give the menu a name.');
        }
        Database::execute('INSERT INTO nav_menus (slug, name, description, is_active, created_at, updated_at) VALUES (:s, :n, :d, 1, NOW(), NOW())',
            [':s' => self::uniqueSlug('nav_menus', $name), ':n' => $name, ':d' => self::plain($description, 255)]);
        self::flush();
        return Database::lastInsertId();
    }

    /** @param array{name?:string,description?:string,is_active?:bool,max_visible?:int} $d */
    public static function updateMenu(int $id, array $d): void
    {
        $m = Database::selectOne('SELECT * FROM nav_menus WHERE id = :id', [':id' => $id]);
        if ($m === null) {
            throw new \RuntimeException('That menu does not exist any more.');
        }
        $name = array_key_exists('name', $d) ? self::plain((string) $d['name'], 80) : (string) $m['name'];
        if ($name === '') {
            throw new \RuntimeException('Give the menu a name.');
        }
        Database::execute('UPDATE nav_menus SET name = :n, description = :d, is_active = :a, max_visible = :mx, updated_at = NOW() WHERE id = :id', [
            ':n' => $name,
            ':d' => array_key_exists('description', $d) ? self::plain((string) $d['description'], 255) : (string) $m['description'],
            ':a' => array_key_exists('is_active', $d) ? (!empty($d['is_active']) ? 1 : 0) : (int) $m['is_active'],
            ':mx' => array_key_exists('max_visible', $d) ? max(0, min(200, (int) $d['max_visible'])) : (int) $m['max_visible'],
            ':id' => $id,
        ]);
        self::flush();
    }

    /** A copy of a menu with all its items (not assigned anywhere). Returns the new menu id. */
    public static function duplicateMenu(int $id): int
    {
        $m = Database::selectOne('SELECT * FROM nav_menus WHERE id = :id', [':id' => $id]);
        if ($m === null) {
            throw new \RuntimeException('That menu does not exist any more.');
        }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $name = mb_substr((string) $m['name'], 0, 72) . ' (copy)';
            Database::execute('INSERT INTO nav_menus (slug, name, description, is_active, max_visible, created_at, updated_at) VALUES (:s, :n, :d, :a, :mx, NOW(), NOW())',
                [':s' => self::uniqueSlug('nav_menus', $name), ':n' => $name, ':d' => (string) $m['description'], ':a' => (int) $m['is_active'], ':mx' => (int) $m['max_visible']]);
            $new = Database::lastInsertId();
            $map = [];
            // parents before children, whatever the ids: repeat until every row is copied
            $pending = Database::select('SELECT * FROM nav_items WHERE menu_id = :m ORDER BY parent_id IS NOT NULL, id', [':m' => $id]);
            for ($guard = 0; $pending !== [] && $guard < self::MAX_DEPTH + 2; $guard++) {
                $next = [];
                foreach ($pending as $r) {
                    $p = (int) ($r['parent_id'] ?? 0);
                    if ($p > 0 && !isset($map[$p])) {
                        $next[] = $r;
                        continue;
                    }
                    Database::execute(
                        'INSERT INTO nav_items (menu, menu_id, parent_id, label, type, url, category_id, page_id, article_id, icon, description, css_class, visibility, is_active, new_tab, position, created_at)
                         VALUES (:menu, :mid, :p, :l, :t, :u, :c, :pg, :a, :i, :d, :cl, :v, :ac, :nt, :pos, NOW())',
                        [':menu' => 'm' . $new, ':mid' => $new, ':p' => $p > 0 ? $map[$p] : null, ':l' => $r['label'], ':t' => $r['type'], ':u' => $r['url'],
                         ':c' => $r['category_id'], ':pg' => $r['page_id'], ':a' => $r['article_id'], ':i' => $r['icon'], ':d' => $r['description'],
                         ':cl' => $r['css_class'], ':v' => $r['visibility'], ':ac' => $r['is_active'], ':nt' => $r['new_tab'], ':pos' => $r['position']]
                    );
                    $map[(int) $r['id']] = Database::lastInsertId();
                }
                $pending = $next;
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        self::flush();
        return $new;
    }

    /** Delete a menu and its items; the locations that showed it show nothing until another menu is assigned. */
    public static function deleteMenu(int $id): void
    {
        Database::execute('DELETE FROM nav_menus WHERE id = :id', [':id' => $id]);   // items and assignments cascade
        self::flush();
    }

    /**
     * Replace a menu's items with the editor's tree (nested: [{id?,type,label,url,target,…,children:[…]}]).
     * Everything is validated first; nothing is written when anything is wrong. $rev is the menu revision the editor
     * loaded: a menu saved in the meantime (another tab or person) is never overwritten.
     *
     * @return array{rev:int,items:list<array>}
     */
    public static function saveTree(int $menuId, array $tree, int $rev): array
    {
        $refs = [
            'categories' => array_flip(array_map('intval', array_column(Database::select('SELECT id FROM categories'), 'id'))),
            'pages' => array_flip(array_map('intval', array_column(Database::select('SELECT id FROM pages'), 'id'))),
        ];
        $existing = array_flip(array_map('intval', array_column(Database::select('SELECT id FROM nav_items WHERE menu_id = :m', [':m' => $menuId]), 'id')));
        $flat = [];
        $errors = [];
        $seen = [];
        $walk = static function (array $nodes, int $parentKey, int $depth, string $path) use (&$walk, &$flat, &$errors, &$seen, $refs, $existing): void {
            if ($depth > self::MAX_DEPTH) {
                $errors[] = 'The menu is nested too deeply.';
                return;
            }
            $sib = [];
            foreach (array_values($nodes) as $i => $n) {
                if (!is_array($n)) {
                    continue;
                }
                if (count($flat) >= self::MAX_ITEMS) {
                    $errors[] = 'A menu can hold at most ' . self::MAX_ITEMS . ' items.';
                    return;
                }
                $id = (int) ($n['id'] ?? 0);
                if ($id > 0 && !isset($existing[$id])) {
                    $id = 0;                               // an id of another menu (or a deleted item): saved as a new item
                }
                if ($id > 0 && isset($seen[$id])) {
                    $errors[] = 'An item appears twice in the menu.';   // would make a loop
                    continue;
                }
                if ($id > 0) {
                    $seen[$id] = true;
                }
                $where = '“' . (trim((string) ($n['label'] ?? '')) ?: ($path . ($i + 1))) . '”';
                [$row, $err] = self::cleanItem($n + ['id' => $id], $refs, $where);
                array_push($errors, ...$err);
                if ($row === []) {
                    continue;
                }
                $key = $row['type'] . ':' . ($row['category_id'] ?? $row['page_id'] ?? $row['article_id'] ?? strtolower(rtrim((string) $row['url'], '/')));
                if (isset($sib[$key]) && !str_ends_with($key, ':')) {
                    $errors[] = $where . ' appears twice at the same level.';
                }
                $sib[$key] = true;
                $k = count($flat);
                $flat[] = ['key' => $k, 'id' => $id, 'parent_key' => $parentKey, 'position' => ($i + 1) * 10, 'row' => $row];
                $walk(is_array($n['children'] ?? null) ? $n['children'] : [], $k, $depth + 1, $path . ($i + 1) . '.');
            }
        };
        $walk($tree, -1, 0, 'item ');
        if ($errors !== []) {
            throw new \InvalidArgumentException(implode("\n", array_values(array_unique($errors))));
        }

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $m = Database::selectOne('SELECT id, rev, legacy_key FROM nav_menus WHERE id = :id FOR UPDATE', [':id' => $menuId]);
            if ($m === null) {
                throw new \RuntimeException('That menu does not exist any more.');
            }
            if ((int) $m['rev'] !== $rev) {
                throw new \DomainException('This menu was changed in another tab or by someone else since you opened it. Reload it to see the changes (yours are not saved).');
            }
            $legacy = (string) ($m['legacy_key'] ?? '') !== '' ? (string) $m['legacy_key'] : 'm' . $menuId;
            $dbId = [];
            foreach ($flat as $f) {
                $r = $f['row'];
                $p = [':menu' => $legacy, ':mid' => $menuId, ':p' => $f['parent_key'] >= 0 ? $dbId[$f['parent_key']] : null, ':l' => $r['label'], ':t' => $r['type'],
                    ':u' => $r['url'], ':c' => $r['category_id'], ':pg' => $r['page_id'], ':a' => $r['article_id'], ':i' => $r['icon'], ':d' => $r['description'],
                    ':cl' => $r['css_class'], ':v' => $r['visibility'], ':ac' => $r['is_active'], ':nt' => $r['new_tab'], ':pos' => $f['position']];
                if ($f['id'] > 0) {
                    Database::execute('UPDATE nav_items SET menu = :menu, menu_id = :mid, parent_id = :p, label = :l, type = :t, url = :u, category_id = :c, page_id = :pg,
                        article_id = :a, icon = :i, description = :d, css_class = :cl, visibility = :v, is_active = :ac, new_tab = :nt, position = :pos, updated_at = NOW()
                        WHERE id = :id AND menu_id = :mid2', $p + [':id' => $f['id'], ':mid2' => $menuId]);
                    $dbId[$f['key']] = $f['id'];
                } else {
                    Database::execute('INSERT INTO nav_items (menu, menu_id, parent_id, label, type, url, category_id, page_id, article_id, icon, description, css_class, visibility, is_active, new_tab, position, created_at)
                        VALUES (:menu, :mid, :p, :l, :t, :u, :c, :pg, :a, :i, :d, :cl, :v, :ac, :nt, :pos, NOW())', $p);
                    $dbId[$f['key']] = Database::lastInsertId();
                }
            }
            $keep = array_values($dbId);
            $gone = array_values(array_diff(array_keys($existing), $keep));
            if ($gone !== []) {
                // children first is not needed: removed parents' children are removed too (they are not in the tree)
                Database::execute('DELETE FROM nav_items WHERE menu_id = :m AND id IN (' . implode(',', array_map('intval', $gone)) . ')', [':m' => $menuId]);
            }
            Database::execute('UPDATE nav_menus SET rev = rev + 1, updated_at = NOW() WHERE id = :id', [':id' => $menuId]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        self::flush();
        return ['rev' => $rev + 1, 'items' => self::adminItems($menuId)];
    }

    public static function createLocation(string $name, string $placement, string $description = ''): int
    {
        $name = self::plain($name, 80);
        if ($name === '') {
            throw new \RuntimeException('Give the location a name.');
        }
        if (!isset(self::PLACEMENTS[$placement])) {
            throw new \RuntimeException('Choose where the location appears.');
        }
        Database::execute('INSERT INTO nav_locations (slug, name, description, placement, is_system, position, created_at, updated_at)
                           VALUES (:s, :n, :d, :p, 0, :pos, NOW(), NOW())',
            [':s' => self::uniqueSlug('nav_locations', $name, '_'), ':n' => $name, ':d' => self::plain($description, 255), ':p' => $placement,
             ':pos' => (int) Database::scalar('SELECT COALESCE(MAX(position), 0) + 10 FROM nav_locations')]);
        self::flush();
        return Database::lastInsertId();
    }

    public static function updateLocation(int $id, string $name, string $placement, string $description): void
    {
        $l = Database::selectOne('SELECT * FROM nav_locations WHERE id = :id', [':id' => $id]);
        if ($l === null) {
            throw new \RuntimeException('That location does not exist any more.');
        }
        $name = self::plain($name, 80);
        if ($name === '') {
            throw new \RuntimeException('Give the location a name.');
        }
        if (!(int) $l['is_system'] && !isset(self::PLACEMENTS[$placement])) {
            throw new \RuntimeException('Choose where the location appears.');
        }
        Database::execute('UPDATE nav_locations SET name = :n, description = :d, placement = :p, updated_at = NOW() WHERE id = :id', [
            ':n' => $name, ':d' => self::plain($description, 255), ':p' => (int) $l['is_system'] ? (string) $l['placement'] : $placement, ':id' => $id]);
        self::flush();
    }

    /** Delete a location added by an admin (the theme's own locations stay; leave them empty to show nothing). */
    public static function deleteLocation(int $id): void
    {
        $l = Database::selectOne('SELECT is_system FROM nav_locations WHERE id = :id', [':id' => $id]);
        if ($l === null) {
            return;
        }
        if ((int) $l['is_system']) {
            throw new \RuntimeException('The theme’s own locations cannot be deleted. Remove their menu to show nothing there.');
        }
        Database::execute('DELETE FROM nav_locations WHERE id = :id', [':id' => $id]);
        self::flush();
    }

    /** Show a menu at a location (on all devices, or on one); $menuId 0 = show nothing there (for that device). */
    public static function assign(int $locationId, string $device, int $menuId): void
    {
        if (!isset(self::DEVICES[$device])) {
            throw new \RuntimeException('Unknown device.');
        }
        if (!Database::scalar('SELECT 1 FROM nav_locations WHERE id = :id', [':id' => $locationId])) {
            throw new \RuntimeException('That location does not exist any more.');
        }
        if ($menuId > 0 && !Database::scalar('SELECT 1 FROM nav_menus WHERE id = :id', [':id' => $menuId])) {
            throw new \RuntimeException('That menu does not exist any more.');
        }
        if ($menuId > 0) {
            Database::execute('INSERT INTO nav_assignments (location_id, device, menu_id, updated_at) VALUES (:l, :d, :m, NOW())
                               ON DUPLICATE KEY UPDATE menu_id = VALUES(menu_id), updated_at = NOW()', [':l' => $locationId, ':d' => $device, ':m' => $menuId]);
        } else {
            Database::execute('DELETE FROM nav_assignments WHERE location_id = :l AND device = :d', [':l' => $locationId, ':d' => $device]);
        }
        self::flush();
    }

    private static function uniqueSlug(string $table, string $name, string $sep = '-'): string
    {
        $base = trim((string) preg_replace('/[^a-z0-9]+/', $sep, strtolower((string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name))), $sep);
        $base = mb_substr($base !== '' ? $base : 'menu', 0, 50);
        $slug = $base;
        for ($n = 2; Database::scalar("SELECT 1 FROM $table WHERE slug = :s", [':s' => $slug]); $n++) {
            $slug = $base . $sep . $n;
        }
        return $slug;
    }
}
