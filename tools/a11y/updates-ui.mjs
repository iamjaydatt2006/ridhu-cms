/* Admin → Updates in real Chrome: notice, changelog, confirmation dialog, live progress, reload during the update,
 * result page, phone layout. Run by tools/update-test.php (scenario "browser-ui") against its disposable copy, with
 * a newer release published on the fake GitHub and a pause after the file switch:
 *
 *   node updates-ui.mjs http://127.0.0.1:8188 --user=… --pass=… --version=1.3.0 --yes
 */
import puppeteer from 'puppeteer-core';
import { existsSync } from 'fs';

const args = Object.fromEntries(process.argv.slice(3).map(a => { const s = a.replace(/^--/, ''); const i = s.indexOf('='); return i < 0 ? [s, ''] : [s.slice(0, i), s.slice(i + 1)]; }));
// every regular-expression metacharacter, the backslash included, is escaped: the version is matched literally
const reEscape = (s) => String(s).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
if (!('yes' in args) || !args.version) { console.error('Test copies only: --yes --version=X.Y.Z --user=… --pass=…'); process.exit(2); }
const BASE = (process.argv[2] || 'http://127.0.0.1:8188').replace(/\/$/, '');
const chrome = ['/usr/bin/google-chrome', '/usr/bin/google-chrome-stable', '/usr/bin/chromium'].find(existsSync);
let pass = 0, fail = 0;
const ok = (c, m, d = '') => { if (c) { pass++; console.log('PASS ' + m); } else { fail++; console.log('FAIL ' + m + (d !== '' ? ' — ' + String(d).slice(0, 300) : '')); } };
const wait = ms => new Promise(r => setTimeout(r, ms));
const errs = [];

