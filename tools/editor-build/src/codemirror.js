/*
 * Ridhu CMS: CodeMirror 6 for the admin (HTML source of the article editor, the code boxes of Integrations, robots.txt).
 * Built by tools/editor-build (npm run build) into assets/vendor/codemirror6/ridhu-codemirror.min.js, which exposes
 * window.RidhuCodeMirror:
 *
 *   var ed = RidhuCodeMirror.create(parentElement, {
 *     doc: '<p>…</p>', lang: 'html' | 'robots' | 'text', label: 'Story HTML source',
 *     wrap: true, lineNumbers: true, readOnly: false,
 *     lint: function (text) { return [{ from, to, severity: 'warning' | 'error' | 'info', message }]; },   // optional
 *     onChange: function (text) {}, onBlur: function () {}, onKey: { 'Escape': function () { return true; } },
 *     onHistory: function (canUndo, canRedo) {},          // the undo / redo buttons follow the history
 *     onFormat: function () {}, onSave: function () {}     // Ctrl+Shift+F, Ctrl+S (return true when handled)
 *   });
 *   ed.getValue(); ed.setValue(text, { keepHistory: false }); ed.transform(text); ed.focus();
 *   ed.setWrap(bool); ed.wrap(); ed.setLineNumbers(bool); ed.lineNumbers();
 *   ed.find(); ed.replace(); ed.findNext(); ed.findPrevious(); ed.searchOpen(); ed.closeSearch();
 *   ed.undo(); ed.redo(); ed.canUndo(); ed.canRedo(); ed.selectAll(); ed.insert(text);
 *   ed.copyAll(); ed.cursor(); ed.setCursor(pos); ed.scrollTop(); ed.setScrollTop(y); ed.destroy(); ed.view
 *
 *   RidhuCodeMirror.fromTextArea(textarea, options)   // replaces a textarea, keeps its value in sync for the form
 *
 * Everything goes through CodeMirror's own state, transaction, command, history, search and language APIs.
 */
import { EditorState, Compartment, RangeSetBuilder } from '@codemirror/state';
import {
  EditorView, keymap, lineNumbers, highlightActiveLineGutter, highlightSpecialChars, drawSelection, dropCursor,
  rectangularSelection, crosshairCursor, highlightActiveLine, ViewPlugin, Decoration, placeholder as placeholderExt, runScopeHandlers
} from '@codemirror/view';
import {
  foldGutter, indentOnInput, syntaxHighlighting, defaultHighlightStyle, HighlightStyle, bracketMatching, foldKeymap, syntaxTree,
  indentUnit, StreamLanguage
} from '@codemirror/language';
import { tags as t } from '@lezer/highlight';
import { history, defaultKeymap, historyKeymap, indentWithTab, undo, redo, selectAll, undoDepth, redoDepth } from '@codemirror/commands';
import {
  highlightSelectionMatches, searchKeymap, openSearchPanel, findNext, findPrevious, search, closeSearchPanel, searchPanelOpen,
  SearchQuery, setSearchQuery, getSearchQuery, replaceNext, replaceAll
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
  source: { attrs: { src: null, srcset: null, sizes: null, media: null, type: ['video/mp4', 'video/webm', 'video/ogg', 'audio/mpeg', 'audio/ogg', 'image/webp', 'image/avif', 'image/jpeg'] } },
  track: { attrs: { kind: ['subtitles', 'captions', 'descriptions', 'chapters', 'metadata'], src: null, srclang: null, label: null, default: null } },
  oembed: { attrs: { url: null } },
  mark: {}, time: { attrs: { datetime: null } }, data: { attrs: { value: null } }, bdi: {}, wbr: {}, ruby: {}, rt: {}, rp: {}
};

/* HTML with CSS in <style> and style="", JavaScript in <script> and on… attributes (lang-html's nested languages) */
function language(lang) {
  if (lang === 'html') return html({ autoCloseTags: true, matchClosingTags: true, selfClosingTags: false, extraTags, extraGlobalAttributes });
  if (lang === 'robots') return robots;
  return [];
}

/* ------------------------------------------------------------------ highlighting (WCAG AA on white: every colour ≥ 4.5:1) */

