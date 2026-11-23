/* Site-wide layout audit: every public template and every admin screen, at every width that matters.
 *
 *   node layout-audit.mjs http://127.0.0.1:8188 --user=… --pass=… [--only=public|admin] [--widths=320,375,…]
 *        [--max-public=60] [--max-admin=260] [--pages=/a,/b] [--json=report.json] [--shots=/tmp/dir]
 *
 * Pages are discovered, not listed by hand: the public site from its own links (up to 3 pages per template:
 * article, live blog, category, tag, author, web story, static pages …), the admin by crawling every link inside
 * /admin/ (GET only; links that change data are skipped, like tools/admin-link-audit.php).
 *
 * Viewports: 320 360 375 390 414 480 540 600 768 820 900 991 1024 1280 1366 1440 1600 1920 2560 (portrait heights),
 * phones and a tablet in landscape (667x375, 844x390, 915x412, 1180x820), and 200 % browser zoom (640x450 at
 * device scale 2, the CSS viewport a 1280 px window has at 200 %).
 *
 * For each page and viewport:
 *   overflow   the page scrolls sideways
 *   offender   the outermost elements sticking out of the viewport (not inside a box that scrolls on purpose)
 *   overlap    two visible controls, headings or images cover each other (neither contains the other)
 *   clipped    text cut off by overflow:hidden without an ellipsis or line clamp (labels, buttons, cells)
 *   target     with touch emulation (every width up to 1024 px, landscape phones and tablets) a control smaller than
 *              24 x 24 px, counting a transparent ::before / ::after hit area, that is not a link in running text and has
 *              another control within 12 px (WCAG 2.2 target size, minimum)
 *   tiny       visible text under 12 px
 *   media      an image or video wider than its container, or visibly stretched (aspect ratio off by > 4 %)
 *   js         console errors, failed requests
 * Exit 1 when anything is found.
 */
import puppeteer from 'puppeteer-core';
import { existsSync, mkdirSync, writeFileSync, readFileSync, appendFileSync } from 'fs';

// the site URL is the first argument that is not an option (none is needed for --selftest)
const argv = process.argv.slice(2);
const args = Object.fromEntries(argv.filter(a => a.startsWith('--')).map(a => { const s = a.replace(/^--/, ''); const i = s.indexOf('='); return i < 0 ? [s, ''] : [s.slice(0, i), s.slice(i + 1)]; }));
const BASE = (argv.find(a => !a.startsWith('--')) || 'http://127.0.0.1:8188').replace(/\/$/, '');
const ORIGIN = new URL(BASE).origin;
const chrome = ['/usr/bin/google-chrome', '/usr/bin/google-chrome-stable', '/usr/bin/chromium'].find(existsSync);
const tall = w => (w <= 480 ? 760 : w <= 1024 ? 1000 : 900);
let VIEWPORTS = (args.widths ? args.widths.split(',').map(Number) : [320, 360, 375, 390, 414, 480, 540, 600, 768, 820, 900, 991, 1024, 1280, 1366, 1440, 1600, 1920, 2560])
  .map(w => ({ width: w, height: tall(w), label: String(w), hasTouch: w <= 1024, isMobile: w <= 600 }));   // phones and tablets are touch screens
if (!args.widths) {
  VIEWPORTS.push({ width: 667, height: 375, label: '667x375 landscape', isMobile: true, hasTouch: true },
    { width: 844, height: 390, label: '844x390 landscape', isMobile: true, hasTouch: true },
    { width: 915, height: 412, label: '915x412 landscape', isMobile: true, hasTouch: true },
    { width: 1180, height: 820, label: '1180x820 tablet landscape', hasTouch: true },
    { width: 640, height: 450, deviceScaleFactor: 2, label: '200% zoom (640x450)' });
}
if (args.shard) {                                             // --shard=i/n: every n-th viewport, for parallel runs
  const [i, n] = args.shard.split('/').map(Number);
  VIEWPORTS = VIEWPORTS.filter((_, k) => k % n === i);
}

