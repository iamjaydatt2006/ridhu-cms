<?php

declare(strict_types=1);

use App\Database;

/*
 * Newsroom information architecture (navigation data only; no table or column changes).
 *
 *   1. Main menu: the automatic category list becomes the newsroom's sections in reading order, with related
 *      categories as drop-downs: India (Politics, Law & Justice), Cities (Chhatrapati Sambhajinagar, Bareilly,
 *      Mumbai, Other cities), World, Business, Technology, Sports, Entertainment, Education & Career (Jobs), Auto.
 *      Only existing, active categories are used; a drop-down entry needs at least one published story. Categories
 *      are not re-parented, so every category archive keeps its address and its stories. The desktop bar shows Home
 *      and eight sections, the rest under "More".
 *   2. Menu drawer: shows the main menu (one list of sections everywhere); its own links (search and the archives)
 *      move to a new location at the end of the drawer.
 *   3. Footer: "Editorial & Newsroom" (About, the editorial policy, corrections policy and editorial team pages, the
 *      authors, web stories), "Important Categories" (the main sections and the archives), a "Legal & Policies"
 *      column (the legal links, no longer repeated in the bottom bar) and "Contact & Support" (contact, advertise,
 *      RSS) in the contact column.
 *   4. Pages: Editorial Policy, Corrections Policy and Editorial Team are created as drafts (Admin → Pages). Their
 *      footer links appear once an editor publishes them; until then nothing about the newsroom's procedures is
 *      published on its behalf.
 *
 * Every step runs only while its menu is exactly as the navigation migration set it up (an admin who has edited a
 * menu keeps it), and only once. The category steps also need the sections above to cover every category the menu
 * shows today, so a site with other categories keeps its automatic list. Items keep their ids where they move. Before anything changes, the affected menus,
 * assignments and footer titles are saved in the setting nav_ia_snapshot; tools/newsroom-ia-rollback.php puts them
 * back.
 */
/**
 * The newsroom pages, written only from what this CMS does (the review workflow, bylines, dates, the corrections
 * log) and with the site's own contact details as placeholders. Editors review and publish them in Admin → Pages.
 * @return array<string,array{string,string,string}> slug => [title, meta description, body]
 */
