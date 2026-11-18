/* Admin → SEO: copy buttons, robots.txt editor (CodeMirror + live validation). */
(function () {
  'use strict';
  var $ = function (s, r) { return (r || document).querySelector(s); };

  /* Copy a URL to the clipboard */
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-copy]');
    if (!b) return;
    var text = b.getAttribute('data-copy'), icon = b.querySelector('.fa-solid');
    var done = function (ok) {
      if (icon) { icon.className = 'fa-solid ' + (ok ? 'fa-check' : 'fa-xmark'); setTimeout(function () { icon.className = 'fa-solid fa-copy'; }, 1500); }
      b.setAttribute('title', ok ? 'Copied' : 'Copy failed');
    };
    if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(text).then(function () { done(true); }, function () { done(false); }); }
    else {
      var ta = document.createElement('textarea'); ta.value = text; ta.style.position = 'fixed'; ta.style.opacity = '0'; document.body.appendChild(ta); ta.select();
      try { done(document.execCommand('copy')); } catch (x) { done(false); } ta.remove();
    }
  });

  /* robots.txt editor */
  var ta = $('#robotsText'), form = $('#robotsForm');
  if (!ta || !form) return;
  var cm = null;
  if (window.CodeMirror) {
    CodeMirror.defineMode('robots', function () {
      return {
        startState: function () { return { val: false }; },
        token: function (s, st) {
          if (s.sol()) st.val = false;
          if (s.match(/^\s*#.*/)) return 'comment';
          if (!st.val && s.match(/^\s*(user-agent|allow|disallow|sitemap|crawl-delay|host|clean-param)(?=\s*:)/i)) { return 'keyword'; }
          if (!st.val && s.match(/^\s*[A-Za-z-]+(?=\s*:)/)) return 'error';
          if (!st.val && s.eat(':')) { st.val = true; return 'operator'; }
          if (s.match(/\{\{(origin|sitemap)\}\}/)) return 'variable-2';
          if (s.match(/[*$]/)) return 'atom';
          s.next(); return st.val ? 'string' : null;
        }
      };
    });
    cm = CodeMirror.fromTextArea(ta, { mode: 'robots', lineNumbers: true, lineWrapping: true, readOnly: ta.readOnly ? 'nocursor' : false, viewportMargin: Infinity });
    cm.getWrapperElement().classList.add('robots-cm');
    cm.getInputField().setAttribute('aria-label', 'robots.txt');
    cm.getInputField().setAttribute('aria-describedby', 'robotsIssues');
  }
  var issues = $('#robotsIssues'), prev = $('#robotsPreview'), confirmRow = $('#robotsConfirmRow'), timer = 0;
  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function check() {
    if (cm) cm.save();
    var fd = new FormData(form); fd.set('action', 'robots_check');
    return fetch('seo.php?tab=robots', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) { issues.innerHTML = '<p class="ri ri-error">' + esc(d.error) + '</p>'; return; }
        var html = '';
        (d.errors || []).forEach(function (m) { html += '<p class="ri ri-error"><i class="fa-solid fa-circle-xmark" aria-hidden="true"></i>' + esc(m) + '</p>'; });
        (d.warnings || []).forEach(function (m) { html += '<p class="ri ri-warn"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>' + esc(m) + '</p>'; });
        if (!html) html = '<p class="ri ri-ok"><i class="fa-solid fa-circle-check" aria-hidden="true"></i>No problems found. ' + (d.sitemaps || []).length + ' sitemap line(s).</p>';
        issues.innerHTML = html;
        if (prev) prev.textContent = d.preview || '';
        if (confirmRow) confirmRow.hidden = !(d.warnings && d.warnings.length);
      })
      .catch(function () { issues.innerHTML = '<p class="ri ri-error">Could not validate. Check your connection.</p>'; });
  }
  if (cm) cm.on('change', function () { clearTimeout(timer); timer = setTimeout(check, 500); });
  else ta.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(check, 500); });
  var btn = $('#robotsCheck'); if (btn) btn.addEventListener('click', check);
  /* Sitemap directive management: append the sitemap index / news lines that are missing */
  var sm = $('#robotsSitemaps');
  if (sm) sm.addEventListener('click', function () {
    var lines = JSON.parse(sm.getAttribute('data-lines') || '[]'), text = cm ? cm.getValue() : ta.value;
    var origin = (document.getElementById('robotsPreview') || {}).textContent || '';
    var add = lines.filter(function (l) {
      var url = l.replace(/^Sitemap:\s*/i, '');
      var re = new RegExp('^\\s*sitemap\\s*:\\s*' + url.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '\\s*$', 'im');
      return !re.test(text);
    });
    if (!add.length) { issues.insertAdjacentHTML('afterbegin', '<p class="ri ri-ok"><i class="fa-solid fa-circle-check" aria-hidden="true"></i>The sitemap lines are already there.</p>'); return; }
    var next = text.replace(/\s*$/, '') + '\n\n' + add.join('\n') + '\n';
    if (cm) cm.setValue(next); else { ta.value = next; check(); }
  });
  form.addEventListener('submit', function () { if (cm) cm.save(); }, true);
  check();
})();
