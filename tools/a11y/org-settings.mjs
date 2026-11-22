/* Organization address settings, end to end: Site Settings form → database → every page's Organization JSON-LD.
 *
 *   node org-settings.mjs http://127.0.0.1:8188 --user=… --pass=…
 *
 * CHANGES SETTINGS (address, legal name, support contact) and puts the original values back at the end: run it on a
 * test copy only, never on a live site. Exit 1 on any failure.
 *
 * Checks: the six sections in order; the address inputs and the country list; save → success notice → values after
 * a reload; PostalAddress with exactly the saved values on the home page, an article, a category and the contact page
 * (one Organization entity each, valid JSON); Unicode values; empty fields left out (no empty properties, no
 * placeholder address); a one-line office address as the fallback; international postal codes; a wrong PIN code
 * rejected beside the field both in the browser and by the server (the saved value is kept); CSRF and admin-only
 * access; other Organization data (name, social profiles, contact points) unchanged; no sideways scrolling and the
 * two-column / stacked address grid at 320-1440 px; no JavaScript errors.
 */
import puppeteer from 'puppeteer-core';
import { existsSync } from 'fs';

const args = Object.fromEntries(process.argv.slice(3).map(a => { const s = a.replace(/^--/, ''); const i = s.indexOf('='); return i < 0 ? [s, ''] : [s.slice(0, i), s.slice(i + 1)]; }));
const BASE = (process.argv[2] || 'http://127.0.0.1:8188').replace(/\/$/, '');
const chrome = ['/usr/bin/google-chrome', '/usr/bin/google-chrome-stable', '/usr/bin/chromium'].find(existsSync);
let pass = 0, fail = 0;
const ok = (c, m, d = '') => { if (c) { pass++; console.log('PASS ' + m); } else { fail++; console.log('FAIL ' + m + (d !== '' ? ' — ' + d : '')); } };
const b = await puppeteer.launch({ executablePath: chrome, headless: 'new', args: ['--no-sandbox'] });
const p = await b.newPage();
const errs = [];
p.on('pageerror', e => errs.push(e.message));
p.on('console', m => { if (m.type() === 'error' && !/favicon|status of 404|status of 419/.test(m.text())) errs.push(m.text()); });   // 419: this test's own POST without a CSRF token
p.on('dialog', d => d.accept());
await p.setViewport({ width: 1280, height: 900 });

const ADDR = ['contact_street', 'contact_locality', 'contact_region', 'contact_postal_code', 'contact_country'];
const EXTRA = ['site_legal_name', 'contact_support', 'contact_address'];
const PROP = { contact_street: 'streetAddress', contact_locality: 'addressLocality', contact_region: 'addressRegion', contact_postal_code: 'postalCode', contact_country: 'addressCountry' };

await p.goto(BASE + '/admin/login.php', { waitUntil: 'networkidle2' });
await p.type('input[name=identifier]', args.user || ''); await p.type('input[name=password]', args.pass || '');
await Promise.all([p.waitForNavigation(), p.click('button[type=submit]')]);

const open = async () => { await p.goto(BASE + '/admin/settings.php', { waitUntil: 'networkidle2' }); };
const values = keys => p.evaluate(ks => Object.fromEntries(ks.map(k => [k, (document.getElementById('set-' + k) || {}).value ?? null])), keys);
/** fill the form like a person (select by value, clear and type) and press Save */
const save = async (vals) => {
  await open();
  for (const [k, v] of Object.entries(vals)) {
    const sel = '#set-' + k;
    if (await p.$eval(sel, e => e.tagName) === 'SELECT') { await p.select(sel, v); }
    else { await p.$eval(sel, e => { e.value = ''; }); if (v !== '') await p.type(sel, v); }
  }
  await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle2' }).catch(() => null), p.$eval('form.set-form button.btn[type=submit]:not([name])', e => e.click())]);
};
const notice = () => p.evaluate(() => { const a = document.querySelector('.content .alert'); return a ? a.className + ' | ' + a.textContent.trim().replace(/\s+/g, ' ') : ''; });
/** every JSON-LD block of a public page parsed; the Organization nodes */
const ld = async (path) => {
  const html = await (await fetch(BASE + path)).text();
  const blocks = [...html.matchAll(/<script type="application\/ld\+json">([\s\S]*?)<\/script>/g)].map(m => m[1]);
  const orgs = []; let bad = 0;
  for (const s of blocks) {
    try { const d = JSON.parse(s); for (const n of d['@graph'] || [d]) { if (String(n['@id'] || '').endsWith('/#organization')) orgs.push(n); } } catch { bad++; }
  }
  return { orgs, bad, html };
};

