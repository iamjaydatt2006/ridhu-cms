/* Ridhu CMS: rich-text editor — Jodit (visual) + CodeMirror 6 (HTML source), one component for every
 * <textarea data-richtext> (article text, live updates, pages). Loaded by includes/foot.php when $adminRichText is set,
 * after assets/vendor/jodit/jodit.min.js and assets/vendor/codemirror6/ridhu-codemirror.min.js.
 *
 * One canonical HTML per field: the editor of the active mode holds the latest text, getHtml() reads it from there,
 * and the textarea (what the form submits) is updated on every change and again on submit. Switching modes moves the
 * text explicitly (never on every keystroke, never in a loop):
 *   visual → source  the visual HTML, formatted for reading — or, when nothing was edited in the visual editor since the
 *                    last switch, the source exactly as it was left (no whitespace churn);
 *   source → visual  structure checked, script / event handler / javascript: links / untrusted frames removed (they
 *                    must never run inside the admin), then loaded; anything else the visual editor would drop is
 *                    reported first and the switch is only made when the writer agrees.
 * The server sanitises every save (App\Html::forStorage); nothing here replaces that.
 *
 * Contract used by collab.js (autosave), article-kit.js, article-edit.php:
 *   ta.ridhuGetHtml()  ta.ridhuSetHtml(html)  ta.ridhuInsertHtml(html)  ta.ridhuMode()  ta.ridhuEditable()
 *   ta.ridhuReady      events on the textarea: richtext-ready, richtext-change, richtext-blur, richtext-count {words, characters}
 */
