/* Browser tests of the admin flows changed in the "CMS improvement" work: push confirmation dialog, Messages,
 * Assignments, featured image upload. Real Chrome (puppeteer-core), real server, real database checks.
 *
 *   node ui-flows.mjs http://127.0.0.1:8188 --user=designqa --pass=… --db=bt_ui_test [--mysql="mysql -uroot -h127.0.0.1 -P3307"]
 *        [--smtp-dir=/tmp/smtp-out] [--only=push,messages,assign,upload] [--yes]
 *
 * It creates and then removes its own records (messages with subject "UITEST …", a story "UITEST assignment …",
 * uploads named uitest-*). It changes data, so it refuses to run without --yes; run it on a disposable copy. */
import puppeteer from 'puppeteer-core';
import { execFileSync } from 'child_process';
import { writeFileSync, readdirSync, readFileSync, existsSync, mkdtempSync } from 'fs';
import { tmpdir } from 'os';
import { join } from 'path';
import net from 'net';

const args = Object.fromEntries(process.argv.slice(3).map(a => { const s = a.replace(/^--/, ''); const i = s.indexOf('='); return i < 0 ? [s, ''] : [s.slice(0, i), s.slice(i + 1)]; }));
const BASE = (process.argv[2] || 'http://127.0.0.1:8188').replace(/\/$/, '');
if (!('yes' in args)) { console.error('This test creates and deletes records. Run it on a disposable copy with --yes.'); process.exit(2); }
const DB = args.db || 'bt_ui_test';
const MYSQL = (args.mysql || 'mysql -uroot -h127.0.0.1 -P3307').split(' ');
const ONLY = (args.only || 'push,messages,assign,upload,teams').split(',');
const SMTP_DIR = args['smtp-dir'] || '/tmp/smtp-out';
const sql = (q) => execFileSync(MYSQL[0], [...MYSQL.slice(1), '-N', '-B', DB, '-e', q], { encoding: 'utf8' }).trim();
const esc = (s) => String(s).replace(/\\/g, '\\\\').replace(/'/g, "\\'");
let pass = 0, fail = 0;
const ok = (cond, name, extra = '') => { if (cond) { pass++; console.log('  ok   ' + name); } else { fail++; console.log('  FAIL ' + name + (extra ? ' — ' + extra : '')); } };
const sleep = (ms) => new Promise(r => setTimeout(r, ms));

const browser = await puppeteer.launch({ executablePath: '/usr/bin/google-chrome', headless: 'new', args: ['--no-sandbox'] });
const page = await browser.newPage();
const errors = [];
page.on('pageerror', e => errors.push(e.message));
page.on('dialog', d => { if (d.type() === 'beforeunload') { d.accept(); return; } errors.push('native dialog: ' + d.message()); d.dismiss(); });
await page.setViewport({ width: 1366, height: 900 });
async function login(p, user, pw) {
  await p.goto(BASE + '/admin/login.php', { waitUntil: 'networkidle2' });
  await p.type('#f-identifier', user); await p.type('input[name=password]', pw);
  await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle2' }), p.click('button[type=submit]')]);
}
await login(page, args.user || 'designqa', args.pass || '');
const go = (path, w = 1366, h = 900) => page.setViewport({ width: w, height: h }).then(() => page.goto(BASE + '/admin/' + path, { waitUntil: 'networkidle2' }));

/* ======================================================================== push confirmation dialog */
if (ONLY.includes('push')) {
  console.log('push confirmation dialog');
  const active = +sql("SELECT COUNT(*) FROM push_subscriptions WHERE status = 'active'");
  for (const [w, h] of [[320, 568], [375, 667], [425, 800], [768, 1024], [1024, 768], [1280, 720], [1440, 900], [1920, 1080]]) {
    await go('push-compose.php', w, h);
    await page.evaluate(() => { const t = document.querySelector('#pf-title'); t.value = 'UITEST title'; t.dispatchEvent(new Event('input', { bubbles: true })); const b = document.querySelector('#pf-body'); if (b) { b.value = 'Body'; b.dispatchEvent(new Event('input', { bubbles: true })); } });
    await page.evaluate(() => document.querySelector('[data-push-summary]').scrollIntoView({ block: 'center' }));
    await page.click('[data-push-summary]');
    await page.waitForFunction(() => document.querySelector('#push-summary').open && !/Counting/.test(document.querySelector('[data-summary-state]').textContent), { timeout: 8000 });
    const r = await page.evaluate(() => {
      const d = document.querySelector('#push-summary'), b = d.getBoundingClientRect();
      return { cx: b.left + b.width / 2, cy: b.top + b.height / 2, left: b.left, top: b.top, right: b.right, bottom: b.bottom, vw: innerWidth, vh: innerHeight,
        locked: getComputedStyle(document.documentElement).overflow === 'hidden', disabled: d.querySelector('[data-summary-ok]').disabled,
        state: d.querySelector('[data-summary-state]').textContent, focusIn: d.contains(document.activeElement), role: d.getAttribute('aria-labelledby'),
        hasDest: /Opens/.test(d.textContent) && /Subscribers/.test(d.textContent) && /Delivery/.test(d.textContent) && /When/.test(d.textContent) };
    });
    ok(Math.abs(r.cx - r.vw / 2) <= 2 && Math.abs(r.cy - r.vh / 2) <= 2, `${w}px: dialog centred`, JSON.stringify(r));
    ok(r.left >= 0 && r.top >= 0 && r.right <= r.vw && r.bottom <= r.vh, `${w}px: dialog inside the viewport`);
    ok(r.locked, `${w}px: page behind is scroll-locked`);
    ok(r.focusIn, `${w}px: focus moved into the dialog`);
    ok(r.hasDest, `${w}px: summary lists destination, subscribers, when, delivery`);
    if (active === 0) ok(r.disabled && /Nobody will receive/.test(r.state), `${w}px: zero subscribers → Send disabled with explanation`, r.state);
    if (w === 1366 || w === 1440) {
      for (let i = 0; i < 6; i++) await page.keyboard.press('Tab');
      ok(await page.evaluate(() => document.querySelector('#push-summary').contains(document.activeElement)), `${w}px: Tab stays inside the dialog`);
    }
    await page.keyboard.press('Escape');
    await sleep(100);
    const after = await page.evaluate(() => ({ open: document.querySelector('#push-summary').open, back: document.activeElement === document.querySelector('[data-push-summary]') }));
    ok(!after.open && after.back, `${w}px: Escape closes and focus returns to the button`);
  }
  // server-side refusal: "send now" to nobody never creates a notification
  if (active === 0) {
    await go('push-compose.php');
    const before = +sql('SELECT COUNT(*) FROM push_notifications');
    const html = await page.evaluate(async () => {
      const f = document.querySelector('#composer'), fd = new FormData(f);
      fd.set('title', 'UITEST nobody'); fd.set('action', 'send'); fd.set('when', 'now');
      const r = await fetch(f.getAttribute('action'), { method: 'POST', body: fd, credentials: 'same-origin' });
      return r.text();
    });
    ok(/Nobody would receive this notification/.test(html), 'server refuses "send now" with 0 recipients', (html.match(/alert-danger[^>]*>([^<]*)/) || [])[1] || html.slice(0, 200));
    ok(+sql('SELECT COUNT(*) FROM push_notifications') === before, 'no notification record was created for 0 recipients');
  }
}

/* ======================================================================== messages */
if (ONLY.includes('messages')) {
  console.log('messages');
  sql("DELETE FROM contact_messages WHERE subject LIKE 'UITEST%'");
  for (let i = 1; i <= 25; i++) sql(`INSERT INTO contact_messages (name, email, subject, body, is_read, ip, created_at) VALUES ('Tester ${i}', 'tester${i}@test.local', 'UITEST message ${i}', 'Body of test message ${i}.', 0, '127.0.0.1', NOW() - INTERVAL ${30 - i} MINUTE)`);
  sql("INSERT INTO contact_messages (name, email, subject, body, is_read, ip) VALUES ('<script>window.__xss=1</script>Evil', 'bounce@test.local', 'UITEST xss <img src=x onerror=window.__xss=2>', '<img src=x onerror=window.__xss=3> plain text', 0, '127.0.0.1')");
  const ids = sql("SELECT id FROM contact_messages WHERE subject LIKE 'UITEST%' ORDER BY id").split('\n').map(Number);
  await go('messages.php?q=UITEST');
  const first = await page.evaluate(() => ({ items: document.querySelectorAll('#mList .im').length, summary: (document.querySelector('.pg-bar') || {}).textContent || '', tabs: document.querySelector('.inbox-tabs').textContent.replace(/\s+/g, ' ') }));
  ok(first.items === 20, 'search: first page shows 20 messages', String(first.items));
  ok(/26/.test(first.summary), 'search: pager counts 26 matches', first.summary.trim());
  await go('messages.php?q=UITEST&page=2');
  ok(await page.evaluate(() => document.querySelectorAll('#mList .im').length) === 6, 'page 2 shows the remaining 6');
  await go('messages.php?q=UITEST&f=unread');
  const links = await page.evaluate(() => Array.from(document.querySelectorAll('.dyn-pager a')).map(a => a.getAttribute('href')));
  ok(links.length > 0 && links.every(h => /q=UITEST/.test(h) && /f=unread/.test(h)), 'pager links keep the search and the filter', links.join(' '));
  ok(await page.evaluate(() => window.__xss === undefined), 'message content is not executed (XSS)');
  ok(await page.evaluate(() => document.querySelector('#mList').textContent.includes('<script>window.__xss=1</script>Evil')), 'markup in a message is shown as text');
  // open a message: marked read
  const target = ids[24];
  await page.click(`#mList .im[data-id="${target}"]`);
  await page.waitForSelector(`#mDetail .iv[data-id="${target}"]`);
  await sleep(400);
  ok(sql(`SELECT is_read FROM contact_messages WHERE id = ${target}`) === '1', 'opening a message marks it read');
  ok(await page.evaluate(() => /[?&]id=\d+/.test(location.search)), 'the address names the open message');
  await page.click('#mDetail .js-toggle-read');
  await sleep(500);
  ok(sql(`SELECT is_read FROM contact_messages WHERE id = ${target}`) === '0', 'Mark unread stores unread');
  await page.click('#mDetail .js-toggle-read');
  await sleep(500);
  ok(sql(`SELECT is_read FROM contact_messages WHERE id = ${target}`) === '1', 'Mark read stores read');
  // reply through SMTP
  const before = existsSync(SMTP_DIR) ? readdirSync(SMTP_DIR).length : 0;
  await page.click('#mDetail .js-reply');
  await page.type('#mDetail textarea[name=body]', 'Thank you, UITEST reply body.');
  await page.click('#mDetail [data-reply-form] [type=submit]');
  await page.waitForFunction(() => /sent|not sent/i.test(document.querySelector('#mDetail .iv-reply-st').textContent) && !/Sending/.test(document.querySelector('#mDetail .iv-reply-st').textContent), { timeout: 15000 });
  const st = await page.evaluate(() => document.querySelector('#mDetail .iv-reply-st').textContent);
  ok(/accepted/.test(st), 'reply: success message only after the SMTP server accepted it', st);
  const mails = existsSync(SMTP_DIR) ? readdirSync(SMTP_DIR) : [];
  const newest = mails.sort().slice(-1)[0];
  ok(mails.length === before + 1 && readFileSync(join(SMTP_DIR, newest), 'utf8').includes('X-Fake-To: tester25@test.local'), 'reply: the SMTP server received it for the sender');
  ok(sql(`SELECT status FROM contact_message_replies WHERE message_id = ${target} ORDER BY id DESC LIMIT 1`) === 'sent', 'reply recorded as sent');
  ok(await page.evaluate(() => document.querySelectorAll('#mDetail .iv-r.is-sent').length === 1), 'reply shown in the message history');
  // refused recipient
  const bad = ids[25];
  await go('messages.php?q=UITEST&id=' + bad);
  await page.click('#mDetail .js-reply');
  await page.type('#mDetail textarea[name=body]', 'This one bounces.');
  await page.click('#mDetail [data-reply-form] [type=submit]');
  await page.waitForFunction(() => /not sent/i.test(document.querySelector('#mDetail .iv-reply-st').textContent), { timeout: 15000 }).catch(() => {});
  const st2 = await page.evaluate(() => document.querySelector('#mDetail .iv-reply-st').textContent);
  ok(/not sent/i.test(st2) && /recipient/i.test(st2), 'reply: a refused recipient is reported as not sent', st2);
  ok(sql(`SELECT status FROM contact_message_replies WHERE message_id = ${bad} ORDER BY id DESC LIMIT 1`) === 'failed', 'failed reply recorded as failed');
  // delete exactly one
  const delId = ids[10];
  await go('messages.php?q=UITEST&page=1&id=' + delId);
  const total0 = +sql("SELECT COUNT(*) FROM contact_messages");
  await page.click('#mDetail .js-del');
  await page.waitForSelector('dialog.dlg[open]');
  const dlgCentered = await page.evaluate(() => { const b = document.querySelector('dialog.dlg[open]').getBoundingClientRect(); return Math.abs(b.left + b.width / 2 - innerWidth / 2) < 3 && Math.abs(b.top + b.height / 2 - innerHeight / 2) < 3; });
  ok(dlgCentered, 'delete confirmation is a centred dialog');
  ok(await page.evaluate(() => document.activeElement.textContent.trim() === 'Cancel'), 'the destructive confirmation focuses Cancel');
  await page.evaluate(() => Array.from(document.querySelectorAll('dialog.dlg[open] button')).find(b => b.textContent.trim() === 'Delete').click());
  await sleep(700);
  ok(sql(`SELECT COUNT(*) FROM contact_messages WHERE id = ${delId}`) === '0' && +sql('SELECT COUNT(*) FROM contact_messages') === total0 - 1, 'delete removes exactly that one message');
  // bulk: mark two as read
  sql(`UPDATE contact_messages SET is_read = 0 WHERE id IN (${ids[22]}, ${ids[23]})`);
  await go('messages.php?q=UITEST&f=unread');
  for (const id of [ids[22], ids[23]]) {
    await page.evaluate((id) => { const li = document.querySelector(`#mList .im[data-id="${id}"]`).closest('li'); const c = li.querySelector('input[type=checkbox]'); c.click(); }, id);
  }
  await page.waitForSelector('[data-bulk-bar]:not([hidden]) [data-bulk-action="read"]', { timeout: 5000 }).catch(() => {});
  const hasBulk = await page.$('[data-bulk-bar]:not([hidden]) [data-bulk-action="read"]');
  ok(!!hasBulk, 'selecting messages shows the bulk bar');
  if (hasBulk) {
    await page.click('[data-bulk-action="read"]');
    await sleep(500);
    const go2 = await page.$('dialog.bulk-dlg[open] button[type=submit]');
    if (go2) await go2.click();
    await page.waitForFunction((a, b) => true, {}, ids[22], ids[23]);
    await sleep(2500);
    ok(sql(`SELECT SUM(is_read) FROM contact_messages WHERE id IN (${ids[22]}, ${ids[23]})`) === '2', 'bulk "Mark as Read" marks both');
  }
  // mobile: list, then the message full width, then back
  await go('messages.php?q=UITEST', 375, 740);
  const m1 = await page.evaluate(() => ({ list: getComputedStyle(document.querySelector('.inbox-list')).display, view: getComputedStyle(document.querySelector('.inbox-view')).display, ov: document.documentElement.scrollWidth - innerWidth }));
  ok(m1.list !== 'none' && m1.view === 'none' && m1.ov <= 0, '375px: only the list is shown, no sideways scroll', JSON.stringify(m1));
  await page.click('#mList .im');
  await sleep(300);
  const m2 = await page.evaluate(() => ({ list: getComputedStyle(document.querySelector('.inbox-list')).display, view: getComputedStyle(document.querySelector('.inbox-view')).display, back: !!document.querySelector('#mDetail [data-back]') && getComputedStyle(document.querySelector('#mDetail [data-back]')).display !== 'none', ov: document.documentElement.scrollWidth - innerWidth }));
  ok(m2.list === 'none' && m2.view !== 'none' && m2.back && m2.ov <= 0, '375px: the message replaces the list, with a Back button', JSON.stringify(m2));
  await page.click('#mDetail [data-back]');
  await sleep(200);
  ok(await page.evaluate(() => getComputedStyle(document.querySelector('.inbox-list')).display !== 'none'), '375px: Back returns to the list');
  await go('messages.php?q=zzzz-no-such-text');
  ok(await page.evaluate(() => /No messages match/.test(document.querySelector('#mList').textContent)), 'empty search result is explained');
  sql("DELETE FROM contact_messages WHERE subject LIKE 'UITEST%'");
}

/* ======================================================================== assignments */
if (ONLY.includes('assign')) {
  console.log('assignments');
  const title = 'UITEST assignment ' + Date.now();
  await go('assignments.php', 1920, 1080);
  ok(await page.evaluate(() => document.querySelector('#newAssign').hidden), 'the form is closed until "New assignment" is pressed');
  await page.click('[data-na-toggle]');
  ok(await page.evaluate(() => !document.querySelector('#newAssign').hidden && document.activeElement.id === 'na-title'), 'New assignment opens the form and focuses the headline');
  const widths = await page.evaluate(() => ({ form: document.querySelector('#newAssign').getBoundingClientRect().width, content: document.querySelector('.page-head').getBoundingClientRect().width }));
  ok(widths.form >= widths.content - 2, 'the form uses the full content width at 1920px', JSON.stringify(widths));
  const staff = sql("SELECT id FROM users WHERE status = 'active' AND role IN ('admin','editor','reporter','author') ORDER BY name").split('\n').map(Number);
  const editor = +sql("SELECT id FROM users WHERE status='active' AND role IN ('admin','editor') ORDER BY name LIMIT 1");
  const others = staff.filter(id => id !== editor);                 // the editor and the reporter are never also on the team
  const reporter = others[0], contrib = others[1], reviewer = others[2];
  await page.type('#na-title', title);
  await page.select('#na-cat', sql('SELECT id FROM categories ORDER BY id LIMIT 1'));
  await page.select('#na-rep', String(reporter));
  await page.select('#na-ed', String(editor));
  await page.select('#na-pri', 'high');
  await page.evaluate(() => { const d = document.querySelector('#na-dl'); d.value = '2030-01-15T14:30'; });
  await page.click(`#na-team [data-tp-row][data-id="${contrib}"] [data-tp-role="contributor"]`);
  await page.click(`#na-team [data-tp-row][data-id="${reviewer}"] [data-tp-role="contributor"]`);
  await page.click(`#na-team [data-tp-row][data-id="${reviewer}"] [data-tp-role="reviewer"]`);
  const excl = await page.evaluate((id) => { const r = document.querySelector(`#na-team [data-tp-row][data-id="${id}"]`); return { c: r.querySelector('[data-tp-role=contributor]').checked, rv: r.querySelector('[data-tp-role=reviewer]').checked, on: r.classList.contains('is-on') }; }, reviewer);
  ok(!excl.c && excl.rv && excl.on, 'a person is contributor or reviewer, not both; selected row is marked');
  ok(/2 selected/.test(await page.$eval('#na-team [data-tp-count]', e => e.textContent)), 'the selection count updates');
  await page.type('#na-team [data-tp-filter]', 'zzzz');
  ok(await page.evaluate(() => !document.querySelector('#na-team [data-tp-empty]').hidden), 'filtering to nothing shows the empty state');
  await page.evaluate(() => { const f = document.querySelector('#na-team [data-tp-filter]'); f.value = ''; f.dispatchEvent(new Event('input')); });
  // add a whole team
  const team = sql("SELECT t.id, GROUP_CONCAT(m.user_id) FROM editorial_teams t JOIN editorial_team_members m ON m.team_id = t.id JOIN users u ON u.id = m.user_id AND u.status='active' WHERE t.status='active' GROUP BY t.id ORDER BY COUNT(*) DESC LIMIT 1").split('\t');
  const teamMembers = (team[1] || '').split(',').map(Number).filter(x => x && x !== reporter && x !== editor && x !== reviewer && x !== contrib);
  if (team[0]) {
    const optVal = await page.evaluate(() => { const s = document.querySelector('#na-team [data-tp-team-select]'); return s ? Array.from(s.options).map(o => o.value).find(v => v && v.split(',').length > 1) || s.options[1].value : ''; });
    await page.select('#na-team [data-tp-team-select]', optVal);
    await page.click('#na-team [data-tp-team-add]');
    const added = optVal.split(',').map(Number);
    ok(await page.evaluate((ids) => ids.every(id => { const r = document.querySelector(`#na-team [data-tp-row][data-id="${id}"]`); return !r || r.querySelector('[data-tp-role=contributor]').checked || r.querySelector('[data-tp-role=reviewer]').checked; }), added), '"Add team" checks every member of the team');
  }
  await page.type('#na-ins', 'UITEST private instructions');
  await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle2' }), page.click('#newAssign [type=submit]')]);
  const aid = +sql(`SELECT id FROM articles WHERE title = '${esc(title)}' LIMIT 1`);
  ok(aid > 0 && /article-edit\.php\?id=/.test(page.url()), 'creating opens the new story in the editor');
  const row = sql(`SELECT reporter_id, editor_id, priority, deadline, instructions, status FROM article_assignments WHERE article_id = ${aid}`).split('\t');
  ok(+row[0] === reporter && +row[1] === editor, 'reporter and editor saved');
  ok(row[2] === 'high' && row[3] === '2030-01-15 14:30:00', 'priority and deadline saved', row.join('|'));
  ok(row[4] === 'UITEST private instructions' && row[5] === 'assigned', 'instructions and status saved');
  const team2 = Object.fromEntries(sql(`SELECT user_id, role FROM article_collaborators WHERE article_id = ${aid}`).split('\n').filter(Boolean).map(l => l.split('\t')));
  ok(team2[contrib] === 'contributor' && team2[reviewer] === 'reviewer', 'team roles saved', JSON.stringify(team2));
  ok(sql(`SELECT COUNT(*) FROM article_authors WHERE article_id = ${aid} AND user_id IN (${contrib}, ${reviewer})`) === '0', 'team members get no byline credit');
  // editing shows the stored values
  await go(`article-edit.php?id=${aid}`);
  const ed = await page.evaluate(() => ({ pri: (document.querySelector('#as-pri') || {}).value, dl: (document.querySelector('#as-dl') || {}).value, ins: (document.querySelector('#as-ins') || {}).value }));
  ok(ed.pri === 'high' && ed.dl === '2030-01-15T14:30' && ed.ins === 'UITEST private instructions', 'the editor shows the saved assignment', JSON.stringify(ed));
  ok(await page.evaluate((id) => document.querySelector(`#as-team [data-tp-row][data-id="${id}"] [data-tp-role=reviewer]`).checked, reviewer), 'the editor shows the saved team');
  // list, counts, search
  await go('assignments.php?scope=all&f=any&q=' + encodeURIComponent(title));
  ok(await page.evaluate((t) => document.querySelector('.as-table') && document.querySelector('.as-table').textContent.includes(t), title), 'search finds the assignment by headline');
  ok(await page.evaluate(() => /Assigned\s*1/.test(document.querySelector('.as-tabs').textContent.replace(/\s+/g, ' '))), 'status counts follow the search');
  await go('assignments.php?scope=all&f=any&q=zzzz-none');
  ok(await page.evaluate(() => /No assignments match/.test(document.body.textContent)), 'search without results explains it');
  // responsive: no overflow at small widths
  for (const w of [320, 375, 768]) {
    await go('assignments.php?new=1', w, 800);
    ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `${w}px: assignment page has no sideways scroll`);
  }
  // permissions: an author without the assign right
  const uname = 'uitest_author';
  const hash = execFileSync('php', ['-r', "echo password_hash('UiTest-2026!x', PASSWORD_DEFAULT);"], { encoding: 'utf8' });
  sql(`DELETE FROM users WHERE username = '${uname}'`);
  sql(`INSERT INTO users (name, username, email, password_hash, role, status) VALUES ('UI Test Author', '${uname}', 'uitest_author@test.local', '${esc(hash)}', 'author', 'active')`);
  const ctx = await browser.createBrowserContext();
  const p2 = await ctx.newPage();
  await login(p2, uname, 'UiTest-2026!x');
  await p2.goto(BASE + '/admin/assignments.php?scope=all&f=any&q=' + encodeURIComponent(title), { waitUntil: 'networkidle2' });
  const seen = await p2.evaluate((t) => ({ form: !!document.querySelector('#newAssign'), row: !!document.querySelector('.as-table') && document.querySelector('.as-table').textContent.includes(t), whole: !!document.querySelector('.seg') }), title);
  ok(!seen.form && !seen.whole && !seen.row, 'an author outside the team sees neither the form, the whole desk, nor the story', JSON.stringify(seen));
  const code = await p2.evaluate(async () => { const fd = new FormData(); fd.append('_csrf', document.querySelector('meta[name="admin-csrf"]').content); fd.append('title', 'x'); return (await fetch('assignments.php', { method: 'POST', body: fd })).status; });
  ok(code === 403, 'an author cannot create assignments (HTTP 403)', String(code));
  await ctx.close();
  sql(`DELETE FROM users WHERE username = '${uname}'`);
  // clean up the story
  for (const t of ['article_collaborators', 'article_assignments', 'article_authors', 'article_activity_logs', 'article_category', 'article_revisions', 'article_events', 'article_notifications', 'article_drafts', 'article_presence']) {
    try { sql(`DELETE FROM ${t} WHERE article_id = ${aid}`); } catch (e) { /* table may not exist */ }
  }
  sql(`DELETE FROM articles WHERE id = ${aid}`);
}