$newsroomPages = static function (): array {
    return [
        'editorial-policy' => ['Editorial Policy', 'How {{site_name}} reports, credits and publishes news, and how stories are updated.',
            '<p>This page explains how {{site_name}} publishes news: who is responsible for a story, how we credit the people who worked on it, how we show when a story changes, and how to reach the newsroom.</p>'
            . '<h2>Who publishes our stories</h2>'
            . '<p>Every story on {{site_name}} is published by a member of our newsroom from a staff account. Only staff members who have been given publishing rights can make a story public; other contributors send their work to an editor for review, and the editor approves it or asks for changes. The newsroom is led by our Editor-in-Chief, listed on our <a href="/page/editorial-team">Editorial Team</a> page.</p>'
            . '<h2>Bylines</h2>'
            . '<p>Stories carry the names of the people who wrote or reported them. A name links to that person\'s author page, with their role and the stories they have written. When several people worked on a story, each of them is credited.</p>'
            . '<h2>Sources</h2>'
            . '<p>We attribute information to where it came from. When a story is based on material from another organisation, such as an agency report, an official statement or another publication, the story names that source.</p>'
            . '<h2>Dates and updates</h2>'
            . '<p>Every story shows when it was first published. When a story is changed after publication in a way that matters to readers, it also shows when it was last updated, and changes that affect the facts are explained in a note at the end of the story.</p>'
            . '<h2>Corrections</h2>'
            . '<p>When we get something wrong, we correct it and say so. Our <a href="/page/corrections-policy">Corrections Policy</a> explains how corrections are shown and how to tell us about an error.</p>'
            . '<h2>Advertising</h2>'
            . '<p>Advertisements on this site are labelled "Advertisement" and are shown separately from our stories.</p>'
            . '<h2>Contact the newsroom</h2>'
            . '<p>Questions about our reporting can be sent to {{setting:editorial_email}} or through our <a href="/contact-us.php">contact page</a>.</p>'],
        'corrections-policy' => ['Corrections Policy', 'How {{site_name}} corrects errors, how corrections are shown on stories and how to report a mistake.',
            '<p>{{site_name}} corrects errors as soon as we have confirmed them. This page explains how corrections are shown and how you can tell us about a mistake.</p>'
            . '<h2>How to report an error</h2>'
            . '<p>Email {{setting:editorial_email}} or use our <a href="/contact-us.php">contact page</a>. Please include the link to the story, the statement you believe is wrong and, if you can, a source for the correct information.</p>'
            . '<h2>How corrections are shown</h2>'
            . '<p>A story that has been changed in a way that matters to readers carries a note in its "Corrections and updates" section at the end of the story, with the date and time of the change. Each note says what kind of change it was:</p>'
            . '<ul><li><strong>Correction</strong>: a factual error was fixed.</li>'
            . '<li><strong>Clarification</strong>: the story was accurate but could be misunderstood, and we made it clearer.</li>'
            . '<li><strong>Update</strong>: new information was added after publication.</li></ul>'
            . '<p>Such a story also shows when it was last updated, next to the date it was first published. Small fixes that do not change the meaning of a story, such as spelling or formatting, may be made without a note.</p>'
            . '<h2>More about our standards</h2>'
            . '<p>Read our <a href="/page/editorial-policy">Editorial Policy</a> and meet the people on our <a href="/page/editorial-team">Editorial Team</a>.</p>'],
        'editorial-team' => ['Editorial Team', 'The editors and reporters of {{site_name}}, with links to their profiles and stories.',
            '<p>These are the people who report and edit {{site_name}}. Each name links to the person\'s author page, where you can read their role and the stories they have written.</p>'
            . '<p>{{newsroom_team}}</p>'
            . '<p>To contact the newsroom, write to {{setting:editorial_email}} or use our <a href="/contact-us.php">contact page</a>. Our <a href="/page/editorial-policy">Editorial Policy</a> and <a href="/page/corrections-policy">Corrections Policy</a> explain how we work.</p>'],
    ];
};

