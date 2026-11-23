/* Article editor autosave and draft recovery, end to end in real Chrome, with database checks.
 *
 *   node autosave.mjs http://127.0.0.1:8188 --user=… --pass=… --db=NAME --mysql="mysql -h127.0.0.1 -uroot" --yes
 *
 * CHANGES DATA: creates stories, a second administrator and working copies, edits and updates one published story
 * (its original text is put back), and removes what it created. Run it on a test copy only (--yes).
 *
 * Checks: every editor field (text, SEO, social, image metadata, categories, tags, byline, takeaways, corrections,
 * schedule, flags) is autosaved without pressing Save and comes back after a reload; a new story gets one draft key
 * (no duplicate working copies, no story row until Save); typing is debounced; offline changes are kept in IndexedDB
 * and synced when the connection returns; failed saves are retried; a crashed tab is recovered from this device;
 * the status only says "All changes saved" after the server confirmed exactly that state; autosave never changes,
 * publishes or announces a published story (the public page stays the same until Update; Preview shows the working
 * version); a second tab's newer working copy is never overwritten silently; late, older requests are ignored;
 * another editor's save is detected; checkpoints are listed, compared and loaded; beforeunload only warns about
 * unconfirmed changes; very large copies are refused clearly; no JavaScript errors.
 */
import puppeteer from 'puppeteer-core';
import { existsSync } from 'fs';
import { execFileSync } from 'child_process';

