/* Article editor (CKEditor 5) toolbar: placement, stacking and functions, in real Chrome.
 *
 *   node editor-toolbar.mjs http://127.0.0.1:8188 --user=… --pass=… [--id=ARTICLE_ID]
 *
 * Read-only: the article is never saved (the page is left without submitting). Exit 1 on any failure.
 *
 * At 320, 375, 425, 768, 1024, 1280, 1440 and 1920 px, with the editor focused, while the page scrolls from above the
 * editor, through it, to its end and past it: the toolbar never covers the admin header; once stuck it sits directly
 * under the header; it stays inside the editor horizontally (same left and right edges as the text area) and never
 * below the editor's end; it never covers anything outside the editor; the page has no sideways scrolling. The
 * account and notification menus, the mobile sidebar and the media library open above the toolbar. Toolbar dropdowns
 * (heading, "Show more items" on phones) stay inside the viewport. Full screen: the toolbar sticks to the top of the
 * full-screen editor; leaving it restores the header offset. One editor and one toolbar per field. Formatting,
 * links, lists, quote, alignment, table, media embed, horizontal line, undo / redo and HTML source still work on this
 * editor. No JavaScript errors.
 */
import puppeteer from 'puppeteer-core';
import { existsSync } from 'fs';

const args = Object.fromEntries(process.argv.slice(3).map(a => { const s = a.replace(/^--/, ''); const i = s.indexOf('='); return i < 0 ? [s, ''] : [s.slice(0, i), s.slice(i + 1)]; }));
const BASE = (process.argv[2] || 'http://127.0.0.1:8188').replace(/\/$/, '');
const chrome = ['/usr/bin/google-chrome', '/usr/bin/google-chrome-stable', '/usr/bin/chromium'].find(existsSync);
let pass = 0, fail = 0;
const ok = (c, m, d = '') => { if (c) { pass++; console.log('PASS ' + m); } else { fail++; console.log('FAIL ' + m + (d !== '' ? ' — ' + d : '')); } };
const wait = ms => new Promise(r => setTimeout(r, ms));
const b = await puppeteer.launch({ executablePath: chrome, headless: 'new', args: ['--no-sandbox'] });
const p = await b.newPage();
const errs = [];
p.on('pageerror', e => errs.push(e.message));
p.on('console', m => { if (m.type() === 'error' && !/favicon|status of 404/.test(m.text())) errs.push(m.text()); });
p.on('dialog', d => d.accept());   // "leave page?" when navigating away from unsaved changes

await p.setViewport({ width: 1280, height: 800 });
await p.goto(BASE + '/admin/login.php', { waitUntil: 'networkidle2' });
await p.type('input[name=identifier]', args.user || ''); await p.type('input[name=password]', args.pass || '');
await Promise.all([p.waitForNavigation(), p.click('button[type=submit]')]);
const URL_ = BASE + '/admin/article-edit.php' + (args.id ? '?id=' + args.id : '');

const focusEditor = async () => {   // put the cursor in the text without scrolling the page (as a click on visible text does)
  await p.evaluate(() => { const e = document.querySelector('.ck-editor__main > .ck-editor__editable').ckeditorInstance; e.editing.view.focus(); });
  await wait(150);
};
const open = async (w, h = 800, focus = true) => {
  await p.setViewport({ width: w, height: h, isMobile: w < 768, hasTouch: w < 1024 });
  await p.goto(URL_, { waitUntil: 'networkidle2' });
  await p.waitForSelector('.ck-editor__main > .ck-editor__editable');
  await p.evaluate(() => scrollTo(0, 0));
  if (focus) await focusEditor();
};
/** geometry of header, toolbar, editor, plus what is drawn at points of the header (is it the header?) */
const geo = () => p.evaluate(() => {
  const R = e => { const q = e.getBoundingClientRect(); return { l: q.left, t: q.top, r: q.right, b: q.bottom, w: q.width, h: q.height }; };
  const bar = document.querySelector('.topbar'), tb = document.querySelector('.ck-sticky-panel__content'), ed = document.querySelector('.ck.ck-editor'),
    ea = document.querySelector('.ck-editor__main > .ck-editor__editable');
  const hb = R(bar), t = R(tb);
  // a point in the header row that horizontally overlaps the toolbar: the header must be what is drawn there
  const x = Math.max(hb.l, t.l) + 4, headerOnTop = hb.b <= 0 ? true : !tb.contains(document.elementFromPoint(Math.min(x, innerWidth - 2), Math.max(1, hb.b - 4)));
  return { header: hb, tb: t, ed: R(ed), ea: R(ea), sticky: tb.classList.contains('ck-sticky-panel__content_sticky'), headerOnTop,
    // CKEditor lets go 50 px before the editor ends (limiterBottomOffset): the toolbar then stays attached there and
    // leaves with the editor
    bottomLimit: tb.classList.contains('ck-sticky-panel__content_sticky_bottom-limit'),
    over: document.documentElement.scrollWidth - document.documentElement.clientWidth, vw: document.documentElement.clientWidth, vh: innerHeight,
    toolbars: document.querySelectorAll('.ck.ck-editor .ck-toolbar_grouping, .ck.ck-editor > .ck-editor__top .ck-toolbar').length,
    editors: document.querySelectorAll('.ck.ck-editor').length, z: getComputedStyle(tb).zIndex };
});

