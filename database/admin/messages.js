/* Ridhu CMS: Messages inbox (database/admin/messages.php). The page works without this file (links and forms);
 * this opens messages in place, marks read / unread and deletes with fetch, sends replies with fetch and shows the
 * real result, and switches between the list and the message on narrow screens (≤ 860px, see admin.css). There,
 * opening a message is a step in the browser history: the phone's Back button (or "Back to messages") returns to the
 * list, with the message that was open still marked and focused, and Forward opens it again. */
(function () {
  'use strict';
  var inbox = document.getElementById('inbox');
  if (!inbox) return;
  var CSRF = inbox.getAttribute('data-csrf') || '';
  var list = document.getElementById('mList'), detail = document.getElementById('mDetail'), ph = document.getElementById('mPlaceholder');
  var narrow = window.matchMedia('(max-width:860px)');
  var cur = list.querySelector('.im.is-active');
  var busy = false;

  function post(fields) {
    var fd = new FormData(); fd.append('_csrf', CSRF);
    Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
    return fetch(location.pathname + location.search, { method: 'POST', body: fd, headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin' })
      .then(function (r) { return r.json().catch(function () { throw new Error('The server answered HTTP ' + r.status + '.'); }); });
  }
  function say(text, urgent) { if (window.RidhuA11y) RidhuA11y.announce(text, urgent); }
  function fail(e) {
    var t = (e && e.message) || 'That did not work. Check the connection and try again.';
    say(t, true);
    if (window.RidhuDialog) RidhuDialog.confirm({ title: 'Something went wrong', text: t, ok: 'OK', cancel: 'Close' }); else alert(t);
  }
  function set(id, v) { var el = document.getElementById(id); if (el) el.textContent = Number(v).toLocaleString(); }
  function counts(r) {
    if (!r) return;
    set('unreadCount', r.unread);
    if (r.counts) { set('tab-all', r.counts.all); set('tab-unread', r.counts.unread); set('tab-read', r.counts.read); }
    var badge = document.querySelector('.sb-nav a[href="messages.php"] .sb-badge'); if (badge) { badge.textContent = r.unread; badge.hidden = +r.unread === 0; }
  }
  function itemFor(id) { return list.querySelector('.im[data-id="' + id + '"]'); }
  function setRead(el, read) {
    if (!el) return;
    el.dataset.read = read ? '1' : '0';
    el.classList.toggle('read', read); el.classList.toggle('unread', !read);
    var sr = el.querySelector('.nm .sr-only'); if (sr) sr.remove();
    if (!read) { var s = document.createElement('span'); s.className = 'sr-only'; s.textContent = ' (unread)'; el.querySelector('.nm').appendChild(s); }
  }
  function urlWith(id) {
    var u = new URL(location.href);
    if (id) u.searchParams.set('id', id); else u.searchParams.delete('id');
    return u.pathname + u.search;
  }
  function showList(focus) {
    // the message was opened as a history step: going back is the same as the phone's Back button
    if (history.state && history.state.inboxMsg && narrow.matches) { history.back(); return; }
    listView(focus);
  }
  function listView(focus) {
    inbox.classList.remove('open');
    history.replaceState(null, '', urlWith(null));
    if (cur) { cur.scrollIntoView({ block: 'nearest' }); if (focus) cur.focus({ preventScroll: true }); }
  }
  function setToggle(btn, read) {
    btn.value = read ? 'unread' : 'read';
    btn.querySelector('span').textContent = read ? 'Mark unread' : 'Mark read';
    var i = btn.querySelector('i'); if (i) i.className = 'fa-solid ' + (read ? 'fa-envelope' : 'fa-envelope-open');
  }

  /* wire the buttons of the message shown in #mDetail */
  function wire(view) {
    var id = view.getAttribute('data-id'), el = itemFor(id);
    var back = view.querySelector('[data-back]');
    if (back) back.addEventListener('click', function (e) { e.preventDefault(); showList(true); });
    var tog = view.querySelector('.js-toggle-read');
    if (tog) tog.addEventListener('click', function (e) {
      e.preventDefault();
      if (busy) return; busy = true; tog.disabled = true;
      var toRead = tog.value === 'read';
      post({ action: toRead ? 'read' : 'unread', id: id }).then(function (r) {
        if (!r.ok) throw new Error(r.message);
        setRead(el, toRead); setToggle(tog, toRead); counts(r); say(r.message);
      }).catch(fail).then(function () { busy = false; tog.disabled = false; });
    });
    var del = view.querySelector('.js-del');
    if (del) del.addEventListener('click', function (e) {
      e.preventDefault();
      if (busy) return;
      var name = (el && el.querySelector('.nm > span')) ? el.querySelector('.nm > span').textContent : 'this sender';
      RidhuDialog.confirm({ title: 'Delete this message?', text: 'The message from ' + name + ' is deleted permanently. This cannot be undone.', ok: 'Delete', danger: true }).then(function (yes) {
        if (!yes) return;
        busy = true; del.disabled = true;
        post({ action: 'delete', id: id }).then(function (r) {
          if (!r.ok) throw new Error(r.message);
          var li = el ? el.closest('li') : null, next = li ? (li.nextElementSibling || li.previousElementSibling) : null;
          if (li) li.remove();
          detail.innerHTML = ''; ph.hidden = false; cur = null;
          counts(r); set('msgCount', Math.max(0, (parseInt(String(document.getElementById('msgCount').textContent).replace(/\D/g, ''), 10) || 1) - 1));
          say(r.message);
          var n = next && next.querySelector('.im');
          if (n && !narrow.matches) open(n, false); else showList(false);
          if (n) n.focus();
          if (!list.querySelector('.im')) location.href = urlWith(null);
        }).catch(function (x) { del.disabled = false; fail(x); }).then(function () { busy = false; });
      });
    });
    var form = view.querySelector('[data-reply-form]'), rb = view.querySelector('.js-reply');
    if (form) {
      form.hidden = true;
      var st = form.querySelector('.iv-reply-st'), send = form.querySelector('[type=submit]');
      if (rb) rb.addEventListener('click', function () { form.hidden = false; form.querySelector('textarea').focus(); });
      form.querySelector('.js-reply-cancel').addEventListener('click', function () { form.hidden = true; if (rb) rb.focus(); });
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        if (form.dataset.sending === '1') return;                       // one reply per click
        var body = form.querySelector('textarea'), subj = form.querySelector('[name=subject]');
        if (!subj.value.trim()) { subj.setAttribute('aria-invalid', 'true'); subj.focus(); return; }
        if (!body.value.trim()) { body.setAttribute('aria-invalid', 'true'); body.focus(); return; }
        form.dataset.sending = '1'; send.disabled = true; send.classList.add('is-loading');
        st.className = 'iv-reply-st'; st.textContent = 'Sending…';
        post({ action: 'reply', id: id, subject: subj.value, body: body.value }).then(function (r) {
          st.className = 'iv-reply-st ' + (r.ok ? 'ok' : 'bad');
          st.textContent = r.message;
          if (r.replies) renderReplies(view, r.replies);
          if (r.ok) { body.value = ''; setRead(el, true); counts(r); markReplied(el); setTimeout(function () { form.hidden = true; }, 2500); }
        }).catch(function (x) {
          st.className = 'iv-reply-st bad';
          st.textContent = 'The reply was not sent: ' + ((x && x.message) || 'network error') + ' Nothing was delivered; try again.';
        }).then(function () { delete form.dataset.sending; send.disabled = false; send.classList.remove('is-loading'); });
      });
    }
  }
  function markReplied(el) {
    if (!el || el.querySelector('.im-replied')) return;
    var s = document.createElement('span'); s.className = 'im-replied'; s.title = 'Replied';
    s.innerHTML = '<i class="fa-solid fa-reply" aria-hidden="true"></i><span class="sr-only">(replied)</span>';
    el.querySelector('.sj').appendChild(document.createTextNode(' ')); el.querySelector('.sj').appendChild(s);
  }
  function renderReplies(view, replies) {
    var sec = view.querySelector('.iv-replies'), ol = sec.querySelector('ol');
    ol.textContent = '';
    replies.forEach(function (x) {
      var li = document.createElement('li'); li.className = 'iv-r ' + (x.status === 'sent' ? 'is-sent' : 'is-failed');
      var h = document.createElement('div'); h.className = 'iv-r-h';
      var b = document.createElement('b'); b.textContent = x.status === 'sent' ? 'Sent' : 'Not sent';
      h.appendChild(b); h.appendChild(document.createTextNode(' · ' + x.when + (x.by ? ' · by ' + x.by : '')));
      li.appendChild(h);
      if (x.status !== 'sent' && x.error) { var er = document.createElement('p'); er.className = 'iv-r-err'; er.textContent = x.error; li.appendChild(er); }
      var s = document.createElement('p'); s.className = 'iv-r-s'; s.textContent = x.subject; li.appendChild(s);
      var bd = document.createElement('div'); bd.className = 'iv-r-b'; bd.textContent = x.body; li.appendChild(bd);
      ol.appendChild(li);
    });
    sec.hidden = replies.length === 0;
    var tpl = itemFor(view.getAttribute('data-id'));
    tpl = tpl && tpl.closest('li').querySelector('template.full');
    if (tpl) { var tmp = tpl.content.querySelector('.iv-replies'); if (tmp) tmp.outerHTML = sec.outerHTML; }
  }

  function open(el, focusDetail, preview) {
    if (cur) { cur.classList.remove('is-active'); cur.removeAttribute('aria-current'); }
    cur = el; el.classList.add('is-active'); el.setAttribute('aria-current', 'true');
    ph.hidden = true;
    var tpl = el.closest('li').querySelector('template.full');
    detail.textContent = '';
    detail.appendChild(document.importNode(tpl.content, true));
    var view = detail.querySelector('.iv');
    inbox.classList.add('open');
    if (!preview) {
      if (narrow.matches && !(history.state && history.state.inboxMsg)) history.pushState({ inboxMsg: el.dataset.id }, '', urlWith(el.dataset.id));
      else history.replaceState(narrow.matches ? { inboxMsg: el.dataset.id } : null, '', urlWith(el.dataset.id));
    }
    if (el.dataset.read === '0' && !preview) {
      setRead(el, true);
      var t = view.querySelector('.js-toggle-read'); if (t) setToggle(t, true);
      post({ action: 'read', id: el.dataset.id }).then(counts).catch(function () {});
    }
    wire(view);
    if (focusDetail) { var h = view.querySelector('h2'); if (h) h.focus({ preventScroll: !narrow.matches }); }
    if (narrow.matches && !preview) window.scrollTo(0, inbox.getBoundingClientRect().top + window.scrollY - 70);
  }

  list.addEventListener('click', function (e) {
    var el = e.target.closest('.im');
    if (!el || e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1) return;   // new tab still works
    e.preventDefault();
    open(el, true);
  });
  list.addEventListener('keydown', function (e) {                 /* ↑ / ↓ move between messages */
    if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
    var vis = Array.prototype.slice.call(list.querySelectorAll('.im')), i = vis.indexOf(document.activeElement);
    if (i < 0) return;
    e.preventDefault();
    var n = vis[Math.min(vis.length - 1, Math.max(0, i + (e.key === 'ArrowDown' ? 1 : -1)))];
    n.focus();
    if (!narrow.matches) open(n, false);
  });
  // Back / Forward on a phone: the URL says which view to show
  window.addEventListener('popstate', function (e) {
    var id = (e.state && e.state.inboxMsg) || new URL(location.href).searchParams.get('id');
    var el = id ? itemFor(id) : null;
    if (el) { if (cur !== el || !inbox.classList.contains('open')) open(el, true, true); inbox.classList.add('open'); }
    else { inbox.classList.remove('open'); if (cur) { cur.scrollIntoView({ block: 'nearest' }); cur.focus({ preventScroll: true }); } }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && narrow.matches && inbox.classList.contains('open') && !document.querySelector('dialog[open]')) showList(true);
  });

  var shown = detail.querySelector('.iv');
  if (shown) { wire(shown); }
  else if (!narrow.matches) { var first = list.querySelector('.im.unread') || list.querySelector('.im'); if (first) open(first, false, true); }
})();