const ridhuHighlight = HighlightStyle.define([
  { tag: t.tagName, color: '#1a5fb4' },                                         // elements
  { tag: t.angleBracket, color: '#5f6b7a' },                                    // < > </ />
  { tag: t.attributeName, color: '#8a3f00' },                                   // attributes
  { tag: [t.attributeValue, t.string, t.special(t.string)], color: '#0a6e38' }, // values, strings
  { tag: t.comment, color: '#5f6b7a', fontStyle: 'italic' },                    // <!-- … -->, /* … */
  { tag: [t.documentMeta, t.processingInstruction], color: '#6d28d9' },         // <!DOCTYPE …>
  { tag: t.character, color: '#a3004f' },                                       // &amp; &nbsp; …
  { tag: [t.keyword, t.controlKeyword, t.operatorKeyword, t.modifier, t.definitionKeyword], color: '#6d28d9' },
  { tag: [t.propertyName, t.className], color: '#8a3f00' },                     // CSS properties, .classes
  { tag: [t.number, t.unit, t.integer, t.float], color: '#9a4d00' },
  { tag: [t.atom, t.bool, t.null, t.constant(t.name), t.color], color: '#6d28d9' },
  { tag: [t.function(t.variableName), t.function(t.propertyName), t.labelName, t.definition(t.variableName)], color: '#1a5fb4' },
  { tag: [t.variableName, t.name], color: '#111111' },
  { tag: [t.special(t.variableName), t.typeName, t.namespace], color: '#0f5f73' },
  { tag: [t.regexp, t.escape], color: '#a3004f' },
  { tag: [t.url, t.link], color: '#0a58ca', textDecoration: 'underline' },
  { tag: [t.operator, t.punctuation, t.separator, t.bracket, t.derefOperator], color: '#3f4650' },
  { tag: t.heading, fontWeight: '600' }, { tag: t.emphasis, fontStyle: 'italic' }, { tag: t.strong, fontWeight: '600' },
  { tag: t.invalid, color: '#b3261e', textDecoration: 'underline wavy #b3261e' }
]);

/* ------------------------------------------------------------------ indentation guides and wrapped lines (visible lines only)
   An indented line gets its indentation as a hanging indent (--ind, in characters): when it wraps, its continuation lines
   start under its text, not at the margin. The guides are drawn one per indent level (--ig). */

const guideCache = new Map();
function guideDeco(levels, cols) {
  const k = levels + ':' + cols;
  let d = guideCache.get(k);
  if (!d) { d = Decoration.line({ attributes: { class: 'cm-indented' + (levels ? ' cm-indentGuides' : ''), style: '--ig:' + levels + ';--ind:' + cols } }); guideCache.set(k, d); }
  return d;
}
function guideDecorations(view) {
  const b = new RangeSetBuilder();
  const unit = view.state.facet(indentUnit).length || 2, tab = view.state.tabSize;
  for (const { from, to } of view.visibleRanges) {
    for (let pos = from; pos <= to;) {
      const line = view.state.doc.lineAt(pos);
      let col = 0;
      for (let i = 0; i < line.text.length; i++) { const c = line.text.charCodeAt(i); if (c === 32) col++; else if (c === 9) col += tab - (col % tab); else break; }
      const text = line.length && col < line.length;                 // a line with text after its indentation
      const levels = text ? Math.floor(col / unit) : 0;
      if (text && col > 0) b.add(line.from, line.from, guideDeco(Math.min(levels, 40), Math.min(col, 160)));
      pos = line.to + 1;
    }
  }
  return b.finish();
}
const indentGuides = ViewPlugin.fromClass(class {
  constructor(view) { this.decorations = guideDecorations(view); }
  update(u) { if (u.docChanged || u.viewportChanged) this.decorations = guideDecorations(u.view); }
}, { decorations: (v) => v.decorations });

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
      marks.sort((a, c) => a[0] - c[0]).forEach(([f, to, d]) => b.add(f, to, d));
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

/* ------------------------------------------------------------------ Find & Replace panel
   CodeMirror's search state and commands (SearchQuery, setSearchQuery, findNext, findPrevious, replaceNext, replaceAll,
   closeSearchPanel); this panel adds the match count ("3 of 12"), Clear and labelled controls. */

