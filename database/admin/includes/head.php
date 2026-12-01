<?php
declare(strict_types=1);

defined('APP_ROOT') || exit;   // a page fragment: only included by admin pages (after includes/guard.php)

/**
 * Admin layout — top half: sidebar navigation + top header, opens .content.
 * Pages set $adminTitle and $adminActive before including this file.
 *
 * Navigation is defined once in $nav below (group → items). Every item keeps
 * its original route and permission check; rendering, icons (Font Awesome 6,
 * self-hosted in assets/vendor/fontawesome) and states are handled here.
 *
 * @var string $adminTitle
 * @var string $adminActive
 */
// The signed-in account. Named $adminMe (never $u, $user…): this file is included into pages that load another person's
// record (author-view.php, reporter-edit.php…) and must not overwrite their variables.
$adminMe     = App\Auth::user() ?? ['name' => 'Admin', 'role' => 'admin'];
$adminTitle  = $adminTitle ?? 'Dashboard';
$adminActive = $adminActive ?? 'dashboard';
$role        = (string) ($adminMe['role'] ?? 'admin');
$isReporter  = in_array($role, ['reporter', 'author'], true);
$isAdmin     = $role === 'admin';
$can         = static fn (string $perm): bool => App\Permissions::allows($role, $perm);
$canApprove  = $can('verify');
$pendingN    = $canApprove ? App\Articles::adminCount('pending') : 0;
$updatesN    = 0;                             // a newer Ridhu CMS release is known (Admin → Updates)
if ($isAdmin) {
    try { $updatesN = App\Update\Config::notify() && App\Update\Checker::available() !== null ? 1 : 0; } catch (Throwable) { $updatesN = 0; }
}
$unreadMsgN  = $can('messages') ? App\ContactMessages::unreadCount() : 0;
$siteName    = site_name();
$userName    = (string) ($adminMe['name'] ?? 'Admin');
$userInitial = mb_strtoupper(mb_substr($userName, 0, 1)) ?: 'A';
$ntUnread    = App\Collab\Notify::unread((int) (App\Auth::id() ?? 0));   // newsroom notifications (bell)
$asOpenN     = (static function (): int { try { return App\Collab\Assignments::count('mine', 'open', (int) App\Auth::id()); } catch (Throwable) { return 0; } })();

/* group key => [label, items[]]; item = [href, active-key, label, fa-icon, visible, badge, extra active keys]
   Only modules that exist are listed. Sub-pages (story tabs, live-blog tabs, SEO tabs) highlight their
   parent item through the extra active keys. */