const args = Object.fromEntries(process.argv.slice(3).map(a => { const s = a.replace(/^--/, ''); const i = s.indexOf('='); return i < 0 ? [s, ''] : [s.slice(0, i), s.slice(i + 1)]; }));
if (!('yes' in args) || !args.db) { console.error('Test copies only: --yes --db=NAME --mysql="mysql …"'); process.exit(2); }
const BASE = (process.argv[2] || 'http://127.0.0.1:8188').replace(/\/$/, '');
const MYSQL = (args.mysql || 'mysql -h127.0.0.1 -uroot').split(/\s+/);
const sql = q => execFileSync(MYSQL[0], [...MYSQL.slice(1), '-N', '-B', args.db, '-e', q], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
const chrome = ['/usr/bin/google-chrome', '/usr/bin/google-chrome-stable', '/usr/bin/chromium'].find(existsSync);
let pass = 0, fail = 0;
const ok = (c, m, d = '') => { if (c) { pass++; console.log('PASS ' + m); } else { fail++; console.log('FAIL ' + m + (d !== '' ? ' — ' + String(d).slice(0, 300) : '')); } };
const wait = ms => new Promise(r => setTimeout(r, ms));
const me = sql(`SELECT id FROM users WHERE username = '${(args.user || '').replace(/'/g, '')}'`);
const created = [];          // story ids made by this test
const errs = [];

const b = await puppeteer.launch({ executablePath: chrome, headless: 'new', args: ['--no-sandbox'] });
const watch = p => { p.on('pageerror', e => errs.push(e.message)); p.on('console', m => { if (m.type() === 'error' && !/favicon|status of (404|409|429|500|413)|net::ERR_INTERNET_DISCONNECTED|Failed to load resource/.test(m.text())) errs.push(m.text()); }); };
async function login(ctx, user, pw) {
  const p = await ctx.newPage(); watch(p);
  await p.setViewport({ width: 1280, height: 900 });
  await p.goto(BASE + '/admin/login.php', { waitUntil: 'networkidle2' });
  await p.type('input[name=identifier]', user); await p.type('input[name=password]', pw);
  await Promise.all([p.waitForNavigation(), p.click('button[type=submit]')]);
  return p;
}
const ready = async p => { await p.waitForFunction(() => { const t = document.getElementById('f-content'); return !!(t && t.ridhuGetHtml && document.querySelector('.ck-editor__editable')); }, { timeout: 20000 }); await wait(500); };
const state = p => p.evaluate(() => { const s = document.getElementById('cbSave'); return s ? s.getAttribute('data-state') + '|' + s.textContent.trim() : ''; });
async function waitSaved(p, ms = 15000) {
  const t0 = Date.now();
  while (Date.now() - t0 < ms) { const s = await state(p); if (/^(saved|recovered)\|/.test(s) && /All changes saved|Recovered unsaved changes/.test(s)) return s; await wait(200); }
  return 'TIMEOUT ' + await state(p);
}
const setv = (p, sel, v) => p.evaluate((sel, v) => { const e = document.querySelector(sel); e.value = v; e.dispatchEvent(new Event('input', { bubbles: true })); e.dispatchEvent(new Event('change', { bubbles: true })); }, sel, v);
const getv = (p, sel) => p.$eval(sel, e => e.type === 'checkbox' ? String(e.checked) : e.value);
const editorHtml = p => p.evaluate(() => document.getElementById('f-content').ridhuGetHtml());
const setHtml = (p, html) => p.evaluate(h => { const ed = document.querySelector('.ck-editor__editable').ckeditorInstance; ed.setData(h); }, html);
const draftRows = () => +sql(`SELECT COUNT(*) FROM article_drafts WHERE user_id = ${me} AND article_id IS NULL`);
const fieldOfDraft = (key, name) => sql(`SELECT JSON_UNQUOTE(JSON_EXTRACT(fields, '$."${name}"')) FROM article_drafts WHERE user_id = ${me} AND draft_key = '${key}'`);

const ctxA = await b.createBrowserContext();
const p = await login(ctxA, args.user, args.pass);
// count the autosave requests and let tests fail or block them
let autosaves = 0, mode = 'pass';
await p.setRequestInterception(true);
p.on('request', r => {
  if (r.url().includes('collab-api.php?action=autosave')) {
    autosaves++;
    if (mode === 'fail') return r.respond({ status: 500, contentType: 'application/json', body: '{"ok":false,"error":"test failure"}' });
    if (mode === 'block') return r.abort('internetdisconnected');
  }
  r.continue();
});

// ============================================================ 1. a new story: every field, without pressing Save
// a working copy of an earlier new story (as left by a previous session) must be listed
sql(`INSERT INTO article_drafts (article_id, user_id, draft_key, base_version, rev, fields, fields_hash, updated_at) VALUES (NULL, ${me}, MD5('autosave-test-earlier'), 0, 1, '{"title":"Legacy new story","content":"<p>old copy</p>"}', REPEAT('a', 40), NOW() - INTERVAL 2 DAY)`);
const draftsBefore = draftRows();
const storiesBefore = +sql('SELECT COUNT(*) FROM articles');
await p.goto(BASE + '/admin/article-edit.php', { waitUntil: 'networkidle2' });
await ready(p);
ok(/Not saved yet/.test(await state(p)), 'a new story starts as "Not saved yet"', await state(p));
const legacyListed = await p.evaluate(() => [...document.querySelectorAll('.cb-drafts a')].some(a => /Legacy new story/.test(a.textContent)));
const cat = sql("SELECT id FROM categories ORDER BY id LIMIT 1 OFFSET 1");
const author2 = sql(`SELECT id, name FROM users WHERE status = 'active' AND id <> ${me} AND role IN ('reporter','author','editor','admin') ORDER BY id LIMIT 1`).split('\t');
autosaves = 0;
await p.type('#f-title', 'Autosave test: river level rises', { delay: 15 });
const afterTitle = autosaves;
await p.type('#f-subtitle', 'Short description typed by the test', { delay: 5 });
await setHtml(p, '<h2>What happened</h2><p>The <strong>river</strong> rose <em>two metres</em>. <a href="https://example.com/report">Report</a>.</p><ul><li>One</li><li>Two</li></ul><blockquote><p>A quote.</p></blockquote><figure class="table"><table><tbody><tr><td>A</td><td>B</td></tr></tbody></table></figure>');
await setv(p, '#f-meta-title', 'SEO title from the test');
await setv(p, '#f-meta-desc', 'Meta description from the test');
await setv(p, '#f-focus-keyword', 'river level');
await setv(p, '#artTags', 'flood, river, monsoon');
await setv(p, '#f-og-title', 'OG title test'); await setv(p, '#f-og-desc', 'OG description test');
await setv(p, '#f-tw-title', 'X title test'); await setv(p, '#f-tw-desc', 'X description test');
await setv(p, '#f-canonical', 'https://example.com/canonical-test');
await p.select('#f-schema', await p.$eval('#f-schema', s => s.options[s.options.length - 1].value));
await setv(p, '#fe_image', 'https://upload.wikimedia.org/wikipedia/commons/a/a9/Example.jpg');
await setv(p, '#f-image-alt', 'Alt text test'); await setv(p, '#f-image-caption', 'Caption test'); await setv(p, '#f-image-credit', 'Credit test');
if (await p.$('#f-image-photographer')) await setv(p, '#f-image-photographer', 'Photographer test');
await setv(p, '#f-source', 'Agency test');
await setv(p, '#f-published-at', '2030-01-15T09:30');
await p.evaluate(() => { const c = document.querySelector('input[name=is_featured]'); c.checked = true; c.dispatchEvent(new Event('change', { bubbles: true })); });
await p.evaluate(c => { const cb = document.querySelector('#catPick input[value="' + c + '"]'); cb.click(); }, cat);
if (author2[0] && await p.$('#apSearch')) { await p.type('#apSearch', author2[1].slice(0, 4)); await wait(300); await p.evaluate(() => { const li = document.querySelector('#apResults li[data-i]'); li && li.click(); }); }
await p.evaluate(() => { document.querySelector('[data-take="add"]').click(); const ins = document.querySelectorAll('[data-kit-take] input'); ins[0].value = 'First point'; ins[1].value = 'Second point'; ins[1].dispatchEvent(new Event('input', { bubbles: true })); });
await p.evaluate(() => { document.querySelector('[data-cor-add]').click(); const r = document.querySelector('[data-cor-list] [data-cor-row]:last-child'); const t = r.querySelector('input[name$="[title]"]'); t.value = 'Correction test'; t.dispatchEvent(new Event('input', { bubbles: true })); });
const savedState = await waitSaved(p);
ok(/All changes saved · \d/.test(savedState), 'every change is autosaved without pressing Save, with the time', savedState);
ok(afterTitle <= 4, 'typing a headline is debounced (not one request per keystroke)', `${afterTitle} requests for 32 keystrokes`);
const key = await p.evaluate(() => (new URLSearchParams(location.search)).get('draft'));
ok(/^[a-f0-9]{32}$/.test(key || '') && await getv(p, '#f-draft-key') === key, 'the new story got a server draft key (in the address, so a reload finds it)', key);
ok(draftRows() === draftsBefore + 1, 'exactly one working copy for the new story (no duplicates after many autosaves)', `${draftsBefore} → ${draftRows()}`);
ok(+sql('SELECT COUNT(*) FROM articles') === storiesBefore, 'autosave creates no story row before Save');
ok(fieldOfDraft(key, 'meta_desc') === 'Meta description from the test' && fieldOfDraft(key, 'image_credit') === 'Credit test', 'the server copy holds the metadata');
const want = {};
for (const s of ['#f-title', '#f-subtitle', '#f-meta-title', '#f-meta-desc', '#f-focus-keyword', '#artTags', '#f-og-title', '#f-og-desc', '#f-tw-title', '#f-tw-desc', '#f-canonical', '#f-schema', '#fe_image', '#f-image-alt', '#f-image-caption', '#f-image-credit', '#f-source', '#f-published-at', 'input[name=is_featured]', '#catMain']) want[s] = await getv(p, s);
const wantHtml = await editorHtml(p);
const wantAuthors = await p.$$eval('input[name="authors[]"]', i => i.map(x => x.value).join(','));
// reload: everything comes back
await p.reload({ waitUntil: 'networkidle2' }); await ready(p); await wait(1500);
const got = {};
for (const s of Object.keys(want)) got[s] = await getv(p, s);
const diff = Object.keys(want).filter(s => want[s] !== got[s]);
ok(diff.length === 0, 'after a reload every field is back (text, SEO, social, image metadata, schedule, flags, main category)', diff.map(s => `${s}: ${want[s]} → ${got[s]}`).join(' | '));
ok(await editorHtml(p) === wantHtml, 'the story text comes back with its formatting (heading, bold, italic, link, list, quote, table)', (await editorHtml(p)).slice(0, 160));
const gotAuthors = await p.$$eval('input[name="authors[]"]', i => i.map(x => x.value).join(','));
ok(gotAuthors === wantAuthors && wantAuthors.split(',').length === 2, 'the byline comes back (both people, roles, order)', wantAuthors + ' → ' + gotAuthors);
ok(await p.$$eval('[data-kit-take] input', i => i.map(x => x.value).join('|')) === 'First point|Second point', 'both key takeaways come back (repeated fields in order)');
ok(await p.evaluate(() => [...document.querySelectorAll('[data-cor-list] input[name$="[title]"]')].some(i => i.value === 'Correction test')), 'an added correction row comes back');
ok(await p.evaluate(c => document.querySelector('#catPick .cat-chip[data-id="' + c + '"]').classList.contains('on'), cat), 'the category chips are redrawn as chosen');
ok(/Recovered unsaved changes|All changes saved/.test(await state(p)), 'the status after reopening', await state(p));
ok(legacyListed, 'an earlier unsaved new story is listed under "Your unsaved new stories"');

// ============================================================ 2. offline, failure and retry, crash
await p.setOfflineMode(true);
await setv(p, '#f-subtitle', 'Changed while offline');
await wait(2500);
ok(/^offline\|You are offline\. Changes are stored locally/.test(await state(p)), 'offline: the status says the changes are stored locally', await state(p));
const idb = await p.evaluate(() => new Promise(res => { const r = indexedDB.open('ridhu-editor', 1); r.onsuccess = () => { const g = r.result.transaction('work').objectStore('work').getAll(); g.onsuccess = () => res(g.result.map(e => e.fields && e.fields.subtitle)); }; r.onerror = () => res([]); }));
ok(idb.includes('Changed while offline'), 'offline changes are stored in IndexedDB on this device', JSON.stringify(idb));
await p.setOfflineMode(false);
await p.evaluate(() => window.dispatchEvent(new Event('online')));
const onl = await waitSaved(p);
ok(/All changes saved|Recovered/.test(onl) && fieldOfDraft(key, 'subtitle') === 'Changed while offline', 'back online: the changes are synced and confirmed by the server', onl + ' / ' + fieldOfDraft(key, 'subtitle'));
const idbAfter = await p.evaluate(() => new Promise(res => { const r = indexedDB.open('ridhu-editor', 1); r.onsuccess = () => { const g = r.result.transaction('work').objectStore('work').getAll(); g.onsuccess = () => res(g.result.filter(e => e.fields && e.fields.subtitle === 'Changed while offline').length); }; }));
ok(idbAfter === 0, 'the device copy is removed once the server has confirmed it');
mode = 'fail';
await setv(p, '#f-subtitle', 'Changed while the server fails');
await wait(2500);
ok(/^error\|Unable to save changes\. Retrying/.test(await state(p)) && await p.$eval('#cbRetry', e => !e.hidden), 'a failing server: "Unable to save changes. Retrying..." and a Retry button, never "saved"', await state(p));
mode = 'pass';
const rt = await waitSaved(p, 20000);
ok(/All changes saved|Recovered/.test(rt) && fieldOfDraft(key, 'subtitle') === 'Changed while the server fails', 'the failed save is retried by itself and confirmed', rt);
// session interruption: the CSRF token no longer matches (as after signing in again elsewhere) → a fresh token, then saved
await p.evaluate(() => { window.RC.csrf = 'expired-token'; });
await setv(p, '#f-subtitle', 'Changed with an expired token');
await wait(2500);
const sess = await state(p);
const sessOk = await waitSaved(p, 20000);
ok(/session has expired/i.test(sess) && /All changes saved|Recovered/.test(sessOk) && fieldOfDraft(key, 'subtitle') === 'Changed with an expired token', 'an expired session is reported, a fresh token is fetched, and the change is saved', sess + ' → ' + sessOk);
// a long story (about 400 KB of text) saves in one request and is confirmed
const longHtml = Array.from({ length: 1500 }, (_, i) => '<p>Paragraph ' + i + ' of a long story with enough words to make it realistic for an editor.</p>').join('');
autosaves = 0;
const t0 = Date.now();
await setHtml(p, longHtml);
const longSaved = await waitSaved(p, 30000);
ok(/All changes saved|Recovered/.test(longSaved) && autosaves <= 3 && Date.now() - t0 < 15000, 'a long story (' + Math.round(longHtml.length / 1024) + ' KB) is saved and confirmed', `${Date.now() - t0} ms, ${autosaves} request(s)`);
ok(+sql(`SELECT LENGTH(fields) FROM article_drafts WHERE user_id = ${me} AND draft_key = '${key}'`) > longHtml.length, 'the whole long text is on the server');
await setHtml(p, wantHtml);
await waitSaved(p);
// crash: changes the server never received, tab killed without beforeunload
mode = 'block';
await setv(p, '#f-subtitle', 'Typed just before the crash');
await wait(1500);
await p.close({ runBeforeUnload: false });
const p2 = await ctxA.newPage(); watch(p2); await p2.setViewport({ width: 1280, height: 900 });
await p2.goto(BASE + '/admin/article-edit.php?draft=' + key, { waitUntil: 'networkidle2' }); await ready(p2); await wait(1500);
ok(await getv(p2, '#f-subtitle') === 'Typed just before the crash', 'after a crash the newer copy from this device is restored (never the older server copy)', await getv(p2, '#f-subtitle'));
ok(/All changes saved|Recovered/.test(await waitSaved(p2)) && fieldOfDraft(key, 'subtitle') === 'Typed just before the crash', 'the recovered copy is saved to the server and confirmed');

// ============================================================ 3. beforeunload only for unconfirmed changes
let prompts = 0;
p2.on('dialog', d => { if (d.type() === 'beforeunload') prompts++; d.accept(); });
await p2.goto(BASE + '/admin/index.php', { waitUntil: 'networkidle2' });
ok(prompts === 0, 'no "leave page?" warning once everything is saved');
await p2.goto(BASE + '/admin/article-edit.php?draft=' + key, { waitUntil: 'networkidle2' }); await ready(p2); await wait(1200);
await p2.setRequestInterception(true);
p2.on('request', r => r.url().includes('action=autosave') ? r.abort('internetdisconnected') : r.continue());
await setv(p2, '#f-subtitle', 'Not confirmed yet');
await wait(300);
await p2.goto(BASE + '/admin/index.php', { waitUntil: 'networkidle2' }).catch(() => {});
ok(prompts === 1, 'a "leave page?" warning while a change is not confirmed', String(prompts));
await p2.close({ runBeforeUnload: false });

// ============================================================ 4. Save turns the copy into a story (one row, copy settled)
const p3 = await ctxA.newPage(); watch(p3); await p3.setViewport({ width: 1280, height: 900 });
p3.on('dialog', d => d.accept());
await p3.goto(BASE + '/admin/article-edit.php?draft=' + key, { waitUntil: 'networkidle2' }); await ready(p3); await wait(1500);
await waitSaved(p3);
await Promise.all([p3.waitForNavigation({ waitUntil: 'networkidle2' }), p3.evaluate(() => { const bt = document.querySelector('button[data-wf=save_draft]') || document.querySelector('button[data-wf=save]'); bt.click(); })]);
const newId = +(new URL(p3.url())).searchParams.get('id');
if (newId) created.push(newId);
ok(newId > 0 && sql(`SELECT status FROM articles WHERE id = ${newId}`) === 'draft', 'Save draft creates the story as a draft', p3.url() + ' ' + await p3.evaluate(() => [...document.querySelectorAll('.alert-danger, .alert-warning, .field-error')].map(e => e.textContent.trim()).join(' | ').slice(0, 300)));
ok(+sql(`SELECT COUNT(*) FROM article_drafts WHERE user_id = ${me} AND draft_key = '${key}'`) === 0, 'the working copy is settled (no leftover copy)');
ok(+sql(`SELECT COUNT(*) FROM article_draft_checkpoints WHERE article_id = ${newId}`) > 0, 'its checkpoints now belong to the new story');
ok(sql(`SELECT meta_desc FROM articles WHERE id = ${newId}`) === 'Meta description from the test' && sql(`SELECT image_credit FROM articles WHERE id = ${newId}`) === 'Credit test', 'the saved story has the autosaved metadata');

// ============================================================ 5. a published story: autosave never changes it
const pub = sql("SELECT id, slug, title, version FROM articles WHERE status = 'published' AND type = 'article' ORDER BY id DESC LIMIT 1").split('\t');
const [pubId, pubSlug, pubTitle] = [+pub[0], pub[1], pub[2]];
const pubBefore = sql(`SELECT MD5(CONCAT_WS('|', title, content, meta_desc, status, version, IFNULL(modified_at,''))) FROM articles WHERE id = ${pubId}`);
const notesBefore = sql(`SELECT COUNT(*) FROM article_notifications WHERE article_id = ${pubId}`);
await p3.goto(BASE + '/admin/article-edit.php?id=' + pubId, { waitUntil: 'networkidle2' }); await ready(p3); await wait(1000);
await setv(p3, '#f-title', pubTitle + ' (working copy edit)');
await setHtml(p3, (await editorHtml(p3)) + '<p>Working copy paragraph.</p>');
const pubSaved = await waitSaved(p3);
ok(/All changes saved/.test(pubSaved) && /not on the site until you press Update/.test(pubSaved), 'published story: the working copy is saved, and the status says it is not on the site yet', pubSaved);
ok(sql(`SELECT MD5(CONCAT_WS('|', title, content, meta_desc, status, version, IFNULL(modified_at,''))) FROM articles WHERE id = ${pubId}`) === pubBefore, 'the published story row is unchanged by autosave');
const pubHtml = await (await fetch(BASE + '/article/' + encodeURIComponent(pubSlug))).text();
ok(pubHtml.includes(pubTitle.replace(/&/g, '&amp;').slice(0, 30)) && !pubHtml.includes('(working copy edit)'), 'the public page still shows the published version');
ok(sql(`SELECT COUNT(*) FROM article_notifications WHERE article_id = ${pubId}`) === notesBefore, 'autosave notifies nobody');
// Preview shows the working version
const previewTab = new Promise(res => ctxA.once('targetcreated', t => res(t.page())));
await p3.evaluate(() => document.querySelector('button[data-wf=preview]').click());
const pv = await previewTab; await pv.waitForNavigation({ waitUntil: 'networkidle2' }).catch(() => {}); await wait(800);
ok((await pv.content()).includes('(working copy edit)'), 'Preview shows the working version');
await pv.close();
// Update makes it public
await Promise.all([p3.waitForNavigation({ waitUntil: 'networkidle2' }), p3.evaluate(() => document.querySelector('button[data-wf=save]').click())]);
const pubAfter = await (await fetch(BASE + '/article/' + encodeURIComponent(pubSlug) + '?t=' + Date.now())).text();
ok(pubAfter.includes('(working copy edit)'), 'Update publishes the working version');
// put the original back (the next version)
await ready(p3); await wait(800);
await setv(p3, '#f-title', pubTitle);
await setHtml(p3, (await editorHtml(p3)).replace('<p>Working copy paragraph.</p>', ''));
await waitSaved(p3);
await Promise.all([p3.waitForNavigation({ waitUntil: 'networkidle2' }), p3.evaluate(() => document.querySelector('button[data-wf=save]').click())]);
ok(sql(`SELECT title FROM articles WHERE id = ${pubId}`) === pubTitle, 'the published story is back to its original headline');

// ============================================================ 6. two tabs, late requests, another editor
const sid = newId;
const t1 = await ctxA.newPage(); watch(t1); await t1.setViewport({ width: 1280, height: 900 });
const t2 = await ctxA.newPage(); watch(t2); await t2.setViewport({ width: 1280, height: 900 });
for (const t of [t1, t2]) { t.on('dialog', d => d.accept()); await t.goto(BASE + '/admin/article-edit.php?id=' + sid, { waitUntil: 'networkidle2' }); await ready(t); await wait(800); }
await setv(t1, '#f-subtitle', 'Tab one version');
ok(/All changes saved/.test(await waitSaved(t1)), 'tab one saves its working copy');
await setv(t2, '#f-subtitle', 'Tab two version');
await wait(2500);
ok(/^conflict\|/.test(await state(t2)) && await t2.$eval('#cbRecover', e => !e.hidden && /another tab or device/.test(e.textContent)), 'tab two: the newer copy from tab one is detected, nothing is overwritten', await state(t2));
ok(sql(`SELECT JSON_UNQUOTE(JSON_EXTRACT(fields, '$.subtitle')) FROM article_drafts WHERE user_id = ${me} AND article_id = ${sid}`) === 'Tab one version', 'the server still has tab one\'s version');
await t2.evaluate(() => document.querySelector('#cbRecover [data-recover="restore"]').click());   // keep this tab's version
ok(/All changes saved/.test(await waitSaved(t2)) && sql(`SELECT JSON_UNQUOTE(JSON_EXTRACT(fields, '$.subtitle')) FROM article_drafts WHERE user_id = ${me} AND article_id = ${sid}`) === 'Tab two version', 'choosing "Keep this tab\'s version" saves it');
ok(+sql(`SELECT COUNT(*) FROM article_draft_checkpoints WHERE user_id = ${me} AND article_id = ${sid} AND source = 'replaced' AND fields LIKE '%Tab one version%'`) === 1, 'tab one\'s version is kept as a checkpoint (both versions preserved)');
// late, older request of one tab
const api = (pg, body) => pg.evaluate(async (body) => { const r = await fetch('collab-api.php?action=autosave', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF': window.RC.csrf }, body: JSON.stringify(Object.assign({ action: 'autosave' }, body)) }); return Object.assign(await r.json(), { _code: r.status }); }, body);
const rev = +sql(`SELECT rev FROM article_drafts WHERE user_id = ${me} AND article_id = ${sid}`);
const base = { id: sid, base_version: +sql(`SELECT version FROM articles WHERE id = ${sid}`), fields: { title: 'x', subtitle: 'Seq 9 (newest)' } };
const r9 = await api(t1, { ...base, client: { id: 'seqtesttab', seq: 9, rev, hash: 'h9', force: true } });
const r8 = await api(t1, { ...base, fields: { title: 'x', subtitle: 'Seq 8 (late)' }, client: { id: 'seqtesttab', seq: 8, rev: r9.rev, hash: 'h8' } });
ok(r9.status === 'saved' && r8.status === 'stale' && sql(`SELECT JSON_UNQUOTE(JSON_EXTRACT(fields, '$.subtitle')) FROM article_drafts WHERE user_id = ${me} AND article_id = ${sid}`) === 'Seq 9 (newest)', 'a late, older request is ignored ("stale"), the newer copy stays', `${r9.status} / ${r8.status}`);
ok(r9.success === true && r9.article_id === sid && typeof r9.rev === 'number' && /T\d\d:\d\d/.test(r9.saved_at) && r9.message, 'the response has article id, revision, ISO time and message', JSON.stringify(r9).slice(0, 200));
const big = await api(t1, { ...base, fields: { title: 'x', content: 'x'.repeat(3100000) }, client: { id: 'seqtesttab', seq: 10, rev: r9.rev, hash: 'hb' } });
ok(big._code === 413 && big.status === 'too_large', 'a copy over 3 MB is refused with 413 (never a false "saved")', big._code + ' ' + big.status);
const csrfBad = await t1.evaluate(async (sid) => { const r = await fetch('collab-api.php?action=autosave', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF': 'wrong' }, body: JSON.stringify({ action: 'autosave', id: sid, fields: { title: 'x' } }) }); return r.status; }, sid);
ok(csrfBad === 419, 'autosave without the CSRF token is refused (419)', String(csrfBad));
for (const t of [t1, t2]) await t.close({ runBeforeUnload: false });
// another editor saves the story: the first editor is told, and their Save merges
sql(`DELETE FROM users WHERE username = 'autosave-qa2'`);
const hash = execFileSync('php', ['-r', "echo password_hash('Autosave-QA2-Pass!', PASSWORD_DEFAULT);"], { encoding: 'utf8' });
sql(`INSERT INTO users (name, email, username, password_hash, role, status, created_at) VALUES ('Autosave QA Two', 'autosave-qa2@test.invalid', 'autosave-qa2', '${hash}', 'admin', 'active', NOW())`);
const ctxB = await b.createBrowserContext();
const pb = await login(ctxB, 'autosave-qa2', 'Autosave-QA2-Pass!');
pb.on('dialog', d => d.accept());
const pa = await ctxA.newPage(); watch(pa); await pa.setViewport({ width: 1280, height: 900 }); pa.on('dialog', d => d.accept());
await pa.goto(BASE + '/admin/article-edit.php?id=' + sid, { waitUntil: 'networkidle2' }); await ready(pa); await wait(1500);
const cb = await pa.$('#cbRecover:not([hidden]) [data-recover="discard"]'); if (cb) { await cb.click(); await wait(500); }
await pb.goto(BASE + '/admin/article-edit.php?id=' + sid, { waitUntil: 'networkidle2' }); await ready(pb); await wait(800);
await setv(pa, '#f-source', 'Source set by editor A');
await waitSaved(pa);
await setv(pb, '#f-subtitle', 'Subtitle saved by editor B');
await waitSaved(pb);
await Promise.all([pb.waitForNavigation({ waitUntil: 'networkidle2' }), pb.evaluate(() => document.querySelector('button[data-wf=save]').click())]);
await pa.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
await pa.waitForFunction(() => /saved version/.test((document.getElementById('cbNotice') || {}).textContent || ''), { timeout: 30000 }).catch(() => {});
ok(await pa.$eval('#cbNotice', e => !e.hidden && /Autosave QA Two saved version/.test(e.textContent)), 'editor A is told that editor B saved a newer version');
await Promise.all([pa.waitForNavigation({ waitUntil: 'networkidle2' }), pa.evaluate(() => document.querySelector('button[data-wf=save]').click())]);
ok(sql(`SELECT source FROM articles WHERE id = ${sid}`) === 'Source set by editor A' && sql(`SELECT subtitle FROM articles WHERE id = ${sid}`) === 'Subtitle saved by editor B', 'editor A\'s save is merged: neither change is lost');
await pb.close(); await ctxB.close();

// ============================================================ 7. checkpoints: list, view, load into the editor
await pa.goto(BASE + '/admin/revisions.php?id=' + sid, { waitUntil: 'networkidle2' });
const cps = await pa.$$eval('#cpList ~ * a, section[aria-labelledby=cpList] a', a => a.filter(x => /cp=/.test(x.href)).map(x => x.href));
ok(cps.length > 0, 'History lists "Your autosaved copies"', String(cps.length));
if (cps.length) {
  await pa.goto(cps[cps.length - 1], { waitUntil: 'networkidle2' });
  ok(await pa.$eval('#cpH', e => /Autosaved/.test(e.textContent)) && !!(await pa.$('a[href*="checkpoint="]')), 'a checkpoint can be viewed and compared, with "Load into the editor"');
  await Promise.all([pa.waitForNavigation({ waitUntil: 'networkidle2' }), pa.click('a[href*="checkpoint="]')]);
  await ready(pa); await wait(1500);
  ok(await pa.$eval('#cbRecover', e => !e.hidden && /checkpoint/i.test(e.textContent)), 'loading a checkpoint is offered in the editor');
  await pa.evaluate(() => document.querySelector('#cbRecover [data-recover="restore"]').click());
  ok(/All changes saved|Recovered/.test(await waitSaved(pa)), 'the loaded checkpoint becomes the working copy (not the story)');
}
const otherCp = sql(`SELECT id FROM article_draft_checkpoints WHERE user_id <> ${me} LIMIT 1`);
if (otherCp) { const r = await pa.evaluate(async (c) => (await fetch('collab-api.php?action=checkpoint&cp=' + c, { credentials: 'same-origin' })).status, otherCp); ok(r === 404, 'someone else\'s checkpoint cannot be read', String(r)); }
await pa.close({ runBeforeUnload: false });

ok(errs.length === 0, 'no JavaScript errors', [...new Set(errs)].slice(0, 3).join(' | '));

// ---- clean up what this test made
for (const id of created) {
  for (const t of ['article_draft_checkpoints', 'article_drafts', 'article_authors', 'article_revisions', 'article_activity_logs', 'article_category', 'article_events', 'article_notifications', 'article_presence', 'article_tags', 'article_extras', 'article_corrections']) { try { sql(`DELETE FROM ${t} WHERE article_id = ${id}`); } catch { /* table may not exist */ } }
  sql(`DELETE FROM articles WHERE id = ${id}`);
}
sql(`DELETE FROM article_drafts WHERE user_id = ${me} AND (article_id = ${pubId} OR article_id IS NULL)`);
sql(`DELETE FROM article_draft_checkpoints WHERE user_id = ${me} AND (article_id = ${pubId} OR article_id IS NULL)`);
sql(`DELETE FROM users WHERE username = 'autosave-qa2'`);
console.log(`\n${pass} passed, ${fail} failed`);
await b.close();
process.exit(fail ? 1 : 0);
