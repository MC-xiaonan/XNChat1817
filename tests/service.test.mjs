import 'fake-indexeddb/auto';
import test from 'node:test';
import assert from 'node:assert/strict';
import { LocalStore } from '../js/src/common/storage.js';
import { ChatService } from '../js/src/common/ChatService.js';
import { generateIdentity, encryptFor } from '../js/src/common/crypto.js';

async function setup(request) {
  const service = new ChatService({ userId: '2', scope: crypto.randomUUID(), request });
  await service.store.open(); service.identity = await generateIdentity(); service.deviceId = crypto.randomUUID();
  return service;
}

test('IndexedDB commits nonextractable identity, account-scoped records, import and clear', async () => {
  const store = new LocalStore(crypto.randomUUID()); await store.open();
  const identity = await generateIdentity(); await store.setMeta('identity', identity);
  assert.equal((await store.getMeta('identity')).privateKey.extractable, false);
  await store.importMessages([{ id: 'a', conversationId: '1', text: 'hi' }, { id: 'b', conversationId: '2', text: 'bye' }]);
  assert.equal((await store.messages('1')).length, 1);
  const other = new LocalStore(crypto.randomUUID()); await other.open();
  assert.equal((await other.allMessages()).length, 0);
  await store.clearMessages(); assert.equal((await store.allMessages()).length, 0);
});

test('receive persists before acknowledgement and duplicate delivery is idempotent', async () => {
  let envelope, ack = 0;
  const service = await setup(async (method, path, body) => {
    if (path.startsWith('/inbox')) return { messages: [envelope] };
    if (path === '/ack') { assert.ok(await service.store.getMessage(envelope.messageId)); assert.deepEqual(body.deliveryIds, ['55']); ack++; return { ok: true }; }
    if (path === '/conversations') return { conversations: [] };
    throw new Error('unexpected');
  });
  const alice = await generateIdentity();
  const context = { messageId: crypto.randomUUID(), conversationId: '3', senderId: '1', senderDeviceId: crypto.randomUUID() };
  envelope = { ...context, ...await encryptFor(alice, { id: service.deviceId, publicKey: service.identity.publicKey }, context, { version: 1, text: '你好' }), id: '55', senderPublicKey: alice.publicKey, createdAt: new Date().toISOString() };
  await service.receive(); await service.receive();
  assert.equal(ack, 2); assert.equal((await service.store.allMessages()).length, 1); assert.equal(service.unread['3'], 1);
});

test('local storage failure never acknowledges delivery', async () => {
  let envelope, ack = 0;
  const service = await setup(async (method, path) => {
    if (path.startsWith('/inbox')) return { messages: [envelope] };
    if (path === '/ack') ack++;
  });
  const alice = await generateIdentity();
  const context = { messageId: crypto.randomUUID(), conversationId: '3', senderId: '1', senderDeviceId: crypto.randomUUID() };
  envelope = { ...context, ...await encryptFor(alice, { id: service.deviceId, publicKey: service.identity.publicKey }, context, { version: 1, text: 'no disk' }), id: '5', senderPublicKey: alice.publicKey };
  service.store.putMessage = async () => { throw new Error('QuotaExceededError'); };
  await assert.rejects(service.receive(), /QuotaExceededError/); assert.equal(ack, 0);
});

test('device key replacement and malformed imports are blocked', async () => {
  const service = await setup(async () => {});
  const a = await generateIdentity(), b = await generateIdentity();
  await service.pinKey('device-a', a.publicKey);
  await assert.rejects(service.pinKey('device-a', b.publicKey), /密钥变化/);
  await assert.rejects(service.importHistory({ size: 5, text: async () => JSON.stringify({ format: 'xn-chat-history', version: 1, userId: 'other', messages: [] }) }), /当前账号/);
});
