/* Rich-text editor (Jodit visual + CodeMirror 6 HTML source), end to end in real Chrome, with database checks.
 *
 *   SITE_ROOT=/path/to/site node editor.mjs http://127.0.0.1:8189 --user=… --pass=… --db=NAME --mysql="mysql -h127.0.0.1 -uroot" --yes
 *
 * CHANGES DATA (test copies only, --yes): creates two stories (a copy of a published story and a live blog), uploads
 * test images, saves a static page and puts its text back, and removes everything it created at the end.
 *
 * Checks, on the article editor unless noted:
 *  - loading: one editor per field, every toolbar button, visual mode, source tools hidden, no JavaScript errors;
 *  - every formatting button produces the expected HTML (inline styles, headings, lists, quote, code, mark, colour,
 *    font, size, line height, alignment, indent, link, table, special characters, horizontal line, remove formatting,
 *    undo / redo, find and replace);
 *  - HTML source (CodeMirror 6): line numbers, folding, active line, highlighting, matching tags and brackets,
 *    automatic closing tags, autocompletion, diagnostics, find / replace panel, multiple cursors, Format, Undo, Redo,
 *    Select all, Copy all, wrap and line-number toggles, Return to Visual;
 *  - synchronisation: the typography fixture round-trips without loss, without duplicate wrappers and without
 *    whitespace churn (source → visual → source unchanged gives the exact text; five round trips are stable);
 *    markup the visual editor cannot keep is reported before switching; script / event handlers / javascript: links
 *    never run inside the admin;
 *  - images: validation, upload with visible progress, cancel, duplicate detection, Media Library, alternative text,
 *    caption, credit, position and width; editing an existing image (double-click);
 *  - video and embeds: links, embed code and video files become the stored media markup;
 *  - autosave from typing in both modes (confirmed in article_drafts), Update stores the HTML, the public page
 *    renders it, a reload shows it;
 *  - layout at 320, 390, 768, 1024, 1440 and 1920 px: no sideways scrolling, the toolbar inside the viewport and
 *    under the admin header while scrolling, the "…" menu on phones, the source editor usable; full screen and Escape;
 *  - the live-update and static-page editors load and save; robots.txt and Integrations use CodeMirror 6.
 */
import puppeteer from 'puppeteer-core';
import { existsSync, readFileSync, mkdtempSync } from 'fs';
import { execFileSync } from 'child_process';
import { join } from 'path';
import { tmpdir } from 'os';