/* ======================================================================== featured image upload */
if (ONLY.includes('upload')) {
  console.log('featured image upload');
  const dir = mkdtempSync(join(tmpdir(), 'uitest-'));
  execFileSync('php', ['-r', `
    $make = function ($w, $h, $n, $f) { $im = imagecreatetruecolor($w, $h); for ($i = 0; $i < $n; $i++) { imagesetpixel($im, mt_rand(0, $w - 1), mt_rand(0, $h - 1), mt_rand(0, 0xFFFFFF)); } imagefilledellipse($im, (int) ($w / 2), (int) ($h / 2), (int) ($w / 3), (int) ($h / 3), 0x2255aa); imagejpeg($im, $f, 95); };
    $make(1600, 1000, 30000, '${dir}/uitest-small.jpg');
    // a large upload: a 2600 x 2400 PNG of random pixels (about 18 MB, incompressible), larger than any socket buffer,
    // so the upload progress has many steps even on a fast machine; the test raises the upload limit to 40 MB for it
    $im = imagecreatetruecolor(2600, 2400);
    for ($y = 0; $y < 2400; $y++) { for ($x = 0; $x < 2600; $x++) { imagesetpixel($im, $x, $y, mt_rand(0, 0xFFFFFF)); } }
    imagepng($im, '${dir}/uitest-large.png', 1);
    $d = file_get_contents('${dir}/uitest-small.jpg'); file_put_contents('${dir}/uitest-broken.jpg', substr($d, 0, (int) (strlen($d) * 0.55)));
    file_put_contents('${dir}/uitest-notes.txt', 'plain text');
    file_put_contents('${dir}/uitest-fake.jpg', '<?php echo 1; ?> not an image');
    $p = imagecreatetruecolor(400, 300); imagesavealpha($p, true); imagefill($p, 0, 0, imagecolorallocatealpha($p, 0, 0, 0, 127)); imagefilledrectangle($p, 50, 50, 350, 250, 0x00aa33); imagepng($p, '${dir}/uitest-alpha.png');
  `]);
  function cleanUploads() {
  const made = sql(`SELECT id FROM media WHERE id > 0 AND (original_name LIKE 'uitest-%') `).split('\n').filter(Boolean).map(Number);
  for (const id of made) {
    for (const u of sql(`SELECT url FROM media_derivatives WHERE media_id = ${id} UNION SELECT url FROM media WHERE id = ${id} UNION SELECT COALESCE(original_url, url) FROM media WHERE id = ${id} UNION SELECT path FROM media_trash WHERE media_id = ${id}`).split('\n').filter(Boolean)) {
      try { execFileSync('rm', ['-f', join(process.env.SITE_ROOT || '/tmp/rc-ui', u)]); } catch (e) { /* */ }
    }
    for (const t of ['media_derivatives', 'media_metadata', 'media_log', 'media_trash', 'media_jobs', 'media_usage', 'media_category_map']) { try { sql(`DELETE FROM ${t} WHERE media_id = ${id}`); } catch (e) { /* */ } }
    sql(`DELETE FROM media WHERE id = ${id}`);
  }
  for (const art of sql("SELECT id FROM articles WHERE title LIKE 'UITEST featured%'").split('\n').filter(Boolean)) {
    for (const t of ['article_authors', 'article_activity_logs', 'article_category', 'article_revisions', 'article_events', 'article_collaborators', 'article_notifications', 'article_drafts', 'article_presence']) { try { sql(`DELETE FROM ${t} WHERE article_id = ${art}`); } catch (e) { /* */ } }
    sql(`DELETE FROM articles WHERE id = ${art}`);
  }
  }
  cleanUploads();
  const mediaBefore = +sql('SELECT COUNT(*) FROM media');
  const fileInput = async () => page.$('[data-fi-file]');
  const waitDone = (ms = 90000) => page.waitForFunction(() => { const p = document.querySelector('[data-fi-progress]'); return p.classList.contains('is-done') || p.classList.contains('is-error'); }, { timeout: ms });
  await go('article-edit.php?type=article', 1440, 900);
  await page.type('#f-title', 'UITEST featured image story');
  // small image
  await (await fileInput()).uploadFile(join(dir, 'uitest-small.jpg'));
  await waitDone();
  const s1 = await page.evaluate(() => ({ done: document.querySelector('[data-fi-progress]').classList.contains('is-done'), text: document.querySelector('[data-fi-text]').textContent,
    url: document.querySelector('#fe_image').value, facts: document.querySelector('[data-fi-facts]').textContent, img: document.querySelector('[data-fi-img]').naturalWidth,
    steps: Array.from(document.querySelectorAll('.fi-steps li')).map(l => l.className) }));
  ok(s1.done && /Done/.test(s1.text), 'small image: completed', s1.text);
  ok(/^\/assets\/uploads\/.+\.webp$/.test(s1.url), 'the field holds the optimised WebP address', s1.url);
  ok(s1.steps.every(c => c === 'is-done'), 'every stage reached');
  ok(/Dimensions/.test(s1.facts) && /Uploaded file/.test(s1.facts) && /Delivered file/.test(s1.facts) && /Saved/.test(s1.facts), 'preview lists dimensions, sizes and savings', s1.facts);
  await page.evaluate(() => document.querySelector('[data-fi-img]').scrollIntoView({ block: 'center' }));
  await page.waitForFunction(() => document.querySelector('[data-fi-img]').complete && document.querySelector('[data-fi-img]').naturalWidth > 0, { timeout: 8000 }).catch(() => {});
  ok(await page.evaluate(() => document.querySelector('[data-fi-img]').naturalWidth) === 1280, 'the uploaded image is displayed (1280 px wide)');
  const mid = +sql(`SELECT id FROM media WHERE url = '${esc(s1.url.replace(/^\//, ''))}'`);
  const m = sql(`SELECT width, height, format, optimize_status, original_bytes, bytes FROM media WHERE id = ${mid}`).split('\t');
  ok(m[2] === 'webp' && m[3] === 'done' && +m[0] === 1280 && +m[1] === 720, 'stored: 16:9 crop at 1280×720, WebP, optimised', m.join('|'));
  ok(+m[5] < +m[4], 'the optimised file is smaller than the upload', m[4] + ' → ' + m[5]);
  const kinds = sql(`SELECT kind, format FROM media_derivatives WHERE media_id = ${mid} ORDER BY kind`).replace(/\n/g, ' ');
  ok(/fallback\tjpg/.test(kinds), 'a JPEG fallback was generated', kinds);
  ok(/avif\tavif/.test(kinds) || /AVIF/.test(sql(`SELECT GROUP_CONCAT(message) FROM media_log WHERE media_id = ${mid}`) || ''), 'an AVIF copy was generated (or the reason is logged)', kinds);
  ok(/small|medium|thumb/.test(kinds), 'responsive sizes were generated', kinds);
  const files = sql(`SELECT url FROM media_derivatives WHERE media_id = ${mid}`).split('\n');
  const missingFiles = files.filter(f => !existsSync(join(process.env.SITE_ROOT || '/tmp/rc-ui', f)));
  ok(files.length > 0 && missingFiles.length === 0, 'every generated file exists on disk', 'root ' + (process.env.SITE_ROOT || '/tmp/rc-ui') + '; missing: ' + missingFiles.join(', '));
  // details, save draft, reload
  await page.type('#f-image-alt', 'UITEST alt text');
  await page.type('#f-image-photographer', 'UITEST Photographer');
  await page.type('#f-image-description', 'UITEST description');
  await page.evaluate(() => document.querySelector('#f-image-caption').value = 'UITEST caption');
  await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle2' }), page.evaluate(() => { const f = document.querySelector('#fe_image').form; f.requestSubmit(f.querySelector('button[name="wf_action"][value="save_draft"]')); })]);
  const art = +sql("SELECT id FROM articles WHERE title = 'UITEST featured image story' ORDER BY id DESC LIMIT 1");
  ok(art > 0 && sql(`SELECT featured_image FROM articles WHERE id = ${art}`) === s1.url, 'the saved draft keeps the uploaded image');
  await go('article-edit.php?id=' + art, 1440, 900);
  await page.waitForFunction(() => /Delivered file/.test(document.querySelector('[data-fi-facts]').textContent), { timeout: 8000 }).catch(() => {});
  const r1 = await page.evaluate(() => ({ url: document.querySelector('#fe_image').value, facts: document.querySelector('[data-fi-facts]').textContent, ph: document.querySelector('#f-image-photographer').value, desc: document.querySelector('#f-image-description').value }));
  ok(r1.url === s1.url && /Delivered file/.test(r1.facts), 'after reload: the image and its details are shown');
  ok(r1.ph === 'UITEST Photographer' && r1.desc === 'UITEST description', 'photographer and description were saved in the library', JSON.stringify(r1));
  // unsupported type: refused in the browser
  await (await fileInput()).uploadFile(join(dir, 'uitest-notes.txt'));
  await waitDone(10000);
  ok(await page.evaluate(() => document.querySelector('[data-fi-progress]').classList.contains('is-error') && /not accepted/.test(document.querySelector('[data-fi-text]').textContent)), 'a .txt file is refused with a clear message');
  await page.click('[data-fi-dismiss]');
  // a fake image (PHP code named .jpg): the server reads the bytes
  const fake = await page.evaluate(async () => {
    const fd = new FormData(); fd.append('_csrf', document.querySelector('meta[name="admin-csrf"]').content);
    fd.append('file', new File(['<?php echo 1; ?> not an image'], 'shell.jpg', { type: 'image/jpeg' }));
    const r = await fetch('media-api.php?action=featured_upload', { method: 'POST', body: fd, headers: { 'X-CSRF': document.querySelector('meta[name="admin-csrf"]').content } });
    return { status: r.status, body: await r.json() };
  });
  ok(!fake.body.ok && fake.body.code === 'type', 'server refuses a non-image sent as image/jpeg', JSON.stringify(fake));
  const fakeExt = await page.evaluate(async () => {
    const fd = new FormData(); fd.append('_csrf', document.querySelector('meta[name="admin-csrf"]').content);
    fd.append('file', new File(['x'], 'run.php', { type: 'image/png' }));
    const r = await fetch('media-api.php?action=featured_upload', { method: 'POST', body: fd, headers: { 'X-CSRF': document.querySelector('meta[name="admin-csrf"]').content } });
    return r.status;
  });
  ok(fakeExt === 415, 'server refuses a .php file name (HTTP 415)', String(fakeExt));
  // corrupted image
  await (await fileInput()).uploadFile(join(dir, 'uitest-broken.jpg'));
  await waitDone(20000);
  const br = await page.evaluate(() => document.querySelector('[data-fi-text]').textContent);
  ok(/damaged|cannot be opened/.test(br), 'a truncated JPEG is refused as damaged', br);
  await page.click('[data-fi-dismiss]');
  // large image over a slow link (a local proxy that forwards the browser's request body at about 512 KB/s): real progress,
  // cancel, retry. Chrome's own throttling does not slow uploads, so the proxy is used instead.
  const target = new URL(BASE);
  const proxy = net.createServer((client) => {
    const up = net.connect(+target.port || 80, target.hostname);
    let budget = 0, last = Date.now();
    client.on('data', (chunk) => {
      client.pause();
      const now = Date.now(); budget = Math.max(0, budget - (now - last) * 512); last = now;
      budget += chunk.length;
      const wait = budget / 512;                               // ~512 KB/s: half a KB per ms
      setTimeout(() => { up.write(chunk); client.resume(); }, Math.min(wait, 1000));
    });
    up.pipe(client);
    client.on('error', () => up.destroy()); up.on('error', () => client.destroy());
    client.on('close', () => up.destroy()); up.on('close', () => client.destroy());
  });
  await new Promise(r => proxy.listen(0, '127.0.0.1', r));
  const PROXY = 'http://127.0.0.1:' + proxy.address().port;
  await page.goto(PROXY + '/admin/article-edit.php?id=' + art, { waitUntil: 'networkidle2' });
  const before2 = +sql('SELECT COUNT(*) FROM media');
  await page.evaluate(() => { window.__pcts = []; const t = document.querySelector('[data-fi-text]'); new MutationObserver(() => { const m = /Uploading (\d+)%/.exec(t.textContent); if (m) window.__pcts.push(+m[1]); }).observe(t, { childList: true, characterData: true, subtree: true }); });
  const limitWas = sql("SELECT setting_value FROM settings WHERE setting_key = 'media_max_upload_mb'");
  sql("REPLACE INTO settings (setting_key, setting_value) VALUES ('media_max_upload_mb', '40')");
  await page.reload({ waitUntil: 'networkidle2' });                 // the field reads the limit when the page is built
  await page.evaluate(() => { window.__pcts = []; const t = document.querySelector('[data-fi-text]'); new MutationObserver(() => { const m = /Uploading (\d+)%/.exec(t.textContent); if (m) window.__pcts.push(+m[1]); }).observe(t, { childList: true, characterData: true, subtree: true }); });
  await (await fileInput()).uploadFile(join(dir, 'uitest-large.png'));
  await page.waitForFunction(() => new Set(window.__pcts).size >= 4 || window.__pcts.some(p => p >= 95), { timeout: 90000 }).catch(() => {});
  const seenPcts = await page.evaluate(() => window.__pcts.slice());
  const midText = await page.$eval('[data-fi-text]', e => e.textContent);
  ok(new Set(seenPcts).size >= 3 && seenPcts.every((p, i) => i === 0 || p >= seenPcts[i - 1]), 'upload progress reports real, increasing percentages', seenPcts.slice(0, 15).join(','));
  ok(/Uploading \d+% · [\d.]+ [KM]B of [\d.]+ MB/.test(midText), 'progress shows bytes sent of the total', midText);
  const canCancel = await page.evaluate(() => !document.querySelector('[data-fi-cancel]').hidden);
  ok(canCancel, 'Cancel is offered while uploading');
  if (canCancel) await page.click('[data-fi-cancel]');
  await sleep(500);
  const can = await page.evaluate(() => ({ err: document.querySelector('[data-fi-progress]').classList.contains('is-error'), t: document.querySelector('[data-fi-text]').textContent, retry: !document.querySelector('[data-fi-retry]').hidden }));
  ok(can.err && /cancelled/i.test(can.t) && can.retry, 'Cancel stops the upload and offers Retry', can.t);
  await sleep(2000);
  ok(+sql('SELECT COUNT(*) FROM media') === before2, 'a cancelled upload stores nothing');
  await page.click('[data-fi-retry]');
  await waitDone(240000);
  const lg = await page.evaluate(() => ({ done: document.querySelector('[data-fi-progress]').classList.contains('is-done'), t: document.querySelector('[data-fi-text]').textContent, url: document.querySelector('#fe_image').value }));
  ok(lg.done, 'Retry uploads the large image to the end', lg.t);
  const lid = +sql(`SELECT id FROM media WHERE url = '${esc(lg.url.replace(/^\//, ''))}'`);
  const lm = sql(`SELECT original_width, width, original_bytes, bytes FROM media WHERE id = ${lid}`).split('\t');
  ok(+lm[0] === 2600 && +lm[1] === 1280 && +lm[3] < +lm[2], 'the large image was scaled down (no upscaling) and compressed', lm.join('|'));
  if (limitWas === '') sql("DELETE FROM settings WHERE setting_key = 'media_max_upload_mb'"); else sql(`REPLACE INTO settings (setting_key, setting_value) VALUES ('media_max_upload_mb', '${esc(limitWas)}')`);
  proxy.close();
  await go('article-edit.php?id=' + art, 1440, 900);
  // transparency: PNG fallback, never JPEG
  await (await fileInput()).uploadFile(join(dir, 'uitest-alpha.png'));
  await waitDone();
  const purl = await page.$eval('#fe_image', e => e.value);
  const pid = +sql(`SELECT id FROM media WHERE url = '${esc(purl.replace(/^\//, ''))}'`);
  const pk = sql(`SELECT format FROM media_derivatives WHERE media_id = ${pid} AND kind = 'fallback'`);
  ok(pk === 'png', 'a transparent image gets a PNG fallback (transparency kept)', pk);
  ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'no sideways scroll at 1440px');
  await go('article-edit.php?id=' + art, 375, 800);
  ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), '375px: editor with the image field has no sideways scroll');
  cleanUploads();
  ok(+sql('SELECT COUNT(*) FROM media') === mediaBefore, 'clean-up: the media library is as before');
}

