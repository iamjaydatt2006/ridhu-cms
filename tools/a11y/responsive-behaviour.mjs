/* Responsive behaviour checks (what the layout scan cannot see): drawers, dropdowns, modals, selection, bulk bar.
 *
 *   node responsive-behaviour.mjs http://127.0.0.1:8099 --user=… --pass=…
 *
 * Admin: the drawer on phones and tablets (opens, backdrop, background does not scroll, Escape closes and returns
 * focus, Tab stays inside, a link closes it), the rail on laptops (content gets wider), the account menu inside the
 * viewport, the media picker inside the viewport (closes with Escape), media cards keep their size when selected,
 * the bulk toolbar fits the screen. Public: the section drawer (opens, Escape), the sticky header never covers the
 * page heading. Exit 1 on any failure.
 */
import puppeteer from 'puppeteer-core';
import { existsSync } from 'fs';

const args = Object.fromEntries(process.argv.slice(3).map(a => { const s = a.replace(/^--/, ''); const i = s.indexOf('='); return i < 0 ? [s, ''] : [s.slice(0, i), s.slice(i + 1)]; }));
const BASE = (process.argv[2] || 'http://127.0.0.1:8099').replace(/\/$/, '');
const chrome = ['/usr/bin/google-chrome', '/usr/bin/google-chrome-stable', '/usr/bin/chromium'].find(existsSync);
const out = [];
const ok = (c, m, d = '') => out.push((c ? 'PASS ' : 'FAIL ') + m + (c ? '' : ' — ' + d));
const wait = ms => new Promise(r => setTimeout(r, ms));
const inView = (p, sel) => p.$eval(sel, e => { const r = e.getBoundingClientRect(); return r.left >= -1 && r.right <= document.documentElement.clientWidth + 1 && r.top >= -1 && r.bottom <= innerHeight + 1 ? '' : JSON.stringify([Math.round(r.left), Math.round(r.right), Math.round(r.top), Math.round(r.bottom), innerWidth, innerHeight]); });

const b = await puppeteer.launch({ executablePath: chrome, headless: 'new', args: ['--no-sandbox'] });
const p = await b.newPage();
const errs = [];
p.on('pageerror', e => errs.push(e.message));
p.on('dialog', d => d.dismiss());

// ------------------------------------------------------------------ public
for (const w of [320, 768]) {
  await p.setViewport({ width: w, height: 700 });
  await p.goto(BASE + '/article/delhi-yamuna-cleaning-60-percent-complete-minister-claim', { waitUntil: 'networkidle2' });
  await p.click('#hamburger');
  await wait(400);
  ok(await p.$eval('#drawer', d => d.classList.contains('open')), `public ${w}: section drawer opens`);
  ok(await inView(p, '#drawer') === '', `public ${w}: drawer inside the viewport`, await inView(p, '#drawer'));
  await p.keyboard.press('Escape'); await wait(400);
  ok(await p.$eval('#drawer', d => !d.classList.contains('open')), `public ${w}: Escape closes the drawer`);
  ok(await p.evaluate(() => document.activeElement && document.activeElement.id === 'hamburger'), `public ${w}: focus returns to the menu button`);
  // the sticky header must not cover the heading after scrolling to it
  await p.evaluate(() => { const h = document.querySelector('h1'); h.scrollIntoView({ block: 'start' }); });
  await wait(300);
  const cover = await p.evaluate(() => {
    const h = document.querySelector('h1').getBoundingClientRect();
    const sticky = [...document.querySelectorAll('header *, header')].filter(e => ['sticky', 'fixed'].includes(getComputedStyle(e).position)).map(e => e.getBoundingClientRect().bottom);
    return { top: Math.round(h.top), header: Math.round(Math.max(0, ...sticky)) };
  });
  ok(cover.top >= cover.header - 1, `public ${w}: sticky header does not cover the headline (scroll-padding)`, JSON.stringify(cover));
}

