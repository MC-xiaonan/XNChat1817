import test from 'node:test';
import assert from 'node:assert/strict';
import QRCode from 'qrcode';
import { FriendService, parseFriendCode } from '../js/src/common/FriendService.js';

test('web friend service searches by user name and submits explicit friend actions', async () => {
  const requests = [];
  const friend = { id: '2', displayName: '朋友' };
  const service = new FriendService({ request: async (method, path, body) => {
    requests.push({ method, path, body });
    if (path === '/friends') return { friends: [friend] };
    if (path === '/friend-requests') return { incoming: [], outgoing: [] };
    if (path.startsWith('/users?q=')) return { users: [friend] };
    return { status: 'pending' };
  } });
  await service.init(); assert.equal(service.ready, true);
  assert.deepEqual(await service.search(' 朋友 '), [friend]);
  await service.request('2'); assert.deepEqual(requests.find(r => r.method === 'POST').body, { userId: '2' });
  await service.act('request-id', 'accept'); assert.equal(requests.some(r => r.path.endsWith('/action') && r.body.action === 'accept'), true);
  await service.remove('2'); assert.equal(requests.at(-3).method, 'DELETE');
  assert.equal(requests.some(r => r.path.includes('/resolve')), false);
  await assert.rejects(service.act('id', 'autoaccept'), /无效/);
});

test('QR parser binds forum identity and never accepts executable URLs or login tokens', () => {
  const payload = JSON.stringify({ type: 'xn-chat/friend', version: 1, server: 'https://forum.example/api', token: 'a'.repeat(43) });
  assert.equal(parseFriendCode(payload, 'https://forum.example/api/').token.length, 43);
  assert.throws(() => parseFriendCode(payload, 'https://different.example/api'), /其他论坛/);
  assert.throws(() => parseFriendCode(JSON.stringify({ type: 'xn-chat/friend', version: 1, server: 'javascript:alert(1)', token: 'a'.repeat(43) })), /站点/);
  assert.throws(() => parseFriendCode(JSON.stringify({ type: 'login', version: 1, server: 'https://forum.example/api', token: 'a'.repeat(43) })), /不是受支持/);
});

test('QR is encoded locally as an actual matrix with raster output', async () => {
  const payload = JSON.stringify({ type: 'xn-chat/friend', version: 1, server: 'https://forum.example/api', token: 'a'.repeat(43) });
  const qr = QRCode.create(payload, { errorCorrectionLevel: 'M' });
  assert.ok(qr.modules.size >= 21); assert.equal(qr.modules.data.length, qr.modules.size ** 2);
  const image = await QRCode.toDataURL(payload, { width: 320, margin: 4 });
  assert.match(image, /^data:image\/png;base64,/);
});

test('failed requests clear busy state and preserve a user-facing error', async () => {
  const service = new FriendService({ request: async () => { throw new Error('forbidden'); } });
  await assert.rejects(service.request('2'), /forbidden/); assert.equal(service.busy, false); assert.equal(service.error, 'forbidden');
  service.clearError(); assert.equal(service.error, '');
});