for (const w of [320, 375, 425, 768, 1024, 1280, 1440, 1920]) {
  await open(w, 800, false);
  const g0 = await geo();   // at rest, before the cursor is in the text
  await focusEditor();
  ok(g0.editors === 1, w + ' px: one editor on the page', String(g0.editors));
  ok(g0.over <= 0, w + ' px: no sideways scrolling', g0.over + ' px');
  ok(g0.tb.l >= -0.5 && g0.tb.r <= g0.vw + 0.5, w + ' px: toolbar inside the viewport', JSON.stringify(g0.tb));
  ok(Math.abs(g0.tb.l - g0.ea.l) < 1.5 && Math.abs(g0.tb.r - g0.ea.r) < 1.5, w + ' px: toolbar and text area have the same left and right edges', `${g0.tb.l}-${g0.tb.r} vs ${g0.ea.l}-${g0.ea.r}`);
  ok(Math.abs(g0.tb.b - g0.ea.t) < 1.5, w + ' px: toolbar directly above the text area', `${g0.tb.b} / ${g0.ea.t}`);
  if (w < 768) ok(g0.tb.h <= 60, w + ' px: one toolbar row on a phone (more buttons in "Show more items")', g0.tb.h + ' px');
  // scroll from above the editor, through it, to its end and past it
  const top = await p.evaluate(() => document.querySelector('.ck.ck-editor').getBoundingClientRect().top + scrollY);
  const len = await p.evaluate(() => document.querySelector('.ck.ck-editor').getBoundingClientRect().height);
  const bad = [];
  let stuck = 0, zTop = false;
  for (let dy = top - 200; dy <= top + len + 300; dy += Math.max(40, Math.round(len / 25))) {
    await p.evaluate(y => scrollTo(0, y), dy); await wait(60);
    const g = await geo();
    const why = [];
    if (!g.headerOnTop) why.push('covers the header');
    // while the editor is still in view below the header, no part of the toolbar may be hidden under it
    if (!g.bottomLimit && g.tb.t < g.header.b - 0.5 && g.ed.b > g.header.b + g.tb.h + 60 && g.ea.b > g.header.b) why.push('partly hidden under the header while the editor is in view');
    if (g.bottomLimit && Math.abs(g.tb.b - (g.ed.b - 50)) > 1.5) why.push('not attached to the editor end (' + g.tb.b + ' / ' + g.ed.b + ')');
    if (g.sticky) { stuck++; if (g.z === '1000') zTop = true; if (!g.bottomLimit && g.tb.t < g.header.b - 0.5) why.push('stuck above the header line'); }
    if (g.tb.b > g.ed.b + 0.5) why.push('below the editor end');
    if (g.tb.t < g.ed.t - 0.5) why.push('above the editor start');
    if (Math.abs(g.tb.l - g.ea.l) > 1.5 || Math.abs(g.tb.r - g.ea.r) > 1.5) why.push('not aligned with the text area');
    if (g.over > 0) why.push('sideways scrolling');
    if (why.length) bad.push(Math.round(dy - top) + ': ' + why.join(', '));
    if (g.sticky && !g.bottomLimit && Math.abs(g.tb.t - g.header.b) > 1) bad.push(Math.round(dy - top) + `: stuck at ${g.tb.t}, header ends at ${g.header.b}`);
  }
  ok(bad.length === 0, w + ' px: scrolling through the editor, the toolbar never covers the header, stays in the editor and sticks right under the header', bad.slice(0, 4).join(' | '));
  ok(stuck > 0, w + ' px: the toolbar does stick while the editor scrolls under the header');
  const gEnd = await geo();
  ok(!gEnd.sticky || gEnd.tb.b <= gEnd.ed.b + 0.5, w + ' px: past the editor the toolbar leaves with it');
  ok(!zTop, w + ' px: the stuck toolbar is not in CKEditor\'s top layer (above menus and dialogs)');
}

