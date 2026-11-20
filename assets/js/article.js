/* Article page tools (App\ArticleKit): relative times, text size, click-to-load embeds and "Listen to this story".
 * One deferred script, event delegation, no libraries. The reading progress bar lives in main.js. */
(function () {
  'use strict';
  var doc = document.documentElement;
  var body = document.querySelector('[data-article-body]');

  /* ---------------------------------------------------------------- relative times (same rules as the server) */
  function ago(ts) {
    var d = Math.floor(Date.now() / 1000) - ts;
    if (d < 60) { return 'Just now'; }
    if (d < 3600) { var m = Math.floor(d / 60); return m + (m === 1 ? ' minute ago' : ' minutes ago'); }
    var h = Math.floor(d / 3600); return h + (h === 1 ? ' hour ago' : ' hours ago');
  }
  function times() {
    var now = Math.floor(Date.now() / 1000);
    document.querySelectorAll('time.ak-rel[data-ts]').forEach(function (t) {
      var ts = parseInt(t.getAttribute('data-ts'), 10), txt = now - ts < 86400 ? ago(ts) : t.getAttribute('data-abs');
      if (txt && t.textContent !== txt) { t.textContent = txt; }
    });
  }
  times();
  setInterval(function () { if (!document.hidden) { times(); } }, 60000);

  /* ---------------------------------------------------------------- text size (story text only, remembered) */
  var STEPS = [0.9, 1, 1.1, 1.2, 1.3];
  function scale() { var s = parseFloat(getComputedStyle(doc).getPropertyValue('--ak-fs')); return isNaN(s) ? 1 : s; }
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-font]');
    if (!b) { return; }
    var dir = parseInt(b.getAttribute('data-font'), 10), cur = scale(), i = STEPS.indexOf(cur);
    if (i < 0) { i = 1; }
    var next = dir === 0 ? 1 : STEPS[Math.max(0, Math.min(STEPS.length - 1, i + dir))];
    doc.style.setProperty('--ak-fs', String(next));
    try { if (next === 1) { localStorage.removeItem('rt-font-scale'); } else { localStorage.setItem('rt-font-scale', String(next)); } } catch (x) {}
    var box = b.parentNode;
    box.querySelector('[data-font="-1"]').disabled = next <= STEPS[0];
    box.querySelector('[data-font="1"]').disabled = next >= STEPS[STEPS.length - 1];
  });

  /* ---------------------------------------------------------------- click-to-load embeds */
  var loadedScripts = {};
  document.addEventListener('click', function (e) {
    var f = e.target.closest('[data-facade]');
    if (f) {
      var box = f.closest('.ak-facade'), tpl = box && box.querySelector('template');
      if (!tpl) { return; }
      var frame = tpl.content.querySelector('iframe');
      if (!frame) { return; }
      var ifr = document.importNode(frame, true);
      box.innerHTML = '';
      box.appendChild(ifr);
      box.classList.add('is-loaded');
      ifr.focus();
      return;
    }
    var s = e.target.closest('[data-embed-script]');
    if (s) {
      var src = s.getAttribute('data-embed-script');
      s.remove();
      if (loadedScripts[src]) {                                   // the library is here: ask it to render the new post
        if (window.twttr && twttr.widgets) { twttr.widgets.load(); }
        if (window.instgrm && instgrm.Embeds) { instgrm.Embeds.process(); }
        return;
      }
      loadedScripts[src] = true;
      var sc = document.createElement('script');
      sc.async = true; sc.src = src;
      document.body.appendChild(sc);
    }
  });

  /* ---------------------------------------------------------------- Listen to this story (Web Speech API) */
  var player = document.querySelector('.ak-audio[data-speech]');
  var synth = window.speechSynthesis;
  if (!player) { return; }
  if (!body || !synth || typeof window.SpeechSynthesisUtterance !== 'function') { player.hidden = true; return; }   // no speech in this browser
  player.classList.remove('ak-wait');
  var listen = player.querySelector('.ak-listen'), ctl = player.querySelector('.ak-audio-ctl');
  var toggle = player.querySelector('[data-a="toggle"]'), stopB = player.querySelector('[data-a="stop"]');
  var status = player.querySelector('.ak-audio-s');
  var lang = (doc.getAttribute('lang') || 'en').toLowerCase();
  var st = { chunks: [], i: 0, playing: false, rate: 1, voice: null, gen: 0 };

  function pickVoice() {
    var vs = synth.getVoices() || [], base = lang.split('-')[0];
    st.voice = vs.filter(function (v) { return v.lang && v.lang.toLowerCase() === lang; })[0]
      || vs.filter(function (v) { return v.lang && v.lang.toLowerCase().split('-')[0] === base; })[0] || null;
  }
  pickVoice();
  if (typeof synth.addEventListener === 'function') { synth.addEventListener('voiceschanged', pickVoice); }

  /* the story text only: headings, paragraphs, list items and quotes of the body; no ads, cards, captions or embeds */
  function text() {
    var title = (document.querySelector('.art-head h1') || {}).textContent || '';
    var parts = [title.trim()];
    var clone = body.cloneNode(true);
    clone.querySelectorAll('.ad-slot, .ak-ra, .ak-channel, .ak-facade, figure, figcaption, script, style, template, button, [hidden], [aria-hidden="true"]').forEach(function (n) { n.remove(); });
    clone.querySelectorAll('h2, h3, h4, p, li, blockquote').forEach(function (n) {
      if (n.closest('li') && n.tagName !== 'LI') { return; }
      if (n.tagName === 'P' && n.closest('blockquote, li')) { return; }
      var t = n.textContent.replace(/\s+/g, ' ').trim();
      if (t) { parts.push(t); }
    });
    return parts.filter(Boolean);
  }
  /* short pieces: long utterances stop silently in some browsers */
  function chunk(parts) {
    var out = [];
    parts.forEach(function (p) {
      var sentences = p.match(/[^.!?।]+[.!?।]*\s*/g) || [p], buf = '';
      sentences.forEach(function (s) {
        if ((buf + s).length > 220 && buf) { out.push(buf.trim()); buf = ''; }
        if (s.length > 220) { s.match(/.{1,200}(\s|$)/g).forEach(function (x) { out.push(x.trim()); }); return; }
        buf += s;
      });
      if (buf.trim()) { out.push(buf.trim()); }
    });
    return out;
  }
  function say(t) { status.textContent = t; }
  function speakFrom(i) {
    st.gen++;
    var gen = st.gen;
    synth.cancel();
    st.i = i;
    if (i >= st.chunks.length) { finish(); return; }
    var u = new SpeechSynthesisUtterance(st.chunks[i]);
    u.rate = st.rate;
    u.lang = st.voice ? st.voice.lang : lang;
    if (st.voice) { try { u.voice = st.voice; } catch (x) { st.voice = null; } }   // an engine that rejects the voice: default voice
    u.onend = function () { if (gen === st.gen && st.playing) { speakFrom(i + 1); } };
    u.onerror = function (ev) { if (gen === st.gen && ev.error !== 'interrupted' && ev.error !== 'canceled') { say('The browser stopped reading (' + ev.error + ').'); setPlaying(false); } };
    synth.speak(u);
  }
  function setPlaying(on) {
    st.playing = on;
    toggle.lastChild.textContent = on ? 'Pause' : 'Resume';
    toggle.setAttribute('aria-label', on ? 'Pause' : 'Resume');
  }
  function start() {
    st.chunks = chunk(text());
    ctl.hidden = false;
    listen.setAttribute('aria-expanded', 'true');
    listen.hidden = true;
    setPlaying(true);
    say(st.voice ? 'Reading with the voice “' + st.voice.name + '”.' : 'Reading with the browser\'s default voice.');
    speakFrom(0);
    toggle.focus();
  }
  function finish() {
    st.gen++;
    synth.cancel();
    st.playing = false;
    ctl.hidden = true;
    listen.hidden = false;
    listen.setAttribute('aria-expanded', 'false');
    say('');
  }
  listen.addEventListener('click', start);
  toggle.addEventListener('click', function () {
    if (st.playing) { st.gen++; synth.cancel(); setPlaying(false); say('Paused.'); }   // cancel + restart is reliable on every browser
    else { setPlaying(true); say('Reading.'); speakFrom(st.i); }
  });
  stopB.addEventListener('click', function () { finish(); listen.focus(); });
  player.querySelectorAll('[data-rate]').forEach(function (b) {
    b.addEventListener('click', function () {
      st.rate = parseFloat(b.getAttribute('data-rate'));
      player.querySelectorAll('[data-rate]').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
      say('Speed ' + b.textContent + '.');
      if (st.playing) { speakFrom(st.i); }                       // the current piece again, at the new speed
    });
  });
  window.addEventListener('pagehide', function () { st.gen++; synth.cancel(); });
  synth.cancel();                                                 // nothing left over from another page
})();
