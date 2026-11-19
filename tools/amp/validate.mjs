// Validates AMP documents with the official validator (amphtml-validator, rules fetched from cdn.ampproject.org).
//   node validate.mjs <url> [<url> ...] [--json]
// Exit code: 0 all valid, 1 at least one error, 3 validator could not be loaded (reported as NOT TESTED).
import amphtmlValidator from 'amphtml-validator';
import net from 'node:net';
import { existsSync, statSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
// Some networks have broken IPv6; Node's "try both" mode then times out. Plain IPv4/IPv6 fallback works.
if (net.setDefaultAutoSelectFamily) net.setDefaultAutoSelectFamily(false);

const args = process.argv.slice(2);
const json = args.includes('--json');
const urls = args.filter(a => !a.startsWith('--'));
const stdin = args.includes('--stdin');
if (!urls.length && !stdin) { console.error('usage: node validate.mjs <url> [...] [--json]'); process.exit(2); }

let validator;
// The validator rules are a 3 MB script. Keep a copy next to this file (refreshed weekly) so a CDN hiccup does not stop a publish.
const local = fileURLToPath(new URL('./validator_wasm.js', import.meta.url));
try {
  if (!existsSync(local) || Date.now() - statSync(local).mtimeMs > 7 * 864e5) {
    try { execFileSync('curl', ['-fsSL', '--max-time', '60', '-o', local + '.tmp', 'https://cdn.ampproject.org/v0/validator_wasm.js']); execFileSync('mv', [local + '.tmp', local]); } catch {}
  }
} catch {}
try { validator = await amphtmlValidator.getInstance(existsSync(local) ? local : undefined); }
catch (e) { const out = urls.map(u => ({ url: u, status: 'NOT_TESTED', reason: 'validator could not be loaded: ' + e.message })); console.log(json ? JSON.stringify(out) : out.map(o => 'NOT TESTED ' + o.url + ' (' + o.reason + ')').join('\n')); process.exit(3); }

let bad = 0; const out = [];
let stdinHtml = '';
if (stdin) { for await (const c of process.stdin) stdinHtml += c; }
for (const url of stdin ? ['(stdin)'] : urls) {
  let html;
  if (stdin) { html = stdinHtml; } else
  try { const r = await fetch(url, { headers: { Accept: 'text/html', 'User-Agent': 'RidhuAmpValidate/1.0' } }); if (!r.ok) throw new Error('HTTP ' + r.status); html = await r.text(); }
  catch (e) { out.push({ url, status: 'NOT_TESTED', reason: e.message }); continue; }
  const r = validator.validateString(html);
  const errors = r.errors.filter(e => e.severity === 'ERROR').map(e => ({ line: e.line, col: e.col, message: e.message, code: e.code, specUrl: e.specUrl || '' }));
  const warnings = r.errors.filter(e => e.severity !== 'ERROR').map(e => ({ line: e.line, message: e.message }));
  if (errors.length) bad++;
  out.push({ url, status: r.status, errors, warnings, validator: 'amphtml-validator ' + (await import('amphtml-validator/package.json', { with: { type: 'json' } }).then(m => m.default.version).catch(() => '')) });
}
if (json) console.log(JSON.stringify(out));
else for (const o of out) {
  console.log((o.status === 'PASS' ? 'PASS ' : o.status === 'NOT_TESTED' ? 'NOT TESTED ' : 'FAIL ') + o.url + (o.reason ? ' (' + o.reason + ')' : ''));
  for (const e of o.errors || []) console.log('  line ' + e.line + ':' + e.col + ' ' + e.message + (e.specUrl ? ' ' + e.specUrl : ''));
  for (const w of o.warnings || []) console.log('  warning line ' + w.line + ' ' + w.message);
}
process.exit(out.some(o => o.status === 'NOT_TESTED') && !bad ? 3 : bad ? 1 : 0);