const findings = [];
const add = (page, vp, kind, detail) => {
  const f = { page, vp: vp.label, kind, detail };
  findings.push(f);
  if (args.stream) appendFileSync(args.stream, JSON.stringify(f) + '\n');     // findings survive a crash of a long run
};

/* ------------------------------------------------------------------ discovery */
const tmpl = (path) => {
  const p = path.split('?')[0];
  if (p === '/' || p === '') return 'home';
  const seg = p.split('/').filter(Boolean);
  if (seg[0].endsWith('.php')) return seg[0];                 // static pages and scripts: each is its own template
  return seg.length > 1 ? seg[0] : seg[0] + '-index';
};
async function discoverPublic(page, max) {
  const fixed = ['/', '/search?q=police', '/search?q=zzzzqq-no-result', '/page-does-not-exist', '/sitemap/', '/live/', '/web-stories/', '/article/', '/category/', '/tag/'];
  const queue = [...(args.pages ? args.pages.split(',') : fixed)];
  const seen = new Set(), perTmpl = {}, out = [];
  while (queue.length && out.length < max) {
    const u = queue.shift();
    if (seen.has(u)) continue; seen.add(u);
    const t = tmpl(u);
    if ((perTmpl[t] || 0) >= (t === 'article' ? 4 : 3) && !fixed.includes(u)) continue;
    perTmpl[t] = (perTmpl[t] || 0) + 1;
    out.push(u);
    if (args.pages) continue;
    try { await page.goto(BASE + u, { waitUntil: 'domcontentloaded', timeout: 30000 }); } catch { continue; }
    const links = await page.$$eval('a[href]', as => as.map(a => a.href));
    for (const l of links) {
      let x; try { x = new URL(l); } catch { continue; }
      if (x.origin !== ORIGIN || /^\/(admin|api|feed|assets)\b|\.(xml|json|txt|jpg|png|webp|pdf|zip)$|^\/(share|like|newsletter|comment-action)\.php/.test(x.pathname)) continue;
      const v = x.pathname + (x.pathname === '/search' || x.pathname.startsWith('/search') ? x.search : '');
      if (!seen.has(v) && !queue.includes(v)) queue.push(v);
    }
  }
  return out;
}
const UNSAFE = /logout|delete|(?<!media-)trash|empty|purge|export|download|restore|toggle|approve|reject|publish|revoke|[?&]action=|[?&]do=|[?&]run=|media-file\.php|backups-api|-api\.php/i;
async function discoverAdmin(page, max) {
  const queue = ['/admin/index.php'], seen = new Set(), perPath = {}, out = [];
  while (queue.length && out.length < max) {
    const u = queue.shift();
    if (seen.has(u)) continue; seen.add(u);
    const path = u.split('?')[0];
    if ((perPath[path] || 0) >= 5) continue;                 // a few variants per screen (tabs, filters), not every row
    perPath[path] = (perPath[path] || 0) + 1;
    try {
      const r = await page.goto(ORIGIN + u, { waitUntil: 'domcontentloaded', timeout: 30000 });
      if (!r || r.status() >= 400 || !(r.headers()['content-type'] || '').includes('text/html') || !page.url().includes('/admin/')) continue;
    } catch { continue; }
    out.push(u);
    const links = await page.$$eval('a[href]', as => as.map(a => a.href));
    for (const l of links) {
      let x; try { x = new URL(l); } catch { continue; }
      if (x.origin !== ORIGIN || !x.pathname.startsWith('/admin/') || UNSAFE.test(x.pathname + x.search) || x.pathname.endsWith('/admin/') && x.search === '') continue;
      x.searchParams.delete('page'); x.searchParams.delete('per_page'); x.searchParams.delete('_');
      const v = x.pathname + (x.search ? '?' + x.searchParams.toString() : '');
      if (!seen.has(v) && !queue.includes(v)) queue.push(v);
    }
  }
  return out;
}

