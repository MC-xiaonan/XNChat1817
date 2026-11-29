import fs from 'node:fs/promises';
import path from 'node:path';
import PhpParser from 'php-parser';
import less from 'less';
const parser = new PhpParser.Engine({ parser: { version: '8.1', suppressErrors: false } });
async function walk(dir) {
  const entries = await fs.readdir(dir, { withFileTypes: true });
  return (await Promise.all(entries.filter(e => !['node_modules', '.npm-cache', 'vendor', 'reference', 'tools'].includes(e.name)).map(async e => e.isDirectory() ? walk(path.join(dir, e.name)) : [path.join(dir, e.name)]))).flat();
}
let count = 0;
for (const file of await walk('.')) {
  if (file.endsWith('.php')) { parser.parseCode(await fs.readFile(file, 'utf8'), file); count++; }
}
const css = await less.render(await fs.readFile('less/forum.less', 'utf8'), { filename: 'less/forum.less', globalVars: { 'muted-color': '#718178', 'text-color': '#24362b', 'primary-color': '#08a652', 'body-bg': '#ffffff' } });
await fs.mkdir('build', { recursive: true });
await fs.writeFile('build/forum.css', css.css);
console.log(`Parsed ${count} PHP files (static grammar check only); compiled LESS (${css.css.length} CSS bytes).`);
