/* SEO Analyzer: renders analyzer results (full page and the compact editor sidebar) and runs analyses.
   window.RidhuAnalyzer = { render(el, result, {compact}), request(fields) → Promise<result> } */
(function(){
  'use strict';
  var CSRF = (document.querySelector('meta[name="admin-csrf"]') || {}).content || '';
  var ST = { pass: ['PASS', 'fa-circle-check', 'st-pass'], warn: ['WARNING', 'fa-triangle-exclamation', 'st-warn'], fail: ['FAIL', 'fa-circle-xmark', 'st-fail'], na: ['NOT APPLICABLE', 'fa-circle-minus', 'st-na'] };
  var PR = { critical: 'Critical', high: 'High', medium: 'Medium', low: 'Low' };
  function esc(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, function(c){ return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function badge(st){ var s = ST[st] || ST.na; return '<span class="an-st ' + s[2] + '"><i class="fa-solid ' + s[1] + '" aria-hidden="true"></i>' + s[0] + '</span>'; }
  function scoreRing(v, label){
    var txt = v == null ? 'n/a' : v; var cls = v == null ? 'na' : (v >= 80 ? 'good' : (v >= 50 ? 'mid' : 'bad'));
    return '<div class="an-score an-' + cls + '"><span class="an-score-n">' + txt + '</span><span class="an-score-l">' + esc(label) + (v == null ? '' : ' <span class="sr-only">out of 100</span>') + '</span></div>';
  }
  function checkHtml(c, compact){
    var h = '<li class="an-check an-' + c.status + '"><details' + (c.status === 'fail' && !compact ? ' open' : '') + '><summary>' + badge(c.status) + '<span class="an-ct">' + esc(c.title) + '</span></summary><div class="an-cb">';
    h += '<p><b>Found:</b> ' + esc(c.found) + '</p>';
    if (!compact || c.status !== 'pass') h += '<p><b>Why it matters:</b> ' + esc(c.why) + '</p>';
    if (c.fix) h += '<p><b>How to fix:</b> ' + esc(c.fix) + '</p>';
    if (c.element) h += '<p class="an-meta"><b>Element:</b> <code>' + esc(c.element) + '</code>' + (c.location ? ' · <b>Template:</b> <code>' + esc(c.location) + '</code>' : '') + '</p>';
    if (c.current) h += '<p class="an-meta"><b>Current:</b> ' + esc(c.current) + '</p>';
    if (c.recommended) h += '<p class="an-meta"><b>Recommended:</b> ' + esc(c.recommended) + '</p>';
    if (c.items && c.items.length) h += '<ul class="an-items">' + c.items.map(function(x){ return '<li>' + esc(x) + '</li>'; }).join('') + '</ul>';
    return h + '</div></details></li>';
  }
  function render(el, r, opt){
    opt = opt || {};
    if (!r || !r.ok) { el.innerHTML = '<div class="alert alert-danger" role="alert">' + esc((r && r.error) || 'The analysis failed.') + '</div>'; return; }
    var c = r.counts, h = '';
    h += '<div class="an-overview">' + scoreRing(r.score, 'SEO score') + scoreRing(r.ai_score, 'AI readiness')
      + '<ul class="an-counts" aria-label="Check results"><li>' + badge('pass') + ' ' + c.pass + '</li><li>' + badge('warn') + ' ' + c.warn + '</li><li>' + badge('fail') + ' ' + c.fail + '</li><li>' + badge('na') + ' ' + c.na + '</li></ul>';
    if (!opt.compact) h += '<p class="an-sum">' + esc(r.target || '') + ' · ' + esc(r.page_type) + ' · ' + r.words + ' words (' + r.reading_minutes + ' min)' + (r.keyword ? ' · keyword “' + esc(r.keyword) + '”' : '') + (r.fetch ? ' · HTTP ' + r.fetch.status + ' in ' + r.fetch.ms + ' ms' + (r.fetch.chain && r.fetch.chain.length > 1 ? ' after ' + (r.fetch.chain.length - 1) + ' redirect(s)' : '') : '') + '</p>';
    h += '</div>';
    if (!opt.compact && r.recommendations && r.recommendations.length) {
      h += '<section class="panel an-recs" aria-labelledby="anRecH"><div class="panel-head"><h2 class="panel-title" id="anRecH">Prioritised fixes</h2><span class="hint">' + r.recommendations.length + ' item(s)</span></div><ol class="an-rec-list">';
      r.recommendations.forEach(function(x){
        h += '<li class="an-rec an-p-' + x.priority + '"><span class="an-prio">' + PR[x.priority] + '</span><div><b>' + esc(x.title) + '</b><p>' + esc(x.found) + '</p>' + (x.fix ? '<p class="an-fixline"><i class="fa-solid fa-wrench" aria-hidden="true"></i> ' + esc(x.fix) + '</p>' : '')
          + (x.element ? '<p class="an-meta">Element: <code>' + esc(x.element) + '</code>' + (x.location ? ' · Template: <code>' + esc(x.location) + '</code>' : '') + '</p>' : '')
          + (x.fixer && r.article_id && opt.canFix ? '<button type="button" class="btn sm ghost an-fix" data-fixer="' + esc(x.fixer) + '" data-article="' + r.article_id + '"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>Preview the fix</button><div class="an-fixbox" hidden></div>' : '')
          + '</div></li>';
      });
      h += '</ol></section>';
    }
    var groups = {};
    r.checks.forEach(function(ch){ (groups[ch.cat] = groups[ch.cat] || []).push(ch); });
    h += '<div class="an-cats">';
    Object.keys(r.categories).forEach(function(k){
      var cat = r.categories[k], list = groups[k] || []; if (!list.length) return;
      var order = { fail: 0, warn: 1, pass: 2, na: 3 }; list.sort(function(a, b){ return order[a.status] - order[b.status]; });
      h += '<section class="panel an-cat"><details' + (opt.compact ? '' : ' open') + '><summary class="panel-head"><span class="panel-title"><i class="fa-solid ' + cat.icon + '" aria-hidden="true"></i>' + esc(cat.label) + '</span>'
        + '<span class="an-cat-score">' + (cat.score == null ? 'n/a' : cat.score + '/100') + ' <span class="hint">weight ' + cat.weight + ' · ' + cat.pass + ' pass, ' + cat.warn + ' warn, ' + cat.fail + ' fail' + (cat.na ? ', ' + cat.na + ' n/a' : '') + '</span></span></summary>'
        + '<ul class="an-checks">' + list.map(function(x){ return checkHtml(x, opt.compact); }).join('') + '</ul></details></section>';
    });
    h += '</div>';
    if (!opt.compact) h += '<p class="hint an-note">Scores are computed from the checks above (pass = full, warning = half, fail = none; not-applicable checks are left out). They describe on-page quality; they do not predict rankings, AI Overviews or AI citations.</p>';
    el.innerHTML = h;
    el.querySelectorAll('.an-fix').forEach(function(b){ b.addEventListener('click', function(){ fix(b); }); });
  }
  function post(fields){
    var fd = new FormData(); Object.keys(fields).forEach(function(k){ fd.append(k, fields[k] == null ? '' : fields[k]); }); fd.append('_csrf', CSRF);
    return fetch('seo-analyzer-api.php', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF': CSRF } })
      .then(function(res){ return res.json().catch(function(){ return { ok: false, error: 'The server answered HTTP ' + res.status + '.' }; }); });
  }
  function fix(btn){
    var box = btn.nextElementSibling; btn.disabled = true;
    post({ action: 'fix', fixer: btn.getAttribute('data-fixer'), article_id: btn.getAttribute('data-article') }).then(function(d){
      btn.disabled = false; box.hidden = false;
      if (!d.ok) { box.innerHTML = '<p class="hint" role="status">' + esc(d.message || d.error) + '</p>'; return; }
      box.innerHTML = '<p>' + esc(d.message) + '</p>' + (d.current ? '<p class="an-meta">Now: ' + esc(d.current) + '</p>' : '') + (d.new ? '<p class="an-meta">After: ' + esc(d.new) + '</p>' : '')
        + (d.changes ? '<ul class="an-items">' + d.changes.map(function(x){ return '<li>' + esc(x) + '</li>'; }).join('') + '</ul>' : '')
        + '<button type="button" class="btn sm">Apply this change</button>';
      box.querySelector('button').addEventListener('click', function(){
        if (!confirm('Change the stored article now?')) return;
        this.disabled = true;
        post({ action: 'fix', fixer: btn.getAttribute('data-fixer'), article_id: btn.getAttribute('data-article'), confirm: 1 }).then(function(x){
          box.innerHTML = '<p role="status">' + esc(x.message || x.error) + '</p>'; if (window.RidhuA11y) RidhuA11y.announce(x.message || x.error || '');
        });
      });
    });
  }
  window.RidhuAnalyzer = { render: render, request: function(f){ return post(Object.assign({ action: 'analyze' }, f)); }, post: post };

  /* full analyzer page */
  var form = document.getElementById('anForm');
  if (!form) return;
  var result = document.getElementById('anResult'), status = document.getElementById('anStatus'), saveBtn = document.getElementById('anSave');
  var canFix = form.getAttribute('data-canfix') === '1';
  function mode(){ return (form.querySelector('input[name=mode]:checked') || {}).value || 'url'; }
  function sync(){
    var m = mode();
    form.querySelectorAll('[data-mode]').forEach(function(x){ x.hidden = x.getAttribute('data-mode').split(' ').indexOf(m) < 0; });
  }
  form.querySelectorAll('input[name=mode]').forEach(function(r){ r.addEventListener('change', sync); }); sync();
  form.addEventListener('submit', function(e){
    e.preventDefault();
    var m = mode(), btn = form.querySelector('button[type=submit]'), fields = { mode: m, keyword: form.keyword.value };
    if (m === 'url') { if (!form.url.value.trim()) { status.textContent = 'Enter an address.'; form.url.focus(); return; } fields.url = form.url.value.trim(); }
    else if (m === 'draft') { if (!form.article.value) { status.textContent = 'Choose an article.'; form.article.focus(); return; } fields = Object.assign(fields, { mode: 'draft', id: form.article.value, stored: 1 }); }
    else { fields.text = form.text.value; }
    btn.disabled = true; btn.classList.add('is-loading'); status.textContent = 'Analysing…'; result.setAttribute('aria-busy', 'true');
    result.innerHTML = '<div class="an-loading" aria-hidden="true"><span></span><span></span><span></span></div>';
    RidhuAnalyzer.request(fields).then(function(r){
      render(result, r, { canFix: canFix });
      status.textContent = r.ok ? 'Analysis finished: SEO score ' + (r.score == null ? 'not available' : r.score) + ', ' + r.counts.fail + ' failed, ' + r.counts.warn + ' warnings.' : (r.error || 'The analysis failed.');
      saveBtn.hidden = !r.ok;
      if (window.RidhuA11y) RidhuA11y.announce(status.textContent);
    }).catch(function(){ result.innerHTML = '<div class="alert alert-danger" role="alert">The analyzer could not be reached. Check your connection and try again.</div>'; status.textContent = 'The analysis failed.'; })
      .then(function(){ btn.disabled = false; btn.classList.remove('is-loading'); result.removeAttribute('aria-busy'); });
  });
  saveBtn.addEventListener('click', function(){
    saveBtn.disabled = true;
    post({ action: 'save' }).then(function(d){
      status.innerHTML = d.ok ? esc(d.message) + ' <a href="' + esc(d.url) + '">Open the report</a>' : esc(d.error);
      if (window.RidhuA11y) RidhuA11y.announce(d.ok ? d.message : d.error);
    }).then(function(){ saveBtn.disabled = false; });
  });
})();
