/*
 * Ridhu CMS: CodeMirror 6 for the admin (HTML source of the article editor, the code boxes of Integrations, robots.txt).
 * Built by tools/editor-build (npm run build) into assets/vendor/codemirror6/ridhu-codemirror.min.js, which exposes
 * window.RidhuCodeMirror:
 *
 *   var ed = RidhuCodeMirror.create(parentElement, {
 *     doc: '<p>…</p>', lang: 'html' | 'robots' | 'text', label: 'Story HTML source',
 *     wrap: true, lineNumbers: true, readOnly: false,
 *     lint: function (text) { return [{ from, to, severity: 'warning' | 'error' | 'info', message }]; },   // optional
 *     onChange: function (text) {}, onBlur: function () {}, onKey: { 'Escape': function () { return true; } }
 *   });
 *   ed.getValue(); ed.setValue(text, { keepHistory: false }); ed.focus(); ed.setWrap(bool); ed.setLineNumbers(bool);
 *   ed.find(); ed.replace(); ed.findNext(); ed.findPrevious(); ed.undo(); ed.redo(); ed.selectAll(); ed.insert(text);
 *   ed.copyAll(); ed.cursor(); ed.setCursor(pos); ed.destroy(); ed.view (the EditorView)
 *
 *   RidhuCodeMirror.fromTextArea(textarea, options)   // replaces a textarea, keeps its value in sync for the form
 */
import { EditorState, Compartment, StateEffect, StateField, RangeSetBuilder } from '@codemirror/state';
import {
  EditorView, keymap, lineNumbers, highlightActiveLineGutter, highlightSpecialChars, drawSelection, dropCursor,
  rectangularSelection, crosshairCursor, highlightActiveLine, ViewPlugin, Decoration, placeholder as placeholderExt
} from '@codemirror/view';
import {
  foldGutter, indentOnInput, syntaxHighlighting, defaultHighlightStyle, bracketMatching, foldKeymap, syntaxTree,
  indentUnit, StreamLanguage
} from '@codemirror/language';
import { history, defaultKeymap, historyKeymap, indentWithTab, undo, redo, selectAll } from '@codemirror/commands';
import {
  highlightSelectionMatches, searchKeymap, openSearchPanel, findNext, findPrevious, search, closeSearchPanel
} from '@codemirror/search';
import { closeBrackets, autocompletion, closeBracketsKeymap, completionKeymap } from '@codemirror/autocomplete';
import { linter, lintGutter, lintKeymap, forceLinting } from '@codemirror/lint';
import { html } from '@codemirror/lang-html';

/* ------------------------------------------------------------------ languages */

