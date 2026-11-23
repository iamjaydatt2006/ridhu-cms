/* Admin → Messages layout in real Chrome at 14 widths (320 … 1920) and at 90 / 110 / 125 % zoom, plus the phone
 * list ⇄ message flow with the browser's Back and Forward buttons.
 *
 *   node messages-layout.mjs http://127.0.0.1:8189 --user=… --pass=… --db=NAME --mysql="mysql -h127.0.0.1 -uroot" --yes
 *
 * CHANGES DATA (test copies only, --yes): adds three messages (one with a very long name, address, subject, link
 * and word; one with two replies) and removes them at the end. The functions (search, filters, read / unread,
 * reply over SMTP, delete, bulk actions, pagination) are tested by ui-flows.mjs.
 *
 * Checks at every width: no sideways scrolling; wide screens (over 860 px): two panels side by side, the list
 * 280–440 px and the message the rest, not overlapping, the list as tall as its content (not stretched to a long
 * message); the message header: the sender line uses the panel's width, subject, sender, address, date and the actions never overlap and stay inside the
 * panel, long subjects and addresses wrap; the message, its replies and the reply form share one reading measure;
 * buttons do not overflow; narrow screens (860 px and less): one view at a time, "Back to messages", actions inside
 * the screen and at least 44 px high on touch screens; the inbox-wide buttons are hidden while a message is open;
 * Back returns to the list with the message still marked and focused, Forward opens it again; no JavaScript errors.
 */
import puppeteer from 'puppeteer-core';
import { existsSync } from 'fs';
import { execFileSync } from 'child_process';

