import { createHash } from 'node:crypto';
import { mkdir, readFile, writeFile } from 'node:fs/promises';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const pkg = JSON.parse(await readFile(join(here, 'package.json'), 'utf8'));
const [adminRaw, pluralRaw, loaderRaw, css] = await Promise.all([
  readFile(join(here, 'src/aiwc-admin.js'), 'utf8'),
  readFile(join(here, 'src/plural.js'), 'utf8'),
  readFile(join(here, 'src/loader.js'), 'utf8'),
  readFile(join(here, 'src/aiwc-admin.css'), 'utf8')
]);
const i18n = {};
for (const lang of ['ru', 'en', 'uk']) i18n[lang] = JSON.parse(await readFile(join(here, `src/i18n/${lang}.json`), 'utf8'));

const stripExports = (source) => source.replace(/^export\s+/gm, '');
const adminBody = stripExports(adminRaw.replace(/^import .*plural\.js';\s*$/m, ''));
const pluralBody = stripExports(pluralRaw);
const adminBundle = `(function(){'use strict';\nconst AIWC_I18N=${JSON.stringify(i18n)};\n${pluralBody}\n${adminBody}\nwindow.AIWorkerChatAdmin={mount:function(el,config){return AIWC.mount(el,config,AIWC_I18N)},version:${JSON.stringify(pkg.version)}};\n})();\n`;
const loaderBody = stripExports(loaderRaw);
const loaderBundle = `(function(){'use strict';\n${loaderBody}\nif(typeof window!=='undefined'&&window.document)bootLoader(window);\n})();\n`;
const files = {
  'aiwc-admin.js': adminBundle,
  'aiwc-admin.css': css,
  'aiwc-loader.js': loaderBundle
};
const dist = here;
await mkdir(dist, { recursive: true });
const hashes = {};
for (const [name, data] of Object.entries(files)) {
  const path = join(dist, name);
  await writeFile(path, data);
  hashes[name] = createHash('sha256').update(data).digest('hex');
}
await writeFile(join(dist, 'manifest.json'), JSON.stringify({ version: pkg.version, files: hashes }, null, 2) + '\n');
process.stdout.write(`Built ${Object.keys(files).length} files for ${pkg.name}@${pkg.version}.\n`);
