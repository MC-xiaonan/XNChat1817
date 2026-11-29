import app from 'flarum/forum/app';
import m from 'mithril';
import { peekCalls, peekChat } from '../runtime';

const sameId = (a, b) => String(a) === String(b);
const icon = (name) => m('i', { className: `fas fa-${name}`, 'aria-hidden': 'true' });

// Mounted on explicit chat opt-in, not by ChatPage. Removing this UI must
// never stop the singleton or its media tracks (navigation is not a hangup).
export default class CallPanel {
  oninit() {
    this.alive = true;
    this.pending = false;
    this.localError = '';
    this.media = new Set();
    this.blocked = new Set();
    this.elapsed = 0;
    this.timer = setInterval(() => {
      if (app.session?.user) {
        const calls = peekCalls();
        if (calls?.phase === 'connected') {
          this.updateDuration(calls);
          m.redraw();
        }
      }
    }, 1000);
  }

  onremove() {
    this.alive = false;
    clearInterval(this.timer);
    this.media.forEach((element) => { element.srcObject = null; });
    this.media.clear();
    this.blocked.clear();
    this.restoreFocus();
  }

  updateDuration(calls) {
    if (calls.connectedAt != null) {
      this.elapsed = Math.max(0, Math.floor((Date.now() - calls.connectedAt) / 1000));
    }
  }

  duration() {
    return `${Math.floor(this.elapsed / 60).toString().padStart(2, '0')}:${(this.elapsed % 60).toString().padStart(2, '0')}`;
  }

  async action(calls, method) {
    if (this.pending || calls.busy) return;
    this.pending = true;
    this.localError = '';
    try {
      await calls[method]();
    } catch (error) {
      this.localError = error && error.name === 'NotAllowedError'
        ? '麦克风或摄像头权限被拒绝，请在浏览器站点设置中允许后重试。'
        : (error && error.message) || '通话操作失败，请重试。';
    } finally {
      this.pending = false;
      if (this.alive) m.redraw();
    }
  }

  play(element) {
    const stream = element.srcObject;
    try {
      const result = element.play();
      if (result && result.then) result.then(() => {
        if (!this.alive || element.srcObject !== stream || !this.media.has(element)) return;
        if (this.blocked.delete(element)) m.redraw();
      }).catch(() => {
        if (!this.alive || element.srcObject !== stream || !this.media.has(element)) return;
        this.blocked.add(element);
        m.redraw();
      });
    } catch (_) {
      this.blocked.add(element);
    }
  }

  attach(element, stream) {
    this.media.add(element);
    // Never reassign the same stream on a redraw: that interrupts playback.
    if (element.srcObject !== stream) {
      element.srcObject = stream || null;
      this.blocked.delete(element);
      if (stream) this.play(element);
    }
  }

  mediaElement(tag, key, stream, local = false) {
    return m(tag, {
      className: `XNC-callMedia${local ? ' XNC-callMedia--local' : ''}`, 'data-call-media': key,
      autoplay: true, playsinline: true, muted: local,
      'aria-label': local ? '本地摄像头预览' : tag === 'audio' ? '对方通话声音' : '对方视频与声音',
      oncreate: (vnode) => this.attach(vnode.dom, stream),
      onupdate: (vnode) => this.attach(vnode.dom, stream),
      onremove: (vnode) => {
        this.media.delete(vnode.dom);
        this.blocked.delete(vnode.dom);
        vnode.dom.srcObject = null;
      },
    });
  }

  peer(calls) {
    const call = calls.call;
    if (!call) return { name: '通话', avatar: null };
    const ownId = app.session?.user.id();
    const peerId = sameId(call.callerId, ownId) ? call.calleeId : call.callerId;
    const conversation = (peekChat().conversations || []).find((item) => sameId(item.id, call.conversationId));
    const member = conversation && (conversation.members || []).find((item) => sameId(item.id, peerId));
    return { name: (member && member.displayName) || `用户 ${peerId == null ? '' : peerId}`, avatar: member && member.avatarUrl };
  }

  groupInfo(calls) {
    const call = calls.call;
    const chat = peekChat();
    const conversation = (chat.conversations || []).find((item) => sameId(item.id, call.conversationId));
    return { conversation, name: (conversation && chat.getTitle(conversation)) || '群组通话', avatar: null };
  }

