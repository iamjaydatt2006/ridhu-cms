/* Admin → Pages end to end, in real Chrome with database checks: the whole workflow of a page, the editor modes,
 * video, autosave and failures, list tools, built-in pages, permissions and security, at phone to desktop widths.
 *
 *   node pages.mjs http://127.0.0.1:8189 --user=… --pass=… --db=NAME --mysql="mysql -h127.0.0.1 -uroot" --yes
 *
 * CHANGES DATA (test copies only, --yes): creates pages (and 25 more for the list), a user without the Pages
 * permission, redirects and "gone" entries for the pages it renames and deletes, edits the About page and puts it
 * back; removes all of it at the end.
 */
import puppeteer from 'puppeteer-core';
import { existsSync, readFileSync, writeFileSync, mkdirSync } from 'fs';
import { execFileSync } from 'child_process';

const args = Object.fromEntries(process.argv.slice(3).map(a => { const s = a.replace(/^--/, ''); const i = s.indexOf('='); return i < 0 ? [s, ''] : [s.slice(0, i), s.slice(i + 1)]; }));
if (!('yes' in args) || !args.db) { console.error('Test copies only: --yes --db=NAME --mysql="mysql …"'); process.exit(2); }
const BASE = (process.argv[2] || 'http://127.0.0.1:8189').replace(/\/$/, '');
const MYSQL = (args.mysql || 'mysql -h127.0.0.1 -uroot').split(/\s+/);
// A change written straight into the database (here, and in phpMyAdmin) does not pass through the CMS, so the page cache
// (storage/cache/pages, 1.8.0) cannot know about it; on a live site an administrator presses System → Cache Management →
// "Clear page and data cache". After its own direct writes this test does the same: it moves the cache generation.
const pageCacheStale = () => {
  const dir = (process.env.SITE_ROOT || '..') + '/storage/cache/pages';
  try { mkdirSync(dir, { recursive: true }); const g = parseInt(readFileSync(dir + '/generation', 'utf8'), 10) || 0; writeFileSync(dir + '/generation', String(g + 1)); } catch (e) { /* no cache folder: nothing cached */ }
};
const sql = q => { const out = execFileSync(MYSQL[0], [...MYSQL.slice(1), '-N', '-B', args.db], { input: q, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'], maxBuffer: 64 << 20 }).trim(); if (/^\s*(UPDATE|INSERT|DELETE|REPLACE)\b/i.test(q)) { pageCacheStale(); } return out; };
const q = s => "'" + String(s).replace(/\\/g, '\\\\').replace(/'/g, "\\'") + "'";
const b64 = s => Buffer.from(sql(s).replace(/\\n|\s/g, ''), 'base64').toString('utf8');
const chrome = args.chrome || ['/usr/bin/google-chrome', '/usr/bin/google-chrome-stable', '/usr/bin/chromium'].find(existsSync);
let pass = 0, fail = 0;
const ok = (c, m, d = '') => { if (c) { pass++; console.log('PASS ' + m); } else { fail++; console.log('FAIL ' + m + (d !== '' ? ' — ' + String(d).slice(0, 500) : '')); } };
const wait = ms => new Promise(r => setTimeout(r, ms));
const T = 'pgtest' + Date.now().toString(36);
const about0 = sql("SELECT TO_BASE64(CONCAT_WS(CHAR(1), title, IFNULL(seo_title,''), meta_desc, body, version)) FROM pages WHERE slug = 'about-us'").replace(/\\n|\s/g, '');
const maxRedirect = +sql('SELECT IFNULL(MAX(id), 0) FROM redirects'), maxGone = +sql('SELECT IFNULL(MAX(id), 0) FROM gone_urls');
// the image test picks from the Media Library: on an empty library (a fresh CI database) add one entry for a bundled image
if (+sql("SELECT COUNT(*) FROM media WHERE type = 'image' AND status = 'active'") === 0)
  sql(`INSERT INTO media (url, type, alt_text, title, original_name, filename, mime, format, width, height, size_kb, bytes) VALUES ('assets/img/og-cover.jpg', 'image', 'Cover', '${T} cover', '${T}-cover.jpg', 'og-cover.jpg', 'image/jpeg', 'jpg', 1200, 630, 13, 12547)`);

function cleanup() {
  sql(`DELETE FROM media WHERE original_name = '${T}-cover.jpg'`);
  const ids = sql(`SELECT id FROM pages WHERE slug LIKE '${T}%' OR title LIKE '%${T}%'`).split('\n').filter(Boolean);
  if (ids.length) { sql(`DELETE FROM page_autosaves WHERE page_id IN (${ids.join(',')})`); sql(`DELETE FROM pages WHERE id IN (${ids.join(',')})`); }
  sql(`DELETE FROM page_autosaves WHERE fields LIKE '%${T}%'`);
  sql(`DELETE FROM redirects WHERE id > ${maxRedirect} AND (from_path LIKE '%${T}%' OR to_url LIKE '%${T}%')`);
  sql(`DELETE FROM gone_urls WHERE id > ${maxGone} AND path LIKE '%${T}%'`);
  sql(`DELETE FROM users WHERE username = '${T}-author'`);
  const [t, st, md, body, ver] = Buffer.from(about0, 'base64').toString('utf8').split('\u0001');
  sql(`UPDATE pages SET title = ${q(t)}, seo_title = ${st === '' ? 'NULL' : q(st)}, meta_desc = ${q(md)}, body = FROM_BASE64('${Buffer.from(body, 'utf8').toString('base64')}'), editor_mode = 'visual', updated_at = updated_at WHERE slug = 'about-us'`);
}

const b = await puppeteer.launch({ executablePath: chrome, headless: 'new', args: ['--no-sandbox'] });
const ctx = b.defaultBrowserContext();
const p = await b.newPage();
let errs = [];
const dialogs = [];
p.on('pageerror', e => errs.push(e.message));
p.on('console', m => { if (m.type() === 'error' && !/favicon|status of 40[49]|status of 41[039]|Failed to load resource|ERR_INTERNET_DISCONNECTED|i\.ytimg/.test(m.text())) errs.push(m.text()); });
p.on('dialog', d => { dialogs.push(d.type() + ': ' + d.message()); d.accept(); });
await p.setRequestInterception(true);
let blockAutosave = false, autosaves = 0;
p.on('request', r => {
  const u = r.url();
  if (u.includes('pages.php?action=autosave')) { autosaves++; if (blockAutosave) return r.abort('internetdisconnected'); }
  if (!u.startsWith(BASE) && !/fonts\.(googleapis|gstatic)/.test(u)) return r.respond({ status: 204, body: '' });
  r.continue();
});
async function login(page, user, pass) {
  await page.goto(BASE + '/admin/login.php', { waitUntil: 'networkidle2' });
  await page.type('input[name=identifier]', user); await page.type('input[name=password]', pass);
  await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
}
const TA = '#pg-body';
const ready = async (pg = p) => { await pg.waitForFunction(s => { const t = document.querySelector(s); return t && t.ridhuReady; }, { timeout: 20000 }, TA); await wait(500); };
const mode = (pg = p) => pg.evaluate(s => document.querySelector(s).ridhuMode(), TA);
const H = (pg = p) => pg.evaluate(s => document.querySelector(s).ridhuGetHtml(), TA);
const tab = re => p.evaluate(re => [...document.querySelectorAll('.ed-tab')].find(x => new RegExp(re, 'i').test(x.textContent)).click(), re).then(() => wait(400));
const submit = (op, pg = p) => Promise.all([pg.waitForNavigation({ waitUntil: 'networkidle2' }), pg.evaluate(op => document.querySelector('#pgForm button[name=op][value=' + op + ']').click(), op)]);
const state = () => p.evaluate(() => { const s = document.getElementById('pgState'); return s ? s.getAttribute('data-state') + '|' + s.textContent : ''; });
const row = slug => sql(`SELECT id, status, editor_mode, version FROM pages WHERE slug = ${q(slug)}`).split('\t');
const bodyOf = id => b64(`SELECT TO_BASE64(body) FROM pages WHERE id = ${id}`);
const http = async (path, opts = {}) => { const r = await fetch(BASE + path, { redirect: 'manual', ...opts }); return { code: r.status, loc: r.headers.get('location') || '', text: r.status === 200 ? await r.text() : '' }; };
const dlg = () => p.evaluate(() => !!document.querySelector('.ed-dialog'));
const dlgSet = (n, v) => p.evaluate((n, v) => { const e = document.querySelector('.ed-dialog [name="' + n + '"]'); if (e.type === 'checkbox') e.checked = v; else e.value = v; e.dispatchEvent(new Event('input', { bubbles: true })); e.dispatchEvent(new Event('change', { bubbles: true })); }, n, v);
const dlgOk = () => p.evaluate(() => document.querySelector('.ed-dialog [data-ok]').click()).then(() => wait(400));

try {
await login(p, args.user, args.pass);
await p.setViewport({ width: 1440, height: 900 });

// ============================================================ 1. a new page: visual editor, then HTML source
await p.goto(BASE + '/admin/pages.php?new=1', { waitUntil: 'networkidle2' }); await ready();
ok(await mode() === 'visual' && /Not saved yet/.test(await state()), 'a new page opens in the visual editor, "Not saved yet"');
const title = 'About the ' + T + ' desk';
await p.type('#pg-title', title);
ok(await p.$eval('#pg-slug', e => e.value) === ('about-the-' + T + '-desk').toLowerCase(), 'the address is made from the title as it is typed', await p.$eval('#pg-slug', e => e.value));
await p.evaluate(() => { const ed = document.querySelector('.jodit-wysiwyg'); ed.focus(); });
await p.keyboard.type('Written in the visual editor.');
await wait(300);
ok(/Written in the visual editor\./.test(await H()), 'typing in the visual editor');
await tab('source');
ok(await mode() === 'source', 'HTML source opens when asked');
// the reported bug: clicks and typing in the source must never switch back to the visual editor
const cmBox = await p.evaluate(() => { const r = document.querySelector('.ed-source .cm-content').getBoundingClientRect(); return { x: r.left + 60, y: r.top + 12 }; });
for (let i = 0; i < 3; i++) { await p.mouse.click(cmBox.x + i * 30, cmBox.y); await wait(150); }
await p.keyboard.type(' ');
await p.evaluate(() => document.querySelector('label[for="pg-body"]').click()); await wait(200);
ok(await mode() === 'source', 'clicking and typing in the HTML source (and clicking its label) never switches to the visual editor', await mode());
const html = `<section class="intro ${T}" id="who-we-are">
  <h2 id="mission">Our mission</h2>
  <p>Line one<br>
    line two with <a href="https://example.com/about" class="ext" title="Example">a link</a>, <sup>sup</sup> and <sub>sub</sub>.</p>
  <!-- an editor note -->
  <ol start="3"><li>Three</li><li>Four</li></ol>
  <blockquote><p>A quote.</p></blockquote>
  <table><caption>T</caption><thead><tr><th scope="col">A</th></tr></thead><tbody><tr><td>1</td></tr></tbody></table>
  <pre><code>code block</code></pre>
  <hr>
  <figure class="media"><video controls preload="metadata" poster="/assets/img/og-cover.jpg"><source src="/assets/uploads/${T}.webm" type="video/webm"><source src="/assets/uploads/${T}.mp4" type="video/mp4">Your browser cannot play this video.</video><figcaption>Native video</figcaption></figure>
  <figure class="media"><oembed url="https://www.youtube.com/watch?v=aqz-KE-bpKQ"></oembed></figure>
  <p><iframe src="https://player.vimeo.com/video/76979871" width="640" height="360" title="Vimeo" allowfullscreen></iframe></p>
  <p onclick="window.__xss=1">Handler <a href="javascript:window.__xss=2">js link</a></p><script>window.__xss=3</script><iframe src="https://evil.example/x"></iframe>
</section>`;
await p.evaluate(h => document.querySelector('#pg-body').ridhuSetHtml(h), html);
await wait(300);
ok(await mode() === 'source' && (await H()) === html, 'the HTML is in the source editor exactly as written');
await submit('draft');
let [pid, pstatus, pmode, pver] = row(('about-the-' + T + '-desk').toLowerCase());
ok(+pid > 0 && pstatus === 'draft' && pmode === 'html', 'Save draft creates the page as a draft, in HTML source mode', [pid, pstatus, pmode].join(' '));
let stored = bodyOf(pid);
ok(stored.includes(`<section class="intro ${T}" id="who-we-are">`) && stored.includes('<!-- an editor note -->') && stored.includes('<br>\n    line two') && stored.includes('<ol start="3">')
  && stored.includes('<source src="/assets/uploads/' + T + '.webm" type="video/webm">') && stored.includes('<oembed url="https://www.youtube.com/watch?v=aqz-KE-bpKQ">') && /<iframe src="https:\/\/player\.vimeo\.com\/video\/76979871"[^>]*sandbox=/.test(stored),
  'stored: structure, classes, ids, formatting, comments, lists, video sources, embeds and trusted frames kept', stored.slice(0, 600));
ok(!/onclick|javascript:|<script|evil\.example/i.test(stored), 'stored: event handlers, javascript: links, scripts and untrusted frames removed');
// reopen: still HTML source, with the stored HTML exactly
await ready();
ok(await mode() === 'source' && (await H()) === stored, 'reopening shows the page in HTML source with the stored HTML exactly');
ok(/All changes saved/.test(await state()), 'the status says the page is saved', await state());
// saving again without changes changes nothing
await submit('draft');
ok(bodyOf(pid) === stored && row(('about-the-' + T + '-desk').toLowerCase())[2] === 'html', 'saving without changes keeps the HTML and the mode');
await ready();

// ============================================================ 2. visual editor: images, tables, video (no freezing)
await tab('visual');
ok(await mode() === 'visual', 'switching to the visual editor by hand');
const vis0 = await H();
ok(await p.evaluate((a, b) => RidhuEditor.lost(a, b).filter(k => !/^(script|iframe|p\[onclick\])/.test(k)).length === 0, stored, vis0), 'nothing of the stored page is lost in the visual editor', await p.evaluate((a, b) => RidhuEditor.lost(a, b).join(' '), stored, vis0));
// image from the Media Library
await p.evaluate(() => { const ed = document.querySelector('.jodit-wysiwyg'); ed.focus(); const r = document.createRange(); r.selectNodeContents(ed.querySelector('h2')); r.collapse(false); getSelection().removeAllRanges(); getSelection().addRange(r); });
await p.evaluate(() => document.querySelector('.jodit-toolbar__box [data-ref="ridhuImage"] button').click());
await p.waitForSelector('.ed-dialog [data-lib]', { visible: true });
await p.evaluate(() => document.querySelector('.ed-dialog [data-lib]').click());
await p.waitForSelector('.media-modal .media-pick-item', { visible: true, timeout: 10000 });
await p.evaluate(() => document.querySelector('.media-modal .media-pick-item').click()); await wait(200);
await p.evaluate(() => document.querySelector('.media-modal [data-mp-ok]').click()); await wait(400);
await dlgSet('alt', 'A picture ' + T); await dlgOk();
const imgHtml = ((await H()).match(new RegExp('<figure class="image"><img src="[^"]+" alt="A picture ' + T + '"[^>]*>(?:<figcaption>.*?</figcaption>)?</figure>')) || [''])[0];
ok(imgHtml !== '', 'image from the Media Library inserted');
// table
await p.evaluate(() => document.querySelector('.jodit-toolbar__box [data-ref="table"] .jodit-toolbar-button__button').click()); await wait(300);
await p.evaluate(() => { const c = [...document.querySelectorAll('.jodit-popup [data-index]')][5]; c.dispatchEvent(new MouseEvent('mousemove', { bubbles: true })); c.dispatchEvent(new MouseEvent('mousedown', { bubbles: true })); c.click(); }); await wait(300);
ok(((await H()).match(/<table/g) || []).length === 2, 'table inserted');
// video: a YouTube link — then the editor keeps working (typing after it)
const media = async (fields, editFig) => {
  if (editFig !== undefined) { await p.evaluate(i => { const f = document.querySelectorAll('.jodit-wysiwyg figure.media')[i]; f.scrollIntoView({ block: 'center' }); f.dispatchEvent(new MouseEvent('dblclick', { bubbles: true })); }, editFig); }
  else { await p.evaluate(() => { const ed = document.querySelector('.jodit-wysiwyg'); ed.focus(); const last = [...ed.children].pop(); const r = document.createRange(); r.selectNodeContents(last); r.collapse(false); getSelection().removeAllRanges(); getSelection().addRange(r); }); await p.evaluate(() => document.querySelector('.jodit-toolbar__box [data-ref="ridhuMedia"] button').click()); }
  await p.waitForSelector('.ed-dialog [name=code]', { visible: true });
  for (const [k, v] of Object.entries(fields)) await dlgSet(k, v);
};
await p.evaluate(() => document.querySelector('#pg-body').ridhuSetHtml('<p>Start.</p>'));
await media({ code: 'https://youtu.be/aqz-KE-bpKQ' });
const found = await p.evaluate(() => ({ t: document.querySelector('.ed-dialog .ed-med-found').textContent, img: !!document.querySelector('.ed-dialog .ed-med-prev img') }));
ok(/Recognised: YouTube video \(aqz-KE-bpKQ\)/.test(found.t) && found.img, 'video dialog: the link is recognised, with a preview picture', JSON.stringify(found));
await dlgSet('caption', 'A YouTube caption'); await dlgSet('width', 'media-w75');
await dlgOk();
ok(!(await dlg()) && (await H()).includes('<figure class="media media-w75"><oembed url="https://youtu.be/aqz-KE-bpKQ"></oembed><figcaption>A YouTube caption</figcaption></figure>'), 'video: a YouTube link inserted with width and caption', await H());
await p.keyboard.type('Typed after the video.'); await wait(300);
ok(/<\/figure><p>Typed after the video\.<\/p>$/.test(await H()), 'the editor keeps working after a video (the cursor is below it, typing works)', (await H()).slice(-120));
// a video file in three formats, checked as it is typed
await media({ video: '/assets/uploads/' + T + '.txt' });
ok(/MP4, WebM or Ogg/.test(await p.$eval('.ed-dialog .ed-med-found', e => e.textContent)), 'video dialog: a file that is not MP4, WebM or Ogg is refused as it is typed');
await dlgSet('video', '/assets/uploads/' + T + '.ogv'); await dlgSet('video2', '/assets/uploads/' + T + '.mp4'); await dlgSet('poster', '/assets/img/og-cover.jpg'); await dlgSet('loop', true);
ok(await p.evaluate(() => !!document.querySelector('.ed-dialog .ed-med-prev video')), 'video dialog: the file is previewed in a player');
await dlgOk();
ok((await H()).includes(`<figure class="media"><video controls="" preload="metadata" poster="/assets/img/og-cover.jpg" loop=""><source src="/assets/uploads/${T}.ogv" type="video/ogg"><source src="/assets/uploads/${T}.mp4" type="video/mp4">`), 'video: an Ogg and an MP4 source in one player', await H());
// change the YouTube video into a Vimeo one (double-click), then remove the file video
await media({ code: 'https://vimeo.com/76979871' }, 0);
ok(await p.$eval('.ed-dialog [name=caption]', e => e.value) === 'A YouTube caption' && await p.$eval('.ed-dialog [name=width]', e => e.value) === 'media-w75', 'double-click: the dialog shows the video\'s caption and width');
await dlgOk();
let h2 = await H();
ok(h2.includes('<oembed url="https://vimeo.com/76979871">') && !h2.includes('youtu.be') && (h2.match(/<figure class="media/g) || []).length === 2, 'video replaced (one block, the new address)', h2);
await media({}, 1);
await p.evaluate(() => document.querySelector('.ed-dialog [data-remove]').click()); await wait(300);
h2 = await H();
ok(!h2.includes('<video') && (h2.match(/<figure class="media/g) || []).length === 1, 'video removed', h2);
// modes back and forth keep the video
await tab('source'); await tab('visual');
ok((await H()).includes('<oembed url="https://vimeo.com/76979871">'), 'the video survives switching modes');
await p.evaluate(h => document.querySelector('#pg-body').ridhuInsertHtml(h), imgHtml);   // the picture again (the video checks started from an empty text)
ok(!dialogs.length, 'no alert / confirm / prompt', dialogs.join(' | '));

// ============================================================ 3. preview, publish, edit published, rename
// typing right after inserting the picture: a new paragraph below it (not text inside the figure)
await p.keyboard.type('Unsaved line ' + T);
await wait(300);
ok(new RegExp('</figure><p>Unsaved line ' + T + '</p>$').test(await H()), 'typing after inserting a picture starts a new paragraph below it', (await H()).slice(-160));
ok(!/src="https?:\/\/127\.0\.0\.1/.test(await H()), 'pictures from the Media Library are stored with a site address (no host)');
await wait(300);
const prevTab = new Promise(res => ctx.once('targetcreated', t => res(t.page())));
await p.evaluate(() => document.querySelector('#pgForm button[name=op][value=preview]').click());
const pv = await prevTab; await pv.waitForNavigation({ waitUntil: 'networkidle2' }).catch(() => {}); await wait(500);
const pvh = await pv.content();
ok(pvh.includes('Unsaved line ' + T) && /noindex/.test(pvh) && /only editors see this preview/.test(pvh), 'Preview shows the unsaved version, not indexed');
ok((await http('/page/' + ('about-the-' + T + '-desk').toLowerCase())).code === 404, 'a draft is not public');
await pv.close();
await submit('publish');
[pid, pstatus, pmode] = row(('about-the-' + T + '-desk').toLowerCase());
ok(pstatus === 'published' && pmode === 'visual', 'Publish: published, the mode it was saved in (visual) remembered', [pstatus, pmode].join(' '));
let pub = await http('/page/' + ('about-the-' + T + '-desk').toLowerCase());
ok(pub.code === 200 && pub.text.includes('Unsaved line ' + T) && pub.text.includes('player.vimeo.com/video/76979871') && pub.text.includes('A picture ' + T), 'the published page shows the text, the image and the video', JSON.stringify({ code: pub.code, text: pub.text.includes('Unsaved line ' + T), vimeo: pub.text.includes('player.vimeo.com/video/76979871'), img: pub.text.includes('A picture ' + T) }));
ok(new RegExp('<link rel="canonical" href="[^"]*/page/' + ('about-the-' + T + '-desk').toLowerCase() + '"').test(pub.text) && /<meta property="og:title"/.test(pub.text), 'canonical and Open Graph tags');
ok(await (async () => { const s = await http('/sitemap.xml'); const idx = s.text; const files = [...idx.matchAll(/<loc>([^<]+)<\/loc>/g)].map(m => m[1].replace(/^https?:\/\/[^/]+/, '')).filter(x => /page/.test(x)); for (const f of files) { const r = await http(f); if (r.text.includes('/page/' + ('about-the-' + T + '-desk').toLowerCase())) return true; } return false; })(), 'the published page is in the sitemap');
// edit the published page: SEO fields, a new address
await ready();
await p.$eval('#pg-seo-title', (e, v) => { e.value = v; }, 'SEO title ' + T);
await p.$eval('#pg-meta', (e, v) => { e.value = v; }, 'Meta description ' + T);
await p.$eval('#pg-og-title', (e, v) => { e.value = v; }, 'Social ' + T);
await p.$eval('#pg-slug', (e, v) => { e.value = v; }, T + '-renamed');
await submit('publish');
pub = await http('/page/' + T + '-renamed');
ok(pub.code === 200 && pub.text.includes('<title>SEO title ' + T) && pub.text.includes('Meta description ' + T) && pub.text.includes('content="Social ' + T + '"'), 'SEO title, meta description and social title on the page');
const old = await http('/page/' + ('about-the-' + T + '-desk').toLowerCase());
ok(old.code === 301 && old.loc.endsWith('/page/' + T + '-renamed'), 'the old address redirects to the new one (301)', old.code + ' ' + old.loc);
pid = row(T + '-renamed')[0];

// ============================================================ 4. validation and conflicts keep the text
await ready();
await p.$eval('#pg-slug', e => { e.value = 'about-us'; });
await p.$eval('#pg-canon', e => { e.value = 'javascript:alert(1)'; });
await p.evaluate(t => document.querySelector('#pg-body').ridhuSetHtml('<p>Kept after an error ' + t + '</p>'), T);
await submit('publish');
const ve = await p.evaluate(() => ({ list: (document.getElementById('pgErrors') || {}).textContent || '', inv: [...document.querySelectorAll('[aria-invalid="true"]')].map(e => e.name) }));
ok(/reserved/.test(ve.list) && /https:\/\//.test(ve.list) && ve.inv.includes('slug') && ve.inv.includes('canonical_url'), 'a reserved address and a bad canonical are refused, the fields marked', JSON.stringify(ve));
await ready();
ok((await H()).includes('Kept after an error ' + T) && !bodyOf(pid).includes('Kept after an error'), 'the text written stays in the form and nothing is saved');
// someone else saves in between: no silent overwrite
await p.$eval('#pg-slug', (e, v) => { e.value = v; }, T + '-renamed');
await p.$eval('#pg-canon', e => { e.value = ''; });
sql(`UPDATE pages SET version = version + 1, body = '<p>Saved by someone else</p>' WHERE id = ${pid}`);
await submit('publish');
ok(/changed by .* after you opened it/.test(await p.evaluate(() => (document.getElementById('pgErrors') || {}).textContent || '')) && bodyOf(pid) === '<p>Saved by someone else</p>', 'a save after someone else\'s is refused with an explanation (nothing overwritten)');
await ready();
ok((await H()).includes('Kept after an error ' + T), 'and the text written is still in the form');

// ============================================================ 5. autosave, failures, restore
await p.goto(BASE + '/admin/pages.php?edit=' + pid, { waitUntil: 'networkidle2' }); await ready();
await p.evaluate(() => { const ed = document.querySelector('.jodit-wysiwyg'); ed.focus(); const r = document.createRange(); r.selectNodeContents(ed); r.collapse(false); getSelection().removeAllRanges(); getSelection().addRange(r); });
await p.keyboard.type(' Autosaved ' + T);
let s0 = '';
for (let i = 0; i < 40 && !/Working copy saved/.test(s0); i++) { await wait(250); s0 = await state(); }
ok(/Working copy saved/.test(s0), 'typing is autosaved as a working copy (server confirmed)', s0);
ok(sql(`SELECT COUNT(*) FROM page_autosaves WHERE page_id = ${pid} AND fields LIKE '%Autosaved ${T}%'`) === '1' && !bodyOf(pid).includes('Autosaved'), 'the working copy is in the database; the page itself is unchanged');
ok((await http('/page/' + T + '-renamed')).text.includes('Saved by someone else'), 'the public page is unchanged by autosave');
// network failure: retried, kept on this device, leaving warns
blockAutosave = true;
await p.keyboard.type(' Offline ' + T);
let s1 = '';
for (let i = 0; i < 30 && !/error|offline/.test(s1); i++) { await wait(250); s1 = await state(); }
ok(/^(error|offline)\|.*kept on this device/.test(s1), 'a failed autosave says so and keeps the work on this device', s1);
ok(await p.evaluate((pid, t) => (localStorage.getItem('ridhu-page:p' + pid) || '').includes('Offline ' + t), pid, T), 'the changes are in this browser\'s storage');
// reload: the browser asks before leaving with unsaved changes
dialogs.length = 0;
await p.reload({ waitUntil: 'networkidle2' }); await ready();
ok(dialogs.some(d => /^beforeunload/.test(d)), 'leaving with changes that are not saved anywhere asks first', dialogs.join(' | '));
blockAutosave = false;
const banners = await p.evaluate(() => [...document.querySelectorAll('.pg-restore')].map(x => x.textContent.replace(/\s+/g, ' ').trim()));
ok(banners.length === 1 && /Unsaved changes/.test(banners[0]), 'after the reload a restore is offered (the newest copy)', JSON.stringify(banners));
await p.evaluate(() => document.querySelector('.pg-restore .btn:not(.ghost)').click()); await wait(500);
ok((await H()).includes('Autosaved ' + T), 'Restore puts the changes back into the editor', (await H()).slice(-200));
await submit('publish');
ok(bodyOf(pid).includes('Autosaved ' + T) && sql(`SELECT COUNT(*) FROM page_autosaves WHERE page_id = ${pid}`) === '0', 'saving stores them and removes the working copy');
await ready();
ok(!(await p.$('.pg-restore')), 'nothing to restore after a save');
ok(await p.evaluate(pid => localStorage.getItem('ridhu-page:p' + pid) === null, pid), 'this device\'s copy is cleared after a confirmed save');

// ============================================================ 6. duplicate, unpublish, delete
await p.goto(BASE + '/admin/pages.php?q=' + T, { waitUntil: 'networkidle2' });
await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle2' }), p.evaluate(() => document.querySelector('button[name=op][value=duplicate]').click())]);
const copyId = +new URL(p.url()).searchParams.get('edit');
{ const want = 'draft|' + sql(`SELECT title FROM pages WHERE id = ${pid}`) + ' (copy)|' + T + '-renamed-copy', got = sql(`SELECT CONCAT(status, '|', title, '|', slug) FROM pages WHERE id = ${copyId}`);
  ok(copyId > 0 && got === want, 'Duplicate makes a draft copy with its own address', got + ' / ' + want); }
ok(bodyOf(copyId) === bodyOf(pid), 'the copy has the same text');
await p.goto(BASE + '/admin/pages.php?q=' + T, { waitUntil: 'networkidle2' });
dialogs.length = 0;
await p.evaluate(id => [...document.querySelectorAll('form.pg-inline, .pg-acts form')].find(f => f.querySelector('[name=id]').value === String(id)).querySelector('button[value=unpublish]').click(), pid);
await p.waitForSelector('dialog[open], .rd-dialog[open], [role=alertdialog]', { timeout: 5000 }).catch(() => {});
ok(await p.evaluate(() => !!document.querySelector('dialog[open]')), 'Unpublish asks first');
await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle2' }), p.evaluate(() => { const d = document.querySelector('dialog[open]'); [...d.querySelectorAll('button')].find(x => /Unpublish/.test(x.textContent)).click(); })]);
ok(row(T + '-renamed')[1] === 'draft' && (await http('/page/' + T + '-renamed')).code === 404, 'Unpublish: a draft again, readers get 404');
await p.evaluate(id => [...document.querySelectorAll('.pg-acts form')].find(f => f.querySelector('[name=id]').value === String(id)).querySelector('button[value=publish_now]').click(), pid);
await p.waitForSelector('dialog[open]', { timeout: 5000 });
await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle2' }), p.evaluate(() => { const d = document.querySelector('dialog[open]'); [...d.querySelectorAll('button')].find(x => /Publish/.test(x.textContent)).click(); })]);
ok(row(T + '-renamed')[1] === 'published' && (await http('/page/' + T + '-renamed')).code === 200, 'Publish from the list');
await p.evaluate(id => [...document.querySelectorAll('.pg-acts form')].find(f => f.querySelector('[name=id]').value === String(id)).querySelector('button[value=delete]').click(), pid);
await p.waitForSelector('dialog[open]', { timeout: 5000 });
const conf = await p.evaluate(() => document.querySelector('dialog[open]').textContent);
ok(/permanently/.test(conf), 'Delete asks for confirmation', conf.slice(0, 120));
await p.evaluate(() => { const d = document.querySelector('dialog[open]'); [...d.querySelectorAll('button')].find(x => /Cancel|Close|Keep/i.test(x.textContent)).click(); }); await wait(300);
ok(sql(`SELECT COUNT(*) FROM pages WHERE id = ${pid}`) === '1', 'Cancel keeps the page');
await p.evaluate(id => [...document.querySelectorAll('.pg-acts form')].find(f => f.querySelector('[name=id]').value === String(id)).querySelector('button[value=delete]').click(), pid);
await p.waitForSelector('dialog[open]', { timeout: 5000 });
await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle2' }), p.evaluate(() => { const d = document.querySelector('dialog[open]'); [...d.querySelectorAll('button')].find(x => /^Delete/.test(x.textContent.trim())).click(); })]);
ok(sql(`SELECT COUNT(*) FROM pages WHERE id = ${pid}`) === '0' && (await http('/page/' + T + '-renamed')).code === 410, 'Delete removes the page; its address answers 410 Gone');

// ============================================================ 7. list: search, filters, pagination
const many = Array.from({ length: 25 }, (_, i) => `('${T}-list-${String(i).padStart(2, '0')}', 'List ${T} ${i}', '<p>x</p>', '${i % 3 === 0 ? 'draft' : 'published'}', ${i % 5 === 0 ? 'NOW() + INTERVAL 2 DAY' : 'NOW() - INTERVAL 1 DAY'}, NOW(), NOW())`).join(',');
sql(`INSERT INTO pages (slug, title, body, status, published_at, created_at, updated_at) VALUES ${many}`);
await p.goto(BASE + '/admin/pages.php?q=' + encodeURIComponent('List ' + T), { waitUntil: 'networkidle2' });
let li = await p.evaluate(() => ({ rows: document.querySelectorAll('tbody tr').length, bar: (document.querySelector('.pg-bar') || {}).textContent || '' }));
ok(li.rows === 20 && /26|25/.test(li.bar), 'search finds the pages; 20 a page', JSON.stringify(li));
await p.goto(BASE + '/admin/pages.php?q=' + encodeURIComponent('List ' + T) + '&page=2', { waitUntil: 'networkidle2' });
ok(await p.evaluate(() => document.querySelectorAll('tbody tr').length) === 5, 'page 2 has the rest');
const cnt = (st) => +sql(`SELECT COUNT(*) FROM pages WHERE slug LIKE '${T}-list-%' AND ` + { draft: "status <> 'published'", scheduled: "status = 'published' AND published_at > NOW()", published: "status = 'published' AND published_at <= NOW()" }[st]);
for (const st of ['draft', 'scheduled', 'published']) {
  await p.goto(BASE + `/admin/pages.php?status=${st}&per_page=100&q=` + encodeURIComponent('List ' + T), { waitUntil: 'networkidle2' });
  const n = await p.evaluate(() => [...document.querySelectorAll('tbody tr')].filter(r => !r.querySelector('.empty-cell')).length);
  const pills = await p.evaluate(() => [...new Set([...document.querySelectorAll('tbody .pill')].map(x => x.textContent))]);
  ok(n === cnt(st) && pills.length === 1, `filter "${st}": ${n} pages, all ${pills.join('')}`, n + ' / ' + cnt(st));
}
ok((await http('/page/' + T + '-list-05')).code === 404 && (await http('/page/' + T + '-list-01')).code === 200, 'a scheduled page is not public before its time; a published one is');
await p.goto(BASE + '/admin/pages.php?q=zzzz-' + T, { waitUntil: 'networkidle2' });
ok(/No page matches/.test(await p.evaluate(() => document.querySelector('tbody').textContent)), 'an empty search is explained');

// ============================================================ 8. built-in page
await p.goto(BASE + '/admin/pages.php?edit=about-us', { waitUntil: 'networkidle2' }); await ready();
ok(/pages\.php\?edit=\d+$/.test(p.url()) && await p.$eval('#pg-slug', e => e.readOnly) && !(await p.$('button[value=delete]')), 'About: opened by its old link, its address fixed, no Delete');
await p.$eval('#pg-seo-title', (e, v) => { e.value = v; }, 'About SEO ' + T);
await submit('save');
const ab = await http('/about-us.php');
ok(ab.code === 200 && ab.text.includes('<title>About SEO ' + T), 'About keeps its address and uses the SEO title');
ok((await http('/page/about-us')).code === 301, '/page/about-us sends readers to /about-us.php');

// ============================================================ 9. security: permission, CSRF
execFileSync('php', ['-r', `require '${process.env.SITE_ROOT || '.'}/includes/bootstrap.php'; App\\Database::execute("INSERT INTO users (name, email, username, password_hash, role, status, created_at) VALUES ('Pages Test Author', '${T}@test.invalid', '${T}-author', :h, 'author', 'active', NOW())", [':h' => password_hash('Author-Pass-1!', PASSWORD_DEFAULT)]);`]);
const ctx2 = await b.createBrowserContext(); const p2 = await ctx2.newPage();
await login(p2, T + '-author', 'Author-Pass-1!');
const r2 = await p2.goto(BASE + '/admin/pages.php', { waitUntil: 'networkidle2' });
ok(r2.status() === 403, 'a user without the Pages permission is refused (403)', r2.status());
const r3 = await p2.evaluate(async () => (await fetch('pages.php?action=autosave', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}' })).status);
ok(r3 === 403, 'and cannot autosave', r3);
await ctx2.close();
const cs = await p.evaluate(async () => { const f = new FormData(); f.append('op', 'delete'); f.append('id', '1'); return (await fetch('pages.php', { method: 'POST', body: f })).status; });
ok(cs === 419 && sql("SELECT COUNT(*) FROM pages WHERE slug = 'about-us'") === '1', 'a POST without the security token is refused (419)', cs);
const as = await p.evaluate(async () => (await fetch('pages.php?action=autosave', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ page_id: 1, fields: { title: 'x' } }) })).status);
ok(as === 419, 'autosave without the token is refused (419)', as);

// ============================================================ 10. layout at every size
for (const w of [320, 390, 768, 1024, 1440, 1920]) {
  await p.setViewport({ width: w, height: 900, isMobile: w < 768, hasTouch: w < 1024 });
  for (const path of ['/admin/pages.php', '/admin/pages.php?new=1']) {
    await p.goto(BASE + path, { waitUntil: 'networkidle2' }); if (path.includes('new')) await ready();
    const g = await p.evaluate(() => {
      const vw = document.documentElement.clientWidth, over = document.documentElement.scrollWidth - vw;
      const bad = [...document.querySelectorAll('.content *')].filter(e => { if (e.closest('.tbl-wrap, .jodit-toolbar__box .jodit-ui-group, .cm-scroller, [hidden]')) return false; const r = e.getBoundingClientRect(); return r.width > 0 && (r.right > vw + 1 || r.left < -1); }).slice(0, 4).map(e => e.tagName + '.' + e.className);
      const ed = document.querySelector('.jodit-container'), main = document.querySelector('.pg-main');
      return { over, bad, ed: ed ? ed.getBoundingClientRect().width : null, main: main ? main.getBoundingClientRect().width : null, tb: ed ? document.querySelector('.jodit-toolbar__box').getBoundingClientRect().right <= vw + 1 : true };
    });
    ok(g.over <= 0 && g.bad.length === 0 && g.tb, `${w} px ${path.includes('new') ? 'editor' : 'list'}: nothing wider than the screen`, JSON.stringify(g));
    if (g.ed !== null) ok(g.ed >= g.main - 50, `${w} px editor: the text editor uses the column`, g.ed + ' / ' + g.main);
  }
  if (w === 390) {
    await p.evaluate(() => document.querySelector('.jodit-toolbar__box [data-ref="dots"] button, .jodit-toolbar__box [data-ref="dots"] .jodit-toolbar-button__button').click()); await wait(300);
    await p.evaluate(() => { const b = [...document.querySelectorAll('.jodit-popup [data-ref="ridhuMedia"] button')].pop(); if (b) b.click(); }); await wait(400);
    const dg = await p.evaluate(() => { const d = document.querySelector('.ed-dialog .ed-dialog-box'); if (!d) return null; const r = d.getBoundingClientRect(); return { l: r.left, r: r.right, vw: innerWidth }; });
    ok(dg && dg.l >= 0 && dg.r <= dg.vw, '390 px: the video dialog fits the screen', JSON.stringify(dg));
    await p.keyboard.press('Escape'); await wait(200);
  }
}
ok(errs.length === 0, 'no JavaScript errors', [...new Set(errs)].slice(0, 4).join(' | '));
} catch (e) { ok(false, 'the test ran to the end', e.stack); }
finally { await b.close(); cleanup(); }
console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