// ---- stacking: menus, drawer, media library above the stuck toolbar ----
for (const w of [1280, 390]) {
  await open(w);
  const top = await p.evaluate(() => document.querySelector('.ck.ck-editor').getBoundingClientRect().top + scrollY);
  await p.evaluate(y => scrollTo(0, y), top + 150); await wait(150);
  ok((await geo()).sticky, w + ' px: toolbar stuck for the stacking checks');
  const hit = (sel) => p.evaluate((sel) => {   // is the menu itself drawn where it overlaps the toolbar?
    const m = document.querySelector(sel), t = document.querySelector('.ck-sticky-panel__content');
    if (!m) return 'no ' + sel;
    const a = m.getBoundingClientRect(), c = t.getBoundingClientRect();
    const l = Math.max(a.left, c.left), r = Math.min(a.right, c.right), tp = Math.max(a.top, c.top), bt = Math.min(a.bottom, c.bottom);
    if (r - l < 2 || bt - tp < 2) return 'no overlap';
    const e = document.elementFromPoint((l + r) / 2, (tp + bt) / 2);
    return m.contains(e) ? 'on top' : 'under the toolbar';
  }, sel);
  for (const [btn, menu] of [['button[aria-controls="acctMenu"]', '#acctMenu'], ['button[aria-controls="ntMenu"]', '#ntMenu']]) {
    if (!(await p.$(btn))) continue;
    await p.click(btn); await wait(250);
    const r = await hit(menu);
    ok(r === 'on top' || r === 'no overlap', w + ' px: ' + menu + ' opens above the toolbar', r);
    await p.keyboard.press('Escape'); await wait(150);
  }
  if (w < 768) {
    const burger = await p.$('.t-burger, button[aria-controls="sidebar"], .topbar .menu-toggle, [data-drawer-open]');
    if (burger) { await burger.click(); await wait(400); const r = await hit('.sidebar'); ok(r === 'on top' || r === 'no overlap', w + ' px: the sidebar drawer opens above the toolbar', r); await p.keyboard.press('Escape'); await wait(300); }
    else ok(false, w + ' px: sidebar button found');
  }
  const pick = await p.$('.media-pick-btn');
  if (pick) {
    await p.evaluate(() => { const t = document.querySelector('.ck-sticky-panel__content'); window.__tbTop = t.getBoundingClientRect().top; });
    await p.evaluate(() => document.querySelector('.media-pick-btn').click()); await wait(500);
    const r = await p.evaluate(() => { const t = document.querySelector('.ck-sticky-panel__content').getBoundingClientRect(), m = document.querySelector('.media-modal.open, .media-modal[open], dialog.media-modal');
      if (!m) return 'no media library'; const e = document.elementFromPoint(t.left + t.width / 2, Math.max(t.top + 4, 1)); return m.contains(e) ? 'on top' : 'under the toolbar'; });
    ok(r === 'on top', w + ' px: the media library opens above the toolbar', r);
    await p.keyboard.press('Escape'); await wait(300);
  }
}

// ---- dropdowns inside the viewport ----
for (const w of [320, 1280]) {
  await open(w);
  const top = await p.evaluate(() => document.querySelector('.ck.ck-editor').getBoundingClientRect().top + scrollY);
  await p.evaluate(y => scrollTo(0, y), top + 150); await wait(150);
  const sel = w < 768 ? '.ck-toolbar__grouped-dropdown > button' : '.ck-heading-dropdown > button';
  const btn = await p.$(sel);
  ok(!!btn, w + ' px: ' + (w < 768 ? '"Show more items"' : 'heading') + ' button present');
  if (btn) {
    await btn.click(); await wait(300);
    const r = await p.evaluate(() => { const d = [...document.querySelectorAll('.ck-dropdown__panel-visible')].pop(); if (!d) return null; const q = d.getBoundingClientRect(); return { l: q.left, r: q.right, t: q.top, b: q.bottom, vw: document.documentElement.clientWidth, vh: innerHeight }; });
    ok(r && r.l >= -0.5 && r.r <= r.vw + 0.5 && r.t >= 0 && r.b <= r.vh + 0.5, w + ' px: the dropdown opens inside the viewport', JSON.stringify(r));
    await p.keyboard.press('Escape'); await wait(150);
  }
}