/* ------------------------------------------------------------------ the checks, in the page */
function inspect(touch) {
  const vw = document.documentElement.clientWidth;
  const out = { overflow: document.documentElement.scrollWidth - vw, offenders: [], overlap: [], clipped: [], target: [], tiny: [], media: [] };
  const name = el => el.tagName.toLowerCase() + (el.id ? '#' + el.id : '') + (typeof el.className === 'string' && el.className.trim() ? '.' + el.className.trim().split(/\s+/).slice(0, 3).join('.') : '');
  const csCache = new Map();
  const cs = el => { let c = csCache.get(el); if (!c) { c = getComputedStyle(el); csCache.set(el, c); } return c; };
  const hidden = el => {
    // checkVisibility() also covers content-visibility, closed <details> and display:contents edge cases
    if (el.checkVisibility && !el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true })) return true;
    for (let p = el; p && p !== document.documentElement; p = p.parentElement) {
      const c = cs(p);
      if (c.visibility === 'hidden' || c.display === 'none' || p.inert || p.getAttribute('aria-hidden') === 'true' || c.opacity === '0' || p.hidden) return true;
      if (p.tagName === 'DIALOG' && !p.open) return true;
    }
    return false;
  };
  const scrollBox = el => {                                  // inside a box that scrolls or clips sideways on purpose
    for (let p = el.parentElement; p && p !== document.body && p !== document.documentElement; p = p.parentElement) {
      const ox = cs(p).overflowX;
      if (ox === 'auto' || ox === 'scroll' || ox === 'hidden' || ox === 'clip') return p;
    }
    return null;
  };
  const skip = el => el.closest('.sr-only,.visually-hidden,.skip-link,script,style,noscript,template,.se-canvas,.se-pages,.jodit-wysiwyg,.cm-editor');
  const all = Array.from(document.body.querySelectorAll('*'));
  // ---- overflow offenders
  const bad = new Set();
  for (const el of all) {
    const rc = el.getBoundingClientRect();
    if (rc.width === 0 || rc.height === 0) continue;
    if (rc.right > vw + 1 || rc.left < -1) {
      const c = cs(el);
      if (c.position === 'fixed' && (rc.right <= 0 || rc.left >= vw)) continue;
      if (skip(el) || scrollBox(el) || hidden(el)) continue;
      bad.add(el);
    }
  }
  for (const el of bad) {
    let top = true;
    for (let p = el.parentElement; p; p = p.parentElement) { if (bad.has(p)) { top = false; break; } }
    if (top) { const rc = el.getBoundingClientRect(); out.offenders.push(name(el) + ' [' + Math.round(rc.left) + '…' + Math.round(rc.right) + ']'); }
  }
  // ---- visible boxes of controls, headings, images
  const SEL = 'a[href],button,input:not([type=hidden]),select,textarea,label,h1,h2,h3,h4,img,video,iframe,[role=button],[role=tab],summary';
  const boxes = [];
  // the part of an element that can be seen: its box cut by every ancestor that clips (scroll boxes, overflow:hidden)
  const visibleRect = el => {
    let r = el.getBoundingClientRect(), l = r.left, t = r.top, rt = r.right, b = r.bottom;
    for (let p = el.parentElement; p && p !== document.body && p !== document.documentElement; p = p.parentElement) {
      const c = cs(p);
      if (c.overflowX === 'visible' && c.overflowY === 'visible') continue;
      const q = p.getBoundingClientRect();
      if (c.overflowX !== 'visible') { l = Math.max(l, q.left); rt = Math.min(rt, q.right); }
      if (c.overflowY !== 'visible') { t = Math.max(t, q.top); b = Math.min(b, q.bottom); }
      if (rt <= l || b <= t) return null;
    }
    return { left: l, top: t, right: rt, bottom: b, width: rt - l, height: b - t };
  };
  for (const el of document.body.querySelectorAll(SEL)) {
    if (skip(el) || hidden(el)) continue;
    const rc = visibleRect(el);
    if (!rc) continue;
    if (rc.width < 2 || rc.height < 2 || rc.bottom < 0 || rc.top > innerHeight * 6) continue;
    // a visually hidden native control under a styled label (custom checkboxes, file inputs)
    if (el.matches('input') && (parseFloat(cs(el).opacity) < 0.05 || cs(el).clipPath !== 'none' || rc.width <= 1)) continue;
    boxes.push({ el, rc, full: el.getBoundingClientRect(), fixed: cs(el).position === 'fixed' || !!el.closest('[style*="position: fixed"]') });
  }
  // ---- overlap: two boxes intersect by more than a few pixels, neither contains the other, not a label and its own control
  const inFlow = b => { for (let p = b.el; p && p !== document.body; p = p.parentElement) { const pos = cs(p).position; if (pos === 'fixed' || pos === 'sticky') return false; } return true; };
  const flow = boxes.filter(inFlow);
  for (let i = 0; i < flow.length; i++) {
    const a = flow[i];
    for (let j = i + 1; j < flow.length; j++) {
      const b = flow[j];
      if (b.rc.top > a.rc.bottom) continue;
      const x = Math.min(a.rc.right, b.rc.right) - Math.max(a.rc.left, b.rc.left);
      const y = Math.min(a.rc.bottom, b.rc.bottom) - Math.max(a.rc.top, b.rc.top);
      if (x <= 8 || y <= 8) continue;                       // line boxes of stacked text touch by a few px
      if (a.el.contains(b.el) || b.el.contains(a.el)) continue;
      // inline elements in running text cannot overlap each other; a box around a link that wraps over two lines does
      if (cs(a.el).display === 'inline' && cs(b.el).display === 'inline') continue;
      const lab = (l, c) => l.tagName === 'LABEL' && (l.control === c || l.contains(c));
      if (lab(a.el, b.el) || lab(b.el, a.el)) continue;
      // an image under its own card link / caption overlay, or a badge stacked on purpose over a media box
      const pa = a.el.closest('a,button,label,figure,[class*="card"],[class*="thumb"],[class*="media"]'), pb = b.el.closest('a,button,label,figure,[class*="card"],[class*="thumb"],[class*="media"]');
      if (pa && pa === pb) continue;
      if ((cs(a.el).position === 'absolute' || cs(b.el).position === 'absolute') && (a.el.matches('img,video') || b.el.matches('img,video'))) continue;
      // an adornment placed on purpose over a field (show-password eye, clear button) in the same small wrapper
      const abs = cs(a.el).position === 'absolute' ? a.el : (cs(b.el).position === 'absolute' ? b.el : null);
      if (abs) {
        const other = abs === a.el ? b.el : a.el, ar = abs.getBoundingClientRect(), wrap = abs.parentElement;
        const adornment = ar.width <= 56 && ar.height <= 56 && other.matches('input,select,textarea');
        if (adornment && wrap && (wrap.contains(other) || (wrap.parentElement && wrap.parentElement.contains(other) && wrap.parentElement.childElementCount <= 4))) continue;
      }
      const area = x * y, small = Math.min(a.rc.width * a.rc.height, b.rc.width * b.rc.height);
      if (area < 0.08 * small) continue;                     // a 1-2 px touch of borders
      out.overlap.push(name(a.el) + ' × ' + name(b.el) + ' (' + Math.round(x) + 'x' + Math.round(y) + ')');
      if (!out.crop) out.crop = { x: Math.max(0, Math.min(a.rc.left, b.rc.left) - 30 + scrollX), y: Math.max(0, Math.min(a.rc.top, b.rc.top) - 30 + scrollY),
        w: Math.min(document.documentElement.clientWidth, Math.max(a.rc.right, b.rc.right) - Math.min(a.rc.left, b.rc.left) + 60), h: Math.max(a.rc.bottom, b.rc.bottom) - Math.min(a.rc.top, b.rc.top) + 60 };
      if (out.overlap.length > 12) break;
    }
    if (out.overlap.length > 12) break;
  }
  // ---- clipped text
  for (const el of all) {
    if (el.childElementCount > 3 || skip(el)) continue;
    const c = cs(el);
    const ox = c.overflowX, oy = c.overflowY;
    if (ox !== 'hidden' && ox !== 'clip' && oy !== 'hidden' && oy !== 'clip') continue;
    if (!el.textContent.trim() || hidden(el)) continue;
    if (c.textOverflow === 'ellipsis' || (c.webkitLineClamp && c.webkitLineClamp !== 'none') || el.matches('img,svg,video,iframe,canvas,textarea,select,input')) continue;
    const horiz = (ox === 'hidden' || ox === 'clip') && el.scrollWidth > el.clientWidth + 2;
    const vert = (oy === 'hidden' || oy === 'clip') && el.scrollHeight > el.clientHeight + 3 && c.height !== 'auto' && el.clientHeight > 0;
    if (horiz || vert) {
      // an intentional clip of a picture box, a scroller, or a collapsed panel animating open is not a text clip
      if (el.matches('[class*="thumb"],[class*="media"],[class*="img"],[class*="ticker"],[class*="marquee"],[class*="scroll"],[class*="rail"],[class*="carousel"]')) continue;
      // a window onto moving content (news ticker): something inside is animated
      if (Array.from(el.querySelectorAll('*')).slice(0, 50).some(d => cs(d).animationName !== 'none')) continue;
      const rc = el.getBoundingClientRect();
      if (rc.width < 4 || rc.height < 4) continue;
      out.clipped.push(name(el) + ' (' + (horiz ? el.scrollWidth + '>' + el.clientWidth + 'w' : el.scrollHeight + '>' + el.clientHeight + 'h') + ') "' + el.textContent.trim().replace(/\s+/g, ' ').slice(0, 30) + '"');
      if (out.clipped.length > 10) break;
    }
  }
  // ---- touch targets
  if (touch) {
    for (const b of boxes) {
      if (!b.el.matches('a[href],button,input,select,textarea,summary,[role=button],[role=tab]')) continue;
      if (b.el.matches('input[type=hidden]')) continue;
      let w = b.full.width, h = b.full.height;                   // the real size: a tab half scrolled out of a strip is not small
      for (const ps of ['::before', '::after']) {                // a transparent hit area drawn by a pseudo element counts
        const pc = getComputedStyle(b.el, ps);
        if (pc.content === 'none' || pc.position !== 'absolute') continue;
        w = Math.max(w, parseFloat(pc.width) || 0, parseFloat(pc.minWidth) || 0); h = Math.max(h, parseFloat(pc.height) || 0, parseFloat(pc.minHeight) || 0);
      }
      if (w >= 24 && h >= 24) continue;
      // links inside running text are exempt (WCAG 2.5.8 "inline"), as are controls with enough space around them
      if (b.el.matches('a') && cs(b.el).display === 'inline' && b.el.parentElement && /\S/.test(Array.from(b.el.parentElement.childNodes).filter(n => n !== b.el).map(n => n.textContent).join(''))) continue;
      if (b.el.matches('input[type=checkbox],input[type=radio]') && b.el.closest('label')) continue;   // the label is the target
      const cx = b.rc.left + w / 2, cy = b.rc.top + h / 2;
      const crowded = boxes.some(o => o !== b && o.el !== b.el && !o.el.contains(b.el) && !b.el.contains(o.el) && o.el.matches('a[href],button,input,select,[role=button]')
        && Math.hypot(Math.max(o.rc.left - cx, 0, cx - o.rc.right), Math.max(o.rc.top - cy, 0, cy - o.rc.bottom)) < 12);
      if (!crowded) continue;                                  // the 24 px circle around it is free (spacing exception)
      out.target.push(name(b.el) + ' ' + Math.round(w) + 'x' + Math.round(h) + (b.el.textContent.trim() ? ' "' + b.el.textContent.trim().slice(0, 20) + '"' : ''));
      if (out.target.length > 12) break;
    }
  }
  // ---- tiny text
  const tw = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
  const seen = new Set();
  for (let n; (n = tw.nextNode());) {
    if (!n.textContent.trim()) continue;
    const el = n.parentElement;
    if (!el || seen.has(el)) continue; seen.add(el);
    const fs = parseFloat(cs(el).fontSize);
    if (fs < 12 && !hidden(el) && !el.closest('.sr-only,.visually-hidden,script,style,noscript,code,pre,.se-n,.se-txt,.se-canvas,.se-pages,svg') && el.getBoundingClientRect().width > 0) out.tiny.push(name(el) + ' ' + fs + 'px "' + n.textContent.trim().slice(0, 30) + '"');
  }
  // ---- media
  for (const b of boxes) {
    if (!b.el.matches('img,video')) continue;
    const parent = b.el.parentElement;
    const pw = parent ? parent.getBoundingClientRect().width : vw;
    if (b.rc.width > pw + 2 && !scrollBox(b.el) && cs(b.el).position !== 'absolute') out.media.push(name(b.el) + ' wider than its box (' + Math.round(b.rc.width) + '>' + Math.round(pw) + ')');
    if (b.el.matches('img') && b.el.complete && b.el.naturalWidth > 0) {
      const fit = cs(b.el).objectFit;
      if (fit === 'fill' || fit === '') {
        const ra = b.rc.width / b.rc.height, rn = b.el.naturalWidth / b.el.naturalHeight;
        if (Math.abs(ra / rn - 1) > 0.04 && b.rc.width > 24) out.media.push(name(b.el) + ' stretched (' + ra.toFixed(2) + ' vs ' + rn.toFixed(2) + ')');
      }
    }
  }
  return out;
}

