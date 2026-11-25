/* Regression tests for the browser-side security fixes (CodeQL js/xss-through-dom, js/incomplete-sanitization,
 * js/incomplete-multi-character-sanitization). No browser and no packages: the small helpers are cut out of the shipped
 * files and run against hostile input, and the files are checked for the unsafe constructs that were removed.
 *
 *   node tools/js-security-test.mjs
 */
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const read = (f) => readFileSync(join(root, f), 'utf8');
let pass = 0, fail = 0;
const ok = (c, m, d = '') => { if (c) { pass++; console.log('PASS ' + m); } else { fail++; console.log('FAIL ' + m + (d !== '' ? ' - ' + d : '')); } };

/** the source of `function name(...) { ... }` (balanced braces) from a file */
function cut(file, name) {
  const s = read(file), at = s.indexOf('function ' + name + '(');
  if (at < 0) throw new Error(file + ': function ' + name + ' not found');
  let i = s.indexOf('{', at), depth = 0;
  for (; i < s.length; i++) { if (s[i] === '{') depth++; else if (s[i] === '}' && --depth === 0) break; }
  return s.slice(at, i + 1);
}
const PAGE = 'https://news.example/admin/article-edit.php?id=3';
const make = (src, ...names) => new Function('location', src + '; return {' + names.join(',') + '};')({ href: PAGE, origin: 'https://news.example' });

// ------------------------------------------------------------------ addresses handed to img / script elements
for (const file of ['database/admin/admin.js', 'database/admin/featured-image.js', 'database/admin/pages.js']) {
  const { safeWebUrl } = make(cut(file, 'safeWebUrl'), 'safeWebUrl');
  const bad = ['javascript:alert(1)', 'JaVaScRiPt:alert(1)', ' \t\n javascript:alert(1)', 'java\tscript:alert(1)', 'data:text/html;base64,PHNjcmlwdD4=', 'vbscript:x', 'file:///etc/passwd', 'blob:https://x/1', '', null, undefined];
  ok(bad.every((v) => safeWebUrl(v) === ''), file + ': javascript:, data:, vbscript:, file: and blob: addresses are refused');
  ok(safeWebUrl('/assets/uploads/a%20b.jpg') === 'https://news.example/assets/uploads/a%20b.jpg', file + ': a site path keeps its existing percent-encoding', safeWebUrl('/assets/uploads/a%20b.jpg'));
  ok(safeWebUrl('https://cdn.example/p.jpg?x=1&y=2') === 'https://cdn.example/p.jpg?x=1&y=2', file + ': an https address is unchanged');
  ok(!/["'<>\s]/.test(safeWebUrl('/x.jpg" onerror="alert(1)')), file + ': quotes and spaces cannot leave the address', safeWebUrl('/x.jpg" onerror="alert(1)'));
  ok(!/[<>]/.test(safeWebUrl('/x.jpg?q=<script>alert(1)</script>')), file + ': angle brackets are encoded');
}

// ------------------------------------------------------------------ HTML comments (js/incomplete-multi-character-sanitization)
{
  const { scanComments } = make(cut('database/admin/editor.js', 'scanComments'), 'scanComments');
  const r = scanComments('a<!-- one -->b<!-- two -->c');
  ok(r.text === 'abc' && r.comments.join('|') === ' one | two ', 'comments are cut out and reported');
  ok(scanComments('x<!<!---->-->y').comments.length === 1, 'a comment opener inside another is scanned once, without looping');
  ok(scanComments('a<!-- never closed').text === 'a<!-- never closed', 'an unterminated comment stays in the text');
  ok(scanComments('').text === '' && scanComments(null).text === '', 'empty input');
}

// ------------------------------------------------------------------ regular-expression escaping (js/incomplete-sanitization)
{
  const src = read('tools/a11y/updates-ui.mjs'), line = src.split('\n').find((l) => l.startsWith('const reEscape'));
  ok(!!line, 'updates-ui.mjs has reEscape');
  const reEscape = new Function(line.replace('const reEscape =', 'return') + ';')();
  const v = '1.4.0\\d+(x)[a]^$|?*{2}';
  ok(new RegExp('^' + reEscape(v) + '$').test(v), 'every metacharacter, the backslash included, matches literally');
  ok(!new RegExp('^' + reEscape('1.4.0') + '$').test('1x4y0'), 'a dot does not match any character');
  ok(!/\.replace\(\/\\\.\/g/.test(src), 'updates-ui.mjs no longer escapes only the dot');
}

// ------------------------------------------------------------------ the unsafe constructs are gone
const editor = read('database/admin/editor.js');
ok(!/DOMParser\(\)\.parseFromString/.test(editor), 'editor.js parses no HTML string with DOMParser');
ok(!/\.replace\(\/<!--/.test(editor), 'editor.js has no comment-stripping replace');
ok(/DOMPurify\.sanitize\(/.test(editor) && /RETURN_DOM_FRAGMENT/.test(editor), 'editor.js cleans HTML with DOMPurify');
ok(!/toVisualHtml\(inert\(/.test(editor) && /function inert\(html\) \{ return clean\(/.test(editor) && /inert: inert/.test(editor), 'editor.js: inert (also window.RidhuEditor.inert) is DOMPurify-backed');
ok(!/innerHTML = (?:html|markup)\b/.test(editor.replace(/function el\([\s\S]*?\n  }\n/, '')), 'editor.js assigns no raw HTML to innerHTML');
ok(/DOMPurify\.sanitize\(/.test(read('database/admin/collab.js')) && !/innerHTML = contentHtml\(\)/.test(read('database/admin/collab.js')), 'collab.js parses the source through DOMPurify');
ok(/DOMPurify\.sanitize\(/.test(read('database/admin/article-kit.js')) && !/d\.innerHTML = html/.test(read('database/admin/article-kit.js')), 'article-kit.js parses the story through DOMPurify');
ok(/EMBED_SCRIPTS\.indexOf\(src\)/.test(read('assets/js/article.js')) && !/sc\.src = src/.test(read('assets/js/article.js')), 'article.js loads only its three platform scripts');
ok(/origin === location\.origin/.test(read('assets/js/main.js')) && /origin === location\.origin/.test(read('assets/js/auth.js')), 'main.js and auth.js follow same-origin addresses only');
const app = read('database/admin/appearance.js');
ok(/parseInt\(b\.limit, 10\)/.test(app) && /parseInt\(v, 10\)/.test(app), 'appearance.js writes the limit and story ids as whole numbers');

// the allow-list of embed scripts equals the one the server writes
{
  const js = read('assets/js/article.js').match(/EMBED_SCRIPTS = \[([^\]]+)\]/)[1].match(/'([^']+)'/g).map((x) => x.slice(1, -1)).sort();
  const php = [...read('src/ArticleKit/View.php').match(/<script async src="\(https:\/\/\(\?:([^)]+)\)\)"/)[1].split('|')].map((x) => 'https://' + x.replace(/\\\./g, '.')).sort();
  ok(JSON.stringify(js) === JSON.stringify(php), 'embed script allow-list matches ArticleKit\\View', JSON.stringify([js, php]));
}

// the vendored sanitiser is shipped and loaded before the editor
ok(/dompurify\/purify\.min\.js/.test(read('database/admin/includes/foot.php')), 'foot.php loads DOMPurify');
ok(read('assets/vendor/dompurify/VERSION').startsWith('dompurify 3.'), 'DOMPurify 3 is vendored');

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