  groupGrid(calls, video, ended) {
    const call = calls.call;
    const ownId = app.session?.user.id();
    const { conversation } = this.groupInfo(calls);
    const members = (conversation && conversation.members) || [];
    // Peer media is per user, even when the server reports multiple device rows.
    const participants = new Map();
    (call.participants || []).forEach((participant) => {
      const id = String(participant.userId);
      if (!participants.has(id) || participant.state === 'joined') participants.set(id, participant);
    });
    if (!participants.has(String(ownId))) participants.set(String(ownId), { userId: ownId, state: 'invited' });
    const local = participants.get(String(ownId));
    const ordered = [local, ...Array.from(participants.values()).filter((item) => !sameId(item.userId, ownId))];
    const states = { invited: '已邀请 · 等待接听', joined: '已加入', left: '已退出', rejected: '已拒绝', missed: '未接听' };
    const peerStates = { connecting: '正在连接', connected: '已连接', failed: '连接失败', disconnected: '连接已断开' };
    const joined = ordered.filter((item) => item.state === 'joined').length;
    const creatorWaiting = sameId(call.creatorId, ownId) && !ended && ['preparing', 'outgoing', 'connecting'].includes(calls.phase);
    return m('div.XNC-groupCallContent', [
      m('p.XNC-groupCallCount', `${joined}/${call.maxParticipants || (video ? 4 : 6)} 人已加入 · ${ordered.length} 位参与者`),
      m('div.XNC-groupCallGrid', ordered.map((participant) => {
        const own = sameId(participant.userId, ownId);
        const member = members.find((item) => sameId(item.id, participant.userId));
        const name = (member && member.displayName) || `用户 ${participant.userId}`;
        const peer = !own && (calls.peers || []).find((item) => sameId(item.userId, participant.userId));
        const stream = own ? calls.localStream : peer && peer.stream;
        const active = !ended && (own || participant.state === 'joined');
        const showVideo = active && video && stream && !(own && calls.cameraOff);
        const status = own && creatorWaiting ? '正在连接 · 等待成员加入' : states[participant.state] || participant.state;
        return m('article.XNC-groupCallTile', { key: `participant-${participant.userId}` }, [
          m('div.XNC-groupCallTileMedia', [
            // A remote video also plays its audio; never mount a second audio
            // element for that same peer while its video element is present.
            m('div.XNC-groupCallVisual', { key: `visual-${participant.userId}` }, showVideo ? this.mediaElement('video', `group-${participant.userId}-video`, stream, own) : m('div.XNC-groupCallPlaceholder', { 'aria-hidden': 'true' }, name.trim().slice(0, 1))),
            m('div.XNC-groupCallAudio', { key: `audio-${participant.userId}` }, active && !own && stream && !showVideo ? this.mediaElement('audio', `group-${participant.userId}-audio`, stream) : null),
          ]),
          m('div.XNC-groupCallTileInfo', [m('strong', `${name}${own ? '（你）' : ''}`), m('span.XNC-groupCallState', status), own && video && calls.cameraOff ? m('span.XNC-groupCallState', '摄像头已关闭') : null, peer && participant.state === 'joined' ? m('span.XNC-groupCallState', peerStates[peer.state] || peer.state) : null]),
          peer && peer.error ? m('p.XNC-groupCallPeerError', { role: 'status' }, peer.error) : null,
        ]);
      })),
      m('p.XNC-groupCallWarning', '部分成员可能无法互通；无服务器中继'),
    ]);
  }

  button(calls, label, symbol, method, style = '', pressed) {
    return m('button.XNC-callButton', {
      type: 'button', className: style, 'aria-label': label, title: label,
      'aria-pressed': pressed, disabled: this.pending || calls.busy,
      onclick: () => this.action(calls, method),
    }, [icon(symbol), m('span', label)]);
  }

  dismiss(calls) {
    calls.dismiss();
    this.localError = '';
  }

  restoreFocus() {
    if (this.previousFocus && this.previousFocus.isConnected) this.previousFocus.focus();
    this.previousFocus = null;
  }