$wsKeys   = ['ws-all', 'ws-new', 'ws-published', 'ws-scheduled', 'ws-drafts', 'ws-archived', 'ws-categories', 'ws-tags', 'ws-analytics', 'ws-settings'];
$liveKeys = ['live-all', 'live-new', 'live-active', 'live-scheduled', 'live-drafts', 'live-completed', 'live-updates', 'live-settings', 'live-teams'];
$nav = [
    'main' => ['Main', [
        ['index.php',        'dashboard',   'Dashboard',  'fa-gauge-high',   true, 0],
        ['profile.php',      'profile',     'My Profile', 'fa-circle-user',  true, 0],
        ['notifications.php', 'notifications', 'Notifications', 'fa-bell',  true, $ntUnread],
    ]],
    'news' => ['News', [
        ['articles.php',     'articles',    $isReporter ? 'My News' : 'All News', 'fa-newspaper', true, 0],
        ['article-edit.php', 'new',         'Add New',     'fa-pen-to-square',  true, 0],
        ['verify-news.php',  'verify',      'Verify News', 'fa-clipboard-check', $canApprove, $pendingN],
        ['assignments.php',  'assignments', 'Assignments', 'fa-clipboard-list', true, $asOpenN],
        ['categories.php',   'categories',  'Categories',  'fa-folder-tree',    $can('categories'), 0],
        ['tags.php',         'tags',        'Tags',        'fa-tags',           $can('tags'), 0],
        ['web-stories.php',  'ws-all',      'Web Stories', 'fa-mobile-screen',  $can('web_stories'), 0, $wsKeys],
        ['live-blogs.php',   'live-all',    'Live Blogs',  'fa-tower-broadcast', $can('live'), 0, $liveKeys],
        ['live-tv.php',      'livetv',      'Live TV',     'fa-tv',             $can('live_tv'), 0],
    ]],
    'engagement' => ['Engagement', [
        ['comments.php',     'comments',    'Comments',           'fa-comments', $can('comments'), $can('comments') ? (int) App\Database::scalar("SELECT COUNT(*) FROM comments WHERE status = 'pending'") : 0],
        ['messages.php',     'messages',    'Messages',           'fa-envelope', $can('messages'), $unreadMsgN],
        ['push.php',         'push',        'Push Notifications', 'fa-bell',     $can('push'), $can('push') ? (static function (): int { try { return (int) App\Database::scalar("SELECT COUNT(*) FROM push_notifications WHERE status = 'pending_approval'"); } catch (Throwable) { return 0; } })() : 0],
    ]],
    'assets' => ['Assets', [
        ['media.php',           'media',           'Media Library',  'fa-images',       $can('media'), 0],
        ['media-galleries.php', 'media-galleries', 'Image Gallery',  'fa-table-cells',  $can('media'), 0],
        ['media-trash.php',     'media-trash',     'Media Trash',    'fa-trash-can',    $can('media'), 0],
        ['media-settings.php',  'media-settings',  'Media Settings', 'fa-sliders',      $isAdmin, 0],
        ['ads.php',             'ads',             'Ads',            'fa-rectangle-ad', $can('ads'), 0],
    ]],
    'people' => ['People', [
        ['reporters.php',             'reporters',   'Reporters',   'fa-users',       $isAdmin, 0],
        ['reporters.php?role=author', 'authors',     'Authors',     'fa-user-pen',    $isAdmin, 0],
        ['permissions.php',           'permissions', 'Permissions', 'fa-user-shield', $isAdmin, 0],
    ]],
    'seo' => ['SEO & Distribution', [
        ['seo.php',               'seo-dashboard', 'SEO Dashboard',  'fa-chart-line', $can('seo'), 0, ['seo-news', 'seo-images', 'seo-indexing', 'seo-validation', 'seo-logs', 'seo-tools']],
        ['seo.php?tab=sitemaps',  'seo-sitemaps',  'Sitemap',        'fa-sitemap',    $can('seo'), 0],
        ['seo.php?tab=robots',    'seo-robots',    'Robots.txt',     'fa-robot',      $can('seo'), 0],
        ['seo.php?tab=feeds',     'seo-feeds',     'RSS Feeds',      'fa-rss',        $can('seo'), 0],
        ['seo.php?tab=canonical', 'seo-canonical', 'Canonical URLs', 'fa-link',       $can('seo'), 0],
        ['seo-redirects.php',     'seo-redirects', 'Redirects',       'fa-diamond-turn-right', $can('seo'), 0],
        ['seo-schema.php',        'seo-schema',    'Structured Data', 'fa-code',               $can('seo'), 0],
        ['seo-audit.php',         'seo-audit',     'SEO Audit',       'fa-list-check',         $can('seo'), 0],
        ['seo-analyzer.php',      'seo-analyzer',  'SEO Analyzer',    'fa-magnifying-glass-chart', $can('seo'), 0],
    ]],
    'system' => ['System', [
        ['settings.php',            'settings',       'Site Settings',    'fa-gear',                 $isAdmin, 0],
        ['integrations.php',        'integrations',   'Integrations & Monetization', 'fa-plug',      $isAdmin, 0],
        ['article-experience.php',  'article-experience', 'Article Experience', 'fa-book-open-reader', $isAdmin, 0],
        ['collab-settings.php',     'collab-settings', 'Newsroom Collaboration', 'fa-people-arrows', $isAdmin, 0],
        ['appearance.php',          'appearance',     'Appearance',       'fa-palette',              $can('appearance'), 0],
        ['navigation.php',          'navigation',     'Navigation',       'fa-bars-staggered',       $can('appearance'), 0],
        ['pages.php',               'pages',          'Pages',            'fa-file-lines',           $can('pages'), 0],
        ['error-pages.php',         'error-pages',    'Error Pages',      'fa-triangle-exclamation', $isAdmin, 0],
        ['system.php?tab=cache',    'system-cache',   'Cache Management', 'fa-database',             $isAdmin, 0],
        ['system.php',              'system-health',  'System Health',    'fa-heart-pulse',          $isAdmin, 0],
        ['reliability.php',         'reliability',    'Reliability & Jobs', 'fa-gauge-high',         $isAdmin, 0],
        ['hosting.php',             'hosting',        'Hosting & Server', 'fa-server',               $isAdmin, 0],
        ['backups.php',             'backups',        'Backup & Restore', 'fa-box-archive',          $isAdmin, 0],
        ['updates.php',             'updates',        'Updates',          'fa-arrows-rotate',        $isAdmin, $updatesN],
        ['system.php?tab=logs',     'system-logs',    'Activity Logs',    'fa-clock-rotate-left',    $isAdmin, 0],
    ]],
];
/* one icon per navigation group (sidebar rail tooltips, dashboard "All sections") */
$navGroupIcons = ['main' => 'fa-house', 'news' => 'fa-newspaper', 'engagement' => 'fa-comments', 'assets' => 'fa-photo-film', 'people' => 'fa-users', 'seo' => 'fa-magnifying-glass-chart', 'system' => 'fa-gear'];
foreach ($nav as $k => [$label, $items]) {                     // drop items/groups the user can't see
    $nav[$k][1] = array_values(array_filter($items, static fn (array $i): bool => (bool) $i[4]));
    if ($nav[$k][1] === []) { unset($nav[$k]); }
}
$activeGroup = '';
$isOn = static fn (array $i): bool => $i[1] === $adminActive || in_array($adminActive, $i[6] ?? [], true);
foreach ($nav as $k => [, $items]) {
    foreach ($items as $i) { if ($isOn($i)) { $activeGroup = $k; } }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="admin-csrf" content="<?= e(csrf_token()) ?>">
<title><?= e($adminTitle) ?> | <?= e($siteName) ?> · <?= e(cms_name()) ?></title>
<?= App\SiteIcon::tags() /* the website's icon: favicon, home screen, theme colour */ ?>
<script>
/* apply saved display preferences before first paint (sidebar rail, density, width) */
(function(d){try{var p=JSON.parse(localStorage.getItem('btn-admin-prefs')||'{}');
  if(p.rail)d.setAttribute('data-sb','rail'); if(p.density==='compact')d.setAttribute('data-density','compact'); if(p.width==='fixed')d.setAttribute('data-width','fixed');}catch(e){}})(document.documentElement);
</script>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&amp;display=swap" rel="stylesheet">
<?php $faV = (string) @filemtime(APP_ROOT . '/assets/vendor/fontawesome/css/solid.min.css'); ?>
<link rel="stylesheet" href="<?= e(base_url('assets/vendor/fontawesome/css/fontawesome.min.css')) ?>?v=<?= $faV ?>">
<link rel="stylesheet" href="<?= e(base_url('assets/vendor/fontawesome/css/solid.min.css')) ?>?v=<?= $faV ?>">
<link rel="stylesheet" href="<?= e(base_url('assets/vendor/fontawesome/css/regular.min.css')) ?>?v=<?= $faV ?>">
<?php if (!empty($adminRichText)): /* rich-text editor (editor.js): Jodit's stylesheet (CodeMirror 6 brings its own), the site's
   fonts and the typography system the published text uses, so the text looks as it will on the site */ ?>
<link rel="stylesheet" href="<?= e(base_url('assets/vendor/jodit/jodit.min.css')) ?>?v=<?= (int) filemtime(APP_ROOT . '/assets/vendor/jodit/jodit.min.css') ?>">
<?= App\Appearance::fontLink() ?>
<link rel="stylesheet" href="<?= e(base_url('assets/css/typography.css')) ?>?v=<?= (int) filemtime(APP_ROOT . '/assets/css/typography.css') ?>">
<?= App\Appearance::contentCss() ?>
<?php endif; ?>
<script src="a11y.js?v=<?= filemtime(dirname(__DIR__) . '/a11y.js') ?>"></script>
<link rel="stylesheet" href="admin.css?v=<?= filemtime(dirname(__DIR__) . '/admin.css') ?>">
<?= brand_theme_css() /* admin panel follows the same Branding colour theme */ ?>
</head>
<body>
<a class="skip-link" href="#content">Skip to content</a>
<div class="drawer-bg" hidden></div>
<div class="app">

<aside class="sidebar" id="sidebar" aria-label="Admin navigation">
  <div class="sb-brand">
    <?php if (App\SiteIcon::active()): ?><img class="sb-logo sb-logo-img" src="<?= e(App\SiteIcon::src(192)) ?>" alt="" width="32" height="32"><?php else: ?><span class="sb-logo" aria-hidden="true"><?= e(mb_strtoupper(mb_substr(trim($siteName) !== '' ? trim($siteName) : cms_name(), 0, 1))) ?></span><?php endif; ?>
    <span class="sb-name"><?= e($siteName) ?><small><?= e(cms_name()) ?></small></span>   <?php /* the website being managed, then the CMS product */ ?>
    <button type="button" class="icon-btn sb-close" aria-label="Close navigation" title="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
  </div>

  <div class="sb-stack">
  <?php foreach ($nav as $gk => [$gLabel, $items]): ?>
    <div class="sb-group" data-group="<?= e($gk) ?>">
      <button type="button" class="sb-sec" aria-expanded="<?= $gk === $activeGroup ? 'true' : 'false' ?>" aria-controls="sb-<?= e($gk) ?>">
        <span><?= e($gLabel) ?></span><i class="fa-solid fa-chevron-down sb-caret" aria-hidden="true"></i>
      </button>
      <nav class="sb-nav" id="sb-<?= e($gk) ?>" aria-label="<?= e($gLabel) ?>">
        <?php foreach ($items as $item): [$href, $key, $label, $ic, , $badge] = $item; $on = $isOn($item); ?>
        <a href="<?= e($href) ?>"<?= $on ? ' class="active" aria-current="page"' : '' ?> title="<?= e($label) ?>">
          <i class="fa-solid <?= e($ic) ?> sb-ic" aria-hidden="true"></i><span class="sb-label"><?= e($label) ?></span><?php if ($badge > 0): ?><span class="sb-badge"><span class="sr-only">, </span><?= (int) $badge ?><span class="sr-only"><?= $key === 'updates' ? ' update available' : ' waiting' ?></span></span><?php endif; ?>
        </a>
        <?php endforeach; ?>
      </nav>
    </div>
  <?php endforeach; ?>
  </div>

  <div class="sb-foot">
    <a class="sb-user" href="profile.php" title="My Profile">
      <?= avatar_url((string) ($adminMe['avatar'] ?? '')) !== '' ? '<img class="av" src="' . e(avatar_url((string) $adminMe['avatar'])) . '" alt="" width="32" height="32">' : '<span class="av" aria-hidden="true">' . e($userInitial) . '</span>' ?>
      <span class="sb-label"><b><?= e($userName) ?></b><small><?= e(ucfirst($role)) ?></small></span>
    </a>
    <form method="post" action="logout.php"><?= csrf_field() ?>
      <button type="submit" class="sb-logout" title="Logout"><i class="fa-solid fa-right-from-bracket sb-ic" aria-hidden="true"></i><span class="sb-label">Logout</span></button>
    </form>
  </div>
</aside>

<div class="main">
<header class="topbar">
  <button type="button" class="icon-btn menu-btn" aria-controls="sidebar" aria-expanded="false" aria-label="Toggle navigation" title="Toggle navigation"><i class="fa-solid fa-bars" aria-hidden="true"></i></button>
  <nav class="crumb" aria-label="Breadcrumb">
    <ol>
      <li><a href="index.php">Admin</a></li>
      <?php if ($activeGroup !== '' && $activeGroup !== 'main'): ?><li><span><?= e($nav[$activeGroup][0]) ?></span></li><?php endif; ?>
      <li><span aria-current="page"><?= e($adminTitle) ?></span></li>
    </ol>
  </nav>
  <div class="t-actions">
    <a class="icon-btn" href="<?= e(base_url()) ?>" target="_blank" rel="noopener" aria-label="View site (opens in a new tab)" title="View site"><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i></a>
    <div class="dd nt-dd" data-dd data-nt>
      <button type="button" class="icon-btn t-notif" aria-haspopup="true" aria-expanded="false" aria-controls="ntMenu" aria-label="Notifications<?= $ntUnread > 0 ? ', ' . (int) $ntUnread . ' unread' : '' ?>" title="Notifications"><i class="fa-solid fa-bell" aria-hidden="true"></i><span class="dot-count" id="ntCount" aria-hidden="true"<?= $ntUnread > 0 ? '' : ' hidden' ?>><?= $ntUnread > 99 ? '99+' : (int) $ntUnread ?></span></button>
      <div class="dd-menu" id="ntMenu" hidden>
        <div class="nt-head"><b>Notifications</b><span class="btn-group"><button type="button" class="btn text sm" data-nt-all>Mark all read</button><a class="btn text sm" role="menuitem" href="notifications.php">See all</a></span></div>
        <ul class="nt-list" id="ntList"><li><span class="hint" style="display:block;padding:8px 12px">Loading…</span></li></ul>
      </div>
    </div>
    <?php if ($can('messages')): ?>
    <a class="icon-btn t-notif" href="messages.php" aria-label="Messages<?= $unreadMsgN > 0 ? ', ' . (int) $unreadMsgN . ' unread' : '' ?>" title="Messages"><i class="fa-solid fa-envelope" aria-hidden="true"></i><?php if ($unreadMsgN > 0): ?><span class="dot-count" aria-hidden="true"><?= (int) $unreadMsgN ?></span><?php endif; ?></a>
    <?php endif; ?>
    <div class="dd" data-dd>
      <button type="button" class="t-user" aria-haspopup="menu" aria-expanded="false" aria-controls="acctMenu">
        <?= avatar_url((string) ($adminMe['avatar'] ?? '')) !== '' ? '<img class="av" src="' . e(avatar_url((string) $adminMe['avatar'])) . '" alt="" width="32" height="32">' : '<span class="av" aria-hidden="true">' . e($userInitial) . '</span>' ?>
        <span class="t-user-tx"><span class="nm"><?= e($userName) ?></span><span class="rl"><?= e(ucfirst($role)) ?></span></span>
        <i class="fa-solid fa-chevron-down t-caret" aria-hidden="true"></i>
      </button>
      <div class="dd-menu" id="acctMenu" role="menu" hidden>
        <div class="dd-head"><b><?= e($userName) ?></b><small><?= e(ucfirst($role)) ?></small></div>
        <a role="menuitem" href="profile.php"><i class="fa-solid fa-circle-user" aria-hidden="true"></i>My profile</a>
        <a role="menuitem" href="<?= e(base_url()) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i>View site</a>
        <div class="dd-sep" role="separator"></div>
        <div class="dd-label">Display</div>
        <label class="dd-check"><input type="checkbox" role="menuitemcheckbox" data-pref="rail"> Collapse sidebar</label>
        <label class="dd-check"><input type="checkbox" role="menuitemcheckbox" data-pref="density" data-on="compact"> Compact tables</label>
        <label class="dd-check"><input type="checkbox" role="menuitemcheckbox" data-pref="width" data-on="fixed"> Fixed content width</label>
        <div class="dd-sep" role="separator"></div>
        <form method="post" action="logout.php"><?= csrf_field() ?><button type="submit" role="menuitem" class="dd-danger"><i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i>Logout</button></form>
      </div>
    </div>
  </div>
</header>
<main class="content" id="content">
