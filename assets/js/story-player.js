/* Opens a web story in the official amp-story-player inside a dialog.
 * Cards stay normal links to the story's own AMP page; this only upgrades a plain click. The player
 * script comes from cdn.ampproject.org the first time it is needed. If it cannot load, the link works as usual. */
(function () {
  'use strict';
  var cards = document.querySelectorAll('a[data-story]');
  if (!cards.length || typeof HTMLDialogElement === 'undefined') { return; }
  var dlg, host, player, trigger, loading;

  function loadPlayerScript() {
    if (window.AmpStoryPlayer) { return Promise.resolve(); }
    if (loading) { return loading; }
    loading = new Promise(function (resolve, reject) {
      var css = document.createElement('link'); css.rel = 'stylesheet'; css.href = 'https://cdn.ampproject.org/amp-story-player-v0.css'; document.head.appendChild(css);
      var s = document.createElement('script'); s.async = true; s.src = 'https://cdn.ampproject.org/amp-story-player-v0.js';
      var t = setTimeout(function () { reject(new Error('timeout')); }, 8000);
      s.onload = function () { clearTimeout(t); resolve(); }; s.onerror = function () { clearTimeout(t); reject(new Error('load')); };
      document.head.appendChild(s);
    });
    return loading;
  }
  function build() {
    if (dlg) { return; }
    dlg = document.createElement('dialog');
    dlg.className = 'sp-dlg'; dlg.setAttribute('aria-label', 'Web story');
    dlg.innerHTML = '<button type="button" class="sp-x" aria-label="Close the story"><svg class="icon" viewBox="0 0 384 512" aria-hidden="true" focusable="false"><path fill="currentColor" d="M342.6 150.6c12.5-12.5 12.5-32.8 0-45.3s-32.8-12.5-45.3 0L192 210.7 86.6 105.4c-12.5-12.5-32.8-12.5-45.3 0s-12.5 32.8 0 45.3L146.7 256 41.4 361.4c-12.5 12.5-12.5 32.8 0 45.3s32.8 12.5 45.3 0L192 301.3l105.4 105.4c12.5 12.5 32.8 12.5 45.3 0s12.5-32.8 0-45.3L237.3 256 342.6 150.6z"/></svg></button><div class="sp-host"></div><a class="sp-open" target="_blank" rel="noopener">Open the story page</a>';
    host = dlg.querySelector('.sp-host');
    dlg.querySelector('.sp-x').addEventListener('click', close);
    dlg.addEventListener('cancel', function (e) { e.preventDefault(); close(); });
    dlg.addEventListener('click', function (e) { if (e.target === dlg) { close(); } });
    document.body.appendChild(dlg);
  }
  function close() {
    if (!dlg || !dlg.open) { return; }
    dlg.close(); host.innerHTML = ''; player = null; document.documentElement.classList.remove('sp-lock');
    if (trigger && document.contains(trigger)) { trigger.focus(); }
  }
  function open(card) {
    build(); trigger = card;
    var urls = Array.prototype.map.call(cards, function (c) { return c.dataset.story; }).filter(function (u, i, a) { return a.indexOf(u) === i; });
    loadPlayerScript().then(function () {
      var el = document.createElement('amp-story-player');
      urls.forEach(function (u) { var a = document.createElement('a'); a.href = u; a.textContent = u; el.appendChild(a); });
      host.innerHTML = ''; host.appendChild(el);
      dlg.querySelector('.sp-open').href = card.dataset.story;
      document.documentElement.classList.add('sp-lock');
      dlg.showModal();
      player = new window.AmpStoryPlayer(window, el);
      player.load();
      player.show(card.dataset.story);
      dlg.querySelector('.sp-x').focus();
    }).catch(function () { location.href = card.dataset.story; });   // no player: open the story page itself
  }
  document.addEventListener('click', function (e) {
    var card = e.target.closest && e.target.closest('a[data-story]');
    if (!card || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) { return; }
    e.preventDefault(); open(card);
  });
})();
