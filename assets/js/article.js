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
    fontState(next);
  });
  function fontState(cur) {
    document.querySelectorAll('.ak-font').forEach(function (box) {
      var dn = box.querySelector('[data-font="-1"]'), up = box.querySelector('[data-font="1"]'), rs = box.querySelector('[data-font="0"]');
      if (dn) { dn.disabled = cur <= STEPS[0]; }
      if (up) { up.disabled = cur >= STEPS[STEPS.length - 1]; }
      if (rs) { rs.disabled = cur === 1; }
      box.setAttribute('data-scale', Math.round(cur * 100) + '%');
    });
  }
  fontState(STEPS.indexOf(scale()) === -1 ? 1 : scale());

  /* ---------------------------------------------------------------- click-to-load embeds */
  var loadedScripts = {};
  var EMBED_SCRIPTS = ['https://platform.twitter.com/widgets.js', 'https://www.instagram.com/embed.js', 'https://www.tiktok.com/embed.js'];   // the same three the server allows (ArticleKit\View)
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
      // only the three platform scripts the server writes are ever loaded; the attribute is page content, not a script address
      var scriptUrl = EMBED_SCRIPTS.indexOf(src) >= 0 ? EMBED_SCRIPTS[EMBED_SCRIPTS.indexOf(src)] : '';
      if (!scriptUrl) { return; }
      loadedScripts[scriptUrl] = true;
      var sc = document.createElement('script');
      sc.async = true; sc.src = scriptUrl;
      document.body.appendChild(sc);
    }
  });

  /* ---------------------------------------------------------------- Listen to this story (Web Speech API)
   * The browser's own speech engine reads the headline and the story text, once, in order. One session per page:
   * every start, speed change or resume after an interruption cancels what is queued and speaks from the current
   * piece; a generation counter makes events of cancelled utterances harmless, so no piece is spoken twice. */
  if (window.__akSpeech) { return; }                               // the script was included twice: one player only
  window.__akSpeech = true;
  var player = document.querySelector('.ak-audio[data-speech]');
  var synth = window.speechSynthesis;
  if (!player) { return; }
  if (!body) { player.hidden = true; return; }
  if (!synth || typeof window.SpeechSynthesisUtterance !== 'function') {        // no speech engine: say so where the button was
    player.classList.remove('ak-wait');
    player.querySelector('.ak-listen').hidden = true;
    player.querySelector('.ak-unsup').hidden = false;
    return;
  }
  player.classList.remove('ak-wait');
  var listen = player.querySelector('.ak-listen'), ctl = player.querySelector('.ak-audio-ctl');
  var toggle = player.querySelector('[data-a="toggle"]'), stopB = player.querySelector('[data-a="stop"]');
  var statusEl = player.querySelector('.ak-audio-s'), note = player.querySelector('.ak-note');
  var bar = player.querySelector('.ak-prog > span');
  var voiceBox = player.querySelector('.ak-voice'), voiceSel = player.querySelector('.ak-voice-s');
  var listenT = player.querySelector('.ak-listen-t');
  var pageLang = (doc.getAttribute('lang') || 'en').toLowerCase().replace('_', '-');
  var want = pageLang.split('-')[0] === 'hi' ? 'hi-in' : (pageLang.split('-')[0] === 'en' ? 'en-in' : pageLang);
  var ANDROID = /Android/i.test(navigator.userAgent);
  var st = { chunks: [], i: 0, offset: 0, playing: false, paused: false, rate: 1, voice: null, gen: 0, timer: 0, retried: false, watch: 0, lastEvt: 0, rateChanged: false };
  var RATES = [0.75, 1, 1.25, 1.5, 2];
  try { var r0 = parseFloat(localStorage.getItem('rt-speech-rate')); if (RATES.indexOf(r0) !== -1) { st.rate = r0; } } catch (x) {}
  var savedVoice = ''; try { savedVoice = localStorage.getItem('rt-speech-voice') || ''; } catch (x) {}

  /* ---- voice: Indian English (or Hindi on Hindi pages) when installed, else the best voice of the language, else the
     browser default. Novelty and formant voices (eSpeak variants, "Bad News" …) rank last. */
  var NOVELTY = /espeak|mbrola|\+|zarvox|whisper|bad news|good news|bells|boing|bubbles|cellos|jester|organ|superstar|trinoids|wobble|albert|bahh|deranged|hysterical|fred|junior|ralph|kathy/i;
  function norm(l) { return String(l || '').toLowerCase().replace('_', '-'); }
  function score(v) {
    var l = norm(v.lang), base = want.split('-')[0], s = 0;
    if (l === want) { s += 100; } else if (l.split('-')[0] === base) { s += ({ 'en-gb': 40, 'en-us': 30 })[l] || 20; } else { return -1; }
    if (/natural|neural|online|enhanced|premium/i.test(v.name)) { s += 15; }
    if (/google|microsoft|apple|samsung/i.test(v.name)) { s += 6; }
    if (v.localService) { s += 3; }
    if (v["default"]) { s += 2; }
    if (NOVELTY.test(v.name)) { s -= 60; }
    return s;
  }
  function voices() { return synth.getVoices() || []; }
  function vkey(v) { return v ? (v.voiceURI || v.name + '|' + v.lang) : ''; }   // some engines leave voiceURI empty
  function pickVoice() {
    var list = voices(), best = null, bs = -1;
    var own = savedVoice && list.filter(function (v) { return vkey(v) === savedVoice; })[0];
    if (own) { st.voice = own; return; }
    list.forEach(function (v) { var s = score(v); if (s > bs) { bs = s; best = v; } });
    st.voice = bs >= 0 ? best : null;
  }
  /* the voice list: the page's language first (best first), then every other installed voice; shown once there is a choice */
  function fillVoices() {
    var list = voices().slice(), base = want.split('-')[0];
    if (list.length < 2) { voiceBox.hidden = true; return; }
    list.sort(function (a, b) {
      var la = norm(a.lang).split('-')[0] === base ? 0 : 1, lb = norm(b.lang).split('-')[0] === base ? 0 : 1;
      return la - lb || score(b) - score(a) || a.name.localeCompare(b.name);
    });
    var cur = vkey(st.voice);
    voiceSel.innerHTML = '';
    var g1 = document.createElement('optgroup'), g2 = document.createElement('optgroup');
    g1.label = 'Recommended'; g2.label = 'Other installed voices';
    list.forEach(function (v) {
      var o = document.createElement('option');
      o.value = vkey(v);
      o.textContent = v.name.replace(/\s*\+.*$/, '') + ' (' + v.lang + ')' + (v.localService === false ? ' · online' : '');
      if (vkey(v) === cur) { o.selected = true; }
      (norm(v.lang).split('-')[0] === base ? g1 : g2).appendChild(o);
    });
    if (g1.children.length) { voiceSel.appendChild(g1); }
    if (g2.children.length) { voiceSel.appendChild(g2); }
    voiceBox.hidden = false;
  }
  pickVoice();
  if (typeof synth.addEventListener === 'function') {
    synth.addEventListener('voiceschanged', function () { var keep = st.voice; pickVoice(); if (st.playing || st.paused) { st.voice = keep || st.voice; } if (!ctl.hidden) { fillVoices(); } });
  }
  function voicesReady() {
    return new Promise(function (res) {
      if ((synth.getVoices() || []).length) { pickVoice(); res(); return; }
      var done = false, fin = function () { if (!done) { done = true; pickVoice(); res(); } };
      if (typeof synth.addEventListener === 'function') { synth.addEventListener('voiceschanged', fin, { once: true }); }
      setTimeout(fin, 900);                                         // no voice list (or it never arrives): the default voice
    });
  }

  /* ---- the story text: headline once, then the visible blocks of the story body in order. Excluded: ads, Read Also
     cards, channel box, embeds, figures and captions, tables, scripts, buttons and anything hidden. A block that holds
     other blocks (a list item with a paragraph, a quote with paragraphs) gives only its own text, so nothing is read twice. */
  var SKIP = '.ad-slot, .ak-ra, .ak-channel, .ak-facade, figure, figcaption, table, script, style, template, noscript, button, form, iframe, svg, [hidden], [aria-hidden="true"]';
  var BLOCK = 'h2, h3, h4, h5, h6, p, li, blockquote, dt, dd, pre';
  var ABBR = [[/\bDr\.(?=\s+\p{Lu})/gu, 'Doctor'], [/\bProf\.(?=\s)/g, 'Professor'], [/\bMr\.(?=\s)/g, 'Mister'], [/\bMrs\.(?=\s)/g, 'Missus'], [/\bMs\.(?=\s)/g, 'Miz'],
    [/\bSt\.(?=\s+\p{Lu})/gu, 'Saint'], [/\bGovt\.?(?=\s|$)/g, 'government'], [/\bapprox\.(?=\s)/g, 'approximately'], [/\bvs\.?(?=\s)/gi, 'versus'],
    [/\bi\.e\.(?=\s|,)/g, 'that is'], [/\be\.g\.(?=\s|,)/g, 'for example'], [/\betc\.(?=\s|$)/g, 'et cetera'], [/\bNo\.\s?(?=\d)/g, 'number '],
    [/(\d)\s?km\b/g, '$1 kilometres'], [/(\d)\s?kg\b/g, '$1 kilograms'], [/(\d)\s?hrs?\b/g, '$1 hours'], [/(\d)\s?mins?\b/g, '$1 minutes'], [/\s&\s/g, ' and ']];
  function clean(t) {
    t = String(t || '');
    ABBR.forEach(function (a) { t = t.replace(a[0], a[1]); });
    return t.replace(/\u00a0/g, ' ').replace(/https?:\/\/\S+/g, '').replace(/\[[a-z-]+[^\]]*\]/g, '')
      .replace(/(?:₹|\bRs\.?|\bINR)\s?(\d[\d,.]*)(\s*(?:lakh crore|lakh|crore|thousand|million|billion|trillion)\b)?/gi, function (m, n, unit) { return n + (unit || '') + ' rupees'; }).replace(/\s+([,.;:!?।])/g, '$1').replace(/\s+/g, ' ').trim();
  }
  function ownText(n) {
    var c = n.cloneNode(true);
    c.querySelectorAll(BLOCK + ', ' + SKIP).forEach(function (x) { x.remove(); });
    return c.textContent;
  }
  function paragraphs() {
    var seen = {}, out = [];
    function add(t, heading) {
      t = clean(t);
      if (t.length < 2) { return; }
      var key = t.toLowerCase().replace(/[^\p{L}\p{N}]+/gu, '');
      if (!key || seen[key]) { return; }                           // the same paragraph (or the headline again): once
      seen[key] = true;
      if (!/[.!?।:;]$/.test(t)) { t += '.'; }                     // headings and list items end with a natural pause
      out.push({ text: t, heading: !!heading });
    }
    var h1 = document.querySelector('.art-head h1'), lede = document.querySelector('.art-head .lede');
    if (h1) { add(h1.textContent, true); }
    if (lede) { add(lede.textContent, false); }                   // the summary under the headline
    body.querySelectorAll(BLOCK).forEach(function (n) {
      if (n.closest(SKIP)) { return; }
      var cs = getComputedStyle(n);
      if (cs.display === 'none' || cs.visibility === 'hidden') { return; }
      var nested = n.querySelector(BLOCK);
      add(nested ? ownText(n) : n.textContent, /^H\d$/.test(n.tagName));
    });
    return out;
  }
  /* ---- pieces: whole sentences joined up to a comfortable length (fewer pauses); a sentence that is too long is cut at
     a comma or a space. Remote voices get shorter pieces (some browsers stop them after about 15 seconds). */
  function sentences(t) {
    if (window.Intl && Intl.Segmenter) {
      try { return Array.from(new Intl.Segmenter(want, { granularity: 'sentence' }).segment(t), function (s) { return s.segment; }); } catch (x) {}
    }
    return t.match(/[^.!?।]+(?:[.!?।]+["'”’)]*\s*|$)/g) || [t];
  }
  function pieces(paras) {
    var max = st.voice && st.voice.localService === false ? 180 : 260, out = [], seenS = {};
    paras.forEach(function (p, pi) {
      var buf = '';
      var push = function (x) { x = x.trim(); if (x) { out.push({ text: x, para: pi, end: false }); } };
      sentences(p.text).forEach(function (s) {
        var k = s.toLowerCase().replace(/[^\p{L}\p{N}]+/gu, '');
        if (k.length > 40) { if (seenS[k]) { return; } seenS[k] = true; }   // a long sentence repeated word for word: once
        while (s.length > max) {                                   // cut at the last comma, else the last space
          var cut = s.lastIndexOf(', ', max); if (cut < max * 0.4) { cut = s.lastIndexOf(' ', max); } if (cut < 1) { cut = max; }
          if (buf) { push(buf); buf = ''; }
          push(s.slice(0, cut + 1)); s = s.slice(cut + 1);
        }
        if ((buf + s).length > max && buf) { push(buf); buf = ''; }
        buf += s;
      });
      push(buf);
      if (out.length) { out[out.length - 1].end = true; }
    });
    return out;
  }

  /* ---- playback */
  function say(t) { if (statusEl.textContent !== t) { statusEl.textContent = t; } }
  function progress() {
    if (bar) { bar.style.transform = 'scaleX(' + (st.chunks.length ? Math.min(1, st.i / st.chunks.length) : 0) + ')'; }
  }
  function label() {
    if (player.classList.contains('is-loading')) { return 'Starting…'; }
    var n = st.chunks.length ? ' · part ' + Math.min(st.i + 1, st.chunks.length) + ' of ' + st.chunks.length : '';
    return (st.playing ? 'Reading' : 'Paused') + n;
  }
  function ui() {
    player.classList.toggle('is-playing', st.playing);
    player.classList.toggle('is-paused', !st.playing && !ctl.hidden);
    toggle.querySelector('.ak-play-t').textContent = st.playing ? 'Pause' : 'Resume';
    toggle.setAttribute('aria-label', st.playing ? 'Pause reading' : 'Resume reading');
    progress();
  }
  function clearTimers() { clearTimeout(st.timer); clearTimeout(st.watch); }
  function speak(i, from) {
    clearTimers();
    st.gen++;
    var gen = st.gen;
    synth.cancel();                                                // nothing else is queued: one utterance at a time
    st.paused = false;
    st.i = i;
    st.offset = from || 0;
    if (i >= st.chunks.length) { finish(true); return; }
    var c = st.chunks[i], txt = c.text.slice(st.offset);
    var u = new SpeechSynthesisUtterance(txt);
    u.rate = st.rate;
    u.pitch = 1;
    u.lang = st.voice ? st.voice.lang : want;
    if (st.voice) { try { u.voice = st.voice; } catch (x) { st.voice = null; } }
    u.onstart = function () { if (gen === st.gen) { st.lastEvt = Date.now(); player.classList.remove('is-loading'); say(label()); } };
    u.onpause = function () { if (gen === st.gen) { st.lastEvt = Date.now(); } };
    u.onresume = function () { if (gen === st.gen) { st.lastEvt = Date.now(); } };
    u.onboundary = function (ev) {
      if (gen !== st.gen) { return; }
      st.lastEvt = Date.now();
      if (ev.name === 'word' || ev.name === undefined) { st.offset = (from || 0) + (ev.charIndex || 0); }
    };
    u.onend = function () {
      if (gen !== st.gen || !st.playing) { return; }               // a cancelled piece: its end changes nothing
      st.lastEvt = Date.now();
      st.i = i + 1;                                                // done: a pause in the gap resumes with the next piece
      st.offset = 0;
      progress();
      st.timer = setTimeout(function () { if (gen === st.gen && st.playing) { speak(st.i, 0); } }, c.end ? 320 : 40);  // a breath between paragraphs
    };
    u.onerror = function (ev) {
      if (gen !== st.gen) { return; }                              // a piece this player cancelled itself
      if (ev.error === 'interrupted' || ev.error === 'canceled') {
        if (st.playing) { st.playing = false; st.paused = false; ui(); say('Reading was interrupted. Press Resume to continue.'); }   // cancelled from outside
        return;
      }
      if (!st.retried && st.voice && /voice|synthesis|language|audio/.test(ev.error || '')) {
        st.retried = true; st.voice = null;                         // the chosen voice failed: try the default voice once
        speak(i, st.offset);
        return;
      }
      st.playing = false; ui();
      player.classList.remove('is-loading');
      say(!voices().length ? 'No speech voice is installed on this device, so the story cannot be read aloud here.'
        : ev.error === 'not-allowed' ? 'The browser blocked speech. Press Resume to try again.' : 'The browser stopped reading (' + (ev.error || 'unknown error') + ').');
    };
    synth.speak(u);
    say(label()); progress();
  }
  var starting = false;
  function start() {
    if (starting || !ctl.hidden) { return; }                      // a second click while starting or reading: nothing new
    starting = true;
    if (voices().length) { pickVoice(); begin(); return; }        // iOS: speech must start inside the tap itself
    player.classList.add('is-loading');
    listen.setAttribute('aria-busy', 'true');
    listenT.textContent = 'Preparing…';
    voicesReady().then(begin);
  }
  function begin() {
    (function () {
      starting = false;
      listen.removeAttribute('aria-busy');
      listenT.textContent = 'Listen to this story';
      st.chunks = pieces(paragraphs());
      if (!st.chunks.length) { say('There is no story text to read.'); return; }
      st.retried = false;
      ctl.hidden = false;
      listen.hidden = true;
      listen.setAttribute('aria-expanded', 'true');
      st.playing = true;
      if (note) { note.textContent = (st.voice ? 'Voice: ' + st.voice.name.replace(/\s*\+.*$/, '') + ' (' + st.voice.lang + '). ' : 'The default voice of your device. ') + 'Read by a voice installed on your device, not a recorded narration.'; }
      fillVoices();
      if (note && !voiceBox.hidden) { note.textContent = 'Read by a voice installed on your device, not a recorded narration.'; }   // the list names the voice
      player.classList.add('is-loading');                          // until the engine starts speaking
      ui();
      speak(0, 0);
      toggle.focus();
    })();
  }
  function pause() {
    st.playing = false;
    clearTimers();
    if (!ANDROID && synth.speaking && !synth.paused) {
      st.paused = true;                                            // exact position kept by the engine
      synth.pause();
    } else {
      st.gen++; synth.cancel(); st.paused = false;                 // Android ignores pause(): stop and resume from the last word
    }
    ui(); say(label());
  }
  function resume() {
    st.playing = true; ui();
    if (st.paused && !st.rateChanged) {
      var gen = st.gen, t0 = Date.now();
      st.paused = false;
      synth.resume();
      // some engines never wake up from a long pause: if nothing happens, speak again from the last word
      st.watch = setTimeout(function () {
        if (gen === st.gen && st.playing && st.lastEvt < t0 && (!synth.speaking || synth.paused)) { speak(st.i, wordStart()); }
      }, 1500);
      say(label());
      return;
    }
    st.rateChanged = false;
    speak(st.i, wordStart());
  }
  function wordStart() {                                         // back to the start of the word that was being read
    var t = st.chunks[st.i] ? st.chunks[st.i].text : '', o = Math.min(st.offset, t.length);
    while (o > 0 && /\S/.test(t.charAt(o - 1))) { o--; }
    return o;
  }
  function finish(done) {
    clearTimers();
    st.gen++;
    synth.cancel();
    st.playing = false; st.paused = false; st.i = 0; st.offset = 0;
    ctl.hidden = true;
    listen.hidden = false;
    listen.setAttribute('aria-expanded', 'false');
    player.classList.remove('is-playing', 'is-paused', 'is-loading');
    progress();
    say(done ? 'Finished reading.' : '');
    if (done) { setTimeout(function () { if (ctl.hidden) { say(''); } }, 4000); }
  }
  listen.addEventListener('click', start);
  toggle.addEventListener('click', function () { if (st.playing) { pause(); } else { resume(); } });
  stopB.addEventListener('click', function () { finish(false); say('Stopped.'); listen.focus(); });
  player.querySelectorAll('[data-rate]').forEach(function (b) {
    b.addEventListener('click', function () {
      var r = parseFloat(b.getAttribute('data-rate'));
      if (r === st.rate) { return; }
      st.rate = r;
      try { localStorage.setItem('rt-speech-rate', String(r)); } catch (x) {}
      player.querySelectorAll('[data-rate]').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
      if (st.playing) { speak(st.i, wordStart()); }               // the rest of the current piece at the new speed
      else if (st.paused) { st.rateChanged = true; }              // applied when reading resumes
    });
  });
  player.querySelectorAll('[data-rate]').forEach(function (x) { x.setAttribute('aria-pressed', parseFloat(x.getAttribute('data-rate')) === st.rate ? 'true' : 'false'); });
  voiceSel.addEventListener('change', function () {
    var v = voices().filter(function (x) { return vkey(x) === voiceSel.value; })[0];
    if (!v) { return; }
    st.voice = v; st.retried = false; savedVoice = vkey(v);
    try { localStorage.setItem('rt-speech-voice', savedVoice); } catch (x) {}
    if (st.playing) { speak(st.i, wordStart()); } else if (st.paused) { st.rateChanged = true; }
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !ctl.hidden && player.contains(document.activeElement)) { finish(false); say('Stopped.'); listen.focus(); } });
  window.addEventListener('pagehide', function () { finish(false); });
  window.addEventListener('pageshow', function (e) { if (e.persisted) { finish(false); } });   // back from the cache: start fresh
  synth.cancel();                                                 // nothing left over from another page
})();
