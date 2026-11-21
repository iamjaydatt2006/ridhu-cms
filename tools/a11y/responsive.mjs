/* Responsive layout check for the public site and the admin panel.
 *
 *   node responsive.mjs http://127.0.0.1:8099 [--user=… --pass=…] [--only=public|admin] [--widths=320x568,390x844]
 *                       [--public=/a,/b] [--admin=index.php,…] [--shots=/tmp/dir]
 *
 * For every page and viewport it reports:
 *   overflow   the page scrolls sideways (documentElement.scrollWidth > viewport)
 *   offender   the outermost visible elements that stick out of the viewport and are not inside a scroll box
 *              (tables inside .tbl-wrap, carousels with overflow-x:auto are fine)
 *   tiny       visible text under 12px (except the web story editor's page miniatures, .se-n / .se-txt, which are scaled previews)
 *   js         console errors and page errors
 * Exit 1 when anything is found. --shots saves a screenshot per page and viewport.
 */
import puppeteer from 'puppeteer-core';
import { existsSync, mkdirSync } from 'fs';

const args = Object.fromEntries(process.argv.slice(3).map(a => { const s = a.replace(/^--/, ''); const i = s.indexOf('='); return i < 0 ? [s, ''] : [s.slice(0, i), s.slice(i + 1)]; }));
const BASE = (process.argv[2] || 'http://127.0.0.1:8099').replace(/\/$/, '');
const VIEWPORTS = (args.widths || '320x568,375x667,390x844,425x800,430x932,768x1024,1024x768,1280x720,1440x900,1920x1080')
  .split(',').map(v => { const [w, h] = v.split('x').map(Number); return { width: w, height: h || 900 }; });
const chrome = ['/usr/bin/google-chrome', '/usr/bin/google-chrome-stable', '/usr/bin/chromium'].find(existsSync);
const PUBLIC = (args.public || '/,/article/delhi-yamuna-cleaning-60-percent-complete-minister-claim,/category/agra,/tag/crime,/search?q=police,/search?q=zzzzqq,/author/admin,/web-stories.php,/about-us.php,/contact-us.php,/page-does-not-exist,/sitemap/,/live/').split(',');
const ADMIN = (args.admin || [
  'index.php', 'articles.php', 'article-edit.php', 'article-edit.php?id=70', 'verify-news.php', 'categories.php', 'tags.php',
  'web-stories.php', 'web-story-edit.php', 'live-blogs.php', 'live-blogs.php?tab=settings', 'editorial-teams.php', 'editorial-teams.php?new=1', 'live-tv.php', 'comments.php', 'messages.php',
  'push.php', 'push-compose.php', 'push-history.php', 'push-history.php?id=4', 'push-templates.php', 'push-subscribers.php', 'push-settings.php', 'push-branding.php',
  'media.php', 'media.php?view=list', 'media-item.php?id=94', 'media-editor.php?id=94', 'media-galleries.php', 'media-trash.php', 'media-settings.php',
  'ads.php', 'reporters.php', 'author-view.php?id=24', 'author-view.php?id=49', 'reporter-edit.php', 'permissions.php', 'pages.php', 'pages.php?edit=about-us', 'profile.php', 'settings.php',
  'appearance.php', 'appearance.php?tab=home', 'appearance.php?tab=nav', 'seo.php', 'seo.php?tab=sitemaps', 'seo.php?tab=robots', 'seo.php?tab=feeds',
  'seo.php?tab=canonical', 'seo-redirects.php', 'seo-schema.php', 'seo-audit.php', 'seo-analyzer.php', 'error-pages.php', 'backups.php', 'system.php',
  'help-google-analytics.php', 'help-youtube-api.php',
].join(',')).split(',');

const findings = [];
const add = (page, vp, kind, detail) => findings.push({ page, vp: vp.width + 'x' + vp.height, kind, detail });

