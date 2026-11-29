import test from 'node:test';
import assert from 'node:assert/strict';
import { GroupCallService } from '../js/src/common/GroupCallService.js';
import { CallManager } from '../js/src/common/CallManager.js';
class Peer {
  constructor(config) { this.config = config; this.iceGatheringState = 'complete'; this.connectionState = 'new'; }
  addTrack() {} close() { this.closed = true; }
  async createOffer() { return { type: 'offer', sdp: 'offer' }; }
  async createAnswer() { return { type: 'answer', sdp: 'answer' }; }
  async setLocalDescription(d) { this.localDescription = d; }
  async setRemoteDescription(d) { this.remoteDescription = d; }
  async addIceCandidate() {}
}
function options(request, userId = '1') {
  const track = { stop() { this.stopped = true; }, enabled: true };
  return { chat: { userId, deviceId: 'd' + userId, store: { name: 'group-tests' }, init: async () => {} }, request, rtcFactory: c => new Peer(c), locks: { request: async (name, opts, callback) => callback({ name }) }, mediaDevices: { getUserMedia: async () => ({ getTracks: () => [track], getAudioTracks: () => [track], getVideoTracks: () => [] }) } };
}
function group(ids = ['1', '2', '3']) {
  return { id: 'g1', conversationId: '5', type: 'group', state: 'active', mode: 'audio', creatorId: '1', participants: ids.map(userId => ({ userId, deviceId: 'd' + userId, state: 'joined' })) };
}

test('three-member mesh opens two direct peer connections and offers by numeric user order', async () => {
  const requests = []; const call = group();
  const service = new GroupCallService(options(async (method, path, body) => {
    requests.push({ method, path, body });
    if (path.startsWith('/group-calls?')) return { calls: [call] };
    if (method === 'GET') return { signals: [] };
    return { id: '9' };
  }));
  service.enabled = true; service.call = call; service.phase = 'connecting'; service.localStream = await service.mediaDevices.getUserMedia();
  await service.poll();
  assert.equal(service.peerMap.size, 2); assert.deepEqual(requests.filter(r => r.body?.kind === 'offer').map(r => r.body.toUserId).sort(), ['2', '3']);
  for (const peer of service.peerMap.values()) assert.equal(peer.pc.config.iceServers.some(s => String(s.urls).includes('turn:')), false);
  service.stop();
});

test('one pair failure does not close healthy peer; departing member is closed', async () => {
  let call = group();
  const service = new GroupCallService(options(async (method, path) => path.startsWith('/group-calls?') ? { calls: [call] } : method === 'GET' ? { signals: [] } : { id: '3' }));
  service.enabled = true; service.call = call; service.phase = 'connecting'; service.localStream = await service.mediaDevices.getUserMedia();
  await service.poll();
  const bad = service.peerMap.get('2'), good = service.peerMap.get('3');
  good.pc.connectionState = 'connected'; good.pc.onconnectionstatechange();
  bad.pc.connectionState = 'failed'; bad.pc.onconnectionstatechange();
  assert.equal(service.phase, 'connected'); assert.equal(good.pc.closed, undefined); assert.equal(bad.state, 'failed');
  call = group(['1', '3']); await service.poll(); assert.equal(service.peerMap.has('2'), false); assert.equal(service.peerMap.size, 1);
  service.stop(); assert.equal(good.pc.closed, true);
});

test('invite limits reject before microphone access and group invite does not auto-capture', async () => {
  let captures = 0; const call = group(); call.participants[0].state = 'invited'; call.participants[0].deviceId = null;
  const service = new GroupCallService(options(async () => ({ calls: [call] })));
  service.mediaDevices = { getUserMedia: async () => { captures++; } };
  await assert.rejects(service.startGroup('5', 'video', ['2', '3', '4', '5']), /最多/);
  service.enabled = true; await service.poll(); assert.equal(service.phase, 'incoming'); assert.equal(captures, 0); service.stop();
});

test('group start uses invitee API and leaving only sends own leave action', async () => {
  const requests = [];
  const service = new GroupCallService(options(async (method, path, body) => { requests.push(body); return { call: group() }; }));
  await service.startGroup('5', 'audio', ['2', '3']); clearTimeout(service.timer);
  assert.deepEqual(requests[0].inviteeIds, ['2', '3']); await service.hangup(); assert.equal(requests.at(-1).action, 'leave'); assert.equal(service.localStream, null); service.stop();
});

test('call manager blocks overlapping direct/group calls and dismisses old summary', async () => {
  const manager = new CallManager(options(async () => ({})));
  manager.direct.phase = 'connected'; manager.active = manager.direct;
  await assert.rejects(manager.startGroup('5', 'audio', ['2']), /结束当前/);
  manager.direct.phase = 'ended'; manager.direct.call = { id: 'old', state: 'ended' };
  await manager.begin(manager.group, async () => { manager.group.phase = 'preparing'; });
  assert.equal(manager.direct.phase, 'idle'); assert.equal(manager.active, manager.group); manager.stop();
});
