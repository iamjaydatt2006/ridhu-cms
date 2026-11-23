/* Searchable multi-select (combobox + listbox) over a native <select multiple data-multiselect>.
 * The native select stays in the form and is what gets submitted; this only drives its options, so the form works
 * the same without JavaScript. Keyboard: type to filter, ↓/↑ to move, Enter to add or remove,
 * Escape to close, Tab leaves (and closes), Backspace in an empty box removes the last chosen item. The arrow button
 * opens and closes the list with a tap or a click. Options with data-inactive can be removed but not added again.
 * The list opens upwards when there is no room below, so it is never cut off by the bottom of the screen.
 * Changes are announced in a polite live region. Every option comes from the native select, which the server fills
 * from the database; the server validates the submitted ids again.
 */
(function () {
  'use strict';
  var n = 0;
  function el(tag, cls, text) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (text !== undefined) { e.textContent = text; } return e; }

  function enhance(sel) {
    var uid = 'ms' + (++n);
    var wrap = el('div', 'ms');
    var chips = el('ul', 'ms-chips');
    chips.setAttribute('aria-label', 'Chosen');
    var box = el('div', 'ms-box');
    var input = el('input', 'ms-input');
    input.type = 'text';
    input.id = sel.id ? sel.id + '-q' : uid + '-q';
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-expanded', 'false');
    input.setAttribute('aria-controls', uid + '-list');
    input.setAttribute('autocomplete', 'off');
    input.placeholder = sel.getAttribute('data-ms-placeholder') || 'Search…';
    if (sel.getAttribute('aria-describedby')) { input.setAttribute('aria-describedby', sel.getAttribute('aria-describedby')); }
    var list = el('ul', 'ms-list');
    list.id = uid + '-list';
    list.setAttribute('role', 'listbox');
    list.setAttribute('aria-multiselectable', 'true');
    list.hidden = true;
    var live = el('p', 'sr-only');
    live.setAttribute('aria-live', 'polite');
    var label = sel.id ? document.querySelector('label[for="' + sel.id + '"]') : null;
    if (label) { label.setAttribute('for', input.id); list.setAttribute('aria-label', label.textContent.trim()); }

    sel.hidden = true;
    sel.setAttribute('aria-hidden', 'true');
    sel.tabIndex = -1;
    var tog = el('button', 'ms-toggle');
    tog.type = 'button';
    tog.tabIndex = -1;                                   // the combobox itself is the keyboard stop
    tog.setAttribute('aria-label', 'Show the list');
    tog.setAttribute('aria-controls', uid + '-list');
    tog.innerHTML = '<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><path d="M6 9l6 6 6-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
    box.appendChild(input);
    box.appendChild(tog);
    wrap.appendChild(chips);
    wrap.appendChild(box);
    wrap.appendChild(list);
    wrap.appendChild(live);
    sel.parentNode.insertBefore(wrap, sel.nextSibling);

    var opts = Array.prototype.slice.call(sel.options);
    var active = -1;
    var shown = [];

    function name(o) { return o.textContent.replace(/\s*\(inactive\)\s*$/, ''); }
    function say(t) { live.textContent = ''; setTimeout(function () { live.textContent = t; }, 30); }
    function renderChips() {
      chips.textContent = '';
      opts.forEach(function (o) {
        if (!o.selected) { return; }
        var li = el('li', 'ms-chip' + (o.hasAttribute('data-inactive') ? ' is-inactive' : ''));
        li.appendChild(el('span', '', o.textContent));
        var b = el('button', 'ms-x');
        b.type = 'button';
        b.setAttribute('aria-label', 'Remove ' + name(o));
        b.innerHTML = '<span aria-hidden="true">×</span>';
        b.addEventListener('click', function () { toggle(o); input.focus(); });
        li.appendChild(b);
        chips.appendChild(li);
      });
      chips.hidden = !opts.some(function (o) { return o.selected; });
    }
    function renderList() {
      var q = input.value.trim().toLowerCase();
      list.textContent = '';
      shown = opts.filter(function (o) { return (!o.hasAttribute('data-inactive') || o.selected) && (q === '' || o.textContent.toLowerCase().indexOf(q) !== -1); });
      if (shown.length === 0) {
        var none = el('li', 'ms-none', q === '' ? 'Nothing to choose' : 'No team matches “' + input.value.trim() + '”');
        none.setAttribute('role', 'option');
        none.setAttribute('aria-disabled', 'true');
        list.appendChild(none);
      }
      shown.forEach(function (o, i) {
        var li = el('li', 'ms-opt' + (o.selected ? ' is-selected' : ''));
        li.appendChild(el('span', 'ms-opt-t', o.textContent));
        li.id = uid + '-o' + i;
        li.setAttribute('role', 'option');
        li.setAttribute('aria-selected', o.selected ? 'true' : 'false');
        if (i === active) { li.classList.add('is-active'); }
        li.addEventListener('mousedown', function (ev) { ev.preventDefault(); toggle(o); });
        list.appendChild(li);
      });
      if (active >= shown.length) { active = shown.length - 1; }
      input.setAttribute('aria-activedescendant', active >= 0 && shown[active] ? uid + '-o' + active : '');
    }
    function place() {                                     // below the box, or above it when the screen has no room below
      var r = box.getBoundingClientRect(), need = Math.min(280, list.scrollHeight + 8);
      var below = window.innerHeight - r.bottom, above = r.top;
      wrap.classList.toggle('is-up', below < need && above > below);
    }
    function scrollActive() {
      var a = list.querySelector('.is-active');
      if (a && a.scrollIntoView) { a.scrollIntoView({ block: 'nearest' }); }
    }
    function open() { if (list.hidden) { list.hidden = false; input.setAttribute('aria-expanded', 'true'); wrap.classList.add('is-open'); tog.setAttribute('aria-label', 'Hide the list'); } renderList(); place(); }
    function close() { list.hidden = true; wrap.classList.remove('is-open', 'is-up'); input.setAttribute('aria-expanded', 'false'); input.removeAttribute('aria-activedescendant'); active = -1; tog.setAttribute('aria-label', 'Show the list'); }
    tog.addEventListener('mousedown', function (ev) { ev.preventDefault(); });   // keep the focus in the combobox
    tog.addEventListener('click', function () { if (list.hidden) { input.focus(); open(); } else { close(); } });
    box.addEventListener('mousedown', function (ev) { if (ev.target === box) { ev.preventDefault(); input.focus(); } });
    window.addEventListener('resize', function () { if (!list.hidden) { place(); } });
    document.addEventListener('ridhu-restored', function () { renderChips(); });   // a recovered working copy set the native select
    function toggle(o) {
      if (!o.selected && o.hasAttribute('data-inactive')) { return; }
      o.selected = !o.selected;
      sel.dispatchEvent(new Event('change', { bubbles: true }));
      say(name(o) + (o.selected ? ' added' : ' removed'));
      renderChips();
      if (!list.hidden) { renderList(); }
    }
    input.addEventListener('input', function () { active = 0; open(); });
    input.addEventListener('focus', function () { box.classList.add('is-focus'); open(); });
    input.addEventListener('blur', function () { box.classList.remove('is-focus'); });
    input.addEventListener('blur', function () { setTimeout(close, 120); });
    input.addEventListener('keydown', function (ev) {
      if (ev.key === 'ArrowDown') { ev.preventDefault(); if (list.hidden) { open(); } active = Math.min(active + 1, shown.length - 1); renderList(); scrollActive(); }
      else if (ev.key === 'ArrowUp') { ev.preventDefault(); if (list.hidden) { open(); } active = Math.max(active - 1, 0); renderList(); scrollActive(); }
      else if (ev.key === 'Tab') { close(); }
      else if (ev.key === 'Home' && !list.hidden) { ev.preventDefault(); active = 0; renderList(); }
      else if (ev.key === 'End' && !list.hidden) { ev.preventDefault(); active = shown.length - 1; renderList(); }
      else if (ev.key === 'Enter') { if (!list.hidden && shown[active]) { ev.preventDefault(); toggle(shown[active]); } else if (!list.hidden) { ev.preventDefault(); } }
      else if (ev.key === 'Escape') { if (!list.hidden) { ev.preventDefault(); close(); } }
      else if (ev.key === 'Backspace' && input.value === '') {
        var chosen = opts.filter(function (o) { return o.selected; });
        if (chosen.length) { toggle(chosen[chosen.length - 1]); }
      }
    });
    renderChips();
  }

  document.querySelectorAll('select[multiple][data-multiselect]').forEach(function (s) {
    if (s.dataset.msReady) { return; }                 // one component per select, even if the script is included twice
    s.dataset.msReady = '1';
    enhance(s);
  });
})();