// ---- full screen (with a long story, so the full-screen editor scrolls) ----
await open(1280);
await p.evaluate(() => { const e = document.querySelector('.ck-editor__main > .ck-editor__editable').ckeditorInstance; e.setData(Array.from({ length: 60 }, (_, i) => '<p>Paragraph ' + i + ' of a long story.</p>').join('')); });
const fullBtn = await p.evaluateHandle(() => { const x = [...document.querySelectorAll('.ed-tool')].find(x => /full screen/i.test(x.textContent)); x.scrollIntoView({ block: 'center' }); return x; });
await wait(150); await fullBtn.click(); await wait(300);
await focusEditor();
await p.evaluate(() => { const f = document.querySelector('.ed.is-full'); if (f) f.scrollTop = 400; }); await wait(250);
let g = await geo();
const fs = await p.evaluate(() => { const f = document.querySelector('.ed.is-full'); return f ? f.getBoundingClientRect().top : null; });
ok(fs !== null, 'full screen opens');
ok(g.sticky && Math.abs(g.tb.t - 0) <= 1, 'full screen: the toolbar sticks to the top of the full-screen editor', JSON.stringify({ sticky: g.sticky, top: g.tb.t }));
ok(Math.abs(g.tb.l - g.ea.l) < 1.5 && Math.abs(g.tb.r - g.ea.r) < 1.5, 'full screen: toolbar aligned with the text area');
await p.keyboard.press('Escape'); await wait(300);
ok(await p.evaluate(() => !document.querySelector('.ed.is-full') && !document.documentElement.classList.contains('ed-lock')), 'Escape leaves full screen and unlocks the page');
{
  await focusEditor();
  const top = await p.evaluate(() => document.querySelector('.ck.ck-editor').getBoundingClientRect().top + scrollY);
  await p.evaluate(y => scrollTo(0, y), top + 150); await wait(200);
  g = await geo();
  ok(g.sticky && Math.abs(g.tb.t - g.header.b) <= 1 && g.headerOnTop, 'after full screen: the toolbar sticks under the header again', JSON.stringify({ t: g.tb.t, h: g.header.b }));
}

// ---- resize: offset follows the layout ----
await p.setViewport({ width: 700, height: 800, isMobile: true, hasTouch: true }); await wait(400);
{
  const top = await p.evaluate(() => document.querySelector('.ck.ck-editor').getBoundingClientRect().top + scrollY);
  await p.evaluate(y => scrollTo(0, y), top + 150); await wait(200);
  g = await geo();
  ok(g.headerOnTop && (!g.sticky || Math.abs(g.tb.t - g.header.b) <= 1) && g.over <= 0, 'after resizing to 700 px the toolbar still sits under the header, no sideways scrolling', JSON.stringify({ t: g.tb.t, h: g.header.b, over: g.over }));
}

