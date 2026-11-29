import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';

// Execute the actual shipped webpack IIFE, not a rewritten initializer. Core
// modules use the same compat proxy shape as 1.8.17 common/compat.ts.
async function boot(session) {
  const initializers = [], hooks = [], events = new Map();
  let mounts = 0, requests = 0, timers = 0;
  // Core's own classes are Babel-transpiled callable constructors in 1.8.17.
  function Component() {}
  Component.prototype.oninit = function (vnode) { this.attrs = vnode?.attrs || {}; };
  Component.prototype.oncreate = function () {};
  class Header extends Component { items() { return { add() {} }; } }
  class Index extends Component { navItems() { return { add() {} }; } }
  class Card extends Component { infoItems() { return { values: [], add(name, value) { this.values.push(value); } }; } }
  const extend = (target, method, callback) => {
    const original = target[method];
    target[method] = function (...args) { const value = original.apply(this, args); callback.call(this, value, ...args); return value; };
    hooks.push({ target, method });
  };
  const app = { routes: {}, session, initializers: { add: (name, fn) => initializers.push(fn) }, route: name => '/' + name,
    request: () => { requests++; throw new Error('Startup must not request'); } };
  const m = (tag, attrs, ...children) => ({ tag, attrs, children });
  m.mount = () => { mounts++; }; m.redraw = () => {};
  const modules = { app, extend: { extend }, 'components/Page': Component, 'components/Modal': Component,
    'components/HeaderSecondary': Header, 'components/IndexPage': Index, 'components/UserCard': Card,
    'components/LogInModal': Component, 'components/LinkButton': Component, 'components/Button': Component };
  const compat = new Proxy(modules, { get: (object, key) => object[String(key).replace(/^(common|forum|admin)\//, '')] });
  const context = { module: { exports: {} }, flarum: { core: { compat } }, m,
    window: { addEventListener: (name, fn) => events.set(name, fn) },
    document: { createElement: () => { throw new Error('No startup DOM root'); } },
    setTimeout: () => { timers++; }, clearTimeout() {}, setInterval: () => { timers++; }, clearInterval() {}, console };
  vm.runInNewContext(await fs.readFile('js/dist/forum.js', 'utf8'), context);
  assert.equal(initializers.length, 1);
  initializers[0]();
  return { app, Header, Index, Card, events, counts: () => ({ mounts, requests, timers }) };
}

for (const [name, session] of [['before core Session exists', undefined], ['guest', { user: null }], ['logged in without modal/forum APIs', { user: { id: () => '1' } }]]) {
  test(`production forum initializer is inert and render-safe: ${name}`, async () => {
    const fixture = await boot(session);
    assert.doesNotThrow(() => new fixture.Header().items());
    assert.doesNotThrow(() => new fixture.Index().navItems());
    const card = new fixture.Card(); card.attrs = { user: { id: () => '2' } };
    // UserCard rendering inserts a vnode, never starts the friends API; clicking
    // also degrades safely if an incompatible site has no modal manager.
    const items = card.infoItems();
    assert.equal(items.values.length, 1);
    assert.doesNotThrow(() => items.values[0].attrs.onclick());
    for (const fn of fixture.events.values()) assert.doesNotThrow(fn);
    assert.deepEqual(fixture.counts(), { mounts: 0, requests: 0, timers: 0 });
    assert.ok(fixture.app.routes.xnChat);
    const Page = fixture.app.routes.xnChat.component;
    const page = new Page(); assert.doesNotThrow(() => page.oninit({ attrs: {} }));
    assert.doesNotThrow(() => page.view());
  });
}

test('core 1.8.17 reference confirms initializer precedes session and UserCard uses infoItems', async () => {
  const root = 'reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/js/src';
  let application;
  try { application = await fs.readFile(`${root}/common/Application.tsx`, 'utf8'); }
  catch (error) { if (error.code === 'ENOENT') return; throw error; }
  const boot = application.slice(application.indexOf('public boot()'));
  assert.ok(boot.indexOf('initializer(this)') < boot.indexOf('this.session = new Session'));
  assert.match(await fs.readFile(`${root}/forum/components/UserCard.js`, 'utf8'), /this\.infoItems\(\)\.toArray\(\)/);
});
