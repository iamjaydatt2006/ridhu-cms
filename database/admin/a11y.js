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
      if (c === except || c.tagName === 'SCRIPT' || c.id === 'ridhuLive') return;
      if (on) { if (!c.inert) { c.inert = true; c.dataset.dlgInert = '1'; } }
      else if (c.dataset.dlgInert) { c.inert = false; delete c.dataset.dlgInert; }
    });
  }
  function onKey(e) {
    var top = stack[stack.length - 1];
    if (top && e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); Dialog.close(top.el); }
  }
  var Dialog = {
    open: function (el, o) {
      o = o || {};
      if (el.parentNode !== d.body) d.body.appendChild(el);          // so the rest of the page can be made inert
      el.setAttribute('role', 'dialog');
      el.setAttribute('aria-modal', 'true');
      if (o.labelledby) el.setAttribute('aria-labelledby', o.labelledby);
      else if (o.label) el.setAttribute('aria-label', o.label);
      stack.push({ el: el, back: d.activeElement, onClose: o.onClose });
      el.hidden = false; el.classList.add('open');
      setInert(el, true);
      if (stack.length === 1) d.addEventListener('keydown', onKey, true);
      var first = o.focus ? el.querySelector(o.focus) : null;
      first = first || el.querySelector('[autofocus]') || el.querySelector(FOCUSABLE);
      (first || el).focus();
      if (!first) el.setAttribute('tabindex', '-1');
    },
    close: function (el) {
      var i = stack.map(function (s) { return s.el; }).indexOf(el);
      if (i < 0) return;
      var s = stack.splice(i, 1)[0];
      el.classList.remove('open');
      if (stack.length === 0) { setInert(null, false); d.removeEventListener('keydown', onKey, true); }
      if (s.onClose) s.onClose();
      if (s.back && d.contains(s.back) && s.back.focus) s.back.focus();
    },
    isOpen: function (el) { return stack.some(function (s) { return s.el === el; }); }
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
