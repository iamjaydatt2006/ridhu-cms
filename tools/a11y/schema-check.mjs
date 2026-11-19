// Checks the JSON-LD of a page against the schema.org vocabulary:
//   node schema-check.mjs <url> [--expect=LiveBlogPosting]
// For every node: is the @type a schema.org type, is each property defined for that type (or a parent
// type), is a property used with a value of the right kind (text, URL, date, number, object). Also flags
// empty values, duplicate @ids, and timestamps without a timezone. This validates against the vocabulary
// only. Google's Rich Results Test decides eligibility for a search feature, and it has not been run here.
import { readFileSync, existsSync, writeFileSync } from 'node:fs';

const url = process.argv[2];
const expect = (process.argv.find(a => a.startsWith('--expect=')) || '').slice(9);
if (!url) { console.error('usage: node schema-check.mjs <url> [--expect=Type]'); process.exit(2); }

const VOCAB = '/tmp/schemaorg-current-https.jsonld';
if (!existsSync(VOCAB)) {
  const r = await fetch('https://raw.githubusercontent.com/schemaorg/schemaorg/main/data/releases/29.0/schemaorg-current-https.jsonld');
  if (!r.ok) { console.error('Could not download the schema.org vocabulary (' + r.status + '). Not tested.'); process.exit(3); }
  writeFileSync(VOCAB, Buffer.from(await r.arrayBuffer()));
}
const g = JSON.parse(readFileSync(VOCAB, 'utf8'))['@graph'];
const short = id => String(id).replace(/^schema:/, '').replace(/^https?:\/\/schema\.org\//, '');
const types = new Map(), props = new Map();
const arr = v => v === undefined ? [] : Array.isArray(v) ? v : [v];
for (const n of g) {
  const t = arr(n['@type']).map(short);
  if (t.includes('rdfs:Class') || t.includes('Class')) types.set(short(n['@id']), { parents: arr(n['rdfs:subClassOf']).map(x => short(x['@id'])) });
  if (t.includes('rdf:Property')) props.set(short(n['@id']), { domains: arr(n['https://schema.org/domainIncludes'] || n['schema:domainIncludes']).map(x => short(x['@id'])), ranges: arr(n['https://schema.org/rangeIncludes'] || n['schema:rangeIncludes']).map(x => short(x['@id'])) });
}
const ancestors = t => { const out = new Set(); const q = [t]; while (q.length) { const x = q.pop(); if (out.has(x)) continue; out.add(x); (types.get(x)?.parents || []).forEach(p => q.push(p)); } return out; };

const res = await fetch(url, { headers: { Accept: 'text/html' } });
if (!res.ok) { console.error('HTTP ' + res.status + ' for ' + url + '. Not tested.'); process.exit(3); }
const html = await res.text();
const blocks = [...html.matchAll(/<script type="application\/ld\+json">([\s\S]*?)<\/script>/g)];
let errors = 0, warnings = 0; const ids = new Map(); let seen = new Set();
const err = m => { errors++; console.log('ERROR   ' + m); }, warn = m => { warnings++; console.log('WARNING ' + m); };
console.log(blocks.length + ' JSON-LD block(s) in ' + url);

const kindOf = v => typeof v === 'string' ? 'Text' : typeof v === 'number' ? 'Number' : typeof v === 'boolean' ? 'Boolean' : v && typeof v === 'object' ? 'Thing' : 'Null';
const isDate = v => /^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:\d{2})?)?$/.test(v);

