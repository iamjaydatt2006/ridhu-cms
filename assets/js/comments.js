/* Comment section: replies, likes, reports, edit/delete, sorting and loading more.
 * The server renders every comment and re-checks every action; this script only sends the
 * request and shows the result. */
(function () {
  'use strict';
  var root = document.getElementById('comments');
  if (!root || !root.dataset.endpoint || root.dataset.ready === '1') { return; }   // never wire the section twice
  root.dataset.ready = '1';

  var endpoint = root.dataset.endpoint;
  var csrf = root.dataset.csrf;
  var articleId = root.dataset.article;
  var list = document.getElementById('cm-list');
  var live = document.getElementById('cm-live');
  var loadingEl = document.getElementById('cm-loading');
  var errorEl = document.getElementById('cm-error');
  var wrap = document.getElementById('cm-list-wrap');
  var emptyEl = document.getElementById('cm-empty');
  var pager = root.querySelector('.cm-pager');
  var bar = root.querySelector('.cm-bar');
  var sortSel = document.getElementById('cm-sort');
  var state = { sort: root.dataset.sort, next: parseInt(root.dataset.next, 10) || 0, more: root.dataset.more === '1', busy: false };

  /* ---------- helpers ---------- */
  function announce(msg) {
    if (!live) { return; }
    live.textContent = '';
    window.setTimeout(function () { live.textContent = msg; }, 30);
  }
  function el(html) {
    var t = document.createElement('template');
    t.innerHTML = html.trim();
    return t.content.firstElementChild;
  }
  function api(method, params) {
    var opts = { method: method, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' } };
    var url = endpoint;
    if (method === 'POST') {
      var fd = params instanceof FormData ? params : new FormData();
      if (!(params instanceof FormData)) { Object.keys(params).forEach(function (k) { fd.append(k, params[k]); }); }
      fd.set('_csrf', csrf);
      opts.body = fd;
    } else {
      url += '?' + new URLSearchParams(params).toString();
    }
    return fetch(url, opts).then(function (r) {
      return r.json().catch(function () { return { ok: false, message: 'Unexpected response from the server.' }; });
    }).catch(function () {
      return { ok: false, message: 'Could not reach the server. Check your connection and try again.', network: true };
    });
  }
  function setBusy(on) {
    state.busy = on;
    wrap.setAttribute('aria-busy', on ? 'true' : 'false');
    loadingEl.hidden = !on;
  }
  function showError(msg) {
    errorEl.textContent = msg || '';
    errorEl.hidden = !msg;
  }
  function liById(id) { return document.getElementById('comment-' + id); }
  function plural(n, one, many) { return n === 1 ? '1 ' + one : n + ' ' + many; }
  function syncChrome() {
    var has = list.children.length > 0;
    emptyEl.hidden = has;
    if (bar) { bar.hidden = !has; }
    if (pager) { pager.hidden = !state.more; }
  }
  function setTotal(n) {
    var t = document.getElementById('cm-total-n');
    if (t && typeof n === 'number') { t.textContent = n.toLocaleString(); }
  }
  function focusComment(li) {
    var body = li && li.querySelector(':scope > .cm-body');
    if (!body) { return; }
    body.focus({ preventScroll: true });
    body.scrollIntoView({ block: 'nearest', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
    li.classList.add('is-new');
    window.setTimeout(function () { li.classList.remove('is-new'); }, 2600);
  }
  /* Put a comment under its parent, keeping id order, without ever duplicating one. */
  function place(li) {
    var id = li.dataset.id;
    if (liById(id)) { return false; }
    var parent = parseInt(li.dataset.parent, 10);
    var container = parent ? document.getElementById('cm-kids-' + parent) : list;
    if (!container) { return false; }
    var kids = Array.prototype.filter.call(container.children, function (c) { return c.classList.contains('cm') && c.dataset.id; });
    var after = null;
    if (parent) {
      for (var i = 0; i < kids.length; i++) { if (parseInt(kids[i].dataset.id, 10) > parseInt(id, 10)) { after = kids[i]; break; } }
      var moreLi = container.querySelector(':scope > .cm-more-li');
      container.insertBefore(li, after || null);
      if (moreLi && !after) { container.appendChild(moreLi); }
    } else {
      container.appendChild(li);
    }
    return true;
  }
  function swapBody(li, html) {
    var fresh = el(html);
    var nb = fresh && fresh.querySelector(':scope > .cm-body');
    var ob = li && li.querySelector(':scope > .cm-body');
    if (nb && ob) { ob.replaceWith(nb); }
    return nb;
  }

  /* ---------- character counter ---------- */
  function updateCount(ta) {
    var form = ta.closest('form');
    var max = parseInt(form.dataset.max || ta.dataset.max || '0', 10);
    var out = document.getElementById(ta.dataset.count);
    if (!out) { return; }
    var n = Array.from(ta.value).length;
    out.querySelector('.cm-count-n').textContent = n.toLocaleString();
    out.classList.toggle('is-near', max && n > max * 0.9 && n <= max);
    out.classList.toggle('is-over', max && n > max);
  }
  root.addEventListener('input', function (e) {
    if (e.target.matches('textarea[data-count]')) { updateCount(e.target); }
    if (e.target.matches('[aria-invalid="true"]') && e.target.value.trim() !== '') { clearFieldError(e.target); }
  });
  Array.prototype.forEach.call(root.querySelectorAll('textarea[data-count]'), updateCount);

  /* ---------- field errors ---------- */
  function clearFieldError(input) {
    input.removeAttribute('aria-invalid');
    var d = (input.getAttribute('aria-describedby') || '').split(/\s+/).filter(function (x) { return x && !/-err$/.test(x); });
    if (d.length) { input.setAttribute('aria-describedby', d.join(' ')); } else { input.removeAttribute('aria-describedby'); }
    var m = document.getElementById(input.id + '-err');
    if (m) { m.remove(); }
  }
  function setFieldError(form, field, msg) {
    var input = form.elements[field];
    if (!input) { return null; }
    clearFieldError(input);
    var p = document.createElement('p');
    p.className = 'field-err';
    p.id = input.id + '-err';
    p.setAttribute('role', 'alert');
    p.textContent = msg;
    var host = input.closest('.field') || input.parentNode;
    var anchor = field === 'body' ? document.getElementById(input.dataset.count) : (field === 'email' ? form.querySelector('[id$="-priv"]') : null);
    host.insertBefore(p, anchor && anchor.parentNode === host ? anchor : null);
    input.setAttribute('aria-invalid', 'true');
    var ids = (input.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean);
    ids.unshift(p.id);
    input.setAttribute('aria-describedby', ids.join(' '));
    return input;
  }
  function formMessage(form, msg, isError) {
    var box = form.querySelector('.cm-form-msg');
    if (!box) { return; }
    box.innerHTML = '';
    if (!msg) { return; }
    var p = document.createElement('p');
    p.className = isError ? 'field-err' : 'cm-ok';
    if (isError) { p.setAttribute('role', 'alert'); }
    p.textContent = msg;
    box.appendChild(p);
  }
  function validate(form) {
    var min = parseInt(form.dataset.min, 10) || 1;
    var max = parseInt(form.dataset.max, 10) || 100000;
    var errs = {};
    var body = form.elements.body.value.trim();
    var len = Array.from(body).length;
    if (len === 0) { errs.body = 'Please write your comment.'; }
    else if (len < min) { errs.body = 'Your comment is too short. Please write at least ' + min + ' characters.'; }
    else if (len > max) { errs.body = 'Your comment is too long. The limit is ' + max.toLocaleString() + ' characters (yours has ' + len.toLocaleString() + ').'; }
    if (form.elements.name) {
      if (form.elements.name.value.trim() === '') { errs.name = 'Please enter your name.'; }
      var mail = form.elements.email.value.trim();
      if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(mail)) { errs.email = 'Please enter a valid email address, for example name@example.com.'; }
    }
    return errs;
  }
  function showErrors(form, errs) {
    var first = null;
    ['body', 'name', 'email'].forEach(function (f) {
      var input = form.elements[f];
      if (!input) { return; }
      if (errs[f]) { var i = setFieldError(form, f, errs[f]); first = first || i; } else { clearFieldError(input); }
    });
    if (errs.form) { formMessage(form, errs.form, true); }
    if (first) { first.focus(); }
  }

  /* ---------- posting (new comment and reply share one handler) ---------- */
  root.addEventListener('submit', function (e) {
    var form = e.target.closest('.cm-form');
    if (!form) { return; }
    e.preventDefault();
    if (form.dataset.sending === '1') { return; }
    var errs = validate(form);
    if (Object.keys(errs).length) { showErrors(form, errs); return; }
    formMessage(form, '', false);
    var btn = form.querySelector('.cm-submit');
    var spin = form.querySelector('.cm-spin');
    form.dataset.sending = '1';
    btn.disabled = true; btn.setAttribute('aria-disabled', 'true');
    if (spin) { spin.hidden = false; }
    var fd = new FormData(form);
    fd.set('a', 'submit');
    api('POST', fd).then(function (r) {
      form.dataset.sending = '0';
      btn.disabled = false; btn.removeAttribute('aria-disabled');
      if (spin) { spin.hidden = true; }
      if (!r.ok) {
        if (r.errors) { showErrors(form, r.errors); } else { formMessage(form, r.message, true); }
        return;
      }
      var parent = parseInt(form.dataset.parent, 10) || 0;
      setTotal(r.total);
      form.elements.body.value = '';
      updateCount(form.elements.body);
      Array.prototype.forEach.call(form.querySelectorAll('[aria-invalid]'), clearFieldError);
      var li = null;
      if (r.html) {
        li = el(r.html);
        var allowed = parent || state.sort !== 'oldest' || !state.more;
        if (allowed) {
          if (!parent && state.sort !== 'oldest') { list.insertBefore(li, list.firstChild); } else { place(li); }
          if (parent && r.parent_html) {
            var pli = liById(parent);
            if (pli) {
              var oldToggleOpen = true;
              swapBody(pli, r.parent_html);
              var kids = document.getElementById('cm-kids-' + parent);
              if (kids) { kids.hidden = false; }
              var t = pli.querySelector(':scope > .cm-body .cm-toggle');
              if (t) { t.setAttribute('aria-expanded', String(oldToggleOpen)); }
            }
          }
        }
      }
      syncChrome();
      if (parent) {
        var slot = form.closest('.cm-slot');
        var rb = liById(parent) && liById(parent).querySelector(':scope > .cm-body .cm-reply');
        if (slot) { slot.innerHTML = ''; }
        if (rb) { rb.setAttribute('aria-expanded', 'false'); }
        if (li && liById(li.dataset.id)) { focusComment(liById(li.dataset.id)); }
        else if (rb) { rb.focus(); }
        if (!r.html && slot) { slot.innerHTML = ''; }
      } else {
        formMessage(form, r.message, false);
        if (li && liById(li.dataset.id)) { focusComment(liById(li.dataset.id)); }
      }
      announce(r.message);
      if (!r.html) {
        // held for review: tell the reader where they are
        var target = parent ? liById(parent) : null;
        var note = document.createElement('p');
        note.className = 'notice notice--ok comment-note';
        note.setAttribute('role', 'status');
        note.textContent = r.message;
        if (target) { var s2 = target.querySelector(':scope > .cm-body .cm-slot'); if (s2) { s2.innerHTML = ''; s2.appendChild(note); } }
      }
    });
  });

  /* ---------- reply form ---------- */
  function openReply(btn) {
    var li = btn.closest('.cm');
    var slot = li.querySelector(':scope > .cm-body .cm-slot');
    if (!slot) { return; }
    if (slot.firstElementChild) { closeReply(btn); return; }
    var tpl = document.getElementById('cm-reply-tpl');
    if (!tpl) { return; }
    var id = li.dataset.id;
    var form = el(tpl.innerHTML.split('__P__').join(id));
    form.dataset.parent = id;
    form.elements.parent_id.value = id;
    form.querySelector('.cm-form-to').textContent = btn.dataset.author || '';
    var top = root.querySelector('.cm-new .cm-form');
    if (top && form.elements.name) {
      form.elements.name.value = top.elements.name ? top.elements.name.value : '';
      form.elements.email.value = top.elements.email ? top.elements.email.value : '';
    }
    slot.appendChild(form);
    btn.setAttribute('aria-expanded', 'true');
    form.elements.body.focus();
  }
  function closeReply(btn) {
    var li = btn.closest('.cm');
    var slot = li.querySelector(':scope > .cm-body .cm-slot');
    if (slot) { slot.innerHTML = ''; }
    var rb = li.querySelector(':scope > .cm-body .cm-reply');
    if (rb) { rb.setAttribute('aria-expanded', 'false'); rb.focus(); }
  }

  /* ---------- like ---------- */
  function like(btn) {
    var li = btn.closest('.cm');
    btn.disabled = true;
    api('POST', { a: 'like', id: li.dataset.id }).then(function (r) {
      btn.disabled = false;
      if (!r.ok) { announce(r.message || 'Could not update your like.'); return; }
      btn.classList.toggle('is-on', r.liked);
      btn.setAttribute('aria-pressed', r.liked ? 'true' : 'false');
      btn.querySelector('.cm-n').textContent = r.likes > 0 ? '(' + r.likes + ')' : '';
      btn.setAttribute('aria-label', 'Like comment by ' + (btn.dataset.author || '') + ', ' + plural(r.likes, 'like', 'likes'));
      announce(r.liked ? 'You liked this comment. ' + plural(r.likes, 'like', 'likes') + '.' : 'Like removed. ' + plural(r.likes, 'like', 'likes') + '.');
    });
  }

  /* ---------- modal controller ----------
   * One state for the whole section: 'closed' | 'delete-confirmation' | 'report-form'.
   * Only openModal() shows a dialog, and only from a click handler, so nothing opens on load,
   * after Load more, sorting or a hash change. Opening one dialog closes any other first. */
  var modal = { state: 'closed', dialog: null, commentId: 0, trigger: null, busy: false, downOnBackdrop: false };
  var dialogs = {};
  Array.prototype.forEach.call(root.querySelectorAll('dialog[data-modal]'), function (d) {
    dialogs[d.dataset.modal] = d;
    if (d.open) { d.close(); }                       // defensive: never start open
    d.addEventListener('cancel', function (e) {      // Escape key
      e.preventDefault();
      if (!modal.busy) { closeModal(); }
    });
    d.addEventListener('pointerdown', function (e) { modal.downOnBackdrop = e.target === d; });
    d.addEventListener('click', function (e) {
      // A click on the dialog element itself is a click on the backdrop (the box fills the dialog).
      if (e.target === d && modal.downOnBackdrop && !modal.busy) { closeModal(); }
      modal.downOnBackdrop = false;
      var x = e.target.closest('[data-modal-close]');
      if (x && d.contains(x) && !modal.busy) { e.preventDefault(); closeModal(); }
    });
    d.addEventListener('keydown', function (e) {     // keep Tab inside the dialog
      if (e.key !== 'Tab') { return; }
      var f = Array.prototype.filter.call(d.querySelectorAll('button, input, textarea, select, a[href], [tabindex]:not([tabindex="-1"])'),
        function (n) { return !n.disabled && !n.hidden && n.offsetParent !== null; });
      if (!f.length) { return; }
      var first = f[0], last = f[f.length - 1];
      if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    });
  });

  function lockScroll(on) {
    var html = document.documentElement;
    if (on) {
      var gap = window.innerWidth - html.clientWidth;
      html.style.setProperty('--cm-scrollbar', gap + 'px');
      html.classList.add('cm-modal-lock');
    } else {
      html.classList.remove('cm-modal-lock');
      html.style.removeProperty('--cm-scrollbar');
    }
  }
  function quoteOf(li) {
    var t = li && li.querySelector(':scope > .cm-body .cm-text');
    var txt = t ? t.textContent.replace(/\s+/g, ' ').trim() : '';
    return txt.length > 160 ? txt.slice(0, 157) + '…' : txt;
  }
  function openModal(name, trigger) {
    var d = dialogs[name];
    var li = trigger && trigger.closest('.cm');
    var id = li ? parseInt(li.dataset.id, 10) : 0;
    if (!d || !id || typeof d.showModal !== 'function') { return; }
    if (modal.state !== 'closed') { closeModal(true); }
    modal.state = name; modal.dialog = d; modal.commentId = id; modal.trigger = trigger; modal.busy = false;
    var form = d.querySelector('form');
    form.reset();
    var err = d.querySelector('.field-err'); if (err) { err.textContent = ''; }
    Array.prototype.forEach.call(d.querySelectorAll('textarea[data-count]'), updateCount);
    var q = d.querySelector('[data-modal-quote]');
    var who = li.querySelector(':scope > .cm-body .cm-name');
    var text = quoteOf(li);
    if (q) { q.hidden = !text; q.textContent = text ? (who ? who.textContent + ': ' : '') + '“' + text + '”' : ''; }
    setSubmitting(false);
    lockScroll(true);
    d.showModal();
    var first = name === 'report-form' ? d.querySelector('input[name="reason"]') : d.querySelector('[data-modal-close]:not(.cm-dlg-x)');
    (first || d.querySelector('button')).focus();
  }
  function closeModal(silent) {
    var d = modal.dialog, t = modal.trigger;
    if (d && d.open) { d.close(); }
    modal.state = 'closed'; modal.dialog = null; modal.commentId = 0; modal.trigger = null; modal.busy = false;
    lockScroll(false);
    if (!silent && t && document.contains(t)) {
      t.focus();
    }
  }
  function setSubmitting(on) {
    if (!modal.dialog) { return; }
    modal.busy = on;
    var b = modal.dialog.querySelector('[data-modal-submit]');
    if (b) { b.disabled = on; b.classList.toggle('is-loading', on); b.setAttribute('aria-busy', on ? 'true' : 'false'); }
    Array.prototype.forEach.call(modal.dialog.querySelectorAll('[data-modal-close]'), function (c) { c.disabled = on; });
  }
  function modalError(msg) {
    var err = modal.dialog && modal.dialog.querySelector('.field-err');
    if (err) { err.textContent = msg || ''; }
  }

  /* Report: only sent from the report dialog's own submit, for the comment that opened it. */
  var rform = document.getElementById('cm-report-form');
  if (rform) {
    rform.addEventListener('submit', function (e) {
      e.preventDefault();
      if (modal.state !== 'report-form' || modal.busy || !modal.commentId) { return; }
      var picked = rform.querySelector('input[name="reason"]:checked');
      if (!picked) { modalError('Please choose a reason.'); rform.querySelector('input[name="reason"]').focus(); return; }
      var note = rform.elements.note.value.trim();
      var max = parseInt(rform.elements.note.getAttribute('maxlength'), 10) || 500;
      if (Array.from(note).length > max) { modalError('Please keep the explanation under ' + max + ' characters.'); rform.elements.note.focus(); return; }
      modalError('');
      var id = modal.commentId, trigger = modal.trigger;
      setSubmitting(true);
      api('POST', { a: 'report', id: id, reason: picked.value, note: note }).then(function (r) {
        if (modal.state !== 'report-form' || modal.commentId !== id) { return; }
        setSubmitting(false);
        var already = r.code === 409 || r.http === 409;
        if (!r.ok && !already) { modalError(r.message || 'Could not send your report.'); return; }
        closeModal();
        announce(r.message || 'Thank you. Our team will review this comment.');
        if (trigger && document.contains(trigger)) {
          trigger.disabled = true;
          trigger.querySelector('.cm-lbl').textContent = 'Reported';
          trigger.setAttribute('aria-label', 'Reported. Thank you.');
          var more = trigger.closest('.cm-actions').querySelector('.cm-more');
          if (more) { more.focus(); }
        }
      });
    });
  }

  /* Delete: only sent after the explicit "Delete" button inside the confirmation dialog. */
  var dform = document.getElementById('cm-delete-form');
  if (dform) {
    dform.addEventListener('submit', function (e) {
      e.preventDefault();
      if (modal.state !== 'delete-confirmation' || modal.busy || !modal.commentId) { return; }
      var id = modal.commentId;
      setSubmitting(true);
      api('POST', { a: 'delete', id: id }).then(function (r) {
        if (modal.state !== 'delete-confirmation' || modal.commentId !== id) { return; }
        setSubmitting(false);
        if (!r.ok) { modalError(r.message || 'Could not delete the comment.'); return; }
        var li = liById(id);
        var pid = li ? parseInt(li.dataset.parent, 10) : 0;
        var next = li && (li.nextElementSibling && li.nextElementSibling.classList.contains('cm') ? li.nextElementSibling : (li.previousElementSibling && li.previousElementSibling.classList.contains('cm') ? li.previousElementSibling : null));
        closeModal(true);
        setTotal(r.total);
        if (li && r.prune) {
          li.remove();
          if (pid) { adjustToggle(pid, -1); }
          var dest = next || (pid ? liById(pid) : null);
          if (dest) { focusComment(dest); } else { var h = document.getElementById('comments-title'); h.setAttribute('tabindex', '-1'); h.focus(); }
        } else if (li && r.html) {
          swapBody(li, r.html);
          focusComment(li);
        }
        syncChrome();
        announce(r.message || 'Your comment has been removed.');
      });
    });
  }
  function adjustToggle(parentId, delta) {
    var pli = liById(parentId);
    var t = pli && pli.querySelector(':scope > .cm-body .cm-toggle');
    if (!t) { return; }
    var n = Math.max(0, (parseInt(t.dataset.count, 10) || 0) + delta);
    t.dataset.count = n;
    if (n === 0) { t.remove(); return; }
    var open = t.getAttribute('aria-expanded') === 'true';
    t.querySelector('.cm-toggle-t').textContent = (open ? 'Hide ' : 'Show ') + plural(n, 'reply', 'replies');
  }

  /* ---------- more-actions menu ---------- */
  function closeMenus(except) {
    Array.prototype.forEach.call(root.querySelectorAll('.cm-more[aria-expanded="true"]'), function (b) {
      if (b === except) { return; }
      b.setAttribute('aria-expanded', 'false');
      document.getElementById(b.getAttribute('aria-controls')).hidden = true;
    });
  }
  function toggleMenu(btn) {
    var menu = document.getElementById(btn.getAttribute('aria-controls'));
    var open = btn.getAttribute('aria-expanded') === 'true';
    closeMenus(open ? null : btn);
    btn.setAttribute('aria-expanded', String(!open));
    menu.hidden = open;
    if (!open) { var first = menu.querySelector('button'); if (first) { first.focus(); } }
  }
  document.addEventListener('click', function (e) { if (!e.target.closest('.cm-menu-wrap')) { closeMenus(); } });
  root.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape' || modal.state !== 'closed') { return; }
    var open = root.querySelector('.cm-more[aria-expanded="true"]');
    if (open) { closeMenus(); open.focus(); e.preventDefault(); return; }
    var form = e.target.closest && e.target.closest('.cm-form-reply, .cm-inline-edit');
    if (form) { var c = form.querySelector('[data-act="cancel"], [data-act="edit-cancel"]'); if (c) { c.click(); } }
  });

  function copyLink(btn) {
    var li = btn.closest('.cm');
    var url = location.origin + location.pathname + '#comment-' + li.dataset.id;
    var done = function () { announce('Link to this comment copied.'); };
    var fail = function () { window.prompt('Copy this link:', url); };
    if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(url).then(done, fail); } else { fail(); }
    var more = li.querySelector(':scope > .cm-body .cm-more');
    closeMenus(); if (more) { more.focus(); }
  }

  /* ---------- inline edit ---------- */
  function rawText(node) {
    var out = '';
    node.childNodes.forEach(function (n) { out += n.nodeName === 'BR' ? '\n' : n.textContent; });
    return out;
  }
  function startEdit(btn) {
    var li = btn.closest('.cm');
    var text = li.querySelector(':scope > .cm-body .cm-text');
    var more = li.querySelector(':scope > .cm-body .cm-more');
    closeMenus();
    if (text.nextElementSibling && text.nextElementSibling.classList.contains('cm-inline-edit')) { return; }
    var form = document.createElement('form');
    form.className = 'cm-inline-edit';
    var id = 'cm-edit-' + li.dataset.id;
    var max = (root.querySelector('.cm-form') || {}).dataset ? root.querySelector('.cm-form').dataset.max : '2000';
    form.innerHTML = '<label class="field-label" for="' + id + '">Edit your comment</label>' +
      '<textarea class="input" id="' + id + '" rows="4" data-count="' + id + '-c" aria-describedby="' + id + '-c"></textarea>' +
      '<p class="cm-count" id="' + id + '-c"><span class="cm-count-n">0</span> / ' + Number(max).toLocaleString() + ' characters</p>' +
      '<div class="cm-form-msg" role="status" aria-live="polite"></div>' +
      '<div class="form-actions"><button type="submit" class="btn btn-primary">Save</button><button type="button" class="btn btn-secondary" data-act="edit-cancel">Cancel</button></div>';
    form.dataset.max = max;
    var ta = form.querySelector('textarea');
    ta.value = rawText(text);
    text.hidden = true;
    text.after(form);
    updateCount(ta);
    ta.focus();
    form.addEventListener('click', function (e) {
      if (e.target.closest('[data-act="edit-cancel"]')) { form.remove(); text.hidden = false; if (more) { more.focus(); } }
    });
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      e.stopPropagation();
      var v = ta.value.trim();
      if (!v) { formMessage(form, 'Please write your comment.', true); ta.focus(); return; }
      var save = form.querySelector('[type="submit"]');
      save.disabled = true;
      api('POST', { a: 'edit', id: li.dataset.id, body: v }).then(function (r) {
        save.disabled = false;
        if (!r.ok) { formMessage(form, r.message, true); ta.focus(); return; }
        setTotal(r.total);
        announce(r.message);
        if (r.hidden) { var pid = parseInt(li.dataset.parent, 10); li.remove(); if (pid) { adjustToggle(pid, -1); } syncChrome(); showError(''); var n = document.createElement('p'); n.className = 'notice notice--ok comment-note'; n.setAttribute('role', 'status'); n.textContent = r.message; root.querySelector('.cm-bar').before(n); return; }
        if (r.html) { swapBody(li, r.html); var m2 = li.querySelector(':scope > .cm-body .cm-more'); if (m2) { m2.focus(); } }
      });
    });
  }

  /* ---------- collapse / expand ---------- */
  function toggleReplies(btn) {
    var kids = document.getElementById(btn.getAttribute('aria-controls'));
    var open = btn.getAttribute('aria-expanded') === 'true';
    var n = parseInt(btn.dataset.count, 10) || 0;
    btn.setAttribute('aria-expanded', String(!open));
    if (kids) { kids.hidden = open; }
    btn.querySelector('.cm-toggle-t').textContent = (open ? 'Show ' : 'Hide ') + plural(n, 'reply', 'replies');
  }

  /* ---------- loading more ---------- */
  function loadPage(replace) {
    if (state.busy) { return Promise.resolve(); }
    setBusy(true); showError('');
    var offset = replace ? 0 : state.next;
    return api('GET', { a: 'page', article: articleId, sort: state.sort, offset: offset }).then(function (r) {
      setBusy(false);
      if (!r.ok) { showError(r.message || 'Could not load comments.'); return; }
      var frag = document.createElement('ol');
      frag.innerHTML = r.html;
      if (replace) { list.innerHTML = ''; }
      var firstNew = null, added = 0;
      Array.prototype.slice.call(frag.children).forEach(function (li) {
        if (!liById(li.dataset.id)) { list.appendChild(li); added++; if (!firstNew) { firstNew = li; } }
      });
      state.next = r.next; state.more = r.more; state.sort = r.sort;
      setTotal(r.total);
      syncChrome();
      if (!replace && firstNew) { focusComment(firstNew); }
      announce(replace ? 'Comments sorted: ' + (sortSel ? sortSel.options[sortSel.selectedIndex].text : r.sort) + '.' : added + (added === 1 ? ' more comment loaded.' : ' more comments loaded.'));
    });
  }
  function moreReplies(btn) {
    if (state.busy) { return; }
    btn.disabled = true;
    var li = btn.closest('li');
    api('GET', { a: 'replies', root: btn.dataset.root, after: btn.dataset.after }).then(function (r) {
      btn.disabled = false;
      if (!r.ok) { announce(r.message || 'Could not load replies.'); return; }
      var firstNew = null;
      r.items.forEach(function (it) {
        var n = el(it.html);
        if (place(n) && !firstNew) { firstNew = n; }
      });
      if (r.more) {
        var fresh = el('<li class="cm-more-li"><button type="button" class="cm-more-replies" data-act="more-replies" data-root="' + btn.dataset.root + '" data-after="' + r.last + '"></button></li>');
        fresh.querySelector('button').innerHTML = btn.innerHTML;
        fresh.querySelector('span').textContent = 'View ' + plural(r.remaining, 'more reply', 'more replies');
        li.replaceWith(fresh);
        if (firstNew) { focusComment(firstNew); }
      } else {
        li.remove();
        if (firstNew) { focusComment(firstNew); }
      }
      announce(r.items.length + (r.items.length === 1 ? ' reply loaded.' : ' replies loaded.'));
    });
  }

  /* ---------- one click handler for every button ---------- */
  root.addEventListener('click', function (e) {
    var b = e.target.closest('[data-act]');
    if (!b || !root.contains(b)) { return; }
    switch (b.dataset.act) {
      case 'reply': openReply(b); break;
      case 'cancel': closeReply(b.closest('.cm') ? b.closest('.cm').querySelector(':scope > .cm-body .cm-reply') || b : b); break;
      case 'like': like(b); break;
      case 'report': openModal('report-form', b); break;
      case 'more': toggleMenu(b); break;
      case 'copy': copyLink(b); break;
      case 'edit': startEdit(b); break;
      case 'delete': { var mb = b.closest('.cm').querySelector(':scope > .cm-body .cm-more'); closeMenus(); openModal('delete-confirmation', mb || b); break; }
      case 'toggle': toggleReplies(b); break;
      case 'more-replies': moreReplies(b); break;
      case 'load': loadPage(false); break;
      case 'write': var ta = root.querySelector('.cm-new textarea'); if (ta) { ta.focus(); ta.scrollIntoView({ block: 'center' }); } break;
      default: break;
    }
  });

  if (sortSel) {
    sortSel.addEventListener('change', function () {
      state.sort = sortSel.value;
      var u = new URL(location.href);
      u.searchParams.set('csort', state.sort);
      history.replaceState(null, '', u.pathname + u.search + '#comments');
      loadPage(true);
    });
  }

  /* ---------- deep links ---------- */
  function markTarget() {
    Array.prototype.forEach.call(root.querySelectorAll('.cm.is-target'), function (n) { n.classList.remove('is-target'); });
    var m = /^#comment-(\d+)$/.exec(location.hash);
    var t = m && liById(m[1]);
    if (t) { t.classList.add('is-target'); }
  }
  window.addEventListener('hashchange', markTarget);
  markTarget();
  syncChrome();
})();
