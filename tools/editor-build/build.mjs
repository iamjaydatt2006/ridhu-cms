// Builds the editor's browser files from the pinned packages (package-lock.json):
//   assets/vendor/jodit/        Jodit's own English build (jodit.min.js, jodit.min.css) and its licence
//   assets/vendor/dompurify/    DOMPurify's own minified build (purify.min.js) and its licence: every HTML string the editor
//                               parses in the admin goes through it
//   assets/vendor/codemirror6/  CodeMirror 6 bundled with tools/editor-build/src/codemirror.js (ridhu-codemirror.min.js)
//                               and the licences of every package inside it
// Run: cd tools/editor-build && npm ci && npm run build. The output is deterministic: CI rebuilds it and fails when the
// committed files differ (so the shipped files always match the pinned versions).
import { build } from 'esbuild';
import { copyFileSync, mkdirSync, readFileSync, writeFileSync, existsSync, readdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = join(here, '..', '..');
const nm = join(here, 'node_modules');
const pkg = (n) => JSON.parse(readFileSync(join(nm, n, 'package.json'), 'utf8'));

// ---- Jodit (prebuilt by its authors: no rebuild needed)
const jo = join(root, 'assets', 'vendor', 'jodit');
mkdirSync(jo, { recursive: true });
copyFileSync(join(nm, 'jodit', 'es2021.en', 'jodit.fat.min.js'), join(jo, 'jodit.min.js'));
copyFileSync(join(nm, 'jodit', 'es2021.en', 'jodit.fat.min.css'), join(jo, 'jodit.min.css'));
copyFileSync(join(nm, 'jodit', 'LICENSE.txt'), join(jo, 'LICENSE.txt'));
writeFileSync(join(jo, 'VERSION'), 'jodit ' + pkg('jodit').version + '\n');

// ---- DOMPurify (prebuilt by its authors: no rebuild needed)
const dp = join(root, 'assets', 'vendor', 'dompurify');
mkdirSync(dp, { recursive: true });
copyFileSync(join(nm, 'dompurify', 'dist', 'purify.min.js'), join(dp, 'purify.min.js'));
copyFileSync(join(nm, 'dompurify', 'LICENSE'), join(dp, 'LICENSE'));
writeFileSync(join(dp, 'VERSION'), 'dompurify ' + pkg('dompurify').version + '\n');

// ---- CodeMirror 6
const cm = join(root, 'assets', 'vendor', 'codemirror6');
mkdirSync(cm, { recursive: true });
await build({
  entryPoints: [join(here, 'src', 'codemirror.js')],
  bundle: true, format: 'iife', minify: true, target: ['es2020'], legalComments: 'none',
  outfile: join(cm, 'ridhu-codemirror.min.js'), logLevel: 'warning'
});
// every package that ends up in the bundle, with its licence text
const parts = [];
const versions = [];
const seen = new Set();
for (const scope of ['@codemirror', '@lezer']) {
  for (const n of readdirSync(join(nm, scope)).sort()) {
    const name = scope + '/' + n;
    seen.add(name);
    const p = pkg(name);
    versions.push(name + ' ' + p.version);
    const lic = ['LICENSE', 'LICENSE.md', 'LICENSE.txt'].map((f) => join(nm, name, f)).find(existsSync);
    parts.push('---- ' + name + ' ' + p.version + ' (' + p.license + ')\n\n' + (lic ? readFileSync(lic, 'utf8').trim() : p.license));
  }
}
for (const name of ['codemirror', 'crelt', 'style-mod', 'w3c-keyname']) {
  if (!existsSync(join(nm, name)) || seen.has(name)) continue;
  const p = pkg(name);
  versions.push(name + ' ' + p.version);
  const lic = ['LICENSE', 'LICENSE.md', 'LICENSE.txt'].map((f) => join(nm, name, f)).find(existsSync);
  parts.push('---- ' + name + ' ' + p.version + ' (' + p.license + ')\n\n' + (lic ? readFileSync(lic, 'utf8').trim() : p.license));
}
writeFileSync(join(cm, 'LICENSE'), 'ridhu-codemirror.min.js bundles the following packages (all MIT licensed):\n\n' + parts.join('\n\n') + '\n');
writeFileSync(join(cm, 'VERSION'), versions.join('\n') + '\n');
console.log('built assets/vendor/jodit (' + pkg('jodit').version + '), assets/vendor/dompurify (' + pkg('dompurify').version + ') and assets/vendor/codemirror6 (' + versions.length + ' packages)');
