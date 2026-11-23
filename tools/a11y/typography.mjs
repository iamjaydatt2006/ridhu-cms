/* Typography system for rich content (assets/css/typography.css, App\Html, the editor), on real rendered stories
 * in real Chrome, at 13 widths.
 *
 *   SITE_ROOT=/path/to/site node typography.mjs http://127.0.0.1:8189 --user=… --pass=… --db=NAME --mysql="mysql -h127.0.0.1 -uroot" --yes [--widths=320,…] [--existing=all|N] [--keep]
 *
 * CHANGES DATA (test copies only, --yes): stores tools/fixtures/typography.html (as the editor would, through
 * App\Html::forStorage) as one published story and one draft, makes a Media Library gallery of four test photos for
 * its [gallery id=…] line, writes test media files (a poster, WebM / MP4 clips and captions with ffmpeg when it is
 * installed), and removes all of it at the end.
 *
 * Checks:
 *  - at 320, 360, 375, 390, 414, 480, 600, 768, 1024, 1280, 1440, 1920 and 2560 px, on the published story: nothing
 *    in the text is wider than the text column or leaves it (tables and code blocks scroll inside their own boxes),
 *    the column itself fits the screen and keeps a readable measure, text size and heading scale; tables fill the
 *    width and keep readable columns; code keeps its whitespace; images keep their proportions, are never upscaled,
 *    side images float beside the text on wide screens and stack on phones, headings and blocks clear the floats,
 *    captions stay as wide as their image; galleries have the expected columns at each width, equal photos, no
 *    distortion; videos and frames fit and keep their aspect ratio, maps have a usable height; list markers follow
 *    the editor's choice (letters, roman numerals, nested levels) and stay inside the column; empty paragraphs and
 *    doubled rules take no space; no layout shift while loading; no JavaScript or CSP errors;
 *  - images: width and height on every image, lazy loading below the top, srcset, a broken image keeps its box and
 *    shows its description; native video plays (when ffmpeg made the clips);
 *  - the lightbox (1280 and 390 px): opens from a gallery photo, previous / next with buttons, keys and swipes,
 *    Home / End, caption and "n of N", Escape or a click beside the photo closes it and the focus returns;
 *  - security: event handlers, javascript: links, untrusted frames and plugin objects in the fixture never reach the
 *    page; every frame is sandboxed and titled;
 *  - the draft preview shows exactly the same story HTML as the published page;
 *  - the editor: the stored story opens in the visual editor without losing markup, the text there has the
 *    site's typography (same fonts, sizes, spacing, borders, gallery columns as the published page), and Update
 *    without changes stores exactly the same HTML;
 *  - existing content: every published story (or --existing=N of them) at 390 and 1440 px has nothing outside its
 *    text column and no JavaScript errors.
 */
import puppeteer from 'puppeteer-core';
import { existsSync, readFileSync, mkdirSync, writeFileSync } from 'fs';
import { execFileSync } from 'child_process';
import { join } from 'path';