  view() {
    if (!app.session?.user) return null;
    const calls = peekCalls();
    if (!calls) return null;
    const phase = calls.phase;
    const error = this.localError || calls.error;
    if (phase === 'idle' && !error) return null;
    const callId = calls.call && calls.call.id;
    if (this.callId !== callId) {
      this.callId = callId;
      this.elapsed = 0;
      this.localError = '';
    }
    if (phase === 'connected') this.updateDuration(calls);
    const group = calls.call && calls.call.type === 'group';
    const peer = group ? this.groupInfo(calls) : this.peer(calls);
    const video = calls.call && calls.call.mode === 'video';
    const ownJoined = group && (calls.call.participants || []).some((item) => sameId(item.userId, app.session?.user.id()) && item.state === 'joined');
    const groupControls = group && ['connecting', 'connected', 'outgoing'].includes(phase) && (ownJoined || (sameId(calls.call.creatorId, app.session?.user.id()) && !!calls.localStream));
    const ended = phase === 'ended' || phase === 'idle';
    const statuses = { preparing: '正在准备通话…', outgoing: '正在等待对方接听…', incoming: video ? '邀请你进行视频通话' : '邀请你进行语音通话', connecting: '正在建立连接…', connected: '通话中', ended: '通话已结束', idle: '无法开始通话' };
    const reasons = { rejected: '对方已拒绝', missed: '未接听', busy: '对方忙线', cancelled: '通话已取消', failed: '连接失败', ended: '通话已结束' };
    const reason = calls.call && (calls.call.reason || calls.call.state);
    return m('section.XNC-callPanel', {
      className: group ? 'XNC-groupCallPanel' : '',
      role: 'dialog', 'aria-labelledby': 'xnc-call-name', 'aria-describedby': 'xnc-call-status', tabindex: -1,
      oncreate: (vnode) => {
        this.previousFocus = document.activeElement;
        vnode.dom.focus();
      },
      onremove: () => this.restoreFocus(),
      onkeydown: (event) => {
        // Native buttons support Enter/Space. Escape only closes a summary;
        // it must never silently reject an incoming or hang up an active call.
        if (event.key === 'Escape' && ended) { event.preventDefault(); event.stopPropagation(); this.dismiss(calls); }
      },
    }, [
      m('header.XNC-callHeader', [m('span.XNC-callBrand', 'XN CHAT · 实时通话'), ended ? m('button.XNC-callClose', { type: 'button', 'aria-label': '关闭通话面板', title: '关闭通话面板', onclick: () => this.dismiss(calls) }, icon('times')) : null]),
      m('div.XNC-callIdentity', [
        m('div.XNC-callAvatar', { 'aria-hidden': 'true' }, peer.avatar ? m('img', { src: peer.avatar, alt: '', onerror: (event) => { event.currentTarget.hidden = true; } }) : peer.name.trim().slice(0, 1)),
        m('h2#xnc-call-name', peer.name),
        m('p#xnc-call-status.XNC-callStatus', { role: 'status' }, ended ? (reasons[reason] || statuses[phase]) : group && phase === 'outgoing' ? '正在连接 · 等待成员加入…' : group && phase === 'incoming' ? `邀请你加入群组${video ? '视频' : '语音'}通话` : statuses[phase]),
        phase === 'connected' || (ended && this.elapsed > 0) ? m('span.XNC-callTimer', { 'aria-label': `通话时长 ${this.duration()}` }, this.duration()) : null,
      ]),
      group ? this.groupGrid(calls, video, ended) : null,
      !group && !ended && video ? m('div.XNC-callVideoStage', [
        calls.remoteStream ? this.mediaElement('video', 'remote-video', calls.remoteStream) : m('div.XNC-callVideoWaiting', '等待对方视频…'),
        calls.localStream ? this.mediaElement('video', 'local-video', calls.localStream, true) : null,
        calls.cameraOff ? m('span.XNC-callCameraOff', '你的摄像头已关闭') : null,
      ]) : null,
      !group && !ended && !video && calls.remoteStream ? this.mediaElement('audio', 'remote-audio', calls.remoteStream) : null,
      this.blocked.size ? m('button.XNC-callResume', { type: 'button', onclick: () => { this.media.forEach((element) => { if (element.srcObject) this.play(element); }); } }, [icon('volume-up'), '点击播放通话声音 / 视频']) : null,
      error ? m('p.XNC-callError', { role: 'alert' }, error) : null,
      m('div.XNC-callActions', [
        phase === 'incoming' ? [this.button(calls, '拒绝', 'phone-slash', 'reject', 'XNC-callButton--danger'), this.button(calls, '接听', video ? 'video' : 'phone', 'accept', 'XNC-callButton--accept')] : null,
        (!group && phase === 'connected') || groupControls ? [
          this.button(calls, calls.muted ? '取消静音' : '静音', calls.muted ? 'microphone-slash' : 'microphone', 'toggleMute', '', calls.muted),
          video ? this.button(calls, calls.cameraOff ? '开启摄像头' : '关闭摄像头', calls.cameraOff ? 'video-slash' : 'video', 'toggleCamera', '', calls.cameraOff) : null,
        ] : null,
        ['preparing', 'outgoing', 'connecting', 'connected'].includes(phase) ? this.button(calls, group ? '退出通话' : phase === 'preparing' || phase === 'outgoing' ? '取消呼叫' : '挂断', 'phone-slash', 'hangup', 'XNC-callButton--danger') : null,
        ended ? m('button.XNC-callResume', { type: 'button', onclick: () => this.dismiss(calls) }, '关闭') : null,
      ]),
      m('p.XNC-callPrivacy', group ? 'P2P 群组通话 · 不录音、不录制视频 · 退出不会结束其他成员的通话' : '仅一对一通话 · 不录音、不录制视频'),
    ]);
  }
}
