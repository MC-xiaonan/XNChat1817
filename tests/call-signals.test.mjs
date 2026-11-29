import test from 'node:test';
import assert from 'node:assert/strict';
import { CallService } from '../js/src/common/CallService.js';

class Peer {
  constructor() { this.iceGatheringState = 'complete'; this.tracks = []; this.candidates = []; }
  addTrack(track) { this.tracks.push(track); }
  async createOffer() { return { type: 'offer', sdp: 'offer-sdp-with-host-candidate' }; }
  async createAnswer() { return { type: 'answer', sdp: 'answer-sdp' }; }
  async setLocalDescription(d) { this.localDescription = d; }
  async setRemoteDescription(d) { this.remoteDescription = d; }
  async addIceCandidate(candidate) { this.candidates.push(candidate); }
  close() { this.closed = true; }
}

test('caller publishes offer, applies answer and batches late ICE without relay configuration', async () => {
  let service, config; const writes = [];
  const call = { id: 'c', state: 'accepted', callerId: '1', calleeId: '2', callerDeviceId: 'd1', calleeDeviceId: 'd2' };
  service = new CallService({
    chat: { userId: '1', deviceId: 'd1' },
    rtcFactory: c => { config = c; return new Peer(); },
    request: async (method, path, body) => {
      if (path.startsWith('/calls?')) return { calls: [call] };
      if (method === 'POST') { writes.push(body); return { id: '8' }; }
      return { signals: [{ id: '9', kind: 'answer', payload: { type: 'answer', sdp: 'answer-sdp' } }] };
    }
  });
  service.enabled = true; service.call = call; service.phase = 'outgoing';
  service.localStream = { getTracks: () => [] };
  await service.poll();
  assert.equal(writes.find(w => w.kind === 'offer').payload.sdp, 'offer-sdp-with-host-candidate');
  assert.equal(service.pc.remoteDescription.type, 'answer');
  service.pc.onicecandidate({ candidate: { toJSON: () => ({ candidate: 'candidate:host', sdpMid: '0', sdpMLineIndex: 0 }) } });
  await service.flushIce(); assert.equal(writes.find(w => w.kind === 'ice').payload.candidates.length, 1);
  assert.equal(config.iceServers.some(s => String(s.urls).includes('turn:')), false);
  service.stop();
});

test('callee applies offer before answer and terminal state closes media', async () => {
  const writes = [];
  let state = 'accepted';
  const call = { id: 'c', state, callerId: '2', calleeId: '1', callerDeviceId: 'd2', calleeDeviceId: 'd1' };
  const service = new CallService({ chat: { userId: '1', deviceId: 'd1' }, rtcFactory: () => new Peer(), request: async (method, path, body) => {
    if (path.startsWith('/calls?')) return { calls: [{ ...call, state }] };
    if (method === 'POST') { writes.push(body); return { id: '2' }; }
    return { signals: [{ id: '1', kind: 'offer', payload: { type: 'offer', sdp: 'offer-sdp' } }] };
  } });
  service.enabled = true; service.call = call; service.phase = 'connecting'; service.localStream = { getTracks: () => [] };
  await service.poll(); assert.equal(service.pc.remoteDescription.type, 'offer'); assert.equal(writes.find(w => w.kind === 'answer').payload.type, 'answer');
  const peer = service.pc; state = 'ended'; await service.poll(); assert.equal(peer.closed, true); assert.equal(service.phase, 'ended'); service.stop();
});
