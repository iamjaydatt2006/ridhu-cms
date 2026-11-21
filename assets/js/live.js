/* Live blog: checks for changes, shows new updates, loads earlier ones.
 * The server sends rendered HTML; this script only places it. Each check asks for changes after the
 * revision the page already has, so nothing is downloaded twice.
 * Also: relative times, Jump to latest, manual refresh, headlines-only view, share / copy link,
 * and opening a link to one update (#update-N) scrolls to it and highlights it. */
(function () {
  'use strict';
  var root = document.getElementById('live-updates');
  if (!root || root.dataset.ready === '1') { return; }
  root.dataset.ready = '1';

  var feed = document.getElementById('lb-feed');
  var pinned = document.getElementById('lb-pinned');
  var newBox = document.getElementById('lb-new');
  var newBtn = document.getElementById('lb-new-btn');
  var newTxt = document.getElementById('lb-new-t');
  var live = document.getElementById('lb-live');
  var errEl = document.getElementById('lb-err');
  var more = document.getElementById('lb-more');
  var pager = root.querySelector('.lb-pager');
  var empty = document.getElementById('lb-empty');
  var tools = document.getElementById('lb-tools');
  var st = {
    id: root.dataset.id, rev: parseInt(root.dataset.rev, 10) || 0, order: root.dataset.order === 'oldest' ? 'oldest' : 'newest',
    base: (parseInt(root.dataset.refresh, 10) || 30) * 1000, delay: 0, timer: 0, fails: 0, busy: false,
    offset: parseInt(root.dataset.offset, 10) || 0, poll: root.dataset.poll === '1', queue: [], tz: root.dataset.tz || undefined
  };
  st.delay = st.base;
  var reduced = matchMedia('(prefers-reduced-motion: reduce)').matches;

  function say(msg) { live.textContent = ''; setTimeout(function () { live.textContent = msg; }, 30); }
  function el(html) { var t = document.createElement('template'); t.innerHTML = html.trim(); return t.content.firstElementChild; }
  function byId(id) { return document.getElementById('update-' + id); }
  function plural(n, a, b) { return n + ' ' + (n === 1 ? a : b); }
  function sortOf(n) { return parseFloat(n.dataset.sort || (parseInt(n.dataset.ts, 10) * 1000)) || 0; }

  /* ---------- relative times (same rules as App\LiveView::ago) ---------- */
  var DAY = 86400;
  function fmt(ts, opts) {
    try { return new Intl.DateTimeFormat('en-GB', Object.assign(st.tz ? { timeZone: st.tz } : {}, opts)).format(new Date(ts * 1000)); }   // no tz: the reader's own
    catch (e) { return new Date(ts * 1000).toLocaleString(); }
  }
  function clock(ts) {
    try { return new Intl.DateTimeFormat('en-US', Object.assign(st.tz ? { timeZone: st.tz } : {}, { hour: 'numeric', minute: '2-digit', hour12: true })).format(new Date(ts * 1000)); }
    catch (e) { return ''; }
  }
  function ago(ts) {
    var d = Math.floor(Date.now() / 1000) - ts;
    if (d < 60) { return 'Just now'; }
    if (d < 3600) { var m = Math.floor(d / 60); return plural(m, 'minute ago', 'minutes ago'); }
    if (d < DAY) { var h = Math.floor(d / 3600); return plural(h, 'hour ago', 'hours ago'); }
    return fmt(ts, { day: 'numeric', month: 'long', year: 'numeric' }) + ', ' + clock(ts);
  }
  function refreshTimes(scope) {
    var now = Math.floor(Date.now() / 1000);
    (scope || root).querySelectorAll('time.lb-ago[data-ts]').forEach(function (t) {
      var ts = parseInt(t.dataset.ts, 10);
      if (!ts) { return; }
      var txt = ago(ts);
      if (t.textContent !== txt) { t.textContent = txt; }
      var c = t.closest('.lb-up-head'); c = c && c.querySelector('.lb-clock');
      if (c) { c.hidden = now - ts >= DAY; }
    });
  }

  /* ---------- placing updates ---------- */
  /* Put an update in the right place by its position (pinned ones in the pinned box, newest first). */
  function place(node, isPinned) {
    var box = isPinned ? pinned : feed;
    var s = sortOf(node), id = +node.dataset.id;
    var kids = box.querySelectorAll(':scope > .lb-up');
    var before = null;
    var desc = isPinned || st.order === 'newest';
    for (var i = 0; i < kids.length; i++) {
      var k = sortOf(kids[i]), kid = +kids[i].dataset.id;
      if (desc ? s > k || (s === k && id > kid) : s < k || (s === k && id < kid)) { before = kids[i]; break; }
    }
    // In "oldest first" with more pages to load, a new update belongs after pages not yet shown: hold it.
    if (!isPinned && st.order === 'oldest' && !before && pager && !pager.hidden) { return false; }
    box.insertBefore(node, before);
    if (isPinned) { pinned.hidden = false; }
    if (empty) { empty.hidden = true; }
    refreshTimes(node);
    enhance(node);
    return true;
  }

  function feedTopVisible() {
    var r = (pinned.hidden ? feed : pinned).getBoundingClientRect();
    return r.top >= 0 && r.top < window.innerHeight * 0.6 && !root.contains(document.activeElement);
  }

  function showQueue() {
    var n = st.queue.length;
    newBox.hidden = n === 0;
    if (n) { newTxt.textContent = plural(n, 'new update', 'new updates') + ' available'; }
  }

  function flush(focus) {
    var first = null;
    st.queue.sort(function (a, b) { return (a.sort || a.ts * 1000) - (b.sort || b.ts * 1000); });
    st.queue.forEach(function (it) {
      if (byId(it.id)) { return; }
      var n = el(it.html);
      if (place(n, it.pinned)) {
        n.classList.add('is-new');
        setTimeout(function () { n.classList.remove('is-new'); }, 3000);
        if (!first || st.order === 'newest') { first = n; }
      }
    });
    st.queue = [];
    showQueue();
    if (focus && first) { first.setAttribute('tabindex', '-1'); first.focus({ preventScroll: true }); first.scrollIntoView({ block: 'start', behavior: reduced ? 'auto' : 'smooth' }); }
  }

  function apply(r) {
    st.rev = r.rev;
    var added = 0;
    r.removed.forEach(function (id) {
      var n = byId(id); if (n) { n.remove(); }
      st.queue = st.queue.filter(function (q) { return q.id !== id; });
    });
    r.changed.forEach(function (it) {
      var cur = byId(it.id);
      if (cur) {                                   // an edit, pinned / unpinned, or moved by an editor
        var n = el(it.html);
        if ((cur.parentNode === pinned) !== it.pinned || sortOf(cur) !== sortOf(n)) { cur.remove(); place(n, it.pinned); }
        else { cur.replaceWith(n); refreshTimes(n); enhance(n); }
        return;
      }
      var was = st.queue.length;
      st.queue = st.queue.filter(function (q) { return q.id !== it.id; });   // an edit of a queued one replaces it
      if (st.queue.length === was) { added++; }
      st.queue.push(it);
    });
    if (!pinned.querySelector('.lb-up')) { pinned.hidden = true; }
    if (st.queue.length && feedTopVisible()) { flush(false); } else { showQueue(); }
    if (added) { say(plural(added, 'new update', 'new updates') + ' published.'); }
    var t = document.getElementById('lb-total'); if (t) { t.textContent = r.total.toLocaleString(); }
    if (r.updated) { var u = document.getElementById('lb-updated'); if (u) { u.dateTime = r.updated.iso; u.textContent = r.updated.text; } }
    var status = document.getElementById('lb-status');
    if (status && status.dataset.state !== r.state) {
      status.dataset.state = r.state;
      var s = status.querySelector('.lb-state-t'); if (s) { s.textContent = r.stateLabel; s.hidden = false; }
      var badge = status.querySelector('.lb-live'); if (badge && r.state !== 'live') { badge.remove(); }
      if (r.state === 'ended') { st.poll = false; say('Coverage has ended.'); var rb = document.getElementById('lb-refresh'); if (rb) { rb.hidden = true; } }
    }
    return added;
  }

  /* ---------- polling ---------- */
  function schedule() {
    clearTimeout(st.timer);
    if (st.poll && !document.hidden) { st.timer = setTimeout(check, st.delay); }
  }

  function check(manual) {
    if (st.busy || (!st.poll && !manual)) { return Promise.resolve(null); }
    st.busy = true;
    return fetch(root.dataset.endpoint + '?id=' + encodeURIComponent(st.id) + '&rev=' + st.rev, { headers: { Accept: 'application/json' }, credentials: 'omit', cache: manual ? 'no-cache' : 'default' })
      .then(function (res) {
        if (res.status === 304) { return { ok: true, unchanged: true }; }
        if (!res.ok) { throw new Error('HTTP ' + res.status); }
        return res.json();
      })
      .then(function (r) {
        st.fails = 0; st.delay = st.base; errEl.hidden = true;
        return !r.unchanged && r.ok ? apply(r) : 0;
      })
      .catch(function () {
        st.fails++;
        st.delay = Math.min(st.delay * 2, 300000);   // back off, at most 5 minutes
        if (st.fails >= 3 || manual) { errEl.hidden = false; errEl.textContent = 'Could not check for new updates. Trying again in ' + Math.round(st.delay / 1000) + ' seconds.'; }
        return null;
      })
      .then(function (n) { st.busy = false; schedule(); return n; });
  }

  newBtn.addEventListener('click', function () { flush(true); say('New updates shown.'); });

  document.addEventListener('visibilitychange', function () {
    if (document.hidden) { clearTimeout(st.timer); } else { refreshTimes(); if (st.poll) { st.delay = st.base; check(); } }
  });

  /* ---------- earlier (or later) updates ---------- */
  function loadMore(focus) {
    if (!more || more.getAttribute('aria-disabled') === 'true' || !pager || pager.hidden) { return Promise.resolve(false); }
    more.setAttribute('aria-disabled', 'true');
    feed.setAttribute('aria-busy', 'true');
    return fetch(root.dataset.endpoint + '?id=' + encodeURIComponent(st.id) + '&order=' + st.order + '&offset=' + st.offset, { headers: { Accept: 'application/json' }, credentials: 'omit' })
      .then(function (res) { if (!res.ok) { throw new Error(); } return res.json(); })
      .then(function (r) {
        var t = document.createElement('template'); t.innerHTML = r.html;
        var firstNew = null;
        Array.prototype.slice.call(t.content.children).forEach(function (n) {
          if (!byId(n.dataset.id)) { feed.appendChild(n); refreshTimes(n); enhance(n); firstNew = firstNew || n; }
        });
        st.offset += r.count;
        pager.hidden = !r.more;
        if (focus && firstNew) { firstNew.setAttribute('tabindex', '-1'); firstNew.focus(); }
        say(plural(r.count, 'more update', 'more updates') + ' loaded.');
        if (!r.more && st.queue.length) { flush(false); }
        return true;
      })
      .catch(function () { errEl.hidden = false; errEl.textContent = 'Could not load more updates. Please try again.'; return false; })
      .then(function (ok) { more.removeAttribute('aria-disabled'); feed.setAttribute('aria-busy', 'false'); return ok; });
  }
  if (more) { more.addEventListener('click', function (e) { e.preventDefault(); loadMore(true); }); }

  /* ---------- share / copy link ---------- */
  function enhance(scope) {
    if (navigator.share) { (scope || root).querySelectorAll('.lb-native[hidden]').forEach(function (b) { b.hidden = false; }); }
  }
  function flash(b, text) {
    var lab = b.lastChild, o = lab.textContent;
    lab.textContent = text;
    setTimeout(function () { lab.textContent = o; }, 2000);
  }
  function copy(url, b) {
    var ok = function () { flash(b, 'Link copied'); say('Link to this update copied.'); };
    if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(url).then(ok, function () { prompt('Copy this link:', url); }); }
    else { prompt('Copy this link:', url); }
  }
  root.addEventListener('click', function (e) {
    var b = e.target.closest('.lb-share');
    if (!b) { return; }
    var hash = b.dataset.share || b.dataset.native;
    var url = location.origin + location.pathname + hash;
    if (b.dataset.native && navigator.share) {
      navigator.share({ title: b.dataset.title || document.title, url: url }).catch(function () {});
      return;
    }
    copy(url, b);
  });

  /* ---------- tools: jump to latest, refresh, headlines only ---------- */
  if (tools) {
    tools.hidden = false;
    var jump = document.getElementById('lb-jump');
    var refresh = document.getElementById('lb-refresh');
    var collapse = document.getElementById('lb-collapse');
    jump.addEventListener('click', function () {
      if (st.order === 'oldest') { location.href = root.dataset.newestUrl; return; }   // the latest are on the newest-first page
      flush(false);
      var first = feed.querySelector(':scope > .lb-up');
      var target = first || root;
      target.setAttribute('tabindex', '-1');
      target.scrollIntoView({ block: 'start', behavior: reduced ? 'auto' : 'smooth' });
      target.focus({ preventScroll: true });
    });
    if (refresh) {
      refresh.addEventListener('click', function () {
        refresh.setAttribute('aria-disabled', 'true');
        check(true).then(function (n) {
          refresh.removeAttribute('aria-disabled');
          if (st.queue.length) { flush(true); say(plural(n || st.queue.length, 'new update', 'new updates') + ' shown.'); }
          else if (n !== null) { say('No new updates.'); }
          refreshTimes();
        });
      });
    }
    collapse.addEventListener('click', function () {
      var on = !root.classList.contains('is-compact');
      root.classList.toggle('is-compact', on);
      collapse.setAttribute('aria-pressed', on ? 'true' : 'false');
      collapse.querySelector('span').textContent = on ? 'Show full updates' : 'Headlines only';
      say(on ? 'Showing headlines only.' : 'Showing full updates.');
    });
  }

  /* ---------- a link to one update: #update-N ---------- */
  function highlight(n) {
    n.classList.remove('is-target'); void n.offsetWidth; n.classList.add('is-target');
    n.setAttribute('tabindex', '-1');
    n.scrollIntoView({ block: 'start', behavior: 'auto' });   // scroll-margin-top keeps it clear of the sticky header
    n.focus({ preventScroll: true });
    if (root.classList.contains('is-compact') && collapse) { collapse.click(); }
  }
  function openHash(tries) {
    var m = /^#update-(\d+)$/.exec(location.hash);
    if (!m) { return; }
    var n = byId(m[1]);
    if (n) { highlight(n); return; }
    // not on this page yet: load earlier pages until it appears (up to 20)
    if ((tries || 0) < 20 && pager && !pager.hidden) {
      loadMore(false).then(function (ok) { if (ok) { openHash((tries || 0) + 1); } });
    }
  }
  window.addEventListener('hashchange', function () { openHash(0); });

  refreshTimes();
  enhance(root);
  setInterval(function () { if (!document.hidden) { refreshTimes(); } }, 30000);
  openHash(0);
  schedule();
})();
