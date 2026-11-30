/* Ridhu CMS — sign-in, Change password and installer behaviour (assets/js/auth.js). No dependencies, no build step.
 *
 *   [data-pw-toggle]        show / hide the password in the input named by aria-controls
 *   input[type=password]    Caps Lock hint in [data-caps-for="<input id>"]
 *   input[data-pw-meter]    strength meter + rule checklist; mirrors App\PasswordPolicy (the server decides)
 *   input[data-match]       "passwords match" check against the input id in data-match
 *   form[data-guard]        friendly client-side checks before sending, then one submission only (loading button)
 *   [data-reveal-when]      show an element while the checkbox with that id is ticked
 *   form[data-install]      run the installation stages one request each and show the real result of each
 *
 * Everything here is an enhancement: every form also works without JavaScript and is validated on the server.
 */
(function () {
  'use strict';
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };

  /* ---- show / hide password ---- */
  $$('[data-pw-toggle]').forEach(function (b) {
    var input = document.getElementById(b.getAttribute('aria-controls'));
    if (!input) return;
    b.hidden = false;
    b.addEventListener('click', function () {
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      b.setAttribute('aria-pressed', show ? 'true' : 'false');
      var t = show ? 'Hide password' : 'Show password';
      b.setAttribute('aria-label', t); b.title = t;
      input.focus();
    });
  });
  // never submit a password as visible text into the browser's form history
  document.addEventListener('submit', function (e) {
    $$('[data-pw-toggle][aria-pressed="true"]', e.target).forEach(function (b) {
      var i = document.getElementById(b.getAttribute('aria-controls')); if (i) i.type = 'password';
      b.setAttribute('aria-pressed', 'false');
    });
  }, true);

  /* ---- Caps Lock hint ---- */
  $$('[data-caps-for]').forEach(function (hint) {
    var input = document.getElementById(hint.getAttribute('data-caps-for'));
    if (!input) return;
    var check = function (e) { if (e.getModifierState) hint.hidden = !e.getModifierState('CapsLock'); };
    input.addEventListener('keydown', check);
    input.addEventListener('keyup', check);
    input.addEventListener('blur', function () { hint.hidden = true; });
  });

  /* ---- password rules (keep in sync with src/PasswordPolicy.php) ---- */
  var MIN = 10, PASSPHRASE = 16, MAX_BYTES = 72;
  var COMMON = ['password', 'passw0rd', 'password1', 'qwerty', 'qwertyuiop', 'asdfghjkl', 'zxcvbnm', 'letmein', 'welcome',
    'iloveyou', 'admin', 'administrator', 'changeme', 'secret', 'monkey', 'dragon', 'football', 'baseball', 'sunshine',
    'princess', 'master', 'login', 'abc123', 'trustno1', 'superman', 'starwars', 'whatever', 'ridhu', 'ridhucms', 'india',
    'cricket', '1234567890', '0123456789', '1111111111', '123123123', '987654321', '12345678910', '1q2w3e4r5t', '1qaz2wsx'];
  var chars = function (s) { return Array.from ? Array.from(s).length : s.length; };
  var bytes = function (s) { return window.TextEncoder ? new TextEncoder().encode(s).length : s.length; };
  function classes(s) {
    return (/\p{Ll}/u.test(s) ? 1 : 0) + (/\p{Lu}/u.test(s) ? 1 : 0) + (/\d/.test(s) ? 1 : 0) + (/[^\p{L}\d]/u.test(s) ? 1 : 0);
  }
  function rules(pw, user, email) {
    var l = pw.toLowerCase(), core = l.replace(/[\d\W_]+$/u, '');
    var local = email.indexOf('@') > 0 ? email.slice(0, email.indexOf('@')).toLowerCase() : '';
    var personal = [user.toLowerCase().trim(), local].filter(function (w) { return chars(w) >= 3; });
    return {
      length: chars(pw) >= MIN && bytes(pw) <= MAX_BYTES,
      mix: chars(pw) >= PASSPHRASE || classes(pw) >= 3,
      common: pw !== '' && !/^(.)\1*$/su.test(l) && COMMON.indexOf(l) < 0 && COMMON.indexOf(core) < 0,
      personal: pw !== '' && !personal.some(function (w) { return l.indexOf(w) >= 0; })
    };
  }
  $$('input[data-pw-meter]').forEach(function (input) {
    var form = input.form;
    var meter = document.getElementById(input.id + '-meter');
    var label = document.getElementById(input.id + '-strength');
    var list = document.getElementById(input.id + '-rules');
    var userIn = form && form.querySelector(input.getAttribute('data-user') || 'x');
    var mailIn = form && form.querySelector(input.getAttribute('data-email') || 'x');
    var fixedUser = input.getAttribute('data-user-value') || '', fixedMail = input.getAttribute('data-email-value') || '';
    function update() {
      var pw = input.value;
      var r = rules(pw, userIn ? userIn.value : fixedUser, mailIn ? mailIn.value : fixedMail);
      var met = 0;
      if (list) $$('li[data-rule]', list).forEach(function (li) { var ok = !!r[li.getAttribute('data-rule')]; li.classList.toggle('ok', ok); met += ok ? 1 : 0; });
      var all = r.length && r.mix && r.common && r.personal;
      var score = pw === '' ? 0 : !all ? (met >= 3 ? 2 : 1) : (chars(pw) >= 14 && classes(pw) >= 3) || chars(pw) >= 20 ? 4 : 3;
      if (meter) meter.setAttribute('data-score', String(score));
      if (label) label.textContent = pw === '' ? '' : ['', 'Too weak', 'Not yet', 'Good', 'Strong'][score];
      input.setAttribute('data-ok', all ? '1' : '0');
    }
    input.addEventListener('input', update);
    if (userIn) userIn.addEventListener('input', update);
    if (mailIn) mailIn.addEventListener('input', update);
    update();
  });

  /* ---- form checks + single submission ---- */
  function errorBox(el) { return document.getElementById(el.id + '-error'); }
  function setError(el, msg) {
    var box = errorBox(el);
    if (box) box.textContent = msg || '';
    if (msg) el.setAttribute('aria-invalid', 'true'); else el.removeAttribute('aria-invalid');
  }
  function message(el) {
    var v = el.validity;
    if (el.type === 'checkbox' && v.valueMissing) return el.getAttribute('data-msg-required') || 'Tick this box to continue.';
    if (v.valueMissing) return el.getAttribute('data-msg-required') || 'This field is required.';
    if (v.typeMismatch) return el.getAttribute('data-msg-type') || (el.type === 'email' ? 'Enter a valid e-mail address.' : 'Enter a full address, for example https://www.example.com.');
    if (v.patternMismatch) return el.getAttribute('data-msg-pattern') || 'Check the format of this field.';
    if (v.rangeUnderflow || v.rangeOverflow) return el.getAttribute('data-msg-range') || 'Enter a value in the allowed range.';
    if (el.hasAttribute('data-pw-meter') && el.value !== '' && el.getAttribute('data-ok') === '0') return 'This password does not meet all the requirements listed below.';
    if (el.hasAttribute('data-match')) {
      var other = document.getElementById(el.getAttribute('data-match'));
      if (other && el.value !== other.value) return 'The two passwords do not match.';
    }
    if (el.hasAttribute('data-equals')) {
      var want = el.getAttribute('data-equals');
      if (el.value.trim() !== want) return el.getAttribute('data-msg-equals') || 'The text does not match.';
    }
    return '';
  }
  function fields(form) {
    return $$('input, select, textarea', form).filter(function (el) {
      return el.type !== 'hidden' && !el.disabled && el.offsetParent !== null && el.id;
    });
  }
  $$('form[data-guard]').forEach(function (form) {
    form.setAttribute('novalidate', '');
    fields(form).forEach(function (el) {
      var ev = el.type === 'checkbox' || el.tagName === 'SELECT' ? 'change' : 'blur';
      el.addEventListener(ev, function () { if (el.value !== '' || el.getAttribute('aria-invalid') === 'true' || el.type === 'checkbox') setError(el, message(el)); });
      el.addEventListener('input', function () { if (el.getAttribute('aria-invalid') === 'true') setError(el, message(el)); });
    });
    form.addEventListener('submit', function (e) {
      var btn = e.submitter || form.querySelector('[type=submit]');
      if (form.getAttribute('data-busy') === '1') { e.preventDefault(); return; }
      var skip = btn && btn.hasAttribute('formnovalidate');
      if (!skip) {
        var bad = null;
        fields(form).forEach(function (el) { var m = message(el); setError(el, m); if (m && !bad) bad = el; });
        if (bad) {
          e.preventDefault();
          var sum = form.querySelector('[data-error-summary]');
          if (sum) { sum.hidden = false; }
          bad.focus();
          return;
        }
      }
      form.setAttribute('data-busy', '1');
      if (btn) {
        btn.classList.add('is-loading');
        btn.setAttribute('aria-disabled', 'true');
        var busy = btn.getAttribute('data-busy-label');
        if (busy) { btn.setAttribute('data-label', btn.textContent); btn.setAttribute('aria-label', busy); }
      }
      $$('[type=submit]', form).forEach(function (b) { if (b !== btn) b.setAttribute('aria-disabled', 'true'); });
    });
  });
  // back / forward cache: a page restored after submitting must be usable again
  window.addEventListener('pageshow', function () {
    $$('form[data-busy="1"]').forEach(function (form) {
      form.removeAttribute('data-busy');
      $$('[type=submit]', form).forEach(function (b) { b.classList.remove('is-loading'); b.removeAttribute('aria-disabled'); b.removeAttribute('aria-label'); });
    });
  });

  /* ---- show an element while a checkbox is ticked ---- */
  $$('[data-reveal-when]').forEach(function (box) {
    var cb = document.getElementById(box.getAttribute('data-reveal-when'));
    if (!cb) return;
    var sync = function () {
      box.hidden = !cb.checked;
      $$('input', box).forEach(function (i) { i.disabled = !cb.checked; });
    };
    cb.addEventListener('change', sync);
    if (cb.type === 'radio') { $$('input[type=radio]').forEach(function (r) { if (r.name === cb.name) r.addEventListener('change', sync); }); }
    sync();
  });

  /* ---- installer: one request per stage, each row shows what the server reported ---- */
  var inst = document.querySelector('form[data-install]');
  if (inst && window.fetch && window.FormData) {
    var startBtn = inst.querySelector('[data-install-start]');
    var status = document.getElementById('install-status');
    var rows = $$('.stage[data-stage]');
    var running = false;
    var say = function (t) { if (status) status.textContent = t; };
    function setRow(row, state, msg, retrySafe) {
      row.classList.remove('is-running', 'is-done', 'is-failed');
      if (state) row.classList.add('is-' + state);
      var m = row.querySelector('.stage-msg'); if (m && msg !== undefined) m.textContent = msg;
      var s = row.querySelector('.stage-state'); if (s) s.textContent = { running: 'Running', done: 'Completed', failed: (retrySafe ? 'Failed · recoverable' : 'Failed') }[state] || 'Pending';
    }
    function post(stage) {
      var fd = new FormData();
      fd.append('_csrf', inst.querySelector('[name=_csrf]').value);
      fd.append('action', 'stage');
      fd.append('stage', stage);
      return fetch(inst.getAttribute('action') || location.href, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.json().catch(function () { return { ok: false, message: 'The server sent an unexpected answer (HTTP ' + r.status + '). The server error log has the details.' }; }); },
              function () { return { ok: false, message: 'The server could not be reached. Check your connection and retry.' }; });
    }
    function next(i) {
      if (i >= rows.length) {
        say('Installation complete. Opening the summary.');
        running = false;
        // the summary page is on this site: an address on another origin (or javascript:) is never followed
        var doneUrl = '';
        try { var du = new URL(String(inst.getAttribute('data-done-url') || '').trim() || '#', location.href); if (du.origin === location.origin) { doneUrl = encodeURI(du.href).replace(/%25([0-9A-F]{2})/gi, '%$1'); } } catch (e) {}
        if (doneUrl) { location.href = doneUrl; }
        return;
      }
      var row = rows[i];
      if (row.classList.contains('is-done')) { next(i + 1); return; }
      setRow(row, 'running');
      say(row.querySelector('.stage-name').textContent + '…');
      post(row.getAttribute('data-stage')).then(function (res) {
        if (res && res.ok) { setRow(row, 'done', res.message || ''); next(i + 1); return; }
        setRow(row, 'failed', (res && res.message) || 'This step failed.', !res || res.retry_safe !== false);
        var put = function (id, t) { var e = document.getElementById(id); if (e) e.textContent = t || ''; };
        put('fail-stage', row.querySelector('.stage-name').childNodes[0].textContent.trim());
        put('fail-cat', (res && (res.category_label || res.category)) || 'Unexpected error');
        put('fail-fix', (res && res.fix) || '');
        put('fail-safe', res && res.retry_safe === false ? 'Retrying will not help until the cause is fixed.' : 'Retrying is safe: finished steps and existing data are not repeated or replaced.');
        put('fail-manual', res && res.manual ? ' This needs an action from you (see above) before retrying.' : '');
        say('Installation stopped: ' + row.querySelector('.stage-name').textContent + ' failed. Fix the problem and retry.');
        running = false;
        startBtn.classList.remove('is-loading'); startBtn.removeAttribute('aria-disabled');
        startBtn.lastChild.textContent = 'Retry failed step';
        var help = document.getElementById('install-failed'); if (help) help.hidden = false;
      });
    }
    inst.addEventListener('submit', function (e) {
      e.preventDefault();
      if (running) return;
      running = true;
      var help = document.getElementById('install-failed'); if (help) help.hidden = true;
      startBtn.classList.add('is-loading'); startBtn.setAttribute('aria-disabled', 'true');
      rows.forEach(function (r) { if (r.classList.contains('is-failed')) setRow(r, '', ''); });
      next(0);
    });
    window.addEventListener('beforeunload', function (e) { if (running) { e.preventDefault(); e.returnValue = ''; } });
  }
})();
