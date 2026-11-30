<?php

declare(strict_types=1);

use App\Database;

/*
 * Navigation v2 (App\Nav): any number of menus, nested items, and locations the menus are assigned to (per device).
 *
 *   nav_menus        a named menu (enabled / disabled, how many items the desktop bar shows before "More")
 *   nav_locations    a place on the site that shows a menu (built-in: header bar, drawer, footer columns …; admins
 *                    can add their own and choose where they appear)
 *   nav_assignments  which menu a location shows, for all devices or separately for desktop, tablet and mobile
 *   nav_items        (existing table, extended) every link: menu_id, unlimited parent / child nesting, links to
 *                    categories, pages and articles by id (their names and addresses follow them), icon,
 *                    description, CSS class, device visibility
 *
 * Additive and idempotent: three new tables and new columns on nav_items; nothing is dropped or rewritten. Existing
 * menu items keep their ids and are moved into the menu that matches their old place. On the first run the site's
 * current navigation is written into menus exactly as readers see it today (the header categories, the drawer, the
 * footer columns, the bottom bar on phones, the utility bar, the trending topics), so every address stays the same.
 * Where the old code listed the menu categories by itself, the menu gets the item "All menu categories", which does
 * the same (new categories, the "Show in menu" switch and the category order keep working).
 * Before anything changes, the old menu rows and the trending topics setting are saved in the setting
 * nav_v1_snapshot; tools/nav-rollback.php puts them back.
 */
