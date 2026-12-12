/* Story page layout at 16 widths (320 … 1920, phones and tablets as touch screens): the header (the headline fills
 * the column with no gap beside it, nothing next to it, the standfirst right below it), Source and Tags as two bands
 * that share one line, labels and values in aligned columns (stacked under 480 px), compact tags that share rows, no doubled separator between Related stories and Previous / Next, column widths (full width on
 * phones, article + sidebar side by side from 992 px, the story layout on the same frame as the header and the home
 * page at every width), nothing wider than the screen,
 * related-story images and thumbnails, previous / next cards, the comment form, no broken images, no console errors.
 * Read-only:  node article-layout.mjs [SITE] [--path=/article/slug]
 */
import puppeteer from 'puppeteer-core';
import { existsSync } from 'fs';
const args = Object.fromEntries(process.argv.slice(2).filter(a => a.startsWith('--')).map(a => { const s = a.slice(2); const i = s.indexOf('='); return i < 0 ? [s, ''] : [s.slice(0, i), s.slice(i + 1)]; }));
const BASE = (process.argv.slice(2).find(a => !a.startsWith('--')) || 'http://127.0.0.1:8188').replace(/\/$/, '');
let PATHS = args.path ? args.path.split(',') : null;
const WIDTHS = [320, 360, 375, 390, 414, 430, 480, 600, 768, 992, 1024, 1280, 1366, 1440, 1600, 1920];
const chrome = ['/usr/bin/google-chrome', '/usr/bin/google-chrome-stable', '/usr/bin/chromium'].find(existsSync);
let pass = 0, fail = 0;
const ok = (c, m, d = '') => { if (c) { pass++; } else { fail++; console.log('FAIL ' + m + (d !== '' ? ' — ' + String(d).slice(0, 300) : '')); } };
const b = await puppeteer.launch({ executablePath: chrome, headless: 'new', args: ['--no-sandbox'] });
if (!PATHS) {
  // no --path: the first three stories linked from the home page
  const p0 = await b.newPage();
  await p0.goto(BASE + '/', { waitUntil: 'domcontentloaded' });
  PATHS = await p0.evaluate(() => [...new Set([...document.querySelectorAll('main a[href*="/article/"]')].map(a => new URL(a.href).pathname).filter(x => /^\/article\/[^/]+$/.test(x)))].slice(0, 3));
  await p0.close();
  if (PATHS.length === 0) { console.log('FAIL no story linked from the home page'); process.exit(1); }
}
// the site frame (the header's .wrap content box) of the HOME page at each width: story pages must use the same one
const frameOf = () => { const e = document.querySelector('.tp-nav-inner, .masthead-inner'); if (!e) return null; const r = e.getBoundingClientRect(), s = getComputedStyle(e); return [r.left + parseFloat(s.paddingLeft), r.right - parseFloat(s.paddingRight)]; };
const HOME = {};
for (const w of WIDTHS.filter(x => x >= 992)) {
  const p = await b.newPage();
  await p.setViewport({ width: w, height: 900 });
  await p.goto(BASE + '/', { waitUntil: 'domcontentloaded' });
  HOME[w] = await p.evaluate(frameOf);
  await p.close();
}
for (const PATH of PATHS) for (const w of WIDTHS) {
  const p = await b.newPage();
  const errs = [];
  p.on('pageerror', e => errs.push(e.message));
  p.on('console', m => { if (m.type() === 'error') errs.push(m.text()); });
  await p.setViewport({ width: w, height: 900, isMobile: w < 768, hasTouch: w < 1024 });   // touch screens get the larger touch targets
  await p.goto(BASE + PATH, { waitUntil: 'networkidle2' });
  // load every lazy image: scroll down the page step by step
  await p.evaluate(async () => { for (let y = 0; y < document.documentElement.scrollHeight; y += 600) { scrollTo(0, y); await new Promise(r => setTimeout(r, 60)); } scrollTo(0, 0); });
  await new Promise(r => setTimeout(r, 500));
  const m = await p.evaluate(() => {
    const R = e => e ? e.getBoundingClientRect() : null;
    const cs = e => getComputedStyle(e);
    const q = s => document.querySelector(s);
    const vw = document.documentElement.clientWidth;
    // anything (except deliberate sideways scrollers and off-screen helpers) reaching past the screen
    const wide = [];
    for (const e of document.querySelectorAll('body *')) {
      if (e.closest('.vs-rail, .tp-nav, .sub-nav, .card-share, .drawer, .sr-only, [hidden], script, style, .bv-ticker, .ticker, .skip-link, .hp-field, svg')) continue;
      const r = e.getBoundingClientRect(); if (r.width === 0 || r.height === 0) continue;
      // clipped by a parent that does not scroll past the screen (a ticker, a carousel): not visible overflow
      let clip = false;
      for (let a = e.parentElement; a && a !== document.body; a = a.parentElement) { const o = getComputedStyle(a).overflowX; if (o !== 'visible') { const ar = a.getBoundingClientRect(); if (ar.left >= -0.5 && ar.right <= vw + 0.5) { clip = true; break; } } }
      if (clip) continue;
      if (r.right > vw + 0.5 || r.left < -0.5) wide.push((e.className || e.tagName).toString().slice(0, 40) + ' ' + Math.round(r.left) + '…' + Math.round(r.right));
    }
    const src = q('.art-source'), tags = q('.dyn-article-tags'), share = q('.dyn-share');
    const art = q('.dyn-article'), side = q('.dyn-side-col'), lay = q('.dyn-layout');
    const rel = q('.bv-related'), adj = q('.art-adjacent'), tiles = [...document.querySelectorAll('.bv-related .tile')];
    const imgs = [...document.querySelectorAll('.dyn-article img, .dyn-side-col img')].filter(i => i.getBoundingClientRect().width > 0);
    const cards = [...document.querySelectorAll('.art-adjacent .adj:not(.adj-empty)')];
    const form = q('.cm-new'), fields = form ? [...form.querySelectorAll('input:not([type=hidden]):not([type=checkbox]), textarea')].filter(x => x.getBoundingClientRect().width > 0 && x.getBoundingClientRect().left > -1000) : [];   // (the off-screen spam trap is not a field)
    const lastTile = tiles[tiles.length - 1];
    // the headline: its lines (as drawn), what stands beside it, the gap to the standfirst
    const h1 = q('.art-head h1'), lede = q('.art-head .lede');
    const head = h1 && (() => {
      const rg = document.createRange(); rg.selectNodeContents(h1);
      const lines = []; for (const r of rg.getClientRects()) { const l = lines.find(x => Math.abs(x.t - r.top) < 4); if (l) { l.l = Math.min(l.l, r.left); l.r = Math.max(l.r, r.right); } else lines.push({ t: r.top, l: r.left, r: r.right }); }
      const hr = R(h1), col = R(q('.dyn-article'));
      // the first word of the second line and the width of a space: could it have stayed on the first line?
      let next = 0, space = 0;
      const tn = [...h1.childNodes].find(n => n.nodeType === 3);
      if (tn && lines.length > 1) {
        const re = /\S+/g; let mm;
        while ((mm = re.exec(tn.data))) { const wr = document.createRange(); wr.setStart(tn, mm.index); wr.setEnd(tn, mm.index + mm[0].length); const r = wr.getClientRects()[0]; if (r && Math.abs(r.top - lines[1].t) < 4) { next = r.width; break; } }
        const sr = document.createRange(); const sp = tn.data.indexOf(' '); if (sp >= 0) { sr.setStart(tn, sp); sr.setEnd(tn, sp + 1); space = sr.getBoundingClientRect().width; }
      }
      const beside = [...document.querySelectorAll('.art-head > *, .dyn-article > *')].filter(e => e !== h1 && !e.contains(h1) && !h1.contains(e)).filter(e => { const r = R(e); return r.width > 0 && r.height > 0 && r.top < hr.bottom - 2 && r.bottom > hr.top + 2; }).map(e => e.className || e.tagName);
      return { lines: lines.map(x => Math.round(x.r - x.l)), next, space, colW: col.width, h1W: hr.width, h1L: hr.left, colL: col.left, beside, ledeGap: lede ? R(lede).top - hr.bottom : null, fs: parseFloat(cs(h1).fontSize), lh: parseFloat(cs(h1).lineHeight) / parseFloat(cs(h1).fontSize),
        emptyAds: [...document.querySelectorAll('.ad-slot')].filter(a => { const r = R(a); return r.height > 0 && !a.querySelector('img, iframe, ins, video, a, [class*="ad-preview"]'); }).length };
    })();
    // tags: height of a one-line tag, and rows compared with how many rows the tags need at this width
    const tagEls = tags ? [...tags.querySelectorAll('.art-tag')] : [];
    const tagInfo = tags && tagEls.length && (() => {
      const list = tags.querySelector('.dyn-tags-list'), lw = R(list).width, gap = parseFloat(cs(list).columnGap) || 0;
      const rows = new Set(tagEls.map(t => Math.round(R(t).top))).size;
      let need = 1, x = 0; tagEls.forEach(t => { const tw = R(t).width; if (x > 0 && x + gap + tw > lw + 0.5) { need++; x = tw; } else x += (x > 0 ? gap : 0) + tw; });
      const oneLine = tagEls.filter(t => t.getClientRects().length === 1 && R(t).width < lw - 1);
      return { rows, need, maxH: Math.max(...oneLine.map(t => R(t).height), 0), minH: Math.min(...tagEls.map(t => R(t).height)), inside: tagEls.every(t => R(t).right <= R(list).right + 0.5 && R(t).left >= R(list).left - 0.5) };
    })();
    return {
      head, tagInfo,
      vw, scrollW: document.documentElement.scrollWidth, wide: wide.slice(0, 5),
      frame: (() => { const e = q('.tp-nav-inner, .masthead-inner'); if (!e) return null; const r = R(e), s = cs(e); return [r.left + parseFloat(s.paddingLeft), r.right - parseFloat(s.paddingRight)]; })(),
      lay: R(lay) && [R(lay).left, R(lay).width], art: [R(art).left, R(art).width], side: side && [R(side).left, R(side).width, R(side).top, R(art).bottom],
      src: src && { top: cs(src).borderTopWidth, bot: cs(src).borderBottomWidth, color: cs(src).borderTopColor, lblX: R(src.querySelector('.art-source-l')).left, valX: R(src.querySelector('.art-source-v')).left, y0: R(src).top, y1: R(src).bottom, w: R(src).width, lblBase: R(src.querySelector('.art-source-l')).bottom, valBase: R(src.querySelector('.art-source-v')).bottom, valTop: R(src.querySelector('.art-source-v')).top },
      tags: tags && { top: cs(tags).borderTopWidth, bot: cs(tags).borderBottomWidth, color: cs(tags).borderBottomColor, lblX: R(tags.querySelector('.dyn-tags-lbl')).left, valX: R(tags.querySelector('.dyn-tags-list') || tags.querySelector('.art-tag')).left, valTop: R(tags.querySelector('.dyn-tags-list') || tags.querySelector('.art-tag')).top, lblBase: R(tags.querySelector('.dyn-tags-lbl')).bottom, y0: R(tags).top, y1: R(tags).bottom, w: R(tags).width, adjacent: src && src.nextElementSibling === tags,
        chipsIn: [...tags.querySelectorAll('.art-tag')].every(t => R(t).right <= R(tags).right + 0.5) },
      share: share && { top: cs(share).borderTopWidth, y0: R(share).top, afterRow: (tags || src) ? (tags || src).nextElementSibling === share : false, rowEnd: (tags || src) ? R(tags || src).bottom : 0 },
      rel: rel && { w: R(rel).width, first: tiles[0] && (() => { const f = R(tiles[0].querySelector('.media-frame img')); return [f.width, f.height]; })(), thumbs: tiles.slice(1).map(t => { const f = R(t.querySelector('.media-frame img')); return [Math.round(f.width), Math.round(f.height)]; }),
        titlesFit: tiles.every(t => { const h = t.querySelector('.title-sm'), mt = t.querySelector('.meta'); return R(h).right <= R(t).right + 0.5 && R(mt).right <= R(t).right + 0.5; }),
        lastLine: lastTile ? cs(lastTile).borderBottomWidth : '0px', lastBottom: lastTile ? R(lastTile).bottom : 0 },
      adj: adj && { top: cs(adj).borderTopWidth, y0: R(adj).top, w: R(adj).width, cards: cards.map(c => ({ l: R(c).left, w: R(c).width, t: R(c).top, fit: c.scrollWidth <= c.clientWidth + 1 && R(c.querySelector('.adj-title')).right <= R(c).right + 0.5 })) },
      form: form && { w: R(form).width, fields: fields.map(f => ({ l: R(f).left, r: R(f).right, w: R(f).width, name: f.name })), formL: R(form).left, formR: R(form).right,
        submit: (() => { const s = form.querySelector('button[type=submit]'); if (!s) return null; const r = R(s); return { r: r.right, h: r.height }; })() },
      // the site's own images only: test data and real stories may point at other hosts, which this check cannot vouch for
      broken: imgs.filter(i => i.complete && i.naturalWidth === 0 && new URL(i.currentSrc || i.src, location.href).origin === location.origin).map(i => i.currentSrc || i.src).slice(0, 3),
      unloaded: imgs.filter(i => !i.complete).length,
    };
  });
  const t = w + 'px ' + PATH;
  ok(m.scrollW <= m.vw && m.wide.length === 0, `${t} nothing wider than the screen`, `scrollWidth ${m.scrollW} / ${m.vw}; ${m.wide.join(', ')}`);
  // columns
  const pad = m.vw <= 768 ? 16 : null;
  if (m.vw <= 991) {
    ok(Math.abs(m.art[0] - 16) < 1 && Math.abs(m.art[1] - (m.vw - 32)) < 1, `${t} story column = screen minus 16 px each side`, JSON.stringify(m.art));
    ok(!m.side || (m.side[2] >= m.side[3] - 1 && Math.abs(m.side[1] - m.art[1]) < 1), `${t} sidebar stacked below the story at the same width`, JSON.stringify(m.side));
  } else {
    ok(m.side && m.side[0] >= m.art[0] + m.art[1], `${t} sidebar beside the story, no overlap`, JSON.stringify([m.art, m.side]));
    ok(m.art[1] >= 600, `${t} story column is not narrow`, m.art[1]);
    const left = m.lay[0], right = m.vw - m.lay[0] - m.lay[1];
    ok(Math.abs(left - right) < 2, `${t} layout centred`, `${left} / ${right}`);
    ok(m.frame && Math.abs(m.lay[0] - m.frame[0]) < 1 && Math.abs(m.lay[0] + m.lay[1] - m.frame[1]) < 1, `${t} story layout spans the site frame (the header's edges)`, JSON.stringify([m.lay, m.frame]));
    ok(HOME[w] && Math.abs(m.lay[0] - HOME[w][0]) < 1 && Math.abs(m.lay[0] + m.lay[1] - HOME[w][1]) < 1, `${t} same outer edges as the home page at this width`, JSON.stringify([[m.lay[0], m.lay[0] + m.lay[1]], HOME[w]]));
  }
  // the headline
  if (m.head) {
    const H = m.head;
    ok(H.beside.length === 0, `${t} nothing stands beside the headline`, H.beside.join(', '));
    ok(Math.abs(H.h1W - H.colW) < 1 && Math.abs(H.h1L - H.colL) < 1, `${t} the headline spans the story column`, `${H.h1W} / ${H.colW}`);
    // a headline of two or more lines fills its first line: the next word would not have fitted beside it
    if (H.lines.length > 1) ok(H.lines[0] + H.space + H.next > H.colW - 1, `${t} the headline's first line fills the column (no gap beside it)`, JSON.stringify(H.lines) + ' + next word ' + Math.round(H.next) + ' of ' + Math.round(H.colW));
    ok(H.lh >= 1.1 && H.lh <= 1.35 && H.fs >= 26 && H.fs <= 40, `${t} headline size and line height`, H.fs + 'px / ' + H.lh.toFixed(2));
    if (H.ledeGap !== null) ok(H.ledeGap >= 4 && H.ledeGap <= 24, `${t} the standfirst sits right below the headline`, H.ledeGap);
    ok(H.emptyAds === 0, `${t} no empty advertisement box takes space`, H.emptyAds);
  }
  if (m.tagInfo) {
    const T = m.tagInfo;
    ok(T.maxH <= 34 && T.minH >= 24, `${t} tags are compact (one-line tag ${Math.round(T.maxH)} px high, at least 24 px to tap)`, JSON.stringify(T));
    ok(T.rows === T.need, `${t} tags share rows whenever they fit (${T.rows} rows)`, JSON.stringify(T));
    ok(T.inside, `${t} every tag stays inside the list`);
  }
  // Source and Tags
  if (m.src) ok(m.src.top === '1px' && m.src.bot === '1px', `${t} Source has its own top and bottom line`, m.src.top + ' ' + m.src.bot);
  if (m.tags && !m.src) ok(m.tags.top === '1px' && m.tags.bot === '1px', `${t} Tags have their own top and bottom line`);
  if (m.share && m.share.afterRow) ok(m.share.top === '0px' && Math.abs(m.share.y0 - m.share.rowEnd) < 0.5, `${t} Share uses the line under the last row (no doubled line)`, m.share.top);
  if (m.src && m.tags) {
    ok(m.tags.bot === '1px' && (m.tags.adjacent ? m.tags.top === '0px' && Math.abs(m.tags.y0 - m.src.y1) < 0.5 : m.tags.top === '1px'), `${t} Tags share the line under Source (one line between them) and have a line below`, JSON.stringify([m.src.y1, m.tags.y0, m.tags.top]));
    ok(m.src.color === m.tags.color, `${t} same line colour`, m.src.color + ' / ' + m.tags.color);
    // side by side from 480 px; on narrower phones each label sits above its values (the values get the full width)
    if (m.vw >= 480) ok(Math.abs(m.src.lblX - m.tags.lblX) < 0.5 && Math.abs(m.src.valX - m.tags.valX) < 0.5 && m.src.valX > m.src.lblX, `${t} labels and values in aligned columns`, JSON.stringify([m.src.lblX, m.src.valX, m.tags.lblX, m.tags.valX]));
    else ok(Math.abs(m.src.lblX - m.tags.lblX) < 0.5 && Math.abs(m.src.valX - m.src.lblX) < 0.5 && Math.abs(m.tags.valX - m.tags.lblX) < 0.5 && m.src.valTop >= m.src.lblBase - 0.5 && m.tags.valTop >= m.tags.lblBase - 0.5, `${t} labels above their values, all aligned on the left`, JSON.stringify([m.src.lblX, m.src.valX, m.tags.lblX, m.tags.valX]));
    ok(m.tags.chipsIn, `${t} tags wrap inside the row`);
  }
  // Related stories and previous / next
  if (m.rel) {
    ok(Math.abs(m.rel.w - m.art[1]) < 1, `${t} related stories span the story column`, m.rel.w);
    ok(m.rel.first && Math.abs(m.rel.first[0] / m.rel.first[1] - 16 / 9) < 0.03, `${t} related lead image 16:9`, JSON.stringify(m.rel.first));
    ok(m.rel.titlesFit, `${t} related titles and meta inside their cards`);
    if (m.vw <= 768) ok(m.rel.thumbs.every(x => x[0] > 0 && Math.abs(x[0] / x[1] - 16 / 9) < 0.05 && x[0] === m.rel.thumbs[0][0]), `${t} related thumbnails same size, 16:9`, JSON.stringify(m.rel.thumbs));
  }
  if (m.adj) {
    ok(Math.abs(m.adj.w - m.art[1]) < 1, `${t} previous / next span the story column`, m.adj.w);
    const c = m.adj.cards;
    ok(c.every(x => x.fit), `${t} previous / next titles fit`);
    if (c.length === 2) {
      const stacked = Math.abs(c[0].t - c[1].t) > 1;
      ok(m.vw < 576 ? stacked && c.every(x => Math.abs(x.w - m.adj.w) < 1) : !stacked && Math.abs(c[0].w - c[1].w) < 1, `${t} previous / next ${m.vw < 576 ? 'stacked, full width' : 'side by side, equal width'}`, JSON.stringify(c));
    }
    if (m.rel && m.vw <= 768) ok(m.rel.lastLine === '1px' && m.adj.top === '0px', `${t} one line between related stories and previous / next`, `last story ${m.rel.lastLine}, nav ${m.adj.top}`);
    if (m.rel && m.vw > 768) ok(m.rel.lastLine === '0px' && m.adj.top === '1px', `${t} one line between related stories and previous / next`, `last story ${m.rel.lastLine}, nav ${m.adj.top}`);
  }
  // comments
  if (m.form) {
    ok(m.form.fields.length > 0 && m.form.fields.every(f => f.l >= m.form.formL - 0.5 && f.r <= m.form.formR + 0.5), `${t} comment fields inside the form`, JSON.stringify(m.form.fields));
    const ta = m.form.fields.find(f => f.name === 'body' || f.name === 'comment' || f.name === 'content') || m.form.fields[0];
    ok(ta && ta.w >= m.form.w - 2 * 24 - 2, `${t} comment box uses the form width`, JSON.stringify([ta, m.form.w]));
    ok(!m.form.submit || (m.form.submit.r <= m.form.formR + 0.5 && m.form.submit.h >= 24), `${t} submit button reachable`, JSON.stringify(m.form.submit));
  }
  ok(m.broken.length === 0, `${t} no broken images on this site`, m.broken.join(' '));
  ok(errs.length === 0, `${t} no console errors`, errs.join(' | '));
  await p.close();
}
await b.close();
console.log(`${fail === 0 ? 'PASSED' : 'FAILED'}: ${pass} passed, ${fail} failed (${WIDTHS.length} widths × ${PATHS.length} stories)`);
process.exit(fail === 0 ? 0 : 1);