/* ------------------------------------------------------------------ run */
const browser = await puppeteer.launch({ executablePath: chrome, headless: 'new', args: ['--no-sandbox', '--disable-dev-shm-usage'] });
let page = await browser.newPage();
page.on('dialog', d => d.dismiss());
async function scan(url, label, vp) {
  try { await scanOnce(url, label, vp); }
  catch (e) {                                                  // a crashed or closed tab: report it, carry on in a new tab (same cookies)
    add(label, vp, 'error', String(e.message || e).slice(0, 140));
    try { await page.close(); } catch { /* already gone */ }
    page = await browser.newPage();
    page.on('dialog', d => d.dismiss());
  }
}
let lastUrl = '';
async function scanOnce(url, label, vp) {
  const errs = [];
  const offOrigin = t => { const u = (t.match(/https?:\/\/[^\s\u200b]+/) || [''])[0]; return u !== '' && !u.startsWith(ORIGIN); };
  const onErr = e => { const t = e.message || String(e); if (/Failed to load/.test(t) && (offOrigin(t) || /HTML(Video|Image)Element/.test(t))) return; errs.push(t); };
  const onCon = m => {
    if (m.type() !== 'error' || /favicon/.test(m.text())) return;
    const at = m.location()?.url || '';
    if (/status of 404/.test(m.text()) && (at === url || at === lastUrl)) return;     // the 404 page itself, or a late message from the page before
    // the AMP runtime reporting media it could not fetch from another host (failed off-origin requests are not counted either)
    if (/Failed to load/.test(m.text()) && (offOrigin(m.text()) || /HTML(Video|Image)Element/.test(m.text()))) return;
    if (/cdn\.ampproject\.org/.test(at) && /BACKGROUND-BLUR/.test(m.text())) return;
    errs.push(m.text().slice(0, 140) + (m.location()?.url ? ' (' + m.location().url.replace(ORIGIN, '') + ')' : ''));
  };
  const onFail = r => { const u = r.url(); if (u.startsWith(ORIGIN) && !/favicon/.test(u) && r.failure()?.errorText !== 'net::ERR_ABORTED') errs.push('request failed ' + u.replace(ORIGIN, '') + ' ' + (r.failure()?.errorText || '')); };
  page.on('pageerror', onErr); page.on('console', onCon); page.on('requestfailed', onFail);
  await page.setViewport({ width: vp.width, height: vp.height, deviceScaleFactor: vp.deviceScaleFactor || 1, isMobile: !!vp.isMobile, hasTouch: !!vp.hasTouch });
  try { await page.goto(url, { waitUntil: 'networkidle2', timeout: 45000 }); } catch (e) { add(label, vp, 'load', e.message.slice(0, 120)); }
  await new Promise(r => setTimeout(r, 250));
  let r;
  const amp = await page.evaluate(() => !!document.querySelector('amp-story')).catch(() => false);
  try { r = await page.evaluate(inspect, !!vp.hasTouch); } catch (e) { add(label, vp, 'error', e.message.slice(0, 160)); r = null; }
  if (r) {
    if (r.overflow > 1) add(label, vp, 'overflow', r.overflow + 'px');
    if (r.offenders.length) add(label, vp, 'offender', r.offenders.slice(0, 5).join(' | '));
    if (amp) { r.overlap = []; r.clipped = []; r.target = []; r.offenders = []; }   // the AMP story runtime's own UI
    if (r.overlap.length) add(label, vp, 'overlap', r.overlap.slice(0, 5).join(' | '));
    if (r.clipped.length) add(label, vp, 'clipped', r.clipped.slice(0, 4).join(' | '));
    if (r.target.length) add(label, vp, 'target', r.target.length + ': ' + r.target.slice(0, 5).join(' | '));
    if (r.tiny.length) add(label, vp, 'tiny', r.tiny.length + ': ' + r.tiny.slice(0, 3).join(' | '));
    if (r.media.length) add(label, vp, 'media', r.media.slice(0, 3).join(' | '));
  }
  if (errs.length) add(label, vp, 'js', [...new Set(errs)].slice(0, 3).join(' | '));
  if (args.crops && r && r.crop && r.overlap.length) {
    mkdirSync(args.crops, { recursive: true });
    const c = r.crop;
    await page.screenshot({ path: `${args.crops}/${label.replace(/[^a-z0-9]+/gi, '_').slice(0, 70)}-${vp.label.replace(/[^a-z0-9]+/gi, '_')}.png`, clip: { x: c.x, y: c.y, width: Math.max(40, Math.min(c.w, vp.width - c.x)), height: Math.min(Math.max(40, c.h), 600) }, captureBeyondViewport: true }).catch(() => {});
  }
  if (args.shots) { mkdirSync(args.shots, { recursive: true }); await page.screenshot({ path: `${args.shots}/${label.replace(/[^a-z0-9]+/gi, '_').slice(0, 80)}-${vp.label.replace(/[^a-z0-9]+/gi, '_')}.png` }); }
  page.off('pageerror', onErr); page.off('console', onCon); page.off('requestfailed', onFail);
  lastUrl = url;
}

