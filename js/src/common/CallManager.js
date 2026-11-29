import { CallService } from './CallService.js';
import { GroupCallService } from './GroupCallService.js';

// Share microphone ownership and the visible panel between direct and mesh sessions.
export class CallManager {
  constructor(options) {
    this.chat = options.chat; this.active = null; this.busy = false;
    const onChange = () => {
      if (!this.active || this.active.phase === 'idle') {
        if (this.direct?.phase === 'incoming') this.active = this.direct;
        else if (this.group?.phase === 'incoming') this.active = this.group;
      }
      options.onChange?.();
    };
    this.direct = new CallService({ ...options, onChange });
    this.group = new GroupCallService({ ...options, onChange });
    this.direct.canReceive = () => (!this.active || this.active === this.direct || this.active.phase === 'idle') && !this.busy;
    this.group.canReceive = () => (!this.active || this.active === this.group || this.active.phase === 'idle') && !this.busy;
  }
  get call() { return this.active?.call || null; }
  get phase() { return this.active?.phase || 'idle'; }
  get error() { return this.active?.error || ''; }
  get localStream() { return this.active?.localStream || null; }
  get remoteStream() { return this.active?.remoteStream || null; }
  get peers() { return this.active?.peers || []; }
  get connectedAt() { return this.active?.connectedAt || null; }
  get muted() { return this.active?.muted || false; }
  get cameraOff() { return this.active?.cameraOff || false; }
  async enable() { await Promise.all([this.direct.enable(), this.group.enable()]); }
  async begin(service, action) {
    if (this.busy || (this.active && !['idle', 'ended'].includes(this.active.phase))) throw new Error('请先结束当前通话');
    if (this.active && this.active !== service && this.active.phase === 'ended') this.active.dismiss();
    this.busy = true; this.active = service;
    try { await action(); }
    finally { this.busy = false; service.changed(); }
  }
  start(conversationId, mode) { return this.begin(this.direct, () => this.direct.start(conversationId, mode)); }
  startGroup(conversationId, mode, inviteeIds) { return this.begin(this.group, () => this.group.startGroup(conversationId, mode, inviteeIds)); }
  async accept() {
    if (!this.active || this.busy) return;
    this.busy = true; try { await this.active.accept(); } finally { this.busy = false; this.active?.changed(); }
  }
  reject() { return this.active?.reject(); }
  hangup() { return this.active?.hangup(); }
  toggleMute() { this.active?.toggleMute(); }
  toggleCamera() { this.active?.toggleCamera(); }
  dismiss() { const service = this.active; this.active = null; service?.dismiss(); }
  stop() { this.direct.stop(); this.group.stop(); this.active = null; }
}
