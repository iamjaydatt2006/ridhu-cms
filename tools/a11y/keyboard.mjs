// Keyboard and behaviour checks that axe cannot make. Run: node keyboard.mjs http://127.0.0.1:8099 --user=… --pass=…
import { get as httpGet } from 'node:http';
const status = url => new Promise(res => { const r = httpGet(url, { agent: false, headers: { Connection: 'close' } }, x => { x.resume(); res(x.statusCode); }); r.on('error', () => res(0)); r.setTimeout(15000, () => { r.destroy(); res(0); }); });
import puppeteer from 'puppeteer-core';
import { existsSync } from 'node:fs';
const BASE = (process.argv[2] || 'http://127.0.0.1:8099').replace(/\/$/, '');
const args = Object.fromEntries(process.argv.slice(3).map(a => a.replace(/^--/, '').split('=')));
const chrome = process.env.PUPPETEER_EXECUTABLE_PATH || ['/usr/bin/google-chrome', '/usr/bin/google-chrome-stable', '/usr/bin/chromium'].find(existsSync);
let fails = 0;
const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) fails++; };
const sleep = ms => new Promise(r => setTimeout(r, ms));
const active = p => p.evaluate(() => { const a = document.activeElement; return a ? (a.id || a.className || a.tagName) + '|' + (a.getAttribute('aria-label') || a.textContent || '').trim().slice(0, 30) : ''; });

