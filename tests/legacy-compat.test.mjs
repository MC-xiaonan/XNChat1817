import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import vm from 'node:vm';

async function files(dir) {
  return (await Promise.all((await fs.readdir(dir, { withFileTypes: true })).map(e => e.isDirectory() ? files(path.join(dir, e.name)) : path.join(dir, e.name)))).flat();
}

test('legacy source uses static login modal and legacy permission registration, not 2.x extenders', async () => {
  const source = (await Promise.all((await files('js/src')).filter(p => p.endsWith('.js')).map(p => fs.readFile(p, 'utf8')))).join('\n');
  assert.equal(source.includes("import('flarum/forum/components/LogInModal')"), false);
  assert.equal(source.includes("from 'flarum/common/extenders'"), false);
  assert.match(await fs.readFile('js/src/admin/index.js', 'utf8'), /extensionData\.for\('mc-xiaonan-xnchat1817'\)\.registerPermission/);
});

test('all imported Flarum modules exist in exact 1.8.17 compat exports when source references available', async t => {
  const dir = 'reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/js/src';
  try { await fs.access(dir); } catch (_) { t.skip('Reference source not distributed in production package'); return; }
  const compat = (await Promise.all(['common/compat.ts', 'forum/compat.js', 'admin/compat.js'].map(async p => {
    try { return await fs.readFile(path.join(dir, p), 'utf8'); } catch (_) { return await fs.readFile(path.join(dir, p.replace('.js', '.ts')), 'utf8'); }
  }))).join('\n');
  for (const file of await files('js/src')) {
    if (!file.endsWith('.js')) continue;
    const content = await fs.readFile(file, 'utf8');
    for (const match of content.matchAll(/from ['"]flarum\/([^'"]+)['"]/g)) {
      // Core proxifyCompat strips the common/forum/admin prefix at lookup time.
      const key = match[1].replace(/^(common|forum|admin)\//, '');
      if (key === 'app') {
        const frontend = match[1].split('/')[0];
        assert.match(await fs.readFile(path.join(dir, frontend, 'index.ts'), 'utf8'), /compatObj\.app = app/);
      } else assert.ok(compat.includes(`'${key}'`) || compat.includes(`"${key}"`) || new RegExp(`\\b${key}:`).test(compat), `${match[1]} must be exported by 1.8.17 compat`);
    }
  }
});

test('admin distributed bundle executes initializer with legacy extensionData API', async t => {
  let source;
  try { source = await fs.readFile('js/dist/admin.js', 'utf8'); } catch (_) { t.skip('Run npm run build before bundle smoke test'); return; }
  assert.equal(source.includes('flarum.reg.'), false);
  const initializers = [], permissions = [];
  const app = { initializers: { add: (name, callback) => initializers.push(callback) }, extensionData: { for: name => ({ registerPermission: (permission, section) => permissions.push({ name, permission, section }) }) } };
  const context = { module: { exports: {} }, flarum: { core: { compat: { 'admin/app': app } } } };
  vm.runInNewContext(source, context); initializers.forEach(fn => fn());
  assert.equal(permissions[0].name, 'mc-xiaonan-xnchat1817'); assert.equal(permissions[0].permission.permission, 'xnChat.use');
});