const MAX_COUNT = 9999;
function countMatches(state, query) {
  if (!query.search || !query.valid) return { total: 0, current: 0 };
  const sel = state.selection.main, cur = query.getCursor(state);
  let total = 0, current = 0;
  for (let r = cur.next(); !r.done; r = cur.next()) {
    total++;
    if (r.value.from === sel.from && r.value.to === sel.to) current = total;
    if (total > MAX_COUNT) break;
  }
  return { total, current };
}
let panelSeq = 0;
function el(tag, attrs, kids) {
  const n = document.createElement(tag);
  for (const k in attrs || {}) { if (k === 'class') n.className = attrs[k]; else if (k.startsWith('on')) n.addEventListener(k.slice(2), attrs[k]); else n.setAttribute(k, attrs[k]); }
  for (const c of kids || []) n.append(c);
  return n;
}
function searchPanel(view) {
  const id = 'cmrs' + (++panelSeq);
  let query = getSearchQuery(view.state);
  const commit = () => {
    const q = new SearchQuery({ search: find.value, replace: repl.value, caseSensitive: optCase.getAttribute('aria-pressed') === 'true',
      wholeWord: optWord.getAttribute('aria-pressed') === 'true', regexp: optRe.getAttribute('aria-pressed') === 'true' });
    if (!q.eq(query)) { query = q; view.dispatch({ effects: setSearchQuery.of(q) }); }
  };
  const toggle = (b) => () => { b.setAttribute('aria-pressed', b.getAttribute('aria-pressed') === 'true' ? 'false' : 'true'); commit(); find.focus(); };
  const btn = (cls, label, text, run, extra) => el('button', Object.assign({ type: 'button', class: 'cm-rs-btn ' + cls, 'aria-label': label, title: label, onclick: run }, extra || {}), [text]);
  const find = el('input', { type: 'text', name: 'search', 'main-field': 'true', class: 'cm-rs-input', placeholder: 'Find', 'aria-label': 'Find', autocomplete: 'off', spellcheck: 'false', 'aria-describedby': id + 'c', oninput: () => commit() });
  const repl = el('input', { type: 'text', name: 'replace', class: 'cm-rs-input', placeholder: 'Replace with', 'aria-label': 'Replace with', autocomplete: 'off', spellcheck: 'false', oninput: () => commit() });
  const count = el('span', { class: 'cm-rs-count', id: id + 'c', 'aria-live': 'polite' });
  const optCase = btn('cm-rs-opt', 'Match case', 'Aa', null, { 'aria-pressed': query.caseSensitive ? 'true' : 'false' });
  const optWord = btn('cm-rs-opt', 'Whole words', 'W', null, { 'aria-pressed': query.wholeWord ? 'true' : 'false' });
  const optRe = btn('cm-rs-opt', 'Regular expression', '.*', null, { 'aria-pressed': query.regexp ? 'true' : 'false' });
  [optCase, optWord, optRe].forEach((b) => b.addEventListener('click', toggle(b)));
  find.value = query.search; repl.value = query.replace;
  const next = () => { commit(); findNext(view); }, prev = () => { commit(); findPrevious(view); };
  const dom = el('div', { class: 'cm-rsearch', role: 'search', 'aria-label': 'Find and replace in the HTML' }, [
    el('div', { class: 'cm-rs-row' }, [
      el('div', { class: 'cm-rs-field' }, [find, btn('cm-rs-clear', 'Clear the search', '×', () => { find.value = ''; repl.value = ''; commit(); find.focus(); })]),
      count,
      el('div', { class: 'cm-rs-group' }, [btn('', 'Previous match (Shift+Enter)', '↑', prev), btn('', 'Next match (Enter)', '↓', next)]),
      el('div', { class: 'cm-rs-group', role: 'group', 'aria-label': 'Search options' }, [optCase, optWord, optRe]),
      btn('cm-rs-close', 'Close (Esc)', '✕', () => { closeSearchPanel(view); view.focus(); })
    ]),
    el('div', { class: 'cm-rs-row' }, [
      el('div', { class: 'cm-rs-field' }, [repl]),
      el('div', { class: 'cm-rs-group' }, [
        btn('cm-rs-text', 'Replace the current match (Enter in the replace field)', 'Replace', () => { commit(); replaceNext(view); }),
        btn('cm-rs-text', 'Replace all matches (Ctrl+Alt+Enter)', 'Replace all', () => { commit(); replaceAll(view); })
      ])
    ])
  ]);
  dom.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); closeSearchPanel(view); view.focus(); return; }
    if (e.key === 'Enter' && e.target === find) { e.preventDefault(); (e.shiftKey ? prev : next)(); return; }
    if (e.key === 'Enter' && e.target === repl) { e.preventDefault(); commit(); ((e.ctrlKey || e.metaKey) && e.altKey ? replaceAll : replaceNext)(view); return; }
    if (runScopeHandlers(view, e, 'search-panel')) e.preventDefault();    // the editor's search keys (F3, Ctrl+G …) work here too
  });
  const show = (state) => {
    const q = getSearchQuery(state);
    if (!q.search) { count.textContent = ''; count.className = 'cm-rs-count'; return; }
    if (!q.valid) { count.textContent = 'Invalid pattern'; count.className = 'cm-rs-count is-bad'; return; }
    const c = countMatches(state, q);
    count.textContent = c.total === 0 ? 'No results' : (c.current ? c.current + ' of ' : '') + (c.total > MAX_COUNT ? MAX_COUNT + '+' : c.total) + (c.current ? '' : c.total === 1 ? ' match' : ' matches');
    count.className = 'cm-rs-count' + (c.total === 0 ? ' is-bad' : '');
  };
  show(view.state);
  return {
    dom, top: true,
    mount() { find.select(); },
    update(u) {
      for (const tr of u.transactions) for (const e of tr.effects) if (e.is(setSearchQuery) && !e.value.eq(query)) {
        query = e.value; find.value = query.search; repl.value = query.replace;
        optCase.setAttribute('aria-pressed', query.caseSensitive ? 'true' : 'false'); optWord.setAttribute('aria-pressed', query.wholeWord ? 'true' : 'false'); optRe.setAttribute('aria-pressed', query.regexp ? 'true' : 'false');
      }
      if (u.docChanged || u.selectionSet || u.transactions.some((tr) => tr.effects.some((e) => e.is(setSearchQuery)))) show(u.state);
    }
  };
}

