<?php

declare(strict_types=1);

/**
 * Admin → Navigation: every menu of the website (App\Nav). Menus are edited as a working copy in the browser
 * (navigation.js) and saved in one step (navigation-api.php validates everything on the server); locations show
 * a menu as soon as it is assigned.
 */
require __DIR__ . '/includes/guard.php';

App\Auth::requirePermission('appearance');

$adminTitle  = 'Navigation';
$adminActive = 'navigation';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1>Navigation</h1><p>Every menu of the website: the main menu, the drawer, the footer columns, the phone bottom bar and any place you add. Menus change on the site when you save them.</p></div>
  <div class="page-actions">
    <a class="btn ghost" href="<?= e(base_url()) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-up-right-from-square" aria-hidden="true"></i>View site</a>
  </div>
</div>

<noscript><div class="alert alert-warning" role="alert">The menu editor needs JavaScript. Turn it on in your browser to edit menus.</div></noscript>

<div class="nv-app" id="navApp" data-api="navigation-api.php" data-lookup="article-lookup.php" aria-busy="true">
  <div class="nv-cols">
    <div class="nv-side">
      <section class="panel nv-panel" aria-labelledby="nvMenusH">
        <div class="nv-panel-head"><h2 class="panel-title" id="nvMenusH"><i class="fa-solid fa-bars-staggered" aria-hidden="true"></i>Menus</h2></div>
        <ul class="nv-menus" id="nvMenus" aria-label="Menus"></ul>
        <form class="nv-new" id="nvNewMenu" autocomplete="off">
          <label class="sr-only" for="nvNewMenuName">New menu name</label>
          <input id="nvNewMenuName" maxlength="80" placeholder="New menu name" required>
          <button class="btn sm" type="submit"><i class="fa-solid fa-plus" aria-hidden="true"></i>Create</button>
        </form>
      </section>

      <section class="panel nv-panel" aria-labelledby="nvLocH">
        <div class="nv-panel-head"><h2 class="panel-title" id="nvLocH"><i class="fa-solid fa-location-dot" aria-hidden="true"></i>Locations</h2></div>
        <p class="hint">Where each menu appears. A change here is live at once. Choose “Different menu per device” to show another menu on desktop, tablet or phone.</p>
        <div id="nvLocations" class="nv-locations"></div>
        <details class="nv-addloc">
          <summary>Add a location</summary>
          <form id="nvNewLoc" class="form-stack" autocomplete="off">
            <div class="field"><label for="nvLocName">Name</label><input id="nvLocName" maxlength="80" required placeholder="For example: Election coverage"></div>
            <div class="field"><label for="nvLocPlace">Appears</label><select id="nvLocPlace"></select></div>
            <div class="field"><label for="nvLocDesc">Note <small>(optional, for editors)</small></label><input id="nvLocDesc" maxlength="255"></div>
            <button class="btn sm" type="submit"><i class="fa-solid fa-plus" aria-hidden="true"></i>Add location</button>
          </form>
        </details>
      </section>
    </div>

    <div class="nv-main">
      <section class="panel nv-panel nv-editor" aria-labelledby="nvEdH" id="nvEditor" hidden>
        <div class="nv-ed-head">
          <div class="field nv-name-f"><label for="nvMenuName">Menu name</label><input id="nvMenuName" maxlength="80"></div>
          <label class="check nv-on"><input type="checkbox" id="nvMenuOn"> Enabled</label>
          <div class="field nv-max-f"><label for="nvMenuMax">Items in the desktop bar <small>(0 = as many as fit)</small></label><input id="nvMenuMax" type="number" min="0" max="200" inputmode="numeric"></div>
        </div>
        <p class="hint" id="nvMenuWhere"></p>
        <div class="nv-toolbar" role="toolbar" aria-label="Menu actions">
          <button type="button" class="btn" id="nvSave" disabled><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save menu</button>
          <button type="button" class="btn ghost" id="nvCancel" disabled><i class="fa-solid fa-rotate-left" aria-hidden="true"></i>Cancel changes</button>
          <span class="nv-status" id="nvStatus" role="status" aria-live="polite"></span>
          <span class="nv-tool-gap"></span>
          <button type="button" class="btn ghost sm" id="nvDup"><i class="fa-solid fa-copy" aria-hidden="true"></i>Duplicate</button>
          <button type="button" class="btn ghost sm danger" id="nvDel"><i class="fa-solid fa-trash-can" aria-hidden="true"></i>Delete menu</button>
        </div>

        <h2 class="sr-only" id="nvEdH">Menu items</h2>
        <div class="nv-add" id="nvAdd">
          <div class="seg nv-add-tabs" role="tablist" aria-label="Add to the menu">
            <button type="button" role="tab" aria-selected="true" aria-controls="nvAddCat" id="nvTabCat">Categories</button>
            <button type="button" role="tab" aria-selected="false" aria-controls="nvAddPage" id="nvTabPage">Pages</button>
            <button type="button" role="tab" aria-selected="false" aria-controls="nvAddArt" id="nvTabArt">Article</button>
            <button type="button" role="tab" aria-selected="false" aria-controls="nvAddLink" id="nvTabLink">Custom link</button>
          </div>
          <div class="nv-add-pane" role="tabpanel" id="nvAddCat" aria-labelledby="nvTabCat">
            <input type="search" id="nvCatFilter" placeholder="Filter categories" aria-label="Filter categories">
            <ul class="nv-pick" id="nvCatList"></ul>
            <label class="check"><input type="checkbox" id="nvCatSubs" checked> Add their sub-categories as a drop-down</label>
            <div class="btn-group">
              <button type="button" class="btn sm" id="nvCatAdd"><i class="fa-solid fa-plus" aria-hidden="true"></i>Add selected</button>
              <button type="button" class="btn ghost sm" id="nvCatAuto"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>Add all menu categories (automatic)</button>
            </div>
            <p class="hint">The automatic list shows every active category marked “Show in menu” in Categories, in their order: new categories appear by themselves.</p>
          </div>
          <div class="nv-add-pane" role="tabpanel" id="nvAddPage" aria-labelledby="nvTabPage" hidden>
            <ul class="nv-pick" id="nvPageList"></ul>
            <button type="button" class="btn sm" id="nvPageAdd"><i class="fa-solid fa-plus" aria-hidden="true"></i>Add selected</button>
          </div>
          <div class="nv-add-pane" role="tabpanel" id="nvAddArt" aria-labelledby="nvTabArt" hidden>
            <input type="search" id="nvArtQ" placeholder="Search published articles" aria-label="Search published articles" aria-controls="nvArtList">
            <ul class="nv-pick" id="nvArtList" aria-live="polite"></ul>
          </div>
          <div class="nv-add-pane" role="tabpanel" id="nvAddLink" aria-labelledby="nvTabLink" hidden>
            <form id="nvLinkForm" class="nv-link-form" novalidate autocomplete="off">
              <div class="field"><label for="nvLinkLabel">Label</label><input id="nvLinkLabel" maxlength="120" required></div>
              <div class="field"><label for="nvLinkUrl">Address</label><input id="nvLinkUrl" maxlength="500" required placeholder="/contact-us.php or https://example.com" aria-describedby="nvLinkHelp">
                <p class="hint" id="nvLinkHelp">Pages on this site start with <code>/</code>. Other sites start with <code>https://</code>. <code>mailto:</code> and <code>tel:</code> work too.</p></div>
              <p class="err-msg" id="nvLinkErr" role="alert" hidden></p>
              <button class="btn sm" type="submit"><i class="fa-solid fa-plus" aria-hidden="true"></i>Add link</button>
            </form>
          </div>
        </div>

        <div class="nv-tree-head">
          <p class="hint">Drag <i class="fa-solid fa-grip-vertical" aria-hidden="true"></i><span class="sr-only">the handle</span> to reorder: drop on the middle of an item to put it inside (a drop-down). Keyboard: select an item, then <kbd>Alt</kbd> + arrow keys move it; <kbd>F2</kbd> renames it.</p>
          <div class="btn-group"><button type="button" class="btn ghost sm" id="nvExpand">Expand all</button><button type="button" class="btn ghost sm" id="nvCollapse">Collapse all</button></div>
        </div>
        <ul class="nv-tree" id="nvTree" role="tree" aria-label="Menu items" aria-describedby="nvTreeHelp"></ul>
        <p class="sr-only" id="nvTreeHelp">Arrow keys move between items, Right and Left open and close sub-items, Enter opens the item settings, Alt with an arrow key moves the item, F2 renames it, Delete removes it.</p>
        <div class="empty-box" id="nvEmpty" hidden><p>This menu has no items yet. Add categories, pages, articles or links above.</p></div>
        <p class="nv-live sr-only" id="nvLive" aria-live="assertive"></p>
      </section>

      <section class="panel nv-panel nv-settings" id="nvSettings" aria-labelledby="nvSetH" hidden>
        <div class="nv-panel-head"><h2 class="panel-title" id="nvSetH"><i class="fa-solid fa-sliders" aria-hidden="true"></i>Item settings</h2>
          <button type="button" class="icon-btn" id="nvSetClose" aria-label="Close item settings" title="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></div>
        <div class="form-stack" id="nvSetForm"></div>
      </section>

      <section class="panel nv-panel nv-preview" aria-labelledby="nvPrevH" id="nvPreviewBox" hidden>
        <div class="nv-panel-head"><h2 class="panel-title" id="nvPrevH"><i class="fa-solid fa-eye" aria-hidden="true"></i>Live preview <small>(unsaved changes included)</small></h2>
          <div class="seg seg-sm" role="group" aria-label="Preview size"><button type="button" aria-pressed="true" data-prev="desktop">Desktop</button><button type="button" aria-pressed="false" data-prev="mobile">Phone</button></div></div>
        <div class="nv-prev" id="nvPreview"></div>
      </section>

      <div class="empty-box" id="nvNoMenu" hidden><p>Choose a menu on the left, or create one.</p></div>
    </div>
  </div>
</div>
<script src="navigation.js?v=<?= (int) @filemtime(__DIR__ . '/navigation.js') ?>" defer></script>
<?php require __DIR__ . '/includes/foot.php';
