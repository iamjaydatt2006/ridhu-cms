// Ridhu CMS accessibility audit: axe-core (WCAG 2.0/2.1/2.2 A + AA rules) on every public
// and admin template, plus checks axe does not make: one <main>, heading order, skip link,
// focus visibility on every focusable element, and keyboard behaviour of the menus/dialogs.
//
//   cd tools/a11y && npm install && node audit.mjs http://127.0.0.1:8099 [--user=… --pass=…] [--widths=1280,390] [--only=public|admin]
//
// Exit 1 when axe reports serious/critical violations or a custom check fails.
// Automated results are only part of an accessibility review; see docs/ACCESSIBILITY.md.
import { get as httpGet } from 'node:http';
const status = url => new Promise(res => { const r = httpGet(url, { agent: false, headers: { Connection: 'close' } }, x => { x.resume(); res(x.statusCode); }); r.on('error', () => res(0)); r.setTimeout(15000, () => { r.destroy(); res(0); }); });
import puppeteer from 'puppeteer-core';
import { readFileSync, existsSync } from 'node:fs';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const axeSource = readFileSync(require.resolve('axe-core/axe.min.js'), 'utf8');
// split on the first "=" only, so URLs with query strings ("/sitemap/?file=post-sitemap.xml") survive
const args = Object.fromEntries(process.argv.slice(3).map(a => { const s = a.replace(/^--/, ''); const i = s.indexOf('='); return i < 0 ? [s, ''] : [s.slice(0, i), s.slice(i + 1)]; }));
const BASE = (process.argv[2] || 'http://127.0.0.1:8099').replace(/\/$/, '');
const widths = (args.widths || '1280,390').split(',').map(Number);
const chrome = args.chrome || ['/usr/bin/google-chrome', '/usr/bin/google-chrome-stable', '/usr/bin/chromium', '/usr/bin/chromium-browser'].find(existsSync);

const PUBLIC = (args.public || [
  '/', '/article/spiritual-guru-nanak-jayanti-gurpurab-2026', '/category/sports', '/tag/as', '/author/admin', '/search?q=police', '/search?q=zzzzqq', '/web-stories.php',
  '/web-story/kriti-sanon-photo-diary', '/about-us.php', '/contact-us.php', '/advertise.php', '/privacy-policy.php',
  '/terms-of-use.php', '/cookie-policy.php', '/disclaimer.php', '/page-does-not-exist', '/sitemap/', '/sitemap/?file=image-sitemap.xml',
  '/article/', '/article/?page=2', '/category/', '/tag/',
].join(',')).split(',');
const ADMIN = (args.admin || [
  'index.php', 'articles.php', 'article-edit.php', 'article-edit.php?id=45', 'verify-news.php', 'categories.php', 'tags.php',
  'web-stories.php', 'web-story-edit.php', 'web-story-edit.php?id=4', 'comments.php', 'messages.php', 'push.php', 'media.php',
  'ads.php', 'reporters.php', 'reporter-edit.php', 'reporter-edit.php?id=24', 'author-view.php?id=24', 'permissions.php', 'pages.php',
  'pages.php?edit=about-us', 'profile.php', 'settings.php', 'live-tv.php', 'appearance.php', 'appearance.php?tab=home', 'appearance.php?tab=nav',
  'seo.php', 'seo.php?tab=sitemaps', 'seo.php?tab=robots', 'seo.php?tab=feeds', 'seo.php?tab=canonical', 'seo.php?tab=validation', 'seo.php?tab=logs',
  'help-google-analytics.php', 'help-youtube-api.php',
  'media.php?view=list', 'media-trash.php', 'media-galleries.php', 'media-galleries.php?new=1', 'media-settings.php',
  'system.php', 'system.php?tab=cache', 'system.php?tab=logs', 'hosting.php', 'navigation.php', 'seo-audit.php', 'seo-redirects.php', 'seo-schema.php', 'seo-schema.php?url=%2F',
].join(',')).split(',');