/* ======================================================================== editorial teams dropdown (live blog editor) */
if (ONLY.includes('teams')) {
  console.log('editorial teams dropdown');
  const title = 'UITEST teams live blog ' + Date.now();
  const active = sql("SELECT COUNT(*) FROM editorial_teams WHERE status = 'active'");
  await go('article-edit.php?type=live_blog', 1440, 900);
  const st = await page.evaluate(() => ({ ms: document.querySelectorAll('.ms').length, nativeHidden: document.querySelector('#lv-team').hidden, combo: document.querySelector('.ms-input')?.getAttribute('role') }));
  ok(st.ms === 1 && st.nativeHidden && st.combo === 'combobox', 'creating a live blog: the native select is replaced by the accessible dropdown', JSON.stringify(st));
  await page.evaluate(() => document.querySelector('.ms').scrollIntoView({ block: 'center' }));
  await page.click('.ms-toggle');
  await sleep(150);
  const listed = await page.evaluate(() => ({ open: !document.querySelector('.ms-list').hidden, n: document.querySelectorAll('.ms-list .ms-opt').length, expanded: document.querySelector('.ms-input').getAttribute('aria-expanded'), focus: document.activeElement.classList.contains('ms-input') }));
  ok(listed.open && listed.expanded === 'true' && listed.focus, 'the arrow button opens the list and keeps the focus in the combobox');
  ok(String(listed.n) === active, 'every active team from the database is listed', listed.n + ' of ' + active);
  const hover = await page.$('.ms-list .ms-opt:nth-child(2)');
  await hover.hover();
  const colours = await page.evaluate(() => {
    const rgb = (c) => { const v = (c.match(/[\d.]+/g) || []).map(Number); return /^color\(/.test(c) ? v.slice(0, 3).map(x => Math.round(x * 255)) : v; };
    const h = rgb(getComputedStyle(document.querySelector('.ms-list .ms-opt:nth-child(2)')).backgroundColor);
    return { hover: h, text: getComputedStyle(document.querySelector('.ms-list .ms-opt:nth-child(2)')).color };
  });
  ok(colours.hover[2] >= colours.hover[0] && colours.hover[0] > 200, 'hover is a light blue tint, not the system colour', JSON.stringify(colours));
  // keyboard: ArrowDown twice, Enter selects; Escape closes
  await page.focus('.ms-input');
  await page.keyboard.press('ArrowDown'); await page.keyboard.press('ArrowDown');
  const activeName = await page.$eval('.ms-list .ms-opt.is-active', e => e.textContent);
  await page.keyboard.press('Enter');
  const after1 = await page.evaluate(() => ({ chips: Array.from(document.querySelectorAll('.ms-chip > span')).map(s => s.textContent), sel: Array.from(document.querySelector('#lv-team').selectedOptions).map(o => o.textContent) }));
  ok(after1.chips.includes(activeName) && after1.sel.includes(activeName), 'arrow keys and Enter choose a team (chip and the native select agree)', JSON.stringify(after1));
  const selBg = await page.evaluate(() => { const o = Array.from(document.querySelectorAll('.ms-list .ms-opt')).find(x => x.classList.contains('is-selected')); return o ? getComputedStyle(o).backgroundColor : ''; });
  const sb = ((v) => /^color\(/.test(selBg) ? v.slice(0, 3).map(x => Math.round(x * 255)) : v)((selBg.match(/[\d.]+/g) || []).map(Number));
  ok(sb.length >= 3 && sb[2] > sb[0] && sb[0] > 180, 'the chosen team has a subtle blue background and a check box', selBg);
  await page.keyboard.press('Escape');
  ok(await page.evaluate(() => document.querySelector('.ms-list').hidden && document.querySelector('.ms-input').getAttribute('aria-expanded') === 'false'), 'Escape closes the list');
  // filter by typing, pick a second team
  const second = sql("SELECT name FROM editorial_teams WHERE status = 'active' ORDER BY CHAR_LENGTH(name) DESC LIMIT 1");
  await page.type('.ms-input', second.slice(0, 6));
  const filtered = await page.$$eval('.ms-list .ms-opt', els => els.map(e => e.textContent));
  ok(filtered.length >= 1 && filtered.every(t => t.toLowerCase().includes(second.slice(0, 6).toLowerCase())), 'typing filters the list', filtered.join(', '));
  await page.evaluate((n) => { const o = Array.from(document.querySelectorAll('.ms-list .ms-opt')).find(x => x.textContent === n); o.dispatchEvent(new MouseEvent('mousedown', { bubbles: true })); }, second);
  const chips = await page.$$eval('.ms-chip > span', els => els.map(e => e.textContent));
  ok(chips.length === 2 && chips.includes(second), 'a second team is added', chips.join(', '));
  const chipFits = await page.evaluate(() => Array.from(document.querySelectorAll('.ms-chip')).every(c => c.getBoundingClientRect().right <= document.querySelector('.ms').getBoundingClientRect().right + 1));
  ok(chipFits, 'long team names wrap inside the field');
  // save, then edit
  await page.evaluate((t) => { const f = document.querySelector('#f-title'); f.value = t; f.dispatchEvent(new Event('input', { bubbles: true })); }, title);
  const cat = sql('SELECT id FROM categories ORDER BY id LIMIT 1');
  await page.evaluate((c) => { const s = document.querySelector('[name=category_id]'); if (s && !s.value) s.value = c; }, cat);
  await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle2' }), page.evaluate(() => { const f = document.querySelector('#lv-team').form; f.requestSubmit(f.querySelector('button[name="wf_action"][value="save_draft"]')); })]);
  const aid = +sql(`SELECT id FROM articles WHERE title = '${esc(title)}' LIMIT 1`);
  const saved = sql(`SELECT GROUP_CONCAT(t.name ORDER BY l.position SEPARATOR '|') FROM live_blog_teams l JOIN editorial_teams t ON t.id = l.team_id WHERE l.article_id = ${aid}`);
  ok(aid > 0 && saved.split('|').length === 2 && saved.includes(second), 'saving stores both teams', saved);
  await go('article-edit.php?id=' + aid, 1440, 900);
  const edit = await page.evaluate(() => ({ ms: document.querySelectorAll('.ms').length, chips: Array.from(document.querySelectorAll('.ms-chip > span')).map(s => s.textContent) }));
  ok(edit.ms === 1 && edit.chips.length === 2, 'editing shows the saved teams', JSON.stringify(edit));
  await page.click('.ms-chip .ms-x');
  await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle2' }), page.evaluate(() => { const f = document.querySelector('#lv-team').form; f.requestSubmit(f.querySelector('button[name="wf_action"][value="save"]') || f.querySelector('button[name="wf_action"][value="save_draft"]')); })]);
  ok(sql(`SELECT COUNT(*) FROM live_blog_teams WHERE article_id = ${aid}`) === '1', 'removing a chip and saving removes that team');
  // duplicate and unknown ids are refused on the server
  await go('article-edit.php?id=' + aid, 1440, 900);
  const tid = sql(`SELECT team_id FROM live_blog_teams WHERE article_id = ${aid}`);
  const dup = await page.evaluate(async (tid) => {
    const f = document.querySelector('#lv-team').form, fd = new FormData(f);
    fd.delete('live[teams][]'); fd.append('live[teams][]', tid); fd.append('live[teams][]', tid); fd.append('live[teams][]', tid);
    fd.set('wf_action', 'save');
    const r = await fetch(f.getAttribute('action') || location.href, { method: 'POST', body: fd, credentials: 'same-origin' }); return r.status;
  }, tid);
  ok(sql(`SELECT COUNT(*) FROM live_blog_teams WHERE article_id = ${aid}`) === '1', 'the same team sent three times is stored once', String(dup));
  await go('article-edit.php?id=' + aid, 1440, 900);
  const bad = await page.evaluate(async () => {
    const f = document.querySelector('#lv-team').form, fd = new FormData(f);
    fd.append('live[teams][]', '99999999'); fd.set('wf_action', 'save');
    const r = await fetch(f.getAttribute('action') || location.href, { method: 'POST', body: fd, credentials: 'same-origin' }); return await r.text();
  });
  ok(/no longer exists/.test(bad) && sql(`SELECT COUNT(*) FROM live_blog_teams WHERE article_id = ${aid}`) === '1', 'an unknown team id is refused with a message');
  // phone: tap to open and choose; the list stays on screen
  await page.setViewport({ width: 375, height: 740, hasTouch: true, isMobile: true });
  await page.goto(BASE + '/admin/article-edit.php?id=' + aid, { waitUntil: 'networkidle2' });
  await page.evaluate(() => { const m = document.querySelector('.ms'); window.scrollTo(0, m.getBoundingClientRect().top + scrollY - (innerHeight - 120)); });
  await page.tap('.ms-toggle');
  await sleep(200);
  const mob = await page.evaluate(() => { const l = document.querySelector('.ms-list').getBoundingClientRect(); return { open: !document.querySelector('.ms-list').hidden, top: l.top, bottom: l.bottom, vh: innerHeight, up: document.querySelector('.ms').classList.contains('is-up'), ov: document.documentElement.scrollWidth - innerWidth }; });
  ok(mob.open && mob.top >= 0 && mob.bottom <= mob.vh && mob.ov <= 0, '375px: a tap opens the list fully on screen (opens upwards near the bottom)', JSON.stringify(mob));
  const before = await page.$$eval('.ms-chip', e => e.length);
  const optH = await page.$eval('.ms-list .ms-opt:not(.is-selected)', e => e.getBoundingClientRect().height);
  await page.tap('.ms-list .ms-opt:not(.is-selected)');
  ok(await page.$$eval('.ms-chip', e => e.length) === before + 1 && optH >= 44, '375px: tapping an option adds it (44 px touch rows)', 'height ' + optH);
  for (const t of ['live_blog_teams', 'live_blogs', 'article_authors', 'article_activity_logs', 'article_category', 'article_revisions', 'article_events', 'article_notifications', 'article_drafts', 'article_presence']) {
    try { sql(`DELETE FROM ${t} WHERE article_id = ${aid}`); } catch (e) { /* */ }
  }
  sql(`DELETE FROM articles WHERE id = ${aid}`);
  await page.setViewport({ width: 1366, height: 900, hasTouch: false, isMobile: false });
}

ok(errors.length === 0, 'no JavaScript errors or native alert/confirm dialogs', errors.join(' | '));
await browser.close();
console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