const b = await puppeteer.launch({ executablePath: chrome, headless: 'new', args: ['--no-sandbox'] });
try {
  const p = await b.newPage();
  p.on('pageerror', e => errs.push(e.message));
  // the web app manifest answers 503 like every public URL while maintenance mode is on (expected, not a page error)
  p.on('console', m => { if (m.type() === 'error' && !/favicon|Failed to load resource|Manifest fetch from .* failed, code 503/.test(m.text())) errs.push(m.text()); });
  await p.setViewport({ width: 1280, height: 900 });
  await p.goto(BASE + '/admin/login.php', { waitUntil: 'networkidle2' });
  await p.type('input[name=identifier]', args.user); await p.type('input[name=password]', args.pass);
  await Promise.all([p.waitForNavigation(), p.click('button[type=submit]')]);

  await p.goto(BASE + '/admin/updates.php', { waitUntil: 'networkidle2' });
  const body = await p.evaluate(() => document.body.innerText);
  ok(body.includes('An updated version of Ridhu CMS is available.'), 'notice: an updated version is available');
  ok(await p.$eval('#upNotes', e => !!e.querySelector('strong') && !e.querySelector('script')), 'changelog rendered (Markdown, no script)');
  ok(await p.evaluate(() => !!document.querySelector('a[href="updates.php"] .sb-badge')), 'sidebar badge on Updates');

  // confirmation: the button stays disabled until UPDATE is typed
  // the button's own click (not a mouse click at its position, which an overlay such as a notice could take)
  // the button is enabled by the server when the page is built (no update running, none interrupted, the release is
  // compatible): the previous scenario's update may still be releasing its lock, so reload until it is (at most 30 s)
  for (let i = 0; i < 15; i++) {
    if (await p.evaluate(() => { const x = document.querySelector('[data-up-open]'); return !!x && !x.disabled; })) break;
    await new Promise(r => setTimeout(r, 2000));
    await p.reload({ waitUntil: 'networkidle2' });
  }
  const why = await p.evaluate(() => { const x = document.querySelector('[data-up-open]'); if (x && !x.disabled) return '';
    // the three reasons the server disables the button: an incompatible release (its problems are listed), an update
    // still running, an interrupted one; the alerts and the status say which
    const t = (e) => (e ? e.innerText : '').replace(/\s+/g, ' ').trim();
    const alerts = [...document.querySelectorAll('.alert')].map(t).filter(Boolean).join(' | ');
    return 'Update now is ' + (x ? 'disabled' : 'missing') + '; status: ' + t(document.getElementById('upState')) + '; progress shown: ' + !document.getElementById('upProgress')?.hidden + '; alerts: ' + (alerts || 'none').slice(0, 600); });
  if (why) throw new Error(why);
  let opened = false;
  for (let i = 0; i < 3 && !opened; i++) {
    await p.$eval('[data-up-open]', x => { x.scrollIntoView({ block: 'center' }); x.click(); });
    opened = await p.waitForSelector('#upConfirm[open]', { timeout: 3000 }).then(() => true).catch(() => false);
  }
  if (!opened) {
    const st = await p.evaluate(() => ({ btn: document.querySelector('[data-up-open]')?.outerHTML.slice(0, 200), dlg: !!document.getElementById('upConfirm'), js: typeof HTMLDialogElement }));
    throw new Error('the confirmation dialog did not open: ' + JSON.stringify(st));
  }
  ok(await p.$eval('[data-up-submit]', e => e.disabled), 'dialog: Update now disabled before typing UPDATE');
  await p.type('#upConfirm input[name=confirm]', 'update');
  ok(await p.$eval('[data-up-submit]', e => !e.disabled), 'dialog: enabled after typing UPDATE');
  await p.click('[data-up-submit]');

  // live progress
  await p.waitForSelector('#upProgress:not([hidden])', { timeout: 10000 });
  ok(true, 'progress panel shown');
  const stages = new Set();
  let reloaded = false;
  const t0 = Date.now();
  while (Date.now() - t0 < 120000) {
    const st = await p.evaluate(() => { const li = document.querySelector('#upSteps li.now'); const bar = document.getElementById('upBar'); return { now: li ? li.dataset.stage : '', ok: [...document.querySelectorAll('#upSteps li.ok')].map(x => x.dataset.stage), pct: bar ? bar.value : -1, url: location.href, done: !!document.getElementById('upResult') }; }).catch(() => ({ now: '', ok: [], pct: -1, url: '', done: false }));
    if (st.now) { stages.add(st.now); }
    // stages the page marks as finished while the update is still running count too: on a fast server the stages
    // before "apply" can all finish between two samples (only "apply" is held, by the test's pause)
    if (!st.done) { st.ok.forEach((k) => stages.add(k)); }
    if (st.done || /job=/.test(st.url)) { break; }
    if (!reloaded && stages.has('apply')) {
      // the browser reloads in the middle of the update: the page shows the same job and keeps following it
      reloaded = true;
      await p.reload({ waitUntil: 'domcontentloaded' });
      const vis = await p.$eval('#upProgress', e => !e.hidden && e.dataset.id !== '0').catch(() => false);
      ok(vis, 'after a reload during the update the progress is shown again');
    }
    await wait(150);
  }
  await p.waitForSelector('#upResult', { timeout: 60000 });
  ok(stages.size >= 2, 'progress showed the stages as they ran', [...stages].join(' → '));
  ok(reloaded, 'the page was reloaded during the update');
  const res = await p.$eval('#upResult', e => e.innerText);
  ok(res.includes('Ridhu CMS has been successfully updated!'), 'result: successfully updated');
  ok(/Previous version\s*1\.2\.0/.test(res) && new RegExp('Current version\\s*' + reEscape(args.version)).test(res), 'result: previous and current version');
  ok(/Backup\s*Verified/.test(res) && /Database migrations\s*Successful/.test(res) && /Installation verification\s*Passed/.test(res), 'result: backup verified, migrations successful, verification passed');

  // phone width: nothing wider than the screen
  await p.setViewport({ width: 375, height: 800 });
  await p.goto(BASE + '/admin/updates.php', { waitUntil: 'networkidle2' });
  const over = await p.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  ok(over <= 1, 'phone width: no horizontal scrolling', over + ' px');
  ok(errs.length === 0, 'no JavaScript errors', errs.join(' | '));
} catch (e) {
  ok(false, 'browser test crashed', e.message);
} finally {
  await b.close();
}
console.log(`\n${fail === 0 ? 'PASSED' : 'FAILED'}: ${pass} passed, ${fail} failed`);
process.exit(fail === 0 ? 0 : 1);