// ---- the form ----
await open();
const sections = await p.$$eval('.panel-title', hs => hs.map(h => h.textContent.trim()));
const want = ['General Website Settings', 'Organization Information', 'Contact Information', 'Organization Address', 'Social Media Profiles', 'SEO & Structured Data'];
ok(JSON.stringify(sections.slice(0, 6)) === JSON.stringify(want), 'sections in order', sections.slice(0, 7).join(' / '));
for (const k of [...ADDR, ...EXTRA, 'seo_publisher_name', 'site_url', 'site_org_description', 'seo_publisher_logo', 'contact_general_email', 'contact_phone', 'contact_email']) {
  ok(await p.$('#set-' + k) !== null, 'field #set-' + k + ' exists');
}
ok(await p.$eval('#set-contact_locality', e => e.closest('label').textContent.includes('City / Locality')), 'City / Locality is labelled');
ok(await p.$eval('#set-contact_postal_code', e => e.closest('label').textContent.includes('Postal code')), 'Postal code is labelled');
ok(await p.$eval('#set-contact_country', e => e.tagName === 'SELECT' && e.querySelectorAll('option').length >= 250 && !!e.querySelector('option[value="IN"]')), 'country is a list of ISO codes (with IN)');

const orig = await values([...ADDR, ...EXTRA]);
const before = (await ld('/')).orgs[0] || {};

// ---- save, reload, JSON-LD ----
const A = { contact_street: 'Chh. N-6, CIDCO', contact_locality: 'Chhatrapati Sambhajinagar', contact_region: 'Maharashtra', contact_postal_code: '431003', contact_country: 'IN' };
await save({ ...A, site_legal_name: 'Ridhu Test Media LLP', contact_support: 'support@example.com' });
ok(/alert-success/.test(await notice()), 'success notice after saving', await notice());
await p.reload({ waitUntil: 'networkidle2' });
const got = await values(ADDR);
ok(JSON.stringify(got) === JSON.stringify(A), 'values are still there after a reload', JSON.stringify(got));
for (const path of ['/', '/contact-us.php', ...(await p.evaluate(async (base) => { const h = await (await fetch(base + '/')).text(); const d = new DOMParser().parseFromString(h, 'text/html');
  const art = [...d.querySelectorAll('a[href*="/article/"]')].map(a => new URL(a.href).pathname).find(u => u.split('/').length > 3);
  const cat = [...d.querySelectorAll('a[href*="/category/"]')].map(a => new URL(a.href).pathname).find(u => u.split('/').filter(Boolean).length === 2);
  return [art, cat].filter(Boolean); }, BASE))]) {
  const { orgs, bad } = await ld(path);
  ok(bad === 0, path + ': every JSON-LD block is valid JSON');
  ok(orgs.length === 1, path + ': exactly one Organization entity', String(orgs.length));
  const a = (orgs[0] || {}).address || {};
  ok(a['@type'] === 'PostalAddress' && Object.entries(A).every(([k, v]) => a[PROP[k]] === v) && Object.keys(a).length === 6, path + ': PostalAddress has the saved values', JSON.stringify(a));
}
const after = (await ld('/')).orgs[0] || {};
ok(after.addressLocality === undefined && after.address.addressLocality === 'Chhatrapati Sambhajinagar' && after.address.postalCode === '431003', 'addressLocality and postalCode populated');
ok(after.legalName === 'Ridhu Test Media LLP', 'legalName from Site Settings', String(after.legalName));
ok((after.contactPoint || []).some(c => c.contactType === 'customer support' && c.email === 'support@example.com'), 'customer support contact point');
ok(after.name === before.name && JSON.stringify(after.sameAs) === JSON.stringify(before.sameAs) && after['@id'] === before['@id'] && after.url === before.url
  && JSON.stringify((after.contactPoint || []).filter(c => c.contactType === 'editorial')) === JSON.stringify((before.contactPoint || []).filter(c => c.contactType === 'editorial'))
  && JSON.stringify(after.logo) === JSON.stringify(before.logo), 'name, @id, url, logo, social profiles and editorial contact unchanged');

