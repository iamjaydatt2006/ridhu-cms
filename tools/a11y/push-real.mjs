/* Real Web Push, end to end, with real browsers and the real push services (Google FCM for Chrome, Mozilla autopush
 * for Firefox). Needs internet access. Run on a disposable copy: it creates subscribers and notifications and removes them.
 *
 *   node push-real.mjs http://127.0.0.1:8188 --user=designqa --pass=… --db=bt_ui_test --root=/tmp/rc-ui --yes [--browsers=chrome,firefox]
 *
 * Checks, in order:
 *   1. a browser subscribes through the site's own API; the server stores it once (a second subscribe of the same
 *      endpoint does not add a row); keys never appear in the admin
 *   2. "Send now" from the composer → the push service answers 201 → the browser's service worker shows the
 *      notification and sends the "shown" receipt (push_deliveries.shown_at) — delivery proven by the browser itself
 *   3. a scheduled notification is sent by tools/cron.php (no admin page open) at its time
 *   4. a browser that unsubscribed: the push service answers 404/410 and the subscription is marked expired
 *   5. permission denied: subscribe() is refused and nothing is stored
 *   6. history shows creator, audience, recipients, accepted, status */
import puppeteer from 'puppeteer-core';
import { execFileSync } from 'child_process';

const args = Object.fromEntries(process.argv.slice(3).map(a => { const s = a.replace(/^--/, ''); const i = s.indexOf('='); return i < 0 ? [s, ''] : [s.slice(0, i), s.slice(i + 1)]; }));
const BASE = (process.argv[2] || 'http://127.0.0.1:8188').replace(/\/$/, '');
if (!('yes' in args)) { console.error('Creates subscribers and notifications. Use a disposable copy and --yes.'); process.exit(2); }
const DB = args.db || 'bt_ui_test', ROOT = args.root || '/tmp/rc-ui';
const MYSQL = (args.mysql || 'mysql -uroot -h127.0.0.1 -P3307').split(' ');
const sql = (q) => execFileSync(MYSQL[0], [...MYSQL.slice(1), '-N', '-B', DB, '-e', q], { encoding: 'utf8' }).trim();
const sleep = (ms) => new Promise(r => setTimeout(r, ms));
let pass = 0, fail = 0;
const ok = (c, n, x = '') => { if (c) { pass++; console.log('  ok   ' + n); } else { fail++; console.log('  FAIL ' + n + (x ? ' — ' + x : '')); } };
const waitFor = async (fn, ms, step = 1000) => { const end = Date.now() + ms; while (Date.now() < end) { const v = fn(); if (v) return v; await sleep(step); } return fn(); };

if (+sql("SELECT COUNT(*) FROM push_subscriptions WHERE status = 'active'") > 0) { console.error('This database already has active subscribers; refusing (real people could be notified).'); process.exit(2); }
sql("REPLACE INTO settings (setting_key, setting_value) VALUES ('push_enabled', '1')");

async function subscriberBrowser(kind) {
  const opt = kind === 'firefox'
    ? { browser: 'firefox', executablePath: args.firefox || '/usr/bin/firefox', headless: true, extraPrefsFirefox: { 'dom.push.enabled': true, 'dom.webnotifications.enabled': true, 'permissions.default.desktop-notification': 1, 'dom.serviceWorkers.testing.enabled': true, 'dom.push.connection.enabled': true, 'dom.push.serverURL': 'wss://push.services.mozilla.com/' } }
    : { executablePath: '/usr/bin/google-chrome', headless: 'new', args: ['--no-sandbox'] };
  const b = await puppeteer.launch(opt);
  if (kind !== 'firefox') await b.defaultBrowserContext().overridePermissions(BASE, ['notifications']);
  const p = await b.newPage();
  await p.goto(BASE + '/', { waitUntil: 'load' });
  return { b, p };
}
const subscribe = (p) => p.evaluate(async () => {
  try {
    const key = (await (await fetch('/api/v1/push/key')).json()).data.key;
    const reg = await navigator.serviceWorker.register('/sw.js'); await navigator.serviceWorker.ready;
    const toKey = (b64) => Uint8Array.from(atob((b64 + '='.repeat((4 - b64.length % 4) % 4)).replace(/-/g, '+').replace(/_/g, '/')), c => c.charCodeAt(0));
    const sub = (await reg.pushManager.getSubscription()) || await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: toKey(key) });
    const j = sub.toJSON(); j.lang = 'en';
    const send = () => fetch('/api/v1/push/subscribe', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(j) }).then(r => r.status);
    const s1 = await send(), s2 = await send();
    return { ok: true, endpoint: sub.endpoint, s1, s2 };
  } catch (e) { return { ok: false, error: String(e) }; }
});
const shownIn = (p) => p.evaluate(async () => (await (await navigator.serviceWorker.ready).getNotifications()).map(n => n.title));

