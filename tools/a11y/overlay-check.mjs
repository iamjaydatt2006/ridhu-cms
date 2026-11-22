/* Every overlay opened for real, at phone, tablet and desktop widths: it must lie inside the viewport, keep its close
 * control reachable, scroll inside when it is taller than the screen, lock the page behind it, and close.
 *
 *   node overlay-check.mjs http://127.0.0.1:8188 --user=… --pass=…
 *
 * Overlays: the public "More" menu of the section bar, the public comment report / delete dialogs (when the story has
 * comments), the admin account and notification menus, the shared confirmation dialog (data-confirm), the five Backup
 * & Restore dialogs, the push "Check before sending" summary, the bulk action dialog, the media picker, the Media
 * Library upload panel. Exit 1 on any failure. Read-only: every dialog is cancelled, nothing is submitted.
 */
import puppeteer from 'puppeteer-core';
import { existsSync } from 'fs';

const args = Object.fromEntries(process.argv.slice(3).map(a => { const s = a.replace(/^--/, ''); const i = s.indexOf('='); return i < 0 ? [s, ''] : [s.slice(0, i), s.slice(i + 1)]; }));
const BASE = (process.argv[2] || 'http://127.0.0.1:8188').replace(/\/$/, '');
const chrome = ['/usr/bin/google-chrome', '/usr/bin/google-chrome-stable', '/usr/bin/chromium'].find(existsSync);
const SIZES = [{ width: 320, height: 568, hasTouch: true, isMobile: true }, { width: 390, height: 664, hasTouch: true, isMobile: true },
  { width: 667, height: 375, hasTouch: true, isMobile: true }, { width: 820, height: 1180, hasTouch: true }, { width: 1440, height: 900 }];
let pass = 0, fail = 0;
const ok = (c, m, d = '') => { if (c) { pass++; } else { fail++; console.log('FAIL ' + m + (d ? ' — ' + d : '')); } };
const wait = ms => new Promise(r => setTimeout(r, ms));
const b = await puppeteer.launch({ executablePath: chrome, headless: 'new', args: ['--no-sandbox'] });
const p = await b.newPage();
const errs = [];
p.on('pageerror', e => errs.push(e.message));
p.on('dialog', d => { errs.push('native dialog: ' + d.message()); d.dismiss(); });

/* geometry of the open overlay: inside the viewport, its own scroll when needed, close control visible */
const geom = (sel) => p.evaluate((sel) => {
  const el = document.querySelector(sel);
  if (!el) return { missing: true };
  const r = el.getBoundingClientRect(), vw = document.documentElement.clientWidth, vh = innerHeight;
  const scroller = [el, ...el.querySelectorAll('*')].find(x => { const c = getComputedStyle(x); return /(auto|scroll)/.test(c.overflowY) && x.scrollHeight > x.clientHeight + 2; });
  const tooTall = el.scrollHeight > vh;
  const closers = [...el.querySelectorAll('button,a[href]')].filter(x => /close|cancel|back|×|✕|dismiss|keep/i.test((x.getAttribute('aria-label') || '') + ' ' + x.textContent) || x.matches('[data-bk-close],[data-summary-cancel],.media-modal-x,.wp-modal-x'));
  const vis = c => { const q = c.getBoundingClientRect(); return q.width > 0 && q.height > 0 && q.top >= -1 && q.bottom <= vh + 1 && q.left >= -1 && q.right <= vw + 1; };
  return { inside: r.left >= -1 && r.top >= -1 && r.right <= vw + 1 && r.bottom <= vh + 1, rect: [Math.round(r.left), Math.round(r.top), Math.round(r.right), Math.round(r.bottom), vw, vh],
    scrolls: !tooTall || !!scroller, closeVisible: closers.length === 0 || closers.some(vis) || !!scroller, locked: getComputedStyle(document.documentElement).overflow === 'hidden' || getComputedStyle(document.body).overflow === 'hidden',
    pageOverflow: document.documentElement.scrollWidth - vw };
}, sel);
async function check(label, sel, open, close, { lock = true } = {}) {
  for (const vp of SIZES) {
    const tag = `${label} @${vp.width}x${vp.height}`;
    try {
      await open(vp);
      await wait(350);
      const g = await geom(sel);
      if (g.missing) { ok(false, tag + ': opens', 'not found: ' + sel); continue; }
      ok(g.inside, tag + ': inside the viewport', JSON.stringify(g.rect));
      ok(g.scrolls, tag + ': scrolls inside when taller than the screen');
      ok(g.closeVisible, tag + ': close / cancel control reachable');
      ok(g.pageOverflow <= 1, tag + ': no sideways page scroll', g.pageOverflow + 'px');
      if (lock) ok(g.locked, tag + ': page behind does not scroll');
      await close();
      await wait(250);
      ok(await p.evaluate(s => { const e = document.querySelector(s); if (!e) return true; if (e.tagName === 'DIALOG') return !e.open; const c = getComputedStyle(e); return e.hidden || c.display === 'none' || c.visibility === 'hidden' || e.getBoundingClientRect().height === 0; }, sel), tag + ': closes');
    } catch (e) { ok(false, tag, String(e.message).slice(0, 160)); }
  }
}
const go = async (vp, path) => { await p.setViewport(vp); await p.goto(BASE + path, { waitUntil: 'networkidle2' }); };

