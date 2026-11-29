// One-to-one, direct WebRTC only. No TURN, recorder, media upload or group mesh.
export class CallService {
  constructor({ chat, request, onChange = () => {}, isAuthenticated = () => true, iceServers = [{ urls: 'stun:stun.cloudflare.com:3478' }], rtcFactory, mediaDevices, locks } = {}) {
    this.chat = chat; this.request = request; this.onChange = onChange; this.isAuthenticated = isAuthenticated;
    this.iceServers = iceServers.filter(server => {
      const urls = Array.isArray(server.urls) ? server.urls : [server.urls];
      return urls.length && urls.every(url => typeof url === 'string' && /^stuns?:[^\s]+$/i.test(url));
    }).map(server => ({ urls: server.urls }));
    this.rtcFactory = rtcFactory || (config => new RTCPeerConnection(config));
    this.mediaDevices = mediaDevices || globalThis.navigator?.mediaDevices;
    this.locks = locks || globalThis.navigator?.locks;
    this.call = null; this.phase = 'idle'; this.error = ''; this.busy = false;
    this.localStream = null; this.remoteStream = null; this.muted = false; this.cameraOff = false;
    this.connectedAt = null; this.enabled = false; this.generation = 0; this.seen = new Set(); this.pendingIce = [];
  }
  changed() { this.onChange(); }
  async enable() {
    if (this.enabled) return;
    if (this.enabling) return this.enabling;
    const generation = this.generation;
    this.enabling = (async () => {
      await this.chat.init();
      if (generation !== this.generation || !this.isAuthenticated()) return;
      this.enabled = true; this.schedule(0);
    })().finally(() => { this.enabling = null; });
    return this.enabling;
  }
  schedule(delay = 1500) {
    clearTimeout(this.timer);
    if (!this.enabled) return;
    this.timer = setTimeout(async () => {
      if (!this.isAuthenticated()) { this.stop(); return; }
      try { await this.poll(); this.pollFailures = 0; }
      catch (error) {
        this.pollFailures = (this.pollFailures || 0) + 1;
        if (this.call && !this.terminal(this.call)) {
          this.error = '通话信令连接中断：' + error.message;
          if (this.lastSignalSuccess && Date.now() - this.lastSignalSuccess > 90000) this.failConnection('信令连接长时间中断，已结束本机通话');
        }
        this.changed();
      }
      this.schedule(Math.min(60000, (this.call && !this.terminal(this.call) ? 1500 : 15000) * 2 ** Math.min(this.pollFailures || 0, 3)));
    }, delay);
  }
  terminal(call) { return ['ended', 'rejected', 'missed'].includes(call?.state); }
  async acquire() {
    if (this.releaseLock) return;
    if (!this.locks?.request) throw new Error('此浏览器缺少安全的多标签页通话锁，请使用新版 Chrome、Edge 或 Safari');
    await new Promise((resolve, reject) => {
      this.locks.request(`xn-chat-call:${this.chat.store.name}`, { ifAvailable: true }, async lock => {
        if (!lock) { reject(new Error('另一个标签页正在通话，请先结束该通话')); return; }
        await new Promise(release => { this.releaseLock = release; resolve(); });
      }).catch(reject);
    });
  }
  assertMedia() {
    if (!globalThis.isSecureContext && globalThis.window) throw new Error('语音和视频通话需要 HTTPS');
    if (!this.mediaDevices?.getUserMedia) throw new Error('浏览器不支持麦克风／摄像头通话');
  }
  async capture(mode, generation) {
    this.assertMedia();
    const stream = await this.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true }, video: mode === 'video' ? { width: { ideal: 640 }, height: { ideal: 480 }, frameRate: { ideal: 24, max: 30 } } : false });
    if (generation !== this.generation || !this.isAuthenticated()) { stream.getTracks().forEach(t => t.stop()); throw new Error('通话已取消'); }
    this.localStream?.getTracks().forEach(t => t.stop());
    this.localStream = stream; this.changed();
  }
  async start(conversationId, mode) {
    if (!['audio', 'video'].includes(mode)) throw new Error('不支持的通话类型');
    if (this.busy || (this.call && !this.terminal(this.call))) throw new Error('当前已有通话');
    this.call = null; this.connectedAt = null; this.muted = false; this.cameraOff = false; this.lastHeartbeat = 0;
    this.busy = true; this.error = ''; this.phase = 'preparing'; this.changed();
    const generation = ++this.generation;
    try {
      await this.enable(); await this.acquire();
      await this.capture(mode, generation);
      const { call } = await this.request('POST', '/calls', { id: crypto.randomUUID(), conversationId: String(conversationId), deviceId: this.chat.deviceId, mode });
      if (generation !== this.generation) {
        await this.request('POST', `/calls/${call.id}/action`, { deviceId: this.chat.deviceId, action: 'end' });
        return;
      }
      this.call = call; this.phase = 'outgoing'; this.beginTimeout(65000, '对方未接听');
    } catch (error) { this.finish(error.message); throw error; }
    finally { this.busy = false; this.changed(); }
  }
  async accept() {
    if (this.busy || this.phase !== 'incoming' || !this.call) return;
    const id = this.call.id, generation = ++this.generation;
    this.busy = true; this.error = ''; this.changed();
    try {
      await this.acquire(); await this.capture(this.call.mode, generation);
      const { call } = await this.request('POST', `/calls/${id}/action`, { deviceId: this.chat.deviceId, action: 'accept' });
      if (generation !== this.generation) {
        await this.request('POST', `/calls/${id}/action`, { deviceId: this.chat.deviceId, action: 'end' });
        return;
      }
      this.call = call; this.phase = 'connecting'; this.createPeer(); this.beginTimeout(45000, '无法建立点对点连接，请更换网络后重试');
    } catch (error) {
      // A sibling device may already have answered; release this tab's hardware.
      this.finish(error.message); throw error;
    } finally { this.busy = false; this.changed(); }
  }
  async reject() { return this.actionEnd('reject'); }
  async hangup() { return this.actionEnd('end'); }
  async actionEnd(action) {
    const call = this.call;
    this.generation++;
    this.finish(action === 'reject' ? '已拒绝通话' : '通话已结束');
    if (call && !this.terminal(call)) {
      try { const response = await this.request('POST', `/calls/${call.id}/action`, { deviceId: this.chat.deviceId, action }); this.call = response.call; }
      catch (error) { this.error = '本机已结束；服务器状态将超时清理：' + error.message; }
      this.changed();
    }
  }
  createPeer() {
    if (this.pc) return;
    const pc = this.rtcFactory({ iceServers: this.iceServers, iceTransportPolicy: 'all', bundlePolicy: 'max-bundle' });
    this.pc = pc; this.signalCursor = '0'; this.pendingIce = []; this.outgoingIce = []; this.descriptionPublished = false; this.sentDescriptions = {}; this.offerSent = false; this.answerSent = false;
    pc.onicecandidate = event => {
      if (this.pc === pc && event.candidate && this.outgoingIce.length < 256) this.outgoingIce.push(event.candidate.toJSON());
    };
    for (const track of this.localStream.getTracks()) pc.addTrack(track, this.localStream);
    pc.ontrack = event => {
      if (this.pc !== pc) return;
      if (event.streams?.[0]) this.remoteStream = event.streams[0];
      else { this.remoteStream ||= new MediaStream(); this.remoteStream.addTrack(event.track); }
      this.changed();
    };
    pc.onconnectionstatechange = () => {
      if (this.pc !== pc) return;
      if (pc.connectionState === 'connected') {
        clearTimeout(this.connectionTimer); clearTimeout(this.disconnectTimer);
        this.phase = 'connected'; this.connectedAt ||= Date.now(); this.error = '';
      } else if (pc.connectionState === 'failed') this.failConnection('打洞失败，双方网络无法直连；未使用服务器音视频中继');
      else if (pc.connectionState === 'disconnected') {
        clearTimeout(this.disconnectTimer);
        this.disconnectTimer = setTimeout(() => this.failConnection('网络连接已中断'), 15000);
      }
      this.changed();
    };
    this.changed();
  }
  async gather() {
    const pc = this.pc;
    if (!pc || pc.iceGatheringState === 'complete') return;
    await new Promise(resolve => {
      const done = () => { clearTimeout(timer); pc.removeEventListener('icegatheringstatechange', changed); resolve(); };
      const changed = () => { if (pc.iceGatheringState === 'complete') done(); };
      const timer = setTimeout(done, 8000);
      pc.addEventListener('icegatheringstatechange', changed);
    });
  }
  async publishDescription(kind) {
    const pc = this.pc, id = this.call.id;
    if (!pc.localDescription) {
      const description = kind === 'offer' ? await pc.createOffer() : await pc.createAnswer();
      await pc.setLocalDescription(description); await this.gather();
    }
    if (this.pc !== pc || this.call?.id !== id || this.terminal(this.call)) return;
    this.sentDescriptions[kind] ||= { type: kind, sdp: pc.localDescription.sdp };
    await this.request('POST', `/calls/${id}/signals`, { deviceId: this.chat.deviceId, kind, payload: this.sentDescriptions[kind] });
    if (this.pc === pc) this.descriptionPublished = true;
  }
  async flushIce() {
    if (!this.descriptionPublished || !this.outgoingIce?.length) return;
    const batch = [];
    for (const candidate of this.outgoingIce.slice(0, 32)) {
      if (new TextEncoder().encode(JSON.stringify({ candidates: [...batch, candidate] })).byteLength > 15000) break;
      batch.push(candidate);
    }
    if (!batch.length) throw new Error('网络候选地址超出信令大小限制');
    await this.request('POST', `/calls/${this.call.id}/signals`, { deviceId: this.chat.deviceId, kind: 'ice', payload: { candidates: batch } });
    this.outgoingIce.splice(0, batch.length);
  }
  async poll() {
    if (this.polling || !this.enabled) return;
    this.polling = true;
    try {
      const generation = this.generation;
      const { calls } = await this.request('GET', '/calls?deviceId=' + encodeURIComponent(this.chat.deviceId));
      if (!this.enabled || generation !== this.generation) return;
      this.lastSignalSuccess = Date.now();
      if (this.busy) return; // Do not race device acceptance or a permission prompt.
      if (this.call && !this.terminal(this.call) && !['idle', 'ended', 'preparing'].includes(this.phase)) {
        const current = calls.find(c => c.id === this.call.id);
        if (!current) { this.finish('通话已失效或已在其他设备处理'); return; }
        this.call = current;
        if (this.terminal(current)) { this.finish(this.reasonText(current)); return; }
        if (current.state === 'accepted') {
          if (current.calleeId === this.chat.userId && current.calleeDeviceId !== this.chat.deviceId) { this.finish('已在其他设备接听'); return; }
          // A tab that did not claim this call must not acquire the microphone or peer.
          if (!this.localStream) { this.finish('已在其他标签页接听'); return; }
          if (!this.pc) { this.createPeer(); this.phase = 'connecting'; this.beginTimeout(45000, '无法建立点对点连接，请更换网络后重试'); }
          if (String(current.callerId) === this.chat.userId && !this.offerSent) { await this.publishDescription('offer'); this.offerSent = true; }
          await this.receiveSignals();
          await this.flushIce();
          if (Date.now() - (this.lastHeartbeat || 0) > 20000) {
            await this.request('POST', `/calls/${current.id}/action`, { deviceId: this.chat.deviceId, action: 'heartbeat' });
            this.lastHeartbeat = Date.now();
          }
        }
      } else if (this.phase === 'idle' && (!this.canReceive || this.canReceive())) {
        const incoming = calls.find(c => c.state === 'ringing' && String(c.calleeId) === this.chat.userId && !this.seen.has(c.id));
        if (incoming) { this.call = incoming; this.phase = 'incoming'; this.seen.add(incoming.id); this.beginTimeout(65000, '来电已超时'); this.changed(); }
      }
    } finally { this.polling = false; }
  }
  async receiveSignals() {
    const pc = this.pc, id = this.call.id;
    const { signals } = await this.request('GET', `/calls/${id}/signals?deviceId=${encodeURIComponent(this.chat.deviceId)}&after=${this.signalCursor || '0'}`);
    for (const signal of signals) {
      if (this.pc !== pc || this.call?.id !== id) return;
      if (signal.kind === 'offer' && String(this.call.calleeId) === this.chat.userId) {
        if (!pc.remoteDescription) await pc.setRemoteDescription(signal.payload);
        if (!this.answerSent) { await this.publishDescription('answer'); this.answerSent = true; }
      } else if (signal.kind === 'answer' && String(this.call.callerId) === this.chat.userId) {
        if (!pc.remoteDescription) await pc.setRemoteDescription(signal.payload);
      } else if (signal.kind === 'ice') {
        this.pendingIce.push(...signal.payload.candidates);
      }
      this.signalCursor = signal.id;
    }
    if (pc.remoteDescription) while (this.pendingIce.length) await pc.addIceCandidate(this.pendingIce.shift());
  }
  reasonText(call) {
    if (call.state === 'rejected') return '对方已拒绝通话';
    if (call.state === 'missed') return '无人接听或来电已超时';
    return '通话已结束';
  }
  beginTimeout(ms, reason) { clearTimeout(this.connectionTimer); this.connectionTimer = setTimeout(() => this.failConnection(reason), ms); }
  async failConnection(reason) { await this.hangup(); this.error = reason; this.changed(); }
  toggleMute() { this.muted = !this.muted; this.localStream?.getAudioTracks().forEach(t => { t.enabled = !this.muted; }); this.changed(); }
  toggleCamera() { this.cameraOff = !this.cameraOff; this.localStream?.getVideoTracks().forEach(t => { t.enabled = !this.cameraOff; }); this.changed(); }
  finish(reason) {
    this.generation++;
    clearTimeout(this.connectionTimer); clearTimeout(this.disconnectTimer);
    if (this.pc) { this.pc.ontrack = null; this.pc.onconnectionstatechange = null; this.pc.close(); this.pc = null; }
    this.localStream?.getTracks().forEach(t => t.stop()); this.remoteStream?.getTracks().forEach(t => t.stop());
    this.localStream = null; this.remoteStream = null; this.pendingIce = [];
    this.releaseLock?.(); this.releaseLock = null;
    this.phase = 'ended'; this.error = reason || ''; this.busy = false; this.changed();
  }
  dismiss() { if (this.phase !== 'ended') return; this.call = null; this.phase = 'idle'; this.error = ''; this.connectedAt = null; this.muted = false; this.cameraOff = false; this.lastHeartbeat = 0; this.changed(); }
  stop() { this.enabled = false; this.generation++; clearTimeout(this.timer); this.finish(''); this.call = null; this.phase = 'idle'; }
}
