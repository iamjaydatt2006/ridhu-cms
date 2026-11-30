/* Ridhu CMS — Admin → Navigation (navigation.php, navigation-api.php, App\Nav).
   A menu is edited as a working copy here and saved in one step; the server validates everything again.
   - tree: drag and drop with the handle (mouse, pen, touch: drop on the middle of an item to nest it), or the
     keyboard (arrow keys move between items, Alt + arrows move the item, F2 renames, Delete removes)
   - item settings: label, link (category, page, article, address, external link, action), new tab, icon,
     description, CSS classes, devices, shown / hidden
   - live preview (desktop bar with drop-downs, phone drawer), unsaved-changes warning, cancel
   - locations: which menu each place shows, on all devices or per device (saved at once)
   No markup from data is ever inserted as HTML: everything is built with DOM methods and textContent. */
(function () {
  'use strict';
  var app = document.getElementById('navApp');
  if (!app) return;
  var API = app.getAttribute('data-api'), LOOKUP = app.getAttribute('data-lookup');
  var CSRF = (document.querySelector('meta[name="admin-csrf"]') || {}).content || '';
  var $ = function (s, c) { return (c || document).querySelector(s); };
  var $$ = function (s, c) { return Array.prototype.slice.call((c || document).querySelectorAll(s)); };

  /** el('li', {class: 'x', text: 'y', onclick: fn, 'aria-x': 1}, [children]) */
  function el(tag, attrs, kids) {
    var n = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      var v = attrs[k];
      if (v === null || v === undefined || v === false) return;
      if (k === 'text') n.textContent = v;
      else if (k === 'class') n.className = v;
      else if (k.slice(0, 2) === 'on' && typeof v === 'function') n.addEventListener(k.slice(2), v);
      else if (k === 'value') n.value = v;
      else if (k === 'checked' || k === 'selected' || k === 'disabled' || k === 'hidden') n[k] = !!v;
      else n.setAttribute(k, v === true ? '' : String(v));
    });
    (kids || []).forEach(function (c) { if (c !== null && c !== undefined && c !== false) n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
    return n;
  }
  function fa(name, extra) { return el('i', { class: 'fa-solid fa-' + name + (extra ? ' ' + extra : ''), 'aria-hidden': 'true' }); }

  function api(action, data, get) {
    var url = API + '?action=' + encodeURIComponent(action);
    if (get && data) Object.keys(data).forEach(function (k) { url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(data[k]); });
    return fetch(url, {
      method: get ? 'GET' : 'POST', credentials: 'same-origin',
      headers: get ? {} : { 'Content-Type': 'application/json', 'X-CSRF': CSRF },
      body: get ? undefined : JSON.stringify(Object.assign({ action: action }, data || {}))
    }).then(function (r) {
      return r.json().catch(function () { return { ok: false, error: 'The server answered ' + r.status + '. Reload the page and try again.' }; })
        .then(function (d) { d._status = r.status; return d; });
    }, function () { return { ok: false, _status: 0, error: 'The server could not be reached. Check the connection and try again.' }; });
  }
  function ask(o) { return window.RidhuDialog ? window.RidhuDialog.confirm(o) : Promise.resolve(window.confirm(o.text)); }

  var S = { st: null, menuId: 0, menu: null, rev: 0, tree: [], loaded: [], saved: '', savedMeta: '', sel: 0, uid: 0, prev: 'desktop' };
  var live = $('#nvLive'), statusEl = $('#nvStatus');
  function say(msg) { live.textContent = ''; setTimeout(function () { live.textContent = msg; }, 30); }
  function setStatus(msg, kind) { statusEl.textContent = msg || ''; statusEl.className = 'nv-status' + (kind ? ' is-' + kind : ''); }

  // ================================================================== data helpers
  var RESERVED = ['mi', 'has-sub', 'sub', 'drop', 'drop-item', 'tp-more', 'active', 'open', 'show', 'nav-dev', 'hidden'];
  function node(d) {
    return { uid: ++S.uid, id: d.id || 0, type: d.type || 'internal', label: d.label || '', url: d.url || '', target: d.target || 0, target_name: d.target_name || '',
      icon: d.icon || '', description: d.description || '', css_class: d.css_class || '', visibility: d.visibility || 'all',
      is_active: d.is_active !== false, new_tab: !!d.new_tab, problem: d.problem || '', children: [], open: true };
  }
  function build(items) {
    var by = {}, roots = [];
    items.forEach(function (it) { by[it.id] = node(it); by[it.id]._p = it.parent_id; });
    items.forEach(function (it) {
      var n = by[it.id];
      if (it.parent_id && by[it.parent_id]) by[it.parent_id].children.push(n); else roots.push(n);
      delete n._p;
    });
    return roots;
  }
  function strip(list) {
    return list.map(function (n) {
      return { id: n.id, type: n.type, label: n.label, url: n.url, target: n.target, icon: n.icon, description: n.description, css_class: n.css_class,
        visibility: n.visibility, is_active: n.is_active, new_tab: n.new_tab, children: strip(n.children) };
    });
  }
  function meta() { return JSON.stringify({ name: $('#nvMenuName').value.trim(), on: $('#nvMenuOn').checked, max: +$('#nvMenuMax').value || 0 }); }
  function dirty() { return S.menu && (JSON.stringify(strip(S.tree)) !== S.saved || meta() !== S.savedMeta); }
  function find(uid, list, parent, depth) {
    list = list || S.tree; depth = depth || 1;
    for (var i = 0; i < list.length; i++) {
      if (list[i].uid === uid) return { node: list[i], list: list, index: i, parent: parent || null, depth: depth };
      var r = find(uid, list[i].children, list[i], depth + 1);
      if (r) return r;
    }
    return null;
  }
  function contains(n, uid) { return n.children.some(function (c) { return c.uid === uid || contains(c, uid); }); }
  function each(list, fn) { list.forEach(function (n) { fn(n); each(n.children, fn); }); }
  function catById(id) { return (S.st.categories || []).filter(function (c) { return c.id === id; })[0]; }
  function pageById(id) { return (S.st.pages || []).filter(function (p) { return p.id === id; })[0]; }
  /** what an item is called on the site (its label, or its category / page / article name) */
  function shown(n) {
    if (n.type === 'categories') return 'All menu categories';
    if (n.label) return n.label;
    if (n.type === 'category') { var c = catById(n.target); return c ? c.name : ''; }
    if (n.type === 'page') { var p = pageById(n.target); return p ? p.title : ''; }
    return n.target_name || '';
  }
  function key(n) { return n.type + ':' + (n.type === 'categories' ? 'list' : ['category', 'page', 'article'].indexOf(n.type) >= 0 ? n.target : String(n.url).replace(/\/+$/, '').toLowerCase()); }
  /** what the automatic list becomes on the site (Admin → Categories: active, "Show in menu", in their order) */
  function autoCats(n) {
    return S.st.categories.filter(function (c) { return !c.parent && c.active && c.in_menu; }).map(function (c) {
      var x = node({ type: 'category', target: c.id, visibility: n.visibility, new_tab: n.new_tab });
      if (n.url === 'subs') x.children = S.st.categories.filter(function (k) { return k.parent === c.id && k.active; }).map(function (k) { return node({ type: 'category', target: k.id }); });
      return x;
    });
  }
  function previewList(list) { var out = []; list.forEach(function (n) { if (n.type === 'categories') { if (n.is_active) out.push.apply(out, autoCats(n)); } else out.push(n); }); return out; }
  function validUrl(type, u) {
    if (type === 'internal') return /^\/(?!\/)[^\s"'<>\\`]*$/.test(u) && !/^\/[a-z][a-z0-9+.-]*:/i.test(u);
    if (type === 'external') {
      if (/^mailto:[^@\s]+@[^@\s]+\.[a-z]{2,}$/i.test(u) || /^tel:\+?[0-9 ().-]{3,30}$/.test(u)) return true;
      if (!/^https?:\/\/[^\s"'<>\\`]+$/i.test(u)) return false;
      try { var x = new URL(u); return !!x.hostname && /^[a-z0-9.-]+$/i.test(x.hostname); } catch (e) { return false; }
    }
    return true;
  }
  /** problems the server would refuse, shown before saving */
  function problems() {
    var out = [];
    var walk = function (list, where) {
      var seen = {};
      list.forEach(function (n) {
        var name = '“' + (shown(n) || 'untitled item') + '”';
        if (['internal', 'external', 'action'].indexOf(n.type) >= 0 && !n.label.trim()) out.push(name + ': give the link a label.');
        if ((n.type === 'internal' || n.type === 'external') && !validUrl(n.type, n.url)) out.push(name + ': the address is not valid.');
        if (['category', 'page', 'article'].indexOf(n.type) >= 0 && !n.target && !n.id) out.push(name + ': choose what it links to.');
        if (n.css_class && n.css_class.split(/\s+/).some(function (c) { return c && (!/^[A-Za-z_][A-Za-z0-9_-]{0,39}$/.test(c) || RESERVED.indexOf(c.toLowerCase()) >= 0); })) out.push(name + ': a CSS class is not allowed.');
        var k = key(n);
        if (seen[k] && !/:0?$/.test(k)) out.push(name + ' appears twice at the same level' + (where ? ' (under ' + where + ')' : '') + '.');
        seen[k] = true;
        walk(n.children, name);
      });
    };
    walk(S.tree, '');
    return out;
  }

  // ================================================================== state, menus, locations
  function loadState() {
    return api('state', null, true).then(function (d) {
      app.removeAttribute('aria-busy');
      if (!d.ok) { setStatus(d.error, 'err'); return; }
      S.st = d;
      fillPlacements();
      renderMenus(); renderLocations(); renderPickers();
    });
  }
  function renderMenus() {
    var ul = $('#nvMenus'); ul.replaceChildren();
    S.st.menus.forEach(function (m) {
      var b = el('button', { type: 'button', class: 'nv-menu-btn', 'aria-current': m.id === S.menuId ? 'true' : null, onclick: function () { openMenu(m.id); } }, [
        el('span', { class: 'nv-menu-n', text: m.name }),
        el('span', { class: 'nv-menu-m', text: m.items + ' item' + (m.items === 1 ? '' : 's') + (m.locations.length ? ' · ' + m.locations.join(', ') : ' · not shown anywhere') }),
        !m.is_active ? el('span', { class: 'pill', text: 'Disabled' }) : null
      ]);
      ul.appendChild(el('li', {}, [b]));
    });
  }
  function menuOptions(sel, noneLabel) {
    var s = el('select', {}, [el('option', { value: '0', text: noneLabel })]);
    S.st.menus.forEach(function (m) { s.appendChild(el('option', { value: m.id, text: m.name + (m.is_active ? '' : ' (disabled)'), selected: m.id === sel })); });
    return s;
  }
  function renderLocations() {
    var box = $('#nvLocations'); box.replaceChildren();
    S.st.locations.forEach(function (l) {
      var a = l.assign || {}, per = !!(a.desktop || a.tablet || a.mobile);
      var id = 'nvL' + l.id;
      var all = menuOptions(a.all || 0, '— Nothing —'); all.id = id;
      all.addEventListener('change', function () { assign(l, 'all', all.value); });
      var devBox = el('div', { class: 'nv-devs', hidden: !per });
      ['desktop', 'tablet', 'mobile'].forEach(function (dv) {
        var s = menuOptions(a[dv] || 0, 'Same as all devices'); s.id = id + dv;
        s.addEventListener('change', function () { assign(l, dv, s.value); });
        devBox.appendChild(el('div', { class: 'field' }, [el('label', { for: s.id, text: S.st.devices[dv] }), s]));
      });
      var tog = el('input', { type: 'checkbox', checked: per });
      tog.addEventListener('change', function () {
        devBox.hidden = !tog.checked;
        if (!tog.checked) ['desktop', 'tablet', 'mobile'].forEach(function (dv) { if (a[dv]) assign(l, dv, 0); });
      });
      var head = el('div', { class: 'nv-loc-head' }, [
        el('label', { for: id, class: 'nv-loc-n', text: l.name }),
        el('span', { class: 'pill', text: l.system ? 'Built in' : (S.st.placements[l.placement] || l.placement) })
      ]);
      var row = el('div', { class: 'nv-loc' }, [head, l.description ? el('p', { class: 'hint', text: l.description }) : null, all,
        el('label', { class: 'check nv-per' }, [tog, ' Different menu per device']), devBox]);
      if (!l.system) row.appendChild(locEditor(l));
      box.appendChild(row);
    });
  }
  function locEditor(l) {
    var name = el('input', { value: l.name, maxlength: 80, 'aria-label': 'Location name' });
    var place = el('select', { 'aria-label': 'Where it appears' });
    Object.keys(S.st.placements).forEach(function (k) { place.appendChild(el('option', { value: k, text: S.st.placements[k], selected: k === l.placement })); });
    var desc = el('input', { value: l.description, maxlength: 255, 'aria-label': 'Note' });
    return el('details', { class: 'nv-loc-edit' }, [el('summary', { text: 'Edit or delete' }), el('div', { class: 'form-stack' }, [
      el('div', { class: 'field' }, [el('span', { class: 'f-lbl', text: 'Name' }), name]),
      el('div', { class: 'field' }, [el('span', { class: 'f-lbl', text: 'Appears' }), place]),
      el('div', { class: 'field' }, [el('span', { class: 'f-lbl', text: 'Note' }), desc]),
      el('div', { class: 'btn-group' }, [
        el('button', { type: 'button', class: 'btn sm', text: 'Save location', onclick: function () {
          api('location_update', { location: l.id, name: name.value, placement: place.value, description: desc.value }).then(function (d) {
            if (!d.ok) { setStatus(d.error, 'err'); return; }
            S.st.locations = d.locations; renderLocations(); setStatus('Location saved.', 'ok');
          });
        } }),
        el('button', { type: 'button', class: 'btn ghost sm danger', text: 'Delete location', onclick: function () {
          ask({ title: 'Delete this location?', text: '“' + l.name + '” is removed from the site. Its menu is kept.', ok: 'Delete', danger: true }).then(function (yes) {
            if (!yes) return;
            api('location_delete', { location: l.id }).then(function (d) {
              if (!d.ok) { setStatus(d.error, 'err'); return; }
              S.st.locations = d.locations; renderLocations(); setStatus('Location deleted.', 'ok');
            });
          });
        } })
      ])
    ])]);
  }
  function assign(l, device, menu) {
    api('assign', { location: l.id, device: device, menu: +menu || 0 }).then(function (d) {
      if (!d.ok) { setStatus(d.error, 'err'); renderLocations(); return; }
      S.st.locations = d.locations; S.st.menus = d.menus;
      renderMenus(); renderLocations(); renderWhere();
      say(l.name + ' updated.'); setStatus('“' + l.name + '” updated. The site shows it now.', 'ok');
      var f = document.getElementById('nvL' + l.id + (device === 'all' ? '' : device)); if (f) f.focus();
    });
  }
  function fillPlacements() {
    var s = $('#nvLocPlace'); s.replaceChildren();
    Object.keys(S.st.placements).forEach(function (k) { s.appendChild(el('option', { value: k, text: S.st.placements[k] })); });
  }
  $('#nvNewLoc').addEventListener('submit', function (e) {
    e.preventDefault();
    api('location_create', { name: $('#nvLocName').value, placement: $('#nvLocPlace').value, description: $('#nvLocDesc').value }).then(function (d) {
      if (!d.ok) { setStatus(d.error, 'err'); return; }
      S.st.locations = d.locations; renderLocations(); $('#nvNewLoc').reset();
      setStatus('Location added. Choose the menu it shows.', 'ok');
      var f = document.getElementById('nvL' + d.id); if (f) f.focus();
    });
  });
  $('#nvNewMenu').addEventListener('submit', function (e) {
    e.preventDefault();
    var name = $('#nvNewMenuName').value.trim();
    if (!name) return;
    guard().then(function (go) {
      if (!go) return;
      api('menu_create', { name: name }).then(function (d) {
        if (!d.ok) { setStatus(d.error, 'err'); return; }
        S.st.menus = d.menus; $('#nvNewMenuName').value = '';
        renderMenus(); renderLocations(); openMenu(d.id, true);
      });
    });
  });

  // ================================================================== opening, saving, cancelling
  /** resolves true when it is fine to leave the current working copy */
  function guard() {
    if (!dirty()) return Promise.resolve(true);
    return ask({ title: 'Discard the unsaved changes?', text: 'The changes to “' + S.menu.name + '” are not saved yet.', ok: 'Discard changes', danger: true });
  }
  function openMenu(id, skipGuard) {
    (skipGuard ? Promise.resolve(true) : guard()).then(function (go) {
      if (!go) return;
      setStatus('Loading…');
      api('items', { menu: id }, true).then(function (d) {
        if (!d.ok) { setStatus(d.error, 'err'); return; }
        S.menuId = d.menu.id; S.menu = d.menu; S.rev = d.menu.rev; S.loaded = d.items; S.sel = 0;
        S.tree = build(d.items);
        $('#nvMenuName').value = d.menu.name; $('#nvMenuOn').checked = d.menu.is_active; $('#nvMenuMax').value = d.menu.max_visible;
        S.saved = JSON.stringify(strip(S.tree)); S.savedMeta = meta();
        try { history.replaceState(null, '', 'navigation.php?menu=' + S.menuId); localStorage.setItem('rc-nav-menu', String(S.menuId)); } catch (e) {}
        $('#nvEditor').hidden = false; $('#nvPreviewBox').hidden = false; $('#nvNoMenu').hidden = true; $('#nvSettings').hidden = true;
        clearErr(); setStatus('');
        renderMenus(); renderWhere(); renderTree(); changed();
      });
    });
  }
  function renderWhere() {
    if (!S.menu) return;
    var m = S.st.menus.filter(function (x) { return x.id === S.menuId; })[0] || S.menu;
    $('#nvMenuWhere').textContent = m.locations.length ? 'Shown in: ' + m.locations.join(', ') + '.' : 'Not shown anywhere yet: choose it for a location on the left.';
  }
  var errBox = el('div', { class: 'alert alert-danger nv-err', role: 'alert', hidden: true });
  $('#nvAdd').parentNode.insertBefore(errBox, $('#nvAdd'));
  function showErr(list) { errBox.replaceChildren(el('strong', { text: 'Not saved. Please fix:' }), el('ul', {}, list.map(function (t) { return el('li', { text: t }); }))); errBox.hidden = false; errBox.scrollIntoView({ block: 'nearest' }); }
  function clearErr() { errBox.hidden = true; errBox.replaceChildren(); }
  function changed() {
    var d = dirty();
    $('#nvSave').disabled = !d; $('#nvCancel').disabled = !d;
    if (d) setStatus('Unsaved changes', 'dirty');
    else if (statusEl.classList.contains('is-dirty')) setStatus('');
    $('#nvEmpty').hidden = S.tree.length > 0;
    renderPreview();
  }
  $('#nvSave').addEventListener('click', save);
  function save() {
    var p = problems();
    if (p.length) { showErr(p); say('Not saved: ' + p.length + ' problem' + (p.length === 1 ? '' : 's') + '.'); return; }
    clearErr();
    var btn = $('#nvSave'); btn.disabled = true; setStatus('Saving…');
    var m = JSON.parse(meta());
    var metaStep = meta() !== S.savedMeta
      ? api('menu_update', { menu: S.menuId, name: m.name, is_active: m.on, max_visible: m.max })
      : Promise.resolve({ ok: true });
    metaStep.then(function (d) {
      if (!d.ok) { btn.disabled = false; showErr([d.error]); setStatus('Not saved.', 'err'); return null; }
      if (d.menus) S.st.menus = d.menus;
      S.savedMeta = meta();
      return api('menu_save', { menu: S.menuId, rev: S.rev, tree: strip(S.tree) });
    }).then(function (d) {
      if (!d) return;
      if (!d.ok) {
        btn.disabled = false;
        if (d._status === 409) {
          showErr([d.error]);
          errBox.appendChild(el('button', { type: 'button', class: 'btn sm', text: 'Reload the menu', onclick: function () { S.saved = JSON.stringify(strip(S.tree)); S.savedMeta = meta(); openMenu(S.menuId, true); } }));
        } else {
          showErr(String(d.error || 'Not saved.').split('\n'));
        }
        setStatus('Not saved.', 'err');
        return;
      }
      var sel = S.sel ? find(S.sel) : null, selKey = sel ? sel.node.id || null : null;
      S.rev = d.rev; S.loaded = d.items; S.st.menus = d.menus;
      S.tree = build(d.items); S.saved = JSON.stringify(strip(S.tree));
      S.sel = 0;
      if (selKey) each(S.tree, function (n) { if (n.id === selKey) S.sel = n.uid; });
      renderMenus(); renderWhere(); renderTree(); renderSettings(); changed();
      setStatus('Saved. The site shows the new menu now.', 'ok'); say('Menu saved.');
    });
  }
  $('#nvCancel').addEventListener('click', function () {
    ask({ title: 'Cancel your changes?', text: 'The menu goes back to how it was last saved.', ok: 'Cancel changes', danger: true }).then(function (yes) {
      if (!yes) return;
      S.tree = build(S.loaded); S.sel = 0;
      $('#nvMenuName').value = S.menu.name; $('#nvMenuOn').checked = S.menu.is_active; $('#nvMenuMax').value = S.menu.max_visible;
      S.savedMeta = meta(); clearErr();
      $('#nvSettings').hidden = true; renderTree(); changed(); setStatus('Changes cancelled.'); say('Changes cancelled.');
    });
  });
  ['#nvMenuName', '#nvMenuMax'].forEach(function (s) { $(s).addEventListener('input', changed); });
  $('#nvMenuOn').addEventListener('change', changed);
  $('#nvDup').addEventListener('click', function () {
    var go = dirty() ? ask({ title: 'Duplicate the saved menu?', text: 'The copy is made from the last saved version; your unsaved changes are not in it.', ok: 'Duplicate' }) : Promise.resolve(true);
    go.then(function (yes) {
      if (!yes) return;
      api('menu_duplicate', { menu: S.menuId }).then(function (d) {
        if (!d.ok) { setStatus(d.error, 'err'); return; }
        S.st.menus = d.menus; renderMenus(); renderLocations();
        S.saved = JSON.stringify(strip(S.tree)); S.savedMeta = meta();   // the copy opens; this menu's draft is left
        openMenu(d.id, true); setStatus('Copy created. It is not shown anywhere until you choose it for a location.', 'ok');
      });
    });
  });
  $('#nvDel').addEventListener('click', function () {
    var m = S.st.menus.filter(function (x) { return x.id === S.menuId; })[0] || S.menu;
    ask({ title: 'Delete “' + m.name + '”?', danger: true, ok: 'Delete menu',
      text: 'The menu and its ' + m.items + ' item' + (m.items === 1 ? '' : 's') + ' are deleted for good. ' + (m.locations.length ? 'These places will show nothing until you choose another menu: ' + m.locations.join(', ') + '.' : 'It is not shown anywhere.') + ' Categories, pages and articles are not affected.' }).then(function (yes) {
      if (!yes) return;
      api('menu_delete', { menu: S.menuId }).then(function (d) {
        if (!d.ok) { setStatus(d.error, 'err'); return; }
        S.st.menus = d.menus; S.st.locations = d.locations; S.menu = null; S.menuId = 0; S.tree = [];
        $('#nvEditor').hidden = true; $('#nvSettings').hidden = true; $('#nvPreviewBox').hidden = true; $('#nvNoMenu').hidden = false;
        renderMenus(); renderLocations(); say('Menu deleted.');
        try { history.replaceState(null, '', 'navigation.php'); } catch (e) {}
        var first = $('.nv-menu-btn'); if (first) first.focus();
      });
    });
  });
  window.addEventListener('beforeunload', function (e) { if (dirty()) { e.preventDefault(); e.returnValue = ''; } });

  // ================================================================== tree
  var tree = $('#nvTree');
  function typeLabel(n) {
    if (n.type === 'category') { var c = catById(n.target); return 'Category' + (c ? ' · /category/' + c.slug + (c.active ? '' : ' · inactive') : ''); }
    if (n.type === 'page') { var p = pageById(n.target); return 'Page' + (p ? ' · ' + p.path + (p.public ? '' : ' · not published') : ''); }
    if (n.type === 'article') return 'Article' + (n.target_name ? ' · ' + n.target_name : '');
    if (n.type === 'action') return 'Action · ' + (S.st.actions[n.url] || n.url);
    if (n.type === 'categories') return 'Automatic · ' + autoCats(n).length + ' categories now' + (n.url === 'subs' ? ', with sub-categories' : '') + ' (Admin → Categories: active, “Show in menu”)';
    return (n.type === 'external' ? 'External · ' : '') + n.url;
  }
  function renderTree() {
    var focusUid = document.activeElement && document.activeElement.closest && document.activeElement.closest('.nv-ti') ? +document.activeElement.closest('.nv-ti').getAttribute('data-uid') : 0;
    tree.replaceChildren();
    var draw = function (list, ul, depth) {
      list.forEach(function (n, i) {
        var hasKids = n.children.length > 0;
        var name = shown(n);
        var li = el('li', { class: 'nv-ti' + (n.is_active ? '' : ' is-off') + (n.uid === S.sel ? ' is-sel' : ''), role: 'treeitem', 'data-uid': n.uid, 'aria-level': depth,
          'aria-setsize': list.length, 'aria-posinset': i + 1, 'aria-selected': n.uid === S.sel ? 'true' : 'false', 'aria-expanded': hasKids ? String(n.open) : null,
          // named by its visible label, type and badges (so speech input users can say what they see)
          tabindex: '-1', 'aria-labelledby': 'nvl-' + n.uid + ' nvm-' + n.uid + ' nvb-' + n.uid });
        var row = el('div', { class: 'nv-row' }, [
          el('span', { class: 'nv-handle', title: 'Drag to move', 'aria-hidden': 'true' }, [fa('grip-vertical')]),
          hasKids ? el('button', { type: 'button', class: 'nv-caret', tabindex: '-1', 'aria-hidden': 'true', title: n.open ? 'Collapse' : 'Expand', onclick: function (e) { e.stopPropagation(); n.open = !n.open; renderTree(); } }, [fa(n.open ? 'chevron-down' : 'chevron-right')]) : el('span', { class: 'nv-caret-sp' }),
          n.icon ? el('i', { class: (n.icon.indexOf('regular:') === 0 ? 'fa-regular fa-' + n.icon.slice(8) : 'fa-solid fa-' + n.icon) + ' nv-ico', 'aria-hidden': 'true' }) : null,
          el('span', { class: 'nv-lbl' + (n.label ? '' : ' is-auto'), id: 'nvl-' + n.uid, text: name || 'Untitled', title: n.label ? 'Double-click to rename' : 'Uses the ' + n.type + '’s own name (follows renames). Double-click to set a label.' }),
          ' ',                                              // a real space: the visible text reads "label type", like the name
          el('span', { class: 'nv-meta', id: 'nvm-' + n.uid, text: typeLabel(n) }),
          el('span', { class: 'nv-badges', id: 'nvb-' + n.uid }, [
            !n.is_active ? el('span', { class: 'pill', text: 'Hidden' }) : null,
            n.new_tab ? el('span', { class: 'pill', title: 'Opens in a new tab' }, [fa('up-right-from-square')]) : null,
            n.visibility !== 'all' ? el('span', { class: 'pill', text: S.st.visibility[n.visibility] }) : null,
            n.problem ? el('span', { class: 'pill pill-warn', title: n.problem, text: 'Not shown' }) : null
          ]),
          // mouse shortcuts: the tree's own keys do the same (Enter = settings, Delete = remove), so screen readers skip them
          el('span', { class: 'nv-acts', 'aria-hidden': 'true' }, [
            el('button', { type: 'button', class: 'icon-btn', tabindex: '-1', title: 'Item settings', 'aria-label': 'Settings of ' + (name || 'item'), onclick: function (e) { e.stopPropagation(); select(n.uid, true); } }, [fa('sliders')]),
            el('button', { type: 'button', class: 'icon-btn del', tabindex: '-1', title: 'Remove', 'aria-label': 'Remove ' + (name || 'item'), onclick: function (e) { e.stopPropagation(); removeNode(n.uid); } }, [fa('trash-can')])
          ])
        ]);
        row.addEventListener('click', function () { select(n.uid, 'show'); li.focus(); });
        row.addEventListener('dblclick', function (e) { if (!e.target.closest('.nv-acts, .nv-caret')) rename(n.uid); });
        li.appendChild(row);
        if (n.problem) li.appendChild(el('p', { class: 'nv-problem', text: n.problem }));
        if (hasKids) {
          var sub = el('ul', { class: 'nv-sub', role: 'group', hidden: !n.open });
          draw(n.children, sub, depth + 1);
          li.appendChild(sub);
        }
        ul.appendChild(li);
      });
    };
    draw(S.tree, tree, 1);
    placeSettings();
    var items = $$('.nv-ti', tree);
    var focusEl = items.filter(function (x) { return +x.getAttribute('data-uid') === (focusUid || S.sel); })[0] || items[0];
    if (focusEl) focusEl.tabIndex = 0;
    if (focusUid && focusEl) focusEl.focus({ preventScroll: true });
  }
  /* the settings panel opens under its item (desktop and phone alike); back to its place when closed */
  var setBox = $('#nvSettings'), setHome = document.createComment('item settings');
  setBox.parentNode.insertBefore(setHome, setBox);
  function placeSettings() {
    var li = S.sel && !setBox.hidden ? $('.nv-ti[data-uid="' + S.sel + '"]', tree) : null;
    if (li) {
      var sub = $(':scope > .nv-sub', li), prob = $(':scope > .nv-problem', li);
      li.insertBefore(setBox, sub || null);
      if (prob) li.insertBefore(prob, setBox);
      setBox.classList.add('is-inline');
    } else if (setBox.parentNode !== setHome.parentNode || setBox.previousSibling !== setHome) {
      setHome.parentNode.insertBefore(setBox, setHome.nextSibling);
      setBox.classList.remove('is-inline');
    }
  }
  function select(uid, openSettings) {
    if (openSettings !== false || S.sel !== uid) S.setOpen = !!openSettings || (S.setOpen && S.sel === uid);
    S.sel = uid;
    $$('.nv-ti', tree).forEach(function (x) { var on = +x.getAttribute('data-uid') === uid; x.classList.toggle('is-sel', on); x.setAttribute('aria-selected', on ? 'true' : 'false'); x.tabIndex = on ? 0 : -1; });
    renderSettings();
    placeSettings();
    if (openSettings === true) { var f = $('#nvSetForm input, #nvSetForm select'); if (f) f.focus(); }
  }
  function visibleItems() { return $$('.nv-ti', tree).filter(function (x) { return !x.closest('.nv-sub[hidden]'); }); }
  function focusUid(uid) { var x = $('.nv-ti[data-uid="' + uid + '"]', tree); if (x) { $$('.nv-ti', tree).forEach(function (y) { y.tabIndex = -1; }); x.tabIndex = 0; x.focus(); } }
  tree.addEventListener('keydown', function (e) {
    var li = e.target.closest('.nv-ti'); if (!li || e.target !== li) return;   // keys typed in the settings panel are not tree keys
    var uid = +li.getAttribute('data-uid'), f = find(uid); if (!f) return;
    var vis = visibleItems(), i = vis.indexOf(li);
    var go = function (x) { if (x) { e.preventDefault(); var u = +x.getAttribute('data-uid'); select(u, false); focusUid(u); } };
    if (e.altKey && ['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight'].indexOf(e.key) >= 0) { e.preventDefault(); keyMove(f, e.key); return; }
    switch (e.key) {
      case 'ArrowDown': go(vis[i + 1]); break;
      case 'ArrowUp': go(vis[i - 1]); break;
      case 'Home': go(vis[0]); break;
      case 'End': go(vis[vis.length - 1]); break;
      case 'ArrowRight':
        e.preventDefault();
        if (f.node.children.length && !f.node.open) { f.node.open = true; renderTree(); focusUid(uid); }
        else if (f.node.children.length) { go($('.nv-sub > .nv-ti', li)); }
        break;
      case 'ArrowLeft':
        e.preventDefault();
        if (f.node.children.length && f.node.open) { f.node.open = false; renderTree(); focusUid(uid); }
        else if (f.parent) { go($('.nv-ti[data-uid="' + f.parent.uid + '"]', tree)); }
        break;
      case 'Enter': case ' ': e.preventDefault(); select(uid, true); break;
      case 'F2': e.preventDefault(); rename(uid); break;
      case 'Delete': e.preventDefault(); removeNode(uid); break;
    }
  });
  /** Alt + arrows: up / down among siblings, right = into the previous item, left = out of the parent */
  function keyMove(f, k) {
    var n = f.node, name = shown(n) || 'Item';
    if (k === 'ArrowUp' || k === 'ArrowDown') {
      var j = f.index + (k === 'ArrowUp' ? -1 : 1);
      if (j < 0 || j >= f.list.length) { say(name + ' is already ' + (j < 0 ? 'first' : 'last') + ' at this level.'); return; }
      f.list.splice(f.index, 1); f.list.splice(j, 0, n);
      say(name + ' moved ' + (k === 'ArrowUp' ? 'up' : 'down') + ', position ' + (j + 1) + ' of ' + f.list.length + '.');
    } else if (k === 'ArrowRight') {
      if (f.index === 0) { say(name + ' cannot go inside: there is no item above it at this level.'); return; }
      var prev = f.list[f.index - 1];
      if (prev.type === 'categories') { say(name + ' cannot go inside the automatic category list.'); return; }
      if (n.type === 'categories') { say('The automatic category list stays at its level.'); }
      f.list.splice(f.index, 1); prev.children.push(n); prev.open = true;
      say(name + ' moved inside ' + (shown(prev) || 'the item above') + '.');
    } else {
      if (!f.parent) { say(name + ' is already at the top level.'); return; }
      var pf = find(f.parent.uid);
      f.list.splice(f.index, 1); pf.list.splice(pf.index + 1, 0, n);
      say(name + ' moved out of ' + (shown(f.parent) || 'its parent') + '.');
    }
    renderTree(); focusUid(n.uid); changed(); renderSettings();
  }
  function rename(uid) {
    var x = $('.nv-ti[data-uid="' + uid + '"] > .nv-row .nv-lbl', tree), f = find(uid);
    if (!x || !f) return;
    var inp = el('input', { class: 'nv-rename', value: f.node.label, maxlength: 120, placeholder: shown(Object.assign({}, f.node, { label: '' })) || 'Label', 'aria-label': 'Label' });
    var done = false;
    var finish = function (keep) {
      if (done) return; done = true;
      if (keep) { f.node.label = inp.value.trim(); changed(); }
      renderTree(); renderSettings(); focusUid(uid);
    };
    inp.addEventListener('keydown', function (e) { e.stopPropagation(); if (e.key === 'Enter') { e.preventDefault(); finish(true); } else if (e.key === 'Escape') { e.preventDefault(); finish(false); } });
    inp.addEventListener('blur', function () { finish(true); });
    inp.addEventListener('click', function (e) { e.stopPropagation(); });
    x.replaceWith(inp); inp.focus(); inp.select();
  }
  function removeNode(uid) {
    var f = find(uid); if (!f) return;
    var n = f.node, count = 0; each(n.children, function () { count++; });
    var go = count ? ask({ title: 'Remove “' + (shown(n) || 'this item') + '”?', text: 'Its ' + count + ' sub-item' + (count === 1 ? '' : 's') + ' are removed with it. Nothing is deleted from the site until you save.', ok: 'Remove', danger: true }) : Promise.resolve(true);
    go.then(function (yes) {
      if (!yes) return;
      var next = f.list[f.index + 1] || f.list[f.index - 1] || f.parent;
      f.list.splice(f.index, 1);
      if (S.sel === uid || (S.sel && !find(S.sel))) { S.sel = 0; $('#nvSettings').hidden = true; }
      renderTree(); changed(); say((shown(n) || 'Item') + ' removed. Save to apply.');
      if (next) focusUid(next.uid);
    });
  }
  $('#nvExpand').addEventListener('click', function () { each(S.tree, function (n) { n.open = true; }); renderTree(); });
  $('#nvCollapse').addEventListener('click', function () { each(S.tree, function (n) { n.open = false; }); renderTree(); });

  // ------------------------------------------------------------------ drag and drop (pointer events: mouse, pen, touch)
  var drag = null, marker = el('div', { class: 'nv-drop-line', hidden: true });
  tree.parentNode.insertBefore(marker, tree);
  tree.addEventListener('pointerdown', function (e) {
    var h = e.target.closest('.nv-handle'); if (!h || e.button > 0) return;
    var li = h.closest('.nv-ti');
    e.preventDefault();
    drag = { uid: +li.getAttribute('data-uid'), li: li, x: e.clientX, y: e.clientY, on: false, target: null, zone: '', ghost: null, pid: e.pointerId };
    try { h.setPointerCapture(e.pointerId); } catch (x) {}
  });
  tree.addEventListener('pointermove', function (e) {
    if (!drag || e.pointerId !== drag.pid) return;
    if (!drag.on) {
      if (Math.abs(e.clientY - drag.y) + Math.abs(e.clientX - drag.x) < 5) return;
      drag.on = true;
      drag.li.classList.add('is-drag');
      drag.ghost = el('div', { class: 'nv-ghost', text: shown(find(drag.uid).node) || 'Item' });
      document.body.appendChild(drag.ghost);
    }
    e.preventDefault();
    drag.ghost.style.transform = 'translate(' + (e.clientX + 12) + 'px,' + (e.clientY + 8) + 'px)';
    if (e.clientY < 70) window.scrollBy(0, -14); else if (e.clientY > window.innerHeight - 70) window.scrollBy(0, 14);
    var under = document.elementFromPoint(e.clientX, e.clientY);
    var row = under && under.closest ? under.closest('.nv-row') : null;
    $$('.nv-row.is-into', tree).forEach(function (r) { r.classList.remove('is-into'); });
    marker.hidden = true; drag.target = null;
    if (!row || drag.li.contains(row)) return;
    var r = row.getBoundingClientRect(), rel = (e.clientY - r.top) / r.height;
    var zone = rel < 0.3 ? 'before' : rel > 0.7 ? 'after' : 'inside';
    drag.target = +row.parentNode.getAttribute('data-uid'); drag.zone = zone;
    if (zone === 'inside') { row.classList.add('is-into'); return; }
    var box = tree.parentNode.getBoundingClientRect();
    marker.style.top = ((zone === 'before' ? r.top : r.bottom) - box.top) + 'px';
    marker.style.left = (r.left - box.left) + 'px'; marker.style.width = r.width + 'px';
    marker.hidden = false;
  });
  function endDrag(apply) {
    if (!drag) return;
    var d = drag; drag = null;
    if (d.ghost) d.ghost.remove();
    d.li.classList.remove('is-drag');
    marker.hidden = true;
    $$('.nv-row.is-into', tree).forEach(function (r) { r.classList.remove('is-into'); });
    if (apply && d.on && d.target) moveTo(d.uid, d.target, d.zone);
  }
  tree.addEventListener('pointerup', function (e) { if (drag && e.pointerId === drag.pid) endDrag(true); });
  tree.addEventListener('pointercancel', function () { endDrag(false); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && drag) endDrag(false); });
  function moveTo(uid, targetUid, zone) {
    var f = find(uid), t = find(targetUid);
    if (!f || !t || uid === targetUid || contains(f.node, targetUid)) return;   // never into itself or its own sub-items
    f.list.splice(f.index, 1);
    t = find(targetUid);
    if (zone === 'inside' && t.node.type === 'categories') zone = 'after';   // the automatic list holds no items of its own
    if (zone === 'inside') { t.node.children.push(f.node); t.node.open = true; }
    else t.list.splice(t.index + (zone === 'after' ? 1 : 0), 0, f.node);
    renderTree(); focusUid(uid); select(uid, false); changed();
    say((shown(f.node) || 'Item') + ' moved ' + (zone === 'inside' ? 'inside ' : zone + ' ') + (shown(t.node) || 'the item') + '.');
  }

  // ================================================================== item settings
  function field(label, input, hint) {
    var id = 'nvF' + (++S.uid); input.id = id;
    return el('div', { class: 'field' }, [el('label', { for: id, text: label }), input, hint ? el('p', { class: 'hint', text: hint }) : null]);
  }
  function catSelect(sel) {
    var s = el('select', {}, [el('option', { value: '0', text: 'Choose a category…' })]);
    var by = {}; S.st.categories.forEach(function (c) { (by[c.parent] = by[c.parent] || []).push(c); });
    var add = function (p, depth) { (by[p] || []).forEach(function (c) { s.appendChild(el('option', { value: c.id, selected: c.id === sel, text: new Array(depth + 1).join('— ') + c.name + (c.active ? '' : ' (inactive)') })); add(c.id, depth + 1); }); };
    add(0, 0);
    return s;
  }
  function renderSettings() {
    var box = $('#nvSettings'), form = $('#nvSetForm');
    var f = S.sel && S.setOpen ? find(S.sel) : null;
    if (!f) { box.hidden = true; placeSettings(); return; }
    var n = f.node; box.hidden = false; form.replaceChildren();
    var upd = function (fn, full) { return function (e) { fn(e.target); changed(); if (full) { renderTree(); renderSettings(); } else { refreshRow(); } }; };
    var refreshRow = function () { var keep = document.activeElement; renderTree(); if (keep && form.contains(keep)) keep.focus(); };
    var type = el('select', {});
    Object.keys(S.st.types).forEach(function (k) { type.appendChild(el('option', { value: k, text: S.st.types[k], selected: k === n.type })); });
    type.addEventListener('change', upd(function (t) { n.type = t.value; n.target = 0; n.target_name = ''; n.problem = ''; n.url = n.type === 'action' ? 'drawer' : n.type === 'categories' ? 'top' : (n.type === 'internal' ? '/' : n.type === 'external' ? 'https://' : ''); }, true));
    var label = el('input', { value: n.label, maxlength: 120, placeholder: ['category', 'page', 'article'].indexOf(n.type) >= 0 ? (shown(Object.assign({}, n, { label: '' })) || '') : '' });
    label.addEventListener('input', upd(function (t) { n.label = t.value; }));
    form.append(
      field('Label', label, ['category', 'page', 'article'].indexOf(n.type) >= 0 ? 'Leave it blank to use the ' + n.type + '’s own name: it then follows renames.' : ''),
      field('Links to', type)
    );
    if (n.type === 'categories') form.firstChild.hidden = true;   // each category shows its own name
    if (n.type === 'category') {
      var cs = catSelect(n.target);
      cs.addEventListener('change', upd(function (t) { n.target = +t.value; n.problem = ''; }, true));
      form.append(field('Category', cs, 'The link follows the category: a new name or address shows up here automatically. Inactive categories are not shown to readers.'));
    } else if (n.type === 'page') {
      var ps = el('select', {}, [el('option', { value: '0', text: 'Choose a page…' })]);
      S.st.pages.forEach(function (p) { ps.appendChild(el('option', { value: p.id, selected: p.id === n.target, text: p.title + ' (' + p.path + ')' + (p.public ? '' : ' (not published)') })); });
      ps.addEventListener('change', upd(function (t) { n.target = +t.value; n.problem = ''; }, true));
      form.append(field('Page', ps));
    } else if (n.type === 'article') {
      var cur = el('p', { class: 'hint', text: n.target ? 'Linked: ' + (n.target_name || 'article #' + n.target) : 'No article chosen yet.' });
      var q = el('input', { type: 'search', placeholder: 'Search published articles', 'aria-label': 'Search for another article' });
      var res = el('ul', { class: 'nv-pick', 'aria-live': 'polite' });
      articleSearch(q, res, function (a) { n.target = a.id; n.target_name = a.title; n.problem = ''; changed(); renderTree(); renderSettings(); });
      form.append(el('div', { class: 'field' }, [el('span', { class: 'f-lbl', text: 'Article' }), cur, q, res]));
    } else if (n.type === 'categories') {
      var ls = el('select', {});
      Object.keys(S.st.lists).forEach(function (k) { ls.appendChild(el('option', { value: k, text: S.st.lists[k], selected: k === n.url })); });
      ls.addEventListener('change', upd(function (t) { n.url = t.value; }, true));
      form.append(field('Categories', ls, 'Shows every active category marked “Show in menu” in Admin → Categories, in their order. New categories appear here by themselves.'),
        el('button', { type: 'button', class: 'btn ghost sm', onclick: function () {
          var f2 = find(n.uid); if (!f2) return;
          var items = autoCats(n);
          var have = {}; f2.list.forEach(function (x) { have[key(x)] = true; });
          items = items.filter(function (x) { return !have[key(x)]; });
          f2.list.splice.apply(f2.list, [f2.index, 1].concat(items));
          S.sel = 0; $('#nvSettings').hidden = true; renderTree(); changed();
          say(items.length + ' categories added as separate items. Save to apply.'); if (items[0]) focusUid(items[0].uid);
        } }, [fa('list'), 'Turn into separate items (to reorder or rename them)']));
    } else if (n.type === 'action') {
      var as = el('select', {});
      Object.keys(S.st.actions).forEach(function (k) { as.appendChild(el('option', { value: k, text: S.st.actions[k], selected: k === n.url })); });
      as.addEventListener('change', upd(function (t) { n.url = t.value; }, true));
      form.append(field('What it does', as));
    } else {
      var u = el('input', { value: n.url, maxlength: 500, placeholder: n.type === 'internal' ? '/contact-us.php' : 'https://example.com' });
      var msg = el('p', { class: 'err-msg', hidden: validUrl(n.type, n.url) || n.url === '', text: n.type === 'internal' ? 'Use an address on this site that starts with / (no spaces).' : 'Use a full address starting with https:// (or mailto: / tel:).' });
      u.addEventListener('input', upd(function (t) { n.url = t.value.trim(); msg.hidden = validUrl(n.type, n.url); }));
      form.append(field('Address', u), msg);
    }
    var nt = el('input', { type: 'checkbox', checked: n.new_tab });
    nt.addEventListener('change', upd(function (t) { n.new_tab = t.checked; }));
    var on = el('input', { type: 'checkbox', checked: n.is_active });
    on.addEventListener('change', upd(function (t) { n.is_active = t.checked; }));
    var ic = el('input', { value: n.icon, maxlength: 60, placeholder: 'house, newspaper, regular:bell …' });
    var icPrev = el('span', { class: 'nv-ico-prev', 'aria-hidden': 'true' });
    var drawIc = function () {
      icPrev.replaceChildren();
      var v = ic.value.trim().toLowerCase().replace(/^fa-(solid|regular)\s+/, '$1:').replace(/^(solid|regular)\s+/, '$1:').replace(/(^|:)fa-/, '$1');
      if (/^((solid|regular):)?[a-z0-9]+(-[a-z0-9]+)*$/.test(v)) icPrev.appendChild(el('i', { class: (v.indexOf('regular:') === 0 ? 'fa-regular fa-' + v.slice(8) : 'fa-solid fa-' + v.replace('solid:', '')) }));
    };
    ic.addEventListener('input', upd(function (t) { n.icon = t.value.trim(); drawIc(); }));
    drawIc();
    var ds = el('input', { value: n.description, maxlength: 255 });
    ds.addEventListener('input', upd(function (t) { n.description = t.value; }));
    var cl = el('input', { value: n.css_class, maxlength: 120, spellcheck: 'false' });
    cl.addEventListener('input', upd(function (t) { n.css_class = t.value; }));
    var vs = el('select', {});
    Object.keys(S.st.visibility).forEach(function (k) { vs.appendChild(el('option', { value: k, text: S.st.visibility[k], selected: k === n.visibility })); });
    vs.addEventListener('change', upd(function (t) { n.visibility = t.value; }));
    form.append(
      el('label', { class: 'check' }, [on, ' Shown on the site']),
      el('label', { class: 'check' }, [nt, ' Open in a new tab']),
      el('div', { class: 'nv-ico-f' }, [field('Icon (optional)', ic, 'A Font Awesome name (fontawesome.com/icons), solid by default; “regular:” for the outline style.'), icPrev]),
      field('Description (optional)', ds, 'Shown under the label in drop-downs, and as a tooltip.'),
      field('CSS classes (optional)', cl, 'For your own styles: letters, digits, - and _.'),
      field('Show on', vs),
      el('div', { class: 'btn-group nv-pos', role: 'group', 'aria-label': 'Move the item' }, [
        el('button', { type: 'button', class: 'btn ghost sm', onclick: function () { keyMove(find(n.uid), 'ArrowUp'); } }, [fa('arrow-up'), 'Up']),
        el('button', { type: 'button', class: 'btn ghost sm', onclick: function () { keyMove(find(n.uid), 'ArrowDown'); } }, [fa('arrow-down'), 'Down']),
        el('button', { type: 'button', class: 'btn ghost sm', onclick: function () { keyMove(find(n.uid), 'ArrowRight'); } }, [fa('indent'), 'Into the item above']),
        el('button', { type: 'button', class: 'btn ghost sm', onclick: function () { keyMove(find(n.uid), 'ArrowLeft'); } }, [fa('outdent'), 'Out of its parent']),
        el('button', { type: 'button', class: 'btn ghost sm danger', onclick: function () { removeNode(n.uid); } }, [fa('trash-can'), 'Remove'])
      ])
    );
    if (n.problem) form.insertBefore(el('p', { class: 'alert alert-warning', text: n.problem }), form.firstChild);
  }
  $('#nvSetClose').addEventListener('click', function () { var u = S.sel; setBox.hidden = true; S.setOpen = false; renderTree(); if (u) focusUid(u); });

  // ================================================================== adding items
  var tabs = $$('.nv-add-tabs [role="tab"]');
  tabs.forEach(function (t) {
    t.addEventListener('click', function () { tabs.forEach(function (x) { var on = x === t; x.setAttribute('aria-selected', on ? 'true' : 'false'); $('#' + x.getAttribute('aria-controls')).hidden = !on; }); });
    t.addEventListener('keydown', function (e) {
      var i = tabs.indexOf(t), j = e.key === 'ArrowRight' ? i + 1 : e.key === 'ArrowLeft' ? i - 1 : -9;
      if (j === -9) return;
      e.preventDefault(); var nx = tabs[(j + tabs.length) % tabs.length]; nx.focus(); nx.click();
    });
  });
  function renderPickers() {
    var cl = $('#nvCatList'); cl.replaceChildren();
    var by = {}; S.st.categories.forEach(function (c) { (by[c.parent] = by[c.parent] || []).push(c); });
    var add = function (p, depth) {
      (by[p] || []).forEach(function (c) {
        cl.appendChild(el('li', { 'data-name': c.name.toLowerCase(), style: '--d:' + depth }, [el('label', { class: 'check' }, [
          el('input', { type: 'checkbox', value: c.id }), ' ' + c.name, !c.active ? el('span', { class: 'pill', text: 'Inactive' }) : null
        ])]));
        add(c.id, depth + 1);
      });
    };
    add(0, 0);
    var pl = $('#nvPageList'); pl.replaceChildren();
    S.st.pages.forEach(function (p) {
      pl.appendChild(el('li', {}, [el('label', { class: 'check' }, [el('input', { type: 'checkbox', value: p.id }), ' ' + p.title + ' ', el('small', { class: 'muted', text: p.path }), !p.public ? el('span', { class: 'pill', text: 'Not published' }) : null])]));
    });
  }
  $('#nvCatFilter').addEventListener('input', function () {
    var q = this.value.trim().toLowerCase();
    $$('#nvCatList li').forEach(function (li) { li.hidden = q !== '' && li.getAttribute('data-name').indexOf(q) < 0; });
  });
  /** add nodes at the end of the top level (or inside the selected item when it is chosen as the parent) */
  function addNodes(list, what) {
    if (!S.menu || !list.length) return;
    var existing = {}; S.tree.forEach(function (n) { existing[key(n)] = true; });
    var added = 0, skipped = 0, last = null;
    list.forEach(function (n) { if (existing[key(n)]) { skipped++; return; } existing[key(n)] = true; S.tree.push(n); added++; last = n; });
    renderTree(); changed();
    if (last) { select(last.uid, false); focusUid(last.uid); }
    var msg = added + ' ' + what + ' added' + (skipped ? '; ' + skipped + ' already in the menu (not added twice)' : '') + '. Save to apply.';
    setStatus(msg, skipped && !added ? 'err' : 'dirty'); say(msg);
  }
  $('#nvCatAdd').addEventListener('click', function () {
    var ids = $$('#nvCatList input:checked').map(function (i) { return +i.value; }), subs = $('#nvCatSubs').checked;
    var picked = {}; ids.forEach(function (i) { picked[i] = true; });
    var kids = function (id) {
      return S.st.categories.filter(function (c) { return c.parent === id && c.active; }).map(function (c) {
        var n = node({ type: 'category', target: c.id }); n.children = kids(c.id); return n;
      });
    };
    // a picked category whose parent is also picked (with sub-categories) is already in that drop-down
    var nodes = ids.filter(function (id) { var c = catById(id); return !(subs && c && c.parent && picked[c.parent]); }).map(function (id) {
      var n = node({ type: 'category', target: id }); if (subs) n.children = kids(id); return n;
    });
    addNodes(nodes, nodes.length === 1 ? 'category' : 'categories');
    $$('#nvCatList input:checked').forEach(function (i) { i.checked = false; });
  });
  $('#nvCatAuto').addEventListener('click', function () {
    addNodes([node({ type: 'categories', url: $('#nvCatSubs').checked ? 'subs' : 'top' })], 'automatic category list');
  });
  $('#nvPageAdd').addEventListener('click', function () {
    var nodes = $$('#nvPageList input:checked').map(function (i) { return node({ type: 'page', target: +i.value }); });
    addNodes(nodes, nodes.length === 1 ? 'page' : 'pages');
    $$('#nvPageList input:checked').forEach(function (i) { i.checked = false; });
  });
  function articleSearch(input, list, pick) {
    var t = 0, seq = 0;
    input.addEventListener('input', function () {
      clearTimeout(t);
      var q = input.value.trim();
      if (q.length < 2) { list.replaceChildren(); return; }
      t = setTimeout(function () {
        var my = ++seq;
        fetch(LOOKUP + '?q=' + encodeURIComponent(q), { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
          if (my !== seq) return;
          list.replaceChildren();
          (d.items || []).forEach(function (a) {
            list.appendChild(el('li', {}, [el('button', { type: 'button', class: 'nv-pick-btn', onclick: function () { pick(a); input.value = ''; list.replaceChildren(); } }, [fa('plus'), ' ' + a.title + ' ', el('small', { class: 'muted', text: a.date })])]));
          });
          if (!(d.items || []).length) list.appendChild(el('li', { class: 'hint', text: 'No published article matches.' }));
        }).catch(function () { list.replaceChildren(el('li', { class: 'err-msg', text: 'Search failed. Try again.' })); });
      }, 250);
    });
  }
  articleSearch($('#nvArtQ'), $('#nvArtList'), function (a) { addNodes([node({ type: 'article', target: a.id, target_name: a.title })], 'article'); });
  $('#nvLinkForm').addEventListener('submit', function (e) {
    e.preventDefault();
    var label = $('#nvLinkLabel').value.trim(), url = $('#nvLinkUrl').value.trim(), err = $('#nvLinkErr');
    var type = url.charAt(0) === '/' ? 'internal' : 'external';
    var msg = !label ? 'Give the link a label.' : !validUrl(type, url) ? (type === 'internal' ? 'Addresses on this site start with / and have no spaces.' : 'Use a full address starting with https:// (or mailto: / tel:).') : '';
    err.textContent = msg; err.hidden = !msg;
    if (msg) { (label ? $('#nvLinkUrl') : $('#nvLinkLabel')).focus(); return; }
    addNodes([node({ type: type, label: label, url: url })], 'link');
    this.reset();
  });

  // ================================================================== live preview
  $$('[data-prev]').forEach(function (b) {
    b.addEventListener('click', function () { S.prev = b.getAttribute('data-prev'); $$('[data-prev]').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); }); renderPreview(); });
  });
  function shownOn(n, dev) {
    var v = n.visibility;
    if (!n.is_active || n.problem || (['category', 'page', 'article'].indexOf(n.type) >= 0 && !n.target)) return false;
    if (n.type === 'category') { var c = catById(n.target); if (!c || !c.active) return false; }
    if (n.type === 'page') { var p = pageById(n.target); if (!p || !p.public) return false; }
    if (dev === 'desktop') return v !== 'mobile' && v !== 'hide_desktop';
    return v !== 'desktop' && v !== 'hide_mobile';
  }
  function renderPreview() {
    var box = $('#nvPreview'); box.replaceChildren();
    if (!S.menu) return;
    var dev = S.prev;
    var on = $('#nvMenuOn').checked;
    if (!on) box.appendChild(el('p', { class: 'alert alert-warning', text: 'This menu is disabled: readers do not see it anywhere.' }));
    var link = function (n) {
      return el('a', { href: '#', class: 'nvp-a', tabindex: '-1', onclick: function (e) { e.preventDefault(); select(n.uid, true); } }, [
        n.icon ? el('i', { class: (n.icon.indexOf('regular:') === 0 ? 'fa-regular fa-' + n.icon.slice(8) : 'fa-solid fa-' + n.icon) + ' nvp-ic', 'aria-hidden': 'true' }) : null,
        shown(n) || 'Untitled', n.new_tab ? el('i', { class: 'fa-solid fa-up-right-from-square nvp-ext', 'aria-hidden': 'true' }) : null]);
    };
    var max = +$('#nvMenuMax').value || 0;
    if (dev === 'desktop') {
      var bar = el('ul', { class: 'nvp-bar' });
      var top = previewList(S.tree).filter(function (n) { return shownOn(n, 'desktop') && !(n.type === 'action' && n.url === 'drawer'); });
      var sub = function (list) {
        var kids = previewList(list).filter(function (k) { return shownOn(k, 'desktop'); });
        if (!kids.length) return null;
        return el('ul', { class: 'nvp-drop' }, kids.map(function (k) { var s = sub(k.children); return el('li', { class: s ? 'has-sub' : '' }, [link(k), k.description ? el('small', { text: k.description }) : null, s]); }));
      };
      top.forEach(function (n, i) {
        if (max && i === max) bar.appendChild(el('li', { class: 'nvp-more' }, [el('span', { text: 'More ▾' })]));
        if (max && i >= max) return;
        var s = sub(n.children);
        bar.appendChild(el('li', { class: s ? 'has-sub' : '' }, [link(n), s]));
      });
      box.appendChild(top.length ? el('div', { class: 'nvp-desk' }, [bar]) : el('p', { class: 'hint', text: 'Nothing is shown on desktops.' }));
      if (max && top.length > max) box.appendChild(el('p', { class: 'hint', text: (top.length - max) + ' more item(s) are in “More” (and items that do not fit move there too).' }));
    } else {
      var list = function (items, depth) {
        var kids = previewList(items).filter(function (k) { return shownOn(k, 'mobile') && !(k.type === 'action' && k.url === 'drawer'); });
        return el('ul', { class: 'nvp-list' + (depth ? ' nvp-sub' : '') }, kids.map(function (k) {
          var s = k.children.length ? list(k.children, depth + 1) : null;
          if (s && !s.children.length) s = null;
          return el('li', {}, s ? [el('details', { open: true }, [el('summary', {}, [link(k)]), s])] : [link(k)]);
        }));
      };
      var l = list(S.tree, 0);
      box.appendChild(l.children.length ? el('div', { class: 'nvp-phone' }, [l]) : el('p', { class: 'hint', text: 'Nothing is shown on phones.' }));
    }
  }

  // ================================================================== start
  loadState().then(function () {
    if (!S.st) return;
    var want = +(new URLSearchParams(location.search).get('menu') || 0);
    if (!want) { try { want = +(localStorage.getItem('rc-nav-menu') || 0); } catch (e) {} }
    if (!want) {                                      // first visit: the main menu (the one in the primary header)
      var prim = S.st.locations.filter(function (l) { return l.slug === 'primary'; })[0];
      want = prim && prim.assign && prim.assign.all ? prim.assign.all : 0;
    }
    var m = S.st.menus.filter(function (x) { return x.id === want; })[0] || S.st.menus[0];
    if (m) openMenu(m.id, true); else $('#nvNoMenu').hidden = false;
  });
})();
