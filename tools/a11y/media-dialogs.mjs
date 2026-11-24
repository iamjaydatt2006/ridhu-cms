/* The media insertion system end to end, in a real browser with database checks: the Insert Image dialog, the Media
 * Library picker above it, uploads, insertion at the cursor in both editor modes, editing, the other editor dialogs and
 * popups, failures, permissions and every screen width from 320 to 1920 px.
 *
 *   node media-dialogs.mjs http://127.0.0.1:8189 --user=… --pass=… --db=NAME --mysql="mysql -h127.0.0.1 -uroot" --yes
 *        [--browser=firefox] [--firefox=/usr/bin/firefox] [--chrome=…]
 *
 * SITE_ROOT=/path/to/site lets it create the test author (php) and remove uploaded files.
 * CHANGES DATA (test copies only, --yes): a copy of a story, an author without the Media permission, uploaded test
 * images and one library entry with markup in its title; all removed at the end.
 * Chrome runs every check. Firefox runs the same flows apart from those that need Chrome's network emulation (slow
 * upload) and request interception where the browser does not offer it; those are reported as skipped.
 */
import puppeteer from 'puppeteer-core';
import { existsSync, mkdtempSync, writeFileSync } from 'fs';
import { execFileSync } from 'child_process';
import { join } from 'path';
import { tmpdir } from 'os';

