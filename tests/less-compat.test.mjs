import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import less from 'less';
test('CSS min/max remain escaped for older PHP LESS compiler instead of mixed-unit evaluation',async()=>{
 const source=await fs.readFile('less/forum.less','utf8');
 assert.ok(source.includes('~"min(76%, 560px)"'));
 for(const line of source.split('\n')) assert.equal(/(?<![\w-])(?:min|max|clamp)\(/.test(line.replace(/~"[^"\n]*"/g,'')),false,'Unescaped CSS math: '+line);
 const result=await less.render(source,{filename:'less/forum.less',globalVars:{'muted-color':'#718178','text-color':'#24362b','primary-color':'#08a652','body-bg':'#ffffff'}});
 assert.ok(result.css.includes('min(76%, 560px)'));assert.equal(result.css.includes('~"min('),false);
});
