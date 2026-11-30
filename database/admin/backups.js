/* Backup & Restore page: every button calls backups-api.php. No framework; text is always inserted as text. */
(function () {
  'use strict';
  var cfgEl = document.getElementById('bkConfig');
  if (!cfgEl) { return; }
  var cfg = JSON.parse(cfgEl.textContent);
  var csrf = (document.querySelector('meta[name="admin-csrf"]') || {}).content || '';
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };

  function el(tag, attrs, kids) {
    var n = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      if (k === 'text') { n.textContent = attrs[k]; } else if (k === 'cls') { n.className = attrs[k]; } else { n.setAttribute(k, attrs[k]); }
    });
    (kids || []).forEach(function (c) { if (c) { n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); } });
    return n;
  }
  function human(b) {
    if (b === null || b === undefined) { return 'unknown'; }
    var u = ['B', 'KB', 'MB', 'GB', 'TB'], i = 0;
    while (b >= 1024 && i < u.length - 1) { b /= 1024; i++; }
    return (i === 0 ? b : b.toFixed(1)) + ' ' + u[i];
  }
  function num(n) { return Number(n || 0).toLocaleString(); }

  /** POST to the API. Resolves {status, data}; never rejects (network errors become status 0). */
  function api(action, data, opts) {
    var fd = new FormData();
    fd.append('action', action);
    Object.keys(data || {}).forEach(function (k) {
      if (Array.isArray(data[k])) { data[k].forEach(function (v) { fd.append(k + '[]', v); }); }
      else if (data[k] !== undefined && data[k] !== null) { fd.append(k, data[k]); }
    });
    return fetch(cfg.api, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF': csrf, 'Accept': 'application/json' }, signal: opts && opts.signal })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'The server answered with an unexpected response (HTTP ' + r.status + ').' }; }).then(function (d) { return { status: r.status, data: d }; }); })
      .catch(function () { return { status: 0, data: { ok: false, error: 'The connection to the server was lost.' } }; });
  }

  // ---------------------------------------------------------------- flash messages across reloads
  function flash(kind, text, list) { try { sessionStorage.setItem('bkFlash', JSON.stringify([kind, text, list || []])); } catch (e) {} }
  function showAlert(kind, text, list) {
    var box = $('#bkAlerts');
    var a = el('div', { cls: 'alert alert-' + kind, role: kind === 'danger' ? 'alert' : 'status' }, [el('div', {}, [text])]);
    if (list && list.length) { a.firstChild.appendChild(el('ul', { cls: 'bk-list' }, list.map(function (t) { return el('li', { text: t }); }))); }
    box.insertBefore(a, box.firstChild);
    a.scrollIntoView({ block: 'nearest' });
  }
  try {
    var f = JSON.parse(sessionStorage.getItem('bkFlash') || 'null');
    if (f) { sessionStorage.removeItem('bkFlash'); showAlert(f[0], f[1], f[2]); }
  } catch (e) {}
  function done(kind, text, list) { flash(kind, text, list); location.reload(); }
  /** The report of a failed restore as list lines: stage, completed stages, recovery, next step. */
  function failureLines(rep) {
    if (!rep || !rep.failed_stage) { return []; }
    return ['Failed stage: ' + rep.failed_stage, 'Reason: ' + rep.reason,
      'Completed before it: ' + (rep.completed_stages && rep.completed_stages.length ? rep.completed_stages.join(', ') : 'none'),
      'Recovery: ' + rep.recovery + (rep.snapshot_id ? ' Recovery snapshot: #' + rep.snapshot_id + '.' : ''), rep.rollback_check ? 'Rollback check: ' + rep.rollback_check : '', 'Next: ' + rep.next].filter(Boolean);
  }
  /** Restoration report: what was restored and how it was verified, one line each, from the actual results. */
  var MARK = { restored: '✓', ok: '✓', skipped: '–', not_run: '–', warn: '!', failed: '✗' };
  function reportLines(rep, labels) {
    if (!rep || !rep.components) { return []; }
    var L = labels || { components: {}, checks: {} }, out = [];
    Object.keys(rep.components).forEach(function (k) { var c = rep.components[k]; out.push((MARK[c[0]] || '•') + ' ' + (L.components[k] || k) + ': ' + c[1]); });
    Object.keys(rep.checks || {}).forEach(function (k) { var c = rep.checks[k]; out.push((MARK[c[0]] || '•') + ' Verified, ' + (L.checks[k] || k).toLowerCase() + ': ' + c[1]); });
    return out;
  }
  function contentsText(c) {
    if (!c) { return ''; }
    var names = [['articles', 'articles'], ['pages', 'pages'], ['categories', 'categories'], ['tags', 'tags'], ['users', 'users'], ['comments', 'comments'], ['media', 'media items'], ['media_files', 'media files'], ['nav_menus', 'menus'], ['nav_items', 'menu items'], ['redirects', 'redirects'], ['application_files', 'application files']];
    return names.filter(function (n) { return typeof c[n[0]] === 'number'; }).map(function (n) { return num(c[n[0]]) + ' ' + n[1]; }).join(', ');
  }
  function siteHead(w) {
    if (!w || !w.name) { return null; }
    var kids = [];
    if (w.favicon_data) { kids.push(el('img', { cls: 'bk-fav', src: w.favicon_data, alt: '', width: '32', height: '32' })); }
    kids.push(el('span', {}, [el('b', { text: w.name }), w.tagline ? el('small', { cls: 'bk-sub', text: w.tagline }) : null, w.url ? el('small', { cls: 'bk-sub', text: w.url }) : null]));
    return el('div', { cls: 'bk-site' }, kids);
  }
  function brandText(w) {
    if (!w) { return ''; }
    var have = [w.logo ? 'logo' : '', w.favicon ? 'favicon' : '', w.site_icon ? 'site icons' : ''].filter(Boolean);
    return have.length ? have.join(', ') + ' included' : 'No logo or favicon file in this backup';
  }
  function appText(a) {
    if (!a || !a.included) { return 'Not in this backup'; }
    return num(a.count) + ' files, ' + human(a.bytes) + (a.trusted ? '; made by this installation, restored with the backup' : '; made by another installation or modified: this server\'s code is kept');
  }

  /** Verification report: one line per check. */
  function checkList(report) {
    var labels = cfg.checks || {};
    var ul = el('ul', { cls: 'bk-checks' });
    Object.keys(labels).forEach(function (k) {
      var c = (report && report.checks && report.checks[k]) || { status: 'not_run', detail: '' };
      var st = { ok: 'Passed', failed: 'Failed', skipped: 'Not applicable', not_run: 'Not run' }[c.status] || c.status;
      ul.appendChild(el('li', { cls: 'bk-ck bk-ck-' + c.status }, [el('b', { text: labels[k] }), el('span', { cls: 'bk-ck-s', text: st }), c.detail ? el('small', { text: c.detail }) : null]));
    });
    return ul;
  }

  // ---------------------------------------------------------------- dialogs
  function open(id) {
    var d = document.getElementById(id);
    $$('.bk-dlg-err', d).forEach(function (e) { e.textContent = ''; });
    if (typeof d.showModal === 'function') { d.showModal(); } else { d.setAttribute('open', ''); }
    var first = $('input:not([type=hidden]):not([type=checkbox]), button[type=submit]', d);
    if (first) { first.focus(); }
    return d;
  }
  function close(d) { if (d.open) { d.close(); } }
  $$('[data-bk-open]').forEach(function (b) { b.addEventListener('click', function () { var d = open(b.getAttribute('data-bk-open')); if (d.id === 'bkImport') { resetImport(d); } }); });
  $$('[data-bk-close]').forEach(function (b) { b.addEventListener('click', function () { close(b.closest('dialog')); }); });
  $$('[data-bk-toggle]').forEach(function (c) {
    c.addEventListener('change', function () {
      var t = document.getElementById(c.getAttribute('data-bk-toggle'));
      t.hidden = !c.checked;
      $$('input', t).forEach(function (i) { i.required = c.checked; if (!c.checked) { i.value = ''; } });
    });
  });
  function err(d, text) { var e = $('.bk-dlg-err', d); if (e) { e.textContent = text || ''; } }
  function busy(btn, on) { if (btn) { btn.disabled = on; btn.classList.toggle('is-loading', on); } }

  /** Ask for a backup's password (encrypted backups). Resolves the password, or null when cancelled. */
  function askPassword(title) {
    return new Promise(function (resolve) {
      var d = open('bkPass');
      var form = $('form', d);
      $('#bkPassH').textContent = title || 'Backup password';
      form.reset();
      var answered = false;
      form.onsubmit = function (e) { e.preventDefault(); answered = true; var p = form.password.value; close(d); resolve(p); };
      d.addEventListener('close', function once() { d.removeEventListener('close', once); if (!answered) { resolve(null); } });
    });
  }

  // ---------------------------------------------------------------- progress
  var poll = null;
  function steps(kind) {
    var ol = $('#bkSteps');
    ol.textContent = '';
    var labels = kind === 'restore' ? cfg.restoreStages : cfg.backupStages;
    var keys = kind === 'restore' ? cfg.restoreKeys : cfg.backupKeys;
    keys.forEach(function (k, i) { ol.appendChild(el('li', { 'data-k': k, text: labels[i] })); });
  }
  function showProgress(kind, title) {
    var p = $('#bkProgress');
    p.hidden = false;
    $('#bkProgH').textContent = title;
    steps(kind);
    p.setAttribute('data-kind', kind);
    $('#bkState').textContent = 'Running';
    $$('[data-bk-open], .bk-tbl button').forEach(function (b) { b.disabled = true; });
    p.scrollIntoView({ block: 'start' });
  }
  function render(stage, pct, msg, failed) {
    var keys = $('#bkProgress').getAttribute('data-kind') === 'restore' ? cfg.restoreKeys : cfg.backupKeys;
    var at = keys.indexOf(stage);
    $$('#bkSteps li').forEach(function (li, i) {
      li.className = at < 0 ? '' : (i < at || stage === 'done' ? 'ok' : (i === at ? (failed ? 'bad' : 'now') : ''));
      if (i === at && !failed) { li.setAttribute('aria-current', 'step'); } else { li.removeAttribute('aria-current'); }
    });
    if (pct !== null) { $('#bkBar').value = pct; }
    if (msg) { $('#bkMsg').textContent = msg; }
  }
  function startPolling(kind) {
    stopPolling();
    poll = setInterval(function () {
      api('status', {}).then(function (r) {
        var d = r.data;
        if (!d || !d.ok) { return; }                     // e.g. signed out by a restore: the job's own response reports the result
        if (kind === 'restore' && d.restore) {
          var msg = d.restore.message;
          if (d.restore.stage === 'snapshot' && d.backup) { msg = 'Recovery snapshot: ' + (d.backup.message || d.backup.stage_label); }
          render(d.restore.stage, d.restore.progress, msg, false);
        } else if (kind === 'backup' && d.backup) {
          render(d.backup.stage, d.backup.progress, d.backup.message || d.backup.stage_label, false);
        } else if (kind === 'watch') {
          if (!d.busy) { stopPolling(); location.reload(); return; }
          var job = d.restore || d.backup;
          var k = d.restore ? 'restore' : 'backup';
          if (job) {
            if ($('#bkProgress').getAttribute('data-kind') !== k) { steps(k); $('#bkProgress').setAttribute('data-kind', k); }
            render(job.stage, job.progress, job.message || job.stage_label, false);
          }
        }
      });
    }, 1000);
  }
  function stopPolling() { if (poll) { clearInterval(poll); poll = null; } }
  function finishProgress(ok, msg) {
    stopPolling();
    var cur = $('#bkSteps li.now');
    render(ok ? 'done' : (cur ? cur.getAttribute('data-k') : ''), ok ? 100 : null, msg, !ok);
  }

  // ---------------------------------------------------------------- create
  var createForm = $('[data-bk-form="create"]');
  createForm.addEventListener('submit', function (e) {
    e.preventDefault();
    var d = createForm.closest('dialog');
    var enc = createForm.encrypt.checked;
    var pw = enc ? createForm.password.value : '';
    if (enc && pw.length < cfg.minPassword) { err(d, 'The password must have at least ' + cfg.minPassword + ' characters.'); return; }
    if (enc && pw !== createForm.password2.value) { err(d, 'The two passwords are different.'); return; }
    var preset = (createForm.querySelector('[name=preset]:checked') || {}).value || 'full';
    var parts = $$('[name="parts[]"]:checked', createForm).map(function (c) { return c.value; });
    if (preset === 'custom' && !parts.length) { err(d, 'Choose at least one part to back up.'); return; }
    close(d);
    var label = { full: 'full', database: 'database', files: 'files', custom: 'custom' }[preset];
    showProgress('backup', 'Creating ' + label + ' backup');
    render('prepare', 1, 'Preparing backup', false);
    startPolling('backup');
    api('create', { name: createForm.name.value, password: pw, password2: enc ? createForm.password2.value : '', preset: preset, parts: preset === 'custom' ? parts : undefined }).then(function (r) {
      createForm.reset();
      finishProgress(r.data.ok, r.data.ok ? 'Backup completed and verified.' : r.data.error);
      if (r.data.ok) { done('success', 'Backup “' + r.data.backup.name + '” (' + r.data.backup.scope_label + ') created and verified: ' + human(r.data.backup.bytes) + ', file ' + r.data.backup.file_name + '.'); }
      else { showAlert('danger', 'The backup failed and was discarded: ' + r.data.error); $$('[data-bk-open]').forEach(function (b) { b.disabled = false; }); }
    });
  });

  $$('[name=preset]', createForm).forEach(function (r) {
    r.addEventListener('change', function () { $('[data-bk-custom]', createForm).hidden = createForm.querySelector('[name=preset]:checked').value !== 'custom'; });
  });

  // ---------------------------------------------------------------- row actions
  $$('.bk-tbl [data-bk]').forEach(function (b) {
    b.addEventListener('click', function () {
      var tr = b.closest('tr');
      var id = tr.getAttribute('data-id'), name = tr.getAttribute('data-name'), enc = tr.getAttribute('data-enc') === '1';
      var act = b.getAttribute('data-bk');
      if (act === 'delete') { return del(id, name, b); }
      if (act === 'details') { return details(id); }
      if (act === 'verify') { return verify(id, name, enc, b); }
      if (act === 'restore') { return restore(id, name, enc); }
    });
  });

  function del(id, name, btn) {
    if (!window.confirm('Delete the backup “' + name + '”? The archive file is removed permanently.')) { return; }
    busy(btn, true);
    api('delete', { id: id }).then(function (r) {
      busy(btn, false);
      if (r.data.ok) { done('success', 'Backup “' + name + '” deleted.'); } else { showAlert('danger', r.data.error); }
    });
  }

  function verify(id, name, enc, btn) {
    (enc ? askPassword('Password to verify “' + name + '”') : Promise.resolve('')).then(function (pw) {
      if (pw === null) { return; }
      busy(btn, true);
      $('#bkState').textContent = 'Verifying';
      var dlg = open('bkDetails'), box = $('.bk-details', dlg);
      $('#bkDetailsH').textContent = 'Verifying “' + name + '”';
      box.textContent = 'Opening the archive, checking every SHA-256, reading the database dump and loading it into isolated test tables… The live site is not changed.';
      api('verify', { id: id, password: pw, test_restore: '1' }).then(function (r) {
        busy(btn, false);
        $('#bkState').textContent = 'Idle';
        var d = r.data;
        box.textContent = '';
        $('#bkDetailsH').textContent = (d.ok ? 'Verified: ' : 'Verification failed: ') + name;
        box.appendChild(el('div', { cls: 'alert alert-' + (d.ok ? 'success' : 'danger'), role: d.ok ? 'status' : 'alert' }, [el('div', { text: d.ok ? 'Every check passed. This backup can be restored.' : (d.errors || [d.error]).slice(0, 3).join(' ') })]));
        if (d.report) { box.appendChild(checkList(d.report)); }
        dlg.addEventListener('close', function once() { dlg.removeEventListener('close', once); location.reload(); });
      });
    });
  }

  function dl(rows) {
    var x = el('dl', { cls: 'bk-dl' });
    rows.forEach(function (r) { if (r && r[1] !== '' && r[1] !== undefined && r[1] !== null) { x.appendChild(el('dt', { text: r[0] })); x.appendChild(el('dd', { text: String(r[1]) })); } });
    return x;
  }
  function kinds(k) { return Object.keys(k || {}).map(function (n) { return num(k[n]) + ' ' + n; }).join(', '); }

  function details(id) {
    var d = open('bkDetails');
    var box = $('.bk-details', d);
    box.textContent = 'Loading…';
    api('details', { id: id }).then(function (r) {
      box.textContent = '';
      if (!r.data.ok) { box.appendChild(el('p', { cls: 'bk-dlg-err', text: r.data.error })); return; }
      var b = r.data.backup, m = r.data.manifest || {};
      $('#bkDetailsH').textContent = b.name;
      var head = siteHead(m.website);
      if (head) { box.appendChild(head); }
      box.appendChild(dl([
        ['Website', m.website ? [m.website.name, m.website.tagline].filter(Boolean).join(' · ') : ''], ['Description', m.website ? m.website.description : ''],
        ['Branding', m.website ? brandText(m.website) : ''],
        ['Created by', m.created_by && m.created_by.name ? m.created_by.name + (m.created_by.username ? ' (' + m.created_by.username + (m.created_by.role ? ', ' + m.created_by.role : '') + ')' : '') : ''],
        ['Holds', contentsText(m.contents)],
        ['Application files', m.format_version >= 3 ? appText(m.application) : 'Not in this backup (made before format 3)'],
        ['Backup', '#' + b.id + (m.backup_id ? ' · ' + m.backup_id : '')],
        ['Type', b.type], ['Contents', b.scope_label], ['Download name', b.file_name], ['Created', b.created_at + (m.timezone ? ' (' + m.timezone + ')' : '')],
        ['Site', m.site ? (m.site.name + ' · ' + m.site.url) : ''],
        ['CMS version', m.cms ? m.cms.version : ''], ['Backup format', m.format_version ? 'version ' + m.format_version : ''],
        ['Database', m.database ? (m.database.engine + ' ' + m.database.version + ', ' + b.tables_count + ' tables, ' + num(b.rows_count) + ' rows, ' + human(b.db_bytes)) : ''],
        ['Files', num(b.files_count) + ' files, ' + human(b.files_bytes) + (m.files && m.files.by_kind ? ' (' + kinds(m.files.by_kind) + ')' : '')],
        ['Archive size', human(b.bytes)],
        ['Encryption', b.encrypted ? 'AES-256 (password required to restore)' : 'None'],
        ['Credentials', m.secrets ? ({ withheld: m.secrets.count + ' API keys / private keys left out (a restore keeps the server\'s own)', 'included-encrypted': m.secrets.count + ' API keys / private keys inside the encrypted archive', included: 'API keys and private keys included', none: 'No database' }[m.secrets.policy] || '') : ''],
        ['Integrity', b.verify_status === 'ok' ? 'Verified ' + b.verified_at + ' (SHA-256 of every entry)' : (b.verify_status === 'failed' ? 'FAILED verification' : 'Not verified yet')],
        ['Database SHA-256', m.database ? m.database.sha256 : ''],
        ['Protected', b.protected ? 'Yes: ' + b.protected : 'No'],
        ['Not included', (m.excludes || []).join('; ')]
      ]));
      if (b.report) {
        box.appendChild(el('h3', { cls: 'sub-h', text: 'Verification (' + (b.report.by === 'creation' ? 'when created' : 'last check') + ', ' + String(b.report.at || '').replace('T', ' ').slice(0, 16) + ')' }));
        box.appendChild(checkList(b.report));
      }
      if (m.components) {
        box.appendChild(el('h3', { cls: 'sub-h', text: 'Contents' }));
        box.appendChild(el('ul', { cls: 'bk-list' }, Object.keys(m.components).map(function (k) {
          var c = m.components[k];
          return el('li', { text: k + ': ' + (c.tables !== undefined ? c.tables + ' tables, ' + num(c.rows) + ' rows' : num(c.files) + ' files') + ', ' + human(c.bytes) + (c.description ? ' (' + c.description + ')' : '') });
        })));
      }
      if (m.database && m.database.tables) {
        var t = m.database.tables;
        var det = el('details', {}, [el('summary', { text: 'Tables (' + Object.keys(t).length + ')' })]);
        det.appendChild(el('ul', { cls: 'bk-list bk-cols' }, Object.keys(t).map(function (n) { return el('li', { text: n + ': ' + num(t[n]) + ' rows' }); })));
        box.appendChild(det);
      }
      if (r.data.restores && r.data.restores.length) {
        box.appendChild(el('h3', { cls: 'sub-h', text: 'Restores of this backup' }));
        box.appendChild(el('ul', { cls: 'bk-list' }, r.data.restores.map(function (x) {
          var li = el('li', { text: x.created_at + ': ' + x.status.replace('_', ' ') + (x.report && x.report.scope ? ' · ' + x.report.scope : '') + (x.error ? ' (' + x.error + ')' : '') });
          var lines = x.status === 'completed' ? reportLines(x.report, r.data.report_labels) : failureLines(x.report);
          if (lines.length) { li.appendChild(el('ul', { cls: 'bk-list' }, lines.map(function (t) { return el('li', { text: t }); }))); }
          return li;
        })));
      }
    });
  }

  /** The detailed summary shown after an import and before a restore. */
  function summary(box, s, title) {
    box.textContent = '';
    box.hidden = false;
    box.appendChild(el('h3', { cls: 'sub-h', text: title }));
    if (s.errors && s.errors.length) {
      box.appendChild(el('div', { cls: 'alert alert-danger', role: 'alert' }, [el('div', {}, ['This backup cannot be used:', el('ul', { cls: 'bk-list' }, s.errors.map(function (t) { return el('li', { text: t }); }))])]));
    }
    if (s.warnings && s.warnings.length) {
      box.appendChild(el('div', { cls: 'alert alert-warning' }, [el('div', {}, [el('ul', { cls: 'bk-list' }, s.warnings.map(function (t) { return el('li', { text: t }); }))])]));
    }
    if (!s.created_at) { return; }
    var head = siteHead(s.website);
    if (head) { box.appendChild(head); }
    box.appendChild(dl([
      ['Name', s.name], ['Contents', s.scope_label], ['Site', s.site + (s.site_url ? ' · ' + s.site_url : '')], ['Created', s.created_at + (s.timezone ? ' (' + s.timezone + ')' : '')],
      ['Created by', s.created_by && s.created_by.name ? s.created_by.name + (s.created_by.role ? ' (' + s.created_by.role + ')' : '') : ''],
      ['Branding', s.website ? brandText(s.website) : ''], ['Holds', contentsText(s.contents)],
      ['Application files', s.format_version >= 3 ? appText(s.application) : 'Not in this backup (made before format 3)'],
      ['Comes from', s.migration ? s.migration.from + ' (this server: ' + s.migration.to + ')' : ''],
      ['CMS version', s.cms_version + (s.cms_version === s.current_version ? ' (same as this site)' : ' (this site: ' + s.current_version + (s.migrations ? '; the database is upgraded after restoring' : '') + ')')],
      ['Backup format', 'version ' + s.format_version], ['Database', s.db_engine + ', ' + s.tables + ' tables, ' + num(s.rows) + ' rows, ' + human(s.db_bytes)],
      ['Media files', num(s.files) + ' files, ' + human(s.files_bytes) + (kinds(s.by_kind) ? ' (' + kinds(s.by_kind) + ')' : '')],
      ['Archive', human(s.archive_bytes) + ', unpacks to ' + human(s.unpacked_bytes)],
      ['Encryption', s.encrypted ? (s.password_ok ? 'AES-256, password correct' : 'AES-256, password not given') : 'None'],
      ['Checksums', s.checksums_verified ? 'Every entry matches its SHA-256' : 'Not verified'],
      ['Credentials', s.secrets ? ({ withheld: s.secrets.count + ' left out; this server keeps its own', 'included-encrypted': s.secrets.count + ' inside the encrypted archive', included: 'Included', none: '' }[s.secrets.policy] || '') : ''],
      ['PHP limits', s.limits && s.limits.memory_limit ? 'memory ' + s.limits.memory_limit + ', time limit ' + (s.limits.set_time_limit ? 'can be lifted' : s.limits.max_execution_time + ' s') + ', uploads in parts (limit ' + s.limits.upload_max_filesize + ' does not apply)' : ''],
      ['Disk space', s.space_need ? human(s.space_need) + ' needed, ' + human(s.space_free) + ' free' : ''],
      ['Replaces now', s.current ? s.current.site + ': ' + s.current.tables + ' tables, ' + human(s.current.db_bytes) + ' database, ' + human(s.current.files_bytes) + ' media' : '']
    ]));
  }

  // ---------------------------------------------------------------- restore
  var restoreForm = $('[data-bk-form="restore"]');
  var restoreState = null;
  function restore(id, name, enc) {
    (enc ? askPassword('Password to restore “' + name + '”') : Promise.resolve('')).then(function (pw) {
      if (pw === null) { return; }
      var d = open('bkRestore');
      restoreState = { id: id, name: name, pw: pw };
      $('#bkRestoreH').textContent = 'Restore “' + name + '”';
      var box = $('.bk-sum', d);
      box.textContent = 'Checking the backup (structure, version, every checksum, disk space)…';
      $('.bk-confirm', d).hidden = true;
      restoreForm.confirm.value = '';
      $('[data-bk-submit]', d).disabled = true;
      $('.bk-ropts', d).hidden = true;
      api('preflight', { id: id, password: pw }).then(function (r) {
        if (!r.data.summary) { box.textContent = ''; err(d, r.data.error); return; }
        var sm = r.data.summary;
        summary(box, sm, r.data.ok ? 'All checks passed' : 'Checks failed');
        if (!r.data.ok) { return; }
        // what to restore: everything in the backup, or only its database or its files
        var parts = sm.parts || [], opts = $('.bk-rparts', d);
        opts.textContent = '';
        var untrusted = sm.application && sm.application.included && !sm.application.trusted;
        if (untrusted) { parts = parts.filter(function (p) { return p !== 'application'; }); }
        var choices = [['all', 'Everything in this backup (' + sm.scope_label + ')' + (untrusted ? ', except its application files: they were not made by this installation' : ''), parts]];
        if (parts.indexOf('database') !== -1 && parts.length > 1) { choices.push(['db', 'Only the database (articles, users, settings…); files stay as they are', ['database']]); }
        var fileParts = parts.filter(function (p) { return p === 'uploads' || p === 'media-trash'; });
        if (fileParts.length && parts.length > fileParts.length) { choices.push(['files', 'Only the files (uploaded media); the database stays as it is', fileParts]); }
        choices.forEach(function (c, i) {
          var inp = el('input', { type: 'radio', name: 'rpart', value: c[0] });
          if (i === 0) { inp.checked = true; }
          inp.setAttribute('data-parts', c[2].join(','));
          opts.appendChild(el('label', { cls: 'check' }, [inp, ' ' + c[1]]));
        });
        var what = function () {
          var p = ($('[name=rpart]:checked', d) || {}).getAttribute ? $('[name=rpart]:checked', d).getAttribute('data-parts').split(',') : parts;
          var db = p.indexOf('database') !== -1, fl = p.indexOf('uploads') !== -1 || p.indexOf('media-trash') !== -1, ap = p.indexOf('application') !== -1;
          $('.bk-what', d).textContent = (db && fl ? 'all articles, pages, users, settings and uploaded media' : (db ? 'all articles, pages, users and settings (the database)' : (fl ? 'the uploaded media files' : ''))) + (ap ? (db || fl ? ', and the application files (code, templates, styles)' : 'the application files (code, templates, styles)') : '') + '. Records and files added since the backup are removed';
          $('.bk-keepenv', d).hidden = !(db && sm.migration);
        };
        opts.onchange = what;
        restoreForm.keep_env.checked = true;
        $('.bk-ropts', d).hidden = false;
        what();
        $('.bk-confirm', d).hidden = false; restoreForm.confirm.focus();
      });
    });
  }
  restoreForm.confirm.addEventListener('input', function () {
    $('[data-bk-submit]', restoreForm).disabled = restoreForm.confirm.value.trim() !== 'RESTORE';
  });
  restoreForm.addEventListener('submit', function (e) {
    e.preventDefault();
    if (!restoreState || restoreForm.confirm.value.trim() !== 'RESTORE') { return; }
    var s = restoreState;
    close(restoreForm.closest('dialog'));
    showProgress('restore', 'Restoring “' + s.name + '”');
    render('preflight', 1, 'Preflight checks', false);
    startPolling('restore');
    var chosen = $('[name=rpart]:checked', restoreForm);
    var parts = chosen ? chosen.getAttribute('data-parts').split(',') : undefined;
    var keepVisible = !$('.bk-keepenv', restoreForm).hidden;
    api('restore', { id: s.id, password: s.pw, confirm: 'RESTORE', parts: parts, keep_env: keepVisible ? (restoreForm.keep_env.checked ? '1' : '0') : undefined }).then(function (r) {
      var d = r.data;
      restoreState = null;
      finishProgress(d.ok, d.ok ? 'Restore completed and verified.' : d.error);
      if (d.ok) {
        var rep = (d.restore && d.restore.report) || {};
        done('success', 'Backup “' + s.name + '” restored and verified (' + (rep.scope || 'everything') + '). A recovery snapshot of the previous site was kept' + (d.restore && d.restore.snapshot_id ? ' (#' + d.restore.snapshot_id + ')' : '') + '.',
          reportLines(rep, d.report_labels).concat(d.warnings || []));
      } else if (r.status === 0) {
        showAlert('warning', 'The connection was lost while restoring. The restore continues or rolls back on the server; reload this page in a minute to see the result.');
      } else {
        flash(d.rolled_back ? 'warning' : 'danger', (d.rolled_back ? 'The restore failed and was rolled back; the site is unchanged. ' : 'The restore failed. ') + d.error, failureLines(d.restore && d.restore.report));
        location.reload();
      }
    });
  });

  // ---------------------------------------------------------------- import (chunked upload)
  var importForm = $('[data-bk-form="import"]');
  var upload = null;
  function resetImport(d) {
    importForm.reset();
    $('.bk-sum', d).hidden = true;
    $('.bk-upbox', d).hidden = true;
    var b = $('[data-bk-submit]', d);
    b.hidden = false; b.disabled = false;
    $$('.bk-imp-restore', d).forEach(function (x) { x.remove(); });
  }
  importForm.closest('dialog').addEventListener('close', function () {
    if (upload && !upload.finished) { upload.cancelled = true; api('upload-cancel', { token: upload.token }); forget(); }   // closed on purpose: discard
  });
  /* Resumable upload: the server keeps what it received (per session); an interrupted upload, or the same file chosen
     again after a reload, continues from the last byte the server has. Progress = bytes the server confirmed. */
  var RKEY = 'bkUpload';
  function remember(file, token) { try { localStorage.setItem(RKEY, JSON.stringify({ token: token, name: file.name, size: file.size, mod: file.lastModified })); } catch (x) {} }
  function remembered(file) {
    try { var r = JSON.parse(localStorage.getItem(RKEY) || 'null'); return r && r.name === file.name && r.size === file.size && r.mod === file.lastModified ? r.token : null; } catch (x) { return null; }
  }
  function forget() { try { localStorage.removeItem(RKEY); } catch (x) {} }
  function dur(sec) { if (!isFinite(sec) || sec < 0) { return '…'; } sec = Math.round(sec); return sec < 60 ? sec + ' s' : (sec < 3600 ? Math.floor(sec / 60) + ' min ' + (sec % 60) + ' s' : Math.floor(sec / 3600) + ' h ' + Math.floor(sec % 3600 / 60) + ' min'); }
  var drop = $('[data-bk-drop]', importForm);
  if (drop) {
    ['dragenter', 'dragover'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('is-over'); }); });
    ['dragleave', 'drop'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.remove('is-over'); }); });
    drop.addEventListener('drop', function (e) {
      var f = e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0];
      if (!f) { return; }
      try { var dt = new DataTransfer(); dt.items.add(f); importForm.file.files = dt.files; } catch (x) { err(importForm.closest('dialog'), 'Choose the file with the button instead.'); return; }
      importForm.file.dispatchEvent(new Event('change'));
    });
  }
  importForm.file.addEventListener('change', function () {
    var f = importForm.file.files[0], d = importForm.closest('dialog');
    err(d, '');
    if (f && !/\.zip$/i.test(f.name)) { err(d, 'Choose a .zip backup file.'); }
    if (f && remembered(f)) { $('.bk-up-t', d).textContent = 'An interrupted upload of this file was found: it continues where it stopped.'; $('.bk-upbox', d).hidden = false; }
  });
  importForm.addEventListener('submit', function (e) {
    e.preventDefault();
    var d = importForm.closest('dialog');
    var file = importForm.file.files[0];
    var btn = $('[data-bk-submit]', d);
    err(d, '');
    if (!file) { err(d, 'Choose a backup file.'); return; }
    if (!/\.zip$/i.test(file.name)) { err(d, 'Choose a .zip backup file.'); return; }
    busy(btn, true);
    var box = $('.bk-upbox', d), bar = $('.bk-up', d), txt = $('.bk-up-t', d);
    box.hidden = false; bar.value = 0;
    var t0 = 0, b0 = 0, samples = [];
    var show = function (have) {
      var now = Date.now();
      samples.push([now, have]);
      while (samples.length > 2 && now - samples[0][0] > 8000) { samples.shift(); }       // speed over the last ~8 seconds
      var sp = samples.length > 1 ? (have - samples[0][1]) / Math.max(0.001, (now - samples[0][0]) / 1000) : 0;
      bar.value = Math.floor(100 * have / file.size);
      txt.textContent = 'Uploading backup: ' + Math.floor(100 * have / file.size) + '% · ' + human(have) + ' of ' + human(file.size)
        + (sp > 0 ? ' · ' + human(sp) + '/s · ' + dur((file.size - have) / sp) + ' left' : '');
    };
    var begin = function (token, offset) {
      upload = { token: token, finished: false, cancelled: false };
      remember(file, token);
      var tries = 0;
      t0 = Date.now(); b0 = offset;
      show(offset);
      var next = function () {
        if (upload.cancelled) { return; }
        if (offset >= file.size) { return finish(); }
        var part = file.slice(offset, Math.min(file.size, offset + cfg.chunk));
        fetch(cfg.api + '?action=upload-chunk&token=' + encodeURIComponent(upload.token) + '&offset=' + offset, {
          method: 'POST', body: part, credentials: 'same-origin', headers: { 'X-CSRF': csrf, 'Content-Type': 'application/octet-stream' }
        }).then(function (x) { return x.json().then(function (j) { j._status = x.status; return j; }); }).then(function (j) {
          if (j._status === 409 && typeof j.have === 'number' && j.have >= 0) { offset = j.have; return next(); }   // the server has more or less: continue from there
          if (!j.ok) { var er = new Error(j.error); er.fatal = j._status !== 0 && j._status < 500 && j._status !== 409; throw er; }
          offset = j.received; tries = 0;
          show(offset);
          next();
        }).catch(function (ex) {
          if (!ex.fatal && tries < 6 && !upload.cancelled) {                 // network trouble: wait and try the same part again
            tries++;
            txt.textContent = 'Connection problem, retrying in ' + Math.pow(2, tries) + ' s (attempt ' + tries + ' of 6)… ' + human(offset) + ' of ' + human(file.size) + ' are safe on the server.';
            setTimeout(function () {
              api('upload-status', { token: upload.token, name: file.name, size: file.size }).then(function (st) { if (st.data.ok) { offset = st.data.received; } next(); });
            }, Math.pow(2, tries) * 1000);
            return;
          }
          busy(btn, false);
          err(d, 'The upload stopped: ' + (ex.message || 'connection lost') + '. Press “Upload and check” again to continue from ' + human(offset) + '.');
        });
      };
      var finish = function () {
        err(d, '');
        var sbox = $('.bk-sum', d);
        sbox.hidden = false;
        bar.value = 100;
        txt.textContent = 'Uploaded ' + human(file.size) + ' in ' + dur((Date.now() - t0) / 1000) + '. Validating the archive and verifying every checksum…';
        sbox.textContent = '';
        api('upload-finish', { token: upload.token, password: importForm.password.value }).then(function (f) {
          upload.finished = true;
          forget();
          busy(btn, false);
          if (!f.data.summary) { sbox.hidden = true; err(d, f.data.error); return; }
          txt.textContent = f.data.ok ? 'Archive validated: structure, manifest, version and every checksum.' : 'The archive was rejected and deleted.';
          summary(sbox, f.data.summary, f.data.ok ? 'Imported: the backup passed every check' : 'Rejected: nothing was imported');
          if (f.data.ok) {
            btn.hidden = true;
            var go = el('button', { cls: 'btn danger bk-imp-restore', type: 'button' }, [el('i', { cls: 'fa-solid fa-clock-rotate-left', 'aria-hidden': 'true' }), 'Restore this backup…']);
            var list = el('button', { cls: 'btn ghost bk-imp-restore', type: 'button', text: 'Show in history' });
            go.addEventListener('click', function () { close(d); restore(String(f.data.id), f.data.backup.name, f.data.backup.encrypted); });
            list.addEventListener('click', function () { done('success', 'Backup “' + f.data.backup.name + '” imported.'); });
            $('.bk-dlg-act', d).appendChild(list);
            $('.bk-dlg-act', d).appendChild(go);
          }
        });
      };
      next();
    };
    var old = remembered(file);
    (old ? api('upload-status', { token: old, name: file.name, size: file.size }) : Promise.resolve({ data: { ok: false } })).then(function (st) {
      if (st.data.ok) { txt.textContent = 'Continuing the interrupted upload from ' + human(st.data.received) + '…'; return begin(old, st.data.received); }
      forget();
      api('upload-start', { name: file.name, size: file.size }).then(function (r) {
        if (!r.data.ok) { busy(btn, false); box.hidden = true; err(d, r.data.error); return; }
        begin(r.data.token, 0);
      });
    });
  });

  // ---------------------------------------------------------------- recover, settings
  $$('[data-bk-recover]').forEach(function (b) {
    b.addEventListener('click', function () {
      busy(b, true);
      api('recover', {}).then(function (r) { done(r.data.ok ? 'success' : 'danger', r.data.message || r.data.error); });
    });
  });
  var setForm = $('#bkSettings');
  setForm.addEventListener('submit', function (e) {
    e.preventDefault();
    var btn = $('button[type=submit]', setForm);
    busy(btn, true);
    var data = {};
    ['schedule', 'time', 'weekday', 'monthday', 'every_hours', 'scope', 'keep', 'max_age_days', 'max_storage_gb', 'notify'].forEach(function (k) { if (setForm[k]) { data[k] = setForm[k].value; } });
    data.secrets = (setForm.querySelector('[name=secrets]:checked') || {}).value || 'withhold';
    data.before_update = setForm.before_update.checked ? '1' : '';
    api('settings', data).then(function (r) {
      busy(btn, false);
      $('#bkSetMsg').textContent = r.data.ok ? r.data.message : r.data.error;
      if (r.data.ok) { $('#bkNext').textContent = r.data.next ? new Date(r.data.next).toLocaleString() : 'none'; }
    });
  });
  function schedFields() {
    var k = setForm.schedule.value;
    $$('[data-bk-when]', setForm).forEach(function (f) { f.hidden = f.getAttribute('data-bk-when').split(' ').indexOf(k) === -1; });
  }
  setForm.schedule.addEventListener('change', schedFields);
  schedFields();

  // a job started elsewhere (another tab, cron): follow it, then reload
  if (cfg.running) {
    showProgress('backup', 'A backup or restore is running');
    startPolling('watch');
  }
})();