const args = Object.fromEntries(process.argv.slice(3).map(a => { const s = a.replace(/^--/, ''); const i = s.indexOf('='); return i < 0 ? [s, ''] : [s.slice(0, i), s.slice(i + 1)]; }));
if (!('yes' in args) || !args.db) { console.error('Test copies only: --yes --db=NAME --mysql="mysql …"'); process.exit(2); }
const BASE = (process.argv[2] || 'http://127.0.0.1:8189').replace(/\/$/, '');
const ROOT = process.env.SITE_ROOT || '';
const FIREFOX = args.browser === 'firefox';
const MYSQL = (args.mysql || 'mysql -h127.0.0.1 -uroot').split(/\s+/);
const sql = s => execFileSync(MYSQL[0], [...MYSQL.slice(1), '-N', '-B', args.db], { input: s, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'], maxBuffer: 64 << 20 }).trim();
const q = s => "'" + String(s).replace(/\\/g, '\\\\').replace(/'/g, "\\'") + "'";
let pass = 0, fail = 0, skipped = 0;
const ok = (c, m, d = '') => { if (c) { pass++; console.log('PASS ' + m); } else { fail++; console.log('FAIL ' + m + (d !== '' ? ' — ' + String(d).slice(0, 500) : '')); } };
const skip = m => { skipped++; console.log('SKIP ' + m); };
const wait = ms => new Promise(r => setTimeout(r, ms));
const T = 'mdtest' + Date.now().toString(36);

// ------------------------------------------------------------------ test data
const cols = sql(`SELECT GROUP_CONCAT(column_name ORDER BY ordinal_position) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'articles' AND column_name <> 'id'`).split(',');
const srcId = sql("SELECT id FROM articles WHERE type = 'article' ORDER BY status = 'published' DESC, id DESC LIMIT 1");
if (!srcId) { console.error('The site needs at least one story (it is copied as test data).'); process.exit(2); }
const sel = cols.map(c => c === 'slug' ? q(T) : c === 'title' ? q('Media test ' + T) : c === 'content' ? q('<p>First paragraph.</p><p>Second paragraph.</p>') : c === 'views' ? '0' : c === 'status' ? "'draft'" : '`' + c + '`').join(',');
sql(`INSERT INTO articles (${cols.map(c => '`' + c + '`').join(',')}) SELECT ${sel} FROM articles WHERE id = ${srcId}`);
const storyId = +sql(`SELECT id FROM articles WHERE slug = ${q(T)}`);
sql(`INSERT IGNORE INTO article_category (article_id, category_id) SELECT ${storyId}, category_id FROM article_category WHERE article_id = ${srcId}`);
const mediaBefore = +sql('SELECT IFNULL(MAX(id), 0) FROM media');
// the picker needs a few images: on an almost empty library (a fresh CI database) add entries for bundled images
{
  const have = +sql("SELECT COUNT(*) FROM media WHERE type = 'image' AND status = 'active' AND visibility = 'public'");
  const here = ROOT || new URL('../..', import.meta.url).pathname;
  const files = ['assets/img/og-cover.jpg', 'assets/img/favicon-512.png', 'assets/img/apple-touch-icon.png'].filter(f => existsSync(join(here, f)));
  files.slice(0, Math.max(0, 3 - have)).forEach((f, i) => {
    const [w, h] = execFileSync('php', ['-r', `$s = getimagesize('${join(here, f)}'); echo $s[0], ' ', $s[1];`], { encoding: 'utf8' }).split(' ').map(Number);
    const fmt = f.endsWith('.png') ? 'png' : 'jpg';
    sql(`INSERT INTO media (url, type, alt_text, title, original_name, filename, mime, format, width, height, size_kb, bytes) VALUES (${q(f)}, 'image', 'Bundled image ${i + 1}', 'Bundled ${i + 1}', '${T}-seed-${i}.${fmt}', ${q(f.split('/').pop())}, 'image/${fmt === 'jpg' ? 'jpeg' : 'png'}', '${fmt}', ${w}, ${h}, 10, 10000)`);
  });
}
// a library entry whose title is markup: the picker must show it as text
const xssImg = sql("SELECT url FROM media WHERE type = 'image' AND status = 'active' AND visibility = 'public' ORDER BY id LIMIT 1") || 'assets/img/og-cover.jpg';
sql(`INSERT INTO media (url, type, alt_text, title, original_name, filename, mime, format, width, height, size_kb, bytes) VALUES (${q(xssImg)}, 'image', ${q('Alt "quoted" <b>' + T + '</b>')}, ${q('<img src=x onerror="window.__xss=1">' + T)}, '${T}-xss.webp', '${T}-xss.webp', 'image/webp', 'webp', 640, 360, 10, 10000)`);
// files: a small JPEG, a noisy PNG (slow upload), a text file named .jpg, an oversized file
const dir = mkdtempSync(join(tmpdir(), 'mdtest-'));
execFileSync('php', ['-r', `
  $s = imagecreatetruecolor(800, 450); imagefill($s, 0, 0, 0x2a7a3b); imagestring($s, 5, 20, 20, '${T}', 0xffffff); imagejpeg($s, '${dir}/${T}-upload.jpg', 85);
  $s = imagecreatetruecolor(400, 300); imagefill($s, 0, 0, 0x7a2a6b); imagejpeg($s, '${dir}/${T}-second.jpg', 85);
  $im = imagecreatetruecolor(900, 700); mt_srand(7); for ($y = 0; $y < 700; $y += 2) for ($x = 0; $x < 900; $x += 2) imagefilledrectangle($im, $x, $y, $x + 1, $y + 1, mt_rand(0, 0xffffff));
  imagepng($im, '${dir}/${T}-noise.png', 0);
`]);
writeFileSync(join(dir, T + '-fake.jpg'), 'this is not an image, only text named .jpg');
const limitMb = +sql("SELECT IFNULL((SELECT setting_value FROM settings WHERE setting_key = 'media_max_upload_mb'), 10)") || 10;
{ const big = Buffer.alloc((limitMb + 1) * 1048576, 0); Buffer.from([0xff, 0xd8, 0xff, 0xe0]).copy(big); writeFileSync(join(dir, T + '-huge.jpg'), big); }
// an author: may write stories, may not use the Media Library
let author = '';
if (ROOT) {
  try {
    execFileSync('php', ['-r', `require '${ROOT}/includes/bootstrap.php'; App\\Database::execute("INSERT INTO users (name, email, username, password_hash, role, status, created_at) VALUES ('Media Test Author', '${T}@test.invalid', '${T}-author', :h, 'author', 'active', NOW())", [':h' => password_hash('Author-Pass-1!', PASSWORD_DEFAULT)]);`]);
    author = T + '-author';
  } catch (e) { console.log('(could not create the test author: ' + e.message.split('\n')[0] + ')'); }
}

let cleaned = false;
process.on('exit', () => { if (!cleaned) cleanup(); });   // whatever stops the test, its data goes
function cleanup() {
  if (cleaned) return; cleaned = true;
  for (const id of sql(`SELECT id FROM media WHERE id > ${mediaBefore} AND original_name LIKE '${T}%'`).split('\n').filter(Boolean).map(Number)) {
    const own = !/-xss\.webp$|-seed-\d\.(jpg|png)$/.test(sql(`SELECT original_name FROM media WHERE id = ${id}`));   // these point at existing files
    if (ROOT && own) for (const u of sql(`SELECT url FROM media_derivatives WHERE media_id = ${id} UNION SELECT url FROM media WHERE id = ${id} UNION SELECT COALESCE(original_url, url) FROM media WHERE id = ${id}`).split('\n').filter(Boolean)) {
      try { execFileSync('rm', ['-f', join(ROOT, u.replace(/^https?:\/\/[^/]+/, ''))]); } catch (e) { /* */ }
    }
    for (const t of ['media_derivatives', 'media_metadata', 'media_log', 'media_trash', 'media_jobs', 'media_usage', 'media_category_map']) { try { sql(`DELETE FROM ${t} WHERE media_id = ${id}`); } catch (e) { /* */ } }
    sql(`DELETE FROM media WHERE id = ${id}`);
  }
  for (const t of ['article_authors', 'article_activity_logs', 'article_category', 'article_revision_fields', 'article_revisions', 'article_events', 'article_collaborators', 'article_notifications', 'article_drafts', 'article_draft_checkpoints', 'article_presence', 'article_tag', 'article_extras', 'story_redirects']) { try { sql(`DELETE FROM ${t} WHERE article_id = ${storyId}`); } catch (e) { /* */ } }
  sql(`DELETE FROM articles WHERE id = ${storyId}`);
  try { sql(`DELETE FROM users WHERE username = '${T}-author'`); } catch (e) { /* */ }
  try { execFileSync('rm', ['-rf', dir]); } catch (e) { /* */ }
}

// ------------------------------------------------------------------ browser
const exe = FIREFOX ? (args.firefox || ['/usr/bin/firefox', '/usr/lib/firefox/firefox'].find(existsSync)) : (args.chrome || ['/usr/bin/google-chrome', '/usr/bin/google-chrome-stable', '/usr/bin/chromium'].find(existsSync));
let b;
try { b = await puppeteer.launch(FIREFOX ? { browser: 'firefox', executablePath: exe, headless: true } : { executablePath: exe, headless: 'new', args: ['--no-sandbox'] }); }
catch (e) { cleanup(); console.error('The browser did not start: ' + e.message.split('\n')[0] + (FIREFOX ? ' (a snap Firefox needs TMPDIR inside your home folder)' : '')); process.exit(2); }
console.log('browser: ' + (await b.version()));
const p = await b.newPage();
const errs = [], alerts = [];
p.on('pageerror', e => errs.push(String(e.message || e)));
p.on('console', m => { if (m.type() === 'error' && !/favicon|status of 4\d\d|status of 50\d|Failed to load resource|ERR_|NetworkError|does-not-exist|net::/.test(m.text())) errs.push(m.text()); });
p.on('dialog', d => { if (d.type() !== 'beforeunload') alerts.push(d.type() + ': ' + d.message()); d.accept().catch(() => {}); });
// request control (empty library, failing list, interrupted upload): Chrome always, Firefox when it supports it
let intercept = true, rule = null;
try {
  await p.setRequestInterception(true);
  p.on('request', r => {
    if (r.isInterceptResolutionHandled && r.isInterceptResolutionHandled()) return;
    const u = r.url();
    if (rule && rule.test(u)) { const x = rule.act; if (rule.once) rule = null; return x(r); }
    if (!u.startsWith(BASE) && !/fonts\.(googleapis|gstatic)|i\.ytimg/.test(u)) return r.respond({ status: 204, body: '' });
    r.continue();
  });
} catch (e) { intercept = false; }
const cdp = FIREFOX ? null : await p.createCDPSession();
const NAV = FIREFOX ? 'load' : 'networkidle2';   // Firefox counts the admin's background requests: it is never idle

async function login(page, user, pw) {
  await page.goto(BASE + '/admin/login.php', { waitUntil: NAV });
  await page.type('input[name=identifier]', user); await page.type('input[name=password]', pw);
  await Promise.all([page.waitForNavigation({ waitUntil: NAV }), page.click('button[type=submit]')]);
}
const TA = '#f-content';
const ready = () => p.waitForFunction(s => { const t = document.querySelector(s); return !!(t && t.ridhuReady); }, { timeout: 20000 }, TA).then(() => wait(400));
const H = () => p.evaluate(s => document.querySelector(s).ridhuGetHtml(), TA);
const mode = () => p.evaluate(s => document.querySelector(s).ridhuMode(), TA);
const setHtml = h => p.evaluate((s, h) => document.querySelector(s).ridhuSetHtml(h), TA, h);
/* the cursor at the end of the first paragraph (where the writer is about to insert) */
const caretAfterFirst = () => p.evaluate(() => {
  const ed = document.querySelector('.jodit-wysiwyg'); ed.focus();
  const first = ed.querySelector('p'); const r = document.createRange(); r.selectNodeContents(first); r.collapse(false);
  const s = getSelection(); s.removeAllRanges(); s.addRange(r);
});
const tb = ref => p.evaluate(r => { const b = document.querySelector('.jodit-toolbar__box [data-ref="' + r + '"] button') || document.querySelector('.jodit-toolbar__box [data-ref="' + r + '"]'); b.click(); return true; }, ref).then(() => wait(400));
const dlg = () => p.evaluate(() => document.querySelectorAll('.ed-dialog').length);
const D = s => p.evaluate(s => { const e = document.querySelector('.ed-dialog ' + s); return e ? (e.type === 'checkbox' ? e.checked : 'value' in e && e.tagName !== 'BUTTON' && e.tagName !== 'DIV' ? e.value : e.textContent.trim()) : null; }, s);
const set = (n, v) => p.evaluate((n, v) => { const e = document.querySelector('.ed-dialog [name="' + n + '"]'); if (e.type === 'checkbox') e.checked = v; else e.value = v; e.dispatchEvent(new Event('input', { bubbles: true })); e.dispatchEvent(new Event('change', { bubbles: true })); }, n, v);
const click = s => p.evaluate(s => { const e = document.querySelector(s); if (!e) return false; e.click(); return true; }, s);
const err = () => p.evaluate(() => (document.querySelector('.ed-dialog .ed-dialog-err') || {}).textContent || '');
const info = () => p.evaluate(() => (document.querySelector('.ed-dialog .ed-dialog-ok') || {}).textContent || '');
const prevState = () => p.evaluate(() => { const b = document.querySelector('.ed-dialog .ed-img-prev'); const i = b && b.querySelector('img'); return b ? b.getAttribute('data-state') + (i ? ':' + i.naturalWidth : '') : ''; });
const pickerOpen = () => p.evaluate(() => { const m = document.querySelector('.media-modal'); return !!m && m.classList.contains('open') && getComputedStyle(m).display !== 'none'; });
const items = () => p.evaluate(() => document.querySelectorAll('.media-modal .media-pick-item').length);
const waitItems = () => p.waitForFunction(() => { const m = document.querySelector('.media-modal'); return m && !m.querySelector('.media-modal-grid[aria-busy=true]') && (m.querySelector('.media-pick-item') || !m.querySelector('[data-mp-state]').hidden); }, { timeout: 15000 }).then(() => wait(250));
let libOpens = 0, libInert = 0;
/* open the library from the dialog; every time it must be usable (never inert: a dialog opened earlier made it so once) */
const openLib = async () => { await click('.ed-dialog [data-lib]'); await p.waitForSelector('.media-modal.open', { timeout: 10000 }); await waitItems(); libOpens++; if (await p.evaluate(() => document.querySelector('.media-modal').inert)) libInert++; };
const pickFirst = async (k = 0) => { await p.evaluate(k => document.querySelectorAll('.media-modal .media-pick-item:not([aria-label*="' + 'xss' + '"])')[k].click(), k); await wait(150); await click('.media-modal [data-mp-ok]'); await wait(500); };
const waitPreview = () => p.waitForFunction(() => { const b = document.querySelector('.ed-dialog .ed-img-prev'); return b && /ok|broken|bad/.test(b.getAttribute('data-state')); }, { timeout: 15000 }).catch(() => {});
const upload = async name => { const fi = await p.$('.ed-dialog input[type=file]'); await fi.uploadFile(join(dir, name)); };
const waitUpload = () => p.waitForFunction(() => { const u = document.querySelector('.ed-dialog .ed-up'); return u && u.hidden; }, { timeout: 30000 }).then(() => wait(300));
/* is the element painted on top at its centre? (elementFromPoint skips inert layers, so compare the stacking too) */
const topAt = s => p.evaluate(s => {
  const e = document.querySelector(s); if (!e) return 'missing';
  const r = e.getBoundingClientRect(), x = r.left + r.width / 2, y = r.top + Math.min(r.height / 2, 40);
  const layers = [...document.querySelectorAll('.ed-dialog, .media-modal.open')].map(l => ({ l, z: +getComputedStyle(l).zIndex || 0 })).sort((a, b) => b.z - a.z);
  const topLayer = layers.find(o => { const b = o.l.firstElementChild.getBoundingClientRect(); return x >= b.left && x <= b.right && y >= b.top && y <= b.bottom; });
  const hit = document.elementFromPoint(x, y);   // a disabled button is not hit-tested: its container in the same layer counts
  return topLayer && topLayer.l.contains(e) && hit && (e.contains(hit) || (hit.contains(e) && topLayer.l.contains(hit))) ? 'top' : 'covered by ' + (topLayer ? topLayer.l.className : 'nothing');
}, s);

const imgCount = h => (h.match(/<img\b/g) || []).length;

try {
await login(p, args.user || '', args.pass || '');
await p.setViewport({ width: 1280, height: 800 });
await p.goto(BASE + '/admin/article-edit.php?id=' + storyId, { waitUntil: NAV }); await ready();
const html0 = await H();

// ============================================================ 1–3. Insert Image, then the Media Library above it
await caretAfterFirst(); await tb('ridhuImage');
const a1 = await p.evaluate(() => { const o = document.querySelector('.ed-dialog'); const h = o && document.getElementById(o.getAttribute('aria-labelledby')); return o && { role: o.getAttribute('role'), modal: o.getAttribute('aria-modal'), title: h && h.textContent, focus: document.activeElement && document.activeElement.hasAttribute('data-lib'), x: !!o.querySelector('.ed-dialog-x[aria-label]') }; });
ok(a1 && a1.role === 'dialog' && a1.modal === 'true' && a1.title === 'Insert image' && a1.focus && a1.x, '1. Insert Image opens: a modal dialog titled "Insert image", a close button, focus on Media Library', JSON.stringify(a1));
ok(/No image selected/.test(await D('.ed-img-prev')) && await p.evaluate(() => document.querySelector('.ed-dialog [data-ok]').textContent.trim()) === 'Insert image', 'the empty preview says no image is selected; the button reads "Insert image"');
// details typed before an image is chosen must survive the library round trip
await set('alt', 'Typed first ' + T); await set('caption', 'Caption ' + T); await set('credit', 'Photo: Desk'); await set('title', 'Tooltip ' + T); await set('align', 'right'); await set('width', '50%');
await openLib();
const lay = await p.evaluate(() => { const m = document.querySelector('.media-modal'), d = document.querySelector('.ed-dialog'); return { zLib: +getComputedStyle(m).zIndex, zDlg: +getComputedStyle(d).zIndex, last: document.body.lastElementChild === m || [...document.body.children].indexOf(m) > [...document.body.children].indexOf(d), inert: d.inert, lock: getComputedStyle(document.documentElement).overflow === 'hidden', focus: document.activeElement && document.activeElement.matches('[data-mp-q]') }; });
ok(lay.zLib > lay.zDlg && lay.inert && lay.focus, '2–3. the Media Library opens above Insert Image (z ' + lay.zLib + ' > ' + lay.zDlg + '), the image dialog is inert, focus is in the library search', JSON.stringify(lay));
ok(await topAt('.media-modal .media-pick-item') === 'top' && await topAt('.media-modal [data-mp-cancel]') === 'top', 'the library\'s images and buttons are painted on top and receive clicks', await topAt('.media-modal .media-pick-item'));
const y0 = await p.evaluate(() => scrollY);
await p.mouse.move(8, 400); await p.mouse.wheel({ deltaY: 600 }); await wait(300);
ok(lay.lock && await p.evaluate(() => scrollY) === y0, 'the page behind does not scroll (wheel over the backdrop) while the dialogs are open', y0 + ' → ' + await p.evaluate(() => scrollY));
const card = await p.evaluate(() => { const b = document.querySelector('.media-modal .media-pick-item'); return { img: !!b.querySelector('img'), name: (b.querySelector('.mp-name') || {}).textContent || '', meta: (b.querySelector('.mp-meta') || {}).textContent || '', count: document.querySelector('[data-mp-count]').textContent }; });
ok(card.img && card.name && /\d+ × \d+/.test(card.meta) && /\d+ image/.test(card.count), 'the library shows thumbnails with names, dimensions and the number of images', JSON.stringify(card));
ok(await p.evaluate(() => window.__xss === undefined) && await p.evaluate(t => [...document.querySelectorAll('.media-modal .mp-name')].some(n => n.textContent.includes('<img src=x') && n.textContent.includes(t)), T), 'markup in a library title is shown as text, never run');

// search and format filter
await p.type('.media-modal [data-mp-q]', 'zz-no-such-image-' + T); await wait(700); await waitItems();
ok(await items() === 0 && /No image matches/.test(await p.evaluate(() => document.querySelector('[data-mp-state]').textContent)), 'search: no match is said, with a way back to all images');
await click('[data-mp-clear]'); await waitItems();
const nAll = await items();
await p.type('.media-modal [data-mp-q]', T + '-xss'); await wait(700); await waitItems();
ok(await items() === 1, 'search finds an image by its name', await items());
await p.evaluate(() => { const i = document.querySelector('[data-mp-q]'); i.value = ''; i.dispatchEvent(new Event('input', { bubbles: true })); }); await wait(700); await waitItems();
await p.select('.media-modal [data-mp-format]', 'gif'); await waitItems();
const gifN = +sql("SELECT COUNT(*) FROM media WHERE type='image' AND status='active' AND visibility='public' AND format='gif'");
ok(await items() === Math.min(gifN, 40), 'format filter: only images of that format', await items() + ' vs ' + gifN);
await p.select('.media-modal [data-mp-format]', ''); await waitItems();
ok(await items() === nAll, 'all formats again', await items());

// selection: one at a time, marked, confirmed only by the button
await p.evaluate(() => document.querySelectorAll('.media-modal .media-pick-item')[0].click()); await wait(100);
await p.evaluate(() => document.querySelectorAll('.media-modal .media-pick-item')[1].click()); await wait(100);
const s1 = await p.evaluate(() => ({ pressed: [...document.querySelectorAll('.media-modal .media-pick-item')].map(b => b.getAttribute('aria-pressed')), ok: !document.querySelector('[data-mp-ok]').disabled, sel: document.querySelector('[data-mp-sel]').textContent, open: !!document.querySelector('.media-modal.open') }));
ok(s1.pressed[0] === 'false' && s1.pressed[1] === 'true' && s1.ok && /Selected:/.test(s1.sel) && s1.open, 'selecting an image marks it (one at a time) and does not close the library', JSON.stringify(s1));
ok(await D('[name=src]') === '' && (await H()) === html0, 'nothing is chosen or inserted by selecting alone');
// Escape closes only the library; the image dialog keeps everything
await p.keyboard.press('Escape'); await wait(400);
const back1 = await p.evaluate(() => ({ lib: !!document.querySelector('.media-modal.open'), dlg: !!document.querySelector('.ed-dialog'), inert: document.querySelector('.ed-dialog').inert, focus: document.activeElement && document.activeElement.hasAttribute('data-lib') }));
ok(!back1.lib && back1.dlg && !back1.inert && back1.focus, 'Escape closes the library only; focus returns to the Media Library button', JSON.stringify(back1));
ok(await D('[name=alt]') === 'Typed first ' + T && await D('[name=caption]') === 'Caption ' + T && await D('[name=align]') === 'right' && await D('[name=width]') === '50%', 'the image dialog kept what was typed');

// ============================================================ 4–5. choose an image: back to the dialog, preview
await openLib();
const chosen = await p.evaluate(() => { const b = [...document.querySelectorAll('.media-modal .media-pick-item')].find(x => !/<img/.test(x.title)); b.click(); return b.title; });
await wait(150); await click('.media-modal [data-mp-ok]'); await wait(300); await waitPreview();
const src1 = await D('[name=src]');
ok(!(await pickerOpen()) && /^\/assets\//.test(src1), '4. "Use this image" closes the library and fills the address (a site path)', src1);
ok(/^ok:\d+/.test(await prevState()) && /\d+ × \d+ px/.test(await D('.ed-img-meta')), '5. the preview shows the chosen image with its size', await prevState() + ' ' + await D('.ed-img-meta'));
ok(await D('[name=alt]') === 'Typed first ' + T && await D('[name=credit]') === 'Photo: Desk' && await D('[name=title]') === 'Tooltip ' + T && await D('[name=width]') === '50%', 'the alternative text, caption, credit, title, position and width typed before are kept');
ok((await H()) === html0, 'the image is not inserted before "Insert image"');
// change the image again before inserting
await openLib();
await p.evaluate(c => { const b = [...document.querySelectorAll('.media-modal .media-pick-item')].find(x => x.title !== c && !/<img/.test(x.title)); b.click(); }, chosen);
await wait(150); await click('.media-modal [data-mp-ok]'); await wait(300); await waitPreview();
const src2 = await D('[name=src]');
ok(src2 && src2 !== src1 && /^ok:/.test(await prevState()), 'the image can be changed before inserting', src1 + ' → ' + src2);
await click('.ed-dialog [data-clear]'); await wait(200);
ok(await D('[name=src]') === '' && /^empty/.test(await prevState()) && await D('[name=alt]') === 'Typed first ' + T, 'Clear removes the image only; the details stay');

// ============================================================ 6–8. cancel, reopen: nothing stale
await set('caption', 'Changed ' + T);
await click('.ed-dialog-foot [data-x]'); await wait(400);
ok(await dlg() === 0 && (await H()) === html0, '7. Cancel closes the dialog; the text is unchanged');
await caretAfterFirst(); await tb('ridhuImage');
ok(await D('[name=src]') === '' && await D('[name=alt]') === '' && await D('[name=caption]') === '' && /^empty/.test(await prevState()), '8. reopening starts empty (no stale image or details)');

// ============================================================ invalid and broken addresses
await set('src', 'ftp://example.com/a.jpg'); await wait(200);
ok(/must start with https/.test(await D('.ed-img-prev')), 'an invalid address is explained in the preview');
await set('alt', 'x'); await click('.ed-dialog [data-ok]'); await wait(200);
ok(await dlg() === 1 && /must start with https/.test(await err()) && await p.evaluate(() => document.querySelector('.ed-dialog [name=src]').getAttribute('aria-invalid') === 'true'), 'an invalid address is refused, the field is marked');
await set('src', '/assets/uploads/does-not-exist-' + T + '.jpg'); await waitPreview();
ok(/^broken/.test(await prevState()) && /could not be loaded/.test(await D('.ed-img-prev')), 'a broken image address shows that it could not be loaded');
await click('.ed-dialog [data-ok]'); await wait(200);
ok(await dlg() === 1 && /could not be loaded/.test(await err()), 'a broken image is not inserted');
await set('src', ''); await set('alt', '');

// ============================================================ 9–11. upload with progress, then preview
const nUp = () => +sql(`SELECT COUNT(*) FROM media WHERE id > ${mediaBefore} AND original_name LIKE '${T}-upload%'`);
// a slow upload, so its "uploading" state can be seen: Chrome throttles the network; Firefox (no network emulation)
// holds the request for 2 s (on a fast machine the upload otherwise ends before the check, CI run 45393903803)
if (cdp) {
  await cdp.send('Network.enable');
  await cdp.send('Network.emulateNetworkConditions', { offline: false, latency: 20, downloadThroughput: 4e6, uploadThroughput: 300 * 1024 });
} else if (intercept) {
  rule = { test: u => u.includes('media-upload.php'), once: true, act: r => setTimeout(() => r.continue().catch(() => {}), 2000) };
} else skip('slow upload (this browser offers neither network emulation nor request interception)');
await upload(T + '-upload.jpg');
await wait(150);
const during = await p.evaluate(() => ({ up: !document.querySelector('.ed-dialog .ed-up').hidden, okDis: document.querySelector('.ed-dialog [data-ok]').disabled, label: document.querySelector('.ed-dialog [data-ok]').textContent.trim(), lib: document.querySelector('.ed-dialog [data-lib]').disabled, pct: document.querySelector('.ed-dialog .ed-up-pct').textContent }));
// a second file while the first is on its way: ignored (one upload at a time)
const fi2 = await p.$('.ed-dialog input[type=file]');
const fiDisabled = await p.evaluate(() => document.querySelector('.ed-dialog input[type=file]').disabled);
if (!fiDisabled) await fi2.uploadFile(join(dir, T + '-upload.jpg'));
ok(during.up && during.okDis && /Uploading/.test(during.label) && during.lib, '10. during the upload: progress, "Uploading…" on the disabled Insert button, the library locked', JSON.stringify(during));
await click('.ed-dialog [data-ok]');
ok(await dlg() === 1, 'Insert does nothing while the upload runs');
await waitUpload();
if (cdp) await cdp.send('Network.emulateNetworkConditions', { offline: false, latency: 0, downloadThroughput: -1, uploadThroughput: -1 });
await waitPreview();
const upSrc = await D('[name=src]');
ok(/^\/assets\/uploads\//.test(upSrc) && /Uploaded to the Media Library/.test(await info()) && /^ok:/.test(await prevState()), '11. after the server confirms: success message, the address and the preview', upSrc + ' | ' + await info());
ok(nUp() === 1, 'the file was stored once (no duplicate upload)', nUp());
ok(await p.evaluate(() => document.activeElement && document.activeElement.name === 'alt'), 'focus moves to the alternative text after the upload');

// ============================================================ 12–13. insert at the cursor
await set('alt', 'Uploaded "quoted" <b>' + T + '</b>'); await set('caption', 'Up caption'); await set('align', 'center'); await set('width', '75%');
await click('.ed-dialog [data-ok]'); await wait(600);
const h1 = await H();
const at = h1.indexOf('<figure'), firstP = h1.indexOf('First paragraph.'), secondP = h1.indexOf('Second paragraph.');
ok(await dlg() === 0 && at > firstP && at < secondP, '13. the image is inserted at the cursor (between the two paragraphs)', h1.slice(0, 400));
ok(h1.includes('src="' + upSrc + '"') && h1.includes('alt="Uploaded &quot;quoted&quot; &lt;b&gt;' + T + '&lt;/b&gt;"') && /style="width:75%"/.test(h1) && /<figcaption>Up caption<\/figcaption>/.test(h1) && /width="800" height="450"/.test(h1), '12. the inserted figure has the address, escaped description, width, caption and size', h1.slice(at, at + 400));
ok(await p.evaluate(() => !document.querySelector('.jodit-wysiwyg b') && !document.querySelector('.jodit-wysiwyg script')), 'markup in the description stays text');
ok(await p.evaluate(() => document.activeElement && document.activeElement.closest('.jodit-wysiwyg') !== null), 'focus returns to the editor after inserting');

// ============================================================ 14. edit the image
await p.evaluate(() => document.querySelector('.jodit-wysiwyg figure.image img').dispatchEvent(new MouseEvent('dblclick', { bubbles: true }))); await wait(500);
ok(await dlg() === 1 && await p.evaluate(() => document.getElementById(document.querySelector('.ed-dialog').getAttribute('aria-labelledby')).textContent) === 'Edit image' && await D('[name=src]') === upSrc && await D('[name=caption]') === 'Up caption' && await D('[name=width]') === '75%', '14. double-click opens "Edit image" with the image\'s details');
await set('width', 'custom'); await wait(150);
ok(await p.evaluate(() => !document.querySelector('.ed-dialog .ed-img-custom').hidden && document.activeElement.name === 'wnum'), 'a custom width asks for a number and a unit');
await set('wnum', '150'); await set('wunit', '%'); await click('.ed-dialog [data-ok]'); await wait(200);
ok(await dlg() === 1 && /custom width/.test(await err()), 'an impossible custom width is refused', await err());
await set('wnum', '40'); await set('caption', 'Edited caption'); await click('.ed-dialog [data-ok]'); await wait(500);
const h2 = await H();
ok(imgCount(h2) === 1 && /style="width:40%"/.test(h2) && h2.includes('Edited caption') && !h2.includes('Up caption'), 'Update changes that image in place (no second copy)', h2.slice(0, 500));
// legacy widths (25 %) open as a custom width and are kept
await setHtml('<p>A</p><figure class="image image_resized" style="width:25%"><img src="' + upSrc + '" alt="Old"></figure><p>B</p>'); await wait(200);
await p.evaluate(() => document.querySelector('.jodit-wysiwyg figure.image img').dispatchEvent(new MouseEvent('dblclick', { bubbles: true }))); await wait(400);
ok(await D('[name=width]') === 'custom' && await D('[name=wnum]') === '25' && await D('[name=wunit]') === '%', 'an existing 25 % image opens as a custom width of 25 %');
await click('.ed-dialog [data-ok]'); await wait(400);
ok(/style="width:25%"/.test(await H()), 'and keeps it when updated unchanged');

// ============================================================ 15–17. HTML source mode, content kept, several insertions
await setHtml('<p>First paragraph.</p><p>Second paragraph.</p>'); await wait(200);
await p.evaluate(() => [...document.querySelectorAll('.ed-tab')].find(x => /source/i.test(x.textContent)).click()); await wait(500);
ok(await mode() === 'source' && /Second paragraph/.test(await H()), '15. HTML source opens with the content');
const imgTool = await p.evaluate(() => { const b = [...document.querySelectorAll('.ed-tool')].find(x => /^Image$/.test(x.textContent.trim())); return !!b && !b.hidden; });
ok(imgTool, 'HTML source has an Image tool');
// cursor after "First paragraph.</p>"
await p.evaluate(() => { const v = document.querySelector('.ed-source .cm-content'); v.focus(); });
await p.evaluate(() => { const t = document.querySelector('#f-content'); const s = t.ridhuGetHtml(); const i = s.indexOf('</p>') + 4; const cm = document.querySelector('.ed-source .cm-editor'); const view = cm && cm.cmView ? cm.cmView.view : null; if (view) view.dispatch({ selection: { anchor: i } }); window.__pos = i; });
const havePos = await p.evaluate(() => { const cm = document.querySelector('.ed-source .cm-editor'); return !!(cm && cm.cmView); });
if (!havePos) { // CodeMirror's view is not exposed: put the cursor with the keyboard (Ctrl+Home, End)
  await p.click('.ed-source .cm-content'); await p.keyboard.down('Control'); await p.keyboard.press('Home'); await p.keyboard.up('Control'); await p.keyboard.press('End');
}
await p.evaluate(() => [...document.querySelectorAll('.ed-tool')].find(x => /^Image$/.test(x.textContent.trim())).click()); await wait(400);
ok(await dlg() === 1 && await mode() === 'source', 'the Image tool opens the image dialog in HTML source');
await openLib(); await pickFirst(0); await waitPreview();
await set('alt', 'Source image ' + T); await click('.ed-dialog [data-ok]'); await wait(500);
const hs = await H();
ok(await mode() === 'source' && hs.includes('alt="Source image ' + T + '"') && hs.indexOf('Source image') > hs.indexOf('First paragraph') && hs.indexOf('Source image') < hs.indexOf('Second paragraph'), '16. the image is inserted at the cursor in HTML source; the rest of the text is kept', hs.slice(0, 400));
await p.evaluate(() => [...document.querySelectorAll('.ed-tool')].find(x => /^Video$/.test(x.textContent.trim())).click()); await wait(400);
ok(await dlg() === 1 && await mode() === 'source', 'HTML source: the Video tool opens the video dialog');
await set('code', 'https://vimeo.com/76979871'); await click('.ed-dialog [data-ok]'); await wait(400);
ok(await mode() === 'source' && /<figure class="media"><oembed url="https:\/\/vimeo\.com\/76979871"><\/oembed><\/figure>/.test(await H()) && /Second paragraph/.test(await H()), 'HTML source: the video is inserted at the cursor, as the stored embed markup');
await p.evaluate(() => [...document.querySelectorAll('.ed-tab')].find(x => /visual/i.test(x.textContent)).click()); await wait(600);
const hv = await H();
ok(await mode() === 'visual' && hv.includes('Source image ' + T) && /First paragraph/.test(hv) && /Second paragraph/.test(hv) && /vimeo\.com\/76979871/.test(hv), 'back in the visual editor: the image, the video and the text are there');
// three in a row
await setHtml('<p>Start</p>'); await wait(200);
for (let i = 1; i <= 3; i++) {
  await p.evaluate(() => { const ed = document.querySelector('.jodit-wysiwyg'); ed.focus(); const last = [...ed.children].pop(); const r = document.createRange(); r.selectNodeContents(last); r.collapse(false); getSelection().removeAllRanges(); getSelection().addRange(r); });
  await tb('ridhuImage'); await openLib(); await pickFirst(i % 2); await waitPreview();
  await set('alt', 'Series ' + i); await click('.ed-dialog [data-ok]'); await wait(500);
}
const h3 = await H();
ok(imgCount(h3) === 3 && h3.indexOf('Series 1') < h3.indexOf('Series 2') && h3.indexOf('Series 2') < h3.indexOf('Series 3'), '17. three insertions in a row: three images, in order', h3.slice(0, 600));

// ============================================================ 18. close button and Escape
await tb('ridhuImage'); await click('.ed-dialog .ed-dialog-x'); await wait(300);
ok(await dlg() === 0, '18. the close button closes the dialog');
await tb('ridhuImage'); await p.keyboard.press('Escape'); await wait(300);
ok(await dlg() === 0 && (await H()) === h3, 'Escape closes it; nothing changes');

// ============================================================ 19. keyboard only
await tb('ridhuImage');
await p.keyboard.press('Enter'); await p.waitForSelector('.media-modal.open'); await waitItems();      // focus starts on Media Library
let k = 0; while (k++ < 8 && !(await p.evaluate(() => document.activeElement && document.activeElement.classList.contains('media-pick-item')))) await p.keyboard.press('Tab');
await p.keyboard.press('ArrowRight');
const kbFocus = await p.evaluate(() => [...document.querySelectorAll('.media-modal .media-pick-item')].indexOf(document.activeElement));
const kbWhere = await p.evaluate(() => { const a = document.activeElement; return (a ? a.tagName + '.' + a.className : 'none') + ' picker=' + !!document.querySelector('.media-modal.open') + ' dialogs=' + document.querySelectorAll('.ed-dialog').length; });
await p.keyboard.press('Space'); await wait(150);
k = 0; while (k++ < 60 && !(await p.evaluate(() => document.activeElement && document.activeElement.matches('[data-mp-ok]')))) await p.keyboard.press('Tab');
await p.keyboard.press('Enter'); await wait(400); await waitPreview();
ok(kbFocus === 1 && await D('[name=src]') !== '' && !(await pickerOpen()), '19. keyboard only: Tab to the images, arrows move, Space selects, Enter on "Use this image"', 'focus ' + kbFocus + ' ' + kbWhere);
// Tab never leaves the dialog
let inside = true;
for (let i = 0; i < 40; i++) { await p.keyboard.press('Tab'); if (!(await p.evaluate(() => !!document.activeElement && !!document.activeElement.closest('.ed-dialog')))) { inside = false; break; } }
await p.keyboard.down('Shift');
for (let i = 0; i < 40 && inside; i++) { await p.keyboard.press('Tab'); if (!(await p.evaluate(() => !!document.activeElement && !!document.activeElement.closest('.ed-dialog')))) inside = false; }
await p.keyboard.up('Shift');
ok(inside, 'Tab and Shift+Tab cycle inside the dialog (focus never reaches the page behind or the browser)');
await p.evaluate(() => document.querySelector('.ed-dialog [name=alt]').focus()); await p.keyboard.type('Keyboard ' + T); await p.keyboard.press('Enter'); await wait(500);
ok(await dlg() === 0 && (await H()).includes('Keyboard ' + T), 'Enter in a field inserts the image');

// ============================================================ rapid clicks and nested dialogs
await p.evaluate(() => { const b = document.querySelector('.jodit-toolbar__box [data-ref="ridhuImage"] button'); b.click(); b.click(); b.click(); }); await wait(500);
ok(await dlg() === 1, 'three quick clicks on Image open one dialog');
await p.evaluate(() => { const b = document.querySelector('.ed-dialog [data-lib]'); b.click(); b.click(); }); await p.waitForSelector('.media-modal.open'); await waitItems();
ok(await p.evaluate(() => document.querySelectorAll('.media-modal').length) === 1, 'two quick clicks on Media Library open one library');
await click('.media-modal [data-mp-cancel]'); await wait(300);
ok(!(await pickerOpen()) && await dlg() === 1 && !(await p.evaluate(() => document.querySelector('.ed-dialog').inert)), 'Cancel in the library returns to a working image dialog');
await click('.ed-dialog-foot [data-x]'); await wait(300);

// ============================================================ library failures (request control)
if (intercept) {
  await tb('ridhuImage');
  rule = { test: u => u.includes('media-list.php'), once: true, act: r => r.respond({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true, items: [], total: 0, page: 1, per: 40, pages: 1, more: false }) }) };
  await openLib();
  ok(/no images yet/i.test(await p.evaluate(() => document.querySelector('[data-mp-state]').textContent)) && await p.evaluate(() => document.querySelector('[data-mp-ok]').disabled), 'an empty library says so; nothing can be confirmed');
  await click('.media-modal [data-mp-cancel]'); await wait(300);
  rule = { test: u => u.includes('media-list.php'), once: true, act: r => r.respond({ status: 500, contentType: 'application/json', body: JSON.stringify({ ok: false, error: { message: 'The Media Library could not be read. Try again in a moment.' } }) }) };
  await openLib();
  ok(/could not be read/.test(await p.evaluate(() => document.querySelector('[data-mp-state]').textContent)) && await p.evaluate(() => document.querySelector('[data-mp-state]').getAttribute('role') === 'alert'), 'a failed request is reported (role=alert) with Try again');
  await click('[data-mp-retry]'); await waitItems();
  ok(await items() > 0, 'Try again loads the library');
  await click('.media-modal [data-mp-cancel]'); await wait(300);
  rule = { test: u => u.includes('media-list.php'), once: true, act: r => r.abort('internetdisconnected') };
  await openLib();
  ok(/connection failed/.test(await p.evaluate(() => document.querySelector('[data-mp-state]').textContent)), 'a lost connection is reported');
  await click('.media-modal [data-mp-cancel]'); await wait(300);
  // an interrupted upload
  rule = { test: u => u.includes('media-upload.php'), once: true, act: r => r.abort('connectionreset') };
  await upload(T + '-second.jpg'); await waitUpload();
  ok(/connection was lost/.test(await err()) && await D('[name=src]') === '' && /^empty/.test(await prevState()), 'an interrupted upload is reported; nothing is chosen', await err());
  await click('.ed-dialog-foot [data-x]'); await wait(300);
} else { skip('empty library, failed list, lost connection, interrupted upload (this browser offers no request interception)'); }

// ============================================================ failed uploads (server and browser checks)
await tb('ridhuImage');
await upload(T + '-fake.jpg'); await wait(300);
const fakeErr = await err();
if (!fakeErr) await waitUpload();
ok(/not accepted|not an image|could not be read|invalid|type/i.test(await err()) && +sql(`SELECT COUNT(*) FROM media WHERE id > ${mediaBefore} AND original_name LIKE '${T}-fake%'`) === 0, 'a text file named .jpg is refused; nothing is stored', await err());
await upload(T + '-huge.jpg'); await wait(300);
ok(/limit is/.test(await err()) && await p.evaluate(() => document.querySelector('.ed-dialog .ed-up').hidden), 'a file over the size limit is refused before uploading', await err());
// the server refuses it too (the browser check bypassed)
const srv = await p.evaluate(async (mb) => {
  const csrf = (window.RIDHU_EDITOR && RIDHU_EDITOR.csrf) || (document.querySelector('meta[name="admin-csrf"]') || {}).content;
  const fd = new FormData(); const big = new Uint8Array((mb + 1) * 1048576); big.set([0xff, 0xd8, 0xff, 0xe0]); fd.append('file', new Blob([big], { type: 'image/jpeg' }), 'huge.jpg');
  const r = await fetch('media-upload.php', { method: 'POST', headers: { 'X-CSRF': csrf }, body: fd }); let j = null; try { j = await r.json(); } catch (e) { /* */ }
  const r2 = await fetch('media-upload.php', { method: 'POST', body: new FormData() });
  return { code: r.status, msg: j && j.error && j.error.message, noCsrf: r2.status };
}, limitMb);
ok(srv.code >= 400 && srv.noCsrf === 419, 'the server refuses an oversized file (' + srv.code + ') and any upload without the security token (419)', JSON.stringify(srv));
await click('.ed-dialog-foot [data-x]'); await wait(300);

// ============================================================ the other editor dialogs and popups
await setHtml('<p>Dialogs</p>'); await caretAfterFirst();
await tb('ridhuMedia');
ok(await dlg() === 1 && await p.evaluate(() => !!document.querySelector('.ed-dialog .ed-dialog-x') && document.activeElement && document.activeElement.name === 'code'), 'video dialog: same shell (title, close button), focus on the link field');
await set('code', 'https://www.youtube.com/watch?v=aqz-KE-bpKQ'); await wait(200);
ok(/Recognised: YouTube/.test(await D('.ed-med-found')), 'video dialog recognises the link');
await click('.ed-dialog [data-ok]'); await wait(500);
ok(/<oembed url="https:\/\/www\.youtube\.com\/watch\?v=aqz-KE-bpKQ">/.test(await H()), 'video inserted');
await tb('ridhuGallery');
await openLib();
ok(await p.evaluate(() => /choose photos/i.test(document.querySelector('.media-modal-h').textContent)), 'gallery: the library allows several photos');
await p.evaluate(() => { const it = [...document.querySelectorAll('.media-modal .media-pick-item')].filter(x => !/<img/.test(x.title)); it[0].click(); it[1].click(); }); await wait(150);
ok(/Add 2 images/.test(await p.evaluate(() => document.querySelector('[data-mp-ok]').textContent)), 'two selected: "Add 2 images"');
await click('.media-modal [data-mp-ok]'); await wait(400);
ok(await p.evaluate(() => document.querySelectorAll('.ed-dialog .ed-gal-item').length) === 2 && await topAt('.ed-dialog [data-ok]') === 'top', 'both photos are added to the gallery dialog, which works again');
await click('.ed-dialog-foot [data-x]'); await wait(300);
// Jodit's own popups (link, table, special characters): open, inside the screen, close
for (const [ref, selp] of [['link', '.jodit-popup'], ['table', '.jodit-popup'], ['symbols', '.jodit-dialog__panel, .jodit-popup']]) {
  await caretAfterFirst(); await tb(ref); await wait(300);
  const r = await p.evaluate(s => { const e = [...document.querySelectorAll(s)].find(x => x.getBoundingClientRect().width > 0); if (!e) return null; const b = e.getBoundingClientRect(); return { in: b.left >= -1 && b.top >= -1 && b.right <= innerWidth + 1 && b.bottom <= innerHeight + 1, rect: [b.left, b.top, b.right, b.bottom].map(Math.round) }; }, selp);
  ok(r && r.in, ref + ': the editor\'s popup opens inside the screen', JSON.stringify(r));
  await p.keyboard.press('Escape'); await wait(300);
  await p.evaluate(() => { const c = document.querySelector('.jodit-dialog__header-close, .jodit-dialog [data-ref=close]'); if (c && c.getBoundingClientRect().width) c.click(); document.body.click(); }); await wait(200);
}
ok(await p.evaluate(() => ![...document.querySelectorAll('.jodit-popup, .jodit-dialog')].some(x => x.getBoundingClientRect().width > 0 && getComputedStyle(x).visibility !== 'hidden')), 'the popups close');

// ============================================================ 20. every screen size
const widths = [[320, 568], [360, 740], [375, 667], [390, 844], [414, 896], [480, 800], [768, 1024], [1024, 768], [1280, 800], [1366, 768], [1440, 900], [1920, 1080]];
for (const [w, h] of widths) {
  await p.setViewport({ width: w, height: h, isMobile: w < 768, hasTouch: w < 1024 }); await wait(300);
  await p.evaluate(() => window.scrollTo(0, 0));
  await p.evaluate(() => document.querySelector('#f-content').ridhuSetHtml('<p>Width test</p>')); await caretAfterFirst();
  await p.evaluate(() => { const b = document.querySelector('.jodit-toolbar__box [data-ref="ridhuImage"] button'); b.click(); }); await wait(400);
  const L = await p.evaluate(() => {
    const box = document.querySelector('.ed-dialog-box'), r = box.getBoundingClientRect(), body = box.querySelector('.ed-dialog-body');
    const vis = s => { const e = box.querySelector(s); if (!e) return false; const b = e.getBoundingClientRect(); return b.width > 0 && b.left >= r.left - 1 && b.right <= r.right + 1 && b.top >= 0 && b.bottom <= innerHeight + 1; };
    const over = [...box.querySelectorAll('input, select, button, label, .ed-img-prev, fieldset')].filter(e => { const b = e.getBoundingClientRect(); return b.width > 0 && (b.right > r.right + 1 || b.left < r.left - 1); }).map(e => e.name || e.className || e.tagName);
    return { inside: r.left >= 0 && r.top >= 0 && r.right <= innerWidth && r.bottom <= innerHeight, margin: Math.round(r.left), w: Math.round(r.width), page: document.documentElement.scrollWidth <= innerWidth, bodyScroll: body.scrollWidth <= body.clientWidth + 1,
      x: vis('.ed-dialog-x'), okb: vis('[data-ok]'), cancel: vis('.ed-dialog-foot [data-x]'), over, cols: getComputedStyle(box.querySelector('.ed-img')).gridTemplateColumns.split(' ').length,
      tall: body.scrollHeight > body.clientHeight ? (getComputedStyle(body).overflowY === 'auto') : true };
  });
  ok(L.inside && L.page && L.bodyScroll && L.x && L.okb && L.cancel && L.over.length === 0 && L.tall && (w >= 768 ? L.cols === 2 : L.cols === 1) && (w > 600 || L.margin >= 7), `20. ${w}×${h}: the image dialog fits (${L.w} px, ${L.cols} column${L.cols > 1 ? 's' : ''}), header and buttons visible, no sideways scrolling`, JSON.stringify(L));
  await click('.ed-dialog [data-lib]'); await p.waitForSelector('.media-modal.open'); await waitItems();
  const M = await p.evaluate(() => {
    const box = document.querySelector('.media-modal-box'), r = box.getBoundingClientRect(), g = box.querySelector('.media-modal-grid');
    const vis = s => { const e = box.querySelector(s); const b = e.getBoundingClientRect(); return b.width > 0 && b.left >= r.left - 1 && b.right <= r.right + 1 && b.bottom <= innerHeight + 1; };
    const it = g.querySelector('.media-pick-item'), ib = it.getBoundingClientRect();
    return { inside: r.left >= 0 && r.top >= 0 && r.right <= innerWidth && r.bottom <= innerHeight, page: document.documentElement.scrollWidth <= innerWidth, gridFits: g.scrollWidth <= g.clientWidth + 1,
      okb: vis('[data-mp-ok]'), x: vis('.media-modal-x'), q: vis('[data-mp-q]'), item: ib.width >= 100 && ib.right <= r.right + 1, cols: getComputedStyle(g).gridTemplateColumns.split(' ').length };
  });
  ok(M.inside && M.page && M.gridFits && M.okb && M.x && M.q && M.item && await topAt('.media-modal [data-mp-ok]') === 'top', `${w}×${h}: the Media Library fits above the dialog (${M.cols} columns), search and buttons visible`, JSON.stringify(M));
  await click('.media-modal [data-mp-cancel]'); await wait(200);
  await click('.ed-dialog-foot [data-x]'); await wait(300);
  if (w === 320 || w === 768 || w === 1440) {
    // the video dialog at this size (opened through the component; on phones the button may be in the "…" menu)
    await p.evaluate(() => { const b = document.querySelector('.jodit-toolbar__box [data-ref="ridhuMedia"] button'); if (b && b.getBoundingClientRect().width) b.click(); });
    await wait(400);
    if (await dlg() === 1) {
      const V = await p.evaluate(() => { const box = document.querySelector('.ed-dialog-box'), r = box.getBoundingClientRect(); return r.left >= 0 && r.right <= innerWidth && r.bottom <= innerHeight && document.documentElement.scrollWidth <= innerWidth && box.querySelector('[data-ok]').getBoundingClientRect().bottom <= innerHeight; });
      ok(V, `${w}: the video dialog fits`);
      await p.keyboard.press('Escape'); await wait(300);
    }
  }
}
await p.setViewport({ width: 1280, height: 800 });

// ============================================================ no access without the Media permission
if (author) {
  const ctx2 = await b.createBrowserContext();
  const p2 = await ctx2.newPage();
  await login(p2, author, 'Author-Pass-1!');
  const acc = await p2.evaluate(async () => {
    const l = await fetch('media-list.php'); const csrf = (document.querySelector('meta[name="admin-csrf"]') || {}).content || '';
    const fd = new FormData(); fd.append('file', new Blob(['x'], { type: 'image/jpeg' }), 'a.jpg');
    const u = await fetch('media-upload.php', { method: 'POST', headers: { 'X-CSRF': csrf }, body: fd });
    return { list: l.status, upload: u.status };
  });
  ok(acc.list === 403 && acc.upload === 403, 'an author without the Media permission cannot list (403) or upload (403)', JSON.stringify(acc));
  await p2.goto(BASE + '/admin/article-edit.php', { waitUntil: NAV });   // a new story of their own
  const canOpen = await p2.evaluate(() => !!document.querySelector('textarea[data-richtext]'));
  if (canOpen) {
    await p2.waitForFunction(() => { const t = document.querySelector('textarea[data-richtext]'); return t && t.ridhuReady; }, { timeout: 20000 }).catch(() => {});
    await p2.evaluate(() => { const b = document.querySelector('.jodit-toolbar__box [data-ref="ridhuImage"] button'); b && b.click(); }); await wait(400);
    await p2.evaluate(() => { const b = document.querySelector('.ed-dialog [data-lib]'); b && b.click(); });
    await p2.waitForFunction(() => { const s = document.querySelector('[data-mp-state]'); return s && !s.hidden && !/Loading/.test(s.textContent); }, { timeout: 10000 }).catch(() => {});
    ok(/do not have access/.test(await p2.evaluate(() => (document.querySelector('[data-mp-state]') || {}).textContent || '')), 'the author sees why the library is not available', await p2.evaluate(() => (document.querySelector('[data-mp-state]') || {}).textContent || ''));
  } else skip('the author cannot open this story (access is decided by the story, not this test)');
  await ctx2.close();
  const anon = await fetch(BASE + '/admin/media-list.php', { redirect: 'manual' });
  ok(anon.status === 302 || anon.status === 401 || anon.status === 403, 'signed out: the list is refused (' + anon.status + ')');
} else skip('permissions (SITE_ROOT is needed to create the test author)');

ok(libOpens > 5 && libInert === 0, 'the Media Library was usable (not inert) every time it opened (' + libOpens + ' times)', libInert + ' inert');
ok(errs.length === 0, 'no JavaScript errors', errs.join(' | '));
ok(alerts.length === 0, 'no alert / confirm / prompt', alerts.join(' | '));
} catch (e) {
  fail++; console.log('FAIL the test stopped: ' + (e && e.stack || e));
} finally {
  await b.close().catch(() => {});
  cleanup();
}
console.log(`\n${pass} passed, ${fail} failed${skipped ? ', ' + skipped + ' skipped' : ''}`);
process.exit(fail ? 1 : 0);