// ------------------------------------------------------------------ admin
if (args.user) {
  await p.setViewport({ width: 1280, height: 800 });
  await p.goto(BASE + '/admin/login.php');
  await p.type('input[name=identifier]', args.user); await p.type('input[name=password]', args.pass || '');
  await Promise.all([p.waitForNavigation(), p.click('button[type=submit]')]);

  for (const w of [320, 390, 768, 1024]) {
    await p.setViewport({ width: w, height: 760 });
    await p.goto(BASE + '/admin/index.php', { waitUntil: 'networkidle2' });
    const content = await p.$eval('.content, main', e => Math.round(e.getBoundingClientRect().width));
    // phones: no sidebar at all; tablets (769–1024): a 64px icon rail stays, the drawer opens over it
    const expect = w > 768 ? w - 64 : w;
    ok(content >= expect - 2, `admin ${w}: content width ${w > 768 ? 'beside the icon rail' : 'is the full screen'} while the drawer is closed`, `${content}px, expected ${expect}`);
    await p.click('.menu-btn'); await wait(350);
    ok(await p.$eval('#sidebar', s => s.classList.contains('open') && s.getBoundingClientRect().left >= -1), `admin ${w}: drawer opens`);
    ok(await p.$eval('.drawer-bg', e => !e.hidden && getComputedStyle(e).display !== 'none'), `admin ${w}: backdrop shown`);
    ok(await p.evaluate(() => getComputedStyle(document.body).overflow === 'hidden'), `admin ${w}: background does not scroll`);
    ok(await p.$eval('.menu-btn', e => e.getAttribute('aria-expanded') === 'true'), `admin ${w}: menu button says expanded`);
    ok(await p.evaluate(() => document.getElementById('sidebar').contains(document.activeElement)), `admin ${w}: focus moves into the drawer`);
    for (let i = 0; i < 60; i++) await p.keyboard.press('Tab');
    ok(await p.evaluate(() => document.getElementById('sidebar').contains(document.activeElement)), `admin ${w}: Tab stays inside the drawer`);
    await p.keyboard.press('Escape'); await wait(300);
    ok(await p.$eval('#sidebar', s => !s.classList.contains('open')), `admin ${w}: Escape closes the drawer`);
    ok(await p.evaluate(() => document.activeElement && document.activeElement.classList.contains('menu-btn')), `admin ${w}: focus returns to the menu button`);
    await p.click('.menu-btn'); await wait(350);
    await p.click('.drawer-bg'); await wait(300);
    ok(await p.$eval('#sidebar', s => !s.classList.contains('open')), `admin ${w}: backdrop click closes the drawer`);
    // account menu stays on screen
    await p.click('[data-dd]:not([data-nt]) button[aria-haspopup]'); await wait(200);
    ok(await inView(p, '[data-dd]:not([data-nt]) .dd-menu') === '', `admin ${w}: account menu inside the viewport`, await inView(p, '[data-dd]:not([data-nt]) .dd-menu'));
    await p.keyboard.press('Escape'); await wait(150);
    // the notifications menu (bell) stays on screen too
    await p.click('[data-nt] button[aria-haspopup]'); await wait(300);
    ok(await inView(p, '[data-nt] .dd-menu') === '', `admin ${w}: notifications menu inside the viewport`, await inView(p, '[data-nt] .dd-menu'));
    await p.keyboard.press('Escape'); await wait(150);
    await p.keyboard.press('Escape');
  }
  // a nav link closes the drawer (new page loads with it closed)
  await p.setViewport({ width: 390, height: 760 });
  await p.goto(BASE + '/admin/index.php', { waitUntil: 'networkidle2' });
  await p.click('.menu-btn'); await wait(350);
  await Promise.all([p.waitForNavigation(), p.click('#sidebar a[href="articles.php"]')]);
  ok(await p.$eval('#sidebar', s => !s.classList.contains('open')) && await p.evaluate(() => getComputedStyle(document.body).overflow !== 'hidden'), 'admin 390: after navigating the drawer is closed and the page scrolls');

  // laptop: the menu button switches to the narrow rail, and the content gets wider
  await p.setViewport({ width: 1280, height: 800 });
  await p.goto(BASE + '/admin/index.php', { waitUntil: 'networkidle2' });
  const before = await p.$eval('.content, main', e => e.getBoundingClientRect().width);
  await p.click('.menu-btn'); await wait(400);
  const after = await p.$eval('.content, main', e => e.getBoundingClientRect().width);
  ok(after > before + 50, 'admin 1280: rail gives the content more room', `${Math.round(before)} → ${Math.round(after)}`);
  await p.click('.menu-btn'); await wait(300);   // restore the preference

  // media picker modal at 320
  await p.setViewport({ width: 320, height: 568 });
  await p.goto(BASE + '/admin/article-edit.php', { waitUntil: 'networkidle2' });
  await p.click('.media-pick-btn'); await wait(900);
  ok(await p.$('.media-modal-box') !== null && await inView(p, '.media-modal-box') === '', 'admin 320: media picker inside the viewport', await p.$('.media-modal-box') ? await inView(p, '.media-modal-box') : 'no modal');
  ok(await p.$eval('.media-modal-x', e => { const r = e.getBoundingClientRect(); return r.width >= 24 && r.height >= 24 && r.right <= innerWidth; }), 'admin 320: picker close button visible and large enough');
  await p.keyboard.press('Escape'); await wait(300);
  ok(await p.evaluate(() => { const m = document.querySelector('.media-modal'); return !m || m.hidden || getComputedStyle(m).display === 'none'; }), 'admin 320: Escape closes the picker');

  // media cards keep their size when selected; the bulk bar fits
  for (const w of [320, 390, 768, 1280, 1920]) {
    await p.setViewport({ width: w, height: 800 });
    await p.goto(BASE + '/admin/media.php', { waitUntil: 'networkidle2' });
    await p.evaluate(() => sessionStorage.clear());
    const size = () => p.$$eval('.ml-card', cs => cs.map(c => { const r = c.getBoundingClientRect(); return Math.round(r.width) + 'x' + Math.round(r.height); }).join(','));
    const s0 = await size();
    const boxes = await p.$$('.ml-card .ml-checkbox');
    for (const bx of boxes.slice(0, 3)) await bx.click();
    await wait(300);
    const s1 = await size();
    ok(s0 !== '' && s0 === s1, `media ${w}: selecting 3 cards does not change their size`, `${s0} → ${s1}`);
    const bar = await p.$('[data-bulk-bar]:not([hidden]), .ml-bulk:not([hidden]), .bulk-bar:not([hidden])');
    ok(bar !== null && (await bar.evaluate(e => { const r = e.getBoundingClientRect(); return r.left >= -1 && r.right <= document.documentElement.clientWidth + 1; })), `media ${w}: selection toolbar shown inside the viewport`);
    ok(await p.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1), `media ${w}: no sideways scroll with a selection`);
    for (const bx of boxes.slice(0, 3)) await bx.click();
  }
  // bulk toolbar on a table list
  for (const w of [320, 768]) {
    await p.setViewport({ width: w, height: 800 });
    await p.goto(BASE + '/admin/articles.php', { waitUntil: 'networkidle2' });
    await p.evaluate(() => sessionStorage.clear());
    await p.click('.bulk-check'); await wait(300);
    const r = await p.$eval('[data-bulk-bar]', e => { const x = e.getBoundingClientRect(); return { hidden: e.hidden, l: x.left, r: x.right, vw: document.documentElement.clientWidth }; });
    ok(!r.hidden && r.l >= -1 && r.r <= r.vw + 1, `articles ${w}: bulk toolbar shown and inside the viewport`, JSON.stringify(r));
    ok(await p.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1), `articles ${w}: no sideways scroll with the toolbar`);
    await p.click('.bulk-check');
  }
}
ok(errs.length === 0, 'no JavaScript errors', errs.join(' | '));
await b.close();
console.log(out.join('\n'));
const failed = out.filter(l => l.startsWith('FAIL')).length;
console.log(`\n${failed} failed of ${out.length}`);
process.exit(failed ? 1 : 0);