// ---- Unicode ----
await save({ contact_locality: 'छत्रपती संभाजीनगर', contact_region: 'महाराष्ट्र' });
ok(/alert-success/.test(await notice()), 'Unicode city and state accepted', await notice());
{ const a = ((await ld('/')).orgs[0] || {}).address || {}; ok(a.addressLocality === 'छत्रपती संभाजीनगर' && a.addressRegion === 'महाराष्ट्र', 'Unicode values in JSON-LD', JSON.stringify(a)); }

// ---- wrong PIN code: in the browser, beside the field ----
await open();
await p.$eval('#set-contact_postal_code', e => { e.value = ''; }); await p.type('#set-contact_postal_code', '43100');
const url0 = p.url();
await p.$eval('form.set-form button.btn[type=submit]:not([name])', e => e.click());
await new Promise(r => setTimeout(r, 600));
const cErr = await p.$eval('#err-contact_postal_code', e => (e.hidden ? '' : e.textContent));
ok(p.url() === url0 && /PIN/.test(cErr) && await p.$eval('#set-contact_postal_code', e => e.getAttribute('aria-invalid') === 'true' && document.activeElement === e), 'wrong PIN stopped in the browser, message beside the field', cErr);
ok(await p.$eval('#set-contact_postal_code', e => { const er = document.getElementById('err-contact_postal_code').getBoundingClientRect(), r = e.getBoundingClientRect(); return er.top >= r.bottom - 1 && er.top - r.bottom < 40 && Math.abs(er.left - r.left) < 4; }), 'error is placed directly under its field');

// ---- wrong values sent without the browser check (server side) ----
const token = await p.$eval('input[name=_csrf]', e => e.value);
const formPost = async (extra, withToken = true) => p.evaluate(async (base, extra, token, withToken) => {
  const f = new FormData(document.querySelector('form.set-form'));
  if (!withToken) f.delete('_csrf'); else f.set('_csrf', token);
  for (const [k, v] of Object.entries(extra)) f.set(k, v);
  const r = await fetch(base + '/admin/settings.php', { method: 'POST', body: f, credentials: 'same-origin', redirect: 'manual' });
  return r.status || (r.type === 'opaqueredirect' ? 302 : 0);
}, BASE, extra, token, withToken);
await open();
await formPost({ contact_postal_code: '43100', contact_locality: '<b>x</b>', contact_country: 'ZZ' });
await open();
const sErr = await p.evaluate(() => ['contact_postal_code', 'contact_locality', 'contact_country'].map(k => { const e = document.getElementById('err-' + k); return e && !e.hidden ? e.textContent : ''; }));
ok(sErr.every(Boolean), 'server rejects a wrong PIN, markup in the city and an unknown country, beside each field', JSON.stringify(sErr));
ok(/alert-warning/.test(await notice()), 'warning notice lists the fields that were not saved', await notice());
ok(await p.$eval('#set-contact_postal_code', e => e.value === '43100' && e.getAttribute('aria-invalid') === 'true'), 'the rejected input is shown again for correcting');
{ const a = ((await ld('/')).orgs[0] || {}).address || {}; ok(a.postalCode === '431003' && a.addressCountry === 'IN' && a.addressLocality === 'छत्रपती संभाजीनगर', 'saved values kept after the rejected save', JSON.stringify(a)); }
await open();
ok(await p.$eval('#err-contact_postal_code', e => e.hidden), 'errors are gone on the next visit');

