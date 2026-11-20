/* Admin → Integrations & Monetization: code editor (CodeMirror 5, HTML mode with line numbers), Format / Copy / Clear,
 * the "I trust this code" step before executable code goes live, copy buttons, and a confirmation before saving an
 * ads.txt that drops existing lines. Without JavaScript every form still works (plain textareas, server checks). */
(function () {
  'use strict';
  function $(s, r) { return (r || document).querySelector(s); }
  function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }
  function flash(btn, txt) { var o = btn.innerHTML; btn.textContent = txt; setTimeout(function () { btn.innerHTML = o; }, 1600); }
  function copy(text, btn) {
    var done = function () { flash(btn, 'Copied'); };
    if (navigator.clipboard) { navigator.clipboard.writeText(text).then(done, function () { window.prompt('Copy:', text); }); }
    else { window.prompt('Copy:', text); }
  }

  $$('[data-copy-text]').forEach(function (b) { b.addEventListener('click', function () { copy(b.getAttribute('data-copy-text'), b); }); });

  /* ---------------------------------------------------------------- code editor */
  var form = $('#snippet-form');
  if (form) {
    var ta = $('[data-code-editor]', form), cm = null, original = ta.value;
    var active = $('#s-active', form), trust = $('[data-trust]', form), wasActive = active.checked;
    var kinds = $('[data-kinds]', form);
    function value() { return cm ? cm.getValue() : ta.value; }
    function runs(v) { return /<(script|iframe)\b/i.test(v); }
    function refreshTrust() {
      var v = value();
      var need = active.checked && runs(v) && (!wasActive || v !== original);
      trust.hidden = !need;
      if (!need) { var c = $('input', trust); if (c) { c.checked = false; } }
    }
    function detect() {
      var v = value(), k = [];
      if (/<script\b[^>]*application\/ld\+json/i.test(v)) { k.push('JSON-LD'); }
      if (/<script\b[^>]*\bsrc=/i.test(v)) { k.push('External script'); }
      if (/<script\b(?![^>]*\bsrc=)(?![^>]*ld\+json)[^>]*>/i.test(v)) { k.push('Inline script'); }
      if (/<style\b|<link\b[^>]*stylesheet/i.test(v)) { k.push('CSS'); }
      if (/<meta\b/i.test(v)) { k.push('Meta tag'); }
      if (/<noscript\b/i.test(v)) { k.push('noscript'); }
      if (/<iframe\b/i.test(v)) { k.push('iframe'); }
      if (kinds) { kinds.textContent = k.length ? k.join(', ') : (v.trim() ? 'HTML / text' : 'nothing yet'); }
    }
    function boot() {
      if (!window.CodeMirror || cm) { return; }
      cm = window.CodeMirror.fromTextArea(ta, { mode: 'htmlmixed', lineNumbers: true, lineWrapping: true, tabSize: 2, indentUnit: 2, viewportMargin: Infinity });
      cm.on('change', function () { refreshTrust(); detect(); });
      var label = document.querySelector('label[for="s-code"]');
      if (label) { cm.getInputField().setAttribute('aria-label', 'Code'); }
    }
    if (document.readyState === 'complete') { boot(); } else { window.addEventListener('load', boot); }
    ta.addEventListener('input', function () { refreshTrust(); detect(); });
    active.addEventListener('change', refreshTrust);
    refreshTrust();

    form.addEventListener('click', function (e) {
      var b = e.target.closest('[data-ed]');
      if (!b) { return; }
      var a = b.getAttribute('data-ed');
      if (a === 'copy') { copy(value(), b); }
      if (a === 'clear' && window.confirm('Remove all the code from the editor? Nothing is saved until you press Save.')) { cm ? cm.setValue('') : (ta.value = ''); refreshTrust(); detect(); }
      if (a === 'format') {
        if (typeof window.html_beautify !== 'function') { flash(b, 'Not available'); return; }
        var out = window.html_beautify(value(), { indent_size: 2, wrap_line_length: 0, preserve_newlines: true, max_preserve_newlines: 1, indent_scripts: 'normal', end_with_newline: false });
        cm ? cm.setValue(out) : (ta.value = out);
      }
    });
    form.addEventListener('submit', function (e) {
      if (cm) { cm.save(); }
      if (!trust.hidden && !$('input', trust).checked) {
        e.preventDefault();
        trust.scrollIntoView({ block: 'center' });
        $('input', trust).focus();
      }
    });
    // "Entire public website" and the page checkboxes exclude each other
    var all = $('[data-pages-all]', form), pages = $$('[data-pages] input', form);
    function syncPages() { pages.forEach(function (p) { p.disabled = all.checked; }); }
    all.addEventListener('change', syncPages);
    pages.forEach(function (p) { p.addEventListener('change', function () { if (pages.some(function (x) { return x.checked; })) { all.checked = false; syncPages(); } }); });
    syncPages();
  }

  /* ---------------------------------------------------------------- ads.txt: never drop lines by accident */
  var af = $('form[data-adstxt]');
  if (af) {
    af.addEventListener('submit', function (e) {
      var t = $('textarea', af), before = (t.getAttribute('data-original') || '').split(/\r?\n/).map(function (l) { return l.trim(); }).filter(Boolean);
      var now = t.value.split(/\r?\n/).map(function (l) { return l.trim(); });
      var gone = before.filter(function (l) { return now.indexOf(l) < 0; });
      if (gone.length && !window.confirm(gone.length + ' line(s) of the published ads.txt will be removed or changed:\n\n' + gone.slice(0, 8).join('\n') + (gone.length > 8 ? '\n…' : '') + '\n\nSave anyway?')) { e.preventDefault(); }
    });
  }
})();