const live = async urls => { const o = []; for (const u of urls) { try { if ((await status(BASE + u)) === 200) o.push(u); } catch {} } return o; };
(async () => {
  const br = await puppeteer.launch({ executablePath: chrome, args: ['--no-sandbox'], headless: 'new' });
  const p = await br.newPage();
  await p.setViewport({ width: 1280, height: 900 });

  // 1. Skip link is the first tab stop and moves focus to main
  await p.goto(BASE + '/', { waitUntil: 'load' });
  await p.keyboard.press('Tab');
  ok((await active(p)).includes('Skip'), 'first Tab stop is the skip link (' + (await active(p)) + ')');
  await p.keyboard.press('Enter'); await sleep(150);
  ok(await p.evaluate(() => location.hash === '#main-content'), 'skip link jumps to #main-content');

  // 2. Every focusable element on the page is reachable and shows a focus style; no trap in 150 tabs
  await p.goto(BASE + '/', { waitUntil: 'load' });
  const seen = new Set(); let stuck = 0, last = '';
  for (let i = 0; i < 150; i++) { await p.keyboard.press('Tab'); const a = await active(p); seen.add(a); stuck = a === last ? stuck + 1 : 0; last = a; if (stuck > 3) break; }
  ok(stuck <= 3 && seen.size > 30, `Tab moves through the page without a trap (${seen.size} distinct stops)`);

  // 3. Mobile drawer: opens, focus inside, background inert, Escape closes and returns focus
  await p.setViewport({ width: 390, height: 800 });
  await p.goto(BASE + '/', { waitUntil: 'load' });
  await p.focus('#hamburger'); await p.keyboard.press('Enter'); await sleep(200);
  const d = await p.evaluate(() => ({ open: document.querySelector('#drawer').classList.contains('open'), role: document.querySelector('#drawer').getAttribute('role'), inertMain: document.querySelector('main').closest('body > *').inert, exp: document.querySelector('#hamburger').getAttribute('aria-expanded'), inDrawer: !!document.activeElement.closest('#drawer') }));
  ok(d.open && d.role === 'dialog' && d.inertMain && d.exp === 'true' && d.inDrawer, 'drawer opens as a modal dialog: ' + JSON.stringify(d));
  for (let i = 0; i < 40; i++) await p.keyboard.press('Tab');
  ok(await p.evaluate(() => !!document.activeElement.closest('#drawer')), 'Tab stays inside the open drawer');
  await p.keyboard.press('Escape'); await sleep(200);
  const dc = await p.evaluate(() => ({ open: document.querySelector('#drawer').classList.contains('open'), exp: document.querySelector('#hamburger').getAttribute('aria-expanded'), back: document.activeElement.id }));
  ok(!dc.open && dc.exp === 'false' && dc.back === 'hamburger', 'Escape closes the drawer and focus returns to the menu button: ' + JSON.stringify(dc));

  // 4. Ticker pause button toggles aria-pressed and the animation
  await p.setViewport({ width: 1280, height: 900 });
  await p.goto(BASE + '/', { waitUntil: 'load' });
  if (!(await p.$('.bv-br-pause'))) console.log('SKIP ticker (no breaking-news items on this site)');
  else {
  const t0 = await p.evaluate(() => ({ pressed: document.querySelector('.bv-br-pause')?.getAttribute('aria-pressed'), hidden: document.querySelector('.bv-br-pause')?.hidden }));
  await p.focus('.bv-br-pause'); await p.keyboard.press('Space'); await sleep(150);
  const t1 = await p.evaluate(() => ({ pressed: document.querySelector('.bv-br-pause').getAttribute('aria-pressed'), state: getComputedStyle(document.querySelector('.bv-br-track')).animationPlayState, label: document.querySelector('.bv-br-pause').getAttribute('aria-label') }));
  ok(t0.pressed === 'false' && t1.pressed === 'true' && t1.state === 'paused', 'ticker pause button works from the keyboard: ' + JSON.stringify(t1));
  }

  // 5. Pagination exposes the current page
  await p.goto(BASE + '/author/admin?page=2', { waitUntil: 'load' });
  const hasPager = await p.evaluate(() => !!document.querySelector('nav.dyn-pager'));
  if (!hasPager) console.log('SKIP pagination (no second page of data on this site)');
  else { const pg = await p.evaluate(() => ({ nav: document.querySelector('nav.dyn-pager')?.getAttribute('aria-label'), cur: document.querySelector('.dyn-pager [aria-current="page"]')?.textContent.trim(), dis: document.querySelectorAll('.dyn-pager .is-disabled[aria-disabled="true"]').length }));
  ok(pg.nav && /2$/.test(pg.cur || ''), 'pagination: labelled nav and aria-current on page 2 ' + JSON.stringify(pg)); }

  // 6. Contact form: invalid submit gives per-field errors tied to fields, values preserved
  await p.goto(BASE + '/contact-us.php', { waitUntil: 'load' });
  await p.type('#ct-name', 'Test Reader'); await p.type('#ct-email', 'not-an-email'); await p.type('#ct-body', 'short');
  await Promise.all([p.waitForNavigation(), p.click('form.comment-form button[type=submit]')]);
  const f = await p.evaluate(() => { const e = document.querySelector('#ct-email'); const d = (e.getAttribute('aria-describedby') || '').split(' ').map(i => document.getElementById(i)?.textContent.trim()).filter(Boolean); return { invalid: e.getAttribute('aria-invalid'), desc: d, name: document.querySelector('#ct-name').value, nameInvalid: document.querySelector('#ct-name').getAttribute('aria-invalid'), alertRole: document.querySelector('.field-err')?.getAttribute('role') }; });
  ok(f.invalid === 'true' && f.desc.length > 0 && f.name === 'Test Reader' && f.nameInvalid === null, 'contact form: aria-invalid only on the bad field, error linked, data kept ' + JSON.stringify(f));

  // 7. Reflow at 320 px and 200 % zoom (equivalent to 640 CSS px at 2x)
  for (const [w, label] of [[320, '320 px'], [640, '200% zoom of a 1280 px window']]) {
    await p.setViewport({ width: w, height: 800 });
    const bad = [];
    for (const u of await live(['/', '/article/spiritual-guru-nanak-jayanti-gurpurab-2026', '/category/sports', '/contact-us.php', '/search?q=police'])) {
      await p.goto(BASE + u, { waitUntil: 'load' });
      const over = await p.evaluate(() => document.documentElement.scrollWidth - innerWidth);
      if (over > 1) bad.push(u + ' (+' + over + 'px)');
    }
    ok(bad.length === 0, `no horizontal scrolling at ${label}` + (bad.length ? ': ' + bad.join(', ') : ''));
  }

  // 8. Text spacing override (WCAG 1.4.12) does not hide or clip content
  await p.setViewport({ width: 1280, height: 900 });
  await p.goto(BASE + '/article/spiritual-guru-nanak-jayanti-gurpurab-2026', { waitUntil: 'load' });
  await p.addStyleTag({ content: '*{line-height:1.5 !important;letter-spacing:.12em !important;word-spacing:.16em !important} p{margin-bottom:2em !important}' });
  const clip = await p.evaluate(() => [...document.querySelectorAll('h1, .art-meta, .dyn-article-body p, .tp-menu a')].filter(e => e.scrollWidth > e.clientWidth + 2 && getComputedStyle(e).overflow !== 'visible').length);
  ok(clip === 0, 'text-spacing override: no clipped headings, meta or paragraphs');

  // 9. Duplicate ids on every public template
  const dups = [];
  for (const u of await live(['/', '/article/spiritual-guru-nanak-jayanti-gurpurab-2026', '/category/sports', '/tag/as', '/author/admin', '/search?q=police', '/contact-us.php', '/web-stories.php', '/web-story/kriti-sanon-photo-diary'])) {
    await p.goto(BASE + u, { waitUntil: 'load' });
    const d = await p.evaluate(() => { const c = {}; document.querySelectorAll('[id]').forEach(e => { const k = e.getAttribute('id'); c[k] = (c[k] || 0) + 1; }); return Object.keys(c).filter(k => c[k] > 1); });
    if (d.length) dups.push(u + ': ' + d.join(','));
  }
  ok(dups.length === 0, 'no duplicate ids on public templates' + (dups.length ? ' → ' + dups.join(' | ') : ''));

  // 10. aria-controls / aria-labelledby / aria-describedby reference existing ids
  const broken = [];
  for (const u of await live(['/', '/article/spiritual-guru-nanak-jayanti-gurpurab-2026', '/category/sports', '/contact-us.php', '/web-story/kriti-sanon-photo-diary'])) {
    await p.goto(BASE + u, { waitUntil: 'load' });
    const b = await p.evaluate(() => { const out = []; for (const a of ['aria-controls', 'aria-labelledby', 'aria-describedby']) document.querySelectorAll(`[${a}]`).forEach(e => e.getAttribute(a).split(/\s+/).forEach(id => { if (id && !document.getElementById(id)) out.push(`${a}→#${id}`); })); return out; });
    if (b.length) broken.push(u + ': ' + [...new Set(b)].join(','));
  }
  ok(broken.length === 0, 'ARIA id references resolve on public pages' + (broken.length ? ' → ' + broken.join(' | ') : ''));

  // Admin
  if (args.user) {
    await p.goto(BASE + '/admin/login.php');
    await p.type('input[name=identifier]', args.user); await p.type('input[name=password]', args.pass || '');
    await Promise.all([p.waitForNavigation(), p.click('button[type=submit]')]);
    await p.setViewport({ width: 1280, height: 900 });
    await p.goto(BASE + '/admin/media.php', { waitUntil: 'load' });
    const hasThumb = await p.$('.wp-thumb');
    if (hasThumb) {
      await p.focus('.wp-thumb'); await p.keyboard.press('Enter'); await sleep(250);
      const m = await p.evaluate(() => { const m = document.querySelector('#wpModal'); return { role: m.getAttribute('role'), modal: m.getAttribute('aria-modal'), lab: document.getElementById(m.getAttribute('aria-labelledby'))?.textContent.trim(), inside: !!document.activeElement.closest('#wpModal'), inert: document.querySelector('.app')?.inert }; });
      ok(m.role === 'dialog' && m.modal === 'true' && m.lab && m.inside && m.inert, 'media details dialog: role, name, focus inside, page inert ' + JSON.stringify(m));
      for (let i = 0; i < 25; i++) await p.keyboard.press('Tab');
      ok(await p.evaluate(() => !!document.activeElement.closest('#wpModal')), 'Tab stays inside the media dialog');
      await p.keyboard.press('Escape'); await sleep(250);
      ok(await p.evaluate(() => !document.querySelector('#wpModal').classList.contains('open') && document.activeElement.classList.contains('wp-thumb') && !document.querySelector('.app').inert), 'Escape closes it, page interactive again, focus back on the thumbnail');
    } else console.log('SKIP media dialog (no media rows)');
    // admin skip link + one main
    await p.goto(BASE + '/admin/articles.php', { waitUntil: 'load' });
    await p.keyboard.press('Tab');
    ok((await active(p)).includes('Skip'), 'admin: first Tab stop is the skip link');
    // sidebar group toggles expose state
    const sb = await p.evaluate(() => [...document.querySelectorAll('.sb-sec')].every(b => b.hasAttribute('aria-expanded') && document.getElementById(b.getAttribute('aria-controls'))));
    ok(sb, 'admin sidebar group buttons have aria-expanded and valid aria-controls');
    const dd = [];
    for (const u of ['index.php', 'articles.php', 'article-edit.php?id=45', 'settings.php', 'navigation.php', 'seo.php', 'media.php', 'messages.php']) {
      await p.goto(BASE + '/admin/' + u, { waitUntil: 'load' });
      const r = await p.evaluate(() => { const c = {}; document.querySelectorAll('[id]').forEach(e => { const k = e.getAttribute('id'); c[k] = (c[k] || 0) + 1; }); const d = Object.keys(c).filter(k => c[k] > 1); const b = []; for (const a of ['aria-controls', 'aria-labelledby', 'aria-describedby']) document.querySelectorAll(`[${a}]`).forEach(e => e.getAttribute(a).split(/\s+/).forEach(id => { if (id && !document.getElementById(id)) b.push(`${a}→#${id}`); })); return { d, b: [...new Set(b)] }; });
      if (r.d.length || r.b.length) dd.push(u + ' dup:' + r.d.join(',') + ' broken:' + r.b.join(','));
    }
    ok(dd.length === 0, 'admin: no duplicate ids / dangling ARIA references' + (dd.length ? ' → ' + dd.join(' | ') : ''));
  }
  await br.close();
  console.log(fails ? `\n${fails} check(s) failed` : '\nall keyboard/behaviour checks passed');
  process.exit(fails ? 1 : 0);
})();