// ---- CSRF and access ----
ok(![200, 302, 303].includes(await formPost({ contact_locality: 'CSRF test' }, false)) || ((await ld('/')).orgs[0].address.addressLocality !== 'CSRF test'), 'a POST without the CSRF token changes nothing');
{ const r = await fetch(BASE + '/admin/settings.php', { redirect: 'manual' }); ok([301, 302, 303].includes(r.status) && /login/.test(r.headers.get('location') || ''), 'signed-out visitors are sent to the login page', r.status + ' ' + r.headers.get('location')); }

// ---- international formats ----
for (const [cc, pc] of [['US', '12345-6789'], ['GB', 'SW1A 1AA'], ['CA', 'K1A 0B1'], ['NL', '1012 JS']]) {
  await save({ contact_country: cc, contact_postal_code: pc });
  const a = ((await ld('/')).orgs[0] || {}).address || {};
  ok(a.addressCountry === cc && a.postalCode === pc, cc + ' postal code ' + pc + ' accepted', JSON.stringify(a));
}

// ---- empty fields: left out, never placeholders ----
await save({ contact_region: '', contact_street: '', contact_country: 'IN', contact_postal_code: '431003' });
{ const a = ((await ld('/')).orgs[0] || {}).address || {};
  ok(!('addressRegion' in a) && !('streetAddress' in a) && Object.values(a).every(v => v !== ''), 'empty street and state are left out', JSON.stringify(a)); }
await save({ contact_street: '', contact_locality: '', contact_region: '', contact_postal_code: '', contact_country: '', contact_address: 'Office line for readers' });
{ const a = ((await ld('/')).orgs[0] || {}).address || {};
  ok(JSON.stringify(a) === JSON.stringify({ '@type': 'PostalAddress', streetAddress: 'Office line for readers' }), 'only the one-line office address: published as streetAddress, no country invented', JSON.stringify(a)); }
await save({ contact_address: '' });
{ const o = (await ld('/')).orgs[0] || {}; ok(!('address' in o), 'no address saved: no address property at all', JSON.stringify(o.address)); }
await save({ contact_locality: 'Chhatrapati Sambhajinagar', contact_region: 'Maharashtra', contact_postal_code: '431003', contact_country: 'IN' });
{ const html = await (await fetch(BASE + '/')).text();
  ok(html.includes('Chhatrapati Sambhajinagar, Maharashtra 431003, India'), 'footer shows the address built from the fields when there is no office line'); }

// ---- layout ----
for (const w of [320, 390, 768, 1024, 1440]) {
  await p.setViewport({ width: w, height: 900, isMobile: w < 768, hasTouch: w < 1024 });
  await open();
  const g = await p.evaluate(() => {
    const r = id => document.getElementById(id).closest('.f-label').getBoundingClientRect();
    const loc = r('set-contact_locality'), reg = r('set-contact_region'), pin = r('set-contact_postal_code'), cc = r('set-contact_country'), st = r('set-contact_street');
    return { over: document.documentElement.scrollWidth - document.documentElement.clientWidth, side: Math.abs(loc.top - reg.top) < 2 && reg.left > loc.right, pinSide: Math.abs(pin.top - cc.top) < 2,
      stacked: reg.top > loc.bottom - 1 && cc.top > pin.bottom - 1, streetFull: st.width >= reg.right - loc.left - 2 };
  });
  ok(g.over <= 0, w + ' px: no sideways scrolling', g.over + 'px');
  if (w > 768) ok(g.side && g.pinSide && g.streetFull, w + ' px: address fields in two columns, street address full width', JSON.stringify(g));
  else ok(g.stacked, w + ' px: address fields stacked', JSON.stringify(g));
}
await p.setViewport({ width: 1280, height: 900 });

// ---- put the original values back ----
await save(orig);
ok(JSON.stringify(await values([...ADDR, ...EXTRA])) === JSON.stringify(orig), 'original values restored');
ok(errs.length === 0, 'no JavaScript errors', [...new Set(errs)].slice(0, 3).join(' | '));
console.log(`\n${pass} passed, ${fail} failed`);
await b.close();
process.exit(fail ? 1 : 0);