async function scan(page, url, label, vp) {
  const errs = [];
  const onErr = e => errs.push(e.message || String(e));
  const onCon = m => {
    if (m.type() !== 'error' || /favicon|Failed to load resource: net::ERR_/.test(m.text())) return;
    if (/status of 404/.test(m.text()) && (m.location()?.url || '') === url) return;          // the 404 page itself
    errs.push(m.text() + (m.location()?.url ? ' (' + m.location().url + ')' : ''));
  };
  page.on('pageerror', onErr); page.on('console', onCon);
  await page.setViewport(vp);
  try { await page.goto(url, { waitUntil: 'networkidle2', timeout: 45000 }); } catch (e) { add(label, vp, 'load', e.message); }
  await new Promise(r => setTimeout(r, 300));
  const r = await page.evaluate(() => {
    const vw = document.documentElement.clientWidth;
    const out = { overflow: document.documentElement.scrollWidth - vw, offenders: [], tiny: [] };
    const clipped = el => {                                  // inside a box that scrolls or clips sideways
      for (let p = el.parentElement; p && p !== document.body && p !== document.documentElement; p = p.parentElement) {
        const ox = getComputedStyle(p).overflowX;
        if (ox === 'auto' || ox === 'scroll' || ox === 'hidden' || ox === 'clip') return true;
      }
      return false;
    };
    const hidden = el => {
      for (let p = el; p; p = p.parentElement) {
        const cs = getComputedStyle(p);
        if (cs.visibility === 'hidden' || cs.display === 'none' || p.inert || p.getAttribute('aria-hidden') === 'true' || cs.opacity === '0') return true;
      }
      return false;
    };
    const name = el => el.tagName.toLowerCase() + (el.id ? '#' + el.id : '') + (typeof el.className === 'string' && el.className.trim() ? '.' + el.className.trim().split(/\s+/).slice(0, 3).join('.') : '');
    const all = document.body.querySelectorAll('*');
    const bad = new Set();
    for (const el of all) {
      const rc = el.getBoundingClientRect();
      if (rc.width === 0 || rc.height === 0) continue;
      if (rc.right > vw + 1 || rc.left < -1) {
        const cs = getComputedStyle(el);
        if (cs.position === 'fixed' && (rc.right <= 0 || rc.left >= vw)) continue;          // an off-canvas drawer, closed
        if (el.closest('.sr-only,.visually-hidden,.skip-link')) continue;
        if (clipped(el) || hidden(el)) continue;
        bad.add(el);
      }
    }
    for (const el of bad) {
      let p = el.parentElement, top = true;
      for (; p; p = p.parentElement) { if (bad.has(p)) { top = false; break; } }
      if (top) { const rc = el.getBoundingClientRect(); out.offenders.push(name(el) + ' [' + Math.round(rc.left) + '…' + Math.round(rc.right) + ']'); }
    }
    const tw = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    const seen = new Set();
    for (let n; (n = tw.nextNode());) {
      if (!n.textContent.trim()) continue;
      const el = n.parentElement;
      if (!el || seen.has(el)) continue; seen.add(el);
      const fs = parseFloat(getComputedStyle(el).fontSize);
      if (fs < 12 && !hidden(el) && !el.closest('.sr-only,.visually-hidden,script,style,noscript,code,pre,.se-n,.se-txt') && el.getBoundingClientRect().width > 0) out.tiny.push(name(el) + ' ' + fs + 'px "' + n.textContent.trim().slice(0, 30) + '"');
    }
    return out;
  });
  if (r.overflow > 1) add(label, vp, 'overflow', r.overflow + 'px');
  if (r.offenders.length) add(label, vp, 'offender', r.offenders.slice(0, 6).join(' | '));
  if (r.tiny.length) add(label, vp, 'tiny', r.tiny.length + ': ' + r.tiny.slice(0, 4).join(' | '));
  if (errs.length) add(label, vp, 'js', errs.slice(0, 3).join(' | '));
  if (args.shots) { mkdirSync(args.shots, { recursive: true }); await page.screenshot({ path: `${args.shots}/${label.replace(/[^a-z0-9]+/gi, '_')}-${vp.width}.png` }); }
  page.off('pageerror', onErr); page.off('console', onCon);
}

const browser = await puppeteer.launch({ executablePath: chrome, headless: 'new', args: ['--no-sandbox'] });
const page = await browser.newPage();
page.on('dialog', d => d.dismiss());
if (args.only !== 'admin') for (const p of PUBLIC) for (const vp of VIEWPORTS) await scan(page, BASE + p, p, vp);
if (args.only !== 'public' && args.user) {
  await page.setViewport({ width: 1280, height: 900 });
  await page.goto(BASE + '/admin/login.php');
  await page.type('input[name=identifier]', args.user); await page.type('input[name=password]', args.pass || '');
  await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
  for (const p of ADMIN) for (const vp of VIEWPORTS) await scan(page, BASE + '/admin/' + p, 'admin/' + p, vp);
}
await browser.close();
const byKind = {};
for (const f of findings) { console.log(`${f.kind.padEnd(8)} ${f.page} @${f.vp}  ${f.detail}`); byKind[f.kind] = (byKind[f.kind] || 0) + 1; }
console.log('\n' + (findings.length ? Object.entries(byKind).map(([k, n]) => `${k}: ${n}`).join(', ') : 'No findings') + ` (${(args.only === 'admin' ? 0 : PUBLIC.length) + (args.only === 'public' ? 0 : ADMIN.length)} pages × ${VIEWPORTS.length} viewports)`);
process.exit(findings.length ? 1 : 0);