/* --selftest: a page with one known fault of every kind (and one allowed pattern); every kind must be reported */
if ('selftest' in args) {
  const html = `<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>selftest</title></head><body style="margin:0;font:16px sans-serif">
<div style="width:500px;background:#eee">a 500 px box</div>
<div style="position:relative;height:60px"><button style="position:absolute;left:10px;top:10px;width:120px;height:40px">A</button><a href="#" style="position:absolute;left:40px;top:20px;display:block;width:120px;height:30px">B</a></div>
<div style="position:relative;width:300px"><input aria-label="x" style="width:100%;height:40px;box-sizing:border-box"><button style="position:absolute;right:4px;top:4px;width:32px;height:32px">eye</button></div>
<div style="width:120px;height:20px;overflow:hidden;white-space:nowrap">This label is cut off without an ellipsis</div>
<p style="font-size:10px">tiny text</p>
<div><a href="#" style="display:inline-block;width:14px;height:14px;background:#000"></a><a href="#" style="display:inline-block;width:14px;height:14px;background:#000;margin-left:2px"></a></div>
<div style="width:200px"><img alt="" src="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='190' height='100'/%3E" style="width:200px;height:200px"></div>
<script>console.error('selftest error')</script></body></html>`;
  await page.setViewport({ width: 375, height: 700, hasTouch: true, isMobile: true });
  const errs = [];
  page.on('console', m => m.type() === 'error' && errs.push(m.text()));
  await page.setContent(html, { waitUntil: 'load' });
  await new Promise(r => setTimeout(r, 200));
  const r = await page.evaluate(inspect, true);
  const got = { overflow: r.overflow > 1, offender: r.offenders.length > 0, overlap: r.overlap.length === 1, clipped: r.clipped.length > 0, target: r.target.length > 0, tiny: r.tiny.length > 0, media: r.media.length > 0, js: errs.length > 0 };
  const missed = Object.entries(got).filter(([, v]) => !v).map(([k]) => k);
  console.log(missed.length ? 'SELFTEST FAILED, not detected: ' + missed.join(', ') + (r.overlap.length > 1 ? ' (the field adornment was reported as an overlap)' : '') : 'selftest: all 8 kinds of fault detected, the field adornment allowed');
  await browser.close();
  process.exit(missed.length ? 1 : 0);
}