const args = Object.fromEntries(process.argv.slice(3).map(a => { const s = a.replace(/^--/, ''); const i = s.indexOf('='); return i < 0 ? [s, ''] : [s.slice(0, i), s.slice(i + 1)]; }));
if (!('yes' in args) || !args.db) { console.error('Test copies only: --yes --db=NAME --mysql="mysql …"'); process.exit(2); }
const BASE = (process.argv[2] || 'http://127.0.0.1:8189').replace(/\/$/, '');
const ROOT = process.env.SITE_ROOT || '';
const MYSQL = (args.mysql || 'mysql -h127.0.0.1 -uroot').split(/\s+/);
const sql = q => execFileSync(MYSQL[0], [...MYSQL.slice(1), '-N', '-B', args.db], { input: q, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'], maxBuffer: 64 << 20 }).trim();   // the query on stdin: no length limit
const q = s => "'" + String(s).replace(/\\/g, '\\\\').replace(/'/g, "\\'") + "'";
const chrome = args.chrome || ['/usr/bin/google-chrome', '/usr/bin/google-chrome-stable', '/usr/bin/chromium'].find(existsSync);
let pass = 0, fail = 0;
const ok = (c, m, d = '') => { if (c) { pass++; console.log('PASS ' + m); } else { fail++; console.log('FAIL ' + m + (d !== '' ? ' — ' + String(d).slice(0, 400) : '')); } };
const wait = ms => new Promise(r => setTimeout(r, ms));
const here = new URL('.', import.meta.url).pathname;
const fixture = readFileSync(join(here, '../fixtures/typography.html'), 'utf8');
const me = sql(`SELECT id FROM users WHERE username = ${q(args.user || '')}`);
const STAMP = Date.now().toString(36);

// ------------------------------------------------------------------ test data: a copy of a published story, a live blog
const cols = sql(`SELECT GROUP_CONCAT(column_name ORDER BY ordinal_position) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'articles' AND column_name <> 'id'`).split(',');
const srcId = sql("SELECT id FROM articles WHERE type = 'article' ORDER BY status = 'published' DESC, id DESC LIMIT 1");
if (!srcId) { console.error('The site needs at least one story (it is copied as test data).'); process.exit(2); }
function cloneStory(slug, title, type) {
  const sel = cols.map(c => c === 'slug' ? q(slug) : c === 'title' ? q(title) : c === 'type' ? q(type) : c === 'content' ? q('<p>Editor test story.</p>') : c === 'views' ? '0' : c === 'status' ? "'published'" : c === 'published_at' ? 'IFNULL(published_at, NOW())' : '`' + c + '`').join(',');
  sql(`INSERT INTO articles (${cols.map(c => '`' + c + '`').join(',')}) SELECT ${sel} FROM articles WHERE id = ${srcId}`);
  const id = +sql(`SELECT id FROM articles WHERE slug = ${q(slug)}`);
  sql(`INSERT IGNORE INTO article_category (article_id, category_id) SELECT ${id}, category_id FROM article_category WHERE article_id = ${srcId}`);
  return id;
}
const storySlug = 'editor-test-' + STAMP, liveSlug = 'editor-live-' + STAMP;
const storyId = cloneStory(storySlug, 'Editor test ' + STAMP, 'article');
const liveId = cloneStory(liveSlug, 'Editor live test ' + STAMP, 'live_blog');
sql(`INSERT INTO live_blogs (article_id, title, state, auto_publish) VALUES (${liveId}, 'Editor live test', 'live', 1)`);
const pageSlug = sql("SELECT slug FROM pages ORDER BY slug LIMIT 1");
// exact copies (mysql's batch output escapes newlines and backslashes): base64 out, FROM_BASE64 back
const b64 = s => sql(s).replace(/\\n|\s/g, '');
const unb64 = s => Buffer.from(s, 'base64').toString('utf8');
const pageBody64 = b64(`SELECT TO_BASE64(body) FROM pages WHERE slug = ${q(pageSlug)}`), pageBody = unb64(pageBody64);

// test images (PHP GD, as ui-flows.mjs does): a large noisy PNG (slow upload), a small JPEG, a text file
const dir = mkdtempSync(join(tmpdir(), 'edtest-'));
execFileSync('php', ['-r', `
  $im = imagecreatetruecolor(900, 700); mt_srand(${parseInt(STAMP.slice(-6), 36) % 100000});
  for ($y = 0; $y < 700; $y += 2) for ($x = 0; $x < 900; $x += 2) imagefilledrectangle($im, $x, $y, $x + 1, $y + 1, mt_rand(0, 0xffffff));
  imagepng($im, '${dir}/edtest-noise-${STAMP}.png', 0);
  $s = imagecreatetruecolor(640, 360); imagefill($s, 0, 0, 0x2266aa); imagestring($s, 5, 20, 20, 'edtest ${STAMP}', 0xffffff); imagejpeg($s, '${dir}/edtest-small-${STAMP}.jpg', 85);
  file_put_contents('${dir}/edtest-notes.txt', 'plain text');
`]);
const mediaBefore = +sql('SELECT IFNULL(MAX(id), 0) FROM media');

function cleanup() {
  for (const id of sql(`SELECT id FROM media WHERE id > ${mediaBefore} AND original_name LIKE 'edtest-%'`).split('\n').filter(Boolean).map(Number)) {
    if (ROOT) for (const u of sql(`SELECT url FROM media_derivatives WHERE media_id = ${id} UNION SELECT url FROM media WHERE id = ${id} UNION SELECT COALESCE(original_url, url) FROM media WHERE id = ${id}`).split('\n').filter(Boolean)) {
      try { execFileSync('rm', ['-f', join(ROOT, u.replace(/^https?:\/\/[^/]+/, ''))]); } catch (e) { /* */ }
    }
    for (const t of ['media_derivatives', 'media_metadata', 'media_log', 'media_trash', 'media_jobs', 'media_usage', 'media_category_map']) { try { sql(`DELETE FROM ${t} WHERE media_id = ${id}`); } catch (e) { /* */ } }
    sql(`DELETE FROM media WHERE id = ${id}`);
  }
  for (const id of [storyId, liveId]) {
    for (const t of ['live_updates', 'live_blogs', 'article_authors', 'article_activity_logs', 'article_category', 'article_revision_fields', 'article_revisions', 'article_events', 'article_collaborators', 'article_notifications', 'article_drafts', 'article_draft_checkpoints', 'article_presence', 'article_tag', 'article_extras', 'story_redirects']) { try { sql(`DELETE FROM ${t} WHERE article_id = ${id}`); } catch (e) { /* */ } }
    sql(`DELETE FROM articles WHERE id = ${id}`);
  }
  sql(`UPDATE pages SET body = FROM_BASE64('${pageBody64}') WHERE slug = ${q(pageSlug)}`);
  try { execFileSync('rm', ['-rf', dir]); } catch (e) { /* */ }
}

// ------------------------------------------------------------------ browser
const b = await puppeteer.launch({ executablePath: chrome, headless: 'new', args: ['--no-sandbox'] });
const errs = [], dialogs = [];
const ctx = b.defaultBrowserContext();
await ctx.overridePermissions(BASE, ['clipboard-read', 'clipboard-write', 'clipboard-sanitized-write']);
const p = await b.newPage();
p.on('pageerror', e => errs.push(e.message));
p.on('console', m => { if (m.type() === 'error' && !/favicon|status of 40[49]|Failed to load resource/.test(m.text())) errs.push(m.text()); });
p.on('dialog', d => { if (d.type() !== 'beforeunload') dialogs.push(d.message()); d.accept(); });
await p.setViewport({ width: 1440, height: 900 });
await p.goto(BASE + '/admin/login.php', { waitUntil: 'networkidle2' });
await p.type('input[name=identifier]', args.user || ''); await p.type('input[name=password]', args.pass || '');
await Promise.all([p.waitForNavigation(), p.click('button[type=submit]')]);

const TA = '#f-content';
const ready = async (sel = TA) => {
  await p.waitForFunction(s => { const t = document.querySelector(s); return !!(t && t.ridhuReady); }, { timeout: 20000 }, sel);
  await wait(300);
};
const open = async (path, sel = TA) => { await p.goto(BASE + path, { waitUntil: 'networkidle2' }); await ready(sel); };
const H = (sel = TA) => p.evaluate(s => document.querySelector(s).ridhuGetHtml(), sel);
const mode = (sel = TA) => p.evaluate(s => document.querySelector(s).ridhuMode(), sel);
/** put HTML in the visual editor and select the first block's text (as a writer would before pressing a button) */
const setSel = (h) => p.evaluate(h => {
  const t = document.querySelector('#f-content'); t.ridhuSetHtml(h);
  const ed = document.querySelector('.jodit-wysiwyg'); ed.focus();
  const r = document.createRange(); r.selectNodeContents(ed.querySelector('p, h2, li') || ed);
  const s = getSelection(); s.removeAllRanges(); s.addRange(r);
}, h);
const caretEnd = () => p.evaluate(() => {
  const ed = document.querySelector('.jodit-wysiwyg'); ed.focus();
  const last = [...ed.querySelectorAll('p')].pop() || ed;
  const r = document.createRange(); r.selectNodeContents(last); r.collapse(false);
  const s = getSelection(); s.removeAllRanges(); s.addRange(r);
});
const tb = (ref, part = 'button') => p.evaluate((ref, part) => {
  const e = document.querySelector('.jodit-toolbar__box [data-ref="' + ref + '"] .jodit-toolbar-button__' + part);
  if (!e) return false;
  e.dispatchEvent(new MouseEvent('mousedown', { bubbles: true })); e.click(); return true;
}, ref, part).then(async r => { await wait(250); return r; });
const inPop = (sel) => p.evaluate(sel => { const pp = [...document.querySelectorAll('.jodit-popup')].pop(); const e = pp && [...pp.querySelectorAll(sel)].find(x => x.getClientRects().length > 0); if (!e) return false; e.click(); return true; }, sel).then(async r => { await wait(250); return r; });
const tab = (re) => p.evaluate(re => { const t = [...document.querySelectorAll('.ed-tab')].find(x => new RegExp(re, 'i').test(x.textContent)); t.click(); }, re).then(() => wait(400));
const srcTool = (re) => p.evaluate(re => { const t = [...document.querySelectorAll('.ed-tools .ed-tool')].find(x => !x.hidden && new RegExp(re, 'i').test(x.textContent)); if (!t) return false; t.click(); return true; }, re).then(async r => { await wait(250); return r; });
const cmFocus = () => p.evaluate(() => document.querySelector('.ed-source .cm-content').focus()).then(() => wait(100));
const ctrl = async key => { await p.keyboard.down('Control'); await p.keyboard.press(key); await p.keyboard.up('Control'); await wait(150); };
const noticeText = () => p.evaluate(() => { const n = document.querySelector('.ed-notice'); return n && !n.hidden ? n.textContent : ''; });
const norm = h => h.replace(/>\s+</g, '><').replace(/\s+/g, ' ').trim();
const saveState = () => p.evaluate(() => { const s = document.getElementById('cbSave'); return s ? s.getAttribute('data-state') + '|' + s.textContent.trim() : ''; });
async function waitSaved(ms = 15000) {
  const t0 = Date.now();
  while (Date.now() - t0 < ms) { const s = await saveState(); if (/^saved\|/.test(s) && /All changes saved/.test(s)) return s; await wait(250); }
  return 'TIMEOUT ' + await saveState();
}
const draftContent = (id) => sql(`SELECT JSON_UNQUOTE(JSON_EXTRACT(fields, '$.content')) FROM article_drafts WHERE user_id = ${me} AND article_id = ${id} ORDER BY id DESC LIMIT 1`);

try {
// ============================================================ 1. loading
await open('/admin/article-edit.php?id=' + storyId);
const load = await p.evaluate(() => ({
  containers: document.querySelectorAll('.jodit-container').length, fields: document.querySelectorAll('textarea[data-richtext]').length,
  refs: [...document.querySelectorAll('.jodit-toolbar__box [data-ref]')].map(x => x.getAttribute('data-ref')),
  srcHidden: [...document.querySelectorAll('.ed-tools .ed-tool')].filter(x => !/full screen/i.test(x.textContent)).every(x => x.hidden),
  modeInput: (document.querySelector('input[name="content_mode"]') || {}).value, ck: !!document.querySelector('.ck-editor, .CodeMirror'),
  icons: [...document.querySelectorAll('.jodit-toolbar__box .jodit-toolbar-button__icon svg')].filter(s => s.getBoundingClientRect().width > 0).length
}));
ok(load.containers === 1 && load.fields === 1, 'one visual editor for the text field', JSON.stringify(load));
ok(!load.ck, 'no CKEditor or CodeMirror 5 on the page');
const want = ['undo', 'redo', 'paragraph', 'font', 'fontsize', 'bold', 'italic', 'underline', 'strikethrough', 'subscript', 'superscript', 'ridhuCode', 'ridhuMark', 'brush', 'eraser', 'ul', 'ol', 'outdent', 'indent', 'left', 'lineHeight', 'ridhuQuote', 'hr', 'link', 'ridhuImage', 'ridhuGallery', 'ridhuMedia', 'table', 'symbols', 'find'];
ok(want.every(r => load.refs.includes(r)), 'every toolbar button is present on a wide screen', want.filter(r => !load.refs.includes(r)).join(' '));
ok(load.icons >= 20, 'toolbar icons are drawn', String(load.icons));
ok(await mode() === 'visual' && load.modeInput === 'visual' && load.srcHidden, 'opens in visual mode; the source tools are hidden');
ok(/Editor test story\./.test(await H()), 'the stored text is loaded');

// ============================================================ 2. formatting buttons
for (const [ref, re] of [['bold', /<strong>Formatting<\/strong>/], ['italic', /<em>Formatting<\/em>/], ['underline', /<u>Formatting<\/u>/], ['strikethrough', /<s>Formatting<\/s>/],
  ['subscript', /<sub>Formatting<\/sub>/], ['superscript', /<sup>Formatting<\/sup>/], ['ridhuCode', /<code>Formatting<\/code>/], ['ridhuMark', /<mark>Formatting<\/mark>/],
  ['ul', /<ul><li>Formatting<\/li><\/ul>/], ['ol', /<ol><li>Formatting<\/li><\/ol>/], ['ridhuQuote', /<blockquote>(<p>)?Formatting/], ['hr', /<hr>/], ['indent', /margin-left/]]) {
  await setSel('<p>Formatting</p>');
  const found = await tb(ref);
  const h = await H();
  ok(found && re.test(h), 'toolbar: ' + ref, h);
}
for (const [ref, item, re] of [['paragraph', '[data-ref="h2"] button', /<h2>Text<\/h2>/], ['paragraph', '[data-ref="h4"] button', /<h4>Text<\/h4>/], ['paragraph', '[data-ref="pre"] button', /<pre>Text<\/pre>/],
  ['font', '.jodit-toolbar-button:nth-of-type(2) button', /font-family: ?Faustina/], ['fontsize', '[data-ref="18"] button', /font-size: ?18px/],
  ['lineHeight', '[data-ref="1.5"] button', /line-height: ?1\.5/], ['left', '[data-ref="center"] button', /text-align: ?center/], ['left', '[data-ref="right"] button', /text-align: ?right/]]) {
  await setSel('<p>Text</p>');
  await tb(ref);
  const found = await inPop(item);
  const h = await H();
  ok(found && re.test(h), 'toolbar: ' + ref + ' → ' + item.replace(/\[data-ref="|"\] button/g, ''), h);
  await p.keyboard.press('Escape'); await wait(100);
}
{
  const fonts = await p.evaluate(async () => { const t = document.querySelector('.jodit-toolbar__box [data-ref="font"] .jodit-toolbar-button__button'); t.click(); await new Promise(r => setTimeout(r, 250)); const pp = [...document.querySelectorAll('.jodit-popup')].pop(); const l = pp ? [...pp.querySelectorAll('.jodit-toolbar-button__text')].map(x => x.textContent.trim()) : []; return l; });
  ok(fonts.length === 7 && !fonts.includes('Impact') && !fonts.includes('Verdana'), 'the font list offers only the fonts the site allows', fonts.join(', '));
  await p.keyboard.press('Escape'); await wait(100);
}
// colour (text and background)
await setSel('<p>Colour</p>');
await tb('brush', 'trigger');
await inPop('button[data-ref="Text"], .jodit-ui-button_Text');
let colourOk = await inPop('[data-color="#FF0000"], a[title="#FF0000"], button[title="#FF0000"]');
ok(colourOk && /(?<!-)color: ?(rgb\(255, ?0, ?0\)|#ff0000)/i.test(await H()), 'toolbar: text colour', await H());
await setSel('<p>Colour</p>');
await tb('brush', 'trigger');
await inPop('button[data-ref="Background"], .jodit-ui-button_Background');
colourOk = await inPop('[data-color="#FFFF00"], a[title="#FFFF00"], button[title="#FFFF00"]');
ok(colourOk && /background-color: ?(rgb\(255, ?255, ?0\)|#ffff00)/i.test(await H()), 'toolbar: background colour', await H());
// remove formatting
await setSel('<p><strong><em>Plain</em></strong> <span style="color: red;">again</span></p>');
await p.evaluate(() => { const ed = document.querySelector('.jodit-wysiwyg'); const r = document.createRange(); r.selectNodeContents(ed.querySelector('p')); getSelection().removeAllRanges(); getSelection().addRange(r); });
await tb('eraser');
ok(/^<p>Plain again<\/p>$/.test(await H()), 'toolbar: remove formatting', await H());
await setSel('<p style="line-height: 1.5; text-align: center;">Spacing</p>');
await tb('eraser');
ok(!/line-height/.test(await H()), 'toolbar: remove formatting also resets line spacing', await H());
// outdent after indent
await setSel('<p>Indent</p>'); await tb('indent'); await tb('outdent');
ok(!/margin-left/.test(await H()), 'toolbar: outdent undoes indent', await H());
// link
await setSel('<p>Link text</p>');
await tb('link');
await p.type('.jodit-popup input[name=url]', 'https://example.com/story');
await inPop('button[data-ref="insert"], .jodit-ui-button_insert, button[type=submit]');
ok(/<a href="https:\/\/example\.com\/story">Link text<\/a>/.test(await H()), 'toolbar: link', await H());
// table
await setSel('<p>Table</p>');
await tb('table');
const cells = await p.evaluate(() => { const pp = [...document.querySelectorAll('.jodit-popup')].pop(); const c = pp && pp.querySelectorAll('[data-index]'); if (!c || c.length < 12) return 0; const t = c[11]; t.dispatchEvent(new MouseEvent('mousemove', { bubbles: true })); t.dispatchEvent(new MouseEvent('mousedown', { bubbles: true })); t.click(); return c.length; });
await wait(250);
{ const h = await H(); ok(cells > 0 && /<table/.test(h) && (h.match(/<tr>/g) || []).length === 2 && (h.match(/<td/g) || []).length === 4, 'toolbar: table (2 × 2)', h.slice(0, 200)); }
// special characters
await setSel('<p>Sym</p>'); await caretEnd();
await tb('symbols');
const sym = await p.evaluate(() => { const a = [...document.querySelectorAll('.jodit-dialog a, .jodit-dialog button')].find(x => x.textContent.trim() === '©'); if (!a) return null; a.dispatchEvent(new MouseEvent('mousedown', { bubbles: true })); a.click(); return a.textContent; });
await wait(250);
ok(sym === '©' && /Sym©/.test(await H()), 'toolbar: special characters (©)', await H());
await p.keyboard.press('Escape'); await wait(150);
// undo / redo
await setSel('<p>Undo text</p>');
await tb('bold'); const afterBold = await H();
await tb('undo'); const afterUndo = await H();
await tb('redo');
ok(/<strong>/.test(afterBold) && !/<strong>/.test(afterUndo) && /<strong>/.test(await H()), 'toolbar: undo and redo', [afterBold, afterUndo, await H()].join(' / '));
// find and replace (Jodit)
await setSel('<p>alpha beta alpha</p>');
await ctrl('h');
const sr = await p.evaluate(() => { const s = document.querySelector('.jodit-ui-search'); return s ? { replace: /jodit-ui-search_replace_true/.test(s.className), vis: s.querySelector('.jodit-ui-search__box').getBoundingClientRect().height > 0 } : null; });
ok(sr && sr.vis && sr.replace, 'visual: Ctrl+H opens find and replace', JSON.stringify(sr));
if (sr) {
  await p.evaluate(() => { const s = document.querySelector('.jodit-ui-search'); const f = (r, v) => { const i = s.querySelector('[data-ref="' + r + '"]'); i.value = v; i.dispatchEvent(new Event('input', { bubbles: true })); }; f('query', 'alpha'); f('replace', 'gamma'); });
  await wait(400);
  await p.evaluate(() => document.querySelector('.jodit-ui-search [data-ref="replace-btn"]').click()); await wait(300);
  ok(/gamma/.test(await H()), 'visual: Replace replaces the found text', await H());
  await p.evaluate(() => { const c = document.querySelector('.jodit-ui-search [data-ref="cancel"]'); c && c.click(); }); await wait(150);
}
{
  await setSel('<p>Find me here</p>');
  ok(await tb('find'), 'toolbar: find button');
  ok(await p.evaluate(() => { const s = document.querySelector('.jodit-ui-search__box'); return !!s && s.getBoundingClientRect().height > 0; }), 'visual: the find bar opens');
  await p.keyboard.press('Escape'); await wait(150);
}

// ============================================================ 3. HTML source (CodeMirror 6)
await p.evaluate(() => document.querySelector('#f-content').ridhuSetHtml('<p>Source <strong>check</strong></p><ul><li>one</li><li>two</li></ul>'));
await tab('source');
const src = await p.evaluate(() => {
  const s = document.querySelector('.ed-source'), cm = s.querySelector('.cm-editor');
  return { mode: document.querySelector('#f-content').ridhuMode(), modeInput: document.querySelector('input[name="content_mode"]').value, visible: !s.hidden && !!cm && cm.getBoundingClientRect().height > 100,
    lines: s.querySelectorAll('.cm-lineNumbers .cm-gutterElement').length, fold: !!s.querySelector('.cm-foldGutter'), active: !!s.querySelector('.cm-activeLine'),
    hl: s.querySelectorAll('.cm-content span[class]').length, label: s.querySelector('.cm-content').getAttribute('aria-label'), wrapped: s.querySelector('.cm-content').classList.contains('cm-lineWrapping'),
    tools: [...document.querySelectorAll('.ed-tools .ed-tool')].filter(x => !x.hidden).map(x => x.textContent.trim()) };
});
ok(src.mode === 'source' && src.modeInput === 'html' && src.visible, 'HTML source opens (CodeMirror 6)', JSON.stringify(src));
ok(src.lines >= 3 && src.fold && src.active && src.hl > 3, 'source: line numbers, folding, active line and syntax highlighting', JSON.stringify(src));
ok(src.wrapped && src.label === 'Story HTML source', 'source: wraps long lines and has an accessible name');
for (const t of ['Format', 'Find', 'Replace', 'Undo', 'Redo', 'Copy all', 'Select all', 'Wrap', 'Line numbers', 'Full screen', 'Visual editor']) ok(src.tools.some(x => x.startsWith(t)), 'source tool: ' + t, src.tools.join(', '));
ok(/<strong>check<\/strong>/.test(await H()) && /\n/.test(await H()), 'source: the HTML is formatted for reading', await H());
// matching tags and brackets
await p.evaluate(() => { const v = document.querySelector('.ed-source .cm-content'); v.focus(); });
await ctrl('Home'); await p.keyboard.press('ArrowRight'); await p.keyboard.press('ArrowRight'); await wait(200);
ok(await p.evaluate(() => document.querySelectorAll('.ed-source .cm-matchingTag').length >= 2), 'source: the matching tag is highlighted');
// typing: automatic closing tag, autocompletion
await cmFocus(); await ctrl('End'); await p.keyboard.press('Enter');
await p.keyboard.type('<em>'); await wait(200);
ok(/<em><\/em>\s*$/.test(await H()), 'source: typing <em> adds </em>', JSON.stringify((await H()).slice(-30)));
await p.keyboard.type('inside'); await ctrl('End'); await p.keyboard.press('Enter');
await p.keyboard.type('<blockq'); await wait(600);
const ac = await p.evaluate(() => { const t = document.querySelector('.cm-tooltip-autocomplete'); return t ? [...t.querySelectorAll('li')].map(x => x.textContent).slice(0, 5) : null; });
ok(ac && ac.some(x => /blockquote/.test(x)), 'source: autocompletion suggests blockquote', JSON.stringify(ac));
await p.keyboard.press('Enter'); await wait(150); await p.keyboard.type('>'); await wait(200);
ok(/<blockquote><\/blockquote>\s*$/.test(await H()), 'source: accepting the suggestion and closing the tag', JSON.stringify((await H()).slice(-40)));
// the textarea (what the form submits) follows every change
ok(await p.evaluate(() => { const t = document.querySelector('#f-content'); return t.value === t.ridhuGetHtml(); }), 'source: the form field follows the source editor');
// diagnostics: structure errors and markup the server removes
await p.evaluate(() => document.querySelector('#f-content').ridhuSetHtml('<div><p>unclosed div\n<p onclick="x()">handler</p>\n<script>1</script>'));
await wait(1200);
const lint = await p.evaluate(() => ({ markers: document.querySelectorAll('.ed-source .cm-lint-marker').length, ranges: document.querySelectorAll('.ed-source .cm-lintRange').length }));
ok(lint.markers >= 2 && lint.ranges >= 2, 'source: diagnostics mark the unclosed tag, the event handler and the script', JSON.stringify(lint));
await p.evaluate(() => { const r = document.querySelector('.ed-source .cm-lintRange'); r.dispatchEvent(new MouseEvent('mousemove', { bubbles: true, clientX: r.getBoundingClientRect().left + 2, clientY: r.getBoundingClientRect().top + 4 })); });
await p.hover('.ed-source .cm-lintRange'); await wait(700);
const lintMsg = await p.evaluate(() => { const t = document.querySelector('.cm-tooltip-hover, .cm-tooltip-lint'); return t ? t.textContent : ''; });
ok(/closing tag|Removed when saved/.test(lintMsg), 'source: a diagnostic explains the problem on hover', lintMsg);
// find / replace panel
await p.evaluate(() => document.querySelector('#f-content').ridhuSetHtml('<p>red one</p>\n<p>red two</p>\n<p>red three</p>'));
await srcTool('^Replace');
const panel = await p.evaluate(() => { const s = document.querySelector('.ed-source .cm-rsearch'); return s ? { replaceFocused: document.activeElement && document.activeElement.name === 'replace', top: s.closest('.cm-panels-top') !== null } : null; });
ok(panel && panel.top && panel.replaceFocused, 'source: Replace opens the search panel at the top with the replace field', JSON.stringify(panel));
await p.evaluate(() => { const s = document.querySelector('.ed-source .cm-rsearch'); const set = (n, v) => { const i = s.querySelector('input[name=' + n + ']'); i.value = v; i.dispatchEvent(new Event('input', { bubbles: true })); i.dispatchEvent(new KeyboardEvent('keyup', { bubbles: true })); }; set('search', 'red'); set('replace', 'blue'); });
await wait(200);
await p.evaluate(() => [...document.querySelectorAll('.ed-source .cm-rsearch button')].find(b => /^Replace all/.test(b.getAttribute('aria-label'))).click()); await wait(200);
ok(!/red/.test(await H()) && ((await H()).match(/blue/g) || []).length === 3, 'source: Replace all', await H());
await p.keyboard.press('Escape'); await wait(150);
ok(await p.evaluate(() => !document.querySelector('.ed-source .cm-rsearch')), 'source: Escape closes the search panel');
await srcTool('^Find');
ok(await p.evaluate(() => !!document.querySelector('.ed-source .cm-rsearch') && document.activeElement.name === 'search'), 'source: Find opens the search field');
await p.keyboard.press('Escape'); await wait(150);
// multiple cursors (Ctrl+D selects the next occurrence)
await cmFocus(); await ctrl('Home');
await p.keyboard.press('ArrowRight'); await p.keyboard.press('ArrowRight'); await p.keyboard.press('ArrowRight'); await p.keyboard.press('ArrowRight');
await p.keyboard.down('Shift'); for (let i = 0; i < 4; i++) await p.keyboard.press('ArrowRight'); await p.keyboard.up('Shift');
await ctrl('d'); await ctrl('d');
await p.keyboard.type('green'); await wait(150);
ok(((await H()).match(/green/g) || []).length === 3, 'source: multiple cursors edit every occurrence', await H());
// undo / redo / select all / format / copy
await srcTool('^Undo'); ok(!/green/.test(await H()) && /blue/.test(await H()), 'source tool: Undo', await H());
await srcTool('^Redo'); ok(((await H()).match(/green/g) || []).length === 3, 'source tool: Redo', await H());
await srcTool('^Select all'); await p.keyboard.press('Backspace'); await wait(150);
ok((await H()) === '', 'source tool: Select all (then delete clears the text)', JSON.stringify(await H()));
await ctrl('z'); await wait(150);
ok(/green/.test(await H()), 'source: Ctrl+Z brings it back');
await p.evaluate(() => document.querySelector('#f-content').ridhuSetHtml('<div class="note"><p>a</p><ul><li>b</li></ul></div>'));
await srcTool('^Format');
ok((await H()) === '<div class="note">\n  <p>a</p>\n  <ul>\n    <li>b</li>\n  </ul>\n</div>', 'source tool: Format indents the HTML', JSON.stringify(await H()));
await srcTool('^Undo');
ok((await H()) === '<div class="note"><p>a</p><ul><li>b</li></ul></div>', 'source: Format can be undone', JSON.stringify(await H()));
await srcTool('^Copy all');
const clip = await p.evaluate(() => navigator.clipboard.readText().catch(e => 'ERR ' + e.message));
ok(clip === await H() && /copied/i.test(await noticeText()), 'source tool: Copy all copies the whole HTML and says so', clip + ' | ' + await noticeText());
// wrap and line numbers
await srcTool('^Wrap');
ok(await p.evaluate(() => !document.querySelector('.ed-source .cm-content').classList.contains('cm-lineWrapping') && [...document.querySelectorAll('.ed-tool')].find(x => /^Wrap/.test(x.textContent.trim())).getAttribute('aria-pressed') === 'false'), 'source tool: Wrap off');
await srcTool('^Wrap');
ok(await p.evaluate(() => document.querySelector('.ed-source .cm-content').classList.contains('cm-lineWrapping')), 'source tool: Wrap on again');
await srcTool('^Line numbers');
ok(await p.evaluate(() => !document.querySelector('.ed-source .cm-lineNumbers')), 'source tool: Line numbers off');
await srcTool('^Line numbers');
ok(await p.evaluate(() => !!document.querySelector('.ed-source .cm-lineNumbers')), 'source tool: Line numbers on again');
// return to visual
await srcTool('^Visual editor');
ok(await mode() === 'visual' && /<div class="note">/.test(await H()), 'source tool: Return to the visual editor', await H());

// ============================================================ 4. synchronisation
// the typography fixture, written in HTML source, then switched back and forth
await tab('source');
await p.evaluate(h => document.querySelector('#f-content').ridhuSetHtml(h), fixture);
const fx0 = await H();
ok(fx0 === fixture, 'source: the fixture is in the source editor exactly as written');
await tab('visual');
const fxWarn = await noticeText();
ok(await mode() === 'visual' || /cannot keep/.test(fxWarn), 'switch to visual (or a clear report of what it cannot keep)', fxWarn);
if (await mode() !== 'visual') {
  ok(false, 'the typography fixture converts to the visual editor without losing markup', fxWarn);
  await p.evaluate(() => [...document.querySelectorAll('.ed-notice button')].find(x => /Convert/.test(x.textContent)).click()); await wait(400);
}
const fxV = await H();
// <object> / <embed> never enter the admin's live DOM (plugins could run); the server turns them into a trusted
// host's iframe or removes them, so a stored story never has them
const lostFx = (await p.evaluate((a, b) => RidhuEditor.lost(a, b), fixture, fxV)).filter(k => !/^(object|param|embed)\b/.test(k));
ok(lostFx.length === 0, 'visual: no tag or attribute of the fixture is lost (apart from plugin objects)', lostFx.join(' '));
ok(!/contenteditable|data-jodit/.test(fxV), 'visual: no editor-only markup in the HTML', (fxV.match(/(contenteditable|data-jodit)[^ >]*/g) || []).join(' '));
const wrappers = await p.evaluate((h, f) => { const n = x => { const d = new DOMParser().parseFromString('<body>' + x + '</body>', 'text/html'); return [...d.body.querySelectorAll('p > p, figure > figure, p > figure, p > div, p > table, p > ul, p > blockquote, p:empty, div:empty')].map(e => e.outerHTML.slice(0, 80)); }; const a = n(f); return n(h).filter(x => !a.includes(x)); }, fxV, fixture);
ok(wrappers.length === 0, 'visual: no duplicate or invalid wrappers added', wrappers.join(' | '));
// source → visual → source with no visual edit: exact text
await tab('source');
ok(await H() === fixture, 'source → visual → source without visual edits gives back the exact source text');
// visual → source → visual → … five times: stable
await tab('visual');
const cyc = [];
for (let i = 0; i < 5; i++) {
  await caretEnd(); await p.keyboard.type(' '); await p.keyboard.press('Backspace');   // a visual "edit" that changes nothing
  await tab('source'); cyc.push(await H());
  await p.evaluate(() => { const c = document.querySelector('.ed-source .cm-content'); c.focus(); });
  await p.keyboard.press('End'); await p.keyboard.type(' '); await p.keyboard.press('Backspace');
  await tab('visual'); cyc.push(await H());
}
ok(new Set(cyc.filter((_, i) => i % 2 === 0)).size === 1 && new Set(cyc.filter((_, i) => i % 2 === 1)).size === 1, 'five round trips: the source and the visual HTML stay the same (no whitespace churn)', cyc.map(x => x.length).join(','));
{ const d = (await p.evaluate((a, b) => RidhuEditor.lost(a, b).concat(RidhuEditor.lost(b, a).map(x => '+' + x)), cyc[0], cyc[1])).filter(k => !/^(object|param|embed)\b/.test(k));
  ok(norm(cyc[0]) === norm(cyc[1]) || d.length === 0, 'the formatted source and the visual HTML describe the same document', d.join(' ') + ' :: ' + norm(cyc[0]).slice(0, 200) + ' ≠ ' + norm(cyc[1]).slice(0, 200)); }
ok(!dialogs.length, 'no alert, confirm or prompt opened', dialogs.join(' | '));
// what the server will store matches what the visual editor holds (no loss on save)
// markup the visual editor would drop: reported first
await tab('source');
await p.evaluate(() => document.querySelector('#f-content').ridhuSetHtml('<p>Before</p><td>orphan cell</td>'));
await tab('visual');
const warn = await noticeText();
ok(await mode() === 'source' && /cannot keep/.test(warn) && /td/.test(warn), 'markup the visual editor would drop is reported and the switch waits', warn);
await p.evaluate(() => [...document.querySelectorAll('.ed-notice button')].find(x => /Keep editing/.test(x.textContent)).click()); await wait(200);
ok(await mode() === 'source' && /<td>orphan cell<\/td>/.test(await H()), '"Keep editing HTML" keeps the source as written');
await tab('visual');
await p.evaluate(() => [...document.querySelectorAll('.ed-notice button')].find(x => /Convert/.test(x.textContent)).click()); await wait(400);
ok(await mode() === 'visual' && /orphan cell/.test(await H()) && !/<td>/.test(await H()), '"Convert and switch" converts (the text stays)', await H());
// nothing in the source runs inside the admin
await tab('source');
await p.evaluate(() => { window.__xss = 0; document.querySelector('#f-content').ridhuSetHtml('<p>x</p><img src="/nope.png" onerror="window.__xss=1"><a href="javascript:window.__xss=2">j</a><iframe src="https://evil.example/"></iframe><script>window.__xss=3</script><svg onload="window.__xss=4"></svg><details open ontoggle="window.__xss=5"><summary>s</summary>t</details>'); });
await tab('visual');
if (await mode() === 'source') { await p.evaluate(() => [...document.querySelectorAll('.ed-notice button')].find(x => /Convert/.test(x.textContent)).click()); await wait(400); }
await wait(800);
const xss = await p.evaluate(() => ({ flag: window.__xss, html: document.querySelector('#f-content').ridhuGetHtml(), dom: document.querySelector('.jodit-wysiwyg').innerHTML }));
ok(xss.flag === 0 && !dialogs.length, 'scripts, event handlers and javascript: links never run in the visual editor', JSON.stringify(xss.flag));
ok(!/onerror|onload|ontoggle|javascript:|<script|evil\.example/i.test(xss.dom), 'they are removed before the visual editor gets the HTML', xss.dom);
// a story that only HTML source can show unchanged opens in HTML source
sql(`UPDATE articles SET content = ${q('<p>Legacy</p><td>stray cell</td>')} WHERE id = ${storyId}`);
await open('/admin/article-edit.php?id=' + storyId);
ok(await mode() === 'source' && (await H()) === '<p>Legacy</p><td>stray cell</td>' && /Opened in HTML source/.test(await noticeText()), 'stored markup the visual editor would change opens in HTML source, unchanged', await noticeText());
sql(`UPDATE articles SET content = '<p>Editor test story.</p>' WHERE id = ${storyId}`);
sql(`DELETE FROM article_drafts WHERE article_id = ${storyId}`);

// ============================================================ 5. images
await open('/admin/article-edit.php?id=' + storyId);
const cdp = await p.target().createCDPSession();
const imgDialog = async () => { await caretEnd(); await tb('ridhuImage'); await p.waitForSelector('.ed-dialog .ed-img-media', { visible: true }); };
const dlg = (sel) => p.evaluate(sel => { const e = document.querySelector('.ed-dialog ' + sel); return e ? (e.type === 'checkbox' ? e.checked : e.value) : null; }, sel);
const dlgSet = (name, v) => p.evaluate((n, v) => { const e = document.querySelector('.ed-dialog [name="' + n + '"]'); if (e.type === 'checkbox') e.checked = v; else e.value = v; e.dispatchEvent(new Event('change', { bubbles: true })); }, name, v);
const dlgErr = () => p.evaluate(() => (document.querySelector('.ed-dialog .ed-dialog-err') || {}).textContent || '');
const dlgOk = () => p.evaluate(() => document.querySelector('.ed-dialog [data-ok]').click()).then(() => wait(300));
const dlgOpen = () => p.evaluate(() => !!document.querySelector('.ed-dialog'));
await imgDialog();
ok(await p.evaluate(() => document.activeElement && document.activeElement.hasAttribute('data-lib') && document.querySelector('.ed-dialog').getAttribute('role') === 'dialog'), 'image dialog opens (a dialog, focus on Media Library)');
await dlgOk();
ok(await dlgOpen() && /Choose an image/.test(await dlgErr()), 'image dialog: an image is required', await dlgErr());
await dlgSet('src', 'javascript:alert(1)'); await dlgOk();
ok(await dlgOpen() && /must start with https/.test(await dlgErr()), 'image dialog: unsafe addresses are refused', await dlgErr());
await dlgSet('src', '');
const fileIn = await p.$('.ed-dialog input[type=file]');
await fileIn.uploadFile(join(dir, 'edtest-notes.txt')); await wait(300);
ok(/not accepted/.test(await dlgErr()), 'image dialog: a text file is refused before uploading', await dlgErr());
// upload with progress (slow network), then cancel
await cdp.send('Network.enable');
await cdp.send('Network.emulateNetworkConditions', { offline: false, latency: 20, downloadThroughput: 4e6, uploadThroughput: 120 * 1024 });
await fileIn.uploadFile(join(dir, `edtest-noise-${STAMP}.png`));
let seen = { visible: false, max: 0, okDisabled: false };
for (let i = 0; i < 20; i++) {
  await wait(150);
  const s = await p.evaluate(() => { const b = document.querySelector('.ed-dialog .ed-up-bar'); return { visible: !!b && !b.hidden, v: b ? +b.value : 0, okDisabled: document.querySelector('.ed-dialog [data-ok]').disabled }; });
  if (s.visible) { seen.visible = true; seen.max = Math.max(seen.max, s.v); seen.okDisabled = seen.okDisabled || s.okDisabled; }
  if (seen.visible && s.v > 0) break;
}
ok(seen.visible && seen.max > 0 && seen.max < 1 && seen.okDisabled, 'image dialog: the upload shows its progress and Insert waits for it', JSON.stringify(seen));
await p.evaluate(() => document.querySelector('.ed-dialog [data-cancel-up]').click()); await wait(400);
ok(/cancelled/i.test(await dlgErr()) && !(await dlg('[name=src]')), 'image dialog: Cancel upload stops it', await dlgErr());
await cdp.send('Network.emulateNetworkConditions', { offline: false, latency: 0, downloadThroughput: -1, uploadThroughput: -1 });
// a real upload
await fileIn.uploadFile(join(dir, `edtest-small-${STAMP}.jpg`));
await p.waitForFunction(() => { const s = document.querySelector('.ed-dialog [name=src]'); return s && s.value; }, { timeout: 20000 }).catch(() => {});
const upUrl = await dlg('[name=src]');
await p.waitForSelector('.ed-dialog .ed-img-prev img', { timeout: 10000 }).catch(() => {});   // shown once it has loaded
ok(/^\/assets\/uploads\/.+\.(jpe?g|webp)$/.test(upUrl || '') && await p.evaluate(() => !!document.querySelector('.ed-dialog .ed-img-prev img')), 'image dialog: the upload goes to the Media Library and is previewed', upUrl);
ok(+sql(`SELECT COUNT(*) FROM media WHERE id > ${mediaBefore} AND original_name = 'edtest-small-${STAMP}.jpg'`) === 1, 'the upload is one Media Library item');
await dlgOk();
ok(await dlgOpen() && /alternative text|Decorative/.test(await dlgErr()), 'image dialog: alternative text is required (or "decorative")', await dlgErr());
await dlgSet('alt', 'A blue test card'); await dlgSet('caption', 'The caption'); await dlgSet('credit', 'Photo: Test Desk'); await dlgSet('title', 'Tooltip');
await dlgSet('align', 'right'); await dlgSet('width', '50%');
await dlgOk();
let h5 = await H();
ok(!(await dlgOpen()), 'image dialog closes after Insert');
ok(h5.includes('<figure class="image image-style-side image_resized" style="width:50%"><img src="' + upUrl + '" alt="A blue test card" title="Tooltip" width="640" height="360"><figcaption>The caption <span class="credit">Photo: Test Desk</span></figcaption></figure>'), 'image: right-aligned, 50 % wide, with size, caption and credit', h5);
// edit it (double-click)
await p.evaluate(() => { const i = document.querySelector('.jodit-wysiwyg figure.image img'); i.scrollIntoView({ block: 'center' }); });
const ib = await p.evaluate(() => { const r = document.querySelector('.jodit-wysiwyg figure.image img').getBoundingClientRect(); return { x: r.left + r.width / 2, y: r.top + r.height / 2 }; });
await p.mouse.click(ib.x, ib.y); await wait(150); await p.mouse.click(ib.x, ib.y, { count: 2 }); await wait(500);
ok(await dlgOpen() && await dlg('[name=alt]') === 'A blue test card' && await dlg('[name=caption]') === 'The caption' && await dlg('[name=credit]') === 'Photo: Test Desk' && await dlg('[name=align]') === 'right' && await dlg('[name=width]') === '50%', 'double-click: the image dialog shows the image\'s details', JSON.stringify([await dlg('[name=alt]'), await dlg('[name=caption]'), await dlg('[name=credit]'), await dlg('[name=align]'), await dlg('[name=width]')]));
await dlgSet('align', 'left'); await dlgSet('width', ''); await dlgSet('credit', '');
await dlgOk();
h5 = await H();
ok((h5.match(/<figure class="image/g) || []).length === 1 && h5.includes('<figure class="image image-style-align-left"><img src="' + upUrl + '"') && !/credit/.test(h5), 'image: editing replaces it (left, original width, no credit)', h5);
// a single click (touch screens have no double-click): the image toolbar's pencil opens the same dialog
{
  const r2 = await p.evaluate(() => { const i = document.querySelector('.jodit-wysiwyg figure.image img'); i.scrollIntoView({ block: 'center' }); const r = i.getBoundingClientRect(); return { x: r.left + r.width / 2, y: r.top + r.height / 2 }; });
  await p.mouse.click(r2.x, r2.y); await wait(400);
  const pop = await p.evaluate(() => { const pp = [...document.querySelectorAll('.jodit-popup')].find(x => x.querySelector('[data-ref="ridhuImgEdit"]')); return pp ? [...pp.querySelectorAll('[data-ref]')].map(x => x.dataset.ref) : null; });
  ok(pop && pop.join() === 'ridhuImgEdit,ridhuImgDelete', 'clicking an image shows its toolbar (edit, remove) and nothing else', JSON.stringify(pop));
  await p.evaluate(() => { const b = [...document.querySelectorAll('.jodit-popup [data-ref="ridhuImgEdit"] button')].pop(); b && b.click(); }); await wait(400);
  ok(await dlgOpen() && await dlg('[name=alt]') === 'A blue test card', 'the image toolbar\'s edit button opens the image dialog');
  await p.keyboard.press('Escape'); await wait(300);
}
for (const [al, re] of [['center', /<figure class="image"><img/], ['full', /<figure class="image image_resized" style="width:100%">/], ['inline', /<p>[^<]*<img src="[^"]+" alt="A blue test card"/]]) {
  await p.evaluate(() => { const i = document.querySelector('.jodit-wysiwyg img'); i.dispatchEvent(new MouseEvent('dblclick', { bubbles: true })); }); await wait(400);
  if (!(await dlgOpen())) { ok(false, 'image dialog reopens for ' + al); continue; }
  await dlgSet('align', al); await dlgOk();
  ok(re.test(await H()), 'image position: ' + al, await H());
}
// the same file again: recognised as a duplicate
await imgDialog();
await (await p.$('.ed-dialog input[type=file]')).uploadFile(join(dir, `edtest-small-${STAMP}.jpg`));
await p.waitForFunction(() => { const s = document.querySelector('.ed-dialog [name=src]'); return s && s.value; }, { timeout: 20000 }).catch(() => {});
const dlgInfo = () => p.evaluate(() => (document.querySelector('.ed-dialog .ed-dialog-ok') || {}).textContent || '');   // not an error: the status line
ok(/already in the Media Library/.test(await dlgInfo()) && await dlg('[name=src]') === upUrl && +sql(`SELECT COUNT(*) FROM media WHERE id > ${mediaBefore} AND original_name LIKE 'edtest-small-%'`) === 1, 'the same image again is recognised (no second copy)', await dlgInfo() + ' | ' + await dlgErr());
// Media Library
await dlgSet('src', '');
await p.evaluate(() => document.querySelector('.ed-dialog [data-lib]').click());
await p.waitForSelector('.media-modal .media-pick-item', { visible: true, timeout: 10000 }).catch(() => {});
// painted above (z-index: the dialog stack), not only hit-tested: an inert dialog drawn on top is skipped by elementFromPoint
const lib = await p.evaluate(() => { const m = document.querySelector('.media-modal'), d = document.querySelector('.ed-dialog'); const it = m && m.querySelector('.media-pick-item'); if (!it) return null; return { zLib: +getComputedStyle(m).zIndex, zDlg: +getComputedStyle(d).zIndex, dialogInert: d.inert || d.hasAttribute('inert'), count: m.querySelectorAll('.media-pick-item').length }; });
ok(lib && lib.zLib > lib.zDlg && lib.dialogInert && lib.count > 0, 'Media Library opens above the image dialog', JSON.stringify(lib));
await p.evaluate(() => document.querySelector('.media-modal .media-pick-item').click()); await wait(200);
await p.evaluate(() => document.querySelector('.media-modal [data-mp-ok]').click()); await wait(600);
const picked = await dlg('[name=src]');
ok(!!picked && (await p.evaluate(() => !!document.querySelector('.ed-dialog') && !document.querySelector('.ed-dialog').inert && document.querySelector('.ed-dialog').contains(document.activeElement))), 'choosing from the Media Library fills the image and returns to the dialog', picked);
await dlgSet('decorative', true); await dlgOk();
ok((await H()).includes('<img src="' + picked + '" alt=""'), 'a decorative image has empty alternative text', await H());
// Escape closes the dialog without inserting
await imgDialog(); const before5 = await H(); await p.keyboard.press('Escape'); await wait(300);
ok(!(await dlgOpen()) && (await H()) === before5, 'Escape closes the image dialog without changes');

// ============================================================ 5b. galleries
await p.evaluate(() => document.querySelector('#f-content').ridhuSetHtml('<p>Gallery story</p>'));
await caretEnd(); await tb('ridhuGallery'); await p.waitForSelector('.ed-dialog .ed-gal-empty', { visible: true });
ok(await p.evaluate(() => document.activeElement && document.activeElement.hasAttribute('data-lib')), 'gallery dialog opens (focus on Media Library)');
await dlgOk();
ok(await dlgOpen() && /at least one photo/.test(await dlgErr()), 'gallery dialog: a photo is required', await dlgErr());
// two photos from the Media Library, one upload
// (two library images selected at once when the library has two; with one — the other suites remove their uploads —
// it is picked in two library sessions: a gallery may show the same photo twice)
for (let round = 0, got = 0; got < 2 && round < 2; round++) {
  await p.evaluate(() => document.querySelector('.ed-dialog [data-lib]').click());
  await p.waitForSelector('.media-modal .media-pick-item', { visible: true, timeout: 10000 });
  got += await p.evaluate(n => { const it = [...document.querySelectorAll('.media-modal .media-pick-item')].slice(0, n); it.forEach(x => x.click()); return it.length; }, 2 - got); await wait(200);
  await p.evaluate(() => document.querySelector('.media-modal [data-mp-ok]').click()); await wait(400);
}
await (await p.$('.ed-dialog input[type=file][multiple]')).uploadFile(join(dir, `edtest-small-${STAMP}.jpg`));
await p.waitForFunction(() => document.querySelectorAll('.ed-dialog .ed-gal-item').length === 3, { timeout: 20000 }).catch(() => {});
ok(await p.evaluate(() => document.querySelectorAll('.ed-dialog .ed-gal-item').length) === 3, 'gallery dialog: photos from the Media Library and an upload are listed');
await p.evaluate(() => { const items = document.querySelectorAll('.ed-dialog .ed-gal-item'); items.forEach((li, i) => { const set = (k, v) => { const e = li.querySelector('[data-k=' + k + ']'); e.value = v; e.dispatchEvent(new Event('input', { bubbles: true })); }; set('alt', 'Gallery alt ' + (i + 1)); set('caption', 'Gallery cap ' + (i + 1)); }); const c = items[0].querySelector('[data-k=credit]'); c.value = 'Photo: G'; c.dispatchEvent(new Event('input', { bubbles: true })); const a = items[2].querySelector('[data-k=alt]'); a.value = ''; a.dispatchEvent(new Event('input', { bubbles: true })); });
await dlgOk();
ok(await dlgOpen() && /photo 3/.test(await dlgErr()), 'gallery dialog: every photo needs alternative text (or "decorative")', await dlgErr());
await p.evaluate(() => { const a = document.querySelectorAll('.ed-dialog .ed-gal-item')[2].querySelector('[data-k=decorative]'); a.checked = true; a.dispatchEvent(new Event('change', { bubbles: true })); });
// move the third photo up, choose 2 columns, masonry, a caption
await p.evaluate(() => document.querySelectorAll('.ed-dialog .ed-gal-item')[2].querySelector('[data-move="-1"]').click()); await wait(150);
await dlgSet('cols', '2'); await dlgSet('layout', 'masonry'); await dlgSet('gcaption', 'The whole gallery');
await dlgOk();
let gh = await H();
ok(!(await dlgOpen()) && /<figure class="gallery gallery-cols-2 gallery-masonry"><figure><img src="[^"]+" alt="Gallery alt 1"[^>]*><figcaption>Gallery cap 1 <span class="credit">Photo: G<\/span><\/figcaption><\/figure><figure><img src="\/assets\/uploads\/[^"]+" alt=""[^>]*><figcaption>Gallery cap 3<\/figcaption><\/figure><figure><img [^>]*alt="Gallery alt 2"[^>]*>.*<figcaption>The whole gallery<\/figcaption><\/figure>/.test(gh), 'gallery: stored as figure.gallery with photos in order, alt, captions, credit and the gallery caption', gh);
ok(await p.evaluate(() => document.querySelector('.jodit-wysiwyg figure.gallery').getAttribute('contenteditable') === 'false'), 'gallery: one block in the visual editor');
// edit (double-click): the dialog shows it; change to 3 columns grid, remove a photo
await p.evaluate(() => document.querySelector('.jodit-wysiwyg figure.gallery').scrollIntoView({ block: 'center' }));
{ const r = await p.evaluate(() => { const i = document.querySelector('.jodit-wysiwyg figure.gallery img').getBoundingClientRect(); return { x: i.left + 20, y: i.top + 20 }; });
  await p.mouse.click(r.x, r.y, { count: 2 }); await wait(500); }
ok(await dlgOpen() && await p.evaluate(() => document.querySelectorAll('.ed-dialog .ed-gal-item').length) === 3 && await dlg('[name=cols]') === '2' && await dlg('[name=layout]') === 'masonry' && await dlg('[name=gcaption]') === 'The whole gallery', 'double-click: the gallery dialog shows the gallery');
await p.evaluate(() => document.querySelectorAll('.ed-dialog .ed-gal-item')[1].querySelector('[data-del]').click()); await wait(150);
await dlgSet('cols', '3'); await dlgSet('layout', 'grid'); await dlgOk();
gh = await H();
ok((gh.match(/<figure class="gallery/g) || []).length === 1 && /<figure class="gallery gallery-cols-3"><figure>/.test(gh) && (gh.match(/<img/g) || []).length === 2, 'gallery: editing replaces it (3 columns, one photo removed)', gh);
// through a save, it renders on the site with the lightbox
await waitSaved();
await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle2' }), p.evaluate(() => document.querySelector('button[data-wf=save]').click())]);
const gStored = sql(`SELECT content FROM articles WHERE id = ${storyId}`);
ok(/<figure class="gallery gallery-cols-3"><figure><img/.test(gStored) && /<figcaption>The whole gallery<\/figcaption><\/figure>/.test(gStored), 'gallery: saved as written', gStored.slice(0, 300));
{
  const pg = await b.newPage(); await pg.setViewport({ width: 1280, height: 900 });
  await pg.goto(BASE + '/article/' + storySlug + '?t=' + Date.now(), { waitUntil: 'networkidle2' });
  await pg.waitForSelector('figure.gallery .lbx-open', { timeout: 10000 }).catch(() => {});
  const cols = await pg.evaluate(() => { const g = document.querySelector('.dyn-article-body figure.gallery'); return g ? getComputedStyle(g).gridTemplateColumns.split(' ').length + '|' + g.querySelectorAll('.lbx-open').length : 'none'; });
  ok(cols === '3|2', 'gallery: the site shows 3 columns and the photos open in the lightbox', cols);
  await pg.close();
}
await ready();
// back to the story as it was (the next sections start from it)
await waitSaved();
sql(`UPDATE articles SET content = '<p>Editor test story.</p>' WHERE id = ${storyId}`);
sql(`DELETE FROM article_drafts WHERE article_id = ${storyId}`);
await open('/admin/article-edit.php?id=' + storyId);

// ============================================================ 6. video and embeds
const mediaInsert = async (fields) => {
  await caretEnd(); await tb('ridhuMedia'); await p.waitForSelector('.ed-dialog [name=code]', { visible: true });
  for (const [k, v] of Object.entries(fields)) await dlgSet(k, v);
  await dlgOk();
};
await p.evaluate(() => document.querySelector('#f-content').ridhuSetHtml('<p>Media</p>'));
await mediaInsert({ code: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ' });
ok((await H()).includes('<figure class="media"><oembed url="https://www.youtube.com/watch?v=dQw4w9WgXcQ"></oembed></figure>'), 'video: a YouTube link becomes the stored media embed', await H());
ok(await p.evaluate(() => document.querySelector('.jodit-wysiwyg figure.media').getAttribute('contenteditable') === 'false'), 'video: the embed is one block in the visual editor (not editable text)');
await mediaInsert({ code: '<iframe width="560" height="315" src="https://www.youtube.com/embed/abc123XYZ_-" title="YouTube video player" allowfullscreen></iframe>' });
ok((await H()).includes('<oembed url="https://www.youtube.com/embed/abc123XYZ_-">'), 'video: pasted embed code is reduced to its link', await H());
await mediaInsert({ video: '/assets/uploads/clip.mp4', poster: '/assets/uploads/poster.jpg', caption: 'Clip caption' });
ok((await H()).includes('<figure class="media"><video controls="" preload="metadata" poster="/assets/uploads/poster.jpg"><source src="/assets/uploads/clip.mp4" type="video/mp4">') && /Clip caption<\/figcaption><\/figure>/.test(await H()), 'video: a video file becomes a <video> with controls and caption', await H());
await caretEnd(); await tb('ridhuMedia'); await p.waitForSelector('.ed-dialog [name=code]', { visible: true });
await dlgSet('code', 'javascript:alert(1)'); await dlgOk();
ok(await dlgOpen() && /must start with https|Paste a link/.test(await dlgErr()), 'video: unsafe links are refused', await dlgErr());
await p.keyboard.press('Escape'); await wait(200);
// the visual editor's media blocks survive a round trip through the source
await tab('source'); await tab('visual');
ok(((await H()).match(/<figure class="media">/g) || []).length === 3, 'video: the media blocks survive switching modes', await H());

// ============================================================ 7. autosave in both modes, Update, the public page
await waitSaved();   // leave the page only after its last change is confirmed (as a writer would see "All changes saved")
await open('/admin/article-edit.php?id=' + storyId);
await caretEnd(); await p.keyboard.type(' Visual typing ' + STAMP + '.');
let st = await waitSaved();
ok(/All changes saved/.test(st), 'visual typing is autosaved (server confirmed)', st);
ok(draftContent(storyId).includes('Visual typing ' + STAMP), 'the working copy in the database has the typed text');
await tab('source');
st = await waitSaved();
ok(/All changes saved/.test(st) && sql(`SELECT JSON_UNQUOTE(JSON_EXTRACT(fields, '$.content_mode')) FROM article_drafts WHERE user_id = ${me} AND article_id = ${storyId}`) === 'html', 'switching modes is part of the working copy (saved without typing)', st);
await cmFocus(); await ctrl('End'); await p.keyboard.press('Enter');
await p.keyboard.type('<p>Source typing ' + STAMP); await wait(300);   // the closing tag is added as the tag is typed
st = await waitSaved();
ok(/All changes saved/.test(st) && draftContent(storyId).includes('<p>Source typing ' + STAMP + '</p>'), 'source typing is autosaved (in the database)', st);
ok(sql(`SELECT content FROM articles WHERE id = ${storyId}`) === '<p>Editor test story.</p>', 'autosave does not change the published story');
// back to visual and add a styled sentence, then Update in source mode
await tab('visual');
await setSel('<p>Styled ' + STAMP + '</p>' + (await H()));
await tb('brush', 'trigger'); await inPop('button[data-ref="Text"], .jodit-ui-button_Text'); await inPop('[data-color="#980000"], button[title="#980000"]');
await tab('source');
await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle2' }), p.evaluate(() => document.querySelector('button[data-wf=save]').click())]);
const stored = sql(`SELECT content FROM articles WHERE id = ${storyId}`);
ok(stored.includes('Visual typing ' + STAMP) && stored.includes('<p>Source typing ' + STAMP + '</p>'), 'Update (from HTML source) stores the text of both modes', stored.slice(0, 300));
ok(/<span style="color:(rgb\(152,0,0\)|#980000);">/i.test(stored), 'the text colour is kept when saved', stored.slice(0, 200));
ok(!/contenteditable|data-jodit/.test(stored), 'nothing editor-only is stored');
const pub = await (await fetch(BASE + '/article/' + storySlug + '?t=' + Date.now())).text();
ok(pub.includes('Source typing ' + STAMP) && pub.includes('Visual typing ' + STAMP) && /Styled/.test(pub), 'the public page shows the update');
await ready();
ok((await H()).includes('Source typing ' + STAMP) && await mode() === 'visual', 'after saving, the editor shows the stored text (visual mode)', await mode());
// images and embeds through a save
await p.evaluate(u => document.querySelector('#f-content').ridhuSetHtml('<p>Media save</p><figure class="image image-style-side image_resized" style="width:50%"><img src="' + u + '" alt="A blue test card" width="640" height="360"><figcaption>Cap <span class="credit">Photo: Desk</span></figcaption></figure><figure class="media"><oembed url="https://www.youtube.com/watch?v=dQw4w9WgXcQ"></oembed></figure><table><caption>T</caption><tbody><tr><th scope="row">a</th><td>b</td></tr></tbody></table>'), upUrl);
await waitSaved();
await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle2' }), p.evaluate(() => document.querySelector('button[data-wf=save]').click())]);
const stored2 = sql(`SELECT content FROM articles WHERE id = ${storyId}`);
ok(stored2.includes('<figure class="image image-style-side image_resized" style="width:50%;">') && stored2.includes('<span class="credit">Photo: Desk</span>') && stored2.includes('<oembed url="https://www.youtube.com/watch?v=dQw4w9WgXcQ"></oembed>'), 'image (position, width, credit) and embed are stored', stored2);
const pub2 = await (await fetch(BASE + '/article/' + storySlug + '?t=' + Date.now())).text();
ok(/youtube(-nocookie)?\.com\/embed\/dQw4w9WgXcQ/.test(pub2) && pub2.includes('class="credit"') && /class="table-wrap"/.test(pub2), 'the public page renders the image, the video and the table');
await ready();
ok(await mode() === 'visual' && (await H()).includes('<oembed url="https://www.youtube.com/watch?v=dQw4w9WgXcQ">'), 'the saved media reopens in the visual editor');

// ============================================================ 8. layout and responsiveness
for (const w of [320, 390, 768, 1024, 1440, 1920]) {
  await p.setViewport({ width: w, height: 800, isMobile: w < 768, hasTouch: w < 1024 });
  await open('/admin/article-edit.php?id=' + storyId);
  await p.evaluate(() => document.querySelector('#f-content').ridhuSetHtml(Array.from({ length: 40 }, (_, i) => '<p>Paragraph ' + i + ' of a long story, written to make the editor scroll.</p>').join('')));
  const g = await p.evaluate(() => {
    const R = e => { const r = e.getBoundingClientRect(); return { l: r.left, r: r.right, t: r.top, b: r.bottom, h: r.height }; };
    const tbx = document.querySelector('.jodit-toolbar__box'), ed = document.querySelector('.jodit-container');
    return { over: document.documentElement.scrollWidth - document.documentElement.clientWidth, vw: document.documentElement.clientWidth, tb: R(tbx), ed: R(ed),
      dots: !!document.querySelector('.jodit-toolbar__box [data-ref="dots"]'), small: [...document.querySelectorAll('.jodit-toolbar__box .jodit-toolbar-button__button')].filter(x => { const r = x.getBoundingClientRect(); return r.width > 0 && (r.width < 44 || r.height < 44); }).length };
  });
  ok(g.over <= 0, w + ' px: no sideways scrolling', g.over + ' px');
  ok(g.tb.l >= -0.5 && g.tb.r <= g.vw + 0.5 && g.ed.r <= g.vw + 0.5, w + ' px: the editor and its toolbar fit the screen', JSON.stringify(g.tb));
  if (w < 768) ok(g.dots && g.tb.h <= 110, w + ' px: a compact toolbar with the "…" menu', JSON.stringify({ dots: g.dots, h: g.tb.h }));
  if (w < 1024) ok(g.small === 0, w + ' px: toolbar buttons are at least 44 × 44 px for touch', String(g.small));
  // sticky: scroll through the editor
  const top = await p.evaluate(() => document.querySelector('.jodit-container').getBoundingClientRect().top + scrollY);
  const bad = [];
  for (const dy of [top + 200, top + 600, top + 1000]) {
    await p.evaluate(y => scrollTo(0, y), dy); await wait(150);
    const s = await p.evaluate(() => { const hb = document.querySelector('.topbar').getBoundingClientRect(), t = document.querySelector('.jodit-toolbar__box').getBoundingClientRect(), e = document.querySelector('.jodit-container').getBoundingClientRect(); return { hb: hb.bottom, hpos: getComputedStyle(document.querySelector('.topbar')).position, t: t.top, tb: t.bottom, eb: e.bottom, el: e.left, tl: t.left }; });
    const headerH = /sticky|fixed/.test(s.hpos) ? s.hb : 0;
    if (s.eb > headerH + 150 && Math.abs(s.t - headerH) > 1.5) bad.push(`${dy - top}: toolbar at ${s.t}, header ends at ${headerH}`);
  }
  ok(bad.length === 0, w + ' px: while scrolling, the toolbar stays right under the admin header', bad.join(' | '));
  if (w === 390 || w === 1440) {   // menus of the admin header open above the stuck toolbar
    await p.evaluate(y => scrollTo(0, y), top + 300); await wait(150);
    for (const [btn, menu] of [['button[aria-controls="acctMenu"]', '#acctMenu'], ['button[aria-controls="ntMenu"]', '#ntMenu']]) {
      if (!(await p.$(btn))) continue;
      await p.click(btn); await wait(250);
      const r = await p.evaluate(sel => {
        const m = document.querySelector(sel), t = document.querySelector('.jodit-toolbar__box');
        const a = m.getBoundingClientRect(), c = t.getBoundingClientRect();
        const l = Math.max(a.left, c.left), rr = Math.min(a.right, c.right), tp = Math.max(a.top, c.top), bt = Math.min(a.bottom, c.bottom);
        if (rr - l < 2 || bt - tp < 2) return 'no overlap';
        return m.contains(document.elementFromPoint((l + rr) / 2, (tp + bt) / 2)) ? 'on top' : 'under the toolbar';
      }, menu);
      ok(r !== 'under the toolbar', w + ' px: ' + menu + ' opens above the stuck toolbar', r);
      await p.keyboard.press('Escape'); await wait(150);
    }
  }
  if (w < 768) {
    await p.evaluate(() => scrollTo(0, 0));
    await p.evaluate(() => document.querySelector('.jodit-container').scrollIntoView({ block: 'start' })); await wait(200);
    await tb('dots');
    const dp = await p.evaluate(() => { const pp = [...document.querySelectorAll('.jodit-popup')].pop(); if (!pp) return null; const r = pp.getBoundingClientRect(); return { l: r.left, r: r.right, vw: document.documentElement.clientWidth, n: pp.querySelectorAll('.jodit-toolbar-button').length }; });
    ok(dp && dp.n > 10 && dp.l >= -0.5 && dp.r <= dp.vw + 0.5, w + ' px: the "…" menu opens inside the screen with the other buttons', JSON.stringify(dp));
    await p.keyboard.press('Escape'); await wait(150);
    await tab('source');
    const sg = await p.evaluate(() => { const c = document.querySelector('.ed-source .cm-editor').getBoundingClientRect(), t = document.querySelector('.ed-tools').getBoundingClientRect(); return { cl: c.left, cr: c.right, ch: c.height, tr: t.right, vw: document.documentElement.clientWidth, over: document.documentElement.scrollWidth - document.documentElement.clientWidth }; });
    ok(sg.cl >= -0.5 && sg.cr <= sg.vw + 0.5 && sg.ch > 150 && sg.tr <= sg.vw + 0.5 && sg.over <= 0, w + ' px: the source editor and its tools fit the screen', JSON.stringify(sg));
    await cmFocus(); await ctrl('End'); await p.keyboard.type('<p>phone'); await wait(200);
    ok(/<p>phone<\/p>\s*$/.test(await H()), w + ' px: typing in the source editor works', JSON.stringify((await H()).slice(-60)));
  }
}
// full screen
await p.setViewport({ width: 1280, height: 800 });
await open('/admin/article-edit.php?id=' + storyId);
await p.evaluate(() => document.querySelector('#f-content').ridhuSetHtml(Array.from({ length: 60 }, (_, i) => '<p>Paragraph ' + i + '.</p>').join('')));
await p.evaluate(() => [...document.querySelectorAll('.ed-tool')].find(x => /full screen/i.test(x.textContent)).click()); await wait(400);
const fs1 = await p.evaluate(() => { const f = document.querySelector('.ed.is-full'); if (!f) return null; const r = f.getBoundingClientRect(); return { l: r.left, t: r.top, w: r.width, h: r.height, lock: document.documentElement.classList.contains('ed-lock'), vw: innerWidth, vh: innerHeight }; });
const fsTb0 = await p.evaluate(() => document.querySelector('.jodit-toolbar__box').getBoundingClientRect().top);
const fsScroll = await p.evaluate(() => { const w = [document.querySelector('.jodit-wysiwyg'), document.querySelector('.jodit-workplace')].find(x => x.scrollHeight > x.clientHeight + 100) || document.querySelector('.jodit-wysiwyg'); const can = w.scrollHeight > w.clientHeight + 100; w.scrollTop = w.scrollHeight; return { can, bottom: w.getBoundingClientRect().bottom, last: document.querySelector('.jodit-wysiwyg p:last-child').getBoundingClientRect().bottom }; });
await wait(300);
const fsTb = await p.evaluate(() => document.querySelector('.jodit-toolbar__box').getBoundingClientRect().top);
ok(fs1 && fs1.lock && Math.abs(fs1.w - fs1.vw) < 2 && Math.abs(fs1.h - fs1.vh) < 2, 'full screen covers the window and locks the page', JSON.stringify(fs1));
ok(fsTb0 >= 0 && fsTb0 < 120 && Math.abs(fsTb - fsTb0) <= 1, 'full screen: the toolbar stays at the top while the text scrolls', fsTb0 + ' → ' + fsTb);
ok(fsScroll.can && fsScroll.last <= fsScroll.bottom + 1 && fsScroll.bottom <= fs1.vh + 1, 'full screen: the text scrolls inside the window to its end', JSON.stringify(fsScroll));
await caretEnd(); await p.keyboard.press('Escape'); await wait(300);
ok(await p.evaluate(() => !document.querySelector('.ed.is-full') && !document.documentElement.classList.contains('ed-lock')), 'Escape leaves full screen (visual)');
await tab('source');
await p.evaluate(() => [...document.querySelectorAll('.ed-tool')].find(x => /full screen/i.test(x.textContent)).click()); await wait(300);
await cmFocus(); await p.keyboard.press('Escape'); await wait(300);
ok(await p.evaluate(() => !document.querySelector('.ed.is-full')), 'Escape leaves full screen (source)');

// ============================================================ 9. live updates and static pages
await p.setViewport({ width: 1280, height: 900 });
await open('/admin/live-updates.php?id=' + liveId, '#lu-body');
ok(await p.evaluate(() => document.querySelectorAll('.jodit-container').length === 1), 'live updates: the editor loads');
await p.evaluate(() => { const ed = document.querySelector('.jodit-wysiwyg'); ed.focus(); });
await p.keyboard.type('Live update ' + STAMP);
await p.evaluate(() => { const ed = document.querySelector('.jodit-wysiwyg'); const r = document.createRange(); r.selectNodeContents(ed.querySelector('p') || ed); getSelection().removeAllRanges(); getSelection().addRange(r); });
await tb('bold');
await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle2' }), p.evaluate(() => document.querySelector('#lu-form button[name=op][value=publish]').click())]);
const lu = sql(`SELECT body FROM live_updates WHERE article_id = ${liveId} ORDER BY id DESC LIMIT 1`);
ok(lu === '<p><strong>Live update ' + STAMP + '</strong></p>', 'live updates: the update is published with its formatting', lu);
await open('/admin/pages.php?edit=' + encodeURIComponent(pageSlug), 'textarea[name=body]');
ok(await p.evaluate(() => document.querySelectorAll('.jodit-container').length === 1), 'pages: the editor loads');
const pg0 = await H('textarea[name=body]');
ok(norm(pg0).length > 0 && (await p.evaluate((a, b) => RidhuEditor.lost(a, b).length, pageBody, pg0)) === 0, 'pages: the stored page loads without loss');
await p.evaluate(() => { const ed = document.querySelector('.jodit-wysiwyg'); ed.focus(); const last = [...ed.querySelectorAll('p')].pop() || ed; const r = document.createRange(); r.selectNodeContents(last); r.collapse(false); getSelection().removeAllRanges(); getSelection().addRange(r); });
await p.keyboard.type(' Page edit ' + STAMP);
await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle2' }), p.evaluate(() => document.querySelector('textarea[name=body]').form.querySelector('button[type=submit]:not([formaction])').click())]);
ok(sql(`SELECT body FROM pages WHERE slug = ${q(pageSlug)}`).includes('Page edit ' + STAMP), 'pages: saving stores the edit');

// ============================================================ 10. robots.txt and Integrations (CodeMirror 6)
await p.goto(BASE + '/admin/seo.php?tab=robots', { waitUntil: 'networkidle2' }); await wait(500);
const rb = await p.evaluate(() => { const c = document.querySelector('.robots-cm .cm-editor'), ta = document.querySelector('.robots-cm') && document.querySelector('.robots-cm').previousElementSibling; return { cm: !!c, ta: ta && ta.tagName, hidden: ta && ta.hidden, old: !!document.querySelector('.CodeMirror') }; });
ok(rb.cm && rb.ta === 'TEXTAREA' && rb.hidden && !rb.old, 'robots.txt: CodeMirror 6 replaces the text box', JSON.stringify(rb));
if (rb.cm) {
  await p.evaluate(() => document.querySelector('.robots-cm .cm-content').focus());
  await ctrl('End'); await p.keyboard.press('Enter'); await p.keyboard.type('Disallow: /edtest-' + STAMP + '/'); await wait(300);
  ok(await p.evaluate(s => document.querySelector('.robots-cm').previousElementSibling.value.includes('Disallow: /edtest-' + s + '/'), STAMP), 'robots.txt: the form field follows the editor');
}
await p.goto(BASE + '/admin/integrations.php?tab=head&new=1', { waitUntil: 'networkidle2' }); await wait(500);
const ig = await p.evaluate(() => ({ cm: document.querySelectorAll('.int-cm .cm-editor').length, old: !!document.querySelector('.CodeMirror') }));
if (!ig.cm) {   // the code box may be on the "add snippet" form
  const opener = await p.$('[data-int-new], a[href*="integrations.php?new"], a[href*="action=new"], button[data-open-snippet]');
  if (opener) { await opener.click(); await wait(600); ig.cm = await p.evaluate(() => document.querySelectorAll('.int-cm .cm-editor').length); }
}
ok(ig.cm >= 1 && !ig.old, 'Integrations: the code box is CodeMirror 6', JSON.stringify(ig));

ok(errs.length === 0, 'no JavaScript errors', [...new Set(errs)].slice(0, 5).join(' | '));
} catch (e) {
  ok(false, 'the test ran to the end', e.stack);
} finally {
  await b.close();
  cleanup();
}
console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