// ---- functions on this editor instance (desktop toolbar, every button visible) ----
await open(1440);
await p.evaluate(() => document.querySelector('.ck.ck-editor').scrollIntoView({ block: 'start' })); await wait(200);
const ed = () => p.evaluate(() => document.querySelector('.ck-editor__main > .ck-editor__editable').ckeditorInstance ? 1 : 0);
ok(await ed() === 1, 'the toolbar belongs to the editor instance of this field');
const data = () => p.evaluate(() => document.querySelector('.ck-editor__main > .ck-editor__editable').ckeditorInstance.getData());
const setData = h => p.evaluate(h => { const e = document.querySelector('.ck-editor__main > .ck-editor__editable').ckeditorInstance; e.setData(h); e.editing.view.focus(); e.model.change(w => w.setSelection(e.model.document.getRoot().getChild(0), 'in')); }, h);
const tool = async (label) => {
  const h = await p.evaluateHandle(l => [...document.querySelectorAll('.ck.ck-editor__top .ck-toolbar .ck-button')].find(x => (x.getAttribute('data-cke-tooltip-text') || x.textContent || '').trim().toLowerCase().startsWith(l.toLowerCase())), label);
  const el = h.asElement(); if (!el) return false; await el.click(); await wait(120); return true;
};
for (const [label, re] of [['Bold', /<strong>/], ['Italic', /<i>|<em>/], ['Underline', /<u>/], ['Strikethrough', /<s>/], ['Subscript', /<sub>/], ['Superscript', /<sup>/], ['Code', /<code>/]]) {
  await setData('<p>Formatting test</p>');
  const found = await tool(label);
  ok(found && re.test(await data()), label + ' works', (await data()).slice(0, 80));
}
for (const [label, re] of [['Bulleted List', /<ul>/], ['Numbered List', /<ol>/], ['Block quote', /<blockquote>/]]) {
  await setData('<p>Block test</p>');
  const found = await tool(label);
  ok(found && re.test(await data()), label + ' works', (await data()).slice(0, 80));
}
await setData('<p>Heading test</p>');
await (await p.$('.ck-heading-dropdown > button')).click(); await wait(200);
await p.evaluate(() => [...document.querySelectorAll('.ck-heading-dropdown .ck-list .ck-button')].find(x => /Heading 2/.test(x.textContent)).click()); await wait(150);
ok(/<h2>/.test(await data()), 'Heading 2 works');
await setData('<p>Align test</p>');
await (await p.$('.ck-alignment-dropdown > button, [data-cke-tooltip-text^="Text alignment"]')).click(); await wait(200);
await p.evaluate(() => { const b = [...document.querySelectorAll('.ck-dropdown__panel-visible .ck-button')].find(x => /center/i.test(x.getAttribute('data-cke-tooltip-text') || x.textContent)); b && b.click(); }); await wait(150);
ok(/text-align:center/.test(await data()), 'Text alignment works', (await data()).slice(0, 80));
await setData('<p>Link test</p>');
await tool('Link'); await wait(250);
const linkInput = (await p.evaluateHandle(() => { const l = [...document.querySelectorAll('.ck-balloon-panel_visible label')].find(x => /url/i.test(x.textContent)); return l ? document.getElementById(l.getAttribute('for')) : null; })).asElement();
ok(!!linkInput, 'the link balloon opens');
if (linkInput) {
  const bp = await p.evaluate(() => { const q = document.querySelector('.ck-balloon-panel_visible').getBoundingClientRect(), h = document.querySelector('.topbar').getBoundingClientRect(); return { t: q.top, hb: h.bottom }; });
  ok(bp.t >= bp.hb - 0.5, 'the link balloon opens below the header', JSON.stringify(bp));
  await linkInput.type('https://example.com/x'); await p.keyboard.press('Enter'); await wait(200);
  ok(/href="https:\/\/example\.com\/x"/.test(await data()), 'Links work', (await data()).slice(0, 100));
}
await setData('<p>Table test</p>');
await (await p.$('[data-cke-tooltip-text^="Insert table"]')).click(); await wait(200);
await p.evaluate(() => { const c = document.querySelector('.ck-insert-table-dropdown-grid-box'); c && c.dispatchEvent(new MouseEvent('mouseover', { bubbles: true })); c && c.click(); }); await wait(200);
ok(/<table>/.test(await data()), 'Tables work');
await setData('<p>Rule test</p>');
await tool('Horizontal line');
ok(/<hr>/.test(await data()), 'Horizontal line works');
await setData('<p>Undo test</p>');
await tool('Bold');
const afterBold = await data();
await tool('Undo');
const afterUndo = await data();
await tool('Redo');
ok(/<strong>/.test(afterBold) && !/<strong>/.test(afterUndo) && /<strong>/.test(await data()), 'Undo and redo work');
ok(await p.evaluate(() => !!document.querySelector('[data-cke-tooltip-text^="Insert media"], [data-cke-tooltip-text^="Insert image"]')), 'image and media buttons present');
// HTML source and back
const srcTab = await p.evaluateHandle(() => { const t = [...document.querySelectorAll('.ed-tab')].find(x => /html|source/i.test(x.textContent)); t.scrollIntoView({ block: 'center' }); return t; });
await wait(150); await srcTab.click(); await wait(400);
ok(await p.evaluate(() => !document.querySelector('.ed-source').hidden && !!document.querySelector('.ed-source .CodeMirror')), 'HTML source view opens');
const visTab = await p.evaluateHandle(() => { const t = [...document.querySelectorAll('.ed-tab')].find(x => /visual/i.test(x.textContent)); t.scrollIntoView({ block: 'center' }); return t; });
await wait(150); await visTab.click(); await wait(400);
ok(await p.evaluate(() => !document.querySelector('.ed-visual').hidden), 'back to the visual editor');

ok(errs.length === 0, 'no JavaScript errors', [...new Set(errs)].slice(0, 3).join(' | '));
console.log(`\n${pass} passed, ${fail} failed`);
await b.close();
process.exit(fail ? 1 : 0);
