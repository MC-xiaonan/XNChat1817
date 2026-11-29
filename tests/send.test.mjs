import 'fake-indexeddb/auto';
import test from 'node:test';
import assert from 'node:assert/strict';
import { ChatService } from '../js/src/common/ChatService.js';
import { generateIdentity, decryptEnvelope } from '../js/src/common/crypto.js';

async function setup(request) {
  const service = new ChatService({ userId: '1', scope: crypto.randomUUID(), request });
  await service.store.open(); service.identity = await generateIdentity(); service.deviceId = crypto.randomUUID();
  service.limits = { maxMessageBytes: 65536 }; service.selectedId = '4';
  service.conversations = [{ id: '4', type: 'direct', members: [{ id: '1', displayName: 'Alice' }, { id: '2', displayName: 'Bob' }] }];
  return service;
}

test('send API carries no plaintext and server acceptance commits local sent status', async () => {
  const bob = await generateIdentity(), recipientId = crypto.randomUUID(); let sent;
  const service = await setup(async (method, path, body) => {
    if (path.endsWith('/devices')) return { devices: [{ id: recipientId, userId: '2', publicKey: bob.publicKey }] };
    if (path === '/messages') { sent = body; assert.equal((await service.store.getMessage(body.id)).status, 'sending'); return { accepted: true }; }
    throw new Error('unexpected ' + path);
  });
  await service.send('只有设备可以读到的文字');
  assert.equal(JSON.stringify(sent).includes('只有设备'), false);
  assert.equal((await service.store.getMessage(sent.id)).status, 'sent');
  const plain = await decryptEnvelope(bob, recipientId, { ...sent.envelopes[0], messageId: sent.id, conversationId: '4', senderId: '1', senderDeviceId: service.deviceId, senderPublicKey: service.identity.publicKey });
  assert.equal(plain.text, '只有设备可以读到的文字');
});

test('member without device prevents silent message loss', async () => {
  let posted = false;
  const service = await setup(async (method, path) => {
    if (path.endsWith('/devices')) return { devices: [] };
    posted = true;
  });
  await assert.rejects(service.send('hello'), /尚未启用聊天设备/);
  assert.equal(posted, false); assert.equal(service.busy, false);
});

test('network rejection leaves explicit failed local record, not a fake sent message', async () => {
  const bob = await generateIdentity();
  const service = await setup(async (method, path) => {
    if (path.endsWith('/devices')) return { devices: [{ id: crypto.randomUUID(), userId: '2', publicKey: bob.publicKey }] };
    throw new Error('queue full');
  });
  await assert.rejects(service.send('hello'), /queue full/);
  const messages = await service.store.messages('4');
  assert.equal(messages.length, 1); assert.equal(messages[0].status, 'failed');
});
