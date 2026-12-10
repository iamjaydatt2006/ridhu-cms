/* Article editor → Article experience & engagement: key takeaways (add, remove, reorder, preview, suggestion that needs
 * an editor's check), Read Also card picker (inserts a [read-also …] line at the cursor), corrections & updates rows.
 * Without JavaScript the fields still save (one takeaway field, existing corrections). */
(function () {
  'use strict';
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var MAX = 5;

  /* ---------------------------------------------------------------- per-story switches: mark overrides */
  $$('#sec-kit select[name^="ax["]').forEach(function (s) {
    s.addEventListener('change', function () { s.classList.toggle('kit-over', s.value !== ''); });
  });

  /* ---------------------------------------------------------------- key takeaways */
  var list = $('[data-kit-take]');
  if (list) {
    var prev = $('[data-take-preview]'), sugg = $('[data-take-suggested]'), review = $('[data-take-review]');
    var rows = function () { return $$('.kit-take-i', list); };
    function renumber() {
      rows().forEach(function (li, i) {
        var inp = $('input', li), lab = $('label', li);
        inp.id = 'ax-take-' + i; lab.setAttribute('for', inp.id); lab.textContent = 'Takeaway ' + (i + 1);
      });
      $('[data-take="add"]').disabled = rows().length >= MAX;
      preview();
    }
    function preview() {
      var items = rows().map(function (li) { return $('input', li).value.trim(); }).filter(Boolean);
      prev.innerHTML = '';
      if (!items.length) { prev.innerHTML = '<p class="hint">No points yet: the box is not shown.</p>'; return; }
      var box = document.createElement('div'); box.className = 'kit-take-box';
      var h = document.createElement('p'); h.className = 'kit-take-boxh'; h.textContent = 'Key takeaways'; box.appendChild(h);
      var ul = document.createElement('ul');
      items.forEach(function (t) { var li = document.createElement('li'); li.textContent = t; ul.appendChild(li); });
      box.appendChild(ul); prev.appendChild(box);
      if (sugg.value === '1' && !$('input', review).checked) { var w = document.createElement('p'); w.className = 'hint'; w.textContent = 'Suggested points: tick the check above, or they stay hidden on the website.'; prev.appendChild(w); }
    }
    function add(text) {
      if (rows().length >= MAX) { return null; }
      var li = rows()[0].cloneNode(true);
      $('input', li).value = text || '';
      list.appendChild(li);
      renumber();
      return li;
    }
    list.addEventListener('input', preview);
    document.addEventListener('ridhu-restored', renumber);   // a recovered working copy added or filled rows
    $('#kit-take').addEventListener('click', function (e) {
      var b = e.target.closest('[data-take]');
      if (!b) { return; }
      var a = b.getAttribute('data-take'), li = b.closest('.kit-take-i');
      if (a === 'add') { var n = add(''); if (n) { $('input', n).focus(); } }
      if (a === 'remove') { if (rows().length > 1) { li.remove(); } else { $('input', li).value = ''; } renumber(); }
      if (a === 'up' && li.previousElementSibling) { list.insertBefore(li, li.previousElementSibling); renumber(); b.focus(); }
      if (a === 'down' && li.nextElementSibling) { list.insertBefore(li.nextElementSibling, li); renumber(); b.focus(); }
      if (a === 'suggest') {
        // the first sentence of the first paragraphs: a starting point the editor must check and rewrite
        var ta = document.getElementById('f-content'), html = ta && ta.ridhuGetHtml ? ta.ridhuGetHtml() : (ta ? ta.value : '');
        if (!window.DOMPurify) { return; }
        var d = DOMPurify.sanitize(html, { RETURN_DOM_FRAGMENT: true, SANITIZE_DOM: false, FORCE_BODY: true });   // cleaned, inert: only its text is read
        var out = [];
        $$('p', d).forEach(function (p) {
          if (out.length >= 4 || p.closest('blockquote, li, figure')) { return; }
          var t = p.textContent.replace(/\s+/g, ' ').trim(); if (t.length < 40 || /^\[read-also/i.test(t)) { return; }
          var s = (t.match(/^.+?[.!?।](\s|$)/) || [t])[0].trim();
          if (s.length > 200) { s = s.slice(0, 197).replace(/\s+\S*$/, '') + '…'; }
          out.push(s);
        });
        if (!out.length) { window.alert('The story has no paragraphs long enough to suggest from yet.'); return; }
        if (rows().some(function (r) { return $('input', r).value.trim(); }) && !window.confirm('Replace the current points with suggestions?')) { return; }
        rows().slice(1).forEach(function (r) { r.remove(); });
        $('input', rows()[0]).value = out[0];
        out.slice(1).forEach(function (t) { add(t); });
        sugg.value = '1';
        review.hidden = false;
        $('input', review).checked = false;
        renumber();
        $('input', review).focus();
      }
    });
    $('input', review).addEventListener('change', preview);
    renumber();
  }

  /* ---------------------------------------------------------------- Read Also card */
  var q = $('#kit-ra-q');
  if (q) {
    var box = $('#kit-ra-list'), sel = $('#kit-ra-sel'), ins = $('[data-ra-insert]'), code = $('[data-ra-code]');
    var chosen = null, timer = 0;
    function shortcode() {
      if (!chosen) { return ''; }
      var t = $('#kit-ra-title').value.replace(/["\]\[]/g, '').trim(), l = $('#kit-ra-label').value.replace(/["\]\[]/g, '').trim();
      return '[read-also id="' + chosen.id + '"' + (t ? ' title="' + t + '"' : '') + (l ? ' label="' + l + '"' : '') + ($('#kit-ra-thumb').checked ? '' : ' thumb="no"') + ']';
    }
    function refresh() { var s = shortcode(); code.textContent = s; ins.disabled = !s; }
    ['#kit-ra-title', '#kit-ra-label', '#kit-ra-thumb'].forEach(function (x) { $(x).addEventListener('input', refresh); $(x).addEventListener('change', refresh); });
    q.addEventListener('input', function () {
      clearTimeout(timer);
      var v = q.value.trim();
      if (v.length < 2) { box.hidden = true; return; }
      timer = setTimeout(function () {
        if (window.__ridhuLookupCtl) { try { window.__ridhuLookupCtl.abort(); } catch (e) {} }
        var ctl = window.AbortController ? new AbortController() : null; window.__ridhuLookupCtl = ctl;
        fetch('article-lookup.php?q=' + encodeURIComponent(v), { credentials: 'same-origin', signal: ctl ? ctl.signal : undefined }).then(function (r) { return r.json(); }).then(function (d) {
          box.innerHTML = '';
          (d.items || []).forEach(function (it) {
            var li = document.createElement('li'); li.setAttribute('role', 'option'); li.tabIndex = 0; li.dataset.id = it.id;
            li.textContent = it.title + ' · #' + it.id + (it.date ? ' · ' + it.date : '');
            li.addEventListener('click', function () { pick(it); });
            li.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pick(it); } });
            box.appendChild(li);
          });
          if (!box.children.length) { var n = document.createElement('li'); n.textContent = 'No published story found.'; box.appendChild(n); }
          box.hidden = false;
        }).catch(function () { box.hidden = true; });
      }, 250);
    });
    function pick(it) { chosen = it; sel.textContent = 'Chosen: ' + it.title + ' (#' + it.id + ')'; box.hidden = true; q.value = it.title; refresh(); ins.focus(); }
    ins.addEventListener('click', function () {
      var s = shortcode(), ta = document.getElementById('f-content');
      if (!s) { return; }
      var html = '<p>' + s.replace(/&/g, '&amp;').replace(/</g, '&lt;') + '</p>';
      if (ta && ta.ridhuInsertHtml) { ta.ridhuInsertHtml(html); sel.textContent = 'Inserted. It shows as a card on the website.'; }
      else if (navigator.clipboard) { navigator.clipboard.writeText(s); sel.textContent = 'Copied. Paste it on its own line in the story.'; }
    });
  }

  /* ---------------------------------------------------------------- corrections & updates */
  var cl = $('[data-cor-list]'), tpl = $('[data-cor-tpl]');
  if (cl && tpl) {
    var next = cl.querySelectorAll('[data-cor-row]').length;
    $('[data-cor-add]').addEventListener('click', function () {
      var i = 'n' + (next++);
      var wrap = document.createElement('div');
      wrap.innerHTML = tpl.innerHTML.replace(/__I__/g, i);
      var row = wrap.firstElementChild;
      cl.appendChild(row);
      var t = row.querySelector('input[name$="[title]"]'); if (t) { t.focus(); }
    });
    cl.addEventListener('click', function (e) {
      var b = e.target.closest('[data-cor-remove]');
      if (b && window.confirm('Remove this entry? Saved entries disappear from the story when you save.')) { b.closest('[data-cor-row]').remove(); }
    });
  }
})();
