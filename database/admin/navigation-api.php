<?php

declare(strict_types=1);

/**
 * JSON endpoint of Admin → Navigation (navigation.js). Needs the "appearance" right (Website appearance: branding,
 * menus …); every POST needs the admin CSRF token (X-CSRF header). Everything is validated by App\Nav on the server;
 * nothing the browser sends is trusted. Answers {ok:true,…} or {ok:false,error}.
 *
 *   GET  state                                         menus, locations, categories, pages, the option lists
 *   GET  items            menu                         a menu's items (flat, with what each points to and problems)
 *   POST menu_create      name, description
 *   POST menu_update      menu, name, description, is_active, max_visible
 *   POST menu_duplicate   menu
 *   POST menu_delete      menu
 *   POST menu_save        menu, rev, tree (nested items)   409 when the menu changed since rev, 422 with the problems
 *   POST location_create  name, placement, description
 *   POST location_update  location, name, placement, description
 *   POST location_delete  location                      (only locations added by admins)
 *   POST assign           location, device (all|desktop|tablet|mobile), menu (0 = show nothing)
 */

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Nav;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$out = static function (array $d, int $code = 200): never {
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
$fail = static function (string $msg, int $code = 400) use ($out): never {
    $out(['ok' => false, 'error' => $msg], $code);
};

if (!Auth::check() || !Auth::can('appearance')) {
    $fail('You do not have the right to change the website’s menus (Website appearance).', 403);
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$raw = $method === 'POST' ? (string) file_get_contents('php://input', false, null, 0, 4_000_000) : '';
$in = $method === 'POST' ? (json_decode($raw, true) ?: $_POST) : $_GET;
$in = is_array($in) ? $in : [];
$action = (string) ($in['action'] ?? $_GET['action'] ?? '');
if ($method === 'POST' && !csrf_verify((string) ($_SERVER['HTTP_X_CSRF'] ?? ($in['_csrf'] ?? '')))) {
    $fail('Your session expired. Reload the page and try again (nothing was saved).', 419);
}
session_write_close();
$post = static function () use ($method, $fail): void {
    if ($method !== 'POST') {
        $fail('POST only.', 405);
    }
};
$int = static fn (string $k): int => (int) ($in[$k] ?? 0);

try {
    switch ($action) {
        case 'state':
            $out(['ok' => true, 'menus' => Nav::menus(), 'locations' => Nav::locations(), 'categories' => Nav::categoryChoices(), 'pages' => Nav::pageChoices(),
                'types' => Nav::TYPES, 'actions' => Nav::ACTIONS, 'lists' => Nav::CATEGORY_LISTS, 'visibility' => Nav::VISIBILITY, 'devices' => Nav::DEVICES, 'placements' => Nav::PLACEMENTS,
                'site' => rtrim(base_url(), '/')]);
        case 'items':
            $m = Nav::menu($int('menu'));
            if ($m === null) {
                $fail('That menu does not exist any more.', 404);
            }
            $out(['ok' => true, 'menu' => $m, 'items' => Nav::adminItems($m['id'])]);
        case 'menu_create':
            $post();
            $id = Nav::createMenu((string) ($in['name'] ?? ''), (string) ($in['description'] ?? ''));
            $out(['ok' => true, 'id' => $id, 'menus' => Nav::menus()]);
        case 'menu_update':
            $post();
            Nav::updateMenu($int('menu'), array_intersect_key($in, array_flip(['name', 'description', 'is_active', 'max_visible'])));
            $out(['ok' => true, 'menus' => Nav::menus()]);
        case 'menu_duplicate':
            $post();
            $id = Nav::duplicateMenu($int('menu'));
            $out(['ok' => true, 'id' => $id, 'menus' => Nav::menus()]);
        case 'menu_delete':
            $post();
            Nav::deleteMenu($int('menu'));
            $out(['ok' => true, 'menus' => Nav::menus(), 'locations' => Nav::locations()]);
        case 'menu_save':
            $post();
            $tree = $in['tree'] ?? null;
            if (!is_array($tree)) {
                $fail('Nothing to save.', 422);
            }
            $r = Nav::saveTree($int('menu'), $tree, $int('rev'));
            $out(['ok' => true, 'rev' => $r['rev'], 'items' => $r['items'], 'menus' => Nav::menus()]);
        case 'location_create':
            $post();
            $id = Nav::createLocation((string) ($in['name'] ?? ''), (string) ($in['placement'] ?? ''), (string) ($in['description'] ?? ''));
            $out(['ok' => true, 'id' => $id, 'locations' => Nav::locations()]);
        case 'location_update':
            $post();
            Nav::updateLocation($int('location'), (string) ($in['name'] ?? ''), (string) ($in['placement'] ?? ''), (string) ($in['description'] ?? ''));
            $out(['ok' => true, 'locations' => Nav::locations()]);
        case 'location_delete':
            $post();
            Nav::deleteLocation($int('location'));
            $out(['ok' => true, 'locations' => Nav::locations()]);
        case 'assign':
            $post();
            Nav::assign($int('location'), (string) ($in['device'] ?? ''), $int('menu'));
            $out(['ok' => true, 'locations' => Nav::locations(), 'menus' => Nav::menus()]);
    }
    $fail('Unknown action.', 404);
} catch (\DomainException $e) {
    $fail($e->getMessage(), 409);
} catch (\PDOException $e) {                  // a database error is not a message for the browser (SQL, table names)
    error_log('[navigation-api] ' . $action . ': ' . $e->getMessage());
    $fail('The database did not answer. Nothing was saved; try again.', 503);
} catch (\InvalidArgumentException | \RuntimeException $e) {
    $fail($e->getMessage(), 422);
} catch (\Throwable $e) {
    error_log('[navigation-api] ' . $action . ': ' . $e->getMessage());
    $fail('Something went wrong on the server. Nothing was saved; try again.', 500);
}