/* robots.txt: known directives, unknown ones (shown as errors), values, {{placeholders}}, wildcards, comments */
const robots = StreamLanguage.define({
  startState: () => ({ val: false }),
  token(stream, st) {
    if (stream.sol()) st.val = false;
    if (stream.match(/^\s*#.*/)) return 'comment';
    if (!st.val && stream.match(/^\s*(user-agent|allow|disallow|sitemap|crawl-delay|host|clean-param)(?=\s*:)/i)) return 'keyword';
    if (!st.val && stream.match(/^\s*[A-Za-z-]+(?=\s*:)/)) return 'invalid';
    if (!st.val && stream.eat(':')) { st.val = true; return 'operator'; }
    if (stream.match(/^\{\{(origin|sitemap)\}\}/)) return 'variableName.special';
    if (stream.match(/^[*$]/)) return 'atom';
    stream.next();
    return st.val ? 'string' : null;
  },
  languageData: { commentTokens: { line: '#' } }
});

/* attributes HTML 5 allows on any element that the built-in schema does not suggest by itself */
const ARIA = ['aria-label', 'aria-labelledby', 'aria-describedby', 'aria-hidden', 'aria-live', 'aria-current', 'aria-expanded', 'aria-controls'];
const extraGlobalAttributes = Object.fromEntries([['loading', ['lazy', 'eager']], ['decoding', ['async', 'sync', 'auto']], ...ARIA.map((a) => [a, null]),
  ['data-', null], ['role', null], ['translate', ['yes', 'no']]]);
const extraTags = {
  figure: { children: ['figcaption', 'img', 'picture', 'video', 'audio', 'iframe', 'table', 'blockquote', 'pre', 'p'] },
  figcaption: { children: [] },
  picture: { children: ['source', 'img'] },
  source: { attrs: { src: null, srcset: null, sizes: null, media: null, type: ['video/mp4', 'video/webm', 'audio/mpeg', 'audio/ogg', 'image/webp', 'image/avif', 'image/jpeg'] } },
  track: { attrs: { kind: ['subtitles', 'captions', 'descriptions', 'chapters', 'metadata'], src: null, srclang: null, label: null, default: null } },
  oembed: { attrs: { url: null } },
  mark: {}, time: { attrs: { datetime: null } }, data: { attrs: { value: null } }, bdi: {}, wbr: {}, ruby: {}, rt: {}, rp: {}
};

function language(lang) {
  if (lang === 'html') return html({ autoCloseTags: true, matchClosingTags: true, selfClosingTags: false, extraTags, extraGlobalAttributes });
  if (lang === 'robots') return robots;
  return [];
}

/* ------------------------------------------------------------------ matching tag highlight */

const tagMark = Decoration.mark({ class: 'cm-matchingTag' });
const badTagMark = Decoration.mark({ class: 'cm-nonmatchingTag' });
function tagDecorations(view) {
  const b = new RangeSetBuilder();
  const pos = view.state.selection.main.head;
  let node = syntaxTree(view.state).resolveInner(pos, -1);
  for (let n = node; n; n = n.parent) {
    if (n.name === 'Element') {
      const open = n.getChild('OpenTag') || n.getChild('SelfClosingTag');
      const close = n.getChild('CloseTag') || n.getChild('MismatchedCloseTag');
      const on = open && open.getChild('TagName');
      const cn = close && close.getChild('TagName');
      // only when the cursor is on one of the two tags (not anywhere in the element's text)
      const onTag = (open && pos >= open.from && pos <= open.to) || (close && pos >= close.from && pos <= close.to);
      if (!onTag) return Decoration.none;
      const marks = [];
      if (on) marks.push([on.from, on.to, cn ? (close.name === 'CloseTag' ? tagMark : badTagMark) : tagMark]);
      if (cn) marks.push([cn.from, cn.to, close.name === 'CloseTag' ? tagMark : badTagMark]);
      marks.sort((a, c) => a[0] - c[0]).forEach(([f, t, d]) => b.add(f, t, d));
      return b.finish();
    }
  }
  return Decoration.none;
}
const matchingTags = ViewPlugin.fromClass(class {
  constructor(view) { this.decorations = tagDecorations(view); }
  update(u) { if (u.docChanged || u.selectionSet) this.decorations = tagDecorations(u.view); }
}, { decorations: (v) => v.decorations });

/* ------------------------------------------------------------------ HTML structure diagnostics */

const VOID = new Set(['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr']);
function structureIssues(state) {
  const out = [];
  syntaxTree(state).iterate({
    enter(n) {
      if (out.length > 50) return false;
      if (n.type.isError) {
        out.push({ from: n.from, to: Math.max(n.to, n.from + 1), severity: 'error', message: 'This part of the HTML cannot be read (a broken or incomplete tag).' });
      } else if (n.name === 'MismatchedCloseTag') {
        out.push({ from: n.from, to: n.to, severity: 'error', message: 'This closing tag does not match the element that is open here.' });
      } else if (n.name === 'IncompleteCloseTag') {
        out.push({ from: n.from, to: n.to, severity: 'error', message: 'This closing tag is not finished.' });
      } else if (n.name === 'Element') {
        const open = n.node.getChild('OpenTag');
        const name = open && open.getChild('TagName');
        const tag = name ? state.sliceDoc(name.from, name.to).toLowerCase() : '';
        // block elements that need their closing tag (browsers guess where p and li end; these they do not)
        if (open && tag && !VOID.has(tag) && !n.node.getChild('CloseTag') && /^(div|section|article|aside|figure|table|blockquote|ul|ol|dl|pre|a|strong|em|span|h[1-6]|details|video|audio|picture)$/.test(tag)) {
          out.push({ from: name.from, to: name.to, severity: 'warning', message: '<' + tag + '> has no closing tag </' + tag + '>.' });
        }
      }
    }
  });
  return out;
}

/* ------------------------------------------------------------------ theme */

const theme = EditorView.theme({
  '&': { fontSize: '13px', backgroundColor: '#fff', color: '#111' },
  '.cm-content': { fontFamily: 'ui-monospace, SFMono-Regular, Menlo, Consolas, monospace', lineHeight: '1.6' },
  '.cm-gutters': { backgroundColor: '#f5f5f5', color: '#595959', borderRight: '1px solid #e5e5e5' },
  '.cm-activeLine': { backgroundColor: '#f6f8fb' },
  '.cm-activeLineGutter': { backgroundColor: '#e8edf6', color: '#111' },
  '&.cm-focused': { outline: '2px solid var(--focus, #1a3e8c)', outlineOffset: '-2px' },
  '.cm-matchingTag': { backgroundColor: '#dbe6ff', borderRadius: '2px' },
  '.cm-nonmatchingTag': { backgroundColor: '#fde2e1' },
  '.cm-panels': { backgroundColor: '#fff', borderColor: '#cfcfcf' },
  '.cm-tooltip': { border: '1px solid #cfcfcf' },
  '.cm-tooltip-autocomplete > ul > li[aria-selected]': { backgroundColor: '#1a3e8c', color: '#fff' }
});

/* ------------------------------------------------------------------ editor */

function create(parent, o = {}) {
  const wrapC = new Compartment(), numbersC = new Compartment(), readC = new Compartment();
  const lang = o.lang || 'html';
  const extensions = [
    numbersC.of(o.lineNumbers === false ? [] : [lineNumbers(), highlightActiveLineGutter(), foldGutter()]),
    highlightSpecialChars(), history(), drawSelection(), dropCursor(),
    EditorState.allowMultipleSelections.of(true), indentOnInput(), indentUnit.of('  '), EditorState.tabSize.of(2),
    syntaxHighlighting(defaultHighlightStyle, { fallback: true }), bracketMatching(), closeBrackets(),
    autocompletion(), rectangularSelection(), crosshairCursor(), highlightActiveLine(), highlightSelectionMatches(),
    search({ top: true }), language(lang), lang === 'html' ? matchingTags : [],
    wrapC.of(o.wrap === false ? [] : EditorView.lineWrapping),
    readC.of(EditorState.readOnly.of(!!o.readOnly)),
    theme,
    EditorView.contentAttributes.of(Object.assign({ 'aria-label': o.label || 'HTML source', 'aria-multiline': 'true', spellcheck: 'false', autocapitalize: 'off', autocorrect: 'off' },
      o.describedBy ? { 'aria-describedby': o.describedBy } : {})),
    keymap.of([
      ...Object.entries(o.onKey || {}).map(([key, run]) => ({ key, run: () => !!run() })),
      ...closeBracketsKeymap, ...defaultKeymap, ...searchKeymap, ...historyKeymap, ...foldKeymap, ...completionKeymap, ...lintKeymap, indentWithTab
    ])
  ];
  if (o.placeholder) extensions.push(placeholderExt(o.placeholder));
  if (lang === 'html' || o.lint) {
    extensions.push(lintGutter(), linter((view) => {
      const d = lang === 'html' ? structureIssues(view.state) : [];
      if (o.lint) {
        try { (o.lint(view.state.doc.toString()) || []).forEach((x) => d.push(x)); } catch (e) { /* the host's check must never break editing */ }
      }
      return d;
    }, { delay: 500 }));
  }
  let silent = false;
  extensions.push(EditorView.updateListener.of((u) => {
    if (u.docChanged && !silent && o.onChange) o.onChange(u.state.doc.toString());
    if (u.focusChanged && !u.view.hasFocus && o.onBlur) o.onBlur();
  }));
  const view = new EditorView({ parent, state: EditorState.create({ doc: o.doc || '', extensions }) });
  const api = {
    view,
    getValue: () => view.state.doc.toString(),
    /* replaces the whole document; by default as a fresh document (no undo back into the previous one) */
    setValue(text, opts = {}) {
      text = String(text == null ? '' : text);
      if (text === view.state.doc.toString()) return;
      silent = !!opts.silent;
      if (opts.keepHistory) {
        view.dispatch({ changes: { from: 0, to: view.state.doc.length, insert: text } });   // reported by the update listener
      } else {
        view.setState(EditorState.create({ doc: text, extensions }));                        // a fresh state: report it here
        if (!silent && o.onChange) o.onChange(text);
      }
      silent = false;
    },
    focus: () => view.focus(),
    hasFocus: () => view.hasFocus,
    setWrap: (on) => view.dispatch({ effects: wrapC.reconfigure(on ? EditorView.lineWrapping : []) }),
    setLineNumbers: (on) => view.dispatch({ effects: numbersC.reconfigure(on ? [lineNumbers(), highlightActiveLineGutter(), foldGutter()] : []) }),
    setReadOnly: (on) => view.dispatch({ effects: readC.reconfigure(EditorState.readOnly.of(!!on)) }),
    find: () => { view.focus(); openSearchPanel(view); },
    replace: () => {
      view.focus(); openSearchPanel(view);
      setTimeout(() => { const r = view.dom.querySelector('.cm-search input[name=replace]'); if (r) r.focus(); }, 0);
    },
    closeSearch: () => closeSearchPanel(view),
    findNext: () => findNext(view),
    findPrevious: () => findPrevious(view),
    undo: () => undo(view),
    redo: () => redo(view),
    selectAll: () => { view.focus(); return selectAll(view); },
    insert(text) {
      view.dispatch(view.state.replaceSelection(String(text)));
      view.focus();
    },
    copyAll() {
      const t = view.state.doc.toString();
      if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(t).then(() => true, () => false);
      const ta = document.createElement('textarea');
      ta.value = t; ta.style.position = 'fixed'; ta.style.opacity = '0';
      document.body.appendChild(ta); ta.select();
      let ok = false;
      try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
      ta.remove(); view.focus();
      return Promise.resolve(ok);
    },
    cursor: () => view.state.selection.main.head,
    setCursor: (pos) => { pos = Math.max(0, Math.min(pos, view.state.doc.length)); view.dispatch({ selection: { anchor: pos }, scrollIntoView: true }); },
    relint: () => forceLinting(view),
    destroy: () => view.destroy()
  };
  return api;
}

/* A textarea replaced by an editor; the textarea keeps the value, so the form submits it as before. */
function fromTextArea(ta, o = {}) {
  if (ta.ridhuCodeMirror) return ta.ridhuCodeMirror;
  const host = document.createElement('div');
  host.className = 'ridhu-cm' + (o.className ? ' ' + o.className : '');
  ta.parentNode.insertBefore(host, ta.nextSibling);
  ta.hidden = true;
  const label = o.label || (ta.labels && ta.labels[0] ? ta.labels[0].textContent.trim() : ta.getAttribute('aria-label')) || 'Code';
  const ed = create(host, Object.assign({}, o, {
    doc: ta.value, label,
    onChange(text) { ta.value = text; ta.dispatchEvent(new Event('input', { bubbles: true })); if (o.onChange) o.onChange(text); }
  }));
  if (ta.labels) Array.prototype.forEach.call(ta.labels, (l) => l.addEventListener('click', () => ed.focus()));
  ed.save = () => { ta.value = ed.getValue(); };
  ed.host = host;
  ta.ridhuCodeMirror = ed;
  return ed;
}

window.RidhuCodeMirror = { create, fromTextArea, version: '6' };
