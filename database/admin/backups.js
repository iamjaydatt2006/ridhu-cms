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
    Object.keys(data || {}).forEach(function (k) { if (data[k] !== undefined && data[k] !== null) { fd.append(k, data[k]); } });
    return fetch(cfg.api, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF': csrf, 'Accept': 'application/json' }, signal: opts && opts.signal })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'The server answered with an unexpected response (HTTP ' + r.status + ').' }; }).then(function (d) { return { status: r.status, data: d }; }); })
      .catch(function () { return { status: 0, data: { ok: false, error: 'The connection to the server was lost.' } }; });
  }

  // ---------------------------------------------------------------- flash messages across reloads
  function flash(kind, text) { try { sessionStorage.setItem('bkFlash', JSON.stringify([kind, text])); } catch (e) {} }
  function showAlert(kind, text, list) {
    var box = $('#bkAlerts');
    var a = el('div', { cls: 'alert alert-' + kind, role: kind === 'danger' ? 'alert' : 'status' }, [el('div', {}, [text])]);
    if (list && list.length) { a.firstChild.appendChild(el('ul', { cls: 'bk-list' }, list.map(function (t) { return el('li', { text: t }); }))); }
    box.insertBefore(a, box.firstChild);
    a.scrollIntoView({ block: 'nearest' });
  }
  try {
    var f = JSON.parse(sessionStorage.getItem('bkFlash') || 'null');
    if (f) { sessionStorage.removeItem('bkFlash'); showAlert(f[0], f[1]); }
  } catch (e) {}
  function done(kind, text) { flash(kind, text); location.reload(); }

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
    close(d);
    showProgress('backup', 'Creating full backup');
    render('prepare', 1, 'Preparing database backup', false);
    startPolling('backup');
    api('create', { name: createForm.name.value, password: pw, password2: enc ? createForm.password2.value : '' }).then(function (r) {
      createForm.reset();
      finishProgress(r.data.ok, r.data.ok ? 'Backup completed and verified.' : r.data.error);
      if (r.data.ok) { done('success', 'Backup “' + r.data.backup.name + '” created and verified (' + human(r.data.backup.bytes) + ').'); }
      else { showAlert('danger', 'The backup failed and was discarded: ' + r.data.error); $$('[data-bk-open]').forEach(function (b) { b.disabled = false; }); }
    });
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
      api('verify', { id: id, password: pw }).then(function (r) {
        busy(btn, false);
        var d = r.data;
        if (d.ok) { done('success', 'Backup “' + name + '” is intact: every checksum matches (' + num(d.entries) + ' entries).'); }
        else { flash('danger', 'Backup “' + name + '” failed verification: ' + (d.errors || [d.error]).slice(0, 5).join(' ')); location.reload(); }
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
      box.appendChild(dl([
        ['Backup', '#' + b.id + (m.backup_id ? ' · ' + m.backup_id : '')],
        ['Type', b.type], ['Created', b.created_at + (m.timezone ? ' (' + m.timezone + ')' : '')],
        ['Site', m.site ? (m.site.name + ' · ' + m.site.url) : ''],
        ['CMS version', m.cms ? m.cms.version : ''], ['Backup format', m.format_version ? 'version ' + m.format_version : ''],
        ['Database', m.database ? (m.database.engine + ' ' + m.database.version + ', ' + b.tables_count + ' tables, ' + num(b.rows_count) + ' rows, ' + human(b.db_bytes)) : ''],
        ['Files', num(b.files_count) + ' files, ' + human(b.files_bytes) + (m.files && m.files.by_kind ? ' (' + kinds(m.files.by_kind) + ')' : '')],
        ['Archive size', human(b.bytes)],
        ['Encryption', b.encrypted ? 'AES-256 (password required to restore)' : 'None'],
        ['Integrity', b.verify_status === 'ok' ? 'Verified ' + b.verified_at + ' (SHA-256 of every entry)' : (b.verify_status === 'failed' ? 'FAILED verification' : 'Not verified yet')],
        ['Database SHA-256', m.database ? m.database.sha256 : ''],
        ['Protected', b.protected ? 'Yes: ' + b.protected : 'No'],
        ['Not included', (m.excludes || []).join('; ')]
      ]));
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
        box.appendChild(el('ul', { cls: 'bk-list' }, r.data.restores.map(function (x) { return el('li', { text: x.created_at + ': ' + x.status.replace('_', ' ') + (x.error ? ' (' + x.error + ')' : '') }); })));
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
    box.appendChild(dl([
      ['Name', s.name], ['Site', s.site + (s.site_url ? ' · ' + s.site_url : '')], ['Created', s.created_at + (s.timezone ? ' (' + s.timezone + ')' : '')],
      ['CMS version', s.cms_version + (s.cms_version === s.current_version ? ' (same as this site)' : ' (this site: ' + s.current_version + (s.migrations ? '; the database is upgraded after restoring' : '') + ')')],
      ['Backup format', 'version ' + s.format_version], ['Database', s.db_engine + ', ' + s.tables + ' tables, ' + num(s.rows) + ' rows, ' + human(s.db_bytes)],
      ['Media files', num(s.files) + ' files, ' + human(s.files_bytes) + (kinds(s.by_kind) ? ' (' + kinds(s.by_kind) + ')' : '')],
      ['Archive', human(s.archive_bytes) + ', unpacks to ' + human(s.unpacked_bytes)],
      ['Encryption', s.encrypted ? (s.password_ok ? 'AES-256, password correct' : 'AES-256, password not given') : 'None'],
      ['Checksums', s.checksums_verified ? 'Every entry matches its SHA-256' : 'Not verified'],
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
      api('preflight', { id: id, password: pw }).then(function (r) {
        if (!r.data.summary) { box.textContent = ''; err(d, r.data.error); return; }
        summary(box, r.data.summary, r.data.ok ? 'All checks passed' : 'Checks failed');
        if (r.data.ok) { $('.bk-confirm', d).hidden = false; restoreForm.confirm.focus(); }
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
    api('restore', { id: s.id, password: s.pw, confirm: 'RESTORE' }).then(function (r) {
      var d = r.data;
      restoreState = null;
      finishProgress(d.ok, d.ok ? 'Restore completed and verified.' : d.error);
      if (d.ok) {
        done('success', 'Backup “' + s.name + '” restored and verified.' + (d.warnings && d.warnings.length ? ' Notes: ' + d.warnings.join(' ') : '') + ' A recovery snapshot of the previous site was kept' + (d.restore && d.restore.snapshot_id ? ' (#' + d.restore.snapshot_id + ')' : '') + '.');
      } else if (r.status === 0) {
        showAlert('warning', 'The connection was lost while restoring. The restore continues or rolls back on the server; reload this page in a minute to see the result.');
      } else {
        flash(d.rolled_back ? 'warning' : 'danger', (d.rolled_back ? 'The restore failed and was rolled back; the site is unchanged. ' : 'The restore failed. ') + d.error);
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
    $('.bk-up', d).hidden = true;
    var b = $('[data-bk-submit]', d);
    b.hidden = false; b.disabled = false;
    $$('.bk-imp-restore', d).forEach(function (x) { x.remove(); });
  }
  importForm.closest('dialog').addEventListener('close', function () {
    if (upload && !upload.finished) { upload.cancelled = true; api('upload-cancel', { token: upload.token }); }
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
    var bar = $('.bk-up', d);
    bar.hidden = false; bar.value = 0;
    api('upload-start', { name: file.name, size: file.size }).then(function (r) {
      if (!r.data.ok) { busy(btn, false); bar.hidden = true; err(d, r.data.error); return; }
      upload = { token: r.data.token, finished: false, cancelled: false };
      var offset = 0;
      var next = function () {
        if (upload.cancelled) { return; }
        if (offset >= file.size) { return finish(); }
        var part = file.slice(offset, Math.min(file.size, offset + cfg.chunk));
        fetch(cfg.api + '?action=upload-chunk&token=' + encodeURIComponent(upload.token) + '&offset=' + offset, {
          method: 'POST', body: part, credentials: 'same-origin', headers: { 'X-CSRF': csrf, 'Content-Type': 'application/octet-stream' }
        }).then(function (x) { return x.json(); }).then(function (j) {
          if (!j.ok) { throw new Error(j.error); }
          offset = j.received;
          bar.value = Math.round(90 * offset / file.size);
          next();
        }).catch(function (ex) { busy(btn, false); err(d, 'The upload stopped: ' + (ex.message || 'connection lost') + '.'); api('upload-cancel', { token: upload.token }); });
      };
      var finish = function () {
        err(d, '');
        var box = $('.bk-sum', d);
        box.hidden = false;
        box.textContent = 'Uploaded. Checking the archive (every checksum)…';
        api('upload-finish', { token: upload.token, password: importForm.password.value }).then(function (f) {
          upload.finished = true;
          busy(btn, false);
          bar.value = 100;
          if (!f.data.summary) { box.hidden = true; err(d, f.data.error); return; }
          summary(box, f.data.summary, f.data.ok ? 'Imported: the backup passed every check' : 'Rejected: nothing was imported');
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
    api('settings', { schedule: setForm.schedule.value, keep: setForm.keep.value, before_update: setForm.before_update.checked ? '1' : '' }).then(function (r) {
      busy(btn, false);
      $('#bkSetMsg').textContent = r.data.ok ? r.data.message : r.data.error;
    });
  });

  // a job started elsewhere (another tab, cron): follow it, then reload
  if (cfg.running) {
    showProgress('backup', 'A backup or restore is running');
    startPolling('watch');
  }
})();