const args = Object.fromEntries(process.argv.slice(3).map(a => { const s = a.replace(/^--/, ''); const i = s.indexOf('='); return i < 0 ? [s, ''] : [s.slice(0, i), s.slice(i + 1)]; }));
if (!('yes' in args) || !args.db) { console.error('Test copies only: --yes --db=NAME --mysql="mysql …"'); process.exit(2); }
const BASE = (process.argv[2] || 'http://127.0.0.1:8189').replace(/\/$/, '');
const MYSQL = (args.mysql || 'mysql -h127.0.0.1 -uroot').split(/\s+/);
const sql = q => execFileSync(MYSQL[0], [...MYSQL.slice(1), '-N', '-B', args.db], { input: q, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'] }).trim();
const chrome = args.chrome || ['/usr/bin/google-chrome', '/usr/bin/google-chrome-stable', '/usr/bin/chromium'].find(existsSync);
const WIDTHS = [320, 360, 375, 390, 414, 480, 600, 768, 1024, 1280, 1366, 1440, 1600, 1920];
let pass = 0, fail = 0;
const ok = (c, m, d = '') => { if (c) pass++; else { fail++; console.log('FAIL ' + m + (d !== '' ? ' — ' + String(d).slice(0, 400) : '')); } };
const wait = ms => new Promise(r => setTimeout(r, ms));

const TAG = 'msglayout-' + Date.now().toString(36);
sql(`INSERT INTO contact_messages (name, email, subject, body, is_read, ip, created_at) VALUES
 ('Aanya Venkataraghavan-Subramaniam ${TAG}', 'aanya.venkataraghavan.subramaniam.${TAG}@verylongcorporatedomain-example-newsroom.co.in', 'A very long subject line about a correction request for yesterday''s front-page story on the municipal budget and water supply', 'Please see https://example.com/a/very/long/link/that/has/no/spaces/and/keeps/going/and/going/until/it/would/overflow/any/narrow/screen/index.html?query=1&more=2\\n\\nSupercalifragilisticexpialidociousPneumonoultramicroscopicsilicovolcanoconiosisFloccinaucinihilipilification\\n\\nThanks.', 0, '127.0.0.1', NOW()),
 ('Jaydatt ${TAG}', '${TAG}@example.com', 'SMTP Test Email – The Ridhu Times', '${'Hello,\\n\\nThis is a test email from The Ridhu Times. We are testing our SMTP email configuration to ensure that outgoing emails are being sent and delivered successfully.\\n\\n'.repeat(6)}Regards,\\nThe Ridhu Times', 1, '127.0.0.1', NOW() - INTERVAL 1 MINUTE),
 ('R ${TAG}', 'r.${TAG}@example.com', 'Tip', 'Short.', 0, '127.0.0.1', NOW() - INTERVAL 2 MINUTE)`);
const ids = sql(`SELECT id FROM contact_messages WHERE email LIKE '%${TAG}%' ORDER BY id`).split('\n').map(Number);
const [longId, replId] = ids;
sql(`INSERT INTO contact_message_replies (message_id, user_id, to_email, subject, body, status, transport, error, created_at) VALUES
 (${replId}, (SELECT id FROM users ORDER BY id LIMIT 1), '${TAG}@example.com', 'Re: SMTP Test Email', 'Hello,\\n\\nThank you. This confirms that the SMTP email configuration is working correctly.\\n\\nRegards,\\nThe Ridhu Times', 'sent', 'smtp', '', NOW()),
 (${replId}, (SELECT id FROM users ORDER BY id LIMIT 1), '${TAG}@example.com', 'Re: SMTP Test Email', 'Second reply.', 'failed', 'smtp', 'SMTP 550 mailbox unavailable', NOW())`);
const cleanup = () => { sql(`DELETE FROM contact_message_replies WHERE message_id IN (${ids.join(',')})`); sql(`DELETE FROM contact_messages WHERE id IN (${ids.join(',')})`); };

const b = await puppeteer.launch({ executablePath: chrome, headless: 'new', args: ['--no-sandbox'] });
const p = await b.newPage();
const errs = [];
p.on('pageerror', e => errs.push(e.message));
p.on('console', m => { if (m.type() === 'error' && !/favicon|status of 404/.test(m.text())) errs.push(m.text()); });
try {
await p.goto(BASE + '/admin/login.php', { waitUntil: 'networkidle2' });
await p.type('input[name=identifier]', args.user || ''); await p.type('input[name=password]', args.pass || '');
await Promise.all([p.waitForNavigation(), p.click('button[type=submit]')]);
const q = encodeURIComponent(TAG);

/** layout of the inbox with message `id` open */
const geo = () => p.evaluate(() => {
  const R = e => { if (!e) return null; const r = e.getBoundingClientRect(); return { l: r.left, r: r.right, t: r.top, b: r.bottom, w: r.width, h: r.height }; };
  const vis = e => e && getComputedStyle(e).display !== 'none' && e.getBoundingClientRect().width > 0;
  const hit = (a, c) => a && c && a.l < c.r - 1 && a.r > c.l + 1 && a.t < c.b - 1 && a.b > c.t + 1;
  const list = document.querySelector('.inbox-list'), view = document.querySelector('.inbox-view'), iv = view.querySelector('.iv');
  const h2 = iv && iv.querySelector('h2'), from = iv && iv.querySelector('.iv-from'), act = iv && iv.querySelector('.iv-act'), body = iv && iv.querySelector('.iv-body');
  const btns = act ? [...act.querySelectorAll('.btn')].map(R) : [];
  const vr = R(view);
  const lastItem = [...list.querySelectorAll('.inbox-items > li')].pop(), pager = list.querySelector('.inbox-pager');
  const chW = (() => { const s = document.createElement('span'); s.textContent = '0'.repeat(100); s.style.cssText = 'position:absolute;visibility:hidden;white-space:nowrap'; body && body.appendChild(s); const w = s.getBoundingClientRect().width / 100; s.remove(); return w; })();
  const measure = el => { if (!el) return null; const cs = getComputedStyle(el); return el.getBoundingClientRect().width - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight); };
  return {
    over: document.documentElement.scrollWidth - document.documentElement.clientWidth, vw: document.documentElement.clientWidth,
    listVis: vis(list), viewVis: vis(view), list: R(list), view: vr,
    listFits: !lastItem || Math.abs(R(list).b - (pager && pager.getBoundingClientRect().height ? R(pager).b : R(lastItem).b)) < 3,
    h2: R(h2), from: R(from), act: R(act), btns, back: iv && vis(iv.querySelector('.iv-back')) ? R(iv.querySelector('.iv-back')) : null,
    backText: iv ? (iv.querySelector('.iv-back') || {}).textContent : '',
    overlap: [hit(R(h2), R(act)) && 'subject/actions', hit(R(from), R(act)) && 'sender/actions', ...btns.map((x, i) => btns.some((y, j) => j !== i && hit(x, y)) && 'button/button')].filter(Boolean),
    inside: [R(h2), R(from), R(act), R(body), ...btns].filter(Boolean).every(x => x.l >= vr.l - 0.5 && x.r <= vr.r + 0.5),
    wraps: [h2, from, body].filter(Boolean).every(e => e.scrollWidth <= e.clientWidth + 1),
    bodyCh: body ? measure(body) / chW : 0, ch: chW,
    rlistW: iv && vis(iv.querySelector('.iv-rlist')) ? iv.querySelector('.iv-rlist').getBoundingClientRect().width : null, bodyW: measure(body),
    pageActs: vis(document.querySelector('.page-head .page-actions')),
    minBtnH: btns.length ? Math.min(...btns.map(x => x.h)) : 0,
    active: (document.querySelector('.inbox-items li:has(> .im.is-active)') || {}).className || '',
  };
});

for (const w of WIDTHS) {
  const touch = w < 1024;
  await p.setViewport({ width: w, height: 900, isMobile: w < 768, hasTouch: touch });
  for (const [id, label] of [[longId, 'long message'], [replId, 'message with replies']]) {
    await p.goto(`${BASE}/admin/messages.php?q=${q}&id=${id}`, { waitUntil: 'networkidle2' }); await wait(200);
    const g = await geo();
    const t = `${w} px, ${label}: `;
    ok(g.over <= 0, t + 'no sideways scrolling', g.over);
    if (w > 860) {
      ok(g.listVis && g.viewVis && g.list.r <= g.view.l, t + 'list and message side by side', JSON.stringify([g.list, g.view]));
      ok(g.list.w >= 279 && g.list.w <= 441, t + 'the list is 280–440 px wide (' + Math.round(g.list.w) + ')');
      ok(g.view.w >= g.list.w, t + 'the message panel takes the rest (' + Math.round(g.view.w) + ')');
      ok(g.listFits, t + 'the list is as tall as its content (not stretched)');
      ok(!g.back && g.pageActs, t + 'no Back button; the inbox buttons are shown');
    } else {
      ok(!g.listVis && g.viewVis, t + 'one view at a time: the message', JSON.stringify([g.listVis, g.viewVis]));
      ok(g.back && /Back to messages/.test(g.backText) && g.back.r <= g.vw, t + '"Back to messages" is shown');
      ok(!g.pageActs, t + 'the inbox-wide buttons are hidden while a message is open');
      if (touch) ok(g.minBtnH >= 43.5, t + 'actions at least 44 px high', g.minBtnH);
    }
    ok(g.overlap.length === 0, t + 'subject, sender and actions never overlap', g.overlap.join(', '));
    ok(g.from.w >= g.view.w * 0.8, t + 'the sender line uses the panel width (not squeezed beside the actions)', Math.round(g.from.w) + ' of ' + Math.round(g.view.w));
    ok(g.inside, t + 'header, actions and text stay inside the panel');
    ok(g.wraps, t + 'long subjects, addresses, links and words wrap');
    ok(g.bodyCh <= 76 && (w < 900 || g.bodyCh >= 40), t + 'reading measure ≈' + Math.round(g.bodyCh) + ' characters');
    if (g.rlistW !== null) ok(Math.abs(g.rlistW - g.bodyW) <= 2 || g.rlistW <= g.bodyW + 2, t + 'replies share the message measure', g.rlistW + ' / ' + g.bodyW);
    if (w > 860) ok(/bulk-row/.test(g.active), t + 'the open message is marked in the list');
  }
}

// zoom: 90 / 110 / 125 % of a 1440 px window (the CSS width shrinks or grows, text and buttons scale)
for (const [z, cssW] of [[0.9, 1600], [1.1, 1309], [1.25, 1152]]) {
  await p.setViewport({ width: cssW, height: Math.round(900 / z), deviceScaleFactor: z });
  await p.goto(`${BASE}/admin/messages.php?q=${q}&id=${longId}`, { waitUntil: 'networkidle2' }); await wait(200);
  const g = await geo();
  ok(g.over <= 0 && g.overlap.length === 0 && g.inside && g.wraps && g.listVis && g.viewVis, `zoom ${Math.round(z * 100)} %: two panels, nothing overlaps or overflows`, JSON.stringify({ over: g.over, ov: g.overlap, inside: g.inside, wraps: g.wraps }));
}

// phones: list ⇄ message with the browser's Back and Forward
await p.setViewport({ width: 390, height: 844, isMobile: true, hasTouch: true });
await p.goto(`${BASE}/admin/messages.php?q=${q}`, { waitUntil: 'networkidle2' }); await wait(200);
let g = await geo();
ok(g.listVis && !g.viewVis && g.pageActs, '390 px: the list first, with the inbox buttons');
const histLen = await p.evaluate(() => history.length);
await p.tap(`.im[data-id="${replId}"]`); await wait(500);
g = await geo();
ok(!g.listVis && g.viewVis && g.back, '390 px: tapping a message shows it, with Back to messages');
ok(await p.evaluate((id) => new URL(location.href).searchParams.get('id') === String(id) && history.length > 0, replId) && await p.evaluate(() => history.length) === histLen + 1, '390 px: opening a message is a step in the history');
await p.goBack({ waitUntil: 'networkidle0' }).catch(() => {}); await wait(400);
g = await geo();
const foc = await p.evaluate(() => document.activeElement && document.activeElement.getAttribute('data-id'));
ok(g.listVis && !g.viewVis && foc === String(replId) && /is-active|bulk/.test(g.active), "390 px: the browser's Back returns to the list, the message still marked and focused", JSON.stringify({ list: g.listVis, foc, active: g.active }));
ok(await p.evaluate(() => !new URL(location.href).searchParams.get('id')), '390 px: the address is the list again');
await p.goForward({ waitUntil: 'networkidle0' }).catch(() => {}); await wait(400);
g = await geo();
ok(!g.listVis && g.viewVis, "390 px: the browser's Forward opens the message again");
await p.tap('.iv-back'); await wait(400);
g = await geo();
ok(g.listVis && !g.viewVis && await p.evaluate(() => !new URL(location.href).searchParams.get('id')), '390 px: "Back to messages" returns to the list');
// a message opened from its address (a link, a reload) also returns to the list
await p.goto(`${BASE}/admin/messages.php?q=${q}&id=${longId}`, { waitUntil: 'networkidle2' }); await wait(200);
await p.tap('.iv-back'); await wait(400);
g = await geo();
ok(g.listVis && !g.viewVis && await p.evaluate(id => document.activeElement && document.activeElement.getAttribute('data-id') === String(id), longId), '390 px: from a link to a message, Back to messages shows the list with that message focused');

ok(errs.length === 0, 'no JavaScript errors', [...new Set(errs)].slice(0, 3).join(' | '));
} catch (e) { ok(false, 'the test ran to the end', e.stack); }
finally { await b.close(); cleanup(); }
console.log(`${fail === 0 ? 'PASSED' : 'FAILED'}: ${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