(function () {
  'use strict';
  var J = window.Jodit, CMX = window.RidhuCodeMirror, CFG = window.RIDHU_EDITOR || {};
  if ((!J && !CMX) || !window.DOMPurify) return;                 // the vendor files did not load: the plain textarea stays usable
  var CSRF = CFG.csrf || ((document.querySelector('meta[name="admin-csrf"]') || {}).content || '');

  /* ------------------------------------------------------------------ the site's HTML rules (the server's lists) */
  var ALLOWED_TAGS = {}, ALLOWED_ATTR = {};
  (CFG.elements || []).concat(CFG.media || []).forEach(function (t) { ALLOWED_TAGS[t] = 1; });
  (CFG.attributes || []).forEach(function (a) { ALLOWED_ATTR[a] = 1; });
  ALLOWED_TAGS.oembed = 1; ALLOWED_TAGS.iframe = 1; ALLOWED_TAGS.h1 = 1;   // iframe: trusted hosts only; h1 becomes h2
  ['video.src', 'video.poster', 'video.controls', 'video.preload', 'video.width', 'video.height', 'video.loop', 'video.muted', 'video.playsinline', 'video.autoplay',
    'audio.src', 'audio.controls', 'audio.preload', 'audio.loop', 'audio.muted', 'source.src', 'source.srcset', 'source.type', 'source.media', 'source.sizes',
    'track.src', 'track.kind', 'track.srclang', 'track.label', 'track.default', 'oembed.url',
    'iframe.src', 'iframe.width', 'iframe.height', 'iframe.title', 'iframe.allow', 'iframe.allowfullscreen', 'iframe.frameborder', 'iframe.loading'].forEach(function (a) { ALLOWED_ATTR[a] = 1; });
  var FRAME_HOSTS = CFG.frames || [];
  function trustedFrame(src) {
    var m = String(src || '').match(/^(?:https?:)?\/\/([^\/?#:]+)/i); if (!m) return false;
    var h = m[1].toLowerCase();
    return FRAME_HOSTS.some(function (a) { return h === a || h.slice(-(a.length + 1)) === '.' + a; });
  }
  function unsafeUrl(v) { return /^\s*(javascript|vbscript|data):/i.test(String(v || '').replace(/[\u0000-\u0020]+/g, '')) && !/^\s*data:image\/(png|jpe?g|gif|webp);/i.test(v); }

  /* Tags and attributes, as "tag" / "tag[attr]" keys with counts: what a round trip through the visual editor lost.
     raw: count the tags as written in the text, not as the browser parsed them, so markup the HTML parser itself
     drops (a <td> outside a table, a stray </div>) is reported too. Attributes are counted on the parsed document. */
  var ALIAS = { b: 'strong', i: 'em', strike: 's' };
  /* The HTML comments of a text, found by scanning (no pattern replacement that could leave a new "<!--" behind once one
     is cut out): the text without them, and what they said. An unterminated comment stays in the text, as written. */
  function scanComments(text) {
    var src = String(text || ''), kept = '', found = [], at = 0, open, close;
    for (;;) {
      open = src.indexOf('<!--', at);
      if (open < 0) break;
      close = src.indexOf('-->', open + 4);
      if (close < 0) break;
      kept += src.slice(at, open); found.push(src.slice(open + 4, close)); at = close + 3;
    }
    return { text: kept + src.slice(at), comments: found };
  }
  function rawTags(html) {
    var out = {}, m, re = /<([a-zA-Z][a-zA-Z0-9-]*)(?=[\s/>])/g;
    var text = scanComments(html).text.replace(/<(script|style|textarea|title)\b[^>]*>[\s\S]*?<\/\1\s*>/gi, '<$1>');
    while ((m = re.exec(text))) { var t = m[1].toLowerCase(); t = ALIAS[t] || t; out[t] = (out[t] || 0) + 1; }
    return out;
  }

  /* ------------------------------------------------------------------ HTML in the admin goes through DOMPurify
     Every HTML string this editor parses (the writer's source, a pasted embed, a dialog's result) is cleaned by DOMPurify
     (assets/vendor/dompurify) before it becomes elements: no script, event handler, javascript: address or srcdoc survives.
     Two uses: "strict" (what is loaded into the visual editor: untrusted frames go too) and "inspect" (to report what the
     visual editor or the server would change: nothing is dropped except what DOMPurify always drops, and that is reported). */
  var EXTRA_TAGS = Object.keys(ALLOWED_TAGS).concat(['iframe', 'oembed']);
  var EXTRA_ATTRS = Object.keys(ALLOWED_ATTR).map(function (k) { return k.slice(k.lastIndexOf('.') + 1); })
    .concat(['target', 'rel', 'contenteditable', 'spellcheck', 'allowfullscreen', 'frameborder', 'allow', 'loading', 'url', 'srcset', 'sizes', 'media', 'playsinline']);
  function clean(html, strict, asFragment) {
    var frag = DOMPurify.sanitize(String(html == null ? '' : html), {
      ADD_TAGS: EXTRA_TAGS, ADD_ATTR: EXTRA_ATTRS,
      FORBID_TAGS: strict ? ['script', 'object', 'embed', 'applet', 'base', 'meta', 'link', 'form', 'frame', 'frameset'] : [],
      FORBID_ATTR: ['srcdoc', 'formaction'],
      SANITIZE_DOM: false,                                        // an id or name such as "title" is the writer's, not an attack on this page
      FORCE_BODY: true,                                           // a leading <style> or whitespace stays where it was written
      RETURN_DOM_FRAGMENT: true
    });
    if (strict) frag.querySelectorAll('iframe').forEach(function (f) { if (!trustedFrame(f.getAttribute('src'))) f.remove(); });
    if (asFragment) return frag;
    var box = document.createElement('div'); box.appendChild(frag);   // already clean: serialising it runs nothing
    return box.innerHTML;
  }
  /* the cleaned HTML as a fragment (inert: nothing in it loads or runs) and what DOMPurify took out */
  function inspect(html) {
    var frag = clean(html, false, true), gone = (DOMPurify.removed || []).slice();
    return { frag: frag, removed: gone };
  }
  /* Before HTML goes into the visual editor (a live DOM inside the admin): nothing in it may run. (Also window.RidhuEditor.inert.) */
  function inert(html) { return clean(html, true, false); }
  function inventory(html, raw) {
    var frag = inspect(html).frag, out = raw ? rawTags(html) : {};
    var alias = ALIAS;
    frag.querySelectorAll('*').forEach(function (n) {
      var t = n.tagName.toLowerCase(); t = alias[t] || t;
      if (!raw) out[t] = (out[t] || 0) + 1;
      Array.prototype.forEach.call(n.attributes, function (a) {
        if (/^(target|rel|contenteditable|spellcheck|data-jodit.*)$/.test(a.name)) return;
        var k = t + '[' + a.name.toLowerCase() + ']';
        out[k] = (out[k] || 0) + 1;
      });
    });
    return out;
  }
  function lost(before, after) {
    var a = inventory(before, true), b = inventory(after), miss = [];
    Object.keys(a).forEach(function (k) {
      if ((b[k] || 0) >= a[k]) return;
      if (/^(br|p|span)$/.test(k)) return;                          // normalised, not lost
      miss.push(k);
    });
    return miss;
  }
  /* What the server's allow-list will remove when the story is saved. */
  function serverIssues(html) {
    var res = inspect(html), out = {};
    function attrIssue(t, an, value) {
      if (/^on/.test(an)) { out[an + ' (event handler)'] = 1; return; }
      if ((an === 'href' || an === 'src' || an === 'poster' || an === 'url') && unsafeUrl(value)) { out[an + '="' + String(value).slice(0, 16) + '…"'] = 1; return; }
      if (t === 'iframe' && an === 'src' && !trustedFrame(value)) { out['<iframe> from ' + (String(value).replace(/^https?:\/\//, '').split('/')[0] || 'unknown host')] = 1; return; }
      if (!ALLOWED_ATTR['*.' + an] && !ALLOWED_ATTR[t + '.' + an] && !/^(data-|aria-)/.test(an)) out[t + ' ' + an + '=""'] = 1;
    }
    res.removed.forEach(function (r) {                              // dropped by DOMPurify: scripts, handlers, javascript: addresses, srcdoc ...
      if (r.element) { var rt = String(r.element.nodeName || '').toLowerCase(); if (rt && rt.charAt(0) !== '#' && !ALLOWED_TAGS[rt]) out['<' + rt + '>'] = 1; return; }
      if (r.attribute && r.from) attrIssue(String(r.from.nodeName || '').toLowerCase(), String(r.attribute.name).toLowerCase(), r.attribute.value);
    });
    res.frag.querySelectorAll('*').forEach(function (n) {
      var t = n.tagName.toLowerCase();
      if (!ALLOWED_TAGS[t]) { out['<' + t + '>'] = 1; return; }
      Array.prototype.forEach.call(n.attributes, function (a) { attrIssue(t, a.name.toLowerCase(), a.value); });
    });
    return Object.keys(out);
  }
  function beautify(html) {
    if (typeof window.html_beautify !== 'function') return html;
    return window.html_beautify(html, { indent_size: 2, wrap_line_length: 0, preserve_newlines: true, max_preserve_newlines: 1, end_with_newline: false,
      inline: ['a', 'abbr', 'b', 'bdi', 'bdo', 'big', 'br', 'cite', 'code', 'data', 'del', 'dfn', 'em', 'i', 'img', 'ins', 'kbd', 'mark', 'q', 'rp', 'rt', 'ruby', 's', 'samp', 'small', 'span', 'strong', 'sub', 'sup', 'time', 'u', 'var', 'wbr'],
      content_unformatted: ['pre', 'textarea', 'script', 'style'], indent_scripts: 'keep' });
  }
  /* Formatting may change only the whitespace that does not show: the same elements, attributes, text and comments, and
     the same spaces between words and inline elements. Compared on the parsed HTML (<template> is inert). */
  // inline as the site shows them (typography.css: video, audio and iframe are blocks, an <oembed> becomes a figure)
  var INLINE = /^(a|abbr|b|bdi|bdo|big|br|cite|code|data|del|dfn|em|i|img|ins|kbd|mark|q|rp|rt|ruby|s|samp|small|span|strong|sub|sup|time|u|var|wbr|label|input|select|button|textarea|picture)$/i;
  function htmlSignature(markup) {
    var tpl = { content: inspect(markup).frag };
    var out = [];
    (function walk(node, pre) {
      Array.prototype.forEach.call(node.childNodes, function (c, i, all) {
        if (c.nodeType === 3) {
          var txt = c.data;
          if (pre) { out.push('T' + txt); return; }
          if (/^\s*$/.test(txt)) {                                   // whitespace only: shows only between two inline things
            var a = all[i - 1], z = all[i + 1];
            var inl = function (n) { return n && (n.nodeType === 3 || (n.nodeType === 1 && INLINE.test(n.tagName))); };
            if (inl(a) && inl(z)) out.push('T ');
            return;
          }
          out.push('T' + txt.replace(/\s+/g, ' ').replace(/^ | $/g, function (m, at) {    // edge spaces count next to inline neighbours
            var n = at === 0 ? all[i - 1] : all[i + 1];
            return n && n.nodeType === 1 && INLINE.test(n.tagName) ? ' ' : '';
          }));
        } else if (c.nodeType === 1) {
          var at = Array.prototype.map.call(c.attributes, function (x) { return x.name + '=' + x.value; }).sort().join(' ');
          out.push('<' + c.tagName + (at ? ' ' + at : '') + '>');
          walk(c.tagName === 'TEMPLATE' ? c.content : c, pre || /^(PRE|TEXTAREA|SCRIPT|STYLE)$/.test(c.tagName));
          out.push('</' + c.tagName + '>');
        } else if (c.nodeType === 8) {
          out.push('C' + c.data.trim());
        }
      });
    })(tpl.content, false);
    return out.join('');
  }
  function plainOf(html) { return inspect(html).frag.textContent || ''; }   // a cleaned, inert fragment
  function words(text) { var m = String(text || '').trim().match(/\S+/g); return m ? m.length : 0; }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function el(tag, attrs, html) {
    var n = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) { if (k === 'class') n.className = attrs[k]; else n.setAttribute(k, attrs[k]); });
    if (html != null) n.innerHTML = html;
    return n;
  }
  function fire(ta, name, detail) { ta.dispatchEvent(new CustomEvent(name, { bubbles: true, detail: detail })); }
  /* the admin header stays at the top of the window: the sticky toolbar goes under it (0 in full screen) */
  function headerOffset(wrap) {
    if (wrap && wrap.classList.contains('is-full')) return 0;
    var bar = document.querySelector('.topbar');
    if (!bar) return 0;
    var pos = getComputedStyle(bar).position;
    return pos === 'sticky' || pos === 'fixed' ? Math.round(bar.getBoundingClientRect().height) : 0;
  }

  /* Markup only the visual editor uses (media placeholders are not editable text) is added on the way in and removed
     on the way out, so the stored HTML never carries it. */
  var MEDIA_SEL = 'figure.media, figure.raw-html-embed, figure.gallery';
  function toVisualHtml(html) {
    var box = document.createElement('div');
    box.appendChild(clean(html, true, true));
    box.querySelectorAll(MEDIA_SEL).forEach(function (f) { f.setAttribute('contenteditable', 'false'); });
    return box.innerHTML;
  }
  function fromVisualHtml(html) {
    return String(html || '').replace(/\s+contenteditable="false"/g, '').replace(/\s+data-jodit-[a-z-]+="[^"]*"/g, '')
      .replace(/(?:<p><br><\/p>)+$/, '');                              // the writing line after a last media block (below)
  }

  /* ------------------------------------------------------------------ uploads (Media Library: media-upload.php) */
  var UP = CFG.upload || 'media-upload.php';
  var MAX = +CFG.maxBytes || 0;
  var ACCEPT = String(CFG.accept || 'image/jpeg,image/png,image/gif,image/webp').split(',');
  /* an address on this site is stored without the host (it keeps working when the site moves to another domain) */
  function siteRel(u) { u = String(u || ''); var o = location.origin; return u.indexOf(o + '/') === 0 ? u.slice(o.length) : u; }
  function human(b) { return b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.round(b / 1024) + ' KB'; }
  function checkFile(file, kinds) {
    if (!file) return 'Choose a file.';
    var okType = ACCEPT.indexOf(file.type) !== -1 && (!kinds || kinds.some(function (k) { return file.type.indexOf(k + '/') === 0; }));
    var ext = (file.name.split('.').pop() || '').toLowerCase();
    var okExt = /^(jpe?g|png|gif|webp|avif|svg|mp4|m4v|webm|ogv|ogg)$/.test(ext);
    if (!okType || !okExt) return 'This file type is not accepted here (' + (file.type || ext || 'unknown') + '). Allowed: ' + ACCEPT.filter(function (t) { return !kinds || kinds.some(function (k) { return t.indexOf(k + '/') === 0; }); }).map(function (t) { return t.split('/')[1].toUpperCase(); }).join(', ') + '.';
    if (MAX && file.size > MAX) return 'The file is ' + human(file.size) + '; the limit is ' + human(MAX) + '.';
    if (!file.size) return 'The file is empty.';
    return '';
  }
  /* one upload with real progress; resolves {url, width, height, duplicate}; abort() cancels */
  function upload(file, onProgress, hint) {
    var xhr = new XMLHttpRequest();
    var p = new Promise(function (resolve, reject) {
      var data = new FormData(); data.append('file', file);
      hint = hint === undefined ? uploadHint() : hint;
      if (hint) data.append('hint', hint);                            // a descriptive file name (the story's or page's title)
      xhr.open('POST', UP, true);
      xhr.setRequestHeader('X-CSRF', CSRF);
      xhr.responseType = 'json';
      xhr.upload.onprogress = function (e) { if (e.lengthComputable && onProgress) onProgress(e.loaded / e.total); };
      xhr.onload = function () {
        var r = xhr.response || {};
        if (xhr.status >= 200 && xhr.status < 300 && r.url) resolve(r);
        else reject(new Error((r.error && r.error.message) || ({ 401: 'You are signed out. Sign in again in another tab, then retry.', 403: 'You do not have permission to upload to the Media Library.',
          413: 'The file is larger than the server accepts.', 419: 'Your session expired. Reload the page and try again.' }[xhr.status]) || 'The upload failed (HTTP ' + xhr.status + '). Nothing was stored.'));
      };
      xhr.onerror = function () { reject(new Error('The connection was lost during the upload. Check the connection and try again.')); };
      xhr.onabort = function () { reject(new Error('Upload cancelled.')); };
      xhr.send(data);
    });
    p.abort = function () { try { xhr.abort(); } catch (e) {} };
    return p;
  }

  /* ------------------------------------------------------------------ dialogs */
  /* The editor's dialog shell (image, video, gallery): a header with the title and a close button, a body that scrolls
     on small screens, the error line and the buttons, which stay in view. It is a RidhuDialog (a11y.js): the page
     behind is inert, focus stays inside, Escape closes the top dialog only, focus returns to the opener, and the
     dialog stack decides the layer, so the Media Library opened from here is always in front.
     opts.size: '' (640 px) or 'lg' (880 px, two columns from 768 px). */
  var openDialogs = 0;
  function dialog(title, bodyHtml, okLabel, opts) {
    opts = opts || {};
    var id = 'edd' + Date.now().toString(36) + Math.random().toString(36).slice(2, 6);
    var ov = el('div', { 'class': 'ed-dialog' });
    ov.innerHTML = '<div class="ed-dialog-box ed-dialog-wide' + (opts.size === 'lg' ? ' ed-dialog-lg' : '') + '">'
      + '<div class="ed-dialog-head"><h2 class="ed-dialog-h" id="' + id + '">' + esc(title) + '</h2>'
      + '<button type="button" class="ed-dialog-x" data-x aria-label="Close" title="Close (Esc)"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></div>'
      + '<div class="ed-dialog-body">' + bodyHtml + '</div>'
      + '<div class="ed-dialog-foot"><p class="ed-dialog-err" id="' + id + 'e" role="alert"></p><p class="ed-dialog-ok" role="status" aria-live="polite"></p>'
      + '<div class="ed-dialog-act"><button type="button" class="btn ghost" data-x>Cancel</button>'
      + '<button type="button" class="btn" data-ok><i class="fa-solid fa-check" aria-hidden="true"></i><span data-ok-l>' + esc(okLabel || 'Insert') + '</span></button></div></div></div>';
    var okBtn = ov.querySelector('[data-ok]'), okL = ov.querySelector('[data-ok-l]'), busyN = 0;
    var api = {
      el: ov, id: id, err: ov.querySelector('.ed-dialog-err'), info: ov.querySelector('.ed-dialog-ok'), onClose: null,
      open: function (focusSel) {
        openDialogs++;
        window.RidhuDialog.open(ov, { labelledby: id, focus: focusSel, onClose: function () { openDialogs--; if (api.onClose) api.onClose(); setTimeout(function () { ov.remove(); }, 0); } });
      },
      close: function () { window.RidhuDialog.close(ov); },
      q: function (s) { return ov.querySelector(s); },
      /* the main button while something runs (an upload): disabled, says what it waits for */
      busy: function (on, text) {
        busyN = Math.max(0, busyN + (on ? 1 : -1));
        okBtn.disabled = busyN > 0; okBtn.setAttribute('aria-busy', busyN > 0 ? 'true' : 'false');
        okL.textContent = busyN > 0 ? (text || 'Please wait…') : (okLabel || 'Insert');
      },
      /* a field-specific error: said aloud, the field marked and focused */
      fail: function (msg, field) {
        api.err.textContent = msg; api.info.textContent = '';
        Array.prototype.forEach.call(ov.querySelectorAll('[aria-invalid="true"]'), function (x) { x.removeAttribute('aria-invalid'); });
        if (field) { field.setAttribute('aria-invalid', 'true'); var db = (field.getAttribute('aria-describedby') || '').split(' ').filter(function (x) { return x && x !== id + 'e'; }); db.push(id + 'e'); field.setAttribute('aria-describedby', db.join(' ')); field.focus(); }
      },
      ok: function (msg) { api.err.textContent = ''; api.info.textContent = msg || ''; }
    };
    ov.addEventListener('mousedown', function (e) { if (e.target === ov) api.close(); });
    Array.prototype.forEach.call(ov.querySelectorAll('[data-x]'), function (b) { b.addEventListener('click', api.close); });
    ov.addEventListener('input', function (e) { if (e.target.getAttribute('aria-invalid') === 'true') e.target.removeAttribute('aria-invalid'); });
    // Enter in a one-line field is the main button (never a form submission: the dialog is outside every form)
    ov.addEventListener('keydown', function (e) {
      if (e.key !== 'Enter' || e.isComposing || !e.target.matches || !e.target.matches('input:not([type=checkbox]):not([type=radio]):not([type=file])')) return;
      e.preventDefault();
      if (!okBtn.disabled) okBtn.click();
    });
    return api;
  }

  /* Image: Media Library, upload (with progress) or address; alt text, title, caption, credit, position, width. */
  var ALIGN = [['center', 'Centre'], ['left', 'Left (text wraps)'], ['right', 'Right (text wraps)'], ['full', 'Full width'], ['inline', 'In the line of text']];
  var WIDTHS = [['', 'Original size'], ['33%', 'Small (33 %)'], ['50%', 'Medium (50 %)'], ['75%', 'Large (75 %)'], ['100%', 'Full width (100 %)'], ['custom', 'Custom…']];
  function readImage(node) {
    var fig = node && node.closest ? node.closest('figure.image') : null;
    var img = fig ? fig.querySelector('img') : (node && node.tagName === 'IMG' ? node : null);
    if (!img) return null;
    var cap = fig && fig.querySelector('figcaption'), credit = cap && cap.querySelector('.credit');
    var capText = '';
    if (cap) { var c = cap.cloneNode(true); var cr = c.querySelector('.credit'); if (cr) cr.remove(); capText = c.textContent.trim(); }
    var cls = fig ? fig.className : '';
    var align = !fig ? 'inline' : /image-style-align-left/.test(cls) ? 'left' : /(image-style-side|image-style-align-right)/.test(cls) ? 'right' : /full|width:\s*100%/.test(cls + (fig.getAttribute('style') || '')) ? 'full' : 'center';
    var width = ((fig || img).style.width || '').trim();
    return { node: fig || img, src: img.getAttribute('src') || '', alt: img.getAttribute('alt') || '', title: img.getAttribute('title') || '', caption: capText,
      credit: credit ? credit.textContent.trim() : '', align: align, width: width, w: img.getAttribute('width') || '', h: img.getAttribute('height') || '',
      decorative: img.hasAttribute('alt') && img.getAttribute('alt') === '' && img.getAttribute('role') === 'presentation' };
  }
  function imageHtml(v) {
    var dims = (v.w ? ' width="' + esc(v.w) + '"' : '') + (v.h ? ' height="' + esc(v.h) + '"' : '');
    var img = '<img src="' + esc(v.src) + '" alt="' + esc(v.decorative ? '' : v.alt) + '"' + (v.title ? ' title="' + esc(v.title) + '"' : '') + dims;
    if (v.align === 'inline') return img + (v.width ? ' style="width:' + esc(v.width) + '"' : '') + '>';
    var cls = 'image' + ({ left: ' image-style-align-left', right: ' image-style-side', center: '', full: ' image_resized' }[v.align] || '');
    var width = v.align === 'full' ? '100%' : v.width;
    if (width && v.align !== 'full') cls += ' image_resized';
    var cap = (v.caption || v.credit) ? '<figcaption>' + esc(v.caption) + (v.credit ? (v.caption ? ' ' : '') + '<span class="credit">' + esc(v.credit) + '</span>' : '') + '</figcaption>' : '';
    return '<figure class="' + cls + '"' + (width ? ' style="width:' + esc(width) + '"' : '') + '>' + img + '>' + cap + '</figure>';
  }
  var okImgUrl = function (u) { return /^(https?:\/\/|\/(?!\/))/i.test(u) && !unsafeUrl(u); };
  /* a width as the dialog shows it: a preset, or "custom" with a number and a unit */
  function widthParts(w) {
    w = String(w || '').trim();
    if (WIDTHS.some(function (o) { return o[0] === w && o[0] !== 'custom'; })) return { sel: w, n: '', u: '%' };
    var m = w.match(/^(\d+(?:\.\d+)?)(%|px)$/);
    return m ? { sel: 'custom', n: m[1], u: m[2] } : { sel: '', n: '', u: '%' };
  }
  function uploadHint() { var t = document.getElementById('f-title') || document.getElementById('pg-title'); return t && t.value.trim() ? t.value.trim() : ''; }

  function imageDialog(start, onDone) {
    var v = Object.assign({ src: '', alt: '', title: '', caption: '', credit: '', align: 'center', width: '', w: '', h: '', decorative: false }, start || {});
    var editing = !!(start && start.src);
    var wp = widthParts(v.align === 'full' ? '' : v.width);
    var imgAccept = ACCEPT.filter(function (t) { return t.indexOf('image/') === 0; });
    var fmtList = imgAccept.map(function (t) { return t.split('/')[1].replace('svg+xml', 'svg').toUpperCase(); }).join(', ');
    var okLabel = editing ? 'Update image' : 'Insert image';
    var d = dialog(editing ? 'Edit image' : 'Insert image',
      '<div class="ed-img">'
      + '<section class="ed-img-media" aria-label="Image">'
      + '<div class="ed-img-prev" data-state="empty"><div class="ed-img-prev-in" aria-live="polite"></div></div>'
      + '<p class="ed-img-meta" aria-live="polite"></p>'
      + '<div class="ed-img-pick" role="group" aria-label="Choose the image">'
      + '<button type="button" class="btn ghost sm" data-lib><i class="fa-solid fa-photo-film" aria-hidden="true"></i>Media Library</button>'
      + '<label class="btn ghost sm ed-upload-btn"><i class="fa-solid fa-upload" aria-hidden="true"></i><span>Upload image</span><input type="file" class="sr-only" accept="' + esc(imgAccept.join(',')) + '" aria-describedby="' + 'edUpHelp' + '"></label>'
      + '<button type="button" class="btn text sm" data-clear hidden><i class="fa-solid fa-xmark" aria-hidden="true"></i>Clear</button></div>'
      + '<p class="hint" id="edUpHelp">' + esc(fmtList) + (MAX ? ', up to ' + human(MAX) : '') + '.</p>'
      + '<div class="ed-up" hidden><progress class="ed-up-bar" max="1" value="0" aria-label="Upload progress"></progress><span class="ed-up-pct" aria-live="polite"></span><button type="button" class="btn text sm" data-cancel-up>Cancel upload</button></div>'
      + '<label class="f-label">Image address<input type="url" name="src" value="' + esc(v.src) + '" placeholder="https://… or /assets/uploads/…" inputmode="url" spellcheck="false" autocomplete="off"></label>'
      + '</section>'
      + '<div class="ed-img-fields">'
      + '<fieldset class="ed-fs"><legend>Accessibility</legend>'
      + '<label class="f-label">Alternative text<input type="text" name="alt" maxlength="300" value="' + esc(v.alt) + '" aria-describedby="edAltHelp"' + (v.decorative ? ' disabled' : '') + '></label>'
      + '<p class="hint" id="edAltHelp">What the image shows, for people who cannot see it. Also shown if it cannot load.</p>'
      + '<label class="check"><input type="checkbox" name="decorative"' + (v.decorative ? ' checked' : '') + '> Decorative image (adds nothing to the text; no description)</label></fieldset>'
      + '<fieldset class="ed-fs"><legend>Details</legend>'
      + '<label class="f-label">Caption<input type="text" name="caption" maxlength="500" value="' + esc(v.caption) + '"></label>'
      + '<div class="row"><label class="f-label">Credit / photographer<input type="text" name="credit" maxlength="160" value="' + esc(v.credit) + '" placeholder="Photo: …"></label>'
      + '<label class="f-label">Title (tooltip)<input type="text" name="title" maxlength="200" value="' + esc(v.title) + '"></label></div></fieldset>'
      + '<fieldset class="ed-fs"><legend>Layout</legend><div class="row">'
      + '<label class="f-label">Position<select name="align">' + ALIGN.map(function (a) { return '<option value="' + a[0] + '"' + (v.align === a[0] ? ' selected' : '') + '>' + a[1] + '</option>'; }).join('') + '</select></label>'
      + '<label class="f-label">Width<select name="width">' + WIDTHS.map(function (o) { return '<option value="' + o[0] + '"' + (wp.sel === o[0] ? ' selected' : '') + '>' + o[1] + '</option>'; }).join('') + '</select></label></div>'
      + '<div class="ed-img-custom" hidden><label class="f-label">Custom width<input type="number" name="wnum" min="1" max="2000" step="1" inputmode="numeric" value="' + esc(wp.n) + '" aria-describedby="edWHelp"></label>'
      + '<label class="f-label">Unit<select name="wunit"><option value="%"' + (wp.u === '%' ? ' selected' : '') + '>% of the text width</option><option value="px"' + (wp.u === 'px' ? ' selected' : '') + '>pixels</option></select></label>'
      + '<p class="hint" id="edWHelp">5–100 %, or 16–2000 pixels. Never wider than the text on small screens.</p></div>'
      + '</fieldset></div></div>',
      okLabel, { size: 'lg' });
    var f = function (n) { return d.q('[name="' + n + '"]'); };
    var box = d.q('.ed-img-prev'), prev = d.q('.ed-img-prev-in'), meta = d.q('.ed-img-meta'), up = d.q('.ed-up'), bar = d.q('.ed-up-bar'), pct = d.q('.ed-up-pct');
    var clearB = d.q('[data-clear]'), libB = d.q('[data-lib]'), fileIn = d.q('input[type=file]'), upLabel = d.q('.ed-upload-btn');
    var job = null, loadTok = 0, state = 'empty', urlT = 0, name = '';
    /* the preview follows the address: empty, loading, shown (with its size) or broken; an older image that finishes
       loading after the address changed is ignored */
    function preview(url) {
      var tok = ++loadTok;
      clearB.hidden = !url;
      if (!url) { state = 'empty'; box.setAttribute('data-state', state); prev.innerHTML = '<span class="ed-img-empty"><i class="fa-regular fa-image" aria-hidden="true"></i>No image selected<small>Choose one from the Media Library, upload one, or enter its address.</small></span>'; meta.textContent = ''; return; }
      if (!okImgUrl(url)) { state = 'bad'; box.setAttribute('data-state', state); prev.innerHTML = '<span class="ed-img-empty is-bad"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>The address must start with https:// or / (an image on this site).</span>'; meta.textContent = ''; return; }
      state = 'loading'; box.setAttribute('data-state', state);
      prev.innerHTML = '<span class="ed-img-empty"><span class="spinner" aria-hidden="true"></span>Loading the image…</span>';
      var im = new Image();
      im.decoding = 'async';
      im.onload = function () {
        if (tok !== loadTok) return;
        state = 'ok'; box.setAttribute('data-state', state);
        if (!v.w && im.naturalWidth) { v.w = String(im.naturalWidth); v.h = String(im.naturalHeight); }   // its size: no layout shift on the site
        im.alt = ''; prev.innerHTML = ''; prev.appendChild(im);
        meta.textContent = (name ? name + ' · ' : '') + (v.w && v.h ? v.w + ' × ' + v.h + ' px' : im.naturalWidth + ' × ' + im.naturalHeight + ' px');
      };
      im.onerror = function () {
        if (tok !== loadTok) return;
        state = 'broken'; box.setAttribute('data-state', state);
        prev.innerHTML = '<span class="ed-img-empty is-bad"><i class="fa-solid fa-image" aria-hidden="true"></i>This image could not be loaded.<small>Check the address, or choose another image.</small></span>';
        meta.textContent = '';
      };
      im.src = url;
    }
    function setSrc(url, m) {
      url = String(url || '').trim();
      if (url !== v.src) { v.w = v.h = ''; name = ''; }
      v.src = url; f('src').value = url; f('src').removeAttribute('aria-invalid');
      if (m) {
        if (m.width) { v.w = String(m.width); v.h = String(m.height || ''); }
        if (m.name) name = m.name;
        if (m.alt && !f('alt').value.trim() && !f('decorative').checked) f('alt').value = m.alt;   // never replaces what was written
      }
      preview(url);
    }
    function syncLayout() {
      var full = f('align').value === 'full';
      f('width').disabled = full;
      d.q('.ed-img-custom').hidden = full || f('width').value !== 'custom';
    }
    f('src').addEventListener('input', function () { clearTimeout(urlT); urlT = setTimeout(function () { if (f('src').value.trim() !== v.src) setSrc(f('src').value); }, 500); });
    f('src').addEventListener('change', function () { clearTimeout(urlT); if (f('src').value.trim() !== v.src) setSrc(f('src').value); });
    f('decorative').addEventListener('change', function () { f('alt').disabled = f('decorative').checked; f('alt').removeAttribute('aria-invalid'); if (!f('decorative').checked) f('alt').focus(); });
    f('align').addEventListener('change', syncLayout);
    f('width').addEventListener('change', function () { syncLayout(); if (f('width').value === 'custom') f('wnum').focus(); });
    clearB.addEventListener('click', function () { setSrc(''); d.ok(''); libB.focus(); });
    libB.addEventListener('click', function () {
      if (job) return;
      if (!window.RidhuMediaPicker) { d.fail('The Media Library is not available on this page.'); return; }
      // the library opens above this dialog; this dialog keeps everything typed. Nothing is inserted until "Insert image".
      window.RidhuMediaPicker(function (url, alt, item) {
        if (!document.body.contains(d.el)) return;                    // this dialog was closed meanwhile
        setSrc(siteRel(url), { width: item && item.width, height: item && item.height, alt: alt, name: item && item.name });
        d.ok('Selected from the Media Library' + (item && item.name ? ': ' + item.name : '') + '.');
        (!f('alt').value.trim() && !f('decorative').checked ? f('alt') : d.q('[data-ok]')).focus();
      }, { current: v.src, title: 'Media Library: choose an image' });
    });
    function uploading(on) {
      up.hidden = !on; bar.value = 0; pct.textContent = '';
      fileIn.disabled = on; libB.disabled = on; upLabel.classList.toggle('is-disabled', on);
      d.busy(on, 'Uploading…');
    }
    fileIn.addEventListener('change', function (e) {
      var file = e.target.files && e.target.files[0]; e.target.value = '';
      if (!file || job) return;                                      // one upload at a time (no double submission)
      var problem = checkFile(file, ['image']);
      if (problem) { d.fail(problem); return; }
      d.ok(''); d.err.textContent = '';
      uploading(true);
      pct.textContent = 'Uploading ' + file.name + '…';
      var before = { src: v.src, w: v.w, h: v.h, name: name };
      prev.innerHTML = '<span class="ed-img-empty"><span class="spinner" aria-hidden="true"></span>Uploading ' + esc(file.name) + '…</span>'; box.setAttribute('data-state', 'loading');
      job = upload(file, function (r) { bar.value = r; pct.textContent = Math.round(r * 100) + ' %' + (r >= 1 ? ' · processing…' : ''); }, uploadHint());
      job.then(function (r) {
        // only what the server confirmed: its address, size and whether it was already in the library
        setSrc(r.url, { width: r.width, height: r.height, name: file.name });
        d.ok(r.duplicate ? 'This image is already in the Media Library: that copy is used.' : 'Uploaded to the Media Library' + (r.width ? ' (' + r.width + ' × ' + r.height + ' px)' : '') + '.');
        (!f('alt').value.trim() && !f('decorative').checked ? f('alt') : d.q('[data-ok]')).focus();
      }).catch(function (er) {
        v.src = before.src; v.w = before.w; v.h = before.h; name = before.name;
        preview(v.src);                                             // the image chosen before stays
        d.fail(er.message);
      }).then(function () { job = null; uploading(false); });
    });
    d.q('[data-cancel-up]').addEventListener('click', function () { if (job) job.abort(); });
    d.onClose = function () { clearTimeout(urlT); loadTok++; if (job) job.abort(); };
    d.q('[data-ok]').addEventListener('click', function () {
      if (job) return;
      clearTimeout(urlT);
      var src = f('src').value.trim();
      if (src !== v.src) setSrc(src);
      if (!src) { d.fail('Choose an image from the Media Library, upload one or enter its address.', f('src')); return; }
      if (!okImgUrl(src)) { d.fail('The image address must start with https:// or / (an image on this site).', f('src')); return; }
      if (state === 'broken') { d.fail('This image could not be loaded. Check the address, or choose another image.', f('src')); return; }
      var dec = f('decorative').checked;
      if (!dec && !f('alt').value.trim()) { d.fail('Describe the image (alternative text), or tick “Decorative image”.', f('alt')); return; }
      var align = f('align').value, width = align === 'full' ? '' : f('width').value;
      if (width === 'custom') {
        var n = parseFloat(f('wnum').value), u = f('wunit').value;
        if (!(n > 0) || (u === '%' && (n < 5 || n > 100)) || (u === 'px' && (n < 16 || n > 2000))) { d.fail('Enter a custom width of 5–100 %, or 16–2000 pixels.', f('wnum')); return; }
        width = (Math.round(n * 10) / 10) + u;
      }
      var out = { src: src, alt: f('alt').value.trim(), title: f('title').value.trim(), caption: f('caption').value.trim(), credit: f('credit').value.trim(),
        align: align, width: width, w: v.w, h: v.h, decorative: dec };
      d.close(); onDone(imageHtml(out));
    });
    syncLayout();
    name = '';
    preview(v.src);
    d.open(editing ? '[name=alt]' : '[data-lib]');
  }

  /* Video and embeds: a link (YouTube, Vimeo, X, Instagram, TikTok, Facebook, Spotify …), pasted embed code, or a video
     file from the Media Library / an upload. Links become <figure class="media"><oembed url> (the site renders them),
     video files a native <video> with controls. */
  function urlFromEmbed(code) {
    code = String(code || '').trim();
    if (/^https?:\/\/\S+$/i.test(code)) return code;
    var m = code.match(/<iframe[^>]*\bsrc\s*=\s*["']?([^"'\s>]+)/i); if (m) return m[1];
    m = code.match(/data-instgrm-permalink\s*=\s*["']([^"'?]+)/i); if (m) return m[1];
    m = code.match(/\bcite\s*=\s*["'](https?:\/\/[^"']+)/i); if (m) return m[1];
    m = code.match(/href\s*=\s*["'](https?:\/\/(?:www\.)?(?:twitter\.com|x\.com)\/[^"']+\/status\/[^"']+)/i); if (m) return m[1];
    m = code.match(/https?:\/\/[^\s"'<>]+/i); return m ? m[0] : null;
  }
  /* What the site makes of a link (the same providers as App\Html::buildEmbed): a name for the dialog, a picture. */
  function provider(url) {
    var m;
    if ((m = url.match(/youtube\.com\/shorts\/([A-Za-z0-9_-]{6,20})/i))) return { name: 'YouTube Short', id: m[1], thumb: 'https://i.ytimg.com/vi/' + m[1] + '/hqdefault.jpg' };
    if ((m = url.match(/(?:youtube(?:-nocookie)?\.com\/(?:watch\?(?:.*&)?v=|embed\/|live\/)|youtu\.be\/)([A-Za-z0-9_-]{6,20})/i))) return { name: 'YouTube video', id: m[1], thumb: 'https://i.ytimg.com/vi/' + m[1] + '/hqdefault.jpg' };
    if ((m = url.match(/vimeo\.com\/(?:video\/)?(\d+)/i))) return { name: 'Vimeo video', id: m[1] };
    if ((m = url.match(/dailymotion\.com\/(?:embed\/)?video\/([A-Za-z0-9]+)/i))) return { name: 'Dailymotion video', id: m[1] };
    if (/^https?:\/\/open\.spotify\.com\/(track|album|playlist|episode|show|artist)\//i.test(url)) return { name: 'Spotify' };
    if (/^https?:\/\/(?:www\.)?(?:twitter|x)\.com\/[^/]+\/status(?:es)?\/\d+/i.test(url)) return { name: 'Post on X' };
    if (/^https?:\/\/(?:www\.)?instagram\.com\/(?:[^/]+\/)?(?:p|reel|tv)\//i.test(url)) return { name: 'Instagram post' };
    if (/^https?:\/\/(?:www\.)?tiktok\.com\/@[^/]+\/video\/\d+/i.test(url)) return { name: 'TikTok video' };
    if (/^https?:\/\/(?:www\.|m\.)?(?:facebook\.com|fb\.watch)\//i.test(url)) return { name: 'Facebook post or video' };
    if (/^https?:\/\/(?:www\.)?google\.[a-z.]+\/maps\//i.test(url) || /^https?:\/\/maps\.google\./i.test(url)) return { name: 'Google Maps' };
    return null;
  }
  var VIDEO_TYPES = { mp4: 'video/mp4', m4v: 'video/mp4', webm: 'video/webm', ogv: 'video/ogg', ogg: 'video/ogg' };
  function videoType(src) { var m = String(src).toLowerCase().split(/[?#]/)[0].match(/\.([a-z0-9]+)$/); return m && VIDEO_TYPES[m[1]] ? VIDEO_TYPES[m[1]] : ''; }
  var MEDIA_W = [['', 'Full width'], ['media-w75', '75 %'], ['media-w50', '50 %']];
  /* the dialog's view of a media block in the text */
  function readMedia(fig) {
    var cls = (fig.className.match(/media-w\d+/) || [''])[0];
    var cap = fig.querySelector(':scope > figcaption');
    var v = fig.querySelector('video');
    if (v) {
      var srcs = Array.prototype.map.call(v.querySelectorAll('source'), function (x) { return x.getAttribute('src') || ''; }).filter(Boolean);
      if (!srcs.length && v.getAttribute('src')) srcs = [v.getAttribute('src')];
      return { node: fig, kind: 'file', src: srcs[0] || '', src2: srcs[1] || '', poster: v.getAttribute('poster') || '', caption: cap ? cap.textContent.trim() : '', width: cls,
        loop: v.hasAttribute('loop'), muted: v.hasAttribute('muted') };
    }
    var o = fig.querySelector('oembed'), f = fig.querySelector('iframe');
    return { node: fig, kind: 'embed', url: o ? o.getAttribute('url') || '' : (f ? f.getAttribute('src') || '' : ''), caption: cap ? cap.textContent.trim() : '', width: cls };
  }
  /* Video and embeds. A link (YouTube, Shorts, Vimeo, Dailymotion, X, Instagram, TikTok, Facebook, Spotify, Google Maps)
     or pasted embed code becomes <figure class="media"><oembed url> (the site makes the player from it); a video file
     (MP4, WebM or Ogg, one or two formats of the same video) a native <video> with controls. start: an existing block
     (double-click it) to change or remove. */
  function mediaDialog(start, onDone, onRemove) {
    var v = start || { kind: 'embed', url: '', src: '', src2: '', poster: '', caption: '', width: '' };
    var editing = !!start;
    var videoOk = ACCEPT.some(function (t) { return t.indexOf('video/') === 0; });
    var accept = ACCEPT.filter(function (t) { return t.indexOf('video/') === 0; }).join(',');
    var d = dialog(editing ? 'Video or embed' : 'Insert video or embed',
      '<fieldset class="ed-fs"><legend>A link or embed code</legend>'
      + '<label class="f-label">Link or embed code<textarea name="code" rows="3" aria-describedby="edMedHelp edMedFound" placeholder="https://www.youtube.com/watch?v=… or <iframe …>">' + esc(v.kind === 'embed' ? v.url : '') + '</textarea></label>'
      + '<p class="hint" id="edMedHelp">YouTube (also Shorts), Vimeo, Dailymotion, X, Instagram, TikTok, Facebook, Spotify or Google Maps.</p>'
      + '<p class="ed-med-found" id="edMedFound" aria-live="polite"></p></fieldset>'
      + '<fieldset class="ed-fs"><legend>or a video file (MP4, WebM or Ogg)</legend>'
      + (videoOk ? '<div class="ed-img-pick"><label class="btn ghost sm ed-upload-btn"><i class="fa-solid fa-upload" aria-hidden="true"></i>Upload a video<input type="file" class="sr-only" accept="' + esc(accept) + '"></label>'
        + '<progress class="ed-up-bar" max="1" value="0" hidden></progress><button type="button" class="btn text sm" data-cancel-up hidden>Cancel upload</button></div>' : '')
      + '<label class="f-label">Video file address<input type="url" name="video" value="' + esc(v.src || '') + '" placeholder="/assets/uploads/…mp4 or https://…/clip.webm" inputmode="url"></label>'
      + '<label class="f-label">The same video in another format (optional)<input type="url" name="video2" value="' + esc(v.src2 || '') + '" placeholder="…webm or …ogv" inputmode="url"></label>'
      + '<label class="f-label">Poster image address (optional)<input type="url" name="poster" value="' + esc(v.poster || '') + '" placeholder="/assets/uploads/…jpg" inputmode="url"></label>'
      + '<div class="ed-checks"><label class="check"><input type="checkbox" name="loop"' + (v.loop ? ' checked' : '') + '> Repeat</label><label class="check"><input type="checkbox" name="muted"' + (v.muted ? ' checked' : '') + '> Without sound</label></div>'
      + '</fieldset>'
      + '<div class="ed-med-prev" aria-live="polite"></div>'
      + '<div class="row"><label class="f-label">Width<select name="width">' + MEDIA_W.map(function (o) { return '<option value="' + o[0] + '"' + (v.width === o[0] ? ' selected' : '') + '>' + o[1] + '</option>'; }).join('') + '</select></label>'
      + '<label class="f-label">Caption (optional)<input type="text" name="caption" maxlength="500" value="' + esc(v.caption || '') + '"></label></div>'
      + (editing ? '<p><button type="button" class="btn ghost danger sm" data-remove><i class="fa-solid fa-trash" aria-hidden="true"></i>Remove this video or embed</button></p>' : ''),
      editing ? 'Update' : 'Insert');
    var job = null, bar = d.q('.ed-up-bar'), cancel = d.q('[data-cancel-up]'), ok = d.q('[data-ok]');
    var code = d.q('[name=code]'), vid = d.q('[name=video]'), vid2 = d.q('[name=video2]'), poster = d.q('[name=poster]'), found = d.q('.ed-med-found'), prev = d.q('.ed-med-prev');
    var siteUrl = function (u) { return /^(https?:\/\/|\/(?!\/))/i.test(u) && !unsafeUrl(u); };
    // what was entered, checked as it is typed, with a preview: the poster and a player for a file, the picture for a link
    function check() {
      var f = vid.value.trim(), c = code.value.trim();
      if (f) {
        var t = videoType(f);
        found.textContent = !siteUrl(f) ? 'The video address must start with https:// or /.' : !t ? 'Use an MP4, WebM or Ogg file (.mp4, .webm, .ogv).' : 'Video file (' + t.split('/')[1].toUpperCase() + ').';
        found.className = 'ed-med-found' + (siteUrl(f) && t ? ' is-ok' : ' is-bad');
        if (siteUrl(f) && t) {
          if (!prev.querySelector('video') || prev.querySelector('video').getAttribute('data-src') !== f) {
            prev.innerHTML = '<video controls muted preload="metadata" data-src="' + esc(f) + '"' + (poster.value.trim() && siteUrl(poster.value.trim()) ? ' poster="' + esc(poster.value.trim()) + '"' : '') + '><source src="' + esc(f) + '" type="' + t + '"></video><p class="hint">Preview (without sound)</p>';
          }
        } else prev.innerHTML = '';
        return;
      }
      if (!c) { found.textContent = ''; found.className = 'ed-med-found'; prev.innerHTML = ''; return; }
      var url = urlFromEmbed(c);
      var pv = url && /^https?:\/\//i.test(url) ? provider(url) : null;
      found.textContent = !url || !/^https?:\/\//i.test(url) ? 'No link found: paste an address starting with https:// or the embed code.'
        : pv ? 'Recognised: ' + pv.name + (pv.id ? ' (' + pv.id + ')' : '') + '.' : 'Not a known video provider: it will be shown as a link.';
      found.className = 'ed-med-found' + (pv ? ' is-ok' : ' is-bad');
      prev.innerHTML = pv && pv.thumb ? '<img src="' + esc(pv.thumb) + '" alt="" loading="lazy"><p class="hint">' + esc(pv.name) + '</p>' : '';
    }
    [code, vid, poster].forEach(function (x) { x.addEventListener('input', check); });
    check();
    var fileIn = d.q('input[type=file]');
    if (fileIn) fileIn.addEventListener('change', function (e) {
      var file = e.target.files && e.target.files[0]; e.target.value = '';
      if (job) return;                                                 // one upload at a time
      var problem = checkFile(file, ['video']);
      if (problem) { d.err.textContent = problem; return; }
      d.err.textContent = ''; bar.hidden = false; bar.value = 0; cancel.hidden = false; ok.disabled = true;
      job = upload(file, function (r) { bar.value = r; });
      job.then(function (r) { (vid.value.trim() && !vid2.value.trim() && videoType(vid.value) !== file.type ? vid2 : vid).value = r.url; check(); })
        .catch(function (er) { d.err.textContent = er.message; })
        .then(function () { job = null; bar.hidden = true; cancel.hidden = true; ok.disabled = false; });
    });
    if (cancel) cancel.addEventListener('click', function () { if (job) job.abort(); });
    d.onClose = function () { if (job) job.abort(); var pvv = prev.querySelector('video'); if (pvv) { pvv.pause(); pvv.removeAttribute('src'); } };
    var rm = d.q('[data-remove]');
    if (rm) rm.addEventListener('click', function () { d.close(); if (onRemove) onRemove(); });
    ok.addEventListener('click', function () {
      var cap = d.q('[name=caption]').value.trim(), w = d.q('[name=width]').value;
      var cls = 'media' + (w ? ' ' + w : '');
      var f = vid.value.trim(), f2 = vid2.value.trim(), ps = poster.value.trim();
      if (f) {
        if (!siteUrl(f)) { d.err.textContent = 'The video address must start with https:// or /.'; vid.focus(); return; }
        if (!videoType(f)) { d.err.textContent = 'The video must be an MP4, WebM or Ogg file (.mp4, .m4v, .webm, .ogv).'; vid.focus(); return; }
        if (f2 && (!siteUrl(f2) || !videoType(f2))) { d.err.textContent = 'The second format must be an MP4, WebM or Ogg file address starting with https:// or /.'; vid2.focus(); return; }
        if (ps && !siteUrl(ps)) { d.err.textContent = 'The poster address must start with https:// or /.'; poster.focus(); return; }
        // the smallest-to-support order: WebM / Ogg before MP4 lets browsers pick the open format first
        var list = [f, f2].filter(Boolean).filter(function (x, i, a) { return a.indexOf(x) === i; });
        d.close();
        onDone('<figure class="' + cls + '"><video controls preload="metadata"' + (ps ? ' poster="' + esc(ps) + '"' : '')
          + (d.q('[name=loop]').checked ? ' loop' : '') + (d.q('[name=muted]').checked ? ' muted' : '') + '>'
          + list.map(function (x) { return '<source src="' + esc(x) + '" type="' + videoType(x) + '">'; }).join('')
          + 'Your browser cannot play this video.</video>' + (cap ? '<figcaption>' + esc(cap) + '</figcaption>' : '') + '</figure>');
        return;
      }
      var url = urlFromEmbed(code.value);
      if (!url) { d.err.textContent = 'Paste a link or an embed code, or choose a video file.'; code.focus(); return; }
      if (!/^https?:\/\//i.test(url) || unsafeUrl(url)) { d.err.textContent = 'The link must start with https://.'; code.focus(); return; }
      d.close();
      onDone('<figure class="' + cls + '"><oembed url="' + esc(url) + '"></oembed>' + (cap ? '<figcaption>' + esc(cap) + '</figcaption>' : '') + '</figure>');
    });
    d.open(v.kind === 'file' ? '[name=video]' : '[name=code]');
  }

  /* Gallery: photos from the Media Library or uploads, each with alternative text, caption and credit; 1–4 columns
     (cropped to one shape) or masonry (each photo in its own shape); a caption for the whole gallery. Stored as
     <figure class="gallery gallery-cols-N [gallery-masonry]"><figure><img …><figcaption>…</figcaption></figure>…
     <figcaption>…</figcaption></figure>; the site shows it with the lightbox (assets/js/lightbox.js). */
  function readGallery(fig) {
    if (!fig) return null;
    var m = (fig.className.match(/gallery-cols-(\d)/) || [])[1];
    var items = Array.prototype.filter.call(fig.children, function (c) { return c.tagName === 'FIGURE'; }).map(function (f) {
      var img = f.querySelector('img'); if (!img) return null;
      var cap = f.querySelector('figcaption'), cr = cap && cap.querySelector('.credit'), text = '';
      if (cap) { var c = cap.cloneNode(true); var x = c.querySelector('.credit'); if (x) x.remove(); text = c.textContent.trim(); }
      return { src: img.getAttribute('src') || '', alt: img.getAttribute('alt') || '', w: img.getAttribute('width') || '', h: img.getAttribute('height') || '',
        caption: text, credit: cr ? cr.textContent.trim() : '', decorative: img.getAttribute('alt') === '' };
    }).filter(Boolean);
    var gc = Array.prototype.filter.call(fig.children, function (c) { return c.tagName === 'FIGCAPTION'; })[0];
    return { node: fig, cols: m ? +m : 3, masonry: /gallery-masonry/.test(fig.className), caption: gc ? gc.textContent.trim() : '', items: items };
  }
  function galleryHtml(g) {
    var cls = 'gallery gallery-cols-' + g.cols + (g.masonry ? ' gallery-masonry' : '');
    return '<figure class="' + cls + '">' + g.items.map(function (it) {
      var cap = (it.caption || it.credit) ? '<figcaption>' + esc(it.caption) + (it.credit ? (it.caption ? ' ' : '') + '<span class="credit">' + esc(it.credit) + '</span>' : '') + '</figcaption>' : '';
      return '<figure><img src="' + esc(it.src) + '" alt="' + esc(it.decorative ? '' : it.alt) + '"' + (it.w ? ' width="' + esc(it.w) + '" height="' + esc(it.h) + '"' : '') + '>' + cap + '</figure>';
    }).join('') + (g.caption ? '<figcaption>' + esc(g.caption) + '</figcaption>' : '') + '</figure>';
  }
  function galleryDialog(start, onDone) {
    var g = start ? { cols: start.cols, masonry: start.masonry, caption: start.caption, items: start.items.slice() } : { cols: 3, masonry: false, caption: '', items: [] };
    var editing = !!start;
    var d = dialog(editing ? 'Edit gallery' : 'Insert gallery',
      '<div class="ed-img-pick"><button type="button" class="btn ghost sm" data-lib><i class="fa-solid fa-photo-film" aria-hidden="true"></i>Add from Media Library</button>'
      + '<label class="btn ghost sm ed-upload-btn"><i class="fa-solid fa-upload" aria-hidden="true"></i>Upload photos<input type="file" class="sr-only" multiple accept="' + esc(ACCEPT.filter(function (t) { return t.indexOf('image/') === 0; }).join(',')) + '"></label>'
      + '<progress class="ed-up-bar" max="1" value="0" hidden></progress><button type="button" class="btn text sm" data-cancel-up hidden>Cancel upload</button></div>'
      + '<ol class="ed-gal-list" aria-label="Photos in the gallery"></ol><p class="ed-gal-empty hint">No photos yet. Add at least one.</p>'
      + '<div class="row"><label class="f-label">Layout<select name="layout"><option value="grid">Grid (photos cropped to one shape)</option><option value="masonry">Masonry (each photo in its own shape)</option></select></label>'
      + '<label class="f-label">Columns<select name="cols"><option value="1">1</option><option value="2">2</option><option value="3">3</option><option value="4">4</option></select></label></div>'
      + '<label class="f-label">Gallery caption (optional)<input type="text" name="gcaption" maxlength="500"></label>'
      + '<p class="hint">Readers open each photo large (with previous / next). On phones the gallery uses fewer columns. A gallery saved in <i>Media → Galleries</i> can be placed as <code>[gallery id=N]</code> on its own line.</p>',
      editing ? 'Update' : 'Insert');
    var list = d.q('.ed-gal-list'), empty = d.q('.ed-gal-empty'), bar = d.q('.ed-up-bar'), cancel = d.q('[data-cancel-up]'), ok = d.q('[data-ok]'), job = null, stop = false;
    d.q('[name=layout]').value = g.masonry ? 'masonry' : 'grid'; d.q('[name=cols]').value = String(g.cols); d.q('[name=gcaption]').value = g.caption;
    function draw() {
      list.innerHTML = '';
      empty.hidden = g.items.length > 0;
      g.items.forEach(function (it, i) {
        var li = el('li', { 'class': 'ed-gal-item' });
        li.innerHTML = '<img src="' + esc(it.src) + '" alt="" class="ed-gal-thumb">'
          + '<div class="ed-gal-fields"><label class="f-label">Alternative text<input type="text" data-k="alt" maxlength="300" value="' + esc(it.alt) + '"' + (it.decorative ? ' disabled' : '') + '></label>'
          + '<label class="check"><input type="checkbox" data-k="decorative"' + (it.decorative ? ' checked' : '') + '> Decorative</label>'
          + '<div class="row"><label class="f-label">Caption<input type="text" data-k="caption" maxlength="500" value="' + esc(it.caption) + '"></label>'
          + '<label class="f-label">Credit<input type="text" data-k="credit" maxlength="160" value="' + esc(it.credit) + '" placeholder="Photo: …"></label></div></div>'
          + '<div class="ed-gal-act"><button type="button" class="btn ghost sm" data-move="-1"' + (i === 0 ? ' disabled' : '') + ' aria-label="Move photo ' + (i + 1) + ' up" title="Move up"><i class="fa-solid fa-arrow-up" aria-hidden="true"></i></button>'
          + '<button type="button" class="btn ghost sm" data-move="1"' + (i === g.items.length - 1 ? ' disabled' : '') + ' aria-label="Move photo ' + (i + 1) + ' down" title="Move down"><i class="fa-solid fa-arrow-down" aria-hidden="true"></i></button>'
          + '<button type="button" class="btn ghost sm" data-del aria-label="Remove photo ' + (i + 1) + '" title="Remove"><i class="fa-solid fa-trash" aria-hidden="true"></i></button></div>';
        li.addEventListener('input', function (e) { var k = e.target.getAttribute('data-k'); if (k && k !== 'decorative') it[k] = e.target.value; });
        li.addEventListener('change', function (e) { if (e.target.getAttribute('data-k') === 'decorative') { it.decorative = e.target.checked; li.querySelector('[data-k=alt]').disabled = it.decorative; } });
        li.addEventListener('click', function (e) {
          var b = e.target.closest('button'); if (!b) return;
          if (b.hasAttribute('data-del')) { g.items.splice(i, 1); draw(); (list.querySelector('[data-del]') || d.q('[data-lib]')).focus(); return; }
          var to = i + (+b.getAttribute('data-move')); if (to < 0 || to >= g.items.length) return;
          g.items.splice(to, 0, g.items.splice(i, 1)[0]); draw();
          var nb = list.children[to] && list.children[to].querySelector('[data-move="' + b.getAttribute('data-move') + '"]:not([disabled])'); if (nb) nb.focus();
        });
        list.appendChild(li);
      });
    }
    function add(url, meta) { g.items.push({ src: url, alt: (meta && meta.alt) || '', w: meta && meta.width ? String(meta.width) : '', h: meta && meta.height ? String(meta.height) : '', caption: '', credit: '', decorative: false }); draw(); }
    d.q('[data-lib]').addEventListener('click', function () {
      if (!window.RidhuMediaPicker) { d.err.textContent = 'The Media Library is not available on this page.'; return; }
      window.RidhuMediaPicker(function (url, alt, item) {
        if (!document.body.contains(d.el)) return;
        add(siteRel(url), { alt: alt, width: item && item.width, height: item && item.height });
        var last = list.lastElementChild; if (last) last.querySelector('[data-k=alt]').focus();
      }, { multiple: true, title: 'Media Library: choose photos for the gallery' });
    });
    d.q('input[type=file]').addEventListener('change', function (e) {
      var files = Array.prototype.slice.call(e.target.files || []); e.target.value = '';
      if (job || !files.length) return;
      var bad = files.map(function (f) { var p = checkFile(f, ['image']); return p ? f.name + ': ' + p : ''; }).filter(Boolean);
      files = files.filter(function (f) { return !checkFile(f, ['image']); });
      d.err.textContent = bad.join(' ');
      if (!files.length) return;
      stop = false; bar.hidden = false; cancel.hidden = false; ok.disabled = true;
      var n = 0;
      (function next() {
        if (stop || n >= files.length) { job = null; bar.hidden = true; cancel.hidden = true; ok.disabled = false; return; }
        var file = files[n++];
        job = upload(file, function (r) { bar.value = (n - 1 + r) / files.length; });
        job.then(function (r) { add(r.url, r); }).catch(function (er) { d.err.textContent = (d.err.textContent ? d.err.textContent + ' ' : '') + file.name + ': ' + er.message; }).then(next);
      })();
    });
    cancel.addEventListener('click', function () { stop = true; if (job) job.abort(); });
    d.onClose = function () { stop = true; if (job) job.abort(); };
    ok.addEventListener('click', function () {
      if (!g.items.length) { d.err.textContent = 'Add at least one photo.'; d.q('[data-lib]').focus(); return; }
      var miss = g.items.findIndex(function (it) { return !it.decorative && !String(it.alt).trim(); });
      if (miss !== -1) { d.err.textContent = 'Describe photo ' + (miss + 1) + ' (alternative text), or tick “Decorative”.'; list.children[miss].querySelector('[data-k=alt]').focus(); return; }
      g.items.forEach(function (it) { it.alt = String(it.alt).trim(); it.caption = String(it.caption).trim(); it.credit = String(it.credit).trim(); });
      g.masonry = d.q('[name=layout]').value === 'masonry'; g.cols = +d.q('[name=cols]').value || 3; g.caption = d.q('[name=gcaption]').value.trim();
      d.close(); onDone(galleryHtml(g));
    });
    draw();
    d.open('[data-lib]');
  }

  /* ------------------------------------------------------------------ the component */
  var FONTS = { '': 'Default (site font)', 'Faustina,Georgia,serif': 'Faustina (serif)', 'Montserrat,Arial,sans-serif': 'Montserrat (sans-serif)',
    'Georgia,serif': 'Georgia', 'Arial,Helvetica,sans-serif': 'Arial', "'Times New Roman',Times,serif": 'Times New Roman', 'ui-monospace,Consolas,monospace': 'Monospace' };
  var NARROW = window.matchMedia ? window.matchMedia('(max-width: 767px)') : { matches: false };

  function joditOptions(ctx) {
    var B = ['undo', 'redo', '|', 'paragraph', 'font', 'fontsize', '|', 'bold', 'italic', 'underline', 'strikethrough', 'subscript', 'superscript',
      'ridhuCode', 'ridhuMark', 'brush', 'eraser', '|', 'ul', 'ol', 'outdent', 'indent', 'align', 'lineHeight', '|',
      'ridhuQuote', 'hr', 'link', 'ridhuImage', 'ridhuGallery', 'ridhuMedia', 'table', 'symbols', '|', 'find'];
    return {
      language: 'en', theme: 'default', iframe: false, spellcheck: true,
      toolbarAdaptive: NARROW.matches,                              // wide screens: every button, wrapped; phones: the rest in the … menu
      toolbarSticky: true, toolbarDisableStickyForMobile: false, toolbarStickyOffset: headerOffset(ctx.wrap),
      minHeight: 480, height: 'auto', maxHeight: 'none', direction: '', tabIndex: 0,
      buttons: B,
      buttonsMD: ['undo', 'redo', '|', 'paragraph', 'bold', 'italic', 'underline', '|', 'ul', 'ol', 'align', '|', 'link', 'ridhuImage', 'ridhuGallery', 'ridhuMedia', 'table', '|', 'dots'],
      buttonsSM: ['undo', 'redo', '|', 'paragraph', 'bold', 'italic', '|', 'ul', 'ol', '|', 'link', 'ridhuImage', '|', 'dots'],
      buttonsXS: ['paragraph', 'bold', 'italic', '|', 'link', 'ridhuImage', '|', 'dots'],
      showCharsCounter: false, showWordsCounter: false, showXPathInStatusbar: false, statusbar: false,
      disablePlugins: ['source', 'ai-assistant', 'speech-recognize', 'powered-by-jodit', 'about', 'print', 'preview', 'file', 'image-processor', 'image-properties', 'video', 'iframe', 'drag-and-drop-element'],
      askBeforePasteHTML: false, askBeforePasteFromWord: false, defaultActionOnPaste: 'insert_clear_html', defaultActionOnPasteFromWord: 'insert_clear_html',
      enter: 'p', beautifyHTML: false, useSearch: true,
      cleanHTML: { denyTags: 'script,style,object,embed,applet,form,frame,frameset,base,meta,link', fillEmptyParagraph: false, removeEmptyElements: false, replaceNBSP: false, replaceOldTags: false },   // b and i stay as written
      controls: {
        // no Heading 1: the headline is the page's only h1 (a level-one heading in stored text is shown as level two)
        paragraph: { list: { p: 'Paragraph', h2: 'Heading 2', h3: 'Heading 3', h4: 'Heading 4', h5: 'Heading 5', h6: 'Heading 6', blockquote: 'Quote', pre: 'Code block' } },
        // J.atom: replace Jodit's own lists instead of merging into them (only fonts the site allows)
        font: { list: J.atom(FONTS) },
        fontsize: { list: J.atom(['12', '14', '16', '18', '20', '24', '28', '32']) },
        lineHeight: { list: J.atom({ '': 'Default', '1.2': '1.2', '1.5': '1.5', '1.7': '1.7', '2.0': '2' }) },
        ridhuImage: { icon: 'image', tooltip: 'Image (Media Library, upload, address)', exec: function () { ctx.image(); } },
        ridhuGallery: { iconURL: '', text: '▦ Gallery', tooltip: 'Gallery (photos in columns; readers open them large)', exec: function () { ctx.gallery(); } },
        ridhuMedia: { icon: 'video', tooltip: 'Video or embed (YouTube, Vimeo, X, Instagram, an MP4 / WebM / Ogg file …). Double-click a video in the text to change or remove it.', exec: function () { ctx.media(); } },
        ridhuQuote: { iconURL: '', text: '❝ Quote', tooltip: 'Quotation (blockquote)', exec: function (ed) { ed.execCommand('formatBlock', false, 'blockquote'); } },
        ridhuCode: { iconURL: '', text: '</>', tooltip: 'Inline code', exec: function (ed) { ed.s.commitStyle({ element: 'code' }); } },
        ridhuMark: { iconURL: '', text: 'Mark', tooltip: 'Highlight (mark)', exec: function (ed) { ed.s.commitStyle({ element: 'mark' }); } }
      },
      popup: {
        img: J.atom([
          { name: 'ridhuImgEdit', icon: 'pencil', tooltip: 'Image details: description, caption, credit, position, width', exec: function () { var im = ctx.currentImage(), gal = im && im.closest('figure.gallery'); if (gal) ctx.gallery(gal); else ctx.image(im); } },
          { name: 'ridhuImgDelete', icon: 'bin', tooltip: 'Remove image', exec: function () { ctx.removeImage(); } }
        ])
      },
      link: { noFollowCheckbox: true, openInNewTabCheckbox: true, processVideoLink: false, processPastedLink: true },
      image: { openOnDblClick: false, editSrc: false, useImageEditor: false, editTitle: false, editAlt: false, editLink: false, editSize: false, editBorderRadius: false, editMargins: false, editClass: false, editStyle: false, editId: false, editAlign: false },
      uploader: {
        url: UP, insertImageAsBase64URI: false, format: 'json', withCredentials: true, headers: { 'X-CSRF': CSRF },
        filesVariableName: function () { return 'file'; },
        isSuccess: function (r) { return !!(r && r.url); },
        getMessage: function (r) { return (r && r.error && r.error.message) || 'The upload failed.'; },
        process: function (r) { return { files: r && r.url ? [r.url] : [], path: '', baseurl: '', error: r && r.url ? 0 : 1, msg: (r && r.error && r.error.message) || '', width: r && r.width, height: r && r.height }; },
        defaultHandlerSuccess: function (data) {
          (data.files || []).forEach(function (u) { ctx.insert('<figure class="image"><img src="' + esc(u) + '" alt=""' + (data.width ? ' width="' + (+data.width) + '" height="' + (+data.height) + '"' : '') + '></figure>'); });
          ctx.notice('Image uploaded to the Media Library. Double-click it to add its description (alternative text), caption and credit.', 'info');
        },
        defaultHandlerError: function (e) { ctx.notice(esc((e && e.message) || 'The upload failed.'), 'error'); }
      },
      events: {}
    };
  }

  function init(ta) {
    if (ta.dataset.richtextReady) return;                           // never two editors on one field
    ta.dataset.richtextReady = '1';
    /* A textarea inside its <label>: the editor must not end up inside the label too. A click anywhere in a label is
       passed on to the label's first button, which would be the "Visual" tab: every click in the HTML source (or in
       a dialog field) switched back to the visual editor. The label stays (it names the field), the editor goes after it. */
    var lab = ta.closest('label');
    if (lab) {
      if (!ta.id) ta.id = 'rt-' + Math.random().toString(36).slice(2, 10);
      lab.parentNode.insertBefore(ta, lab.nextSibling);
      lab.setAttribute('for', ta.id);
    }
    var wrap = el('div', { 'class': 'ed' });
    ta.parentNode.insertBefore(wrap, ta);
    var bar = el('div', { 'class': 'ed-bar' });
    var tabs = el('div', { 'class': 'ed-tabs', role: 'tablist', 'aria-label': 'Editor mode' });
    var tVis = el('button', { type: 'button', role: 'tab', 'aria-selected': 'true', 'class': 'ed-tab' }, '<i class="fa-solid fa-eye" aria-hidden="true"></i>Visual');
    var tSrc = el('button', { type: 'button', role: 'tab', 'aria-selected': 'false', 'class': 'ed-tab' }, '<i class="fa-solid fa-code" aria-hidden="true"></i>HTML source');
    tabs.appendChild(tVis); tabs.appendChild(tSrc);
    var tools = el('div', { 'class': 'ed-tools', role: 'toolbar', 'aria-label': 'Editor tools' });
    /* a tool: its label is always its accessible name (on phones only the icon shows); g = the first of a group */
    function tool(icon, label, title, pressed, g) {
      var b = el('button', { type: 'button', 'class': 'ed-tool' + (g ? ' ed-tool-gs' : ''), title: title || label, 'aria-label': label }, '<i class="fa-solid ' + icon + '" aria-hidden="true"></i><span>' + label + '</span>');
      if (title && title !== label) b.setAttribute('aria-description', title);
      if (pressed !== undefined) b.setAttribute('aria-pressed', pressed ? 'true' : 'false');
      return b;
    }
    var srcTools = {
      fmt: tool('fa-align-left', 'Format', 'Format the HTML: indent nested elements (Ctrl+Shift+F)'),
      find: tool('fa-magnifying-glass', 'Find', 'Find in the HTML (Ctrl+F)', undefined, true),
      repl: tool('fa-right-left', 'Replace', 'Find and replace (Ctrl+H)'),
      undo: tool('fa-rotate-left', 'Undo', 'Undo (Ctrl+Z)', undefined, true), redo: tool('fa-rotate-right', 'Redo', 'Redo (Ctrl+Y or Ctrl+Shift+Z)'),
      copy: tool('fa-copy', 'Copy all', 'Copy the whole HTML', undefined, true), all: tool('fa-i-cursor', 'Select all', 'Select all (Ctrl+A)'),
      wrapT: tool('fa-text-width', 'Wrap', 'Wrap long lines (on or off)', true, true), nums: tool('fa-list-ol', 'Line numbers', 'Show line numbers (on or off)', true),
      img: tool('fa-image', 'Image', 'Insert an image at the cursor (Media Library, upload or address)', undefined, true), vid: tool('fa-film', 'Video', 'Insert a video or embed at the cursor'),
      back: tool('fa-eye', 'Visual editor', 'Return to the visual editor', undefined, true)
    };
    Object.keys(srcTools).forEach(function (k) { srcTools[k].hidden = true; tools.appendChild(srcTools[k]); });
    var bFull = tool('fa-expand', 'Full screen', 'Full screen (Esc to exit)', false, true);
    tools.appendChild(bFull);
    bar.appendChild(tabs); bar.appendChild(tools);
    wrap.appendChild(bar);
    var notice = el('div', { 'class': 'ed-notice', role: 'status', 'aria-live': 'polite', hidden: '' });
    wrap.appendChild(notice);
    var visHost = el('div', { 'class': 'ed-visual' });
    var srcHost = el('div', { 'class': 'ed-source', hidden: '' });
    wrap.appendChild(visHost); wrap.appendChild(srcHost);
    var status = el('div', { 'class': 'ed-status', 'aria-live': 'off' }, '<span data-s="mode">Visual</span><span data-s="words">0 words</span><span data-s="chars">0 characters</span><span data-s="read">1 min read</span>');
    wrap.appendChild(status);
    var modeInput = el('input', { type: 'hidden', name: ta.name + '_mode', value: 'visual' });
    wrap.appendChild(modeInput);
    visHost.appendChild(ta);

    var S = { mode: 'visual', jodit: null, cm: null, srcLeft: null, visAtSwitch: null, srcAtSwitch: null, quiet: 0, countT: 0, lintT: 0, touched: false, base: null };

    function show(msg, kind, actions) {
      notice.hidden = !msg; notice.className = 'ed-notice' + (kind ? ' is-' + kind : '');
      notice.innerHTML = '';
      if (!msg) return;
      var p = el('p', null); p.innerHTML = msg; notice.appendChild(p);
      if (actions) {
        var row = el('div', { 'class': 'ed-notice-act' });
        actions.forEach(function (a) { var b = el('button', { type: 'button', 'class': 'btn sm' + (a.ghost ? ' ghost' : '') }, a.label); b.addEventListener('click', a.run); row.appendChild(b); });
        notice.appendChild(row);
      }
    }
    function visualHtml() { return S.jodit ? fromVisualHtml(S.jodit.value) : ta.value; }
    /** the canonical HTML: from the editor of the active mode */
    function getHtml() { return S.mode === 'source' && S.cm ? S.cm.getValue() : visualHtml(); }
    /* an edit in the visual editor its change events have not reported yet (Jodit's are debounced): its text differs from
       how it was shown at load. (CodeMirror reports every change at once; switching modes alone is not an edit.) */
    function sinceLoad() {
      if (S.touched || S.base === null || S.mode !== 'visual' || !S.jodit) return;
      if (visualHtml() !== S.base) { S.touched = true; ta.value = getHtml(); }
    }
    function count() {
      clearTimeout(S.countT);
      S.countT = setTimeout(function () {
        var tx = plainOf(getHtml()), w = words(tx), c = tx.replace(/\s+/g, ' ').trim().length;
        status.querySelector('[data-s=words]').textContent = w.toLocaleString() + ' word' + (w === 1 ? '' : 's');
        status.querySelector('[data-s=chars]').textContent = c.toLocaleString() + ' characters';
        status.querySelector('[data-s=read]').textContent = Math.max(1, Math.ceil(w / (CFG.wpm || 200))) + ' min read';
        fire(ta, 'richtext-count', { words: w, characters: c });
      }, 250);
    }
    /* every change: the textarea follows (what the form submits), autosave and the analysis hear about it */
    function changed() {
      if (S.quiet) return;
      S.touched = true;
      ta.value = getHtml();
      fire(ta, 'richtext-change');
      count();
    }
    function sourceLint(text) {
      var out = [];
      serverIssues(text).slice(0, 20).forEach(function (issue) {
        var needle = issue.replace(/^<|>.*$|\s.*$/g, '');
        var at = text.indexOf(needle.charAt(0) === '<' ? needle : (issue.charAt(0) === '<' ? '<' + needle : needle));
        out.push({ from: Math.max(0, at), to: Math.max(0, at) + Math.max(1, needle.length), severity: 'warning', message: 'Removed when saved (not allowed on the site): ' + issue });
      });
      return out;
    }
    function ensureCm() {
      if (S.cm || !CMX) return S.cm;
      S.cm = CMX.create(srcHost, {
        doc: '', lang: 'html', label: 'Story HTML source', wrap: true, lineNumbers: true, lint: sourceLint,
        onChange: function () { changed(); },
        onBlur: function () { ta.value = getHtml(); fire(ta, 'richtext-blur'); },
        onKey: { 'Escape': function () { if (wrap.classList.contains('is-full')) { toggleFull(false); return true; } return false; } },
        onHistory: function (u, r) { srcTools.undo.disabled = !u; srcTools.redo.disabled = !r; },
        onFormat: function () { formatSource(); return true; },
        onSave: function () { return saveShortcut(); }
      });
      syncToggles();
      return S.cm;
    }
    /* the Wrap and Line numbers buttons show the editor's real settings */
    function syncToggles() {
      if (!S.cm) return;
      srcTools.wrapT.setAttribute('aria-pressed', S.cm.wrap() ? 'true' : 'false');
      srcTools.nums.setAttribute('aria-pressed', S.cm.lineNumbers() ? 'true' : 'false');
    }
    /* a short message that goes away by itself (an error or a question stays) */
    var flashT = 0;
    function flash(msg) { show(msg, 'info'); clearTimeout(flashT); flashT = setTimeout(function () { if (notice.classList.contains('is-info')) show(''); }, 3500); }
    /* Format: only whitespace that does not show may change; otherwise nothing changes and the reason is shown */
    function formatSource() {
      if (!S.cm) return;
      var src = S.cm.getValue(), out;
      if (typeof window.html_beautify !== 'function') { show('Formatting is not available: the formatter did not load. Nothing was changed.', 'error'); return; }
      try { out = beautify(src); } catch (e) { show('The HTML could not be formatted (' + esc(e && e.message || 'formatter error') + '). Nothing was changed.', 'error'); return; }
      if (out === src) { flash('The HTML is already formatted.'); S.cm.focus(); return; }
      if (htmlSignature(out) !== htmlSignature(src)) {
        show('<b>Formatting would change this HTML</b> (its text, spaces between words, or its elements), so nothing was changed. Fix the structure first: the marks in the margin show broken tags.', 'warn');
        return;
      }
      S.cm.transform(out); S.cm.focus();
      flash('Formatted. Undo (Ctrl+Z) restores the previous layout.');
    }
    /* Ctrl+S: the page's own save button (marked data-save-shortcut), with all its checks; never the browser's "Save page" */
    function saveShortcut() {
      var f = ta.form, b = f && f.querySelector('[data-save-shortcut]');
      if (!b || b.disabled) { flash('Ctrl+S has no action on this page: save with its buttons.'); return true; }
      ta.value = getHtml(); S.touched = S.touched || ta.value !== original;
      if (typeof f.requestSubmit === 'function') f.requestSubmit(b); else b.click();
      return true;
    }
    function setModeUi(mode) {
      S.mode = mode; modeInput.value = mode === 'source' ? 'html' : 'visual';
      visHost.hidden = mode !== 'visual'; srcHost.hidden = mode !== 'source';
      Object.keys(srcTools).forEach(function (k) { srcTools[k].hidden = mode !== 'source'; });
      tVis.setAttribute('aria-selected', mode === 'visual' ? 'true' : 'false'); tSrc.setAttribute('aria-selected', mode === 'source' ? 'true' : 'false');
      tVis.tabIndex = mode === 'visual' ? 0 : -1; tSrc.tabIndex = mode === 'source' ? 0 : -1;
      status.querySelector('[data-s=mode]').textContent = mode === 'source' ? 'HTML source' : 'Visual';
    }
    function toSource(silent) {
      if (S.mode === 'source') return;
      if (!ensureCm()) { show('The HTML source editor could not be loaded.', 'error'); return; }
      var html = visualHtml();
      // nothing edited visually since the last switch: the source exactly as it was left
      var text = S.srcLeft !== null && S.visAtSwitch === html ? S.srcLeft : beautify(html);
      var same = text === S.cm.getValue();                            // the same text: the same state (cursor, undo, scroll)
      S.quiet++; S.cm.setValue(text); S.quiet--;
      S.srcAtSwitch = text;
      setModeUi('source');
      syncToggles();
      if (same && S.srcScroll) S.cm.setScrollTop(S.srcScroll);
      ta.value = getHtml();
      if (silent === true) return;                                     // opening a field in HTML source: not an edit
      fire(ta, 'richtext-change');                                     // the mode and the text's form are part of the draft
      setTimeout(function () { S.cm.focus(); }, 0);
    }
    /* a media block or gallery (not editable text) as the last element would leave no place to put the cursor after it:
       an empty paragraph follows it (removed again from the HTML, see fromVisualHtml) */
    function writingLine() {
      var last = S.jodit.editor.lastElementChild;
      if (last && (last.getAttribute('contenteditable') === 'false' || /^(FIGURE|TABLE|HR|PRE|DIV|SECTION|ASIDE|DETAILS)$/.test(last.tagName))) {
        var p = document.createElement('p'); p.appendChild(document.createElement('br'));
        S.jodit.editor.appendChild(p);
        return p;
      }
      return null;
    }
    function loadVisual(html) {
      S.quiet++;
      S.jodit.value = toVisualHtml(html);
      writingLine();
      S.quiet--;
    }
    function toVisual(force) {
      if (S.mode === 'visual') return;
      if (!S.jodit) { show('The visual editor is not available. Keep writing in HTML source.', 'error'); return; }
      var src = S.cm.getValue();
      if (src === S.srcAtSwitch) {                                     // no source edits: the visual editor as it was
        S.srcScroll = S.cm.scrollTop();
        setModeUi('visual'); ta.value = getHtml(); fire(ta, 'richtext-change'); S.jodit.s.focus(); return;
      }
      var prev = S.jodit.value;
      loadVisual(src);
      var doomed = serverIssues(src).join(' ');
      var miss = lost(src, visualHtml()).filter(function (k) {
        var tag = k.split('[')[0], at = (k.match(/\[(.+)\]/) || [])[1];
        return doomed.indexOf('<' + tag + '>') < 0 && !(at && (/^on/.test(at) || doomed.indexOf(tag + ' ' + at + '=') >= 0)) && !(tag === 'iframe' && doomed.indexOf('<iframe> from') >= 0) && !/^(script|object|embed|form|style|link|meta|base)$/.test(tag);
      });
      if (miss.length && !force) {
        S.quiet++; S.jodit.value = prev; S.quiet--;
        show('<b>The visual editor cannot keep some of this HTML:</b> ' + miss.slice(0, 10).map(function (k) { return '<code>' + esc(k) + '</code>'; }).join(' ')
          + '. Switching converts it and those parts are removed. Stay in HTML source to keep them: the story is saved as written, apart from what the security filter removes.', 'warn',
          [{ label: '<i class="fa-solid fa-code" aria-hidden="true"></i>Keep editing HTML', ghost: true, run: function () { show(''); S.cm.focus(); } },
            { label: '<i class="fa-solid fa-eye" aria-hidden="true"></i>Convert and switch', run: function () { show(''); toVisual(true); } }]);
        return;
      }
      show('');
      S.srcLeft = src; S.visAtSwitch = visualHtml(); S.srcScroll = S.cm.scrollTop();
      setModeUi('visual');
      ta.value = getHtml();
      fire(ta, 'richtext-change');
      S.jodit.s.focus();
    }
    function toggleFull(on) {
      on = on === undefined ? !wrap.classList.contains('is-full') : on;
      wrap.classList.toggle('is-full', on); document.documentElement.classList.toggle('ed-lock', on);
      bFull.setAttribute('aria-pressed', on ? 'true' : 'false');
      bFull.innerHTML = on ? '<i class="fa-solid fa-compress" aria-hidden="true"></i><span>Exit full screen</span>' : '<i class="fa-solid fa-expand" aria-hidden="true"></i><span>Full screen</span>';
      bFull.setAttribute('aria-label', on ? 'Exit full screen' : 'Full screen');
      syncOffset();
    }
    function syncOffset() {
      if (!S.jodit) return;
      S.jodit.o.toolbarStickyOffset = headerOffset(wrap);
      S.jodit.e.fire('resize');
    }

    tVis.addEventListener('click', function () { toVisual(false); });
    tSrc.addEventListener('click', function () { toSource(); });
    tabs.addEventListener('keydown', function (e) {
      if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft' && e.key !== 'Home' && e.key !== 'End') return;
      e.preventDefault();
      if (S.mode === 'visual') { toSource(); tSrc.focus(); } else { toVisual(false); if (S.mode === 'visual') tVis.focus(); }
    });
    srcTools.back.addEventListener('click', function () { toVisual(false); });
    srcTools.fmt.addEventListener('click', formatSource);
    srcTools.find.addEventListener('click', function () { if (S.cm) S.cm.find(); });
    srcTools.repl.addEventListener('click', function () { if (S.cm) S.cm.replace(); });
    srcTools.undo.addEventListener('click', function () { if (S.cm) { S.cm.undo(); S.cm.focus(); } });
    srcTools.redo.addEventListener('click', function () { if (S.cm) { S.cm.redo(); S.cm.focus(); } });
    srcTools.undo.disabled = srcTools.redo.disabled = true;
    srcTools.all.addEventListener('click', function () { if (S.cm) S.cm.selectAll(); });
    srcTools.copy.addEventListener('click', function () {
      if (!S.cm) return;
      S.cm.copyAll().then(function (ok) { if (ok) flash('The whole HTML is copied (' + S.cm.getValue().length.toLocaleString() + ' characters).'); else show('Copying was blocked by the browser: use Select all, then Ctrl+C.', 'warn'); });
    });
    srcTools.wrapT.addEventListener('click', function () { if (!S.cm) return; S.cm.setWrap(!S.cm.wrap()); syncToggles(); S.cm.focus(); });
    srcTools.nums.addEventListener('click', function () { if (!S.cm) return; S.cm.setLineNumbers(!S.cm.lineNumbers()); syncToggles(); S.cm.focus(); });
    // Ctrl+S in the visual editor too (HTML source handles it in its own keymap)
    wrap.addEventListener('keydown', function (e) {
      if (e.defaultPrevented || !(e.ctrlKey || e.metaKey) || e.altKey || e.shiftKey || String(e.key).toLowerCase() !== 's') return;
      e.preventDefault(); saveShortcut();
    });
    srcTools.img.addEventListener('click', function () { ctx.image(); });
    srcTools.vid.addEventListener('click', function () { ctx.media(); });
    bFull.addEventListener('click', function () { toggleFull(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && wrap.classList.contains('is-full') && S.mode === 'visual' && !document.querySelector('.ed-dialog, .media-modal.open, .jodit-popup, .jodit-dialog')) toggleFull(false); });
    var resizeT = 0;
    window.addEventListener('resize', function () { clearTimeout(resizeT); resizeT = setTimeout(syncOffset, 100); });
    // the tools show their names when the editor is wide enough, icons only below 900 px (its own width: the page decides it)
    var narrowAt = function (w) { wrap.classList.toggle('ed-narrow', w > 0 && w < 900); };
    if (window.ResizeObserver) new ResizeObserver(function (en) { narrowAt(en[0].contentRect.width); }).observe(wrap);
    narrowAt(wrap.getBoundingClientRect().width);

    /* ---- public contract */
    ta.ridhuGetHtml = getHtml;
    ta.ridhuMode = function () { return S.mode; };
    ta.ridhuCodeEditor = function () { return S.cm; };              // the HTML source editor (RidhuCodeMirror), once opened
    ta.ridhuEditable = function () { return S.mode === 'visual' && S.jodit ? S.jodit.editor : null; };
    ta.ridhuSetHtml = function (html) {
      html = String(html == null ? '' : html);
      if (S.mode === 'source' && S.cm) { S.quiet++; S.cm.setValue(html); S.quiet--; S.srcAtSwitch = null; }
      else if (S.jodit) { loadVisual(html); S.srcLeft = null; }
      ta.value = html; S.touched = true; count();
      fire(ta, 'richtext-change');                                   // the text changed: autosave and the analysis follow
    };
    ta.ridhuInsertHtml = function (html) { insertHere(html); };
    // before every other submit handler; a field nobody edited is sent exactly as it was loaded. "Edited" is also checked
    // against the text itself: Jodit reports typing only after a pause, so Save pressed right after typing would lose it
    if (ta.form) ta.form.addEventListener('submit', function () { sinceLoad(); ta.value = S.touched ? getHtml() : original; }, true);

    /* ---- visual editor helpers */
    var saved = null;
    /* where the cursor was when a dialog opened: a copy of the range, not Jodit's marker elements (those are written into
       the text and would change it while the dialog is open) */
    function remember() {
      saved = null;
      var sel = window.getSelection();
      if (S.jodit && sel && sel.rangeCount && S.jodit.editor.contains(sel.getRangeAt(0).commonAncestorContainer)) saved = sel.getRangeAt(0).cloneRange();
    }
    function insertVisual(html) {
      if (!S.jodit) return;
      S.jodit.s.focus();
      if (saved && S.jodit.editor.contains(saved.commonAncestorContainer)) { try { S.jodit.s.selectRange(saved); } catch (e) {} }
      saved = null;
      S.jodit.s.insertHTML(toVisualHtml(html));
      var line = writingLine();
      // the cursor ends inside the inserted picture or block (after the image): it goes to the line below it, so what
      // is typed next is a new paragraph and not part of the figure
      var sel = window.getSelection(), at = sel && sel.rangeCount ? sel.getRangeAt(0).startContainer : null;
      var el0 = at && (at.nodeType === 1 ? at : at.parentElement);
      var locked = el0 && el0.closest && el0.closest('[contenteditable="false"]');   // inside a media block: never stay
      var inside = !locked && el0 && el0.closest && el0.closest('figcaption, td, th');   // a caption or a new table's first cell: stay
      var block = locked || (!inside && el0 && el0.closest && el0.closest('figure, hr'));
      if (block && S.jodit.editor.contains(block)) {
        while (block.parentElement && block.parentElement !== S.jodit.editor) block = block.parentElement;
        var nx = block.nextElementSibling;
        if (!nx || nx.getAttribute('contenteditable') === 'false' || /^(FIGURE|TABLE|HR)$/.test(nx.tagName)) {
          nx = document.createElement('p'); nx.appendChild(document.createElement('br')); block.parentNode.insertBefore(nx, block.nextSibling);
        }
        try { var r = document.createRange(); r.setStart(nx, 0); r.collapse(true); S.jodit.s.selectRange(r); } catch (e) {}
      } else if (line && !inside) {                                      // a media block at the end: write below it
        try { var r2 = document.createRange(); r2.setStart(line, 0); r2.collapse(true); S.jodit.s.selectRange(r2); } catch (e) {}
      }
      S.jodit.synchronizeValues();
      changed();
    }
    /* new content goes where the cursor was in the active mode: CodeMirror keeps its selection while a dialog is open */
    function insertHere(html) {
      if (S.mode === 'source' && S.cm) { S.cm.insert(html); return; }
      insertVisual(html);
    }
    var imgTarget = null;
    var ctx = {
      wrap: wrap,
      notice: function (m, k) { show(m, k); },
      insert: insertVisual,
      currentImage: function () { return imgTarget; },
      image: function (node) {
        if (openDialogs) return;                                     // one dialog at a time (a double click opens one)
        var cur = node && S.mode === 'visual' ? readImage(node) : null;
        remember();
        imageDialog(cur, function (html) {
          if (cur && cur.node && S.jodit.editor.contains(cur.node)) {
            var t = document.createElement('template'); t.innerHTML = toVisualHtml(html);
            cur.node.replaceWith(t.content);
            S.jodit.synchronizeValues(); changed();
          } else { insertHere(html); }
        });
      },
      removeImage: function () {
        var n = imgTarget && (imgTarget.closest('figure.gallery > figure') || imgTarget.closest('figure.image') || imgTarget);
        if (n && S.jodit.editor.contains(n)) { n.remove(); S.jodit.synchronizeValues(); changed(); }
      },
      media: function (fig) {
        if (openDialogs) return;
        var cur = fig && S.jodit && S.mode === 'visual' && S.jodit.editor.contains(fig) ? readMedia(fig) : null;
        remember();
        mediaDialog(cur, function (html) {
          if (cur && S.jodit.editor.contains(cur.node)) {
            var t = document.createElement('template'); t.innerHTML = toVisualHtml(html);
            cur.node.replaceWith(t.content); S.jodit.synchronizeValues(); changed();
          } else { insertHere(html); }
        }, cur ? function () { if (S.jodit.editor.contains(cur.node)) { cur.node.remove(); S.jodit.synchronizeValues(); changed(); } } : null);
      },
      gallery: function (fig) {
        if (openDialogs) return;
        var cur = fig ? readGallery(fig) : null;
        remember();
        galleryDialog(cur, function (html) {
          if (cur && S.jodit.editor.contains(cur.node)) {
            var t = document.createElement('template'); t.innerHTML = toVisualHtml(html);
            cur.node.replaceWith(t.content); S.jodit.synchronizeValues(); changed();
          } else { insertVisual(html); }
        });
      }
    };

    var original = ta.value;
    try {
      if (!J) throw new Error('Jodit is not loaded');
      S.jodit = J.make(ta, joditOptions(ctx));
      visHost.classList.add('has-jodit');
      loadVisual(original);
      S.jodit.events.on('change', function () { changed(); });
      S.jodit.events.on('blur', function () { ta.value = getHtml(); fire(ta, 'richtext-blur'); });
      S.jodit.events.on('click', function (e) { var t = e && e.target; imgTarget = t && t.tagName === 'IMG' ? t : (t && t.closest && t.closest('figure.image') ? t.closest('figure.image').querySelector('img') : imgTarget); });
      S.jodit.events.on('dblclick', function (e) {
        var t = e && e.target;
        var gal = t && t.closest && t.closest('figure.gallery');
        if (gal && S.jodit.editor.contains(gal)) { ctx.gallery(gal); return false; }
        var med = t && t.closest && t.closest('figure.media');
        if (med && S.jodit.editor.contains(med)) { ctx.media(med); return false; }
        if (t && (t.tagName === 'IMG' || (t.closest && t.closest('figure.image')))) { imgTarget = t.tagName === 'IMG' ? t : t.closest('figure.image').querySelector('img'); ctx.image(imgTarget); return false; }
      });
      S.jodit.editor.classList.add('rt-content');                      // the site's typography (assets/css/typography.css)
      // the editing area is a multi-line text box (a label on a plain div is not allowed: ARIA 1.2)
      S.jodit.editor.setAttribute('role', 'textbox'); S.jodit.editor.setAttribute('aria-multiline', 'true');
      S.jodit.editor.setAttribute('aria-label', ta.labels && ta.labels[0] ? ta.labels[0].textContent.trim() : 'Story text');
      // stored HTML the visual editor would rewrite (legacy markup, custom blocks): open in source mode instead
      var miss = original.trim() ? lost(original, visualHtml()).filter(function (k) { return !/^(script|object|embed|form|style)$/.test(k.split('[')[0]) && !/\[on/.test(k); }) : [];
      // the field asks to open in HTML source (data-mode="html": the mode it was last saved in), or stored HTML the
      // visual editor would rewrite (legacy markup, custom blocks): open in source mode, with the text exactly as stored
      var wantSource = ta.getAttribute('data-mode') === 'html';
      if ((miss.length || wantSource) && CMX) {
        S.srcLeft = null; toSource(true);
        S.quiet++; S.cm.setValue(original); S.quiet--; S.srcAtSwitch = null;   // returning to visual checks what it would change
        if (miss.length && !wantSource) show('<b>Opened in HTML source</b> because this text contains markup the visual editor would change: ' + miss.slice(0, 8).map(function (k) { return '<code>' + esc(k) + '</code>'; }).join(' ') + '. Nothing has been changed.', 'info');
      }
    } catch (e) {
      if (window.console) console.error(e);
      // the visual editor failed to start: the HTML source editor keeps writing possible
      S.jodit = null; tVis.disabled = true; ta.hidden = true;
      if (ensureCm()) { S.quiet++; S.cm.setValue(original); S.quiet--; setModeUi('source'); show('The visual editor could not start. You can keep writing in HTML source.', 'error'); }
      else { ta.hidden = false; visHost.hidden = false; show('The editor could not start. You can keep writing in the plain text box.', 'error'); }
    }
    ta.value = original;                                               // starting the editor never rewrites the field
    S.base = S.jodit ? visualHtml() : null;                            // the visual text as shown at load: what "unedited" means
    count();
    ta.ridhuReady = true;
    fire(ta, 'richtext-ready');
  }

  document.querySelectorAll('textarea[data-richtext]').forEach(init);
  window.RidhuEditor = { init: init, inert: inert, lost: lost, serverIssues: serverIssues, beautify: beautify };
})();