/* ------------------------------------------------------------------ theme */

const MONO = 'ui-monospace, "Cascadia Code", "SF Mono", "Source Code Pro", Menlo, Consolas, "DejaVu Sans Mono", "Liberation Mono", monospace';
const theme = EditorView.theme({
  '&': { fontSize: '13.5px', backgroundColor: '#fff', color: '#111' },
  '.cm-scroller': { fontFamily: MONO, lineHeight: '1.65' },
  '.cm-content': { padding: '8px 0', caretColor: '#1a3e8c' },
  '.cm-line': { padding: '0 12px 0 10px' },
  '&.cm-focused': { outline: '2px solid var(--focus, #1a3e8c)', outlineOffset: '-2px' },
  '.cm-cursor, .cm-dropCursor': { borderLeft: '2px solid #1a3e8c' },
  '.cm-selectionBackground': { backgroundColor: '#dde5f4' },
  '&.cm-focused > .cm-scroller > .cm-selectionLayer .cm-selectionBackground': { backgroundColor: '#c5d5f3' },
  '.cm-activeLine': { backgroundColor: '#f5f7fb' },
  '.cm-gutters': { backgroundColor: '#fafafa', color: '#6b6b6b', borderRight: '1px solid #e4e4e4', fontFamily: MONO },
  '.cm-lineNumbers .cm-gutterElement': { minWidth: '3.2ch', padding: '0 10px 0 12px', fontVariantNumeric: 'tabular-nums' },
  '.cm-activeLineGutter': { backgroundColor: '#eef2fa', color: '#111', fontWeight: '600' },
  '.cm-foldGutter .cm-gutterElement': { padding: '0 4px', color: '#8a8a8a', cursor: 'pointer' },
  '.cm-foldGutter .cm-gutterElement:hover': { color: '#111' },
  '.cm-foldPlaceholder': { backgroundColor: '#eef2fa', border: '1px solid #c9d3e6', color: '#1a3e8c', padding: '0 6px', margin: '0 2px' },
  '.cm-indentGuides': {
    backgroundImage: 'repeating-linear-gradient(to right, #e6e8ec 0 1px, transparent 1px 2ch)',
    backgroundSize: 'calc(var(--ig) * 2ch) 100%', backgroundRepeat: 'no-repeat', backgroundOrigin: 'content-box'
  },
  // wrapping: continuation lines under the line's text (the guides stay where the indentation is)
  '.cm-lineWrapping .cm-line.cm-indented': { paddingLeft: 'calc(10px + var(--ind) * 1ch)', textIndent: 'calc(var(--ind) * -1ch)' },
  '.cm-lineWrapping .cm-line.cm-indentGuides': { backgroundPosition: 'calc(var(--ind) * -1ch) 0' },
  '.cm-matchingTag': { backgroundColor: '#dbe6ff', borderRadius: '2px' },
  '.cm-nonmatchingTag': { backgroundColor: '#fde2e1' },
  '&.cm-focused .cm-matchingBracket': { backgroundColor: '#dbe6ff', outline: '1px solid #9db3e6' },
  '.cm-searchMatch': { backgroundColor: '#fff1b8', outline: '1px solid #e8cf6a' },
  '.cm-searchMatch.cm-searchMatch-selected': { backgroundColor: '#ffd36b', outline: '1px solid #c99400' },
  '.cm-selectionMatch': { backgroundColor: '#eef1f6' },
  '.cm-panels': { backgroundColor: '#fff', color: '#111' },
  '.cm-panels.cm-panels-top': { borderBottom: '1px solid #d9d9d9' },
  '.cm-tooltip': { border: '1px solid #cfcfcf', backgroundColor: '#fff' },
  '.cm-tooltip-autocomplete > ul': { fontFamily: MONO },
  '.cm-tooltip-autocomplete > ul > li[aria-selected]': { backgroundColor: '#1a3e8c', color: '#fff' },
  '.cm-lintRange-error': { backgroundImage: 'none', textDecoration: 'underline wavy #b3261e', textUnderlineOffset: '3px' },
  '.cm-lintRange-warning': { backgroundImage: 'none', textDecoration: 'underline wavy #b26a00', textUnderlineOffset: '3px' },
  // Find & Replace
  '.cm-rsearch': { display: 'grid', gap: '6px', padding: '8px 10px', fontFamily: 'inherit', fontSize: '13px' },
  '.cm-rs-row': { display: 'flex', flexWrap: 'wrap', alignItems: 'center', gap: '6px' },
  '.cm-rs-field': { position: 'relative', flex: '1 1 220px', minWidth: '0', display: 'flex' },
  '.cm-rs-input': { flex: '1 1 auto', minWidth: '0', height: '32px', padding: '0 30px 0 8px', border: '1px solid #8a8a8a', borderRadius: '0', background: '#fff', color: '#111', font: '13px ' + MONO },
  '.cm-rs-input:focus': { outline: '2px solid var(--focus, #1a3e8c)', outlineOffset: '0', borderColor: '#1a3e8c' },
  '.cm-rs-clear': { position: 'absolute', right: '1px', top: '1px', bottom: '1px', width: '28px', border: '0', background: 'none', color: '#595959', cursor: 'pointer', fontSize: '16px' },
  '.cm-rs-count': { minWidth: '8ch', color: '#595959', fontSize: '12px', fontVariantNumeric: 'tabular-nums', whiteSpace: 'nowrap' },
  '.cm-rs-count.is-bad': { color: '#b3261e' },
  '.cm-rs-group': { display: 'flex', gap: '4px' },
  '.cm-rs-btn': { minWidth: '32px', height: '32px', padding: '0 8px', border: '1px solid #cfcfcf', background: '#fff', color: '#222', font: '600 13px/1 inherit', cursor: 'pointer' },
  '.cm-rs-btn:hover': { borderColor: '#8a8a8a', backgroundColor: '#f5f5f5' },
  '.cm-rs-btn:focus-visible': { outline: '2px solid var(--focus, #1a3e8c)', outlineOffset: '1px' },
  '.cm-rs-opt': { fontFamily: MONO },
  '.cm-rs-opt[aria-pressed="true"]': { backgroundColor: '#1a3e8c', borderColor: '#1a3e8c', color: '#fff' },
  '.cm-rs-close': { marginLeft: 'auto', border: '0' },
  '@media (pointer: coarse)': { '.cm-rs-btn, .cm-rs-input': { minHeight: '40px' }, '.cm-rs-btn': { minWidth: '40px' } }
});

