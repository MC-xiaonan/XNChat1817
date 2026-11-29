import test from 'node:test';
import assert from 'node:assert/strict';
import { CallService } from '../js/src/common/CallService.js';
function setup(request = async () => ({}), options = {}) {
  const tracks = [{ kind: 'audio', enabled: true, stopped: false, stop() { this.stopped = true; } }, { kind: 'video', enabled: true, stopped: false, stop() { this.stopped = true; } }];
  const stream = { getTracks: () => tracks, getAudioTracks: () => tracks.filter(t => t.kind === 'audio'), getVideoTracks: () => tracks.filter(t => t.kind === 'video') };
  const chat = { userId: '1', deviceId: crypto.randomUUID(), store: { name: 'test' }, init: async () => {} };
  const locks = { request: async (name, opts, callback) => callback({ name }) };
  const service = new CallService({ chat, request, locks, mediaDevices: { getUserMedia: async () => stream }, ...options });
  return { service, tracks, stream };
}
const ringing = { id: 'call1', callerId: '1', calleeId: '2', callerDeviceId: 'a', calleeDeviceId: null, mode: 'video', state: 'ringing', conversationId: '4' };

test('TURN entries and credentials never enter peer configuration', () => {
  const { service } = setup(undefined, { iceServers: [{ urls: 'turn:evil.test', username: 'secret' }, { urls: ['stun:a.test', 'turn:b.test'] }, { urls: 'stun:ok.test', credential: 'not-forwarded' }] });
  assert.deepEqual(service.iceServers, [{ urls: 'stun:ok.test' }]);
});

test('outgoing call uses API signaling only; mute camera and hangup release hardware', async () => {
  const requests = [];
  const { service, tracks } = setup(async (method, path, body) => {
    requests.push({ method, path, body });
    return { call: path === '/calls' ? ringing : { ...ringing, state: 'ended' } };
  });
  await service.start('4', 'video'); clearTimeout(service.timer);
  assert.equal(service.phase, 'outgoing'); assert.equal(requests[0].body.mode, 'video');
  service.toggleMute(); service.toggleCamera(); assert.ok(tracks.every(t => !t.enabled));
  await service.hangup(); assert.ok(tracks.every(t => t.stopped)); assert.equal(service.localStream, null); assert.equal(service.releaseLock, null);
  service.dismiss(); assert.equal(service.phase, 'idle'); service.stop();
});

test('incoming detection never prompts microphone; accept requests permission and binds device', async () => {
  let captures = 0;
  const incoming = { ...ringing, callerId: '2', calleeId: '1' };
  const { service, stream } = setup(async (method, path) => path.startsWith('/calls?') ? { calls: [incoming] } : { call: { ...incoming, state: 'accepted', calleeDeviceId: service.chat.deviceId } });
  service.mediaDevices = { getUserMedia: async () => { captures++; return stream; } };
  service.rtcFactory = () => ({ addTrack() {}, close() {} });
  service.enabled = true; await service.poll(); assert.equal(service.phase, 'incoming'); assert.equal(captures, 0);
  await service.accept(); assert.equal(captures, 1); assert.equal(service.phase, 'connecting'); service.stop();
});

test('permission refusal creates no call and releases tab lock', async () => {
  let requests = 0;
  const { service } = setup(async () => { requests++; });
  service.mediaDevices = { getUserMedia: async () => { throw new Error('Permission denied'); } };
  await assert.rejects(service.start('4', 'audio'), /Permission denied/); clearTimeout(service.timer);
  assert.equal(requests, 0); assert.equal(service.phase, 'ended'); assert.equal(service.releaseLock, null); service.stop();
});

test('another tab lock blocks capture; stale capture after cancellation stops tracks', async () => {
  const blocked = setup(undefined, { locks: { request: async (name, opts, callback) => callback(null) } });
  await assert.rejects(blocked.service.start('4', 'audio'), /另一个标签页/); blocked.service.stop();
  const { service, stream, tracks } = setup();
  let resolve;
  service.mediaDevices = { getUserMedia: () => new Promise(r => { resolve = r; }) };
  const capture = service.capture('audio', service.generation);
  service.finish('cancelled'); resolve(stream);
  await assert.rejects(capture, /已取消/); assert.ok(tracks.every(t => t.stopped)); service.stop();
});
