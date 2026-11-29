import 'fake-indexeddb/auto';
import test from 'node:test';
import assert from 'node:assert/strict';
import { encryptImage, decryptImage, validateImage, prepareImage } from '../js/src/common/images.js';
import { generateIdentity, encryptFor, decryptEnvelope } from '../js/src/common/crypto.js';
import { ChatService } from '../js/src/common/ChatService.js';
const png = () => new Blob([new Uint8Array([137,80,78,71,13,10,26,10,0,0,0,0])], { type: 'image/png' });

test('image ciphertext authenticates variant/id/conversation and rejects non-raster content', async () => {
  const encrypted = await encryptImage(png(), '3', 'preview', { width: 1, height: 1 });
  assert.equal((await decryptImage({ ...encrypted.upload }, encrypted.descriptor, '3', 'preview')).size, png().size);
  await assert.rejects(decryptImage(encrypted.upload, encrypted.descriptor, '4', 'preview'));
  await assert.rejects(decryptImage({ ...encrypted.upload, variant: 'original' }, encrypted.descriptor, '3', 'original'));
  const invalid = await encryptImage(new Blob(['<svg/>'], { type: 'image/png' }), '3', 'preview', { width: 1, height: 1 });
  await assert.rejects(decryptImage(invalid.upload, invalid.descriptor, '3', 'preview'), /仅支持真实/);
  assert.throws(() => validateImage({ preview: encrypted.descriptor, sendOriginal: false, original: encrypted.descriptor }), /未选择原图/);
});

test('image descriptor and key are inside encrypted per-device message', async () => {
  const alice = await generateIdentity(), bob = await generateIdentity();
  const asset = await encryptImage(png(), '1', 'preview', { width: 1, height: 1 });
  const payload = { version: 1, type: 'image', text: '', image: { sendOriginal: false, preview: asset.descriptor, original: null } };
  const context = { messageId: crypto.randomUUID(), conversationId: '1', senderId: '1', senderDeviceId: crypto.randomUUID() };
  const recipient = crypto.randomUUID();
  const env = await encryptFor(alice, { id: recipient, publicKey: bob.publicKey }, context, payload);
  assert.equal(JSON.stringify(env).includes(asset.descriptor.key), false);
  assert.deepEqual(await decryptEnvelope(bob, recipient, { ...context, ...env, senderPublicKey: alice.publicKey }), payload);
});

async function makeService(request) {
  const service = new ChatService({ userId: '1', scope: crypto.randomUUID(), request });
  await service.store.open(); service.identity = await generateIdentity(); service.deviceId = crypto.randomUUID();
  service.limits = { maxMessageBytes: 65536 }; service.selectedId = '4';
  service.conversations = [{ id: '4', type: 'direct', members: [{ id: '1', displayName: 'Alice' }, { id: '2', displayName: 'Bob' }] }];
  return service;
}

test('unchecked original uploads preview only; checked adds exact original; receiver never auto-fetches original', async () => {
  const originalBitmap = globalThis.createImageBitmap, originalDocument = globalThis.document;
  globalThis.createImageBitmap = async () => ({ width: 10, height: 10, close() {} });
  globalThis.document = { createElement: () => ({ getContext: () => ({ drawImage() {} }), toBlob: callback => callback(png()) }) };
  try {
    const bob = await generateIdentity();
    for (const sendOriginal of [false, true]) {
      const uploads = []; let posted;
      const service = await makeService(async (method, path, body) => {
        if (path.endsWith('/devices')) return { devices: [{ id: crypto.randomUUID(), userId: '2', publicKey: bob.publicKey }] };
        if (path === '/attachments') { uploads.push(body); return {}; }
        if (path === '/messages') { posted = body; return { accepted: true }; }
        throw new Error('unexpected request ' + path);
      });
      await service.sendImage(png(), { sendOriginal });
      assert.deepEqual(uploads.map(a => a.variant), sendOriginal ? ['preview', 'original'] : ['preview']);
      assert.equal(posted.sendOriginal, sendOriginal); assert.equal(posted.attachmentIds.length, sendOriginal ? 2 : 1);
      assert.equal(uploads.some(a => 'key' in a), false);
      const message = (await service.store.messages('4'))[0];
      assert.equal(!!message.image.original, sendOriginal);
    }
  } finally { globalThis.createImageBitmap = originalBitmap; globalThis.document = originalDocument; }
});

test('preview is saved before attachment ACK; original download requires explicit loadOriginal', async () => {
  const preview = await encryptImage(png(), '4', 'preview', { width: 1, height: 1 });
  const original = await encryptImage(png(), '4', 'original', { width: 1, height: 1 });
  const requests = [];
  const service = await makeService(async (method, path) => {
    requests.push([method, path]);
    const asset = path.includes(preview.descriptor.id) ? preview : original;
    if (method === 'GET') return { attachment: asset.upload };
    assert.ok(await service.store.getImage(asset.descriptor.id));
    return { ok: true };
  });
  const id = crypto.randomUUID();
  await service.store.putMessage({ id, conversationId: '4', senderId: '2', type: 'image', text: '', image: { sendOriginal: true, preview: preview.descriptor, original: original.descriptor } });
  const putImage = service.store.putImage.bind(service.store);
  service.store.putImage = async () => { throw new Error('QuotaExceededError'); };
  await assert.rejects(service.ensurePreview(id), /QuotaExceededError/);
  assert.equal(requests.some(([method]) => method === 'POST'), false);
  service.store.putImage = putImage;
  service.messages = [await service.store.getMessage(id)];
  await service.ensurePreview(id);
  assert.equal(requests.some(([, path]) => path.includes(original.descriptor.id)), false);
  assert.match(service.messages[0].previewUrl, /^blob:/);
  await service.loadOriginal(id);
  assert.ok(await service.store.getImage(original.descriptor.id));
  const getCount = requests.filter(([method]) => method === 'GET').length;
  await service.loadOriginal(id); assert.equal(requests.filter(([method]) => method === 'GET').length, getCount);
  for (const url of service.imageUrls.values()) URL.revokeObjectURL(url);
});

test('invalid image file and nonboolean original flag are rejected', async () => {
  await assert.rejects(prepareImage(new Blob(['svg'], { type: 'image/svg+xml' })), /JPEG/);
  const service = await makeService(async () => { throw new Error('no network expected'); });
  await assert.rejects(service.sendImage(png(), { sendOriginal: 'false' }), /布尔值/);
});
