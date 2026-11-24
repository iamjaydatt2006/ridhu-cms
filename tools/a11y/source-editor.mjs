/* The HTML source editor (CodeMirror 6 in the article and page editors) end to end, in a real browser with database
 * checks: every toolbar button, line numbers, highlighting, Find & Replace, safe formatting, keyboard shortcuts, image
 * and video insertion at the cursor, switching to the visual editor and back, full screen, autosave, Ctrl+S and reload,
 * a large paste, deeply nested HTML, and 12 widths from 320 to 1920 px.
 *
 *   node source-editor.mjs http://127.0.0.1:8190 --user=… --pass=… --db=NAME --mysql="mysql -h127.0.0.1 -uroot" --yes
 *        [--browser=firefox] [--firefox=/usr/bin/firefox] [--chrome=…]
 *
 * CHANGES DATA (test copies only, --yes): a copy of a story (saved with Ctrl+S) and one library entry for a bundled image
 * when the library is empty; both removed at the end.
 */
import puppeteer from 'puppeteer-core';
import { existsSync } from 'fs';
import { execFileSync } from 'child_process';
import { join } from 'path';

const args = Object.fromEntries(process.argv.slice(3).map(a => { const s = a.replace(/^--/, ''); const i = s.indexOf('='); return i < 0 ? [s, ''] : [s.slice(0, i), s.slice(i + 1)]; }));
if (!('yes' in args) || !args.db) { console.error('Test copies only: --yes --db=NAME --mysql="mysql …"'); process.exit(2); }
const BASE = (process.argv[2] || 'http://127.0.0.1:8190').replace(/\/$/, '');
const ROOT = process.env.SITE_ROOT || new URL('../..', import.meta.url).pathname;
const FIREFOX = args.browser === 'firefox';
const MYSQL = (args.mysql || 'mysql -h127.0.0.1 -uroot').split(/\s+/);
const sql = s => execFileSync(MYSQL[0], [...MYSQL.slice(1), '-N', '-B', args.db], { input: s, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'], maxBuffer: 64 << 20 }).trim();
const q = s => "'" + String(s).replace(/\\/g, '\\\\').replace(/'/g, "\\'") + "'";
let pass = 0, fail = 0, skipped = 0;
const ok = (c, m, d = '') => { if (c) { pass++; console.log('PASS ' + m); } else { fail++; console.log('FAIL ' + m + (d !== '' ? ' — ' + String(d).slice(0, 500) : '')); } };
const skip = m => { skipped++; console.log('SKIP ' + m); };
const wait = ms => new Promise(r => setTimeout(r, ms));
const T = 'srctest' + Date.now().toString(36);

// ------------------------------------------------------------------ test data: a story, a library image
const cols = sql(`SELECT GROUP_CONCAT(column_name ORDER BY ordinal_position) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'articles' AND column_name <> 'id'`).split(',');
const srcId = sql("SELECT id FROM articles WHERE type = 'article' ORDER BY status = 'published' DESC, id DESC LIMIT 1");
if (!srcId) { console.error('The site needs at least one story (it is copied as test data).'); process.exit(2); }
const sel = cols.map(c => c === 'slug' ? q(T) : c === 'title' ? q('Source test ' + T) : c === 'content' ? q('<p>Start ' + T + '.</p>') : c === 'views' ? '0' : c === 'status' ? "'draft'" : '`' + c + '`').join(',');
sql(`INSERT INTO articles (${cols.map(c => '`' + c + '`').join(',')}) SELECT ${sel} FROM articles WHERE id = ${srcId}`);
const storyId = +sql(`SELECT id FROM articles WHERE slug = ${q(T)}`);
sql(`INSERT IGNORE INTO article_category (article_id, category_id) SELECT ${storyId}, category_id FROM article_category WHERE article_id = ${srcId}`);
if (+sql("SELECT COUNT(*) FROM media WHERE type = 'image' AND status = 'active' AND visibility = 'public'") === 0 && existsSync(join(ROOT, 'assets/img/og-cover.jpg')))
  sql(`INSERT INTO media (url, type, alt_text, title, original_name, filename, mime, format, width, height, size_kb, bytes) VALUES ('assets/img/og-cover.jpg', 'image', 'Cover', 'Cover', '${T}-seed.jpg', 'og-cover.jpg', 'image/jpeg', 'jpg', 1200, 630, 13, 12547)`);
let cleaned = false;
process.on('exit', () => { if (!cleaned) cleanup(); });
function cleanup() {
  if (cleaned) return; cleaned = true;
  for (const t of ['article_authors', 'article_activity_logs', 'article_category', 'article_revision_fields', 'article_revisions', 'article_events', 'article_collaborators', 'article_notifications', 'article_drafts', 'article_draft_checkpoints', 'article_presence', 'article_tag', 'article_extras', 'story_redirects', 'media_usage']) { try { sql(`DELETE FROM ${t} WHERE article_id = ${storyId}`); } catch (e) { /* */ } }
  sql(`DELETE FROM articles WHERE id = ${storyId}`);
  sql(`DELETE FROM media WHERE original_name = '${T}-seed.jpg'`);
}

// ------------------------------------------------------------------ browser
const exe = FIREFOX ? (args.firefox || ['/usr/bin/firefox', '/usr/lib/firefox/firefox'].find(existsSync)) : (args.chrome || ['/usr/bin/google-chrome', '/usr/bin/google-chrome-stable', '/usr/bin/chromium'].find(existsSync));
let b;
try { b = await puppeteer.launch(FIREFOX ? { browser: 'firefox', executablePath: exe, headless: true } : { executablePath: exe, headless: 'new', args: ['--no-sandbox'] }); }
catch (e) { cleanup(); console.error('The browser did not start: ' + e.message.split('\n')[0]); process.exit(2); }
console.log('browser: ' + (await b.version()));
const NAV = FIREFOX ? 'load' : 'networkidle2';
if (!FIREFOX) await b.defaultBrowserContext().overridePermissions(BASE, ['clipboard-read', 'clipboard-write', 'clipboard-sanitized-write']);
const p = await b.newPage();
const errs = [], alerts = [];
p.on('pageerror', e => errs.push(String(e.message || e)));
p.on('console', m => { if (m.type() === 'error' && !/favicon|status of 4\d\d|Failed to load resource|ERR_|net::/.test(m.text())) errs.push(m.text()); });
p.on('dialog', d => { if (d.type() !== 'beforeunload') alerts.push(d.type() + ': ' + d.message()); d.accept().catch(() => {}); });
try { await p.setRequestInterception(true); p.on('request', r => { if (r.isInterceptResolutionHandled && r.isInterceptResolutionHandled()) return; if (!r.url().startsWith(BASE) && !/fonts\.(googleapis|gstatic)/.test(r.url())) return r.respond({ status: 204, body: '' }); r.continue(); }); } catch (e) { /* */ }

const TA = '#f-content';
const MOD = 'Control';
const ready = () => p.waitForFunction(s => { const t = document.querySelector(s); return !!(t && t.ridhuReady); }, { timeout: 20000 }, TA).then(() => wait(400));
const H = () => p.evaluate(s => document.querySelector(s).ridhuGetHtml(), TA);
const mode = () => p.evaluate(s => document.querySelector(s).ridhuMode(), TA);
const setHtml = h => p.evaluate((s, h) => document.querySelector(s).ridhuSetHtml(h), TA, h);
const cm = (fn, ...a) => p.evaluate((s, fn, a) => { const e = document.querySelector(s).ridhuCodeEditor(); return e ? e[fn](...a) : undefined; }, TA, fn, a);
const doc = () => cm('getValue');
/* a check on CodeMirror's view, built here (not with eval in the page: the admin's CSP forbids it) */
const view = (f) => p.evaluate(new Function('s', 'const v = document.querySelector(s).ridhuCodeEditor().view; return (' + String(f) + ')(v);'), TA);
const tool = name => p.evaluate(n => { const b = [...document.querySelectorAll('.ed-tool')].find(x => x.getAttribute('aria-label') === n); if (!b) return 'missing'; if (b.hidden) return 'hidden'; if (b.disabled) return 'disabled'; b.click(); return 'ok'; }, name).then(async r => { await wait(250); return r; });
const toolState = name => p.evaluate(n => { const b = [...document.querySelectorAll('.ed-tool')].find(x => x.getAttribute('aria-label') === n); return b ? { hidden: b.hidden, disabled: b.disabled, pressed: b.getAttribute('aria-pressed') } : null; }, name);
const tab = re => p.evaluate(re => [...document.querySelectorAll('.ed-tab')].find(x => new RegExp(re, 'i').test(x.textContent)).click(), re).then(() => wait(500));
const focusCm = () => p.evaluate(() => document.querySelector('.ed-source .cm-content').focus()).then(() => wait(50));
const key = async (k, ...mods) => { for (const m of mods) await p.keyboard.down(m); await p.keyboard.press(k); for (const m of mods.reverse()) await p.keyboard.up(m); await wait(150); };
const notice = () => p.evaluate(() => { const n = document.querySelector('.ed-notice'); return n && !n.hidden ? n.textContent.trim() : ''; });
/* the line numbers the gutter shows for the rendered lines, and the document's own count */
const gutter = () => p.evaluate(s => {
  const v = document.querySelector(s).ridhuCodeEditor().view;
  const nums = [...document.querySelectorAll('.ed-source .cm-lineNumbers .cm-gutterElement')].filter(e => e.offsetHeight > 0 && /^\d+$/.test(e.textContent)).map(e => +e.textContent);
  const lines = [...v.contentDOM.querySelectorAll(':scope > .cm-line')].length;
  return { nums, lines, docLines: v.state.doc.lines };
}, TA);
const sequential = g => g.nums.length > 0 && g.nums.every((n, i) => i === 0 || n === g.nums[i - 1] + 1) && g.nums[g.nums.length - 1] <= g.docLines;
const search = () => p.evaluate(() => { const r = document.querySelector('.cm-rsearch'); return r ? { open: true, count: r.querySelector('.cm-rs-count').textContent, find: r.querySelector('[name=search]').value, focus: document.activeElement && document.activeElement.name } : { open: false }; });
const setFind = (v, r) => p.evaluate((v, r) => { const f = document.querySelector('.cm-rsearch [name=search]'); f.value = v; f.dispatchEvent(new Event('input', { bubbles: true })); if (r !== undefined) { const x = document.querySelector('.cm-rsearch [name=replace]'); x.value = r; x.dispatchEvent(new Event('input', { bubbles: true })); } }, v, r).then(() => wait(150));
const rsBtn = label => p.evaluate(l => [...document.querySelectorAll('.cm-rsearch button')].find(b => b.getAttribute('aria-label').startsWith(l)).click(), label).then(() => wait(150));

try {
await p.goto(BASE + '/admin/login.php', { waitUntil: NAV });
await p.type('input[name=identifier]', args.user || ''); await p.type('input[name=password]', args.pass || '');
await Promise.all([p.waitForNavigation({ waitUntil: NAV }), p.click('button[type=submit]')]);
await p.setViewport({ width: 1440, height: 900 });
await p.goto(BASE + '/admin/article-edit.php?id=' + storyId, { waitUntil: NAV }); await ready();
const SAMPLE = `<!DOCTYPE html>
<!-- An editor note ${T} -->
<section class="intro" style="color: #333; margin-left: 2em">
  <h2 id="top">Heading &amp; more</h2>
  <p>Text with <a href="https://example.com/?a=1&amp;b=2">a link</a> and <b>bold</b> and <b>more bold</b>.</p>
  <ul>
    <li>One</li>
    <li>Two<ol><li>Nested</li></ol></li>
  </ul>
  <figure class="media"><video controls preload="metadata"><source src="/v.mp4" type="video/mp4"></video></figure>
  <iframe src="https://www.youtube.com/embed/abc" title="Clip"></iframe>
</section>
<style>.intro { color: red; }</style>
<script>var answer = 42; // a comment</script>`;

// ============================================================ the toolbar in each mode
const visTools = await p.evaluate(() => [...document.querySelectorAll('.ed-tool')].filter(b => !b.hidden).map(b => b.getAttribute('aria-label')));
ok(visTools.join() === 'Full screen', 'visual mode shows only Full screen (the source tools are hidden)', visTools.join());
await tab('source');
const names = ['Format', 'Find', 'Replace', 'Undo', 'Redo', 'Copy all', 'Select all', 'Wrap', 'Line numbers', 'Image', 'Video', 'Visual editor', 'Full screen'];
const srcTools = await p.evaluate(() => [...document.querySelectorAll('.ed-tool')].filter(b => !b.hidden).map(b => b.getAttribute('aria-label')));
ok(srcTools.join() === names.join(), 'HTML source shows the 13 tools, in groups', srcTools.join());
ok(await p.evaluate(() => [...document.querySelectorAll('.ed-tool')].every(b => b.type === 'button' && b.getAttribute('aria-label') && b.title)), 'every tool is a button with a name and a tooltip (never submits the form)');
ok(await p.evaluate(() => document.querySelectorAll('.cm-editor').length) === 1 && await p.evaluate(() => document.querySelectorAll('.jodit-container').length) === 1, 'one source editor and one visual editor');
await setHtml(SAMPLE); await wait(300);
const u0 = await toolState('Undo');
ok(u0.disabled === false || u0.disabled === true, 'Undo has a state');

// ============================================================ highlighting
const hl = await p.evaluate(() => {
  const col = (txt) => { const sp = [...document.querySelectorAll('.ed-source .cm-line span')].find(s => s.textContent === txt); return sp ? getComputedStyle(sp).color : ''; };
  const it = (txt) => { const sp = [...document.querySelectorAll('.ed-source .cm-line span')].find(s => s.textContent.includes(txt)); return sp ? getComputedStyle(sp).fontStyle + ' ' + getComputedStyle(sp).color : ''; };
  return { tag: col('section'), attr: col('class'), val: col('"intro"'), entity: col('&amp;'), doctype: it('DOCTYPE'), comment: it('An editor note'), cssProp: col('color'), jsVar: col('answer'), jsComment: it('a comment'), num: col('42') };
});
const rgb = h => 'rgb(' + [1, 3, 5].map(i => parseInt(h.slice(i, i + 2), 16)).join(', ') + ')';
ok(hl.tag === rgb('#1a5fb4') && hl.attr === rgb('#8a3f00') && hl.val === rgb('#0a6e38') && hl.entity === rgb('#a3004f'), 'highlighting: elements, attributes, values and entities have their own colours', JSON.stringify(hl));
ok(/italic/.test(hl.comment) && hl.doctype.includes(rgb('#6d28d9')), 'highlighting: comments (italic) and the DOCTYPE', JSON.stringify(hl));
ok(hl.cssProp === rgb('#8a3f00') && /italic/.test(hl.jsComment) && hl.num === rgb('#9a4d00'), 'highlighting: CSS in <style> and style="", JavaScript in <script>', JSON.stringify(hl));
const look = await p.evaluate(() => {
  const c = document.querySelector('.ed-source .cm-scroller'), g = document.querySelector('.ed-source .cm-gutters'), ln = document.querySelector('.ed-source .cm-content');
  return { mono: /monospace/.test(getComputedStyle(c).fontFamily), lh: parseFloat(getComputedStyle(c).lineHeight) / parseFloat(getComputedStyle(c).fontSize), gutterBorder: getComputedStyle(g).borderRightWidth, guides: document.querySelectorAll('.ed-source .cm-indentGuides').length, active: !!document.querySelector('.ed-source .cm-activeLine') };
});
ok(look.mono && look.lh > 1.5 && look.lh < 1.8 && look.gutterBorder === '1px' && look.guides > 3 && look.active, 'monospace, line height 1.65, a separated gutter, indentation guides, the active line', JSON.stringify(look));

// ============================================================ line numbers
let g = await gutter();
ok(sequential(g) && g.nums[0] === 1 && g.nums.length === g.lines, 'line numbers start at 1 and follow the lines', JSON.stringify(g));
await cm('setCursor', 0); await focusCm(); await key('End'); await key('Enter'); await p.keyboard.type('<p>inserted</p>'); await wait(200);
g = await gutter();
ok(sequential(g) && g.docLines === SAMPLE.split('\n').length + 1, 'after inserting a line: one more, still sequential', JSON.stringify(g));
await key('z', MOD); await key('z', MOD); await wait(200);
g = await gutter();
ok(sequential(g) && g.docLines === SAMPLE.split('\n').length && (await doc()) === SAMPLE, 'after undo: the original lines again', g.docLines);
await key('y', MOD); await wait(200);
ok((await gutter()).docLines >= SAMPLE.split('\n').length, 'after redo: numbered again');
await cm('setValue', SAMPLE, { keepHistory: true }); await wait(100);
// delete three lines
await cm('setCursor', SAMPLE.indexOf('  <ul>')); await focusCm();
for (let i = 0; i < 3; i++) await key('k', MOD, 'Shift');       // CodeMirror's "delete line" (Ctrl+Shift+K)
g = await gutter();
ok(sequential(g) && g.docLines === SAMPLE.split('\n').length - 3, 'after deleting lines: sequential, three fewer', JSON.stringify(g));
await cm('setValue', SAMPLE, { keepHistory: true });
// wrapping: a long line is one number
await cm('setValue', '<p>' + 'word '.repeat(120) + '</p>\n<p>next</p>', { keepHistory: true }); await wait(300);
const wr = await p.evaluate(() => { const g = [...document.querySelectorAll('.ed-source .cm-lineNumbers .cm-gutterElement')].filter(e => /^\d+$/.test(e.textContent) && e.offsetHeight > 0); const l = document.querySelector('.ed-source .cm-content > .cm-line'); return { nums: g.map(e => e.textContent).join(), h1: g[0].offsetHeight, line: l.offsetHeight, lh: parseFloat(getComputedStyle(l).lineHeight) }; });
ok(wr.nums === '1,2' && wr.h1 > wr.lh * 2 && Math.abs(wr.h1 - wr.line) < 2, 'wrapped lines do not add numbers; the number spans its wrapped line', JSON.stringify(wr));
await cm('setValue', '<div>\n  <p>' + 'indented text '.repeat(40) + '</p>\n</div>', { keepHistory: true }); await wait(300);
const hang = await p.evaluate(() => { const l = document.querySelectorAll('.ed-source .cm-content > .cm-line')[1]; const r = document.createRange(); const tn = [...l.querySelectorAll('*')].concat(l).flatMap(e => [...e.childNodes]).filter(n => n.nodeType === 3 && n.data.trim()); const first = l.querySelector('span'); const rects = []; tn.forEach(n => { r.selectNodeContents(n); rects.push(...r.getClientRects()); }); const tops = [...new Set(rects.map(x => Math.round(x.top)))]; const leftOf = top => Math.min(...rects.filter(x => Math.round(x.top) === top).map(x => x.left)); return { lines: tops.length, first: Math.round(first.getBoundingClientRect().left), cont: Math.round(leftOf(tops[1])) }; });
ok(hang.lines > 1 && Math.abs(hang.first - hang.cont) <= 2, 'a wrapped indented line continues under its text (hanging indent)', JSON.stringify(hang));
// toggles
await cm('setValue', SAMPLE, { keepHistory: true }); await wait(100);
await tool('Line numbers');
ok(!(await p.$('.ed-source .cm-lineNumbers')) && (await toolState('Line numbers')).pressed === 'false', 'Line numbers off: the gutter numbers go, the button says off');
await tool('Wrap');
ok(!(await p.$('.ed-source .cm-lineWrapping')) && (await toolState('Wrap')).pressed === 'false', 'Wrap off: lines scroll sideways, the button says off');
// the settings survive a trip to the visual editor (with an edit there: a new document)
await tab('visual'); await p.evaluate(() => { const ed = document.querySelector('.jodit-wysiwyg'); ed.focus(); }); await p.keyboard.type(' x'); await wait(900); await tab('source');
ok(!(await p.$('.ed-source .cm-lineNumbers')) && !(await p.$('.ed-source .cm-lineWrapping')) && (await toolState('Wrap')).pressed === 'false' && (await toolState('Line numbers')).pressed === 'false', 'Wrap and Line numbers keep their setting after the visual editor (buttons and editor agree)');
await tool('Line numbers'); await tool('Wrap');
ok(!!(await p.$('.ed-source .cm-lineNumbers')) && !!(await p.$('.ed-source .cm-lineWrapping')) && (await toolState('Wrap')).pressed === 'true' && (await toolState('Line numbers')).pressed === 'true', 'and both back on');

// ============================================================ Format, undo, redo
const messy = '<section><div class="a"><p>One <b>two</b> three</p><ul><li>x</li><li>y</li></ul><pre>  keep\n    this</pre><iframe src="https://www.youtube.com/embed/abc" title="t"></iframe><video controls><source src="/v.mp4" type="video/mp4"></video></div><style>p{color:red}</style><script>var a=1;</script><!-- note --></section>';
await cm('setValue', messy, { keepHistory: true }); await cm('setCursor', messy.indexOf('three')); await wait(100);
await tool('Format');
const f1 = await doc();
const sig = s => s.replace(/\s+/g, '');
ok(f1 !== messy && f1.split('\n').length > 8 && /\n    <p>One <b>two<\/b> three<\/p>/.test(f1), 'Format indents nested elements, inline elements stay on their line', f1);
ok(sig(f1) === sig(messy) && f1.includes('<pre>  keep\n    this</pre>') && f1.includes('<style>p{color:red}</style>') && f1.includes('<script>var a=1;</script>') && f1.includes('<!-- note -->'), 'Format keeps every element, attribute, iframe, video, <pre>, style, script and comment', f1);
const cur = await cm('cursor');
ok(f1.slice(cur, cur + 5) === 'three', 'the cursor stays on the same word after formatting', f1.slice(cur, cur + 10));
g = await gutter();
ok(sequential(g) && g.docLines === f1.split('\n').length, 'line numbers follow the formatted text', JSON.stringify(g));
ok(/Formatted/.test(await notice()), 'Format says what it did', await notice());
await tool('Undo');
ok((await doc()) === messy && (await toolState('Redo')).disabled === false, 'Undo restores the text before formatting; Redo becomes available');
await tool('Redo');
ok((await doc()) === f1, 'Redo formats again');
await tool('Format');
ok(/already formatted/.test(await notice()) && (await doc()) === f1, 'formatting formatted HTML changes nothing and says so');
// a formatter failure changes nothing
await p.evaluate(() => { window.__hb = window.html_beautify; window.html_beautify = () => { throw new Error('test failure'); }; });
await cm('setValue', messy, { keepHistory: true }); await tool('Format');
ok((await doc()) === messy && /could not be formatted/.test(await notice()), 'a formatter error is shown; the HTML is unchanged', await notice());
// a "formatter" that would change the meaning is refused
await p.evaluate(() => { window.html_beautify = (h) => window.__hb(h).replace('three', 'THREE'); });
await tool('Format');
ok((await doc()) === messy && /would change this HTML/.test(await notice()), 'a result that changes the text is refused; the HTML is unchanged', await notice());
await p.evaluate(() => { window.html_beautify = window.__hb; });
// Ctrl+Shift+F
await focusCm(); await key('KeyF', MOD, 'Shift'); await wait(200);
ok((await doc()) === f1, 'Ctrl+Shift+F formats');
// undo / redo buttons follow the history
await cm('setValue', '<p>a</p>'); await wait(100);
ok((await toolState('Undo')).disabled && (await toolState('Redo')).disabled, 'Undo and Redo are disabled with nothing to undo or redo');
await focusCm(); await key('End', MOD); await p.keyboard.type('b'); await wait(150);
ok(!(await toolState('Undo')).disabled && (await toolState('Redo')).disabled, 'after typing: Undo enabled');
await tool('Undo');
ok((await doc()) === '<p>a</p>' && !(await toolState('Redo')).disabled, 'the Undo button undoes; Redo enabled');
await tool('Redo');
ok((await doc()) === '<p>a</p>b', 'the Redo button redoes');

// ============================================================ Find & Replace
await cm('setValue', SAMPLE, { keepHistory: true }); await wait(100);
await tool('Find');
let s = await search();
ok(s.open && s.focus === 'search', 'Find opens the search panel, focus in the search field');
await setFind('<b>');
s = await search();
ok(/^2 matches$/.test(s.count), 'the match count', s.count);
await p.keyboard.press('Enter'); await wait(150);
ok(/^1 of 2$/.test((await search()).count), 'Enter: next match ("1 of 2")', (await search()).count);
await rsBtn('Next match'); ok(/^2 of 2$/.test((await search()).count), 'next button: 2 of 2');
await rsBtn('Previous match'); ok(/^1 of 2$/.test((await search()).count), 'previous button: 1 of 2');
await setFind('SECTION'); ok(/2 matches/.test((await search()).count), 'case-insensitive by default');
await rsBtn('Match case'); ok(/No results/.test((await search()).count), 'Match case: no match for upper case', (await search()).count);
await rsBtn('Match case');
await setFind('li'); const liAll = (await search()).count;
await rsBtn('Whole words'); const liWord = (await search()).count;
ok(parseInt(liAll) > parseInt(liWord) && parseInt(liWord) > 0, 'Whole words counts fewer matches ("li" in "link" no longer)', liAll + ' → ' + liWord);
await rsBtn('Whole words');
await rsBtn('Regular expression'); await setFind('[');
ok(/Invalid pattern/.test((await search()).count), 'an invalid regular expression is reported');
await setFind('<(/?)b>', '<$1strong>');
ok(/(^| of )4( matches)?$/.test((await search()).count), 'a regular expression finds the opening and closing tags', (await search()).count);
await rsBtn('Replace all');
const rd = await doc();
ok(!/<\/?b>/.test(rd) && (rd.match(/<\/?strong>/g) || []).length === 4, 'Replace all replaces the HTML tags (with capture groups)', rd.slice(0, 300));
ok(/No results/.test((await search()).count), 'the count follows the replacement');
g = await gutter(); ok(sequential(g), 'line numbers stay sequential after replacing');
await rsBtn('Regular expression');
await setFind('One', 'Uno'); await p.keyboard.press('Enter'); await wait(100);
await rsBtn('Replace the current'); ok((await doc()).includes('<li>Uno</li>'), 'Replace: the current match');
await key('z', MOD); await wait(100);
await p.evaluate(() => document.querySelector('.cm-rsearch [name=search]').focus());
await key('z', MOD); await wait(100);
await rsBtn('Clear the search');
ok((await search()).find === '' && (await search()).count === '', 'Clear empties the search');
await p.evaluate(() => document.querySelector('.cm-rsearch [name=search]').focus()); await p.keyboard.press('Escape'); await wait(150);
ok(!(await search()).open && await p.evaluate(() => document.activeElement.classList.contains('cm-content')), 'Escape closes the panel and returns to the code');
await focusCm(); await key('h', MOD);
s = await search(); ok(s.open && s.focus === 'replace', 'Ctrl+H opens Replace');
await p.keyboard.press('Escape'); await focusCm(); await key('f', MOD);
s = await search(); ok(s.open && s.focus === 'search', 'Ctrl+F opens Find');
await p.keyboard.press('Escape');
await tool('Replace'); s = await search(); ok(s.open && s.focus === 'replace', 'the Replace button opens the panel in the replace field');
await p.keyboard.press('Escape');

// ============================================================ Copy all, Select all, Ctrl+A, Ctrl+C
await cm('setValue', SAMPLE, { keepHistory: true });
await tool('Copy all');
if (!FIREFOX) {
  const clip = await p.evaluate(() => navigator.clipboard.readText().catch(e => 'ERR ' + e.message));
  ok(clip === SAMPLE && /copied/.test(await notice()), 'Copy all puts the whole HTML on the clipboard', clip.slice(0, 80));
} else ok(/copied/.test(await notice()), 'Copy all reports the copy (the clipboard is not readable in this browser\'s automation)', await notice());
await tool('Select all');
ok(await view(v => v.state.selection.main.from === 0 && v.state.selection.main.to === v.state.doc.length && v.hasFocus), 'Select all selects the whole HTML, focus in the code');
await cm('setCursor', 5); await focusCm(); await key('a', MOD);
ok(await view(v => v.state.selection.main.to - v.state.selection.main.from === v.state.doc.length), 'Ctrl+A selects all');
if (!FIREFOX) {
  await cm('setCursor', 0); await focusCm(); await key('End', 'Shift'); await key('c', MOD); await wait(150);
  ok(await p.evaluate(() => navigator.clipboard.readText()) === SAMPLE.split('\n')[0], 'Ctrl+C copies the selection');
}

// ============================================================ Tab, Shift+Tab
await cm('setValue', '<ul>\n<li>a</li>\n</ul>', { keepHistory: true }); await cm('setCursor', 5); await focusCm(); await key('Home');
await key('Tab'); ok((await doc()).split('\n')[1] === '  <li>a</li>', 'Tab indents the line', await doc());
await key('Tab', 'Shift'); ok((await doc()).split('\n')[1] === '<li>a</li>', 'Shift+Tab outdents it', await doc());

// ============================================================ image and video at the cursor
const media = +sql("SELECT COUNT(*) FROM media WHERE type = 'image' AND status = 'active' AND visibility = 'public'");
await cm('setValue', '<p>Before</p>\n<p>After</p>', { keepHistory: true }); await cm('setCursor', '<p>Before</p>'.length);
await tool('Image');
ok(await p.evaluate(() => !!document.querySelector('.ed-dialog')), 'Image opens the Insert image dialog');
if (media > 0) {
  await p.evaluate(() => document.querySelector('.ed-dialog [data-lib]').click());
  await p.waitForSelector('.media-modal.open .media-pick-item', { timeout: 10000 }); await wait(300);
  ok(await p.evaluate(() => +getComputedStyle(document.querySelector('.media-modal')).zIndex > +getComputedStyle(document.querySelector('.ed-dialog')).zIndex), 'the Media Library opens above it');
  await p.evaluate(() => document.querySelector('.media-modal .media-pick-item').click()); await wait(100);
  await p.evaluate(() => document.querySelector('.media-modal [data-mp-ok]').click()); await wait(500);
  await p.evaluate(() => { const a = document.querySelector('.ed-dialog [name=alt]'); a.value = 'Source picture'; a.dispatchEvent(new Event('input', { bubbles: true })); });
  await p.evaluate(() => document.querySelector('.ed-dialog [data-ok]').click()); await wait(500);
  const d1 = await doc();
  ok(/^<p>Before<\/p><figure class="image"><img src="[^"]+" alt="Source picture"[^>]*><\/figure>\n<p>After<\/p>$/.test(d1), 'the image is inserted exactly at the cursor; the rest is unchanged', d1);
  ok(await view(v => v.hasFocus) && (await cm('cursor')) === d1.indexOf('\n<p>After'), 'focus and cursor return to the code, after the image');
} else { skip('the library has no image'); await p.keyboard.press('Escape'); }
await cm('setValue', '<p>Before</p>\n<p>After</p>', { keepHistory: true }); await cm('setCursor', '<p>Before</p>\n'.length);
await tool('Video');
await p.evaluate(() => { const c = document.querySelector('.ed-dialog [name=code]'); c.value = 'https://www.youtube.com/watch?v=aqz-KE-bpKQ'; c.dispatchEvent(new Event('input', { bubbles: true })); });
await p.evaluate(() => document.querySelector('.ed-dialog [data-ok]').click()); await wait(400);
ok((await doc()) === '<p>Before</p>\n<figure class="media"><oembed url="https://www.youtube.com/watch?v=aqz-KE-bpKQ"></oembed></figure><p>After</p>', 'the video is inserted at the cursor', await doc());
await cm('setValue', '<p>x</p>', { keepHistory: true }); await cm('setCursor', 3);
await tool('Image'); await p.keyboard.press('Escape'); await wait(300);
ok((await doc()) === '<p>x</p>' && (await cm('cursor')) === 3 && await view(v => v.hasFocus), 'closing the dialog without inserting: nothing changes, the cursor is where it was');

// ============================================================ visual editor and back
await cm('setValue', SAMPLE.replace('<!DOCTYPE html>\n', ''), { keepHistory: true }); await cm('setCursor', 120); await wait(100);
const beforeSwitch = await doc();
await tool('Visual editor');
ok(await mode() === 'visual' && (await H()).includes('Nested') && (await H()).includes('youtube.com/embed/abc'), 'Visual editor: the content is there');
await tab('source');
ok(await mode() === 'source' && (await doc()) === beforeSwitch && (await cm('cursor')) === 120 && (await cm('canUndo')), 'back to HTML source without visual edits: the same text, cursor and undo history');
await tab('visual'); await p.evaluate(() => { const ed = document.querySelector('.jodit-wysiwyg'); ed.focus(); const h = ed.querySelector('h2'); const r = document.createRange(); r.selectNodeContents(h); r.collapse(false); getSelection().removeAllRanges(); getSelection().addRange(r); });
await p.keyboard.type(' changed'); await wait(900); await tab('source');
ok((await doc()).includes('Heading &amp; more changed</h2>') && (await doc()).includes('<iframe'), 'a visual edit shows in HTML source, nothing else lost');
ok(await p.evaluate(() => document.querySelectorAll('.cm-editor').length === 1 && document.querySelectorAll('.jodit-container').length === 1), 'switching modes never creates a second editor');

// ============================================================ full screen
const r0 = await p.evaluate(() => { const r = document.querySelector('.ed').getBoundingClientRect(); return [r.width, r.height].map(Math.round); });
await tool('Full screen');
const fs = await p.evaluate(() => { const e = document.querySelector('.ed'), r = e.getBoundingClientRect(), c = document.querySelector('.ed-source .cm-editor').getBoundingClientRect(), t = document.querySelector('.ed-tools').getBoundingClientRect(); return { full: e.classList.contains('is-full'), fill: Math.round(r.width) === innerWidth && Math.round(r.height) === innerHeight, cmBottom: Math.round(c.bottom), vh: innerHeight, cmH: Math.round(c.height), tools: t.top >= 0 && t.bottom < 200, nums: !!document.querySelector('.ed-source .cm-lineNumbers'), lock: getComputedStyle(document.documentElement).overflow === 'hidden' || document.documentElement.classList.contains('ed-lock'), label: [...document.querySelectorAll('.ed-tool')].pop().getAttribute('aria-label') }; });
ok(fs.full && fs.fill && fs.cmH > fs.vh * 0.6 && fs.cmBottom <= fs.vh && fs.tools && fs.nums && fs.label === 'Exit full screen', 'Full screen: the whole window, toolbar on top, the code fills the rest, line numbers kept', JSON.stringify(fs));
const sc = await view(v => { v.scrollDOM.scrollTop = 0; return true; });
await focusCm(); await p.keyboard.press('Escape'); await wait(300);
const r1 = await p.evaluate(() => { const r = document.querySelector('.ed').getBoundingClientRect(); return [r.width, r.height].map(Math.round); });
ok(!(await p.evaluate(() => document.querySelector('.ed').classList.contains('is-full'))) && r1[0] === r0[0] && Math.abs(r1[1] - r0[1]) < 4 && sc, 'Escape leaves full screen; the layout is as before', JSON.stringify([r0, r1]));

// ============================================================ large paste, nested HTML, performance
const big = Array.from({ length: 4000 }, (_, i) => `<p data-i="${i}">Paragraph ${i} with <a href="/x/${i}">a link</a> &amp; text.</p>`).join('\n');
await cm('setValue', '', { keepHistory: true }); await focusCm();
// Chrome: a real paste event; Firefox ignores the data of a paste event made by a script, so there the same text arrives as
// CodeMirror's own paste transaction
const pasteMs = FIREFOX
  ? await p.evaluate((s, t) => { const v = document.querySelector(s).ridhuCodeEditor().view; const t0 = performance.now(); v.dispatch(v.state.replaceSelection(t), { userEvent: 'input.paste', scrollIntoView: true }); return performance.now() - t0; }, TA, big)
  : await p.evaluate(t => { const c = document.querySelector('.ed-source .cm-content'); const dt = new DataTransfer(); dt.setData('text/plain', t); const t0 = performance.now(); c.dispatchEvent(new ClipboardEvent('paste', { clipboardData: dt, bubbles: true, cancelable: true })); return performance.now() - t0; }, big);
await wait(400);
const bigDoc = await doc();
ok(bigDoc === big || bigDoc.replace(/\r/g, '') === big, 'a large paste (4,000 lines, ' + Math.round(big.length / 1024) + ' KB' + (FIREFOX ? ', as a paste transaction' : '') + ') arrives complete', bigDoc.length + ' vs ' + big.length);
ok(pasteMs < 1500, 'the paste takes ' + Math.round(pasteMs) + ' ms');
await cm('setCursor', bigDoc.length); await wait(400);
g = await gutter();
ok(sequential(g) && g.nums[g.nums.length - 1] === 4000 && g.lines < 400, 'at the end: numbered up to 4,000, and only the visible lines are drawn (' + g.lines + ')', JSON.stringify({ last: g.nums.slice(-2), drawn: g.lines }));
const t0 = Date.now(); await focusCm(); await p.keyboard.type('typing in a big document'); const typeMs = Date.now() - t0;
ok((await doc()).endsWith('typing in a big document') && typeMs < 6000, 'typing stays responsive in a large document (' + typeMs + ' ms for 24 characters)');
const nested = Array.from({ length: 30 }, (_, i) => `<div class="l${i}">`).join('') + 'deep' + '</div>'.repeat(30);
await cm('setValue', nested, { keepHistory: true }); await tool('Format');
const nd = await doc();
const ndl = nd.split('\n');
ok(ndl.length === 59 && ndl.every((l, i) => i > 29 || l.startsWith(' '.repeat(2 * i) + '<div class="l' + i + '">')) && ndl[29].endsWith('deep</div>') && sig(nd) === sig(nested), 'deeply nested HTML (30 levels) formats with one level per line, nothing lost', ndl.slice(27, 32).join('|'));
ok(await p.evaluate(() => document.querySelectorAll('.ed-source .cm-indentGuides').length) > 20, 'indentation guides on the nested lines');

// ============================================================ autosave, Ctrl+S, reload
await cm('setValue', '<h2>Saved ' + T + '</h2>\n<p>Body text ' + T + '.</p>'); await wait(100);
await focusCm(); await key('End', MOD); await p.keyboard.type('\n<p>Typed last ' + T + '</p>');
await p.waitForFunction(t => [...document.querySelectorAll('[role=status], .cl-state, .as-state, #autosaveState, .collab-state')].some(e => /saved/i.test(e.textContent)), { timeout: 15000 }, T).catch(() => {});
await wait(2500);
const draft = sql(`SELECT COUNT(*) FROM article_drafts WHERE article_id = ${storyId} AND fields LIKE '%Typed last ${T}%'`);
ok(+draft >= 1, 'autosave stores the source text as the working copy', draft);
await p.evaluate(() => { window.__before = 1; });
await focusCm(); await key('s', MOD);
// the save reloads the editor: wait for the new page (the old one has the marker) and its editor
await p.waitForFunction(() => !window.__before && document.querySelector('#f-content') && document.querySelector('#f-content').ridhuReady, { timeout: 30000, polling: 200 }).catch(() => {});
await wait(800);
const saved = sql(`SELECT content FROM articles WHERE id = ${storyId}`);
ok(saved.includes('Typed last ' + T) && saved.includes('<h2>Saved ' + T + '</h2>'), 'Ctrl+S saves the story with the page\'s own Save (typed text included)', saved.slice(0, 200));
ok((await H()).includes('Typed last ' + T), 'after the reload the editor shows the saved text');
ok(alerts.length === 0, 'Ctrl+S did not open the browser\'s "Save page"', alerts.join());

// ============================================================ 12 widths
await p.evaluate(() => { const t = document.querySelector('#f-content'); if (t.ridhuMode() !== 'source') [...document.querySelectorAll('.ed-tab')].find(x => /source/i.test(x.textContent)).click(); });
await wait(500);
await setHtml(SAMPLE); await wait(300);
for (const [w, h] of [[320, 568], [360, 740], [375, 667], [390, 844], [414, 896], [480, 800], [768, 1024], [1024, 768], [1280, 800], [1366, 768], [1440, 900], [1920, 1080]]) {
  await p.setViewport({ width: w, height: h, isMobile: w < 768, hasTouch: w < 1024 }); await wait(500);
  // a change of isMobile / hasTouch reloads the page: open HTML source again with the sample
  await ready();
  if (await mode() !== 'source') { await tab('source'); await setHtml(SAMPLE); await wait(300); }
  await p.evaluate(() => document.querySelector('.ed').scrollIntoView({ block: 'start' }));
  const miss = await p.evaluate(() => ['.ed', '.ed-source .cm-editor', '.ed-source .cm-gutters', '.ed-source .cm-scroller'].filter(x => !document.querySelector(x)).join() + ' mode=' + document.querySelector('#f-content').ridhuMode());
  if (/\./.test(miss.split(' mode=')[0])) { ok(false, `${w}: the source editor is on the page`, miss); continue; }
  const L = await p.evaluate(() => {
    const ed = document.querySelector('.ed'), er = ed.getBoundingClientRect(), cm = document.querySelector('.ed-source .cm-editor').getBoundingClientRect(), gut = document.querySelector('.ed-source .cm-gutters').getBoundingClientRect();
    const btns = [...document.querySelectorAll('.ed-tool')].filter(b => !b.hidden).map(b => b.getBoundingClientRect());
    const overlap = btns.some((a, i) => btns.some((c, j) => j > i && a.left < c.right - 1 && c.left < a.right - 1 && a.top < c.bottom - 1 && c.top < a.bottom - 1));
    const inside = btns.every(r => r.left >= er.left - 1 && r.right <= er.right + 1);
    const touch = matchMedia('(pointer: coarse)').matches ? btns.every(r => r.width >= 44 && r.height >= 44) : btns.every(r => r.height >= 30);
    const sv = document.querySelector('.ed-source .cm-scroller');
    return { page: document.documentElement.scrollWidth <= innerWidth, overlap, inside, touch, fill: Math.abs(cm.width - er.width) <= 2, gut: Math.round(gut.width), cmw: Math.round(cm.width), narrow: ed.classList.contains('ed-narrow'),
      noSide: sv.scrollWidth <= sv.clientWidth + 1, h: Math.round(cm.height) };
  });
  ok(L.page && !L.overlap && L.inside && L.touch && L.fill && L.noSide && L.gut < Math.max(70, L.cmw * 0.2) && L.h >= 300, `${w}×${h}: toolbar fits without overlaps (${L.narrow ? 'icons' : 'labels'}), code full width (${L.cmw} px, gutter ${L.gut} px), no sideways scrolling`, JSON.stringify(L));
  if (w === 390 || w === 768 || w === 1920) {
    await tool('Full screen');
    const F = await p.evaluate(() => { const r = document.querySelector('.ed').getBoundingClientRect(), c = document.querySelector('.ed-source .cm-editor').getBoundingClientRect(); const last = [...document.querySelectorAll('.ed-tool')].filter(b => !b.hidden).pop().getBoundingClientRect(); return Math.round(r.width) === innerWidth && Math.round(r.height) === innerHeight && c.bottom <= innerHeight && c.height > innerHeight * 0.45 && last.bottom <= innerHeight && document.documentElement.scrollWidth <= innerWidth; });
    ok(F, `${w}: full screen fits the window, every tool reachable`);
    await tool('Exit full screen');
  }
}
await p.setViewport({ width: 1440, height: 900 });

ok(errs.length === 0, 'no JavaScript errors', errs.join(' | '));
} catch (e) {
  fail++; console.log('FAIL the test stopped: ' + (e && e.stack || e));
} finally {
  await b.close().catch(() => {});
  cleanup();
}
console.log(`\n${pass} passed, ${fail} failed${skipped ? ', ' + skipped + ' skipped' : ''}`);
process.exit(fail ? 1 : 0);
