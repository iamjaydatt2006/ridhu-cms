/* Live blog: checks for changes, shows new updates, loads earlier ones.
 * The server sends rendered HTML; this script only places it. Each check asks for changes after the
 * revision the page already has, so nothing is downloaded twice. */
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
  var st = {
    id: root.dataset.id, rev: parseInt(root.dataset.rev, 10) || 0, order: root.dataset.order === 'oldest' ? 'oldest' : 'newest',
    base: (parseInt(root.dataset.refresh, 10) || 30) * 1000, delay: 0, timer: 0, fails: 0, busy: false,
    offset: parseInt(root.dataset.offset, 10) || 0, poll: root.dataset.poll === '1', queue: []
  };
  st.delay = st.base;

  function say(msg) { live.textContent = ''; setTimeout(function () { live.textContent = msg; }, 30); }
  function el(html) { var t = document.createElement('template'); t.innerHTML = html.trim(); return t.content.firstElementChild; }
  function byId(id) { return document.getElementById('update-' + id); }
  function plural(n, a, b) { return n + ' ' + (n === 1 ? a : b); }

  /* Put an update in the right place by its time (and pinned ones in the pinned box). */
  function place(node, isPinned) {
    var box = isPinned ? pinned : feed;
    var ts = parseInt(node.dataset.ts, 10);
    var kids = box.querySelectorAll(':scope > .lb-up');
    var before = null;
    for (var i = 0; i < kids.length; i++) {
      var k = parseInt(kids[i].dataset.ts, 10);
      if (isPinned || st.order === 'newest' ? ts > k || (ts === k && +node.dataset.id > +kids[i].dataset.id) : ts < k || (ts === k && +node.dataset.id < +kids[i].dataset.id)) { before = kids[i]; break; }
    }
    // In "oldest first" with more pages to load, a new update belongs after pages not yet shown: hold it.
    if (!isPinned && st.order === 'oldest' && !before && pager && !pager.hidden) { return false; }
    box.insertBefore(node, before);
    if (isPinned) { pinned.hidden = false; }
    if (empty) { empty.hidden = true; }
    return true;
  }

  function feedTopVisible() {
    var r = (pinned.hidden ? feed : pinned).getBoundingClientRect();
    return r.top >= 0 && r.top < window.innerHeight * 0.6 && !root.contains(document.activeElement);
  }

  function showQueue() {
    var n = st.queue.length;
    newBox.hidden = n === 0;
    if (n) { newTxt.textContent = plural(n, 'new update', 'new updates'); }
  }

  function flush(focus) {
    var first = null;
    st.queue.sort(function (a, b) { return a.ts - b.ts; });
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
    if (focus && first) { first.setAttribute('tabindex', '-1'); first.focus({ preventScroll: true }); first.scrollIntoView({ block: 'start', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' }); }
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
      if (cur) {                                   // an edit, or pinned / unpinned
        var n = el(it.html);
        if ((cur.parentNode === pinned) !== it.pinned) { cur.remove(); place(n, it.pinned); } else { cur.replaceWith(n); }
        return;
      }
      if (!st.queue.some(function (q) { return q.id === it.id; })) { st.queue.push(it); added++; }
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
      if (r.state === 'ended') { st.poll = false; say('Coverage has ended.'); }
    }
  }

  function schedule() {
    clearTimeout(st.timer);
    if (st.poll && !document.hidden) { st.timer = setTimeout(check, st.delay); }
  }

  function check() {
    if (st.busy || !st.poll) { return; }
    st.busy = true;
    fetch(root.dataset.endpoint + '?id=' + encodeURIComponent(st.id) + '&rev=' + st.rev, { headers: { Accept: 'application/json' }, credentials: 'omit' })
      .then(function (res) {
        if (res.status === 304) { return { ok: true, unchanged: true }; }
        if (!res.ok) { throw new Error('HTTP ' + res.status); }
        return res.json();
      })
      .then(function (r) {
        st.fails = 0; st.delay = st.base; errEl.hidden = true;
        if (!r.unchanged && r.ok) { apply(r); }
      })
      .catch(function () {
        st.fails++;
        st.delay = Math.min(st.delay * 2, 300000);   // back off, at most 5 minutes
        if (st.fails >= 3) { errEl.hidden = false; errEl.textContent = 'Could not check for new updates. Trying again in ' + Math.round(st.delay / 1000) + ' seconds.'; }
      })
      .then(function () { st.busy = false; schedule(); });
  }

  newBtn.addEventListener('click', function () { flush(true); say('New updates shown.'); });

  document.addEventListener('visibilitychange', function () {
    if (document.hidden) { clearTimeout(st.timer); } else if (st.poll) { st.delay = st.base; check(); }
  });

  if (more) {
    more.addEventListener('click', function (e) {
      e.preventDefault();
      if (more.getAttribute('aria-disabled') === 'true') { return; }
      more.setAttribute('aria-disabled', 'true');
      feed.setAttribute('aria-busy', 'true');
      fetch(root.dataset.endpoint + '?id=' + encodeURIComponent(st.id) + '&order=' + st.order + '&offset=' + st.offset, { headers: { Accept: 'application/json' }, credentials: 'omit' })
        .then(function (res) { if (!res.ok) { throw new Error(); } return res.json(); })
        .then(function (r) {
          var t = document.createElement('template'); t.innerHTML = r.html;
          var firstNew = null;
          Array.prototype.slice.call(t.content.children).forEach(function (n) {
            if (!byId(n.dataset.id)) { feed.appendChild(n); firstNew = firstNew || n; }
          });
          st.offset += r.count;
          pager.hidden = !r.more;
          if (firstNew) { firstNew.setAttribute('tabindex', '-1'); firstNew.focus(); }
          say(plural(r.count, 'more update', 'more updates') + ' loaded.');
          if (!r.more && st.queue.length) { flush(false); }
        })
        .catch(function () { errEl.hidden = false; errEl.textContent = 'Could not load more updates. Please try again.'; })
        .then(function () { more.removeAttribute('aria-disabled'); feed.setAttribute('aria-busy', 'false'); });
    });
  }

  root.addEventListener('click', function (e) {
    var b = e.target.closest('.lb-share');
    if (!b) { return; }
    var url = location.origin + location.pathname + b.dataset.share;
    var done = function () { var o = b.lastChild.textContent; b.lastChild.textContent = 'Link copied'; say('Link to this update copied.'); setTimeout(function () { b.lastChild.textContent = o; }, 2000); };
    if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(url).then(done, function () { prompt('Copy this link:', url); }); } else { prompt('Copy this link:', url); }
  });

  schedule();
})();
