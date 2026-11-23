/* Mobile bottom navigation and footer: the bar sits on the bottom edge at full width, the footer runs under it with no
 * strip of page background, the footer's last line stays above it (also with a 34 px home-indicator inset), items are
 * 56 px and centred, the active item is marked, About / Stories / Contact / Home / Menu work, the bar stays put while
 * scrolling, no sideways scrolling, no console errors. Read-only; any copy of the site:
 *
 *   node bottom-nav.mjs [http://127.0.0.1:8188]
 */
import puppeteer from 'puppeteer-core';
const BASE = (process.argv[2] || 'http://127.0.0.1:8188').replace(/\/$/, '');
const pages = ['/', '/about-us.php', '/web-stories/', '/contact-us.php', '/page-does-not-exist', '/search?q=zzzzqq'];
const widths = [320, 360, 375, 390, 414, 430, 480, 600, 768];
const b = await puppeteer.launch({ executablePath: '/usr/bin/google-chrome', headless: 'new', args: ['--no-sandbox'] });
let pass = 0, fail = 0; const errs = [];
const ok = (c, m, d = '') => { c ? pass++ : (fail++, console.log('FAIL ' + m + ' ' + d)); };
for (const inset of [0, 34]) for (const w of widths) for (const path of pages) {
  const p = await b.newPage();
  p.on('pageerror', e => errs.push(path + ': ' + e.message));
  p.on('console', m => { if (m.type() === 'error' && !(path === '/page-does-not-exist' && /status of 404/.test(m.text()))) errs.push(path + ': ' + m.text()); });
  await p.setViewport({ width: w, height: 760, deviceScaleFactor: 1 });
  await p.goto(BASE + path, { waitUntil: 'networkidle2' });
  if (inset) {
    // Chrome on a desktop reports env(safe-area-inset-bottom) as 0: stand in a 34 px home-indicator area (iPhone) where the CSS reads it
    await p.addStyleTag({ content: `:root{--bnav-space:calc(var(--bnav-h) + var(--bw) + ${inset}px)!important} .bottom-nav{padding-bottom:${inset}px!important}` });
  }
  await p.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
  await new Promise(r => setTimeout(r, 250));
  const m = await p.evaluate(() => {
    const f = document.querySelector('.site-footer'), n = document.querySelector('.bottom-nav');
    const nr = n.getBoundingClientRect(), fr = f.getBoundingClientRect();
    const last = [...document.querySelectorAll('.ft-bottom-in > *')].map(e => e.getBoundingClientRect().bottom);
    const below = document.elementFromPoint(innerWidth / 2, nr.top - 1);
    const links = [...n.querySelectorAll('a')].map(a => { const r = a.getBoundingClientRect(); const ic = a.querySelector('svg, .icon').getBoundingClientRect(); const sp = a.querySelector('span').getBoundingClientRect();
      return { h: r.height, cx: Math.abs((ic.left + ic.right) / 2 - (r.left + r.right) / 2), sx: Math.abs((sp.left + sp.right) / 2 - (r.left + r.right) / 2), top: ic.top - r.top, bot: r.bottom - sp.bottom, href: a.getAttribute('href'), active: a.classList.contains('active') }; });
    return { vh: innerHeight, vw: innerWidth, navTop: nr.top, navBottom: nr.bottom, navLeft: nr.left, navW: nr.width, footerBottom: fr.bottom, lastBottom: Math.max(...last),
      aboveIsFooter: !!below && !!below.closest('.site-footer'), over: document.documentElement.scrollWidth - innerWidth, links,
      afterFooter: document.documentElement.scrollHeight - (fr.bottom + scrollY) };
  });
  const tag = `${w}${inset ? '+inset' : ''} ${path}`;
  ok(Math.abs(m.navBottom - m.vh) < 0.01, 'bar on the bottom edge', tag);
  ok(m.navLeft === 0 && Math.abs(m.navW - m.vw) < 0.01, 'bar full width', tag);
  ok(m.aboveIsFooter, 'the row just above the bar is footer (no page background strip)', tag);
  ok(m.lastBottom <= m.navTop + 0.01, 'footer content clear of the bar', `${tag} last ${m.lastBottom} bar ${m.navTop}`);
  ok(m.afterFooter < 1, 'nothing after the footer', `${tag} ${m.afterFooter}`);
  ok(m.over <= 0, 'no horizontal scroll', tag);
  ok(m.links.length === 5 && m.links.every(l => Math.abs(l.h - 56) < 0.01 && l.cx < 1 && l.sx < 1 && Math.abs(l.top - m.links[0].top) < 0.5), 'items 56 px, centred, aligned', tag + ' ' + JSON.stringify(m.links[0]));
  if (inset) ok(Math.abs(m.navBottom - m.navTop - (57 + inset)) < 0.01, 'bar grows by the inset, links stay above it', tag);
  const want = { '/about-us.php': 'about-us.php', '/web-stories/': 'web-stories/', '/web-story/kriti-sanon-photo-diary': 'web-stories/', '/contact-us.php': 'contact-us.php', '/': '' }[path];
  if (want !== undefined) ok(m.links.filter(l => l.active).length === 1 && m.links.find(l => l.active).href.endsWith(want), 'active item', tag);
  await p.close();
}
// navigation works: click About, Stories, Contact, Home and Menu at 390
const p = await b.newPage(); await p.setViewport({ width: 390, height: 760 });
await p.goto(BASE + '/', { waitUntil: 'networkidle2' });
for (const [label, path] of [['About', '/about-us.php'], ['Stories', '/web-stories/'], ['Contact', '/contact-us.php'], ['Home', '/']]) {
  const a = await p.evaluateHandle(l => [...document.querySelectorAll('.bottom-nav a')].find(x => x.textContent.trim() === l), label);
  const [resp] = await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle2' }), a.click()]);
  ok(resp.status() === 200 && new URL(p.url()).pathname === path, 'tap ' + label, p.url() + ' ' + resp.status());
}
await p.click('#bnMenu'); await new Promise(r => setTimeout(r, 400));
ok(await p.evaluate(() => { const d = document.getElementById('drawer'); return !!d && (d.classList.contains('open') || d.getAttribute('aria-hidden') === 'false' || d.hasAttribute('open') || getComputedStyle(d).visibility === 'visible'); }), 'Menu opens the drawer');
// scrolling: the bar does not move
const tops = [];
for (const y of [0, 800, 3000, 99999]) { await p.evaluate(y => scrollTo(0, y), y); await new Promise(r => setTimeout(r, 100)); tops.push(await p.$eval('.bottom-nav', n => n.getBoundingClientRect().top)); }
ok(new Set(tops).size === 1, 'bar stays fixed while scrolling', tops.join(','));
ok(errs.length === 0, 'no console errors', errs.slice(0, 3).join(' | '));
await b.close();
console.log(`${fail === 0 ? 'PASSED' : 'FAILED'}: ${pass} passed, ${fail} failed`);
process.exit(fail === 0 ? 0 : 1);
