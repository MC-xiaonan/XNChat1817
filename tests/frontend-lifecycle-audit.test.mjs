import 'fake-indexeddb/auto';
import test from 'node:test';
import assert from 'node:assert/strict';
import { ChatService } from '../js/src/common/ChatService.js';
import { CallService } from '../js/src/common/CallService.js';

test('stop during chat bootstrap never registers device or restarts polling', async () => {
  let release;
  const waiting = new Promise(resolve => { release = resolve; });
  const requests = [];
  const chat = new ChatService({ userId: '1', scope: crypto.randomUUID(), request: async (method, path) => {
    requests.push(path);
    if (path === '/bootstrap') return waiting;
    throw new Error('stale initialization must not perform more requests');
  } });
  // Deterministically pause after entering bootstrap, before stop.
  chat.store.open = async () => {};
  const init = chat.init();
  await Promise.resolve(); await Promise.resolve();
  chat.stop(); release({ limits: {} });
  await assert.rejects(init, /取消/);
  assert.deepEqual(requests, ['/bootstrap']);
  assert.equal(chat.ready, false);
  assert.equal(chat.timer, undefined);
});

test('stop while call enable awaits chat does not resurrect call polling', async () => {
  let release;
  const chat = { init: () => new Promise(resolve => { release = resolve; }) };
  const calls = new CallService({ chat, request: async () => { throw new Error('no request expected'); } });
  const enabling = calls.enable();
  calls.stop(); release(); await enabling;
  assert.equal(calls.enabled, false);
  assert.equal(calls.timer, undefined);
});

test('stop while inbox request is pending cannot rearm timer', async () => {
  let callback, release;
  const savedSetTimeout = globalThis.setTimeout, savedClearTimeout = globalThis.clearTimeout;
  globalThis.setTimeout = fn => { callback = fn; return 1; };
  globalThis.clearTimeout = () => {};
  try {
    const chat = new ChatService({ userId: '1', scope: 'stop-race', request: async () => ({}) });
    chat.receive = () => new Promise(resolve => { release = resolve; });
    chat.schedule(0);
    const running = callback(); callback = null;
    chat.stop(); release(); await running;
    assert.equal(callback, null);
  } finally { globalThis.setTimeout = savedSetTimeout; globalThis.clearTimeout = savedClearTimeout; }
});