/** Checks that run in the page. */
function pageChecks() {
  const out = [];
  // An AMP Web Story is a full-screen player: no page landmarks, skip link or heading outline apply, and the
  // AMP runtime sets the viewport itself. Its text and images are still checked by axe; it is validated as AMP separately.
  if (document.querySelector('amp-story')) { return out; }
  const vis = el => { const r = el.getBoundingClientRect(), cs = getComputedStyle(el); return r.width > 0 && r.height > 0 && cs.visibility !== 'hidden' && cs.display !== 'none'; };
  const mains = document.querySelectorAll('main, [role=main]');
  if (mains.length !== 1) out.push(`expected exactly one <main>, found ${mains.length}`);
  const h1 = [...document.querySelectorAll('h1')];
  if (h1.length === 0 && !document.querySelector('.ws-player, .auth-card')) out.push('no <h1>');
  if (h1.length > 1) out.push(`${h1.length} <h1> elements: ${h1.map(h => h.textContent.trim().slice(0, 30)).join(' | ')}`);
  let prev = 0;
  for (const h of document.querySelectorAll('h1,h2,h3,h4,h5,h6')) {
    if (h.closest('[hidden], template, .jodit-wysiwyg, .dyn-article-body, .prose, .page-body')) continue;
    const lvl = +h.tagName[1];
    if (prev && lvl > prev + 1) out.push(`heading level skipped: h${prev} → h${lvl} “${h.textContent.trim().slice(0, 40)}”`);
    prev = lvl;
  }
  const skip = document.querySelector('a[href="#main-content"], a[href="#main"], a.skip-link');
  if (!skip) out.push('no skip link');
  else { const t = document.querySelector(skip.getAttribute('href')); if (!t) out.push('skip link target missing'); }
  // every visible focusable element must get a visible focus indicator
  const focusables = [...document.querySelectorAll('a[href], button:not([disabled]), input:not([type=hidden]):not([disabled]), select, textarea, [tabindex]:not([tabindex="-1"])')]
    .filter(el => vis(el) && !el.closest('.jodit-container, .cm-editor'));
  let noFocus = [];
  for (const el of focusables.slice(0, 120)) {
    const before = getComputedStyle(el), b = { o: before.outlineStyle + before.outlineWidth, s: before.boxShadow, bc: before.borderColor, bg: before.backgroundColor, c: before.color, td: before.textDecorationLine };
    el.focus({ preventScroll: true });
    if (document.activeElement !== el) continue;
    const a = getComputedStyle(el);
    const changed = (a.outlineStyle !== 'none' && parseFloat(a.outlineWidth) > 0) || a.boxShadow !== b.s || a.borderColor !== b.bc || a.backgroundColor !== b.bg || a.textDecorationLine !== b.td;
    if (!changed) noFocus.push((el.tagName + '.' + (el.className || '').toString().split(' ')[0] + ' ' + (el.textContent || el.getAttribute('aria-label') || el.name || '').trim().slice(0, 25)));
    el.blur();
  }
  // WCAG 1.4.11: the border of a text field / select / textarea must have 3:1 contrast with its background
  const rgb = c => (c.match(/[\d.]+/g) || []).slice(0, 4).map(Number);
  const lum = ([r, g, b]) => [r, g, b].map(v => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; }).reduce((s, v, i) => s + v * [0.2126, 0.7152, 0.0722][i], 0);
  const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };
  const bgOf = el => { for (let e = el; e; e = e.parentElement) { const c = rgb(getComputedStyle(e).backgroundColor); if (c.length === 3 || (c.length === 4 && c[3] > 0.9)) return c; } return [255, 255, 255]; };
  const weak = [...document.querySelectorAll('input:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=file]):not([type=submit]):not([type=button]):not([type=range]):not([type=color]), select, textarea')]
    .filter(el => vis(el) && !el.closest('.jodit-container, .cm-editor, .hp-field'))
    .filter(el => { const cs = getComputedStyle(el); if (parseFloat(cs.borderTopWidth) < 1) return false; const bc = rgb(cs.borderTopColor); return ratio(bc, el.matches('input, select, textarea') ? (rgb(cs.backgroundColor).length ? rgb(cs.backgroundColor).slice(0, 3) : bgOf(el)) : bgOf(el)) < 3; });
  if (weak.length) out.push(`${weak.length} form field(s) with a border under 3:1 contrast: ${weak.slice(0, 5).map(e => e.tagName + '#' + (e.id || e.name)).join(', ')}`);
  if (noFocus.length) out.push(`${noFocus.length} element(s) without a visible focus style: ${noFocus.slice(0, 6).join('; ')}`);
  return out;
}