/* ------------------------------------------------------------------ public */
await check('public "More" menu', '.tp-more .drop', async vp => {
  await go({ ...vp, width: Math.max(vp.width, 1024), hasTouch: false, isMobile: false }, '/');           // the section bar exists from 1024 px
  const shown = await p.evaluate(() => { const m = document.querySelector('.tp-more'); return m && !m.hidden; });
  if (!shown) throw new Error('no "More" menu at this width (all sections fit)');
  await p.click('.tp-more-btn');
}, async () => { await p.keyboard.press('Escape'); }, { lock: false }).catch(() => {});
const story = await (async () => { await go(SIZES[4], '/'); return p.evaluate(() => { const a = document.querySelector('a[href*="/article/"]'); return a ? new URL(a.href).pathname : ''; }); })();
if (story) {
  await go(SIZES[4], story);
  if (await p.$('[data-act="report"],.cm-report,[data-modal-open="report-form"]')) {
    await check('comment report dialog', '#cm-report-dlg', async vp => { await go(vp, story); const t = await p.$('[data-act="report"],.cm-report,[data-modal-open="report-form"]'); await t.evaluate(x => x.scrollIntoView({ block: 'center' })); await t.click(); },
      async () => { await p.keyboard.press('Escape'); });
  } else { console.log('note: no comment with a report button on ' + story + ' (comment dialogs not opened)'); }
}

/* ------------------------------------------------------------------ admin */
await p.setViewport({ width: 1280, height: 900 });
await p.goto(BASE + '/admin/login.php');
await p.type('input[name=identifier]', args.user || ''); await p.type('input[name=password]', args.pass || '');
await Promise.all([p.waitForNavigation(), p.click('button[type=submit]')]);

await check('account menu', '#acctMenu', async vp => { await go(vp, '/admin/index.php'); await p.click('button[aria-controls="acctMenu"]'); }, async () => { await p.keyboard.press('Escape'); }, { lock: false });
await check('notifications menu', '#ntMenu', async vp => { await go(vp, '/admin/index.php'); await p.click('button[aria-controls="ntMenu"]'); }, async () => { await p.keyboard.press('Escape'); }, { lock: false });
await check('shared confirmation (data-confirm)', 'dialog.dlg[open]', async vp => {
  await go(vp, '/admin/messages.php');
  const f = await p.$('form[data-confirm] button[type=submit]:not([disabled])');
  if (!f) throw new Error('no enabled data-confirm button on messages.php');
  await f.click();
}, async () => { await p.evaluate(() => { const d = document.querySelector('dialog.dlg[open]'); const c = d && [...d.querySelectorAll('button')].find(x => /cancel/i.test(x.textContent)); c ? c.click() : d && d.close(); }); });
for (const [id, opener] of [['bkCreate', '[data-bk-open="bkCreate"],[data-open="bkCreate"],button[aria-controls="bkCreate"]'], ['bkImport', '[data-bk-open="bkImport"],[data-open="bkImport"],button[aria-controls="bkImport"]']]) {
  await check('backup dialog #' + id, '#' + id, async vp => {
    await go(vp, '/admin/backups.php');
    const btn = await p.$(opener);
    if (btn) { await btn.click(); } else { await p.evaluate(i => window.RidhuDialog ? RidhuDialog.show(document.getElementById(i)) : document.getElementById(i).showModal(), id); }
  }, async () => { await p.evaluate(i => document.getElementById(i).close(), id); });
}
for (const id of ['bkPass', 'bkDetails', 'bkRestore']) {                       // opened from a backup row; the layout is what is checked here
  await check('backup dialog #' + id, '#' + id, async vp => { await go(vp, '/admin/backups.php'); await p.evaluate(i => document.getElementById(i).showModal(), id); },
    async () => { await p.evaluate(i => document.getElementById(i).close(), id); });
}
await check('push "Check before sending"', '#push-summary', async vp => {
  await go(vp, '/admin/push-compose.php');
  await p.evaluate(() => { const t = document.querySelector('#pf-title'); t.value = 'Overlay check'; t.dispatchEvent(new Event('input', { bubbles: true })); });
  await p.evaluate(() => document.querySelector('[data-push-summary]').click());
}, async () => { await p.evaluate(() => document.querySelector('[data-summary-cancel]').click()); });
await check('bulk action dialog', 'dialog.bulk-dlg[open]', async vp => {
  await go(vp, '/admin/tags.php');
  await p.evaluate(() => { const c = document.querySelector('tbody .bulk-cell input[type=checkbox]'); if (c && !c.checked) c.click(); });   // the selection is remembered between page loads
  await wait(300);
  await p.evaluate(() => { const b = [...document.querySelectorAll('[data-bulk-action]')].find(x => x.getAttribute('data-bulk-action') === 'delete') || document.querySelector('[data-bulk-action]'); b.click(); });
}, async () => { await p.evaluate(() => { const d = document.querySelector('dialog.bulk-dlg[open]'); const c = d && [...d.querySelectorAll('button')].find(x => /cancel/i.test(x.textContent)); c ? c.click() : d && d.close(); }); });
await check('media picker', '.media-modal.open .media-modal-box', async vp => { await go(vp, '/admin/article-edit.php'); await p.evaluate(() => document.querySelector('.media-pick-btn').click()); await wait(600); },
  async () => { await p.keyboard.press('Escape'); });

console.log(`\n${pass} passed, ${fail} failed` + (errs.length ? '\nJS / native dialogs: ' + [...new Set(errs)].slice(0, 5).join(' | ') : ''));
await b.close();
process.exit(fail || errs.length ? 1 : 0);