return [
    'description' => 'Newsroom navigation: grouped main menu, drawer, footer columns; editorial policy pages as drafts',
    'up' => static function () use ($newsroomPages): void {
        $tableExists = static fn (string $t): bool => (int) Database::scalar(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t', [':t' => $t]) > 0;
        if (!$tableExists('nav_menus') || !$tableExists('nav_locations') || !$tableExists('pages')) {
            return;                                             // navigation v2 or pages are not set up: nothing to reorganise
        }
        if ((int) Database::scalar("SELECT COUNT(*) FROM settings WHERE setting_key = 'nav_ia_snapshot'") > 0) {
            return;                                             // already ran (or was rolled back): never twice
        }
        $now = date('Y-m-d H:i:s');
        $menuId = static fn (string $slug): int => (int) Database::scalar('SELECT id FROM nav_menus WHERE slug = :s', [':s' => $slug]);
        $locId = static fn (string $slug): int => (int) Database::scalar('SELECT id FROM nav_locations WHERE slug = :s', [':s' => $slug]);
        $assigned = static fn (int $loc): int => (int) Database::scalar("SELECT menu_id FROM nav_assignments WHERE location_id = :l AND device = 'all'", [':l' => $loc]);
        $onlyAll = static fn (int $loc): bool => (int) Database::scalar("SELECT COUNT(*) FROM nav_assignments WHERE location_id = :l AND device <> 'all'", [':l' => $loc]) === 0;

        // what a menu holds, as comparable signatures: "type|target"; a built-in page counts the same as its address
        $sig = static function (int $menu): array {
            $out = [];
            foreach (Database::select('SELECT n.type, n.url, n.parent_id, n.is_active, p.slug AS pslug FROM nav_items n LEFT JOIN pages p ON p.id = n.page_id
                                        WHERE n.menu_id = :m ORDER BY n.position, n.id', [':m' => $menu]) as $r) {
                if ($r['parent_id'] !== null || (int) $r['is_active'] !== 1) {
                    return ['(edited)'];                        // nested or disabled items: an admin has worked on it
                }
                $t = (string) $r['type'];
                $u = (string) $r['url'];
                if ($t === 'internal' && preg_match('#^/([a-z-]+)\.php$#', $u, $m)) {
                    $t = 'page';
                    $u = $m[1];
                }
                $out[] = $t . '|' . ($t === 'page' ? ($r['pslug'] ?? $u) : $u);
            }
            return $out;
        };

        // categories by address: active ones, with their published story count
        $cats = [];
        foreach (Database::select("SELECT c.id, c.slug, (SELECT COUNT(*) FROM articles a WHERE a.category_id = c.id AND a.status = 'published') AS n
                                     FROM categories c WHERE c.is_active = 1") as $c) {
            $cats[(string) $c['slug']] = ['id' => (int) $c['id'], 'n' => (int) $c['n']];
        }
        // the sections, in order: [category slug, label ('' = the category's own name), drop-down entries]
        $sections = [
            ['india', '', [['politics', ''], ['law-justice', '']]],
            ['city', 'Cities', [['chhatrapati-sambhajinagar', ''], ['bareilly', ''], ['mumbai', ''], ['city', 'Other cities']]],
            ['world', '', []],
            ['business', '', []],
            ['technology', '', []],
            ['sports', '', []],
            ['entertainment', '', []],
            ['education-career', '', [['jobs', '']]],
            ['auto', '', []],
        ];

        $pages = [];
        foreach (Database::select('SELECT id, slug FROM pages') as $p) {
            $pages[(string) $p['slug']] = (int) $p['id'];
        }
        // the sections must cover every category the automatic list shows today, else a menu category would vanish
        $planned = [];
        foreach ($sections as [$slug, , $kids]) {
            $planned[$slug] = true;
            foreach ($kids as [$k]) {
                $planned[$k] = true;
            }
        }
        $shown = array_map('strval', array_column(Database::select('SELECT slug FROM categories WHERE is_active = 1 AND show_in_menu = 1 AND parent_id IS NULL'), 'slug'));
        $covered = $shown !== [] && array_diff($shown, array_keys($planned)) === [];

        // ---------------------------------------------------------------- which steps apply
        $main = $menuId('main-menu');
        $mainOn = $main > 0 && $sig($main) === ['internal|/', 'categories|subs'] && $covered && isset($cats['india'], $cats['world']);
        $drw = $menuId('mobile-drawer');
        $drwLoc = $locId('mobile_drawer');
        $drwDefault = ['internal|/', 'internal|/search', 'internal|/article/', 'internal|/category/', 'internal|/tag/', 'categories|top'];
        $drwSig = $drw > 0 ? $sig($drw) : [];
        $drwOn = $mainOn && $drwLoc > 0 && $assigned($drwLoc) === $drw && $onlyAll($drwLoc)
            && ($drwSig === $drwDefault || $drwSig === array_merge($drwDefault, ['internal|/web-stories/']));
        $fsec = $menuId('footer-sections');
        $fsecOn = $mainOn && $fsec > 0 && $sig($fsec) === ['categories|top', 'internal|/article/', 'internal|/category/', 'internal|/tag/'];
        $fco = $menuId('footer-company');
        $fcoOn = $fco > 0 && $sig($fco) === ['page|about-us', 'page|contact-us', 'page|advertise', 'internal|/web-stories/', 'internal|/feed.xml',
            'page|privacy-policy', 'page|terms-of-use', 'page|disclaimer'] && $locId('footer_contact') === 0;
        $flg = $menuId('footer-legal');
        $flgLoc = $locId('footer_legal');
        $flgOn = $fcoOn && $flg > 0 && $flgLoc > 0 && $assigned($flgLoc) === $flg && $onlyAll($flgLoc)
            && $sig($flg) === ['page|privacy-policy', 'page|terms-of-use', 'page|cookie-policy', 'page|disclaimer'];

        // ---------------------------------------------------------------- rollback snapshot (always written: marks the run)
        $touched = array_values(array_filter([$mainOn ? $main : 0, $drwOn ? $drw : 0, $fsecOn ? $fsec : 0, $fcoOn ? $fco : 0, $flgOn ? $flg : 0]));
        $in = $touched === [] ? '0' : implode(',', $touched);
        $titles = [];
        foreach (['ap_ft_t_company', 'ap_ft_t_sections', 'ap_ft_t_contact'] as $k) {
            $v = Database::scalar('SELECT setting_value FROM settings WHERE setting_key = :k', [':k' => $k]);
            $titles[$k] = $v === false || $v === null ? null : (string) $v;   // null = not set
        }
        $snapshot = [
            'at' => date('c'),
            'menus' => Database::select("SELECT id, slug, name, description, max_visible FROM nav_menus WHERE id IN ($in)"),
            'items' => Database::select("SELECT * FROM nav_items WHERE menu_id IN ($in) ORDER BY id"),
            'assignments' => Database::select('SELECT location_id, device, menu_id FROM nav_assignments WHERE location_id IN (:a, :b)', [':a' => $drwLoc, ':b' => $flgLoc]),
            'titles' => $titles,
            'created' => ['menus' => [], 'locations' => [], 'pages' => []],
        ];

        $pos = [];
        $item = static function (int $menu, ?int $parent, string $type, array $d) use ($now, &$pos): int {
            $k = $menu . ':' . (int) $parent;
            $pos[$k] = ($pos[$k] ?? 0) + 10;
            Database::execute('INSERT INTO nav_items (menu, menu_id, parent_id, label, type, url, category_id, page_id, visibility, is_active, new_tab, position, created_at)
                               VALUES (:menu, :m, :p, :l, :t, :u, :c, :pg, \'all\', 1, 0, :pos, :now)',
                [':menu' => 'm' . $menu, ':m' => $menu, ':p' => $parent, ':l' => $d['label'] ?? '', ':t' => $type, ':u' => $d['url'] ?? null,
                 ':c' => $d['category'] ?? null, ':pg' => $d['page'] ?? null, ':pos' => $d['position'] ?? $pos[$k], ':now' => $now]);
            return Database::lastInsertId();
        };
        $sectionItems = static function (int $menu, bool $withKids, int $startPos) use ($sections, $cats, $item, &$pos): void {
            $pos[$menu . ':0'] = $startPos;
            foreach ($sections as [$slug, $label, $kids]) {
                if (!isset($cats[$slug])) {
                    continue;
                }
                $parent = $item($menu, null, 'category', ['category' => $cats[$slug]['id'], 'label' => $label]);
                if (!$withKids) {
                    continue;
                }
                $real = array_filter($kids, static fn (array $k): bool => $k[0] !== $slug && isset($cats[$k[0]]) && $cats[$k[0]]['n'] > 0);
                foreach ($kids as [$kSlug, $kLabel]) {
                    // "Other cities": the parent's own category, only beside real city entries and when it has stories
                    $ok = isset($cats[$kSlug]) && $cats[$kSlug]['n'] > 0 && ($kSlug !== $slug || $real !== []);
                    if ($ok) {
                        $item($menu, $parent, 'category', ['category' => $cats[$kSlug]['id'], 'label' => $kLabel]);
                    }
                }
            }
        };
        $newMenu = static function (string $slug, string $name, string $desc) use ($now, &$snapshot): int {
            Database::execute('INSERT INTO nav_menus (slug, name, description, is_active, created_at, updated_at) VALUES (:s, :n, :d, 1, :t, :t2)',
                [':s' => $slug, ':n' => $name, ':d' => $desc, ':t' => $now, ':t2' => $now]);
            $id = Database::lastInsertId();
            $snapshot['created']['menus'][] = $id;
            return $id;
        };
        $newLocation = static function (string $slug, string $name, string $desc, string $placement, int $system, int $position) use ($now, &$snapshot): int {
            Database::execute('INSERT INTO nav_locations (slug, name, description, placement, is_system, position, created_at, updated_at) VALUES (:s, :n, :d, :p, :sys, :pos, :t, :t2)',
                [':s' => $slug, ':n' => $name, ':d' => $desc, ':p' => $placement, ':sys' => $system, ':pos' => $position, ':t' => $now, ':t2' => $now]);
            $id = Database::lastInsertId();
            $snapshot['created']['locations'][] = $id;
            return $id;
        };
        $assign = static function (int $loc, int $menu) use ($now): void {
            Database::execute("INSERT INTO nav_assignments (location_id, device, menu_id, updated_at) VALUES (:l, 'all', :m, :t)
                               ON DUPLICATE KEY UPDATE menu_id = VALUES(menu_id), updated_at = VALUES(updated_at)", [':l' => $loc, ':m' => $menu, ':t' => $now]);
        };

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            // ------------------------------------------------------------ 4. the newsroom pages (drafts)
            foreach ($newsroomPages() as $slug => [$title, $desc, $body]) {
                if (isset($pages[$slug])) {
                    continue;                                   // an existing page is never replaced
                }
                Database::execute("INSERT INTO pages (slug, title, meta_desc, excerpt, body, status, is_system, version, editor_mode, created_at)
                                   VALUES (:s, :t, :d, '', :b, 'draft', 0, 1, 'visual', :now)", [':s' => $slug, ':t' => $title, ':d' => $desc, ':b' => $body, ':now' => $now]);
                $pages[$slug] = Database::lastInsertId();
                $snapshot['created']['pages'][] = $pages[$slug];
            }

            // ------------------------------------------------------------ 1. main menu
            if ($mainOn) {
                Database::execute("DELETE FROM nav_items WHERE menu_id = :m AND type = 'categories'", [':m' => $main]);
                $sectionItems($main, true, 10);
                Database::execute('UPDATE nav_menus SET max_visible = 9, rev = rev + 1, updated_at = :t WHERE id = :m', [':t' => $now, ':m' => $main]);
            }
            // ------------------------------------------------------------ 2. drawer
            if ($drwOn) {
                Database::execute("DELETE FROM nav_items WHERE menu_id = :m AND (type = 'categories' OR (type = 'internal' AND url = '/'))", [':m' => $drw]);
                Database::execute("UPDATE nav_menus SET name = 'Menu drawer: more links', description = 'Search and the archives, at the end of the menu drawer (under the main menu).', rev = rev + 1, updated_at = :t WHERE id = :m",
                    [':t' => $now, ':m' => $drw]);
                $assign($drwLoc, $main);
                $assign($newLocation('drawer_more', 'Explore', 'At the end of the menu drawer, under the sections.', 'drawer_end', 0, 55), $drw);
            }
            // ------------------------------------------------------------ 3. footer
            if ($fsecOn) {
                Database::execute("DELETE FROM nav_items WHERE menu_id = :m AND type = 'categories'", [':m' => $fsec]);
                $sectionItems($fsec, false, 0);
                Database::execute("UPDATE nav_items SET position = position + 1000 WHERE menu_id = :m AND type = 'internal'", [':m' => $fsec]);   // archives after the sections
                Database::execute("UPDATE nav_menus SET name = 'Footer: important categories', rev = rev + 1, updated_at = :t WHERE id = :m", [':t' => $now, ':m' => $fsec]);
            }
            if ($fcoOn) {
                // contact, advertise and RSS move (same rows) to a new "Contact & Support" menu in the contact column
                $fct = $newMenu('footer-contact', 'Footer: contact & support', 'Links in the contact column of the footer.');
                $assign($newLocation('footer_contact', 'Footer contact & support', 'Links in the contact column of the footer, under the contact details.', 'builtin', 1, 85), $fct);
                $n = 0;
                foreach (Database::select('SELECT n.id, n.type, n.url, p.slug FROM nav_items n LEFT JOIN pages p ON p.id = n.page_id WHERE n.menu_id = :m ORDER BY n.position, n.id', [':m' => $fco]) as $r) {
                    $key = (string) ($r['slug'] ?? '') ?: (string) $r['url'];
                    if (in_array($key, ['contact-us', '/contact-us.php', 'advertise', '/advertise.php', '/feed.xml'], true)) {
                        Database::execute("UPDATE nav_items SET menu_id = :to, menu = :mk, position = :p WHERE id = :id", [':to' => $fct, ':mk' => 'm' . $fct, ':p' => ($n += 10), ':id' => (int) $r['id']]);
                    } elseif (in_array($key, ['privacy-policy', '/privacy-policy.php', 'terms-of-use', '/terms-of-use.php', 'disclaimer', '/disclaimer.php'], true)) {
                        Database::execute('DELETE FROM nav_items WHERE id = :id', [':id' => (int) $r['id']]);   // in the Legal & Policies column
                    }
                }
                // About Us, the newsroom pages, the authors, Web Stories
                Database::execute("UPDATE nav_items SET position = 10 WHERE menu_id = :m AND (page_id = :about OR url = '/about-us.php')", [':m' => $fco, ':about' => $pages['about-us'] ?? 0]);
                $pos[$fco . ':0'] = 10;
                foreach (['editorial-policy' => 'Editorial Policy', 'corrections-policy' => 'Corrections Policy', 'editorial-team' => 'Editorial Team'] as $slug => $label) {
                    if (isset($pages[$slug])) {
                        $item($fco, null, 'page', ['page' => $pages[$slug], 'label' => $label]);
                    }
                }
                $item($fco, null, 'internal', ['url' => '/author/', 'label' => 'Our Authors']);
                Database::execute("UPDATE nav_items SET position = 900 WHERE menu_id = :m AND url = '/web-stories/'", [':m' => $fco]);
                Database::execute("UPDATE nav_menus SET name = 'Footer: editorial & newsroom', rev = rev + 1, updated_at = :t WHERE id = :m", [':t' => $now, ':m' => $fco]);
            }
            if ($flgOn) {
                // the legal links become their own footer column instead of the bottom bar (shown once, not twice)
                $assign($newLocation('footer_policies', 'Legal & Policies', 'A footer column with the legal pages.', 'footer_column', 0, 88), $flg);
                Database::execute('DELETE FROM nav_assignments WHERE location_id = :l', [':l' => $flgLoc]);
            }
            // column titles (Appearance → Footer), unless an admin already chose their own
            foreach (['ap_ft_t_company' => [$fcoOn, 'Editorial & Newsroom'], 'ap_ft_t_sections' => [$fsecOn, 'Important Categories'], 'ap_ft_t_contact' => [$fcoOn, 'Contact & Support']] as $k => [$on, $v]) {
                if ($on && $titles[$k] === null) {
                    Database::execute('INSERT INTO settings (setting_key, setting_value) VALUES (:k, :v)', [':k' => $k, ':v' => $v]);
                }
            }
            Database::execute("INSERT INTO settings (setting_key, setting_value) VALUES ('nav_ia_snapshot', :v)",
                [':v' => (string) json_encode($snapshot + ['applied' => ['main' => $mainOn, 'drawer' => $drwOn, 'footer_sections' => $fsecOn, 'footer_company' => $fcoOn, 'footer_legal' => $flgOn]],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        App\Nav::flush();
        App\Settings::flush();
    },
];