async function axe(page) {
  await page.evaluate(axeSource);
  return page.evaluate(async () => {
    const r = await window.axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] },
      rules: { region: { enabled: true }, 'color-contrast': { enabled: true }, 'meta-viewport': { enabled: !document.querySelector('amp-story') } } });
    // nodes drawn by the AMP story runtime (Google's script from cdn.ampproject.org: i-amphtml-* elements and its canvas)
    // are not this site's markup and cannot be changed here: reported separately as third-party, not counted as ours
    const third = n => n.target.some(t => /i-amphtml-|^canvas$/.test(String(t))) && !!document.querySelector('amp-story');
    return r.violations.flatMap(v => {
      const own = v.nodes.filter(n => !third(n)), ext = v.nodes.filter(third);
      const pack = (nodes, tp) => ({ id: v.id, impact: v.impact, help: v.help, thirdParty: tp, nodes: nodes.slice(0, 5).map(n => n.target.join(' ') + (n.failureSummary ? ' :: ' + n.failureSummary.split('\n').slice(1, 2).join('').trim() : '')), count: nodes.length });
      return [...(own.length ? [pack(own, false)] : []), ...(ext.length ? [pack(ext, true)] : [])];
    });
  });
}

(async () => {
  const browser = await puppeteer.launch({ executablePath: chrome, args: ['--no-sandbox'], headless: 'new' });
  const page = await browser.newPage();
  const jsErrors = [];
  page.on('pageerror', e => jsErrors.push(page.url() + ' :: ' + e.message));
  let serious = 0, custom = 0, thirdParty = 0;
  const summary = {};
  const run = async (label, url) => {
    for (const w of widths) {
      await page.setViewport({ width: w, height: 900 });
      const resp = await page.goto(url, { waitUntil: 'load', timeout: 45000 }).catch(e => null);
      await new Promise(r => setTimeout(r, 600));
      const v = await axe(page);
      const c = await page.evaluate(pageChecks);
      for (const x of v) {
        summary[x.id] = summary[x.id] || { impact: x.impact, help: x.help, pages: new Set(), nodes: 0 };
        summary[x.id].pages.add(label); summary[x.id].nodes += x.count;
        if (x.thirdParty) { thirdParty++; continue; }
        if (x.impact === 'serious' || x.impact === 'critical') serious++;
      }
      custom += c.length;
      if (v.length || c.length) {
        console.log(`\n${label} @${w}${resp && resp.status() >= 400 ? ' (HTTP ' + resp.status() + ')' : ''}`);
        for (const x of v) console.log(`  axe ${(x.thirdParty ? 'AMP-runtime ' : '') + x.impact.padEnd(8)} ${x.id} (${x.count}) — ${x.help}\n      ${x.nodes.join('\n      ')}`);
        for (const x of c) console.log(`  check    ${x}`);
      }
    }
  };
  if (args.only !== 'admin') for (const p of PUBLIC) {
    if ('skip-missing' in args && p !== '/page-does-not-exist' && (await status(BASE + p)) === 404) { console.log('skip (404 on this site): ' + p); continue; }
    await run(p, BASE + p);
  }
  if (args.only !== 'public' && args.user) {
    await page.goto(BASE + '/admin/login.php');
    await run('admin/login.php', BASE + '/admin/login.php');
    await run('admin/forgot-password.php', BASE + '/admin/forgot-password.php');
    await run('admin/reset-password.php', BASE + '/admin/reset-password.php?token=' + '0'.repeat(64));   // the "link expired" page
    await page.goto(BASE + '/admin/login.php');
    await page.type('input[name=identifier]', args.user); await page.type('input[name=password]', args.pass || '');
    await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
    for (const p of ADMIN) await run('admin/' + p, BASE + '/admin/' + p);
  }
  console.log('\n=== Summary (rule: pages, nodes) ===');
  for (const [id, s] of Object.entries(summary).sort((a, b) => b[1].nodes - a[1].nodes)) console.log(`${s.impact.padEnd(8)} ${id}: ${s.pages.size} pages, ${s.nodes} nodes — ${s.help}`);
  console.log(`serious/critical axe findings: ${serious}; custom check findings: ${custom}; JS errors: ${jsErrors.length}` + (thirdParty ? `; in the AMP story runtime (third-party, not counted): ${thirdParty}` : ''));
  jsErrors.slice(0, 10).forEach(e => console.log('  JS ' + e));
  await browser.close();
  process.exit(serious || custom || jsErrors.length ? 1 : 0);
})();
