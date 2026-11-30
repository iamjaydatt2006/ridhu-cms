/* Admin → Hosting & Server: copy buttons for the cron commands, busy state of buttons that run checks. */
(function () {
  'use strict';
  function copy(text, btn) {
    var done = function () {
      var old = btn.innerHTML;
      btn.textContent = 'Copied';
      setTimeout(function () { btn.innerHTML = old; }, 1500);
    };
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(done, function () { fallback(text); done(); });
    } else {
      fallback(text);
      done();
    }
  }
  function fallback(text) {
    var t = document.createElement('textarea');
    t.value = text;
    t.setAttribute('readonly', '');
    t.style.position = 'fixed';
    t.style.opacity = '0';
    document.body.appendChild(t);
    t.select();
    try { document.execCommand('copy'); } catch (e) { /* the text stays selectable in the page */ }
    document.body.removeChild(t);
  }
  document.querySelectorAll('[data-copy-text]').forEach(function (b) {
    b.addEventListener('click', function () { copy(b.getAttribute('data-copy-text'), b); });
  });
  document.querySelectorAll('button[data-busy-label]').forEach(function (b) {
    var f = b.form;
    if (!f) return;
    f.addEventListener('submit', function () {
      setTimeout(function () { b.disabled = true; b.textContent = b.getAttribute('data-busy-label') + '…'; }, 0);
    });
  });
})();
