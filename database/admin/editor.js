/* Ridhu CMS: article editor (CKEditor 5 visual mode + CodeMirror HTML source mode). Loaded by includes/foot.php when $adminRichText is set. */
(function(){
  var CK = window.CKEDITOR, CFG = window.RIDHU_EDITOR || {};
  if (!CK || !CK.ClassicEditor) return;
  var CSRF = CFG.csrf || '';
  function MediaUpload(editor){
    editor.plugins.get('FileRepository').createUploadAdapter = function(loader){
      return {
        upload: function(){
          return loader.file.then(function(file){
            return new Promise(function(resolve, reject){
              var data = new FormData(); data.append('file', file);
              var ht = document.getElementById('f-title'); if (ht && ht.value.trim()) { data.append('hint', ht.value.trim()); }   // descriptive file name
              var xhr = new XMLHttpRequest();
              xhr.open('POST', CFG.upload || 'media-upload.php', true);
              xhr.setRequestHeader('X-CSRF', CSRF);
              xhr.responseType = 'json';
              xhr.onload = function(){
                var r = xhr.response || {};
                if (xhr.status >= 200 && xhr.status < 300 && r.url) resolve({ default: r.url });
                else reject((r.error && r.error.message) || 'Upload failed');
              };
              xhr.onerror = function(){ reject('Upload failed'); };
              xhr.send(data);
            });
          });
        },
        abort: function(){}
      };
    };
  }

  /* ImageWidth — lets an image carry a CSS width (%), rendered as an inline
     style on the <figure> (block) or <img> (inline). No build plugin needed;
     the size buttons below the editor drive it. */
  function ImageWidth(editor){
    var schema = editor.model.schema;
    ['imageBlock','imageInline'].forEach(function(n){
      if (schema.isRegistered(n)) schema.extend(n, { allowAttributes: ['dataWidth'] });
    });
    function imgOf(v){
      if (!v) return null;
      if (v.is && v.is('element','img')) return v;
      if (v.getChildren) { for (var c of v.getChildren()){ var r = imgOf(c); if (r) return r; } }
      return null;
    }
    function downcast(evt, data, api){
      if (!api.consumable.consume(data.item, evt.name)) return;
      var w = data.attributeNewValue, writer = api.writer;
      var viewEl = api.mapper.toViewElement(data.item);
      if (!viewEl) return;
      var target = data.item.is('element','imageInline') ? (imgOf(viewEl) || viewEl) : viewEl;
      if (w) writer.setStyle('width', w, target); else writer.removeStyle('width', target);
    }
    ['editingDowncast','dataDowncast'].forEach(function(p){
      editor.conversion.for(p).add(function(d){
        d.on('attribute:dataWidth:imageBlock', downcast, { priority:'low' });
        d.on('attribute:dataWidth:imageInline', downcast, { priority:'low' });
      });
    });
    editor.conversion.for('upcast').add(function(d){
      function up(evt, data, api){
        var w = data.viewItem.getStyle && data.viewItem.getStyle('width');
        if (!w || !data.modelRange) return;
        for (var it of data.modelRange.getItems()){
          if (it.is('element','imageBlock') || it.is('element','imageInline')){
            if (schema.checkAttribute(it, 'dataWidth')) api.writer.setAttribute('dataWidth', w, it);
            break;
          }
        }
      }
      d.on('element:figure', up, { priority:'low' });
      d.on('element:img', up, { priority:'low' });
    });
  }
  function selectedImage(editor){
    var el = editor.model.document.selection.getSelectedElement();
    return el && (el.is('element','imageBlock') || el.is('element','imageInline')) ? el : null;
  }
  /* batch (optional): reuse one batch while dragging/sliding so it is a single undo step */
  function setImageWidth(editor, w, batch){
    var el = selectedImage(editor); if (!el) return;
    var fn = function(writer){ if (w) writer.setAttribute('dataWidth', w, el); else writer.removeAttribute('dataWidth', el); };
    if (batch) editor.model.enqueueChange(batch, fn); else editor.model.change(fn);
  }

  /* ---------------------------------------------------------------------------
     Editor set-up: CKEditor 5 (visual) + CodeMirror 5 (HTML source), one textarea.
     The textarea is what the form submits. In source mode its value is the raw HTML
     (the server sanitises it with HTML Purifier either way).
     --------------------------------------------------------------------------- */
  var ALLOWED_TAGS = {}, ALLOWED_ATTR = {}, ALLOWED_CSS = {};
  (CFG.elements || []).forEach(function(t){ ALLOWED_TAGS[t] = 1; });
  (CFG.attributes || []).forEach(function(a){ ALLOWED_ATTR[a] = 1; });
  (CFG.css || []).forEach(function(p){ ALLOWED_CSS[p] = 1; });
  ALLOWED_TAGS.oembed = 1; ALLOWED_TAGS.iframe = 1;   // media embeds: kept when the provider is trusted (checked on the server)
  var FRAME_HOSTS = CFG.frames || [];
  function trustedFrame(src){
    var m = String(src || '').match(/^(?:https?:)?\/\/([^\/?#:]+)/i); if (!m) return false;
    var h = m[1].toLowerCase();
    return FRAME_HOSTS.some(function(a){ return h === a || h.slice(-(a.length + 1)) === '.' + a; });
  }
  var FRAME_RE = new RegExp('^https://([a-z0-9-]+\\.)*(' + FRAME_HOSTS.map(function(h){ return h.replace(/[.]/g, '\\.'); }).join('|') + ')/', 'i');

  var P = CK;
  var plugins = [P.Essentials, P.Paragraph, P.Heading, P.Bold, P.Italic, P.Underline, P.Strikethrough, P.Subscript, P.Superscript,
    P.Code, P.RemoveFormat, P.Link, P.AutoLink, P.List, P.Indent, P.BlockQuote, P.Alignment, P.HorizontalLine, P.CodeBlock,
    P.Image, P.ImageCaption, P.ImageStyle, P.ImageToolbar, P.ImageUpload, P.ImageInsert, P.ImageTextAlternative,
    P.Table, P.TableToolbar, P.TableCaption, P.MediaEmbed, P.PasteFromOffice, P.Autoformat, P.TextTransformation,
    P.FindAndReplace, P.WordCount, P.GeneralHtmlSupport, P.SelectAll, P.AccessibilityHelp].filter(Boolean);

  /* Height of the admin header that stays at the top of the window (.topbar, position: sticky). CKEditor keeps its
     sticky toolbar and its balloons (link, image, table) below this line (ui.viewportOffset), so they never cover the
     header, the account and notification menus, or the breadcrumbs under them. In full screen the editor covers the
     header, so the offset is 0. */
  function headerOffset(wrap){
    if (wrap && wrap.classList.contains('is-full')) return 0;
    var bar = document.querySelector('.topbar');
    if (!bar) return 0;
    var pos = getComputedStyle(bar).position;
    return pos === 'sticky' || pos === 'fixed' ? Math.round(bar.getBoundingClientRect().height) : 0;
  }
  /* Phones: one toolbar row; buttons that do not fit go in CKEditor's own "Show more items" menu. Wider screens keep
     every button visible and let the toolbar wrap. */
  var NARROW = window.matchMedia ? window.matchMedia('(max-width: 767px)') : { matches: false };

  function config(counter, wrap){
    return {
      licenseKey: 'GPL',
      ui: { viewportOffset: { top: headerOffset(wrap) } },
      plugins: plugins,
      extraPlugins: [MediaUpload, ImageWidth],
      toolbar: { items: ['undo','redo','|','heading','|','bold','italic','underline','strikethrough','subscript','superscript','code','removeFormat','|',
        'link','bulletedList','numberedList','outdent','indent','blockQuote','alignment','|',
        'insertImage','insertTable','mediaEmbed','horizontalLine','codeBlock','|','findAndReplace'], shouldNotGroupWhenFull: !NARROW.matches },
      heading: { options: [
        { model:'paragraph', title:'Paragraph', class:'ck-heading_paragraph' },
        { model:'heading2', view:'h2', title:'Heading 2', class:'ck-heading_heading2' },
        { model:'heading3', view:'h3', title:'Heading 3', class:'ck-heading_heading3' },
        { model:'heading4', view:'h4', title:'Heading 4', class:'ck-heading_heading4' }
      ] },
      alignment: { options: ['left', 'center', 'right', 'justify'] },
      codeBlock: { languages: [ { language:'plaintext', label:'Plain text' }, { language:'html', label:'HTML' }, { language:'css', label:'CSS' },
        { language:'javascript', label:'JavaScript' }, { language:'php', label:'PHP' }, { language:'json', label:'JSON' }, { language:'bash', label:'Shell' } ] },
      image: { toolbar: ['toggleImageCaption','imageTextAlternative','|','imageStyle:inline','imageStyle:block','imageStyle:side'], insert: { integrations: ['upload', 'url'] } },
      table: { contentToolbar: ['tableColumn','tableRow','mergeTableCells','toggleTableCaption'] },
      link: { addTargetToExternalLinks: true, defaultProtocol: 'https://' },
      mediaEmbed: { previewsInData: false, extraProviders: [
        { name: 'x-twitter', url: /^(?:www\.)?x\.com\/\S+/ },
        { name: 'generic', url: /^\S+/ }   // any URL; rendered server-side or as a link
      ] },
      /* Keep the HTML the site allows (same list as the server) even where CKEditor has no feature for it. */
      htmlSupport: {
        allow: [
          { name: /^(p|h[2-6]|blockquote|ul|ol|li|figure|figcaption|table|thead|tbody|tfoot|tr|th|td|caption|pre|code|div|span|a|img|hr|sub|sup|strong|em|u|s)$/,
            classes: true, attributes: { id: true, title: true, scope: true, colspan: true, rowspan: true, loading: true, decoding: true } },
          { name: 'iframe', attributes: { src: FRAME_RE, width: true, height: true, title: true, allow: true, allowfullscreen: true, frameborder: true } }
        ],
        disallow: [ { name: /.*/, attributes: /^on/i }, { name: /.*/, attributes: { href: /^\s*(javascript|vbscript|data):/i, src: /^\s*(javascript|vbscript):/i } } ]
      },
      wordCount: { onUpdate: function(s){ counter(s.words, s.characters); } }
    };
  }

  /* Tags and attributes the visual editor or the server would drop, as "tag" / "tag[attr]" keys with counts. */
  function inventory(html){
    var doc = new DOMParser().parseFromString('<body>' + html + '</body>', 'text/html'), out = {};
    var alias = { b: 'strong', i: 'em', strike: 's', del: 's' };
    doc.body.querySelectorAll('*').forEach(function(n){
      var t = n.tagName.toLowerCase(); t = alias[t] || t;
      out[t] = (out[t] || 0) + 1;
      Array.prototype.forEach.call(n.attributes, function(a){
        var k = t + '[' + a.name.toLowerCase() + ']';
        if (/^(target|rel|data-.*|contenteditable|spellcheck)$/.test(a.name)) return;
        out[k] = (out[k] || 0) + 1;
      });
    });
    return out;
  }
  function lost(before, after){
    var a = inventory(before), b = inventory(after), miss = [];
    Object.keys(a).forEach(function(k){
      if ((b[k] || 0) >= a[k]) return;
      if (/^(br|p|figure|span)$/.test(k) || /\[(style|width|height)\]$/.test(k)) return;   // normalised, not lost
      miss.push(k);
    });
    return miss;
  }
  /* What the server's allow-list will remove: unknown tags, attributes, event handlers, unsafe URLs. */
  function serverIssues(html){
    var doc = new DOMParser().parseFromString('<body>' + html + '</body>', 'text/html'), out = {};
    doc.body.querySelectorAll('*').forEach(function(n){
      var t = n.tagName.toLowerCase();
      if (t === 'h1') return;   // converted to h2
      if (!ALLOWED_TAGS[t]) { out['<' + t + '>'] = 1; return; }
      Array.prototype.forEach.call(n.attributes, function(a){
        var an = a.name.toLowerCase();
        if (/^on/.test(an)) { out[an + ' (event handler)'] = 1; return; }
        if ((an === 'href' || an === 'src') && /^\s*(javascript|vbscript|data):/i.test(a.value)) { out[an + '="' + a.value.slice(0, 16) + '…"'] = 1; return; }
        if (t === 'iframe') { if (an === 'src' && !trustedFrame(a.value)) out['<iframe> from ' + (String(a.value).replace(/^https?:\/\//, '').split('/')[0] || 'unknown host')] = 1; return; }
        if (t === 'oembed') return;
        if (!ALLOWED_ATTR['*.' + an] && !ALLOWED_ATTR[t + '.' + an] && !/^data-/.test(an)) out[t + ' ' + an + '=""'] = 1;
      });
    });
    return Object.keys(out);
  }
  function beautify(html){
    if (typeof window.html_beautify !== 'function') return html;
    return window.html_beautify(html, { indent_size: 2, wrap_line_length: 0, preserve_newlines: true, max_preserve_newlines: 1, end_with_newline: false,
      inline: ['a','abbr','b','code','em','i','s','small','span','strong','sub','sup','u','br','img'], content_unformatted: ['pre'] });
  }
  function words(text){ var m = String(text || '').trim().match(/\S+/g); return m ? m.length : 0; }
  function plainOf(html){ var t = document.createElement('template'); t.innerHTML = html; return t.content.textContent || ''; }   // <template> is inert: no image loads or event handlers run

  function el(tag, attrs, html){
    var n = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function(k){ if (k === 'class') n.className = attrs[k]; else n.setAttribute(k, attrs[k]); });
    if (html != null) n.innerHTML = html;
    return n;
  }

  document.querySelectorAll('textarea[data-richtext]').forEach(function(ta){
    if (ta.dataset.richtextReady) return;   /* never two editors (two toolbars) on one field */
    ta.dataset.richtextReady = '1';
    var wrap = el('div', { 'class': 'ed' });
    ta.parentNode.insertBefore(wrap, ta);
    var bar = el('div', { 'class': 'ed-bar' });
    var tabs = el('div', { 'class': 'ed-tabs', role: 'tablist', 'aria-label': 'Editor mode' });
    var tVis = el('button', { type: 'button', role: 'tab', 'aria-selected': 'true', 'class': 'ed-tab' }, '<i class="fa-solid fa-eye" aria-hidden="true"></i>Visual');
    var tSrc = el('button', { type: 'button', role: 'tab', 'aria-selected': 'false', 'class': 'ed-tab' }, '<i class="fa-solid fa-code" aria-hidden="true"></i>HTML source');
    tabs.appendChild(tVis); tabs.appendChild(tSrc);
    var tools = el('div', { 'class': 'ed-tools' });
    var bFmt = el('button', { type: 'button', 'class': 'ed-tool', title: 'Format HTML', hidden: '' }, '<i class="fa-solid fa-align-left" aria-hidden="true"></i><span>Format</span>');
    var bFind = el('button', { type: 'button', 'class': 'ed-tool', title: 'Find (Ctrl+F)', hidden: '' }, '<i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><span>Find</span>');
    var bRepl = el('button', { type: 'button', 'class': 'ed-tool', title: 'Replace (Shift+Ctrl+F)', hidden: '' }, '<i class="fa-solid fa-right-left" aria-hidden="true"></i><span>Replace</span>');
    var bWrap = el('button', { type: 'button', 'class': 'ed-tool', title: 'Wrap long lines', 'aria-pressed': 'true', hidden: '' }, '<i class="fa-solid fa-text-width" aria-hidden="true"></i><span>Wrap</span>');
    var bFull = el('button', { type: 'button', 'class': 'ed-tool', title: 'Full screen (Esc to exit)', 'aria-pressed': 'false' }, '<i class="fa-solid fa-expand" aria-hidden="true"></i><span>Full screen</span>');
    [bFmt, bFind, bRepl, bWrap, bFull].forEach(function(b){ tools.appendChild(b); });
    bar.appendChild(tabs); bar.appendChild(tools);
    wrap.appendChild(bar);
    var notice = el('div', { 'class': 'ed-notice', role: 'status', 'aria-live': 'polite', hidden: '' });
    wrap.appendChild(notice);
    var visHost = el('div', { 'class': 'ed-visual' });
    var srcHost = el('div', { 'class': 'ed-source', hidden: '' });
    wrap.appendChild(visHost); wrap.appendChild(srcHost);
    visHost.appendChild(ta);
    var status = el('div', { 'class': 'ed-status', 'aria-live': 'off' }, '<span data-s="mode">Visual</span><span data-s="words">0 words</span><span data-s="chars">0 characters</span><span data-s="read">1 min read</span>');
    wrap.appendChild(status);
    var mode = 'visual', cm = null, editor = null;
    var modeInput = el('input', { type: 'hidden', name: ta.name + '_mode', value: 'visual' });
    wrap.appendChild(modeInput);

    function setCount(w, c){
      status.querySelector('[data-s=words]').textContent = w.toLocaleString() + ' word' + (w === 1 ? '' : 's');
      status.querySelector('[data-s=chars]').textContent = c.toLocaleString() + ' characters';
      status.querySelector('[data-s=read]').textContent = Math.max(1, Math.ceil(w / (CFG.wpm || 200))) + ' min read';
      ta.dispatchEvent(new CustomEvent('richtext-count', { bubbles: true, detail: { words: w, characters: c } }));
    }
    function show(msg, kind, actions){
      notice.hidden = !msg; notice.className = 'ed-notice' + (kind ? ' is-' + kind : '');
      notice.innerHTML = '';
      if (!msg) return;
      var p = el('p', null); p.innerHTML = msg; notice.appendChild(p);
      if (actions) { var row = el('div', { 'class': 'ed-notice-act' }); actions.forEach(function(a){ var b = el('button', { type: 'button', 'class': 'btn sm' + (a.ghost ? ' ghost' : '') }, a.label); b.addEventListener('click', a.run); row.appendChild(b); }); notice.appendChild(row); }
    }
    function esc(s){ return String(s).replace(/[&<>"]/g, function(c){ return { '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;' }[c]; }); }
    function lintSource(){
      if (!cm) return;
      var issues = serverIssues(cm.getValue());
      if (issues.length) show('<b>Will be removed when saved</b> (not allowed on the site): ' + issues.slice(0, 12).map(function(i){ return '<code>' + esc(i) + '</code>'; }).join(' ') + (issues.length > 12 ? ' …' : ''), 'warn');
      else if (notice.classList.contains('is-warn')) show('');
    }
    function ensureCm(){
      if (cm || !window.CodeMirror) return cm;
      cm = window.CodeMirror(srcHost, {
        mode: 'htmlmixed', lineNumbers: true, lineWrapping: true, indentUnit: 2, tabSize: 2, styleActiveLine: true,
        matchTags: { bothTags: true }, autoCloseTags: true, viewportMargin: 50,
        extraKeys: { 'Ctrl-F': 'find', 'Cmd-F': 'find', 'Shift-Ctrl-F': 'replace', 'Shift-Cmd-Alt-F': 'replace', 'Alt-G': 'jumpToLine',
          'Esc': function(){ if (wrap.classList.contains('is-full')) toggleFull(false); }, 'Tab': function(c){ c.execCommand('indentMore'); }, 'Shift-Tab': function(c){ c.execCommand('indentLess'); } }
      });
      cm.getInputField().setAttribute('aria-label', 'Story HTML source');
      cm.getInputField().setAttribute('aria-multiline', 'true');
      var tmr;
      cm.on('change', function(){
        ta.value = cm.getValue();
        var tx = plainOf(ta.value); setCount(words(tx), tx.replace(/\s+/g, ' ').trim().length);
        clearTimeout(tmr); tmr = setTimeout(lintSource, 400);
      });
      return cm;
    }
    function toSource(){
      if (mode === 'source') return;
      var html = editor ? editor.getData() : ta.value;
      ensureCm(); if (!cm) { show('The HTML source editor could not be loaded.', 'error'); return; }
      cm.setValue(beautify(html)); cm.clearHistory();
      mode = 'source'; modeInput.value = 'html';
      visHost.hidden = true; srcHost.hidden = false;
      [bFmt, bFind, bRepl, bWrap].forEach(function(b){ b.hidden = false; });
      tVis.setAttribute('aria-selected', 'false'); tSrc.setAttribute('aria-selected', 'true');
      status.querySelector('[data-s=mode]').textContent = 'HTML source';
      setTimeout(function(){ cm.refresh(); cm.focus(); lintSource(); }, 0);
    }
    function applyVisual(){
      mode = 'visual'; modeInput.value = 'visual';
      visHost.hidden = false; srcHost.hidden = true;
      [bFmt, bFind, bRepl, bWrap].forEach(function(b){ b.hidden = true; });
      tVis.setAttribute('aria-selected', 'true'); tSrc.setAttribute('aria-selected', 'false');
      status.querySelector('[data-s=mode]').textContent = 'Visual';
      editor.editing.view.focus();
    }
    function toVisual(force){
      if (mode === 'visual' || !editor) return;
      var src = cm.getValue(), prev = editor.getData();
      editor.setData(src);
      // Markup the security filter removes anyway is not "lost" by switching; only warn about the rest.
      var doomed = serverIssues(src).join(' ');
      var miss = lost(src, editor.getData()).filter(function(k){
        var tag = k.split('[')[0], at = (k.match(/\[(.+)\]/) || [])[1];
        return doomed.indexOf('<' + tag + '>') < 0 && !(at && (/^on/.test(at) || doomed.indexOf(tag + ' ' + at + '=') >= 0)) && !(tag === 'iframe' && doomed.indexOf('<iframe> from') >= 0);
      });
      if (miss.length && !force) {
        editor.setData(prev);
        show('<b>The visual editor cannot keep some of this HTML:</b> ' + miss.slice(0, 10).map(function(k){ return '<code>' + esc(k) + '</code>'; }).join(' ')
          + '. Switching converts it and those parts are removed. Stay in HTML source to keep them: the story is saved as written, apart from what the security filter removes.', 'warn',
          [ { label: '<i class="fa-solid fa-code" aria-hidden="true"></i>Keep editing HTML', ghost: true, run: function(){ show(''); cm.focus(); } },
            { label: '<i class="fa-solid fa-eye" aria-hidden="true"></i>Convert and switch', run: function(){ show(''); toVisual(true); } } ]);
        return;
      }
      show('');
      ta.value = editor.getData();
      applyVisual();
    }
    function toggleFull(on){
      on = on === undefined ? !wrap.classList.contains('is-full') : on;
      wrap.classList.toggle('is-full', on); document.documentElement.classList.toggle('ed-lock', on);
      bFull.setAttribute('aria-pressed', on ? 'true' : 'false');
      bFull.innerHTML = on ? '<i class="fa-solid fa-compress" aria-hidden="true"></i><span>Exit full screen</span>' : '<i class="fa-solid fa-expand" aria-hidden="true"></i><span>Full screen</span>';
      if (cm) setTimeout(function(){ cm.refresh(); }, 0);
      syncOffset();
    }
    /* the toolbar's top limit follows the header (its height changes with the layout) and full screen */
    function syncOffset(){
      if (!editor || !editor.ui) return;
      var top = headerOffset(wrap);
      if (!editor.ui.viewportOffset || editor.ui.viewportOffset.top !== top) { editor.ui.viewportOffset = { top: top }; }
      editor.ui.update();   /* re-place the sticky toolbar and any open balloon now, not on the next scroll */
    }
    var syncTimer = 0;
    window.addEventListener('resize', function(){ clearTimeout(syncTimer); syncTimer = setTimeout(syncOffset, 100); });
    tVis.addEventListener('click', function(){ toVisual(false); });
    tSrc.addEventListener('click', toSource);
    tabs.addEventListener('keydown', function(e){ if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') { e.preventDefault(); (mode === 'visual' ? tSrc : tVis).click(); (mode === 'visual' ? tVis : tSrc).focus(); } });
    bFmt.addEventListener('click', function(){ if (cm) { var c = cm.getCursor(); cm.setValue(beautify(cm.getValue())); cm.setCursor(c); cm.focus(); } });
    bFind.addEventListener('click', function(){ if (cm) { cm.focus(); cm.execCommand('find'); } });
    bRepl.addEventListener('click', function(){ if (cm) { cm.focus(); cm.execCommand('replace'); } });
    bWrap.addEventListener('click', function(){ if (!cm) return; var on = !cm.getOption('lineWrapping'); cm.setOption('lineWrapping', on); bWrap.setAttribute('aria-pressed', on ? 'true' : 'false'); });
    bFull.addEventListener('click', function(){ toggleFull(); });
    document.addEventListener('keydown', function(e){ if (e.key === 'Escape' && wrap.classList.contains('is-full') && mode === 'visual') toggleFull(false); });

    var original = ta.value;
    CK.ClassicEditor.create(ta, config(setCount, wrap)).then(function(ed){
      editor = ed;
      syncOffset();
      ta.ridhuGetHtml = function(){ return mode === 'source' && cm ? cm.getValue() : editor.getData(); };   /* live SEO analysis reads unsaved text */
      /* replace the whole text (recovery of an autosaved working copy, collab.js); both modes */
      ta.ridhuSetHtml = function(html){ if (mode === 'source' && cm) { cm.setValue(String(html || '')); } else { editor.setData(String(html || '')); } ta.value = String(html || ''); };
      /* insert HTML at the cursor (Article experience → Read Also card); works in both modes */
      ta.ridhuInsertHtml = function(html){
        if (mode === 'source' && cm) { cm.replaceSelection(html); cm.focus(); return; }
        editor.model.change(function(){ editor.model.insertContent(editor.data.toModel(editor.data.processor.toView(html))); });
        editor.editing.view.focus();
      };
      if (ta.form) ta.form.addEventListener('submit', function(){
        if (mode === 'source' && cm) ta.value = cm.getValue(); else editor.updateSourceElement();
      });
      attachEmbedTool(editor);
      attachSizeTool(editor);
      editor.model.document.on('change:data', function(){ ta.dispatchEvent(new CustomEvent('richtext-change', { bubbles: true })); });
      /* CKEditor's built-in video previews come without a title: give screen readers a name for each frame */
      (function(root){
        if (!root || !window.MutationObserver) return;
        var name = function(){ root.querySelectorAll('iframe:not([title])').forEach(function(f){ f.setAttribute('title', 'Embedded media preview'); }); };
        new MutationObserver(name).observe(root, { childList: true, subtree: true }); name();
      })(editor.ui.view.editable && editor.ui.view.editable.element);
      attachResizeHandles(editor);
      editor.ui.focusTracker.on('change:isFocused', function(evt, name, focused){
        if (focused) return;
        editor.updateSourceElement();
        ta.dispatchEvent(new CustomEvent('richtext-blur', { bubbles: true }));
      });
      // Stored HTML the visual editor would rewrite (legacy markup, embeds, custom blocks): open in source mode instead.
      var miss = original.trim() ? lost(original, editor.getData()) : [];
      if (miss.length) {
        toSource(); cm.setValue(beautify(original)); cm.clearHistory();
        show('<b>Opened in HTML source</b> because this story contains markup the visual editor would change: ' + miss.slice(0, 8).map(function(k){ return '<code>' + esc(k) + '</code>'; }).join(' ') + '. Nothing has been changed.', 'info');
        cm.on('change', function(){ ta.dispatchEvent(new CustomEvent('richtext-change', { bubbles: true })); });
      }
      ta.ridhuReady = true;
      ta.dispatchEvent(new CustomEvent('richtext-ready', { bubbles: true }));
    }).catch(function(e){
      console.error(e);
      // The editor failed to start: fall back to the HTML source editor so writing is never blocked.
      visHost.hidden = true; ta.hidden = true; tVis.disabled = true;
      ensureCm(); if (cm) { mode = 'source'; modeInput.value = 'html'; srcHost.hidden = false; cm.setValue(original); [bFmt, bFind, bRepl, bWrap].forEach(function(b){ b.hidden = false; }); }
      show('The visual editor could not start. You can keep writing in HTML source.', 'error');
    });
  });

  /* "Embed code" helper — paste a platform embed snippet (YouTube / X / Instagram /
     TikTok / Facebook …); the media URL is extracted and inserted via MediaEmbed. */
  function urlFromEmbed(code){
    code = String(code || '').trim();
    if (/^https?:\/\/\S+$/i.test(code)) return code;                                  // plain URL
    var m = code.match(/<iframe[^>]*\bsrc\s*=\s*["']?([^"'\s>]+)/i); if (m) return m[1];  // iframe embeds
    m = code.match(/data-instgrm-permalink\s*=\s*["']([^"'?]+)/i); if (m) return m[1];    // instagram
    m = code.match(/\bcite\s*=\s*["'](https?:\/\/[^"']+)/i); if (m) return m[1];          // tiktok
    m = code.match(/href\s*=\s*["'](https?:\/\/(?:www\.)?(?:twitter\.com|x\.com)\/[^"']+\/status\/[^"']+)/i);
    if (m) return m[1];                                                                   // twitter/x
    m = code.match(/https?:\/\/[^\s"'<>]+/i); return m ? m[0] : null;                     // fallback: first URL
  }
  function embedDialog(onInsert){
    var ov = document.createElement('div');
    ov.className = 'ed-dialog';
    ov.innerHTML =
      '<div class="ed-dialog-box">' +
      '<h2 class="ed-dialog-h" id="embedTitle">Embed code</h2>' +
      '<p class="hint" id="embedHelp">Paste an embed code or a link from YouTube, X (Twitter), Instagram, TikTok or Facebook.</p>' +
      '<label class="sr-only" for="embedCode">Embed code or link</label>' +
      '<textarea id="embedCode" rows="6" aria-describedby="embedHelp embedErr" placeholder=\'<iframe src="https://www.youtube.com/embed/…"></iframe>\'></textarea>' +
      '<p class="ed-dialog-err" id="embedErr" role="alert"></p>' +
      '<div class="ed-dialog-act">' +
      '<button type="button" class="btn ghost" data-x><i class="fa-solid fa-xmark" aria-hidden="true"></i>Cancel</button>' +
      '<button type="button" class="btn" data-ok><i class="fa-solid fa-check" aria-hidden="true"></i>Insert</button>' +
      '</div></div>';
    var ta = ov.querySelector('textarea'), err = ov.querySelector('#embedErr');
    function close(){ RidhuDialog.close(ov); }
    RidhuDialog.open(ov, { labelledby: 'embedTitle', focus: '#embedCode', onClose: function(){ setTimeout(function(){ ov.remove(); }, 0); } });
    ov.addEventListener('click', function(e){ if (e.target === ov) close(); });
    ov.querySelector('[data-x]').addEventListener('click', close);
    ov.querySelector('[data-ok]').addEventListener('click', function(){
      var url = urlFromEmbed(ta.value);
      if (!url) { ta.setAttribute('aria-invalid', 'true'); err.textContent = 'No link was found in this code. Paste the full embed code or the post’s address.'; ta.focus(); return; }
      ta.removeAttribute('aria-invalid');
      close(); onInsert(url);
    });
  }
  /* Size buttons — appear under the editor only when an image is selected;
     click sets its width (%). Works with the ImageWidth plugin above. */
  function attachSizeTool(editor){
    var box = editor.ui.view.element; if (!box || !box.parentNode) return;
    var bar = document.createElement('div');
    bar.style.cssText = 'display:none;gap:6px;align-items:center;margin-top:7px;flex-wrap:wrap;font-size:var(--fs-sm)';
    var lbl = document.createElement('span');
    lbl.textContent = 'Image size:';
    lbl.style.cssText = 'font-weight:600;color:#555555';
    bar.appendChild(lbl);
    // slider: 5–100 % of the content width, one undo step per slide
    var range = document.createElement('input');
    range.type = 'range'; range.setAttribute('aria-label', 'Image width (%)'); range.min = '5'; range.max = '100'; range.step = '1';
    range.style.cssText = 'width:180px;accent-color:var(--brand);cursor:pointer';
    var val = document.createElement('b');
    val.style.cssText = 'min-width:58px;color:inherit';
    var batch = null;
    range.addEventListener('input', function(){
      if (!batch) batch = editor.model.createBatch ? editor.model.createBatch() : null;
      setImageWidth(editor, range.value + '%', batch); val.textContent = range.value + '%';
    });
    range.addEventListener('change', function(){ batch = null; });
    bar.appendChild(range); bar.appendChild(val);
    [['25%','25%'],['50%','50%'],['75%','75%'],['100%','100%'],['Original','']].forEach(function(s){
      var b = document.createElement('button');
      b.type = 'button'; b.textContent = s[0];
      b.style.cssText = 'padding:5px 11px;font-weight:600;border:1px solid #d0d0d0;border-radius:0;background:none;color:inherit;cursor:pointer';
      b.addEventListener('click', function(){ setImageWidth(editor, s[1]); editor.editing.view.focus(); sync(); });
      bar.appendChild(b);
    });
    var tip = document.createElement('span');
    tip.textContent = '— या image के कोने को खींचकर छोटा/बड़ा करें';
    tip.style.cssText = 'color:#777777';
    bar.appendChild(tip);
    box.parentNode.insertBefore(bar, box.nextSibling);
    function sync(){
      var el = selectedImage(editor);
      bar.style.display = el ? 'flex' : 'none';
      if (!el) return;
      var w = String(el.getAttribute('dataWidth') || '');
      var pct = /%$/.test(w) ? parseInt(w, 10) : 100;
      range.value = String(pct); val.textContent = w ? pct + '%' : 'Original';
    }
    editor.model.document.selection.on('change', sync);
    editor.model.document.on('change:data', sync);
  }

  /* Corner handles on the selected image: drag to resize (sets width in % of the
     content area, same as the slider). Pointer events, so it works with touch too. */
  function attachResizeHandles(editor){
    var view = editor.editing.view, editable = editor.ui.view.editable.element;
    var handles = ['l','r'].map(function(dir){
      var h = document.createElement('div'); h.className = 'img-rs-handle'; h.dataset.dir = dir; h.style.display = 'none';
      document.body.appendChild(h); return h;
    });
    var badge = document.createElement('div'); badge.className = 'img-rs-badge'; badge.style.display = 'none';
    document.body.appendChild(badge);

    function imageDom(){
      var el = selectedImage(editor); if (!el) return null;
      var v = editor.editing.mapper.toViewElement(el); if (!v) return null;
      var dom = view.domConverter.mapViewToDom(v); if (!dom) return null;
      return dom.querySelector && dom.querySelector('img') || dom;
    }
    function place(){
      var img = imageDom();
      var show = !!img && editor.ui.focusTracker.isFocused;
      handles.forEach(function(h){ h.style.display = show ? 'block' : 'none'; });
      if (!show) return;
      var r = img.getBoundingClientRect();
      handles[0].style.left = (r.left - 7) + 'px'; handles[0].style.top = (r.bottom - 7) + 'px';
      handles[1].style.left = (r.right - 7) + 'px'; handles[1].style.top = (r.bottom - 7) + 'px';
    }
    editor.model.document.selection.on('change', function(){ requestAnimationFrame(place); });
    view.on('render', function(){ requestAnimationFrame(place); });
    editor.ui.focusTracker.on('change:isFocused', function(){ setTimeout(place, 0); });
    window.addEventListener('scroll', place, true);
    window.addEventListener('resize', place);

    handles.forEach(function(h){
      h.addEventListener('pointerdown', function(e){
        var img = imageDom(); if (!img) return;
        e.preventDefault(); h.setPointerCapture(e.pointerId);
        var el = selectedImage(editor);
        var cs = getComputedStyle(editable);
        var areaW = editable.clientWidth - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight);
        // a centred block image grows on both sides, so it moves twice as fast as the pointer
        var centred = el.is('element','imageBlock') && el.getAttribute('imageStyle') !== 'side';
        var startX = e.clientX, startW = img.getBoundingClientRect().width;
        var sign = h.dataset.dir === 'r' ? 1 : -1, batch = editor.model.createBatch ? editor.model.createBatch() : null;
        function move(ev){
          var w = startW + sign * (ev.clientX - startX) * (centred ? 2 : 1);
          var pct = Math.max(5, Math.min(100, Math.round(w / areaW * 100)));
          setImageWidth(editor, pct + '%', batch);
          badge.textContent = pct + '%'; badge.style.display = 'block';
          badge.style.left = (ev.clientX + 14) + 'px'; badge.style.top = (ev.clientY + 14) + 'px';
        }
        function up(){
          h.removeEventListener('pointermove', move); h.removeEventListener('pointerup', up); h.removeEventListener('pointercancel', up);
          badge.style.display = 'none'; view.focus(); place();
        }
        h.addEventListener('pointermove', move); h.addEventListener('pointerup', up); h.addEventListener('pointercancel', up);
      });
    });
  }
  function attachEmbedTool(editor){
    var box = editor.ui.view.element; if (!box || !box.parentNode) return;
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.innerHTML = '&lt;/&gt; Embed code <span style="font-weight:400;color:var(--muted)">— YouTube, X, Instagram, TikTok…</span>';
    btn.style.cssText = 'margin-top:7px;padding:6px 12px;font-size:var(--fs-sm);font-weight:600;border:1px solid #d0d0d0;border-radius:0;background:none;color:inherit;cursor:pointer';
    box.parentNode.insertBefore(btn, box.nextSibling);
    btn.addEventListener('click', function(){
      embedDialog(function(url){
        editor.execute('mediaEmbed', url);
        editor.editing.view.focus();
      });
    });
  }
})();