const args = Object.fromEntries(process.argv.slice(3).map(a => { const s = a.replace(/^--/, ''); const i = s.indexOf('='); return i < 0 ? [s, ''] : [s.slice(0, i), s.slice(i + 1)]; }));
if (!('yes' in args) || !args.db || !process.env.SITE_ROOT) { console.error('Test copies only: SITE_ROOT=… --yes --db=NAME --mysql="mysql …"'); process.exit(2); }
const BASE = (process.argv[2] || 'http://127.0.0.1:8189').replace(/\/$/, '');
const ROOT = process.env.SITE_ROOT;
const MYSQL = (args.mysql || 'mysql -h127.0.0.1 -uroot').split(/\s+/);
const sql = qy => execFileSync(MYSQL[0], [...MYSQL.slice(1), '-N', '-B', args.db], { input: qy, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'], maxBuffer: 64 << 20 }).trim();
const q = s => "'" + String(s).replace(/\\/g, '\\\\').replace(/'/g, "\\'") + "'";
const b64 = qy => sql(qy).replace(/\\n|\s/g, '');
const chrome = args.chrome || ['/usr/bin/google-chrome', '/usr/bin/google-chrome-stable', '/usr/bin/chromium'].find(existsSync);
const WIDTHS = (args.widths || '320,360,375,390,414,480,600,768,1024,1280,1440,1920,2560').split(',').map(Number);
let pass = 0, fail = 0, notes = [];
const ok = (c, m, d = '') => { if (c) { pass++; console.log('PASS ' + m); } else { fail++; console.log('FAIL ' + m + (d !== '' ? ' — ' + String(d).slice(0, 500) : '')); } };
const wait = ms => new Promise(r => setTimeout(r, ms));
const here = new URL('.', import.meta.url).pathname;
const STAMP = Date.now().toString(36);

// ------------------------------------------------------------------ test data
const MEDIA_DIR = join(ROOT, 'assets/uploads/typography-test');
mkdirSync(MEDIA_DIR, { recursive: true });
execFileSync('php', ['-r', `$i = imagecreatetruecolor(640, 360); imagefill($i, 0, 0, 0x334466); imagestring($i, 5, 20, 20, 'poster', 0xffffff); imagejpeg($i, '${MEDIA_DIR}/poster.jpg', 80);`]);
writeFileSync(join(MEDIA_DIR, 'captions.vtt'), 'WEBVTT\n\n00:00.000 --> 00:02.000\nTest caption\n');
let haveVideo = false;
try {
  const ff = ['-hide_banner', '-loglevel', 'error', '-y', '-f', 'lavfi', '-i', 'testsrc=size=640x360:rate=15:duration=2'];
  execFileSync('ffmpeg', [...ff, '-pix_fmt', 'yuv420p', '-c:v', 'libx264', join(MEDIA_DIR, 'clip.mp4')], { stdio: 'ignore' });
  execFileSync('ffmpeg', [...ff, '-c:v', 'libvpx', '-b:v', '200k', join(MEDIA_DIR, 'clip.webm')], { stdio: 'ignore' });
  execFileSync('ffmpeg', ['-hide_banner', '-loglevel', 'error', '-y', '-f', 'lavfi', '-i', 'sine=frequency=440:duration=1', '-c:a', 'libvorbis', join(MEDIA_DIR, 'tone.ogg')], { stdio: 'ignore' });
  haveVideo = existsSync(join(MEDIA_DIR, 'clip.webm')) || existsSync(join(MEDIA_DIR, 'clip.mp4'));
} catch (e) { notes.push('ffmpeg is not available: video playback not tested (layout still is)'); }

const PHOTOS = ['ad-sidebar-v1.jpg', 'bharatvistaar-ad-box-1-v4.jpg', 'ad-footer-v1.jpg', 'bharatvistaar-ad-box-2-v4.jpg'];
const mediaIds = PHOTOS.map((p, i) => {
  const dim = execFileSync('php', ['-r', `echo implode(' ', array_slice(getimagesize('${ROOT}/assets/uploads/ads/${p}'), 0, 2));`], { encoding: 'utf8' }).split(' ');
  sql(`INSERT INTO media (url, type, alt_text, caption, credit, width, height, original_name, status, visibility, created_at) VALUES ('assets/uploads/ads/${p}', 'image', 'Library photo ${i + 1}', 'Library caption ${i + 1}', ${i % 2 ? "'Photo: Library'" : 'NULL'}, ${+dim[0]}, ${+dim[1]}, 'typotest-${STAMP}-${i}.jpg', 'active', 'public', NOW())`);
  return +sql(`SELECT id FROM media WHERE original_name = 'typotest-${STAMP}-${i}.jpg'`);
});
sql(`INSERT INTO media_galleries (title, slug, status, layout, created_at) VALUES ('Typography test gallery', 'typotest-${STAMP}', 'public', 'grid', NOW())`);
const galleryId = +sql(`SELECT id FROM media_galleries WHERE slug = 'typotest-${STAMP}'`);
mediaIds.forEach((m, i) => sql(`INSERT INTO media_gallery_items (gallery_id, media_id, position) VALUES (${galleryId}, ${m}, ${i})`));

const fixture = readFileSync(join(here, '../fixtures/typography.html'), 'utf8').replace('TYPO_GALLERY', String(galleryId))
  + '<p onclick="window.__xss=1">Handler <a href="javascript:window.__xss=2">link</a></p><iframe src="https://evil.example/frame"></iframe><img src="/x.png" onerror="window.__xss=3" alt="x">';
const fixFile = join(MEDIA_DIR, 'fixture.html');
writeFileSync(fixFile, fixture);
const stored = execFileSync('php', ['-r', `require '${ROOT}/includes/bootstrap.php'; echo App\\Html::forStorage(file_get_contents('${fixFile}'));`], { encoding: 'utf8' });
const cols = sql(`SELECT GROUP_CONCAT(column_name ORDER BY ordinal_position) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'articles' AND column_name <> 'id'`).split(',');
const srcId = sql("SELECT id FROM articles WHERE type = 'article' ORDER BY status = 'published' DESC, id DESC LIMIT 1");
const storedB64 = Buffer.from(stored, 'utf8').toString('base64');
function makeStory(slug, status) {
  const sel = cols.map(c => c === 'slug' ? q(slug) : c === 'title' ? q('Typography test ' + slug) : c === 'type' ? "'article'" : c === 'content' ? `FROM_BASE64('${storedB64}')` : c === 'status' ? q(status)
    : c === 'published_at' ? 'IFNULL(published_at, NOW())' : c === 'views' ? '0' : '`' + c + '`').join(',');
  sql(`INSERT INTO articles (${cols.map(c => '`' + c + '`').join(',')}) SELECT ${sel} FROM articles WHERE id = ${srcId}`);
  const id = +sql(`SELECT id FROM articles WHERE slug = ${q(slug)}`);
  sql(`INSERT IGNORE INTO article_category (article_id, category_id) SELECT ${id}, category_id FROM article_category WHERE article_id = ${srcId}`);
  return id;
}
const pubSlug = 'typography-test-' + STAMP, draftSlug = 'typography-draft-' + STAMP;
const pubId = makeStory(pubSlug, 'published'), draftId = makeStory(draftSlug, 'draft');
try { execFileSync('php', ['-r', `require '${ROOT}/includes/bootstrap.php'; foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $f) { @unlink($f); }`]); } catch (e) { /* */ }

function cleanup() {
  for (const id of [pubId, draftId]) {
    for (const t of ['article_authors', 'article_activity_logs', 'article_category', 'article_revision_fields', 'article_revisions', 'article_events', 'article_collaborators', 'article_notifications', 'article_drafts', 'article_draft_checkpoints', 'article_presence', 'article_tag', 'article_extras', 'story_redirects']) { try { sql(`DELETE FROM ${t} WHERE article_id = ${id}`); } catch (e) { /* */ } }
    sql(`DELETE FROM articles WHERE id = ${id}`);
  }
  sql(`DELETE FROM media_gallery_items WHERE gallery_id = ${galleryId}`);
  sql(`DELETE FROM media_galleries WHERE id = ${galleryId}`);
  for (const m of mediaIds) { for (const t of ['media_usage', 'media_derivatives', 'media_jobs', 'media_log']) { try { sql(`DELETE FROM ${t} WHERE media_id = ${m}`); } catch (e) { /* */ } } sql(`DELETE FROM media WHERE id = ${m}`); }
  try { execFileSync('rm', ['-rf', MEDIA_DIR]); } catch (e) { /* */ }
}

// ------------------------------------------------------------------ browser
// --browser=firefox runs the same checks in Firefox (WebDriver BiDi; layout shift is not measured there)
const FIREFOX = args.browser === 'firefox';
let b;
try {
b = FIREFOX ? await puppeteer.launch({ browser: 'firefox', executablePath: args.firefox || '/usr/bin/firefox', headless: true })
  : await puppeteer.launch({ executablePath: chrome, headless: 'new', args: ['--no-sandbox', '--autoplay-policy=no-user-gesture-required'] });
} catch (e) { cleanup(); console.error('The browser did not start: ' + e.message); process.exit(2); }
const p = await b.newPage();
let errs = [];
const IGNORE = /favicon|does-not-exist\.jpg|\/x\.png|evil\.example|status of 404|ERR_BLOCKED_BY_CLIENT|youtube|vimeo|google\.com\/maps|doubleclick|googlesyndication|ERR_NAME_NOT_RESOLVED|ERR_CONNECTION|ERR_INTERNET|net::ERR_ABORTED|ERR_TUNNEL|ERR_PROXY/i;
p.on('pageerror', e => errs.push(e.message));
p.on('console', m => { if (m.type() === 'error' && !IGNORE.test(m.text() + ' ' + (m.location() || {}).url)) errs.push(m.text()); });
p.on('dialog', d => d.accept());
// third-party embeds are not loaded in the test (the page must work and lay out without them)
await p.setRequestInterception(true);
p.on('request', r => { const u = r.url(); if (!u.startsWith(BASE) && !/fonts\.(googleapis|gstatic)\.com/.test(u)) return r.respond({ status: 204, body: '' }); r.continue(); });
await p.evaluateOnNewDocument(() => {
  window.__cls = 0;
  try { new PerformanceObserver(l => { for (const e of l.getEntries()) if (!e.hadRecentInput) window.__cls += e.value; }).observe({ type: 'layout-shift', buffered: true }); } catch (e) { /* */ }
});

const art = BASE + '/article/' + pubSlug;
/** load a page at a width, scroll through the story so every lazy image loads, come back to the top */
async function load(url, w, h = 900) {
  await p.setViewport(FIREFOX ? { width: w, height: h } : { width: w, height: h, isMobile: w < 768, hasTouch: w < 1024, deviceScaleFactor: 1 });
  await p.goto(url, { waitUntil: 'networkidle2', timeout: 60000 });
  await p.evaluate(async () => { const b = document.querySelector('.dyn-article-body'); if (!b) return; const end = b.getBoundingClientRect().bottom + scrollY; for (let y = 0; y < end; y += innerHeight * 0.8) { scrollTo(0, y); await new Promise(r => setTimeout(r, 60)); } });
  await p.waitForNetworkIdle({ idleTime: 400, timeout: 20000 }).catch(() => {});
  await p.evaluate(() => scrollTo(0, 0)); await wait(150);
}

/** everything measurable about the story text at this width */
const measure = () => p.evaluate(() => {
  const B = document.querySelector('.dyn-article-body');
  const R = e => { const r = e.getBoundingClientRect(); return { l: r.left, r: r.right, t: r.top + scrollY, b: r.bottom + scrollY, w: r.width, h: r.height }; };
  const body = R(B), cs = e => getComputedStyle(e), vw = document.documentElement.clientWidth;
  const out = { body, vw, fs: parseFloat(cs(B).fontSize), font: cs(B).fontFamily, outside: [], wide: [] };
  // anything (outside a scroll box or a frame) that leaves the text column
  const scrollers = new Set([...B.querySelectorAll('.table-wrap, pre, .mg-carousel .mg-list, figure.table')]);
  const inScroller = e => { for (let n = e.parentElement; n && n !== B; n = n.parentElement) if (scrollers.has(n)) return true; return false; };
  B.querySelectorAll('*').forEach(e => {
    if (inScroller(e) || e.closest('svg, template, [hidden], .ak-ra, .ad-slot')) return;
    const r = e.getBoundingClientRect();
    if (r.width === 0 && r.height === 0) return;
    if (r.left < body.l - 1 || r.right > body.r + 1) out.outside.push(e.tagName.toLowerCase() + (e.className && typeof e.className === 'string' ? '.' + e.className.split(' ')[0] : '') + ' ' + Math.round(r.left) + '–' + Math.round(r.right));
    if (e.scrollWidth > e.clientWidth + 1 && !scrollers.has(e) && cs(e).overflowX === 'visible' && !/^(TABLE|TBODY|THEAD|TFOOT|TR|IFRAME|VIDEO|AUDIO|IMG|PICTURE)$/.test(e.tagName) && e.clientWidth > 0) out.wide.push(e.tagName.toLowerCase() + ' ' + e.scrollWidth + '>' + e.clientWidth);
  });
  // headings
  out.h = ['h2', 'h3', 'h4', 'h5', 'h6'].map(t => { const e = B.querySelector(t); return e ? parseFloat(cs(e).fontSize) : 0; });
  out.h1 = B.querySelector('h1') ? 'present' : 'none';
  // tables
  out.tables = [...B.querySelectorAll('.table-wrap')].map(w => { const t = w.querySelector('table'); const c = [...t.querySelectorAll('td, th')].map(x => x.getBoundingClientRect().width); return { fill: t.getBoundingClientRect().width >= w.clientWidth - 1, scrolls: w.scrollWidth > w.clientWidth + 1, ox: cs(w).overflowX, minCell: Math.min(...c), role: w.getAttribute('role'), label: w.getAttribute('aria-label'), focus: w.tabIndex === 0 }; });
  out.nakedTables = B.querySelectorAll('table').length - B.querySelectorAll('.table-wrap > table').length;
  // code
  out.pre = [...B.querySelectorAll('pre')].map(e => ({ scrolls: e.scrollWidth > e.clientWidth + 1, ox: cs(e).overflowX, ws: cs(e).whiteSpace, font: cs(e).fontFamily, tab: e.textContent.includes('\t') }));
  const ic = [...B.querySelectorAll('p > code')].map(e => e.getBoundingClientRect().right <= body.r + 1);
  out.inlineCode = ic.every(Boolean);
  // images (loaded ones): proportions and upscaling
  out.imgs = [...B.querySelectorAll('img')].map(i => {
    const r = i.getBoundingClientRect(), f = i.closest('figure'), gal = !!i.closest('figure.gallery, .mg');
    return { src: i.getAttribute('src'), nw: i.naturalWidth, fw: +i.getAttribute('width') || i.naturalWidth, nh: i.naturalHeight, w: r.width, h: r.height, fit: cs(i).objectFit, gal, resized: !!i.closest('.image_resized'), inline: cs(i).display.startsWith('inline'),
      dims: i.hasAttribute('width') && i.hasAttribute('height'), lazy: i.loading, srcset: i.hasAttribute('srcset'), broken: i.classList.contains('is-broken'), alt: i.getAttribute('alt'), top: r.top + scrollY - body.t,
      fig: f ? R(f).w : null, cap: f && f.querySelector(':scope > figcaption') ? f.querySelector(':scope > figcaption').getBoundingClientRect().width : null };
  });
  // floats
  out.floats = [...B.querySelectorAll('figure.image-style-side, figure.image-style-align-left')].map(f => ({ float: cs(f).float, w: f.getBoundingClientRect().width, b: R(f).b }));
  const fl = [...B.querySelectorAll('figure.image-style-side, figure.image-style-align-left')].filter(f => cs(f).float !== 'none').map(R);
  out.clearIssues = [];
  B.querySelectorAll('h2, h3, hr, .table-wrap, pre, figure.media, figure.gallery, figure.mg, ul, ol, blockquote, dl').forEach(e => {
    if (cs(e).display === 'none') return;
    const r = R(e);
    fl.forEach(f => { if (r.t < f.b - 1 && r.b > f.t + 1 && r.l < f.r - 1 && r.r > f.l + 1) out.clearIssues.push(e.tagName.toLowerCase() + ' overlaps a floated image'); });
  });
  // galleries: photos per row, equal widths
  out.galleries = [...B.querySelectorAll('figure.gallery')].map(g => {
    const items = [...g.querySelectorAll(':scope > figure')].map(x => x.getBoundingClientRect());
    const masonry = g.classList.contains('gallery-masonry');
    const perRow = masonry ? new Set(items.map(x => Math.round(x.left))).size : items.filter(x => Math.abs(x.top - items[0].top) < 2).length;
    const ws = items.map(x => Math.round(x.width));
    return { cls: g.className, perRow, n: items.length, equal: Math.max(...ws) - Math.min(...ws) <= 1, inside: items.every(x => x.left >= body.l - 1 && x.right <= body.r + 1) };
  });
  out.mg = [...B.querySelectorAll('figure.mg .mg-item')].length;
  // media
  out.frames = [...B.querySelectorAll('iframe')].map(f => { const r = f.getBoundingClientRect(); return { src: f.getAttribute('src'), w: r.width, h: r.height, sandbox: f.getAttribute('sandbox'), title: f.getAttribute('title'), lazy: f.getAttribute('loading') }; });
  out.facades = [...B.querySelectorAll('.ak-facade')].map(f => { const r = f.getBoundingClientRect(); return { w: r.width, h: r.height }; });
  out.videos = [...B.querySelectorAll('video')].map(v => { const r = v.getBoundingClientRect(); return { w: r.width, h: r.height, autoplay: v.autoplay && !v.muted, controls: v.controls, tracks: v.querySelectorAll('track').length }; });
  // lists
  const lst = s => { const e = B.querySelector(s); return e ? cs(e).listStyleType : null; };
  out.lists = { olol: lst('ol:not([type]):not([style]) > li > ol'), ololol: lst('ol:not([type]):not([style]) > li > ol > li > ol'), ulul: lst('ul > li > ul'), ululul: lst('ul > li > ul > li > ul'), a: lst('ol[type="a"]'), I: lst('ol[type="I"]'), style: lst('ol[style*="lower-roman"]') };
  out.listPad = [...B.querySelectorAll(':scope > ul, :scope > ol')].map(l => parseFloat(cs(l).paddingLeft));
  // room for the widest number of each ordered list (its start, reversed count or li value)
  out.markerRoom = [...B.querySelectorAll('ol')].filter(o => !/roman|alpha/.test(cs(o).listStyleType) && !o.type).map(o => {
    const n = o.children.length, start = o.hasAttribute('start') ? +o.start : (o.reversed ? n : 1);
    let max = 0, v = start;
    [...o.children].forEach(li => { if (li.hasAttribute('value')) v = +li.value; max = Math.max(max, Math.abs(v)); v += o.reversed ? -1 : 1; });
    const need = (String(max).length + 1) * 0.6 * parseFloat(cs(o).fontSize);
    return { pad: parseFloat(cs(o).paddingLeft) + parseFloat(cs(o.children[0]).paddingLeft || 0), need, max };
  }).filter(x => x.pad < x.need);
  out.listLeft = [...B.querySelectorAll('li')].every(li => li.getBoundingClientRect().left - parseFloat(cs(li.parentElement).paddingLeft) >= body.l - 1);
  // rhythm: empty paragraphs and doubled rules take no space
  out.emptyP = [...B.querySelectorAll('p')].filter(x => !x.textContent.trim() && !x.querySelector('img, iframe, video, audio, picture, br + *') && x.getBoundingClientRect().height > 0).length;
  out.hrs = [...B.querySelectorAll('hr')].filter(x => cs(x).display !== 'none').length;
  out.hrsTotal = B.querySelectorAll('hr').length;
  // reading measure
  const para = B.querySelector(':scope > p');
  out.measure = para ? para.getBoundingClientRect().width / (parseFloat(cs(para).fontSize) * 0.5) : 0;   // ≈ characters per line
  out.lh = para ? parseFloat(cs(para).lineHeight) / parseFloat(cs(para).fontSize) : 0;
  out.cls = window.__cls;
  out.xss = window.__xss;
  out.html = B.innerHTML;
  return out;
});

try {
// ============================================================ 1. the published story at every width
const at = {};
for (const w of WIDTHS) {
  errs = [];
  await load(art, w);
  const m = await measure();
  at[w] = m;
  const tag = w + ' px: ';
  ok(m.body.r <= m.vw + 0.5 && m.body.l >= -0.5, tag + 'the text column fits the screen', JSON.stringify(m.body));
  ok(m.outside.length === 0, tag + 'nothing leaves the text column', m.outside.slice(0, 6).join(' | '));
  ok(m.wide.length === 0, tag + 'no element is wider than its box (no clipped text)', m.wide.slice(0, 6).join(' | '));
  ok(m.fs >= 16.5 && m.fs <= 20.5, tag + 'text size ' + m.fs.toFixed(1) + ' px', m.fs);
  ok(m.lh >= 1.5 && m.lh <= 1.8, tag + 'line height ' + m.lh.toFixed(2));
  ok(m.measure <= 95 && (w < 600 || m.measure >= 45), tag + 'readable line length (≈' + Math.round(m.measure) + ' characters)');
  ok(m.h[0] > m.h[1] && m.h[1] > m.h[2] && m.h[2] >= m.h[3] && m.h[3] > m.h[4], tag + 'heading sizes descend (h2 ' + m.h.map(x => x.toFixed(0)).join(' > ') + ')');
  ok(m.h1 === 'none', tag + 'no second h1 in the story (a level-one heading is shown as level two)');
  ok(m.nakedTables === 0 && m.tables.length >= 3 && m.tables.every(t => t.fill && t.ox === 'auto' && t.role === 'region' && /^Table/.test(t.label) && t.focus), tag + 'every table fills the width inside a labelled, keyboard-scrollable box', JSON.stringify(m.tables));
  ok(m.tables.every(t => t.minCell >= 7 * 15 * 0.95 || !t.scrolls), tag + 'table columns keep a readable width (they scroll instead of squeezing)', JSON.stringify(m.tables.map(t => Math.round(t.minCell))));
  ok(m.tables.some(t => t.scrolls), tag + 'the twelve-column table scrolls inside its box');
  ok(m.pre.length >= 2 && m.pre.every(x => x.ox === 'auto' && x.ws === 'pre' && /mono|Consolas|Menlo/i.test(x.font)) && m.pre.some(x => x.scrolls) && m.pre.some(x => x.tab), tag + 'code blocks keep their whitespace and scroll inside their box', JSON.stringify(m.pre));
  ok(m.inlineCode, tag + 'long inline code wraps inside the paragraph');
  const loaded = m.imgs.filter(i => i.nw > 0);
  const distorted = loaded.filter(i => !i.gal && i.fit !== 'cover' && i.h > 0 && Math.abs(i.w / i.h - i.nw / i.nh) > 0.03 * (i.nw / i.nh));
  ok(distorted.length === 0, tag + 'images keep their proportions', distorted.map(i => i.src + ' ' + Math.round(i.w) + '×' + Math.round(i.h)).join(' | '));
  // (width="" is the file's own width; naturalWidth is not, for an image with srcset)
  const up = loaded.filter(i => !i.gal && !i.resized && !i.inline && i.w > i.fw + 1);
  ok(up.length === 0, tag + 'images are never shown larger than their file (no upscaling)', up.map(i => i.src + ' ' + Math.round(i.w) + '>' + i.fw).join(' | '));
  const capWide = m.imgs.filter(i => i.cap !== null && !i.gal && i.cap > i.fig + 1);
  ok(capWide.length === 0, tag + 'captions are no wider than their figure', capWide.map(i => i.src).join(' '));
  if (w < 576) ok(m.floats.every(f => f.float === 'none'), tag + 'side images stack above the text on a phone', JSON.stringify(m.floats));
  else ok(m.floats.every(f => f.float !== 'none' && f.w <= m.body.w * 0.47), tag + 'side images float beside the text (at most 46 % wide)', JSON.stringify(m.floats));
  ok(m.clearIssues.length === 0, tag + 'headings, lists, tables, code and media never overlap a floated image', m.clearIssues.slice(0, 4).join(' | '));
  const want = (c, masonry) => c === 1 ? 1 : w < 360 ? 1 : c === 2 ? 2 : w < 600 ? 2 : c === 4 && w < 768 ? 3 : c;
  const galBad = m.galleries.filter(g => { const c = +(g.cls.match(/gallery-cols-(\d)/) || [])[1]; return g.perRow !== Math.min(want(c), g.n) || !g.inside || (!/masonry/.test(g.cls) && !g.equal); });
  ok(m.galleries.length === 4 && galBad.length === 0, tag + 'galleries: ' + m.galleries.map(g => g.perRow).join(' / ') + ' photos per row, equal, inside the column', JSON.stringify(galBad));
  ok(m.mg === 4, tag + 'the Media Library gallery ([gallery id]) shows its four photos', String(m.mg));
  const fr = m.frames.filter(f => f.w > 0);
  ok(m.frames.every(f => f.w <= m.body.w + 1), tag + 'frames fit the column', JSON.stringify(m.frames.map(f => Math.round(f.w))));
  const vid = fr.filter(f => /vimeo|youtube/.test(f.src) && !/400/.test(String(f.w)));
  ok(vid.every(f => Math.abs(f.w / f.h - 16 / 9) < 0.03 || Math.abs(f.w / f.h - 4 / 3) < 0.03), tag + 'video frames keep their aspect ratio', JSON.stringify(vid.map(f => (f.w / f.h).toFixed(2))));
  const maps = fr.filter(f => /maps/.test(f.src));
  ok(maps.length === 1 && maps[0].h >= 279 && maps[0].w >= m.body.w - 1, tag + 'the map is full width and at least 280 px high', JSON.stringify(maps));
  ok(m.facades.every(f => f.w <= m.body.w + 1 && [16 / 9, 4 / 3, 9 / 16].some(r => Math.abs(f.w / f.h - r) < 0.05)) && m.facades.filter(f => f.h > f.w).every(f => f.w <= 361), tag + 'click-to-load video boxes keep their aspect ratio (16:9, the 4:3 the frame was given, a vertical Short at most 360 px wide)', JSON.stringify(m.facades));
  ok(m.videos.length === 1 && m.videos.every(v => v.w <= m.body.w + 1 && Math.abs(v.w / v.h - 16 / 9) < 0.03 && v.controls && !v.autoplay && v.tracks === 1), tag + 'native video: fits, 16:9, controls, captions track, no autoplay with sound', JSON.stringify(m.videos));
  ok(m.lists.olol === 'lower-alpha' && m.lists.ololol === 'lower-roman' && m.lists.ulul === 'circle' && m.lists.ululul === 'square' && m.lists.a === 'lower-alpha' && m.lists.I === 'upper-roman' && m.lists.style === 'lower-roman', tag + 'list markers: nested levels, letters and roman numerals as chosen', JSON.stringify(m.lists));
  ok(m.listPad.every(x => x >= 16) && m.listLeft && m.markerRoom.length === 0, tag + 'list markers stay inside the column (indent ' + m.listPad.map(Math.round).join(',') + ')', JSON.stringify(m.markerRoom));
  ok(m.emptyP === 0, tag + 'empty paragraphs take no space', String(m.emptyP));
  ok(m.hrs === m.hrsTotal - 1, tag + 'two rules in a row show as one', m.hrs + ' of ' + m.hrsTotal);
  ok(m.cls < 0.1, tag + 'layout shift while loading ' + m.cls.toFixed(3), m.cls);
  ok(errs.length === 0, tag + 'no JavaScript or CSP errors', [...new Set(errs)].slice(0, 4).join(' | '));
}
// the column keeps the same measure on big screens (it does not stretch with the window)
ok(Math.abs(at[WIDTHS[WIDTHS.length - 1]].body.w - (at[1440] || at[WIDTHS[WIDTHS.length - 1]]).body.w) < 2, 'the text column is as wide at 2560 px as at 1440 px', at[2560] && at[1440] ? at[2560].body.w + ' / ' + at[1440].body.w : 'n/a');
// fluid type: phone text and headings smaller than desktop, never bigger than the cap
if (at[320] && at[1440]) ok(at[320].h[0] < at[1440].h[0] && at[320].fs <= at[1440].fs, 'headings and text scale between phone and desktop', `h2 ${at[320].h[0]} → ${at[1440].h[0]}, text ${at[320].fs} → ${at[1440].fs}`);

// ============================================================ 2. images, video, security (1280 px)
await load(art, 1280);
const m1 = await measure();
const real = m1.imgs.filter(i => !/does-not-exist|\/x\.png/.test(i.src) && !/^https?:/.test(i.src));   // third-party thumbnails are not loaded in the test
ok(real.every(i => i.dims), 'every image has width and height (no layout shift)', real.filter(i => !i.dims).map(i => i.src).join(' '));
ok(real.filter(i => i.top > 1200).every(i => i.lazy === 'lazy'), 'images below the top of the story load lazily', real.filter(i => i.top > 1200 && i.lazy !== 'lazy').map(i => i.src + ' ' + i.lazy).join(' '));
const brk = m1.imgs.find(i => /does-not-exist/.test(i.src));
ok(brk && brk.broken && brk.w >= 100 && brk.h >= 60 && brk.alt, 'a broken image keeps a box and shows its description', JSON.stringify(brk));
ok(real.filter(i => i.nw === 0).length === 0, 'no other image is broken', real.filter(i => i.nw === 0).map(i => i.src).join(' '));
ok(!/onclick|onerror|javascript:|evil\.example|<object|<embed|<script(?![^>]*(platform\.twitter|instagram|tiktok))/i.test(m1.html), 'event handlers, javascript: links, untrusted frames and plugin objects never reach the page');
ok(m1.xss === undefined, 'nothing in the story ran');
ok(m1.frames.length >= 1 && m1.frames.every(f => /allow-scripts/.test(f.sandbox || '') && f.title && f.lazy === 'lazy'), 'every frame is sandboxed, titled and lazy', JSON.stringify(m1.frames.map(f => [f.src.slice(0, 40), f.sandbox, f.title, f.lazy])));
ok(await p.evaluate(() => [...document.querySelectorAll('.dyn-article-body .ak-facade template')].every(t => /sandbox="allow-scripts/.test(t.innerHTML) && /title="/.test(t.innerHTML))), 'click-to-load frames (waiting in a template) are sandboxed and titled too');
if (haveVideo) {
  const play = await p.evaluate(async () => { const v = document.querySelector('.dyn-article-body video'); v.muted = true; try { await v.play(); } catch (e) { return 'play: ' + e.message; } await new Promise(r => setTimeout(r, 700)); return { t: v.currentTime, src: v.currentSrc.split('/').pop(), track: v.textTracks.length }; });
  ok(play && play.t > 0 && /clip\.(webm|mp4)/.test(play.src) && play.track === 1, 'native video plays (first supported source) with its captions track', JSON.stringify(play));
}
// details opens with the keyboard
const det = await p.evaluate(() => { const s = document.querySelector('.dyn-article-body details summary'); s.focus(); return document.activeElement === s; });
await p.keyboard.press('Enter'); await wait(100);
ok(det && await p.evaluate(() => document.querySelector('.dyn-article-body details').open), 'details opens from the keyboard');

// ============================================================ 3. the lightbox
for (const w of [1280, 390]) {
  await load(art, w, 800);
  const open = await p.evaluate(() => { const b = document.querySelector('figure.gallery .lbx-open'); if (!b) return null; b.scrollIntoView({ block: 'center' }); return { n: document.querySelectorAll('figure.gallery .lbx-open').length, label: b.getAttribute('aria-label') }; });
  ok(open && open.n >= 13 && /^Open photo 1 of 5: Gallery photo one/.test(open.label), w + ' px: gallery photos are buttons that name the photo', JSON.stringify(open));
  if (!open) continue;
  await wait(200);
  if (w < 768) await p.tap('figure.gallery .lbx-open'); else await p.click('figure.gallery .lbx-open');
  await wait(500);
  const st = () => p.evaluate(() => { const d = document.querySelector('dialog.lbx'); const i = d.querySelector('.lbx-img'); const r = i.getBoundingClientRect(); return { open: d.open, count: d.querySelector('.lbx-count').textContent, cap: d.querySelector('.lbx-cap').textContent.trim(), alt: i.alt, loaded: i.complete && i.naturalWidth > 0, fits: r.right <= innerWidth + 1 && r.bottom <= innerHeight + 1 && r.left >= -1, prevDis: d.querySelector('.lbx-prev').disabled, nextDis: d.querySelector('.lbx-next').disabled, focusIn: d.contains(document.activeElement), locked: getComputedStyle(document.documentElement).overflow === 'hidden' }; });
  let s = await st();
  ok(s.open && s.count === 'Photo 1 of 5' && s.cap === 'First photo Photo: Desk' && s.alt === 'Gallery photo one' && s.loaded && s.fits && s.focusIn && s.prevDis && s.locked, w + ' px: the lightbox opens on the photo with its caption, credit and count, inside the screen, focus in it', JSON.stringify(s));
  await p.keyboard.press('ArrowRight'); await wait(250); s = await st();
  ok(s.count === 'Photo 2 of 5' && s.cap === 'A wide photo' && s.loaded && s.fits, w + ' px: → shows the next photo', JSON.stringify(s));
  await p.keyboard.press('End'); await wait(250); s = await st();
  ok(s.count === 'Photo 5 of 5' && s.nextDis, w + ' px: End shows the last photo (Next disabled)', JSON.stringify(s));
  await p.keyboard.press('Home'); await wait(250); s = await st();
  ok(s.count === 'Photo 1 of 5', w + ' px: Home shows the first photo');
  await p.click('dialog.lbx .lbx-next'); await wait(250); s = await st();
  ok(s.count === 'Photo 2 of 5', w + ' px: the Next button');
  await p.click('dialog.lbx .lbx-prev'); await wait(250); s = await st();
  ok(s.count === 'Photo 1 of 5', w + ' px: the Previous button');
  // swipe left: next
  await p.evaluate(() => { const st = document.querySelector('dialog.lbx .lbx-stage'); const ev = (t, x) => st.dispatchEvent(new PointerEvent(t, { bubbles: true, pointerType: 'touch', clientX: x, clientY: 300 })); ev('pointerdown', 300); ev('pointerup', 150); });
  await wait(250); s = await st();
  ok(s.count === 'Photo 2 of 5', w + ' px: swiping left shows the next photo', s.count);
  await p.evaluate(() => { const st = document.querySelector('dialog.lbx .lbx-stage'); const ev = (t, x) => st.dispatchEvent(new PointerEvent(t, { bubbles: true, pointerType: 'touch', clientX: x, clientY: 300 })); ev('pointerdown', 100); ev('pointerup', 260); });
  await wait(250); s = await st();
  ok(s.count === 'Photo 1 of 5', w + ' px: swiping right shows the previous photo', s.count);
  await p.keyboard.press('Escape'); await wait(300);
  const after = await p.evaluate(() => ({ open: document.querySelector('dialog.lbx').open, focus: document.activeElement && document.activeElement.getAttribute('aria-label'), locked: getComputedStyle(document.documentElement).overflow === 'hidden' }));
  ok(!after.open && /^Open photo 1 of 5/.test(after.focus || '') && !after.locked, w + ' px: Escape closes it and the focus returns to the photo', JSON.stringify(after));
  // the Media Library gallery and closing beside the photo
  await p.evaluate(() => document.querySelector('figure.mg .lbx-open').scrollIntoView({ block: 'center' })); await wait(200);
  await p.click('figure.mg .lbx-open'); await wait(400); s = await st();
  ok(s.open && s.count === 'Photo 1 of 4' && s.cap.startsWith('Library caption 1'), w + ' px: the Media Library gallery opens in the lightbox too', JSON.stringify(s));
  { const vp = await p.evaluate(() => ({ w: innerWidth, h: innerHeight })); await p.mouse.click(Math.round(vp.w / 2), vp.h - 3); } await wait(300);
  ok(!(await p.evaluate(() => document.querySelector('dialog.lbx').open)), w + ' px: a click beside the photo closes it');
}

// ============================================================ 4. preview = published
const loginPage = await b.newPage();
await loginPage.setRequestInterception(true);
loginPage.on('request', r => { if (!r.url().startsWith(BASE)) return r.respond({ status: 204, body: '' }); r.continue(); });
await loginPage.setViewport({ width: 1440, height: 900 });
await loginPage.goto(BASE + '/admin/login.php', { waitUntil: 'networkidle2' });
await loginPage.type('input[name=identifier]', args.user || ''); await loginPage.type('input[name=password]', args.pass || '');
await Promise.all([loginPage.waitForNavigation(), loginPage.click('button[type=submit]')]);
const bodyOf = async (url) => { await loginPage.goto(url, { waitUntil: 'networkidle2' }); return loginPage.evaluate(() => { const b = document.querySelector('.dyn-article-body'); if (!b) return null; const c = b.cloneNode(true); c.querySelectorAll('.ad-slot').forEach(x => x.remove()); return c.innerHTML.replace(/\s(data-ak-[a-z-]+|id)="[^"]*"/g, ''); }); };   // adverts are placed by the ad settings, not part of the story
const pubHtml = await bodyOf(art), prevHtml = await bodyOf(BASE + '/article/' + draftSlug + '?preview=1');
if ('dump' in args) { writeFileSync('/tmp/typo-pub.html', String(pubHtml)); writeFileSync('/tmp/typo-prev.html', String(prevHtml)); }
ok(prevHtml !== null && prevHtml === pubHtml, 'the draft preview shows exactly the same story HTML as the published page', prevHtml === null ? 'no preview' : (pubHtml.length + ' / ' + prevHtml.length));

// ============================================================ 5. the editor: same content, same typography, saves without change
await loginPage.goto(BASE + '/admin/article-edit.php?id=' + pubId, { waitUntil: 'networkidle2' });
await loginPage.waitForFunction(() => document.getElementById('f-content') && document.getElementById('f-content').ridhuReady, { timeout: 20000 });
await wait(600);
const ed = await loginPage.evaluate(() => {
  const t = document.getElementById('f-content'), n = document.querySelector('.ed-notice');
  return { mode: t.ridhuMode(), notice: n && !n.hidden ? n.textContent : '', rt: !!document.querySelector('.jodit-wysiwyg.rt-content') };
});
ok(ed.mode === 'visual' && ed.rt, 'the stored story opens in the visual editor with the site typography', JSON.stringify(ed));
const styleOf = (pg, root) => pg.evaluate((root) => {
  const R = document.querySelector(root), cs = e => getComputedStyle(e);
  const pick = (sel, props) => { const e = R.querySelector(sel); if (!e) return null; const c = cs(e); return Object.fromEntries(props.map(k => [k, c[k]])); };
  const gal = R.querySelector('figure.gallery.gallery-cols-3');
  return {
    p: pick(':scope > p', ['fontFamily', 'fontSize', 'lineHeight', 'color']),
    h2: pick('h2', ['fontFamily', 'fontSize', 'fontWeight', 'lineHeight', 'marginTop']),
    h6: pick('h6', ['fontFamily', 'fontSize', 'textTransform']),
    li: pick('ul > li', ['marginTop']),
    ol2: pick('ol:not([type]):not([style]) > li > ol', ['listStyleType']),
    quote: pick('blockquote', ['borderLeftWidth', 'fontStyle', 'fontSize', 'paddingLeft']),
    pre: pick('pre', ['fontFamily', 'backgroundColor', 'whiteSpace', 'paddingLeft']),
    code: pick('p > code', ['fontFamily', 'backgroundColor']),
    mark: pick('mark', ['backgroundColor']),
    td: pick('td', ['paddingLeft', 'paddingTop', 'borderTopWidth', 'fontFamily', 'fontSize']),
    th: pick('thead th', ['borderBottomWidth', 'fontWeight']),
    cap: pick('figure.image figcaption', ['fontFamily', 'fontSize', 'color']),
    side: pick('figure.image-style-side', ['float']),
    galCols: gal ? cs(gal).gridTemplateColumns.split(' ').length : null,
    width: R.querySelector(':scope > p').getBoundingClientRect().width
  };
}, root);
const fe = await styleOf(loginPage, '.jodit-wysiwyg');
await p.setViewport({ width: 1440, height: 900 }); await p.goto(art, { waitUntil: 'networkidle2' });
const fr = await styleOf(p, '.dyn-article-body');
const diffs = [];
for (const k of Object.keys(fr)) {
  if (k === 'width') continue;
  if (typeof fr[k] !== 'object' || fr[k] === null) { if (fr[k] !== fe[k]) diffs.push(k + ': ' + fe[k] + ' ≠ ' + fr[k]); continue; }
  for (const prop of Object.keys(fr[k])) if (!fe[k] || fe[k][prop] !== fr[k][prop]) diffs.push(k + '.' + prop + ': editor ' + (fe[k] && fe[k][prop]) + ' / site ' + fr[k][prop]);
}
ok(diffs.length === 0, 'the editor shows the text with the same typography as the published page (fonts, sizes, spacing, borders, lists, tables, code, gallery columns)', diffs.join(' | '));
ok(fe.width <= fr.width + 2 && fe.width >= fr.width - 120, 'the editor text column is close to the published one (' + Math.round(fe.width) + ' / ' + Math.round(fr.width) + ' px; the admin menu takes the rest)');
await loginPage.evaluate(() => [...document.querySelectorAll('.ed-tool')].find(x => /full screen/i.test(x.textContent)).click()); await wait(400);
const fullW = await loginPage.evaluate(() => document.querySelector('.jodit-wysiwyg > p').getBoundingClientRect().width);
ok(fullW <= fr.width + 2 && fullW >= fr.width - 17, 'in full screen the editor text runs at the published width, less a scroll bar where the browser draws one (' + Math.round(fullW) + ' / ' + Math.round(fr.width) + ' px)');
await loginPage.keyboard.press('Escape'); await wait(300);
// Update without changes stores exactly the same HTML
const before = b64(`SELECT TO_BASE64(content) FROM articles WHERE id = ${pubId}`);
await Promise.all([loginPage.waitForNavigation({ waitUntil: 'networkidle2' }), loginPage.evaluate(() => document.querySelector('button[data-wf=save]').click())]);
const afterB = b64(`SELECT TO_BASE64(content) FROM articles WHERE id = ${pubId}`);
const decode = x => Buffer.from(x, 'base64').toString('utf8');
// the one normalisation allowed: the <tbody> every browser puts into a table written without one
const same = x => decode(x).replace(/<\/?tbody>/g, '').replace(/>\s+</g, '><');
if (before !== afterB) notes.push('Update rewrote the stored HTML only by normalisations: ' + (same(before) === same(afterB) ? 'a <tbody> added to tables written without one, whitespace between tags' : 'see the failure'));
if (same(before) !== same(afterB)) {
  const A = same(before), Bx = same(afterB); let i = 0; while (i < A.length && A[i] === Bx[i]) i++;
  ok(false, 'Update without changes stores the same HTML (no tag, attribute or text changed)', 'first difference at ' + i + ': «' + A.slice(Math.max(0, i - 80), i + 120) + '» vs «' + Bx.slice(Math.max(0, i - 80), i + 120) + '»');
} else ok(true, 'Update without changes stores the same HTML (no tag, attribute or text changed)');
await loginPage.close();

// ============================================================ 6. existing content
const ids = sql(`SELECT slug FROM articles WHERE status = 'published' AND type = 'article' AND id NOT IN (${pubId}, ${draftId}) ORDER BY id DESC` + (args.existing && args.existing !== 'all' ? ' LIMIT ' + (+args.existing) : '')).split('\n').filter(Boolean);
for (const w of [390, 1440]) {
  const bad = [], jsErr = [];
  let broken = 0;
  for (const slug of ids) {
    errs = [];
    await p.setViewport({ width: w, height: 900, isMobile: w < 768, hasTouch: w < 1024 });
    await p.goto(BASE + '/article/' + encodeURIComponent(slug), { waitUntil: 'networkidle2', timeout: 60000 });
    const r = await p.evaluate(() => {
      const B = document.querySelector('.dyn-article-body'); if (!B) return { none: true };
      const br = B.getBoundingClientRect(), out = [];
      const sc = [...B.querySelectorAll('.table-wrap, pre, .mg-carousel .mg-list')];
      B.querySelectorAll('*').forEach(e => { if (sc.some(s => s.contains(e) && s !== e) || e.closest('svg, template, .ad-slot')) return; const r = e.getBoundingClientRect(); if ((r.width || r.height) && (r.left < br.left - 1 || r.right > br.right + 1)) out.push(e.tagName.toLowerCase()); });
      return { out, fits: br.right <= document.documentElement.clientWidth + 0.5, broken: [...B.querySelectorAll('img')].filter(i => i.complete && i.naturalWidth === 0 && !i.loading.startsWith('lazy')).length };
    });
    if (r.none) continue;
    if (r.out.length || !r.fits) bad.push(slug + ': ' + [...new Set(r.out)].join(','));
    broken += r.broken;
    if (errs.length) jsErr.push(slug + ': ' + errs[0]);
  }
  ok(bad.length === 0, w + ' px: ' + ids.length + ' existing stories: nothing leaves the text column', bad.slice(0, 5).join(' | '));
  ok(jsErr.length === 0, w + ' px: existing stories: no JavaScript errors', jsErr.slice(0, 3).join(' | '));
  if (broken) notes.push(w + ' px: ' + broken + ' image(s) in existing stories did not load (their addresses, not the layout; they keep a box with their description)');
}
} catch (e) {
  ok(false, 'the test ran to the end', e.stack);
} finally {
  await b.close();
  if ('keep' in args) console.log('KEPT /article/' + pubSlug + ' (story ' + pubId + ', draft ' + draftId + ', gallery ' + galleryId + '): remove by hand'); else cleanup();
}
for (const n of notes) console.log('NOTE ' + n);
console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