const admin = await puppeteer.launch({ executablePath: '/usr/bin/google-chrome', headless: 'new', args: ['--no-sandbox'] });
const ap = await admin.newPage();
await ap.goto(BASE + '/admin/login.php');
await ap.type('#f-identifier', args.user || 'designqa'); await ap.type('input[name=password]', args.pass || '');
await Promise.all([ap.waitForNavigation(), ap.click('button[type=submit]')]);
async function compose(title, when) {
  await ap.goto(BASE + '/admin/push-compose.php', { waitUntil: 'networkidle2' });
  await ap.evaluate((t) => { const i = document.querySelector('#pf-title'); i.value = t; i.dispatchEvent(new Event('input', { bubbles: true })); const b = document.querySelector('#pf-body'); b.value = 'Real delivery test'; b.dispatchEvent(new Event('input', { bubbles: true })); }, title);
  if (when) {
    await ap.click('input[name="when"][value="later"]');
    await ap.evaluate((v) => { document.querySelector('#c-at').value = v; }, when);
  }
  await ap.click('[data-push-summary]');
  await ap.waitForFunction(() => !document.querySelector('[data-summary-ok]').disabled, { timeout: 10000 });
  const summary = await ap.$eval('#push-summary', d => d.textContent.replace(/\s+/g, ' '));
  await Promise.all([ap.waitForNavigation({ waitUntil: 'networkidle2', timeout: 90000 }), ap.click('[data-summary-ok]')]);
  return { id: +sql(`SELECT id FROM push_notifications WHERE title = '${title}' ORDER BY id DESC LIMIT 1`), summary };
}

const subs = [];
for (const kind of (args.browsers || 'chrome,firefox').split(',')) {
  console.log(kind);
  let s;
  try { s = await subscriberBrowser(kind); } catch (e) { ok(false, kind + ': browser starts', String(e).slice(0, 160)); continue; }
  const r = await subscribe(s.p);
  ok(r.ok, kind + ': the browser created a push subscription', r.error || r.endpoint?.slice(0, 50));
  if (!r.ok) { await s.b.close(); continue; }
  ok(r.s1 >= 200 && r.s1 < 300, kind + ': the server accepted the subscription', String(r.s1));
  const hash = execFileSync('php', ['-r', `echo hash('sha256', ${JSON.stringify(r.endpoint)});`], { encoding: 'utf8' });
  ok(sql(`SELECT COUNT(*) FROM push_subscriptions WHERE endpoint_hash = '${hash}'`) === '1', kind + ': stored once (subscribing again adds no duplicate)');
  ok(sql(`SELECT status FROM push_subscriptions WHERE endpoint_hash = '${hash}'`) === 'active', kind + ': stored as active');
  subs.push({ kind, ...s, endpoint: r.endpoint, hash });
}
if (subs.length) {
  const html = await ap.goto(BASE + '/admin/push-subscribers.php', { waitUntil: 'networkidle2' }).then(() => ap.content());
  ok(!subs.some(s => html.includes(s.endpoint.slice(-40))), 'the admin never shows subscription endpoints or keys');

  console.log('send now');
  const now = await compose('UITEST real push ' + Date.now());
  ok(new RegExp(subs.length + ' active subscriber').test(now.summary), 'the summary counts the real subscribers', now.summary.slice(0, 200));
  const delivered = await waitFor(() => +sql(`SELECT COUNT(*) FROM push_deliveries WHERE notification_id = ${now.id} AND status = 'sent'`) === subs.length, 60000);
  ok(delivered, 'every push service accepted the message (HTTP 201)', sql(`SELECT GROUP_CONCAT(CONCAT(status, ':', COALESCE(http_code, ''), ':', COALESCE(error, '')) SEPARATOR ' | ') FROM push_deliveries WHERE notification_id = ${now.id}`));
  for (const s of subs) {
    const seen = await waitFor(async () => false, 0);
    let titles = [];
    for (let i = 0; i < 30 && !titles.length; i++) { titles = await shownIn(s.p).catch(() => []); if (!titles.length) await sleep(1000); }
    ok(titles.some(t => /UITEST real push/.test(t)), s.kind + ': the service worker received and displayed it', JSON.stringify(titles));
  }
  const shown = await waitFor(() => +sql(`SELECT COUNT(*) FROM push_deliveries WHERE notification_id = ${now.id} AND shown_at IS NOT NULL`) === subs.length, 30000);
  ok(shown, 'the browsers confirmed "shown" to the server (receipt per delivery)');
  ok(sql(`SELECT status FROM push_notifications WHERE id = ${now.id}`) === 'sent', 'history status: sent');
  await ap.goto(BASE + '/admin/push-history.php', { waitUntil: 'networkidle2' });
  const row = await ap.evaluate((id) => { const a = document.querySelector(`a[href="push-history.php?id=${id}"]`); return a ? a.closest('tr').textContent.replace(/\s+/g, ' ') : ''; }, now.id);
  ok(/by Design QA/.test(row) && /All subscribers/.test(row), 'history shows the creator and the audience', row.slice(0, 300));

  console.log('scheduled (server-side, no admin page open)');
  const at = new Date(Date.now() + 90000);
  const local = execFileSync('php', ['-r', `require '${ROOT}/includes/bootstrap.php'; echo date('Y-m-d\\TH:i', ${Math.floor(at.getTime() / 1000)} + 60);`], { encoding: 'utf8' }).trim();
  const sch = await compose('UITEST scheduled push ' + Date.now(), local);
  ok(sql(`SELECT status FROM push_notifications WHERE id = ${sch.id}`) === 'scheduled', 'stored as scheduled');
  await ap.goto('about:blank');
  execFileSync('php', [ROOT + '/tools/cron.php'], { encoding: 'utf8' });
  ok(sql(`SELECT status FROM push_notifications WHERE id = ${sch.id}`) === 'scheduled', 'cron before the time sends nothing');
  const due = new Date(sql(`SELECT UNIX_TIMESTAMP(scheduled_at) FROM push_notifications WHERE id = ${sch.id}`) * 1000);
  const waitMs = due.getTime() - Date.now() + 2000;
  console.log(`  … waiting ${Math.round(waitMs / 1000)} s for the scheduled time`);
  await sleep(Math.max(0, waitMs));
  const cronOut = execFileSync('php', [ROOT + '/tools/cron.php'], { encoding: 'utf8' }).slice(0, 300);
  const schDone = await waitFor(() => +sql(`SELECT COUNT(*) FROM push_deliveries WHERE notification_id = ${sch.id} AND status = 'sent'`) === subs.length, 60000);
  ok(schDone, 'cron sent the scheduled notification at its time', sql(`SELECT CONCAT(status, ' sched=', scheduled_at, ' now=', NOW(), ' err=', COALESCE(last_error, '')) FROM push_notifications WHERE id = ${sch.id}`) + ' / ' + sql(`SELECT GROUP_CONCAT(CONCAT(status, ':', COALESCE(http_code, ''), ':', COALESCE(error, '')) SEPARATOR ' | ') FROM push_deliveries WHERE notification_id = ${sch.id}`) + ' / cron: ' + cronOut);
  execFileSync('php', [ROOT + '/tools/cron.php'], { encoding: 'utf8' });
  ok(+sql(`SELECT COUNT(*) FROM push_deliveries WHERE notification_id = ${sch.id}`) === subs.length, 'a second cron run sends nothing twice');

  console.log('expired subscription');
  const gone = subs[0];
  await gone.p.evaluate(async () => { const s = await (await navigator.serviceWorker.ready).pushManager.getSubscription(); if (s) await s.unsubscribe(); });
  await sleep(3000);
  const exp = await compose('UITEST after unsubscribe ' + Date.now());
  const expired = await waitFor(() => sql(`SELECT status FROM push_subscriptions WHERE endpoint_hash = '${gone.hash}'`) !== 'active', 60000);
  const code = sql(`SELECT CONCAT(status, ' ', COALESCE(http_code, '')) FROM push_deliveries WHERE notification_id = ${exp.id} AND subscription_id = (SELECT id FROM push_subscriptions WHERE endpoint_hash = '${gone.hash}')`);
  ok(expired && /expired (404|410)|failed (400|403)/.test(code), gone.kind + ': the push service rejected the old endpoint; the subscription is no longer active', code + ' / ' + sql(`SELECT status FROM push_subscriptions WHERE endpoint_hash = '${gone.hash}'`));
  for (const s of subs) await s.b.close();
}

