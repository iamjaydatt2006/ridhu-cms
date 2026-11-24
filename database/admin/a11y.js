/* Ridhu CMS admin: shared accessibility helpers. Loaded in <head> so inline page scripts can use them.
 *
 *  RidhuDialog.open(el, {label, labelledby, onClose})  modal dialog: role/aria-modal, background made
 *      inert (focus cannot leave), focus moves to the first control, Escape closes, focus returns to
 *      the element that opened it.
 *  RidhuDialog.close(el)
 *  RidhuA11y.announce(text, urgent)                    one shared live region for status messages.
 */
(function (w, d) {
  'use strict';
  var stack = [];
  var FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type=hidden]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

  function setInert(except, on) {
    Array.prototype.forEach.call(d.body.children, function (c) {
      if (c === except) {                                            // the dialog on top is never inert, even if a dialog
        if (c.inert) { c.inert = false; delete c.dataset.dlgInert; } // opened earlier made it so while it was hidden
        return;
      }
      if (c.tagName === 'SCRIPT' || c.id === 'ridhuLive') return;
      if (on) { if (!c.inert) { c.inert = true; c.dataset.dlgInert = '1'; } }
      else if (c.dataset.dlgInert) { c.inert = false; delete c.dataset.dlgInert; }
    });
  }
  function onKey(e) {
    var top = stack[stack.length - 1];
    if (!top) return;
    if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); Dialog.close(top.el); return; }
    // Tab and Shift+Tab wrap inside the top dialog (the page is inert; without this, focus would leave for the browser)
    if (e.key === 'Tab' && !e.altKey && !e.ctrlKey && !e.metaKey) {
      var f = Array.prototype.filter.call(top.el.querySelectorAll(FOCUSABLE), function (x) { return x.getClientRects().length > 0 && !x.closest('[hidden], [inert]') && x.tabIndex >= 0; });
      if (!f.length) { e.preventDefault(); return; }
      var a = d.activeElement, first = f[0], last = f[f.length - 1];
      if (e.shiftKey && (a === first || !top.el.contains(a))) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && (a === last || !top.el.contains(a))) { e.preventDefault(); first.focus(); }
    }
  }
  /* The stacking order of the open dialogs is the order they were opened in: each one's layer is its place in the stack
     (CSS: z-index: calc(var(--z-overlay) + var(--dlg-layer))). No dialog type has a fixed rank above another, so a dialog
     opened from any other (the Media Library from the image dialog, a confirmation from the library …) is in front. */
  function layer() { stack.forEach(function (s, i) { s.el.style.setProperty('--dlg-layer', String(i * 2)); }); }
  /* focus that escapes the top dialog (browser UI, a script, a click on the page's edge) is brought back into it */
  function onFocus(e) {
    var top = stack[stack.length - 1];
    if (!top || top.el.contains(e.target) || (e.target.closest && e.target.closest('dialog[open], .jodit-popup, .jodit-dialog'))) return;
    var f = top.el.querySelector(FOCUSABLE);
    (f || top.el).focus();
  }
  var Dialog = {
    open: function (el, o) {
      o = o || {};
      if (Dialog.isOpen(el)) {                                       // asked again (a double click): one instance, on top
        if (stack[stack.length - 1].el !== el) { var i0 = stack.map(function (s) { return s.el; }).indexOf(el); stack.push(stack.splice(i0, 1)[0]); layer(); setInert(null, false); setInert(el, true); }
        return;
      }
      if (el.parentNode !== d.body || el !== d.body.lastElementChild) d.body.appendChild(el);   // the rest of the page can be made inert; the newest is last
      el.setAttribute('role', 'dialog');
      el.setAttribute('aria-modal', 'true');
      if (o.labelledby) el.setAttribute('aria-labelledby', o.labelledby);
      else if (o.label) el.setAttribute('aria-label', o.label);
      if (o.describedby) el.setAttribute('aria-describedby', o.describedby);
      stack.push({ el: el, back: d.activeElement, onClose: o.onClose });
      layer();
      el.hidden = false; el.classList.add('open');
      setInert(el, true);
      if (stack.length === 1) { d.addEventListener('keydown', onKey, true); d.addEventListener('focusin', onFocus, true); }
      var first = o.focus ? el.querySelector(o.focus) : null;
      first = first || el.querySelector('[autofocus]') || el.querySelector(FOCUSABLE);
      if (!first) el.setAttribute('tabindex', '-1');
      (first || el).focus();
    },
    close: function (el) {
      var i = stack.map(function (s) { return s.el; }).indexOf(el);
      if (i < 0) return;
      var s = stack.splice(i, 1)[0];
      el.classList.remove('open');
      el.style.removeProperty('--dlg-layer');
      if (stack.length === 0) { setInert(null, false); d.removeEventListener('keydown', onKey, true); d.removeEventListener('focusin', onFocus, true); }
      else { setInert(null, false); setInert(stack[stack.length - 1].el, true); layer(); }   // a dialog opened from another: the first one works again
      if (s.onClose) s.onClose();
      // focus returns to the control that opened it, when that control can take it (the dialog below is active again)
      if (s.back && d.contains(s.back) && s.back.focus && !s.back.closest('[inert]')) s.back.focus();
    },
    isOpen: function (el) { return stack.some(function (s) { return s.el === el; }); },
    top: function () { return stack.length ? stack[stack.length - 1].el : null; },

    /* Native <dialog> (the .dlg component): showModal() makes the page behind it inert, traps Tab and closes on
       Escape; this adds the return of focus to the control that opened it (not every browser does it). */
    show: function (dlg) {
      if (!dlg || dlg.open) return;
      var back = d.activeElement;
      dlg.addEventListener('close', function () { if (back && d.contains(back) && back.focus) back.focus(); }, { once: true });
      if (typeof dlg.showModal === 'function') dlg.showModal(); else dlg.setAttribute('open', '');
    },

    /* Confirmation in the shared dialog. o: {title, text, ok, cancel, danger}. Resolves true (confirmed) / false. */
    confirm: function (o) {
      o = typeof o === 'string' ? { text: o } : (o || {});
      return new Promise(function (resolve) {
        var id = 'dlgc' + Date.now();
        var dlg = d.createElement('dialog');
        dlg.className = 'dlg dlg-sm';
        dlg.setAttribute('aria-labelledby', id + 'h');
        dlg.setAttribute('aria-describedby', id + 'b');
        var box = d.createElement('div'); box.className = 'dlg-box';
        var h = d.createElement('h2'); h.className = 'dlg-h'; h.id = id + 'h'; h.textContent = o.title || 'Please confirm';
        var b = d.createElement('div'); b.className = 'dlg-body'; b.id = id + 'b';
        var p = d.createElement('p'); p.textContent = o.text || ''; b.appendChild(p);
        var act = d.createElement('div'); act.className = 'dlg-act';
        var no = d.createElement('button'); no.type = 'button'; no.className = 'btn ghost'; no.textContent = o.cancel || 'Cancel';
        var yes = d.createElement('button'); yes.type = 'button'; yes.className = 'btn' + (o.danger ? ' danger' : ''); yes.textContent = o.ok || 'OK';
        act.appendChild(no); act.appendChild(yes);
        box.appendChild(h); box.appendChild(b); box.appendChild(act); dlg.appendChild(box);
        d.body.appendChild(dlg);
        var answer = false;
        no.addEventListener('click', function () { dlg.close(); });
        yes.addEventListener('click', function () { answer = true; dlg.close(); });
        dlg.addEventListener('close', function () { setTimeout(function () { dlg.remove(); }, 0); resolve(answer); });
        Dialog.show(dlg);
        (o.danger ? no : yes).focus();                      // a destructive action is never one Enter away
      });
    }
  };
  var A11y = {
    announce: function (text, urgent) {
      var r = d.getElementById('ridhuLive');
      if (!r) { r = d.createElement('div'); r.id = 'ridhuLive'; r.className = 'sr-only'; r.setAttribute('aria-live', 'polite'); r.setAttribute('aria-atomic', 'true'); d.body.appendChild(r); }
      r.setAttribute('aria-live', urgent ? 'assertive' : 'polite');
      r.textContent = '';
      setTimeout(function () { r.textContent = text; }, 60);
    }
  };
  w.RidhuDialog = Dialog;
  w.RidhuA11y = A11y;
})(window, document);