return [
    'description' => 'Navigation: menus, locations, device assignments, nested items linked to categories, pages and articles',
    'up' => static function (): void {
        $T = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $colExists = static fn (string $t, string $c): bool => (int) Database::scalar(
            'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = :t AND column_name = :c', [':t' => $t, ':c' => $c]) > 0;
        $keyExists = static fn (string $t, string $k): bool => (int) Database::scalar(
            'SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = :t AND index_name = :k', [':t' => $t, ':k' => $k]) > 0;
        $fkExists = static fn (string $t, string $k): bool => (int) Database::scalar(
            "SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = :t AND constraint_name = :k AND constraint_type = 'FOREIGN KEY'", [':t' => $t, ':k' => $k]) > 0;
        $tableExists = static fn (string $t): bool => (int) Database::scalar(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t', [':t' => $t]) > 0;

        // the table of navigation v1 (Upgrade::workflow), in case this database never had it
        Database::execute("CREATE TABLE IF NOT EXISTS nav_items (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            menu VARCHAR(20) NOT NULL DEFAULT 'header',
            parent_id BIGINT UNSIGNED NULL,
            label VARCHAR(80) NOT NULL,
            type VARCHAR(20) NOT NULL DEFAULT 'internal',
            url VARCHAR(500) NULL,
            category_id BIGINT UNSIGNED NULL,
            position INT NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            new_tab TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NULL,
            KEY idx_menu_order (menu, parent_id, position, id),
            CONSTRAINT fk_nav_parent FOREIGN KEY (parent_id) REFERENCES nav_items (id) ON DELETE CASCADE,
            CONSTRAINT fk_nav_category FOREIGN KEY (category_id) REFERENCES categories (id) ON DELETE SET NULL
        )" . $T);

        Database::execute("CREATE TABLE IF NOT EXISTS nav_menus (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            slug VARCHAR(60) NOT NULL,
            name VARCHAR(80) NOT NULL,
            description VARCHAR(255) NOT NULL DEFAULT '',
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            max_visible SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            legacy_key VARCHAR(20) NULL,
            rev INT UNSIGNED NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_nav_menu_slug (slug)
        )" . $T);
        Database::execute("CREATE TABLE IF NOT EXISTS nav_locations (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            slug VARCHAR(60) NOT NULL,
            name VARCHAR(80) NOT NULL,
            description VARCHAR(255) NOT NULL DEFAULT '',
            placement VARCHAR(30) NOT NULL DEFAULT 'none',
            is_system TINYINT(1) NOT NULL DEFAULT 0,
            position INT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_nav_location_slug (slug)
        )" . $T);
        Database::execute("CREATE TABLE IF NOT EXISTS nav_assignments (
            location_id BIGINT UNSIGNED NOT NULL,
            device VARCHAR(10) NOT NULL DEFAULT 'all',
            menu_id BIGINT UNSIGNED NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (location_id, device),
            KEY idx_nav_assign_menu (menu_id),
            CONSTRAINT fk_nav_assign_location FOREIGN KEY (location_id) REFERENCES nav_locations (id) ON DELETE CASCADE,
            CONSTRAINT fk_nav_assign_menu FOREIGN KEY (menu_id) REFERENCES nav_menus (id) ON DELETE CASCADE
        )" . $T);

        foreach ([
            'menu_id'     => 'BIGINT UNSIGNED NULL AFTER menu',
            'page_id'     => 'INT UNSIGNED NULL AFTER category_id',
            'article_id'  => 'BIGINT UNSIGNED NULL AFTER page_id',
            'icon'        => 'VARCHAR(60) NULL',
            'description' => 'VARCHAR(255) NULL',
            'css_class'   => 'VARCHAR(120) NULL',
            'visibility'  => "VARCHAR(16) NOT NULL DEFAULT 'all'",
        ] as $col => $def) {
            if (!$colExists('nav_items', $col)) {
                Database::execute("ALTER TABLE nav_items ADD COLUMN `$col` $def");
            }
        }
        // a label may be empty now: a linked category, page or article then shows its own (current) name
        Database::execute("ALTER TABLE nav_items MODIFY label VARCHAR(120) NOT NULL DEFAULT ''");
        if (!$keyExists('nav_items', 'idx_nav_menu_tree')) {
            Database::execute('ALTER TABLE nav_items ADD KEY idx_nav_menu_tree (menu_id, parent_id, position, id)');
        }
        if (!$fkExists('nav_items', 'fk_nav_menu')) {
            Database::execute('ALTER TABLE nav_items ADD CONSTRAINT fk_nav_menu FOREIGN KEY (menu_id) REFERENCES nav_menus (id) ON DELETE CASCADE');
        }
        if (!$fkExists('nav_items', 'fk_nav_page') && $tableExists('pages')) {
            Database::execute('ALTER TABLE nav_items ADD CONSTRAINT fk_nav_page FOREIGN KEY (page_id) REFERENCES pages (id) ON DELETE SET NULL');
        }
        if (!$fkExists('nav_items', 'fk_nav_article')) {
            Database::execute('ALTER TABLE nav_items ADD CONSTRAINT fk_nav_article FOREIGN KEY (article_id) REFERENCES articles (id) ON DELETE SET NULL');
        }

        // ---------------------------------------------------------------- the site's current navigation (first run)
        if ((int) Database::scalar('SELECT COUNT(*) FROM nav_menus') > 0) {
            return;                                        // already set up: never seeded twice
        }
        $setting = static fn (string $k): string => (string) (Database::scalar('SELECT setting_value FROM settings WHERE setting_key = :k', [':k' => $k]) ?? '');
        // rollback snapshot: the menu rows as they were, and the trending topics setting
        if ((int) Database::scalar("SELECT COUNT(*) FROM settings WHERE setting_key = 'nav_v1_snapshot'") === 0) {
            Database::execute("INSERT INTO settings (setting_key, setting_value) VALUES ('nav_v1_snapshot', :v)", [':v' => (string) json_encode([
                'at' => date('c'), 'items' => Database::select('SELECT * FROM nav_items ORDER BY id'), 'trending_tags' => $setting('trending_tags'),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        }

        $now = date('Y-m-d H:i:s');
        $menu = static function (string $slug, string $name, string $desc, ?string $legacy = null) use ($now): int {
            Database::execute('INSERT INTO nav_menus (slug, name, description, is_active, legacy_key, created_at, updated_at) VALUES (:s, :n, :d, 1, :l, :t, :t2)',
                [':s' => $slug, ':n' => $name, ':d' => $desc, ':l' => $legacy, ':t' => $now, ':t2' => $now]);
            return Database::lastInsertId();
        };
        $pos = [];
        $item = static function (int $menuId, string $type, array $d) use ($now, &$pos): int {
            $parent = $d['parent'] ?? null;
            $k = $menuId . ':' . (int) $parent;
            $pos[$k] = ($pos[$k] ?? 0) + 10;
            Database::execute(
                'INSERT INTO nav_items (menu, menu_id, parent_id, label, type, url, category_id, page_id, icon, visibility, is_active, new_tab, position, created_at)
                 VALUES (:menu, :mid, :p, :l, :type, :u, :c, :pg, :i, :v, 1, 0, :pos, :t)',
                [':menu' => $d['legacy'] ?? ('m' . $menuId), ':mid' => $menuId, ':p' => $parent, ':l' => $d['label'] ?? '', ':type' => $type, ':u' => $d['url'] ?? null,
                 ':c' => $d['category'] ?? null, ':pg' => $d['page'] ?? null, ':i' => $d['icon'] ?? null, ':v' => $d['visibility'] ?? 'all', ':pos' => $pos[$k], ':t' => $now]
            );
            return Database::lastInsertId();
        };
        $pages = [];
        if ($tableExists('pages')) {
            foreach (Database::select('SELECT id, slug FROM pages') as $p) {
                $pages[(string) $p['slug']] = (int) $p['id'];
            }
        }
        // a built-in page as a page item (it keeps its address, /about-us.php …), else the same address as a path
        $pageLink = static function (int $menuId, string $label, string $slug, array $extra = []) use ($item, $pages): int {
            return isset($pages[$slug])
                ? $item($menuId, 'page', ['label' => $label, 'page' => $pages[$slug]] + $extra)
                : $item($menuId, 'internal', ['label' => $label, 'url' => '/' . $slug . '.php'] + $extra);
        };
        $legacyRows = static fn (string $key): int => (int) Database::scalar('SELECT COUNT(*) FROM nav_items WHERE menu = :m AND menu_id IS NULL', [':m' => $key]);
        $adopt = static function (string $key, int $menuId): void {
            Database::execute('UPDATE nav_items SET menu_id = :id WHERE menu = :m AND menu_id IS NULL', [':id' => $menuId, ':m' => $key]);
        };

        // 1. main menu (header bar): Home, then the menu items or, as before, the menu categories with their sub-categories
        $main = $menu('main-menu', 'Main menu', 'The bar under the masthead. Items that do not fit move into “More”.', 'header');
        if ($legacyRows('header') > 0) {
            $adopt('header', $main);
            $home = $item($main, 'internal', ['label' => 'Home', 'url' => '/', 'legacy' => 'header']);
            Database::execute('UPDATE nav_items SET position = 0 WHERE id = :h', [':h' => $home]);   // Home stays first, as before
        } else {
            // as before: every menu category with its sub-categories, following Admin → Categories (new ones included)
            $item($main, 'internal', ['label' => 'Home', 'url' => '/', 'legacy' => 'header']);
            $item($main, 'categories', ['url' => 'subs', 'legacy' => 'header']);
        }
        // 2. footer "Sections" column: the items or the menu categories, then the archive links that always followed
        $fsec = $menu('footer-sections', 'Footer: sections', 'The sections column of the footer.', 'footer');
        if ($legacyRows('footer') > 0) {
            $adopt('footer', $fsec);
            $pos[$fsec . ':0'] = (int) Database::scalar('SELECT COALESCE(MAX(position), 0) FROM nav_items WHERE menu_id = :m AND parent_id IS NULL', [':m' => $fsec]);
        } else {
            $item($fsec, 'categories', ['url' => 'top', 'legacy' => 'footer']);
        }
        foreach ([['All articles', '/article/'], ['All categories', '/category/'], ['All topics', '/tag/']] as [$l, $u]) {
            $item($fsec, 'internal', ['label' => $l, 'url' => $u, 'legacy' => 'footer', 'parent' => null]);
        }
        // 3. footer "Company" column and 4. the bottom bar links
        $fco = $menu('footer-company', 'Footer: company', 'The company column of the footer.', 'company');
        if ($legacyRows('company') > 0) {
            $adopt('company', $fco);
        } else {
            foreach ([['About Us', 'about-us'], ['Contact Us', 'contact-us'], ['Advertise', 'advertise']] as [$l, $s]) { $pageLink($fco, $l, $s, ['legacy' => 'company']); }
            $item($fco, 'internal', ['label' => 'Web Stories', 'url' => '/web-stories/', 'legacy' => 'company']);
            $item($fco, 'internal', ['label' => 'RSS Feed', 'url' => '/feed.xml', 'legacy' => 'company']);
            foreach ([['Privacy Policy', 'privacy-policy'], ['Terms of Use', 'terms-of-use'], ['Disclaimer', 'disclaimer']] as [$l, $s]) { $pageLink($fco, $l, $s, ['legacy' => 'company']); }
        }
        $flg = $menu('footer-legal', 'Footer: legal links', 'The links in the bottom bar of the footer.', 'legal');
        if ($legacyRows('legal') > 0) {
            $adopt('legal', $flg);
        } else {
            foreach ([['Privacy Policy', 'privacy-policy'], ['Terms of Use', 'terms-of-use'], ['Cookie Policy', 'cookie-policy'], ['Disclaimer', 'disclaimer']] as [$l, $s]) { $pageLink($flg, $l, $s, ['legacy' => 'legal']); }
        }
        // 5. the drawer (phones, and the ☰ button on wider screens)
        $drw = $menu('mobile-drawer', 'Menu drawer', 'The side menu opened with ☰ (all screen sizes) and “Menu” on phones.');
        foreach ([['Home', '/'], ['Search', '/search'], ['All articles', '/article/'], ['All categories', '/category/'], ['All topics', '/tag/']] as [$l, $u]) {
            $item($drw, 'internal', ['label' => $l, 'url' => $u]);
        }
        $item($drw, 'categories', ['url' => 'top']);
        if ($tableExists('web_stories') && (int) Database::scalar("SELECT COUNT(*) FROM web_stories WHERE status = 'published'") > 0) {
            $item($drw, 'internal', ['label' => 'Web Stories', 'url' => '/web-stories/']);
        }
        // 6. the bottom bar on phones
        $bot = $menu('mobile-bottom-bar', 'Phone bottom bar', 'The bar fixed at the bottom of the screen on phones (icons with short labels).');
        $item($bot, 'internal', ['label' => 'Home', 'url' => '/', 'icon' => 'home']);
        $pageLink($bot, 'About', 'about-us', ['icon' => 'info']);
        $item($bot, 'internal', ['label' => 'Stories', 'url' => '/web-stories/', 'icon' => 'stories']);
        $pageLink($bot, 'Contact', 'contact-us', ['icon' => 'phone']);
        $item($bot, 'action', ['label' => 'Menu', 'url' => 'drawer', 'icon' => 'menu']);
        // 7. the utility bar above the masthead
        $utl = $menu('utility-links', 'Utility links', 'Small links in the bar above the masthead.');
        $item($utl, 'internal', ['label' => 'Web Stories', 'url' => '/web-stories/', 'visibility' => 'hide_mobile']);
        $item($utl, 'internal', ['label' => 'RSS', 'url' => '/feed.xml', 'visibility' => 'hide_mobile']);
        $acc = $menu('account-links', 'Account link', 'The sign-in link at the right of the utility bar.');
        $item($acc, 'internal', ['label' => 'Sign In', 'url' => '/admin/login.php']);
        // 8. trending topics (were Settings → trending_tags): searches for each topic
        $tags = array_values(array_filter(array_map('trim', explode(',', $setting('trending_tags')))));
        $trd = $menu('trending-topics', 'Trending', 'The trending topics row under the main menu (its name is shown as the row label).');
        foreach ($tags as $t) {
            $item($trd, 'internal', ['label' => mb_substr($t, 0, 120), 'url' => '/search?q=' . urlencode($t)]);   // exactly the address the old header used
        }

        // ---------------------------------------------------------------- locations and what they show
        $loc = static function (string $slug, string $name, string $desc, int $pos, string $placement = 'builtin', int $system = 1) use ($now): int {
            Database::execute('INSERT INTO nav_locations (slug, name, description, placement, is_system, position, created_at, updated_at) VALUES (:s, :n, :d, :p, :sys, :pos, :t, :t2)',
                [':s' => $slug, ':n' => $name, ':d' => $desc, ':p' => $placement, ':sys' => $system, ':pos' => $pos, ':t' => $now, ':t2' => $now]);
            return Database::lastInsertId();
        };
        $assign = static function (int $locId, int $menuId) use ($now): void {
            Database::execute("INSERT INTO nav_assignments (location_id, device, menu_id, updated_at) VALUES (:l, 'all', :m, :t)", [':l' => $locId, ':m' => $menuId, ':t' => $now]);
        };
        $assign($loc('primary', 'Primary header', 'The main menu bar under the masthead (desktop and tablet; a scrolling strip on phones).', 10), $main);
        $l = $loc('secondary', 'Secondary navigation', 'The row under the main menu. The menu’s name is shown as its label.', 20);
        if ($tags !== []) { $assign($l, $trd); }
        $loc('breaking', 'Breaking news navigation', 'A row of links under the breaking news ticker.', 30);
        $assign($loc('utility', 'Utility navigation', 'Links in the thin bar above the masthead.', 40), $utl);
        $assign($loc('utility_account', 'Utility: account', 'The link at the right end of the utility bar.', 45), $acc);
        $assign($loc('mobile_drawer', 'Menu drawer', 'The side menu (☰).', 50), $drw);
        $assign($loc('mobile_bottom', 'Phone bottom bar', 'The bar at the bottom of the screen on phones. Items with an icon look best.', 60), $bot);
        $assign($loc('footer_sections', 'Footer categories', 'The sections column of the footer.', 70), $fsec);
        $assign($loc('footer_company', 'Footer navigation', 'The company column of the footer.', 80), $fco);
        $assign($loc('footer_legal', 'Footer legal', 'The links in the bottom bar of the footer.', 90), $flg);
    },
];