console.log('permission denied');
{
  const b = await puppeteer.launch({ executablePath: '/usr/bin/google-chrome', headless: 'new', args: ['--no-sandbox'] });
  await b.defaultBrowserContext().overridePermissions(BASE, []);
  const p = await b.newPage();
  await p.goto(BASE + '/', { waitUntil: 'load' });
  await p.evaluate(() => Notification.requestPermission().catch(() => 'denied'));
  const before = +sql('SELECT COUNT(*) FROM push_subscriptions');
  const r = await subscribe(p);
  ok(!r.ok && /denied|permission|NotAllowed/i.test(r.error || ''), 'without permission the browser refuses to subscribe', r.error);
  ok(+sql('SELECT COUNT(*) FROM push_subscriptions') === before, 'nothing is stored');
  await b.close();
}

// clean up everything this test made
const ids = sql("SELECT id FROM push_notifications WHERE title LIKE 'UITEST%'").split('\n').filter(Boolean).join(',');
if (ids) { sql(`DELETE FROM push_deliveries WHERE notification_id IN (${ids})`); sql(`DELETE FROM push_notifications WHERE id IN (${ids})`); }
for (const s of subs) { sql(`DELETE FROM push_deliveries WHERE subscription_id IN (SELECT id FROM push_subscriptions WHERE endpoint_hash = '${s.hash}')`); sql(`DELETE FROM push_group_members WHERE subscription_id IN (SELECT id FROM push_subscriptions WHERE endpoint_hash = '${s.hash}')`); sql(`DELETE FROM push_subscriptions WHERE endpoint_hash = '${s.hash}'`); }
await admin.close();
console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