let pub = [], adm = [];
await page.setViewport({ width: 1280, height: 900 });
const saved = args['pages-file'] && existsSync(args['pages-file']) ? JSON.parse(readFileSync(args['pages-file'], 'utf8')) : null;
if (args.only !== 'admin') pub = saved ? saved.public : await discoverPublic(page, +(args['max-public'] || 60));
if (args.only !== 'public' && args.user) {
  await page.goto(BASE + '/admin/login.php');
  await page.type('input[name=identifier]', args.user); await page.type('input[name=password]', args.pass || '');
  await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
  adm = saved ? saved.admin : (args['admin-pages'] ? args['admin-pages'].split(',').map(p => '/admin/' + p) : await discoverAdmin(page, +(args['max-admin'] || 260)));
}
// --pages-file: the first run writes the page list, later runs (shards, re-runs after fixes) reuse exactly the same pages
if (args['pages-file'] && !saved) writeFileSync(args['pages-file'], JSON.stringify({ public: pub, admin: adm }, null, 1));
if ('discover-only' in args) { console.log(`pages: ${pub.length} public, ${adm.length} admin (written to ${args['pages-file']})`); await browser.close(); process.exit(0); }
console.log(`pages: ${pub.length} public, ${adm.length} admin; viewports: ${VIEWPORTS.length}`);
if ('list' in args) { console.log(pub.join('\n')); console.log(adm.join('\n')); }
for (const p of pub) for (const vp of VIEWPORTS) await scan(BASE + p, p, vp);
for (const p of adm) for (const vp of VIEWPORTS) await scan(ORIGIN + p, p, vp);
await browser.close();

const byKind = {};
for (const f of findings) { console.log(`${f.kind.padEnd(8)} ${f.page} @${f.vp}  ${f.detail}`); byKind[f.kind] = (byKind[f.kind] || 0) + 1; }
console.log('\n' + (findings.length ? Object.entries(byKind).map(([k, n]) => `${k}: ${n}`).join(', ') : 'No findings') + ` (${pub.length + adm.length} pages × ${VIEWPORTS.length} viewports)`);
if (args.json) writeFileSync(args.json, JSON.stringify({ pages: { public: pub, admin: adm }, viewports: VIEWPORTS.map(v => v.label), findings }, null, 1));
process.exit(findings.length ? 1 : 0);
