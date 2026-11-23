/* Admin → Updates: check, start, live progress (polling the job on the server), settings. Text is inserted as text. */
(function () {
  'use strict';
  var cfgEl = document.getElementById('upConfig');
  if (!cfgEl) { return; }
  var cfg = JSON.parse(cfgEl.textContent);
  var csrf = (document.querySelector('meta[name="admin-csrf"]') || {}).content || '';
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };

  function api(action, data) {
    var fd = new FormData();
    fd.append('action', action);
    Object.keys(data || {}).forEach(function (k) { if (data[k] !== undefined && data[k] !== null) { fd.append(k, data[k]); } });
    return fetch(cfg.api, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF': csrf, 'Accept': 'application/json' } })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'The server answered with an unexpected response (HTTP ' + r.status + ').' }; }).then(function (d) { d._http = r.status; return d; }); })
      .catch(function () { return { ok: false, error: 'The connection to the server was lost.', _http: 0 }; });
  }
  function alertBox(kind, text) {
    var box = $('#upAlerts');
    var a = document.createElement('div');
    a.className = 'alert alert-' + kind;
    a.setAttribute('role', kind === 'danger' ? 'alert' : 'status');
    a.textContent = text;
    box.insertBefore(a, box.firstChild);
    a.scrollIntoView({ block: 'nearest' });
  }
  function busy(btn, on) { if (btn) { btn.disabled = on; btn.setAttribute('aria-busy', on ? 'true' : 'false'); } }

  // ---------------------------------------------------------------- check again
  $$('[data-up-check]').forEach(function (b) {
    b.addEventListener('click', function () {
      busy(b, true);
      api('check').then(function (d) {
        busy(b, false);
        if (d.ok) { location.reload(); } else { alertBox('warning', d.error || 'The check failed.'); }
      });
    });
  });

  // ---------------------------------------------------------------- recover
  $$('[data-up-recover]').forEach(function (b) {
    b.addEventListener('click', function () {
      busy(b, true);
      api('recover').then(function (d) {
        busy(b, false);
        if (d.ok) { location.reload(); } else { alertBox('danger', d.message || d.error || 'The rollback failed.'); }
      });
    });
  });

  // ---------------------------------------------------------------- settings
  var sf = $('#upSettings');
  if (sf) {
    sf.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var data = {};
      new FormData(sf).forEach(function (v, k) { data[k] = v; });
      var btn = $('button[type="submit"]', sf);
      busy(btn, true);
      api('settings', data).then(function (d) {
        busy(btn, false);
        alertBox(d.ok ? 'success' : 'danger', d.ok ? d.message : (d.error || 'The settings were not saved.'));
      });
    });
  }

  // ---------------------------------------------------------------- confirm + start
  var dlg = $('#upConfirm');
  var openBtn = $('[data-up-open]');
  if (dlg && openBtn) {
    var input = $('input[name="confirm"]', dlg);
    var submit = $('[data-up-submit]', dlg);
    var err = $('.bk-dlg-err', dlg);
    openBtn.addEventListener('click', function () { input.value = ''; submit.disabled = true; err.textContent = ''; dlg.showModal(); input.focus(); });
    $('[data-up-close]', dlg).addEventListener('click', function () { dlg.close(); });
    input.addEventListener('input', function () { submit.disabled = input.value.trim().toUpperCase() !== 'UPDATE'; });
    $('#upConfirmForm').addEventListener('submit', function (ev) {
      ev.preventDefault();
      if (submit.disabled) { return; }
      submit.disabled = true;
      openBtn.disabled = true;
      api('start', { version: cfg.version, confirm: input.value.trim().toUpperCase() }).then(function (d) {
        if (!d.ok || !d.id) {
          submit.disabled = false;
          openBtn.disabled = false;
          err.textContent = d.error || 'The update could not be started.';
          return;
        }
        dlg.close();
        start(d.id);
      });
    });
  }

  // ---------------------------------------------------------------- progress (survives reloads: the page renders the running job)
  var timer = null;
  var failures = 0;
  function render(job) {
    var panel = $('#upProgress');
    panel.hidden = false;
    $('#upProgH').textContent = 'Updating Ridhu CMS to ' + job.to;
    var pct = job.progress;
    var msg = job.message || job.stage_label;
    if (job.stage === 'backup' && job.backup && job.backup.status === 'running') {
      // the backup reports its own real progress; it fills the backup stage of the bar (8 % … 36 %)
      pct = 8 + Math.round(28 * job.backup.progress / 100);
      msg = 'Creating a full backup: ' + (job.backup.message || job.backup.stage) + ' (' + job.backup.progress + ' %)';
    }
    $('#upBar').value = pct;
    $('#upMsg').textContent = msg;
    var idx = cfg.stages.indexOf(job.stage === 'rollback' || job.stage === 'failed' || job.stage === 'rolled_back' ? job.failed_stage : job.stage);
    $$('#upSteps li').forEach(function (li, i) {
      li.className = '';
      if (job.status === 'completed' || i < idx) { li.className = 'ok'; }
      else if (i === idx) { li.className = ['failed', 'rolled_back'].indexOf(job.status) >= 0 ? 'bad' : 'now'; }
      if (i === idx && job.status === 'running') { li.setAttribute('aria-current', 'step'); } else { li.removeAttribute('aria-current'); }
    });
    $('#upState').textContent = job.status === 'completed' ? 'Up to date' : (job.status === 'running' || job.status === 'queued' ? 'Updating…' : 'Update failed');
  }
  function poll(id) {
    api('status', { id: id }).then(function (d) {
      if (!d.ok || !d.job) {
        // during the switch of the files the API may briefly answer an error: keep polling, give up after 2 minutes
        if (++failures > 60) { $('#upMsg').textContent = 'The server is not answering. The update continues there; reload this page in a few minutes.'; return; }
        timer = setTimeout(function () { poll(id); }, 2000);
        return;
      }
      failures = 0;
      render(d.job);
      if (d.job.status === 'completed' || d.job.status === 'failed' || d.job.status === 'rolled_back') {
        location.href = 'updates.php?job=' + d.job.id + '#upResult';
        return;
      }
      timer = setTimeout(function () { poll(id); }, 1500);
    });
  }
  function start(id) {
    if (timer) { clearTimeout(timer); }
    $('#upProgress').hidden = false;
    $('#upProgress').setAttribute('data-id', id);
    $('#upProgress').scrollIntoView({ block: 'start' });
    poll(id);
  }
  if (cfg.running) { start(cfg.running); }
}());