function visit(node, path) {
  if (Array.isArray(node)) { node.forEach((n, i) => visit(n, path + '[' + i + ']')); return; }
  if (!node || typeof node !== 'object') return;
  const own = arr(node['@type']).map(short);
  for (const t of own) { seen.add(t); if (!types.has(t)) err(path + ': "' + t + '" is not a schema.org type'); }
  const all = new Set(); own.forEach(t => ancestors(t).forEach(a => all.add(a)));
  if (node['@id']) { const k = node['@id']; if (ids.has(k) && Object.keys(node).length > 1 && ids.get(k)) err(path + ': @id "' + k + '" is defined twice'); ids.set(k, Object.keys(node).length > 1 || ids.get(k)); }
  for (const [k, v] of Object.entries(node)) {
    if (k.startsWith('@')) continue;
    const p = props.get(k);
    if (!p && (k === 'query-input')) { continue; }   // Google's documented sitelinks search box property, not in the vocabulary
    if (!p) { err(path + '.' + k + ': "' + k + '" is not a schema.org property'); continue; }
    if (own.length && p.domains.length && ![...all].some(a => p.domains.includes(a))) err(path + '.' + k + ': not defined for ' + own.join('/') + ' (expected on ' + p.domains.slice(0, 4).join(', ') + ')');
    for (const item of arr(v)) {
      if (item === '' || item === null || (Array.isArray(item) && !item.length) || (item && typeof item === 'object' && !Object.keys(item).length)) { err(path + '.' + k + ': empty value'); continue; }
      const kind = kindOf(item);
      const r = new Set(p.ranges);
      if (kind === 'Text') {
        const dateOk = r.has('Date') || r.has('DateTime');
        if (dateOk && !isDate(item)) err(path + '.' + k + ': "' + item + '" is not an ISO 8601 date');
        else if (dateOk && /^\d{4}-\d{2}-\d{2}T/.test(item) && !/(Z|[+-]\d{2}:\d{2})$/.test(item)) warn(path + '.' + k + ': time "' + item + '" has no timezone');
        else if (!dateOk && ![...r].some(x => ['Text', 'URL', 'Number', 'Integer', 'Float', 'Boolean', 'Time', 'CssSelectorType', 'XPathType', 'PronounceableText'].includes(x)) && ![...r].some(x => types.has(x) && ![...ancestors(x)].includes('Enumeration'))) warn(path + '.' + k + ': text given where ' + [...r].join('/') + ' is expected');
        else if (r.has('URL') && !r.has('Text') && !/^https?:\/\//.test(item)) err(path + '.' + k + ': "' + item + '" is not an absolute URL');
      } else if (kind === 'Thing') {
        if (!item['@type'] && !item['@id']) err(path + '.' + k + ': object without @type or @id');
        else if (item['@type']) { const it = arr(item['@type']).map(short); const ok = it.some(t => { const an = ancestors(t); return [...r].some(x => an.has(x)); }); if (!ok && r.size) warn(path + '.' + k + ': ' + it.join('/') + ' is not a listed range (' + [...r].slice(0, 5).join(', ') + ')'); }
      }
    }
    if (typeof v === 'object') visit(v, path + '.' + k);
  }
}
for (const [i, b] of blocks.entries()) {
  let data; try { data = JSON.parse(b[1]); } catch (e) { err('block ' + (i + 1) + ': invalid JSON (' + e.message + ')'); continue; }
  if (data['@context'] && !/schema\.org/.test(JSON.stringify(data['@context']))) err('block ' + (i + 1) + ': @context is not schema.org');
  visit(data['@graph'] || data, 'block' + (i + 1));
}
const primary = ['NewsArticle', 'Article', 'LiveBlogPosting', 'BlogPosting'].filter(t => seen.has(t));
if (expect) { if (!seen.has(expect)) err('expected a ' + expect + ' node, found: ' + [...seen].join(', ')); const others = primary.filter(t => t !== expect && t !== 'BlogPosting'); if (others.length) err('duplicate primary type next to ' + expect + ': ' + others.join(', ')); }
for (const t of ['Organization', 'WebSite']) { const n = [...html.matchAll(new RegExp('"@type":"' + t + '"', 'g'))].length; if (n > 1) err(t + ' appears ' + n + ' times'); }
console.log('\ntypes: ' + [...seen].join(', '));
console.log(errors + ' error(s), ' + warnings + ' warning(s). Vocabulary: schema.org 29.0.');
process.exit(errors ? 1 : 0);
