<?php

declare(strict_types=1);

namespace App;

/**
 * Renders navigation locations (App\Nav) in the theme's markup. Every template uses these functions; none defines
 * links of its own.
 *
 *   bar()     the main menu bar (ul#tpMenu.tp-menu > li.mi; drop-downs nested without limit; "More" for what does
 *             not fit: assets/js/main.js → fitMenu)
 *   drawer()  the side menu (ul.drawer-nav; sub-menus open and close with a button)
 *   links()   footer columns (ul.ft-links; sub-items as a nested list)
 *   inline()  rows of plain links (utility bar, trending topics, legal links)
 *   bottom()  the phone bottom bar (icon + short label)
 *
 * When a location shows different menus on desktop, tablet and phone, each is printed once, wrapped in classes that
 * show it only on its devices (site.css: .nav-dev--desktop …). Items carry their visibility class (nv-*) and the
 * admin's own classes. The current page is marked with class "active" and aria-current="page".
 */
final class NavView
{
    private static int $uid = 0;

    /** What the current page is: its path (and query) and, on category pages, the category slug. */
    public static function ctx(array $seo = []): array
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        return ['path' => self::norm((string) parse_url($uri, PHP_URL_PATH)), 'query' => (string) parse_url($uri, PHP_URL_QUERY),
            'active' => (string) ($seo['active'] ?? '')];
    }

    // ------------------------------------------------------------------ locations

    /** Unique ids of the bar's drop-downs on this page (several bars and device variants can be on one page). */
    private static int $seq = 0;

    public static function bar(string $location, array $ctx): string
    {
        $h = '';
        $first = true;
        foreach (self::variants($location) as [$dev, $menu]) {
            $h .= '<ul class="tp-menu' . $dev . '"' . ($first ? ' id="tpMenu"' : '') . ' data-fit' . ($menu['max'] > 0 ? ' data-max="' . (int) $menu['max'] . '"' : '') . '>';
            foreach ($menu['items'] as $it) {
                if ($it['action'] === 'drawer') {
                    continue;
                }
                $kids = self::kids($it);
                $h .= '<li class="mi' . ($kids !== [] ? ' has-sub' : '') . self::cls($it) . '">' . self::a($it, $ctx, self::active($it, $ctx), '', false, true);
                if ($kids !== []) {
                    // An item with sub-items gets its drop-down indicator from the data, never from the label: the link
                    // still opens its page, the button beside it opens the sub-menu (touch screens, keyboard, screen readers).
                    $dropId = 'mi-drop-' . (++self::$seq);
                    $h .= '<button type="button" class="mi-tg" aria-expanded="false" aria-controls="' . $dropId . '">' . icon('chevron-down', 'cr')
                        . '<span class="sr-only">' . e($it['label']) . ': show the sub-menu</span></button>'
                        . self::drop($kids, $ctx, $dropId);
                }
                $h .= '</li>';
            }
            $h .= '<li class="tp-more" hidden><button type="button" class="tp-more-btn" aria-haspopup="true" aria-expanded="false">More ' . icon('chevron-down', 'cr') . '</button><div class="drop"></div></li></ul>';
            $first = false;
        }
        return $h;
    }

    public static function drawer(string $location, array $ctx): string
    {
        $h = '';
        foreach (self::variants($location) as [$dev, $menu]) {
            $h .= '<ul class="drawer-nav' . $dev . '">' . self::drawerItems($menu['items'], $ctx) . '</ul>';
        }
        return $h;
    }

    /** A footer column list. $extraLi: more list items to append (e.g. buttons). */
    public static function links(string $location, array $ctx, string $ulClass = 'ft-links', string $extraLi = ''): string
    {
        $h = '';
        foreach (self::variants($location) as $n => [$dev, $menu]) {
            $h .= '<ul class="' . e($ulClass) . $dev . '">' . self::footerItems($menu['items'], $ctx) . ($n === 0 ? $extraLi : '') . '</ul>';
        }
        return $h;
    }

    /** A row of links (children follow their parent in the same row). $liClass: class of each list item. */
    public static function inline(string $location, array $ctx, string $ulClass, string $liClass = '', string $before = ''): string
    {
        $h = '';
        foreach (self::variants($location) as $n => [$dev, $menu]) {
            $h .= '<ul class="' . e($ulClass) . $dev . '">' . ($n === 0 ? $before : '');
            foreach (self::flat($menu['items']) as $it) {
                if ($it['action'] === 'drawer') {
                    continue;
                }
                $h .= '<li class="' . trim($liClass . self::cls($it)) . '">' . self::a($it, $ctx, self::selfActive($it, $ctx)) . '</li>';
            }
            $h .= '</ul>';
        }
        return $h;
    }

    /** Only the list items (for a list the template opens itself, e.g. the utility bar next to the date). */
    public static function lis(string $location, array $ctx, string $liClass = ''): string
    {
        $h = '';
        foreach (self::variants($location) as [$dev, $menu]) {
            foreach (self::flat($menu['items']) as $it) {
                if ($it['action'] === 'drawer') {
                    continue;
                }
                $h .= '<li class="' . trim($liClass . self::cls($it) . $dev) . '">' . self::a($it, $ctx, self::selfActive($it, $ctx)) . '</li>';
            }
        }
        return $h;
    }

    /** Plain links (no list), e.g. the sign-in link of the utility bar. */
    public static function anchors(string $location, array $ctx, string $class): string
    {
        $h = '';
        foreach (self::variants($location) as [$dev, $menu]) {
            foreach (self::flat($menu['items']) as $it) {
                $h .= self::a($it, $ctx, self::selfActive($it, $ctx), trim($class . self::cls($it) . $dev));
            }
        }
        return $h;
    }

    public static function bottom(string $location, array $ctx): string
    {
        $h = '';
        $menuId = false;
        foreach (self::variants($location) as [$dev, $menu]) {
            $top = array_values(array_filter($menu['items'], static fn (array $i): bool => $i['visibility'] !== 'desktop'));
            if ($top === []) {
                continue;
            }
            $h .= '<ul class="bottom-nav-list' . $dev . '" style="--bn-n:' . count($top) . '">';
            foreach ($top as $it) {
                $on = $it['action'] === '' && self::selfActive($it, $ctx);
                $extra = '';
                if ($it['action'] === 'drawer') {
                    $extra = ($menuId ? '' : ' id="bnMenu"') . ' aria-controls="drawer" data-nav-action="drawer"';
                    $menuId = true;
                }
                $ico = $it['icon'] !== '' ? self::icon($it['icon']) : icon('chevron-right');
                $h .= '<li class="' . trim(self::cls($it)) . '"><a href="' . e($it['url']) . '"' . $extra . self::target($it) . ($on ? ' class="active" aria-current="page"' : '') . '>'
                    . $ico . '<span>' . e($it['label']) . '</span>' . self::newTabNote($it) . '</a></li>';
            }
            $h .= '</ul>';
        }
        return $h;
    }

    // ------------------------------------------------------------------ pieces

    /** @return list<array{0:string,1:array}> [device classes, menu] */
    private static function variants(string $location): array
    {
        $v = Nav::location($location);
        $out = [];
        foreach ($v as $x) {
            $all = count($x['devices']) === 3;
            $out[] = [$all ? '' : ' nav-dev' . implode('', array_map(static fn (string $d): string => ' nav-dev--' . $d, $x['devices'])), $x['menu']];
        }
        return $out;
    }

    private static function kids(array $it): array
    {
        return array_values(array_filter($it['children'], static fn (array $c): bool => $c['action'] !== 'drawer'));
    }

    /** A drop-down level of the bar: plain links, and a nested drop-down for items with children. */
    private static function drop(array $items, array $ctx, string $id = ''): string
    {
        $h = '<div class="drop sub"' . ($id !== '' ? ' id="' . $id . '"' : '') . '>';
        foreach ($items as $c) {
            $kids = self::kids($c);
            if ($kids === []) {
                $h .= self::a($c, $ctx, self::selfActive($c, $ctx), trim(self::cls($c)), true);
                continue;
            }
            $h .= '<div class="drop-item has-sub' . self::cls($c) . '">' . self::a($c, $ctx, self::active($c, $ctx), '', true) . self::drop($kids, $ctx) . '</div>';
        }
        return $h . '</div>';
    }

    private static function drawerItems(array $items, array $ctx): string
    {
        $h = '';
        foreach ($items as $it) {
            if ($it['action'] === 'drawer') {
                continue;
            }
            $kids = self::kids($it);
            if ($kids === []) {
                $h .= '<li class="' . trim(self::cls($it)) . '">' . self::a($it, $ctx, self::selfActive($it, $ctx)) . '</li>';
                continue;
            }
            $id = 'dn-sub-' . (++self::$uid);
            $open = self::active($it, $ctx);
            $h .= '<li class="dn-parent' . self::cls($it) . '"><div class="dn-row">' . self::a($it, $ctx, self::selfActive($it, $ctx))
                . '<button type="button" class="dn-toggle" aria-expanded="' . ($open ? 'true' : 'false') . '" aria-controls="' . $id . '">'
                . icon('chevron-down') . '<span class="sr-only">' . e($it['label']) . ': show or hide the sub-menu</span></button></div>'
                . '<ul class="drawer-sub" id="' . $id . '"' . ($open ? '' : ' hidden') . '>' . self::drawerItems($kids, $ctx) . '</ul></li>';
        }
        return $h;
    }

    private static function footerItems(array $items, array $ctx): string
    {
        $h = '';
        foreach ($items as $it) {
            if ($it['action'] === 'drawer') {
                continue;
            }
            $kids = self::kids($it);
            $h .= '<li class="' . trim(self::cls($it)) . '">' . self::footerLink($it, $ctx) . ($kids !== [] ? '<ul class="ft-sublinks">' . self::footerItems($kids, $ctx) . '</ul>' : '') . '</li>';
        }
        return $h;
    }

    /** A footer link: feed links get the feed icon, links that open a new tab say so. */
    private static function footerLink(array $it, array $ctx): string
    {
        $feed = (bool) preg_match('#/(feed(\.xml|\.json)?|rss\.xml|atom\.xml)$#', (string) parse_url($it['url'], PHP_URL_PATH));
        $on = self::isCurrent($it, $ctx);
        return '<a href="' . e($it['url']) . '"' . self::target($it) . ($on ? ' aria-current="page"' : '') . '>'
            . ($it['icon'] !== '' ? self::icon($it['icon'], 'ft-ic') : ($feed ? icon('rss', 'ft-ic') : '')) . e($it['label'])
            . ($it['new_tab'] || $it['external'] ? icon('arrow-up-right-from-square', 'ft-ext') : '') . self::newTabNote($it) . '</a>';
    }

    /** One link. $inDrop: a drop-down entry (description shown under the label). */
    private static function a(array $it, array $ctx, bool $active, string $class = '', bool $inDrop = false, bool $bar = false): string
    {
        $cls = trim($class . ($active ? ' active' : ''));
        $extra = $it['action'] === 'drawer' ? ' aria-controls="drawer" data-nav-action="drawer"' : '';
        $label = ($it['icon'] !== '' ? self::icon($it['icon'], 'nav-ic') : '') . '<span class="nav-l">' . e($it['label']) . '</span>';
        if ($inDrop && $it['description'] !== '') {
            $label .= '<span class="nav-desc">' . e($it['description']) . '</span>';
        }
        // aria-current: this very page; in the main bar also the current section (a category page or a story in it)
        $current = $active && (self::isCurrent($it, $ctx) || ($bar && $it['slug'] !== '' && $ctx['active'] === $it['slug']));
        return '<a href="' . e($it['url']) . '"' . ($cls !== '' ? ' class="' . e($cls) . '"' : '') . ($current ? ' aria-current="page"' : '')
            . (!$inDrop && $it['description'] !== '' ? ' title="' . e($it['description']) . '"' : '') . $extra . self::target($it) . '>' . $label . self::newTabNote($it) . '</a>';
    }

    private static function target(array $it): string
    {
        return $it['new_tab'] ? ' target="_blank" rel="noopener' . ($it['external'] ? ' noreferrer' : '') . '"' : ($it['external'] ? ' rel="noopener"' : '');
    }

    private static function newTabNote(array $it): string
    {
        return $it['new_tab'] ? '<span class="sr-only"> (opens in a new tab)</span>' : '';
    }

    /** Visibility and the admin's classes, with a leading space (or ''). */
    private static function cls(array $it): string
    {
        $v = $it['visibility'] !== 'all' ? ' nv-' . str_replace('_', '-', $it['visibility']) : '';
        return $v . ($it['class'] !== '' ? ' ' . e($it['class']) : '');
    }

    /** The site's own SVG when it has the icon, else Font Awesome (its stylesheet is loaded only then: header.php). */
    private static function icon(string $name, string $class = 'nav-ic'): string
    {
        if (Nav::builtinIcon($name)) {
            return icon($name, $class);
        }
        [$style, $n] = str_contains($name, ':') ? explode(':', $name, 2) : ['solid', $name];
        return '<i class="' . ($style === 'regular' ? 'fa-regular' : 'fa-solid') . ' fa-' . e($n) . ' ' . e($class) . '" aria-hidden="true"></i>';
    }

    private static function flat(array $items): array
    {
        $out = [];
        foreach ($items as $it) {
            $out[] = $it;
            array_push($out, ...self::flat($it['children']));
        }
        return $out;
    }

    // ------------------------------------------------------------------ current page

    private static function active(array $it, array $ctx): bool
    {
        if (self::selfActive($it, $ctx)) {
            return true;
        }
        foreach ($it['children'] as $c) {
            if (self::active($c, $ctx)) {
                return true;
            }
        }
        return false;
    }

    /** This item is the current page, or (a category) the section the current page belongs to. */
    private static function selfActive(array $it, array $ctx): bool
    {
        return self::isCurrent($it, $ctx) || ($it['action'] === '' && $it['slug'] !== '' && $ctx['active'] === $it['slug']);
    }

    /** The item's address is the current page (same path; and same query when the item has one). */
    private static function isCurrent(array $it, array $ctx): bool
    {
        if ($it['action'] !== '' || $it['external']) {
            return false;
        }
        $u = parse_url($it['url']);
        $host = (string) ($u['host'] ?? '');
        if ($host !== '' && strcasecmp($host, (string) parse_url(base_url(), PHP_URL_HOST)) !== 0) {
            return false;
        }
        $path = self::norm((string) ($u['path'] ?? '/'));
        $base = self::norm((string) parse_url(base_url(), PHP_URL_PATH));
        if ($base !== '' && str_starts_with($path, $base)) {
            $path = self::norm(substr($path, strlen($base)) ?: '/');
            $cur = str_starts_with($ctx['path'], $base) ? self::norm(substr($ctx['path'], strlen($base)) ?: '/') : $ctx['path'];
        } else {
            $cur = $ctx['path'];
        }
        if ($path !== $cur) {
            return false;
        }
        $q = (string) ($u['query'] ?? '');
        return $q === '' || $q === $ctx['query'];
    }

    /** "/about-us.php", "/about-us/" and "/about-us" are the same page; "/index.php" is the home page. */
    private static function norm(string $p): string
    {
        $p = rtrim(rawurldecode($p), '/');
        $p = (string) preg_replace('#\.php$#', '', $p);
        return $p === '/index' ? '' : $p;
    }
}
