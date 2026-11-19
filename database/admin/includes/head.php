<?php
declare(strict_types=1);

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
$u           = App\Auth::user() ?? ['name' => 'Admin', 'role' => 'admin'];
$adminTitle  = $adminTitle ?? 'Dashboard';
$adminActive = $adminActive ?? 'dashboard';
$role        = (string) ($u['role'] ?? 'admin');
$isReporter  = in_array($role, ['reporter', 'author'], true);
$isAdmin     = $role === 'admin';
$can         = static fn (string $perm): bool => App\Permissions::allows($role, $perm);
$canApprove  = $can('verify');
$pendingN    = $canApprove ? App\Articles::adminCount('pending') : 0;
$unreadMsgN  = $can('messages') ? App\ContactMessages::unreadCount() : 0;
$siteName    = (string) setting('site_name', 'Blue Tick News');
$userName    = (string) ($u['name'] ?? 'Admin');
$userInitial = mb_strtoupper(mb_substr($userName, 0, 1)) ?: 'A';

/* group key => [label, items[]]; item = [href, active-key, label, fa-icon, visible, badge] */
$nav = [
    'main' => ['Main', [
        ['index.php',        'dashboard',   'Dashboard',  'fa-gauge-high',   true, 0],
        ['profile.php',      'profile',     'My Profile', 'fa-circle-user',  true, 0],
    ]],
    'news' => ['News', [
        ['articles.php',     'articles',    $isReporter ? 'My News' : 'All News', 'fa-newspaper', true, 0],
        ['article-edit.php', 'new',         'Add New',     'fa-pen-to-square',  true, 0],
        ['verify-news.php',  'verify',      'Verify News', 'fa-clipboard-check', $canApprove, $pendingN],
        ['categories.php',   'categories',  'Categories',  'fa-folder-tree',    $can('categories'), 0],
        ['tags.php',         'tags',        'Tags',        'fa-tags',           $can('tags'), 0],
    ]],
    'live' => ['Live Coverage', [
        ['live-blogs.php',               'live-all',       'All Live Blogs',     'fa-tower-broadcast', $can('live'), 0],
        ['article-edit.php?type=live_blog', 'live-new',    'Create Live Blog',   'fa-plus',            $can('live'), 0],
        ['live-blogs.php?tab=active',    'live-active',    'Active Coverage',    'fa-circle-dot',      $can('live'), 0],
        ['live-blogs.php?tab=scheduled', 'live-scheduled', 'Scheduled Coverage', 'fa-calendar',        $can('live'), 0],
        ['live-blogs.php?tab=drafts',    'live-drafts',    'Drafts',             'fa-file-pen',        $can('live'), 0],
        ['live-blogs.php?tab=completed', 'live-completed', 'Completed Coverage', 'fa-flag-checkered',  $can('live'), 0],
        ['live-updates.php',             'live-updates',   'Live Updates',       'fa-list-ul',         $can('live'), 0],
        ['categories.php',               'categories',     'Categories',         'fa-folder-tree',     $can('categories'), 0],
        ['live-blogs.php?tab=settings',  'live-settings',  'Live Blog Settings', 'fa-sliders',         $isAdmin, 0],
    ]],
    'stories' => ['Web Stories', [
        ['web-stories.php',               'ws-all',        'All Stories',       'fa-mobile-screen',  $can('web_stories'), 0],
        ['web-story-edit.php',            'ws-new',        'Create Story',      'fa-plus',           $can('web_stories'), 0],
        ['web-stories.php?tab=published', 'ws-published',  'Published Stories', 'fa-circle-check',   $can('web_stories'), 0],
        ['web-stories.php?tab=scheduled', 'ws-scheduled',  'Scheduled Stories', 'fa-calendar',       $can('web_stories'), 0],
        ['web-stories.php?tab=drafts',    'ws-drafts',     'Draft Stories',     'fa-file-pen',       $can('web_stories'), 0],
        ['web-stories.php?tab=archived',  'ws-archived',   'Archived Stories',  'fa-box-archive',    $can('web_stories'), 0],
        ['web-stories.php?tab=categories','ws-categories', 'Story Categories',  'fa-folder-tree',    $can('web_stories'), 0],
        ['web-stories.php?tab=tags',      'ws-tags',       'Story Tags',        'fa-tags',           $can('web_stories'), 0],
        ['web-stories.php?tab=analytics', 'ws-analytics',  'Story Analytics',   'fa-chart-column',   $can('web_stories'), 0],
        ['web-stories.php?tab=settings',  'ws-settings',   'Story SEO Settings',    'fa-sliders',        $isAdmin, 0],
    ]],
    'engagement' => ['Engagement', [
        ['comments.php',     'comments',    'Comments',      'fa-comments', $can('comments'), 0],
        ['messages.php',     'messages',    'Messages',      'fa-envelope', $can('messages'), $unreadMsgN],
        ['push.php',         'push',        'Notifications', 'fa-bell',     $can('push'), 0],
    ]],
    'assets' => ['Assets', [
        ['media.php',        'media',       'Media',  'fa-images',    $can('media'), 0],
        ['ads.php',          'ads',         'Ads',    'fa-rectangle-ad', $can('ads'), 0],
    ]],
    'people' => ['People', [
        ['reporters.php',    'reporters',   'Reporters',   'fa-users',      $isAdmin, 0],
        ['permissions.php',  'permissions', 'Permissions', 'fa-user-shield', $isAdmin, 0],
    ]],
    'seo' => ['SEO', [
        ['seo.php',                 'seo-dashboard',  'SEO Overview',           'fa-chart-line',        $can('seo'), 0],
        ['seo.php?tab=sitemaps',    'seo-sitemaps',   'Sitemap Manager',        'fa-sitemap',           $can('seo'), 0],
        ['seo.php?tab=robots',      'seo-robots',     'Robots.txt Manager',     'fa-robot',             $can('seo'), 0],
        ['seo.php?tab=feeds',       'seo-feeds',      'RSS & Atom Feeds',       'fa-rss',               $can('seo'), 0],
        ['seo.php?tab=news',        'seo-news',       'Google News Sitemap',    'fa-newspaper',         $can('seo'), 0],
        ['seo.php?tab=images',      'seo-images',     'Image Sitemap',          'fa-images',            $can('seo'), 0],
        ['seo.php?tab=canonical',   'seo-canonical',  'Canonical URL Settings', 'fa-link',              $can('seo'), 0],
        ['seo.php?tab=indexing',    'seo-indexing',   'Indexing Controls',      'fa-filter',            $can('seo'), 0],
        ['seo.php?tab=validation',  'seo-validation', 'SEO Validation',         'fa-list-check',        $can('seo'), 0],
        ['seo.php?tab=logs',        'seo-logs',       'SEO Activity Logs',      'fa-clock-rotate-left', $can('seo'), 0],
    ]],
    'settings' => ['Settings', [
        ['settings.php',     'settings',    'Site Settings', 'fa-gear',       $isAdmin, 0],
        ['appearance.php',   'appearance',  'Appearance',    'fa-palette',    $can('appearance'), 0],
        ['live-tv.php',      'livetv',      'Live TV',       'fa-tower-broadcast', $can('live_tv'), 0],
        ['pages.php',        'pages',       'Pages',         'fa-file-lines', $can('pages'), 0],
        ['error-pages.php',  'error-pages', 'Error Pages',   'fa-triangle-exclamation', $isAdmin, 0],
    ]],
];
/* one icon per navigation group (sidebar rail tooltips, dashboard "All sections") */
$navGroupIcons = ['main' => 'fa-house', 'news' => 'fa-newspaper', 'live' => 'fa-tower-broadcast', 'stories' => 'fa-mobile-screen', 'engagement' => 'fa-comments', 'assets' => 'fa-photo-film', 'people' => 'fa-users', 'seo' => 'fa-magnifying-glass-chart', 'settings' => 'fa-gear'];
foreach ($nav as $k => [$label, $items]) {                     // drop items/groups the user can't see
    $nav[$k][1] = array_values(array_filter($items, static fn (array $i): bool => (bool) $i[4]));
    if ($nav[$k][1] === []) { unset($nav[$k]); }
}
$activeGroup = '';
foreach ($nav as $k => [, $items]) {
    foreach ($items as $i) { if ($i[1] === $adminActive) { $activeGroup = $k; } }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<meta name="admin-csrf" content="<?= e(csrf_token()) ?>">
<title><?= e($adminTitle) ?> | <?= e($siteName) ?> Admin</title>
<link rel="icon" href="<?= e(brand_asset('brand_favicon', 'img/favicon-192.png')) ?>">
<script>
/* apply saved display preferences before first paint (sidebar rail, density, width) */
(function(d){try{var p=JSON.parse(localStorage.getItem('btn-admin-prefs')||'{}');
  if(p.rail)d.setAttribute('data-sb','rail'); if(p.density==='compact')d.setAttribute('data-density','compact'); if(p.width==='fixed')d.setAttribute('data-width','fixed');}catch(e){}})(document.documentElement);
</script>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<?php $faV = (string) @filemtime(APP_ROOT . '/assets/vendor/fontawesome/css/solid.min.css'); ?>
<link rel="stylesheet" href="<?= e(base_url('assets/vendor/fontawesome/css/fontawesome.min.css')) ?>?v=<?= $faV ?>">
<link rel="stylesheet" href="<?= e(base_url('assets/vendor/fontawesome/css/solid.min.css')) ?>?v=<?= $faV ?>">
<link rel="stylesheet" href="<?= e(base_url('assets/vendor/fontawesome/css/regular.min.css')) ?>?v=<?= $faV ?>">
<?php if (!empty($adminRichText)): $edV = (string) filemtime(APP_ROOT . '/assets/vendor/ckeditor5/ckeditor5.css'); ?>
<link rel="stylesheet" href="<?= e(base_url('assets/vendor/ckeditor5/ckeditor5.css')) ?>?v=<?= $edV ?>">
<link rel="stylesheet" href="<?= e(base_url('assets/vendor/codemirror/codemirror.css')) ?>?v=<?= $edV ?>">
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
    <span class="sb-logo" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($siteName, 0, 1))) ?></span>
    <span class="sb-name"><?= e($siteName) ?><small>Admin panel</small></span>
    <button type="button" class="icon-btn sb-close" aria-label="Close navigation" title="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
  </div>

  <div class="sb-stack">
  <?php foreach ($nav as $gk => [$gLabel, $items]): ?>
    <div class="sb-group" data-group="<?= e($gk) ?>">
      <button type="button" class="sb-sec" aria-expanded="<?= $gk === $activeGroup ? 'true' : 'false' ?>" aria-controls="sb-<?= e($gk) ?>">
        <span><?= e($gLabel) ?></span><i class="fa-solid fa-chevron-down sb-caret" aria-hidden="true"></i>
      </button>
      <nav class="sb-nav" id="sb-<?= e($gk) ?>" aria-label="<?= e($gLabel) ?>">
        <?php foreach ($items as [$href, $key, $label, $ic, , $badge]): $on = $key === $adminActive; ?>
        <a href="<?= e($href) ?>"<?= $on ? ' class="active" aria-current="page"' : '' ?> title="<?= e($label) ?>">
          <i class="fa-solid <?= e($ic) ?> sb-ic" aria-hidden="true"></i><span class="sb-label"><?= e($label) ?></span><?php if ($badge > 0): ?><span class="sb-badge" aria-label="<?= (int) $badge ?> pending"><?= (int) $badge ?></span><?php endif; ?>
        </a>
        <?php endforeach; ?>
      </nav>
    </div>
  <?php endforeach; ?>
  </div>

  <div class="sb-foot">
    <a class="sb-user" href="profile.php" title="My Profile">
      <span class="av" aria-hidden="true"><?= e($userInitial) ?></span>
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
    <?php if ($can('messages')): ?>
    <a class="icon-btn t-notif" href="messages.php" aria-label="Messages<?= $unreadMsgN > 0 ? ', ' . (int) $unreadMsgN . ' unread' : '' ?>" title="Messages"><i class="fa-solid fa-envelope" aria-hidden="true"></i><?php if ($unreadMsgN > 0): ?><span class="dot-count" aria-hidden="true"><?= (int) $unreadMsgN ?></span><?php endif; ?></a>
    <?php endif; ?>
    <div class="dd" data-dd>
      <button type="button" class="t-user" aria-haspopup="menu" aria-expanded="false" aria-controls="acctMenu">
        <span class="av" aria-hidden="true"><?= e($userInitial) ?></span>
        <span class="t-user-tx"><span class="nm"><?= e($userName) ?></span><span class="rl"><?= e(ucfirst($role)) ?></span></span>
        <i class="fa-solid fa-chevron-down t-caret" aria-hidden="true"></i>
      </button>
      <div class="dd-menu" id="acctMenu" role="menu" hidden>
        <div class="dd-head"><b><?= e($userName) ?></b><small><?= e(ucfirst($role)) ?></small></div>
        <a role="menuitem" href="profile.php"><i class="fa-solid fa-circle-user" aria-hidden="true"></i>My profile</a>
        <a role="menuitem" href="<?= e(base_url()) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i>View site</a>
        <div class="dd-sep" role="separator"></div>
        <div class="dd-label">Display</div>
        <label class="dd-check" role="menuitemcheckbox"><input type="checkbox" data-pref="rail"> Collapse sidebar</label>
        <label class="dd-check" role="menuitemcheckbox"><input type="checkbox" data-pref="density" data-on="compact"> Compact tables</label>
        <label class="dd-check" role="menuitemcheckbox"><input type="checkbox" data-pref="width" data-on="fixed"> Fixed content width</label>
        <div class="dd-sep" role="separator"></div>
        <form method="post" action="logout.php"><?= csrf_field() ?><button type="submit" role="menuitem" class="dd-danger"><i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i>Logout</button></form>
      </div>
    </div>
  </div>
</header>
<main class="content" id="content">