/* ------------------------------------------------------------------ editor */

function create(parent, o = {}) {
  const wrapC = new Compartment(), numbersC = new Compartment(), readC = new Compartment();
  const lang = o.lang || 'html';
  // the current settings: every new state (a new document) is built with them, so a reload never resets wrap or numbers
  const cfg = { wrap: o.wrap !== false, nums: o.lineNumbers !== false, ro: !!o.readOnly };
  const gutterExt = () => (cfg.nums ? [lineNumbers(), highlightActiveLineGutter(), foldGutter({ openText: '▾', closedText: '▸' })] : []);
  let silent = false;
  const host = (name) => () => !!(o[name] && o[name]() !== false);
  const extensions = () => {
    const ext = [
      numbersC.of(gutterExt()),
      highlightSpecialChars(), history(), drawSelection(), dropCursor(),
      EditorState.allowMultipleSelections.of(true), indentOnInput(), indentUnit.of('  '), EditorState.tabSize.of(2),
      syntaxHighlighting(ridhuHighlight), syntaxHighlighting(defaultHighlightStyle, { fallback: true }),
      bracketMatching(), closeBrackets(),
      autocompletion(), rectangularSelection(), crosshairCursor(), highlightActiveLine(), highlightSelectionMatches(),
      search({ top: true, createPanel: searchPanel }), language(lang), lang === 'html' ? matchingTags : [], indentGuides,
      wrapC.of(cfg.wrap ? EditorView.lineWrapping : []),
      readC.of(EditorState.readOnly.of(cfg.ro)),
      theme,
      EditorView.contentAttributes.of(Object.assign({ 'aria-label': o.label || 'HTML source', 'aria-multiline': 'true', spellcheck: 'false', autocapitalize: 'off', autocorrect: 'off' },
        o.describedBy ? { 'aria-describedby': o.describedBy } : {})),
      keymap.of([
        ...Object.entries(o.onKey || {}).map(([key, run]) => ({ key, run: () => !!run() })),
        { key: 'Mod-h', run: (v) => { api.replace(); return true; }, scope: 'editor search-panel' },
        { key: 'Mod-Shift-f', run: host('onFormat'), preventDefault: true },
        { key: 'Mod-s', run: host('onSave'), preventDefault: true, scope: 'editor search-panel' },
        ...closeBracketsKeymap, ...defaultKeymap, ...searchKeymap, ...historyKeymap, ...foldKeymap, ...completionKeymap, ...lintKeymap, indentWithTab
      ])
    ];
    if (o.placeholder) ext.push(placeholderExt(o.placeholder));
    if (lang === 'html' || o.lint) {
      ext.push(lintGutter(), linter((view) => {
        const d = lang === 'html' ? structureIssues(view.state) : [];
        if (o.lint) {
          try { (o.lint(view.state.doc.toString()) || []).forEach((x) => d.push(x)); } catch (e) { /* the host's check must never break editing */ }
        }
        return d;
      }, { delay: 500 }));
    }
    ext.push(EditorView.updateListener.of((u) => {
      if (u.docChanged && !silent && o.onChange) o.onChange(u.state.doc.toString());
      if (u.focusChanged && !u.view.hasFocus && o.onBlur) o.onBlur();
      if (o.onHistory && (u.docChanged || u.transactions.length)) reportHistory(u.state);
    }));
    return ext;
  };
  let lastHist = '';
  const reportHistory = (state) => {
    const h = (undoDepth(state) > 0 ? '1' : '0') + (redoDepth(state) > 0 ? '1' : '0');
    if (h !== lastHist) { lastHist = h; o.onHistory(h[0] === '1', h[1] === '1'); }
  };
  const view = new EditorView({ parent, state: EditorState.create({ doc: o.doc || '', extensions: extensions() }) });
  if (o.onHistory) reportHistory(view.state);
  /* the cursor in a reformatted text: the same character, counted without whitespace (formatting changes only whitespace) */
  const mapByContent = (oldText, newText, pos) => {
    let n = 0;
    for (let i = 0; i < pos && i < oldText.length; i++) if (!/\s/.test(oldText[i])) n++;
    let i = 0;
    for (; i < newText.length && n > 0; i++) if (!/\s/.test(newText[i])) n--;
    // on a character (not between words): to that same character, past the whitespace formatting put before it
    if (pos < oldText.length && !/\s/.test(oldText[pos])) while (i < newText.length && /\s/.test(newText[i])) i++;
    return Math.min(i, newText.length);
  };
  const api = {
    view,
    getValue: () => view.state.doc.toString(),
    /* replaces the whole document; by default as a fresh document (no undo back into the previous one), with the current
       wrap, line-number and read-only settings */
    setValue(text, opts = {}) {
      text = String(text == null ? '' : text);
      if (text === view.state.doc.toString()) return;
      silent = !!opts.silent;
      if (opts.keepHistory) {
        view.dispatch({ changes: { from: 0, to: view.state.doc.length, insert: text } });   // reported by the update listener
      } else {
        view.setState(EditorState.create({ doc: text, extensions: extensions() }));          // a fresh state: report it here
        if (o.onHistory) { lastHist = ''; reportHistory(view.state); }
        if (!silent && o.onChange) o.onChange(text);
      }
      silent = false;
    },
    /* a new version of the same text (Format): one undoable change covering only what differs, the cursor kept on the
       same character, scrolled into view */
    transform(text) {
      const old = view.state.doc.toString();
      text = String(text);
      if (text === old) return false;
      let a = 0; const max = Math.min(old.length, text.length);
      while (a < max && old.charCodeAt(a) === text.charCodeAt(a)) a++;
      let z = 0;
      while (z < max - a && old.charCodeAt(old.length - 1 - z) === text.charCodeAt(text.length - 1 - z)) z++;
      const sel = view.state.selection.main;
      const anchor = mapByContent(old, text, sel.anchor), head = mapByContent(old, text, sel.head);
      view.dispatch({ changes: { from: a, to: old.length - z, insert: text.slice(a, text.length - z) }, selection: { anchor, head }, scrollIntoView: true, userEvent: 'input.format' });
      return true;
    },
    focus: () => view.focus(),
    hasFocus: () => view.hasFocus,
    setWrap: (on) => { cfg.wrap = !!on; view.dispatch({ effects: wrapC.reconfigure(cfg.wrap ? EditorView.lineWrapping : []) }); },
    wrap: () => cfg.wrap,
    setLineNumbers: (on) => { cfg.nums = !!on; view.dispatch({ effects: numbersC.reconfigure(gutterExt()) }); },
    lineNumbers: () => cfg.nums,
    setReadOnly: (on) => { cfg.ro = !!on; view.dispatch({ effects: readC.reconfigure(EditorState.readOnly.of(cfg.ro)) }); },
    find: () => { view.focus(); openSearchPanel(view); },
    replace: () => {
      openSearchPanel(view);
      const r = view.dom.querySelector('.cm-rsearch input[name=replace]');
      if (r) { r.focus(); r.select(); }
    },
    searchOpen: () => searchPanelOpen(view.state),
    closeSearch: () => closeSearchPanel(view),
    findNext: () => findNext(view),
    findPrevious: () => findPrevious(view),
    undo: () => undo(view),
    redo: () => redo(view),
    canUndo: () => undoDepth(view.state) > 0,
    canRedo: () => redoDepth(view.state) > 0,
    selectAll: () => { view.focus(); return selectAll(view); },
    insert(text) {
      view.dispatch(view.state.replaceSelection(String(text)), { scrollIntoView: true, userEvent: 'input' });
      view.focus();
    },
    copyAll() {
      const txt = view.state.doc.toString();
      if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(txt).then(() => true, () => fallbackCopy(txt));
      return Promise.resolve(fallbackCopy(txt));
    },
    cursor: () => view.state.selection.main.head,
    setCursor: (pos) => { pos = Math.max(0, Math.min(pos, view.state.doc.length)); view.dispatch({ selection: { anchor: pos }, scrollIntoView: true }); },
    scrollTop: () => view.scrollDOM.scrollTop,
    setScrollTop: (y) => { view.requestMeasure({ read: () => null, write: () => { view.scrollDOM.scrollTop = y; } }); },
    relint: () => forceLinting(view),
    destroy: () => view.destroy()
  };
  function fallbackCopy(txt) {
    const ta = document.createElement('textarea');
    ta.value = txt; ta.setAttribute('readonly', ''); ta.style.position = 'fixed'; ta.style.opacity = '0'; ta.style.left = '-9999px';
    document.body.appendChild(ta); ta.select();
    let ok = false;
    try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
    ta.remove(); view.focus();
    return ok;
  }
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
