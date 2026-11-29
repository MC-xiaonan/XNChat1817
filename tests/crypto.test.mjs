import test from 'node:test';
import assert from 'node:assert/strict';
import { generateIdentity, encryptFor, decryptEnvelope, publicIdentity } from '../js/src/common/crypto.js';

test('P-256 ECDH / HKDF / AES-GCM interoperable envelope roundtrip', async () => {
  const alice = await generateIdentity(), bob = await generateIdentity();
  const context = { messageId: crypto.randomUUID(), conversationId: '12', senderId: '1', senderDeviceId: crypto.randomUUID() };
  const deviceId = crypto.randomUUID();
  const payload = { version: 1, text: '你好，群聊 👋\n<script>alert(1)</script>', createdAt: new Date().toISOString() };
  const encrypted = await encryptFor(alice, { id: deviceId, publicKey: bob.publicKey }, context, payload);
  const envelope = { ...context, ...encrypted, senderPublicKey: alice.publicKey };
  assert.deepEqual(await decryptEnvelope(bob, deviceId, envelope), payload);
  assert.equal(alice.privateKey.extractable, false);
  await assert.rejects(crypto.subtle.exportKey('jwk', alice.privateKey));
  assert.equal(typeof publicIdentity(bob.publicKey), 'string');
});

test('AAD binds sender, conversation, message id and recipient device', async () => {
  const alice = await generateIdentity(), bob = await generateIdentity();
  const deviceId = crypto.randomUUID();
  const context = { messageId: crypto.randomUUID(), conversationId: '4', senderId: '7', senderDeviceId: crypto.randomUUID() };
  const envelope = { ...context, ...await encryptFor(alice, { id: deviceId, publicKey: bob.publicKey }, context, { version: 1, text: 'secret' }), senderPublicKey: alice.publicKey };
  for (const patch of [{ conversationId: '5' }, { senderId: '8' }, { messageId: crypto.randomUUID() }, { senderDeviceId: crypto.randomUUID() }, { ciphertext: envelope.ciphertext.slice(4) }]) {
    await assert.rejects(decryptEnvelope(bob, deviceId, { ...envelope, ...patch }));
  }
  await assert.rejects(decryptEnvelope(bob, crypto.randomUUID(), envelope));
  const mallory = await generateIdentity();
  await assert.rejects(decryptEnvelope(mallory, deviceId, envelope));
});
