import { CallService } from './CallService.js';

// A separate RTCPeerConnection per other joined member: no SFU/TURN/media upload.
export class GroupCallService extends CallService {
  constructor(options) { super(options); this.peerMap = new Map(); this.peers = []; }
  terminal(call) { return call?.state === 'ended'; }
  async startGroup(conversationId, mode, inviteeIds) {
    if (!['audio', 'video'].includes(mode)) throw new Error('不支持的通话类型');
    if (this.busy || (this.call && !this.terminal(this.call))) throw new Error('已有通话');
    const ids = [...new Set(inviteeIds.map(String))];
    if (!ids.length || ids.length > (mode === 'video' ? 3 : 5) || ids.includes(this.chat.userId)) throw new Error('群视频最多 4 人，群语音最多 6 人，请选择其他成员');
    this.call = null; this.connectedAt = null; this.muted = false; this.cameraOff = false; this.lastHeartbeat = 0;
    this.busy = true; this.error = ''; this.phase = 'preparing'; this.changed();
    const generation = ++this.generation;
    try {
      await this.enable(); await this.acquire(); await this.capture(mode, generation);
      const { call } = await this.request('POST', '/group-calls', { id: crypto.randomUUID(), conversationId: String(conversationId), deviceId: this.chat.deviceId, mode, inviteeIds: ids });
      if (generation !== this.generation) { await this.request('POST', `/group-calls/${call.id}/action`, { deviceId: this.chat.deviceId, action: 'leave' }); return; }
      clearTimeout(this.connectionTimer);
      this.call = call; this.phase = 'connecting';
    } catch (error) { this.finish(error.message); throw error; }
    finally { this.busy = false; this.changed(); }
  }
  async accept() {
    if (this.busy || this.phase !== 'incoming' || !this.call) return;
    const id = this.call.id, generation = ++this.generation;
    this.busy = true; this.error = ''; this.changed();
    try {
      await this.acquire(); await this.capture(this.call.mode, generation);
      const { call } = await this.request('POST', `/group-calls/${id}/action`, { deviceId: this.chat.deviceId, action: 'accept' });
      if (generation !== this.generation) { await this.request('POST', `/group-calls/${id}/action`, { deviceId: this.chat.deviceId, action: 'leave' }); return; }
      clearTimeout(this.connectionTimer);
      this.call = call; this.phase = 'connecting';
    } catch (error) { this.finish(error.message); throw error; }
    finally { this.busy = false; this.changed(); }
  }
  async actionEnd(action) {
    const call = this.call;
    this.finish(action === 'reject' ? '已拒绝群通话' : '已退出群通话');
    if (call && !this.terminal(call)) {
      try { await this.request('POST', `/group-calls/${call.id}/action`, { deviceId: this.chat.deviceId, action: action === 'reject' ? 'reject' : 'leave' }); }
      catch (error) { this.error = '本机已退出，服务器状态将超时清理：' + error.message; }
      this.changed();
    }
  }
  async poll() {
    if (this.polling || !this.enabled) return;
    this.polling = true;
    try {
      const generation = this.generation;
      const { calls } = await this.request('GET', '/group-calls?deviceId=' + encodeURIComponent(this.chat.deviceId));
      if (!this.enabled || generation !== this.generation) return;
      this.lastSignalSuccess = Date.now();
      if (this.busy) return;
      if (this.call && !['idle', 'ended', 'preparing'].includes(this.phase)) {
        const current = calls.find(c => c.id === this.call.id);
        if (!current || this.terminal(current)) { this.finish('群通话已结束或邀请失效'); return; }
        this.call = current;
        const own = current.participants.find(p => String(p.userId) === this.chat.userId);
        if (!own || ['left', 'rejected', 'missed'].includes(own.state)) { this.finish('你已退出或邀请已结束'); return; }
        if (own.state === 'joined') {
          if (own.deviceId !== this.chat.deviceId || !this.localStream) { this.finish('已在其他设备或标签页加入'); return; }
          if (Date.now() - (this.lastHeartbeat || 0) > 20000) {
            await this.request('POST', `/group-calls/${current.id}/action`, { deviceId: this.chat.deviceId, action: 'heartbeat' }); this.lastHeartbeat = Date.now();
          }
          await this.syncPeers(); await this.receiveGroupSignals();
          if (this.generation !== generation || !this.localStream || this.phase === 'ended') return;
          await Promise.all([...this.peerMap.values()].map(async peer => {
            try {
              if (BigInt(this.chat.userId) < BigInt(peer.userId) && !peer.offerSent && peer.state !== 'failed') { await this.publishPeer(peer, 'offer'); peer.offerSent = true; }
              await this.flushPeerIce(peer);
            } catch (error) { peer.error = error.message; }
          }));
          this.updatePeers();
        }
      } else if (this.phase === 'idle' && (!this.canReceive || this.canReceive())) {
        const incoming = calls.find(c => c.state === 'active' && c.participants.some(p => String(p.userId) === this.chat.userId && p.state === 'invited') && !this.seen.has(c.id));
        if (incoming) { this.call = incoming; this.phase = 'incoming'; this.seen.add(incoming.id); this.beginTimeout(65000, '群通话邀请已超时'); this.changed(); }
      }
    } finally { this.polling = false; }
  }
  updatePeers() {
    this.peers = [...this.peerMap.values()].map(p => ({ userId: p.userId, stream: p.stream, state: p.state, error: p.error }));
    if (this.peers.some(p => p.state === 'connected')) { this.phase = 'connected'; this.connectedAt ||= Date.now(); }
    else if (this.localStream) this.phase = 'connecting';
    this.changed();
  }
  async syncPeers() {
    const targets = this.call.participants.filter(p => p.state === 'joined' && String(p.userId) !== this.chat.userId);
    for (const [id, peer] of this.peerMap) {
      if (!targets.some(p => String(p.userId) === id && p.deviceId === peer.deviceId)) { this.closePeer(peer); this.peerMap.delete(id); }
    }
    for (const member of targets) {
      const id = String(member.userId);
      if (this.peerMap.has(id)) continue;
      const pc = this.rtcFactory({ iceServers: this.iceServers, iceTransportPolicy: 'all', bundlePolicy: 'max-bundle' });
      const peer = { userId: id, deviceId: member.deviceId, pc, state: 'connecting', error: '', stream: null, outgoingIce: [], pendingIce: [], descriptions: {}, descriptionPublished: false };
      this.peerMap.set(id, peer);
      for (const track of this.localStream.getTracks()) pc.addTrack(track, this.localStream);
      pc.onicecandidate = event => { if (this.peerMap.get(id) === peer && event.candidate && peer.outgoingIce.length < 256) peer.outgoingIce.push(event.candidate.toJSON()); };
      pc.ontrack = event => {
        if (this.peerMap.get(id) !== peer) return;
        if (event.streams?.[0]) peer.stream = event.streams[0];
        else { peer.stream ||= new MediaStream(); peer.stream.addTrack(event.track); }
        this.updatePeers();
      };
      pc.onconnectionstatechange = () => {
        if (this.peerMap.get(id) !== peer) return;
        peer.state = ['connected', 'failed', 'disconnected'].includes(pc.connectionState) ? pc.connectionState : 'connecting';
        if (peer.state === 'connected') { clearTimeout(peer.timeout); peer.error = ''; }
        if (peer.state === 'failed') { peer.error = '无法与此成员直连，无服务器中继'; this.closePeer(peer); }
        this.updatePeers();
      };
      peer.timeout = setTimeout(() => {
        if (peer.state !== 'connected' && this.peerMap.get(id) === peer) { peer.state = 'failed'; peer.error = '与此成员打洞超时'; this.closePeer(peer); this.updatePeers(); }
      }, 45000);
    }
  }
  async publishPeer(peer, kind) {
    const { pc } = peer, id = this.call.id;
    if (!pc.localDescription) {
      await pc.setLocalDescription(kind === 'offer' ? await pc.createOffer() : await pc.createAnswer());
      if (pc.iceGatheringState !== 'complete') await new Promise(resolve => {
        const done = () => { clearTimeout(timer); pc.removeEventListener('icegatheringstatechange', changed); resolve(); };
        const changed = () => { if (pc.iceGatheringState === 'complete') done(); };
        const timer = setTimeout(done, 5000); pc.addEventListener('icegatheringstatechange', changed);
      });
    }
    if (this.call?.id !== id || this.peerMap.get(peer.userId) !== peer || peer.state === 'failed') return;
    peer.descriptions[kind] ||= { type: kind, sdp: pc.localDescription.sdp };
    await this.request('POST', `/group-calls/${id}/signals`, { deviceId: this.chat.deviceId, toUserId: peer.userId, kind, payload: peer.descriptions[kind] });
    peer.descriptionPublished = true;
  }
  async flushPeerIce(peer) {
    if (!peer.descriptionPublished || !peer.outgoingIce.length || peer.state === 'failed') return;
    const candidates = [];
    for (const candidate of peer.outgoingIce.slice(0, 32)) {
      if (new TextEncoder().encode(JSON.stringify({ candidates: [...candidates, candidate] })).byteLength > 15000) break;
      candidates.push(candidate);
    }
    if (!candidates.length) throw new Error('ICE 候选过大');
    await this.request('POST', `/group-calls/${this.call.id}/signals`, { deviceId: this.chat.deviceId, toUserId: peer.userId, kind: 'ice', payload: { candidates } });
    peer.outgoingIce.splice(0, candidates.length);
  }
  async receiveGroupSignals() {
    const id = this.call.id;
    const { signals } = await this.request('GET', `/group-calls/${id}/signals?deviceId=${encodeURIComponent(this.chat.deviceId)}&after=${this.groupCursor || '0'}`);
    if (this.call?.id !== id || !this.localStream || this.phase === 'ended') return;
    const retries = [...this.peerMap.values()].flatMap(peer => { const pending = peer.retrySignals || []; peer.retrySignals = []; return pending; });
    for (const signal of [...retries, ...signals]) {
      if (this.call?.id !== id || !this.localStream || this.phase === 'ended') return;
      const peer = this.peerMap.get(String(signal.fromUserId));
      if (!peer || peer.state === 'failed') { if (BigInt(signal.id) > BigInt(this.groupCursor || '0')) this.groupCursor = signal.id; continue; }
      try {
        if (signal.kind === 'offer' && BigInt(peer.userId) < BigInt(this.chat.userId)) {
          if (!peer.pc.remoteDescription) await peer.pc.setRemoteDescription(signal.payload);
          if (!peer.answerSent) { await this.publishPeer(peer, 'answer'); peer.answerSent = true; }
        } else if (signal.kind === 'answer' && BigInt(this.chat.userId) < BigInt(peer.userId)) {
          if (!peer.pc.remoteDescription) await peer.pc.setRemoteDescription(signal.payload);
        } else if (signal.kind === 'ice') peer.pendingIce.push(...signal.payload.candidates);
        if (peer.pc.remoteDescription) while (peer.pendingIce.length) await peer.pc.addIceCandidate(peer.pendingIce.shift());
      } catch (error) { peer.error = error.message; peer.retrySignals ||= []; peer.retrySignals.push(signal); }
      if (BigInt(signal.id) > BigInt(this.groupCursor || '0')) this.groupCursor = signal.id;
    }
  }
  closePeer(peer, stopStream = true) {
    clearTimeout(peer.timeout); peer.pc.ontrack = null; peer.pc.onicecandidate = null; peer.pc.onconnectionstatechange = null; peer.pc.close();
    if (stopStream) peer.stream?.getTracks().forEach(track => track.stop());
  }
  finish(reason) {
    for (const peer of this.peerMap.values()) this.closePeer(peer);
    this.peerMap.clear(); this.peers = []; this.groupCursor = '0';
    super.finish(reason);
  }
}
