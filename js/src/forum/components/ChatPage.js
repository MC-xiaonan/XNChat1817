import Page from 'flarum/common/components/Page';
import LogInModal from 'flarum/forum/components/LogInModal';
import app from 'flarum/forum/app';
import m from 'mithril';
import { getChat, getCalls, enableRealtime, peekChat } from '../runtime';

const icon = (name) => m('i', { className: `fas fa-${name}`, 'aria-hidden': 'true' });
const idOf = (value) => String(value == null ? '' : value);
const sameId = (a, b) => idOf(a) === idOf(b);

export default class ChatPage extends Page {
  oninit(vnode) {
    super.oninit(vnode);
    this.chat = null;
    try { this.chat = app.session?.user ? getChat() : null; } catch (_) { /* unavailable API: leave forum usable */ }
    this.draft = '';
    this.filter = '';
    this.localError = '';
    this.initializing = true;
    this.mobileChat = false;
    this.settingsOpen = false;
    this.modal = null;
    this.groupCallPicker = null;
    this.imageViewer = null;
    this.pendingImage = null;
    this.pendingImageUrl = '';
    this.sendOriginal = false;
    this.previewRequests = new Set();
    this.previewErrors = new Map();
    this.searchQuery = '';
    this.searchResults = [];
    this.searching = false;
    this.chosen = [];
    this.groupTitle = '';
    this.createType = 'direct';
    this.composing = false;
    this.sending = false;
    this.pending = false;
    this.searchVersion = 0;
    this.alive = true;
    this.forceScroll = false;
    this.lastScrollKey = '';
    this.shouldFollow = true;
    if (this.chat) this.initialize();
    else this.initializing = false;
  }

  oncreate(vnode) {
    super.oncreate(vnode);
    app.setTitle('XN Chat');
    this.syncScroll();
  }

  onbeforeupdate() {
    if (this.messagePane) {
      this.shouldFollow = this.messagePane.scrollHeight - this.messagePane.scrollTop - this.messagePane.clientHeight < 100;
    }
    return true;
  }

  onupdate() {
    this.syncScroll();
  }

  onremove(vnode) {
    this.alive = false;
    this.clearImage();
    this.imageViewer = null;
    clearTimeout(this.searchTimer);
    this.searchVersion++;
    // Stop treating a background conversation as visible; keep inbox polling alive.
    if (this.chat) this.chat.selectedId = null;
    if (super.onremove) super.onremove(vnode);
  }

  async initialize() {
    this.initializing = true;
    this.localError = '';
    this.chat.clearError();
    try {
      await enableRealtime();
    } catch (error) {
      this.localError = this.errorText(error, '连接未完成，请重试。');
    } finally {
      this.initializing = false;
      if (this.alive) m.redraw();
    }
  }

  errorText(error, fallback) {
    return error && typeof error.message === 'string' ? error.message : fallback;
  }

  async run(action, fallback = '操作未完成，请稍后重试。') {
    if (this.pending || this.sending) return false;
    this.pending = true;
    this.localError = '';
    try {
      await action();
      return true;
    } catch (error) {
      this.localError = this.errorText(error, fallback);
      return false;
    } finally {
      this.pending = false;
      if (this.alive) m.redraw();
    }
  }

  conversations() {
    return this.chat.conversations || [];
  }

  selected() {
    return this.conversations().find((item) => sameId(item.id, this.chat.selectedId));
  }

  title(conversation) {
    return this.chat.getTitle(conversation) || '未命名会话';
  }

  members(conversation) {
    return (conversation && conversation.members) || [];
  }

  ownId() {
    return this.chat.userId || (app.session?.user && app.session?.user.id());
  }

  avatar(member, className = '') {
    const name = (member && member.displayName) || '用户';
    return m('span', { className: `XNC-avatar ${className}`, 'aria-hidden': 'true' },
      member && member.avatarUrl
        ? m('img', { src: member.avatarUrl, alt: '', loading: 'lazy', onerror: (event) => { event.currentTarget.hidden = true; } })
        : null,
      m('span', name.trim().slice(0, 1).toUpperCase() || '人')
    );
  }

  conversationAvatar(conversation) {
    if (conversation.type === 'group') {
      return m('span.XNC-avatar.XNC-avatar--group', { 'aria-hidden': 'true' }, icon('users'));
    }
    return this.avatar(this.members(conversation).find((member) => !sameId(member.id, this.ownId())) || this.members(conversation)[0]);
  }

  async select(conversation) {
    if (this.sending || this.pending) return;
    this.clearImage();
    this.closeImageViewer();
    this.mobileChat = true;
    this.settingsOpen = false;
    this.editTitle = this.title(conversation);
    this.draft = '';
    this.forceScroll = true;
    await this.run(() => this.chat.select(conversation.id), '无法打开会话，请重试。');
  }

  async startCall(conversation, mode) {
    let calls;
    try { calls = getCalls(); } catch (error) { this.localError = this.errorText(error, '请重新打开聊天'); return; }
    if (this.pending || this.sending || !this.chat?.ready || calls.busy || !['idle', 'ended'].includes(calls.phase)) return;
    if (conversation.type === 'group') {
      this.groupCallPicker = { conversationId: conversation.id, mode, ids: [], error: '', previousFocus: document.activeElement };
      return;
    }
    if (conversation.type !== 'direct' || this.members(conversation).length !== 2) return;
    await this.run(() => calls.start(conversation.id, mode), '无法开始通话，请检查麦克风或摄像头权限后重试。');
  }

  closeGroupCallPicker() {
    if (this.pending) return;
    const picker = this.groupCallPicker;
    this.groupCallPicker = null;
    if (picker && picker.previousFocus && picker.previousFocus.isConnected) picker.previousFocus.focus();
  }

  async submitGroupCall() {
    const picker = this.groupCallPicker;
    if (!picker || this.pending || this.sending || !this.chat.ready) return;
    const calls = getCalls();
    if (calls.busy || !['idle', 'ended'].includes(calls.phase)) {
      picker.error = '已有通话正在进行，请先退出当前通话。';
      return;
    }
    const conversation = this.conversations().find((item) => sameId(item.id, picker.conversationId));
    const limit = picker.mode === 'video' ? 3 : 5;
    const members = this.members(conversation).filter((member) => !sameId(member.id, this.ownId()));
    if (!conversation || conversation.type !== 'group' || !picker.ids.length || picker.ids.length > limit || picker.ids.some((id) => !members.some((member) => sameId(member.id, id)))) {
      picker.error = `请从当前群成员中选择 1–${limit} 人。`;
      return;
    }
    picker.error = '';
    const success = await this.run(() => calls.startGroup(conversation.id, picker.mode, picker.ids.slice()), '无法发起群通话，请检查设备权限和成员在线设备。');
    if (success) this.closeGroupCallPicker();
    else picker.error = this.localError;
  }

  renderGroupCallPicker() {
    const picker = this.groupCallPicker;
    const conversation = this.conversations().find((item) => sameId(item.id, picker.conversationId));
    const members = this.members(conversation).filter((member) => !sameId(member.id, this.ownId()));
    const limit = picker.mode === 'video' ? 3 : 5;
    const calls = getCalls();
    const unavailable = !this.chat.ready || this.pending || this.sending || calls.busy || !['idle', 'ended'].includes(calls.phase);
    return m('div.XNC-modalBackdrop.XNC-groupCallBackdrop', { onclick: (event) => { if (event.target === event.currentTarget) this.closeGroupCallPicker(); } }, m('section.XNC-modal.XNC-groupCallPicker', {
      role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'xnc-group-call-title', tabindex: -1,
      oncreate: (vnode) => vnode.dom.focus(),
      onkeydown: (event) => {
        if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); this.closeGroupCallPicker(); }
        if (event.key === 'Tab') {
          const items = Array.from(event.currentTarget.querySelectorAll('button:not(:disabled), input:not(:disabled)'));
          if (!items.length) { event.preventDefault(); return; }
          const first = items[0]; const last = items[items.length - 1];
          if (event.shiftKey && (document.activeElement === first || document.activeElement === event.currentTarget)) { event.preventDefault(); last.focus(); }
          else if (!event.shiftKey && (document.activeElement === last || document.activeElement === event.currentTarget)) { event.preventDefault(); first.focus(); }
        }
      },
    }, [
      m('header.XNC-modalHeader', [m('h2#xnc-group-call-title', `邀请成员进行${picker.mode === 'video' ? '视频' : '语音'}通话`), this.button('关闭通话邀请', 'times', () => this.closeGroupCallPicker(), { disabled: this.pending })]),
      m('p.XNC-groupCallSubtitle', conversation ? this.title(conversation) : '群组已不可用'),
      m('p.XNC-groupCallWarning', `请选择 1–${limit} 位成员（含你最多 ${limit + 1} 人）。P2P 多人连接会增加上行带宽消耗；参与者可能获知彼此的网络 IP 地址。无服务器中继。`),
      m('p.XNC-help', '不会自动选择或邀请任何人；对方需要有活跃设备才能收到邀请，离线或无活跃设备时服务器可能拒绝呼叫。'),
      m('div.XNC-groupCallChoices', members.map((member) => {
        const checked = picker.ids.some((id) => sameId(id, member.id));
        return m('label.XNC-groupCallChoice', { key: member.id }, [
          m('input', { type: 'checkbox', checked, disabled: unavailable || (!checked && picker.ids.length >= limit), onchange: (event) => {
            picker.error = '';
            picker.ids = event.target.checked ? [...picker.ids, member.id].slice(0, limit) : picker.ids.filter((id) => !sameId(id, member.id));
          } }), this.avatar(member), m('span', member.displayName || `用户 ${member.id}`),
        ]);
      })),
      !members.length ? m('p.XNC-help', '当前群组没有可邀请的其他成员。') : null,
      picker.error ? m('p.XNC-modalError', { role: 'alert' }, picker.error) : null,
      m('footer.XNC-modalFooter', [m('span.XNC-help', `已选择 ${picker.ids.length}/${limit} 人`), m('button.XNC-secondary', { type: 'button', disabled: this.pending, onclick: () => this.closeGroupCallPicker() }, '取消'), m('button.XNC-primary', { type: 'button', disabled: unavailable || !picker.ids.length || !conversation, onclick: () => this.submitGroupCall() }, this.pending ? '正在邀请…' : '邀请通话')]),
    ]));
  }

  async send() {
    const text = this.draft.trim();
    if (!text || this.sending || this.pending || this.chat.busy || !this.chat.ready || !this.selected()) return;
    this.sending = true;
    this.localError = '';
    this.forceScroll = true;
    // Clear immediately, but restore the draft if the service rejects the message.
    this.draft = '';
    try {
      await this.chat.send(text);
    } catch (error) {
      if (!this.draft) this.draft = text;
      this.localError = this.errorText(error, '消息未发送，请检查连接后重试。');
    } finally {
      this.sending = false;
      if (this.alive) m.redraw();
    }
  }

  clearImage() {
    if (this.pendingImageUrl) URL.revokeObjectURL(this.pendingImageUrl);
    this.pendingImage = null;
    this.pendingImageUrl = '';
    this.sendOriginal = false;
    if (this.imageInput) this.imageInput.value = '';
  }

  pickImage(event) {
    const file = event.target.files && event.target.files[0];
    event.target.value = '';
    if (this.sending) return;
    this.clearImage();
    if (!file) return;
    if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
      this.localError = '请选择 JPEG、PNG 或 WebP 图片（不支持 GIF、HEIC、SVG）。';
      return;
    }
    if (file.size > 10 * 1024 * 1024) {
      this.localError = '图片不能超过 10 MiB。';
      return;
    }
    try {
      this.pendingImageUrl = URL.createObjectURL(file);
      this.pendingImage = file;
      this.localError = '';
    } catch (error) {
      this.localError = this.errorText(error, '无法预览所选图片，请重新选择。');
    }
  }

  async sendImage() {
    const file = this.pendingImage;
    if (!file || this.sending || this.pending || this.chat.busy || !this.chat.ready || !this.selected()) return;
    this.sending = true;
    this.sendingImage = true;
    this.localError = '';
    this.forceScroll = true;
    try {
      await this.chat.sendImage(file, { sendOriginal: this.sendOriginal === true });
      this.clearImage();
    } catch (error) {
      this.localError = this.errorText(error, '图片未发送，请检查连接后重试。');
    } finally {
      this.sending = false;
      this.sendingImage = false;
      if (this.alive) m.redraw();
    }
  }

  blobUrl(value) {
    return typeof value === 'string' && value.startsWith('blob:') ? value : '';
  }

  async ensureImagePreview(message) {
    const id = idOf(message.id);
    if (message.previewUrl || message.imageError || this.previewRequests.has(id)) return;
    this.previewRequests.add(id);
    try {
      await this.chat.ensurePreview(message.id);
    } catch (error) {
      this.previewErrors.set(id, this.errorText(error, '预览图加载失败。'));
    } finally {
      if (this.alive) m.redraw();
    }
  }

  openImageViewer(message) {
    if (!this.blobUrl(message.previewUrl)) return;
    this.imageViewer = { message, originalUrl: '', loading: false, error: '', previousFocus: document.activeElement };
  }

  closeImageViewer() {
    const viewer = this.imageViewer;
    this.imageViewer = null;
    if (viewer && viewer.previousFocus && viewer.previousFocus.isConnected) viewer.previousFocus.focus();
  }

  async loadViewerOriginal() {
    const viewer = this.imageViewer;
    if (!viewer || viewer.loading || !viewer.message.image || !viewer.message.image.original) return;
    viewer.loading = true;
    viewer.error = '';
    try {
      const result = await this.chat.loadOriginal(viewer.message.id);
      const current = (this.chat.messages || []).find((message) => sameId(message.id, viewer.message.id));
      const url = this.blobUrl(current && current.originalUrl) || this.blobUrl(viewer.message.originalUrl) || this.blobUrl(result);
      if (!url) throw new Error('无法读取原图。');
      viewer.originalUrl = url;
    } catch (error) {
      viewer.error = this.errorText(error, '原图已过期或无法加载。');
    } finally {
      viewer.loading = false;
      if (this.alive) m.redraw();
    }
  }

  renderImage(message) {
    const src = this.blobUrl(message.previewUrl);
    const error = message.imageError || this.previewErrors.get(idOf(message.id));
    return m('div.XNC-imageMessage', { oncreate: () => this.ensureImagePreview(message) }, [
      src ? m('button.XNC-imagePreview', { type: 'button', 'aria-label': '打开图片预览', onclick: () => this.openImageViewer(message) },
        m('img', { src, alt: '聊天图片预览', loading: 'lazy', onload: () => this.syncScroll() }))
        : m('span.XNC-imageStatus', { role: error ? 'alert' : 'status' }, error || '正在加载预览图…'),
      m('span.XNC-imageCaption', message.image && message.image.original ? '图片 · 可查看原图' : '图片 · 未发送原图'),
    ]);
  }

  renderImageViewer() {
    const viewer = this.imageViewer;
    const original = viewer.message.image && viewer.message.image.original;
    return m('div.XNC-modalBackdrop.XNC-imageBackdrop', { onclick: (event) => { if (event.target === event.currentTarget) this.closeImageViewer(); } },
      m('section.XNC-imageViewer', {
        role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'xnc-image-title', tabindex: -1,
        oncreate: (vnode) => { vnode.dom.querySelector('button').focus(); },
        onkeydown: (event) => {
          if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); this.closeImageViewer(); }
          if (event.key === 'Tab') {
            const items = Array.from(event.currentTarget.querySelectorAll('button:not(:disabled)'));
            const first = items[0]; const last = items[items.length - 1];
            if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
            else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
          }
        },
      }, [
        m('header.XNC-imageViewerHeader', [m('h2#xnc-image-title', viewer.originalUrl ? '原图' : '图片预览'), this.button('关闭图片预览', 'times', () => this.closeImageViewer())]),
        m('img.XNC-viewerImage', { src: viewer.originalUrl || this.blobUrl(viewer.message.previewUrl), alt: viewer.originalUrl ? '聊天原图' : '聊天图片预览' }),
        m('footer.XNC-imageViewerFooter', [
          original ? m('button.XNC-secondary', { type: 'button', disabled: viewer.loading || !!viewer.originalUrl, onclick: () => this.loadViewerOriginal() }, viewer.loading ? '正在加载原图…' : viewer.originalUrl ? '已显示原图' : '查看原图') : m('span', '未发送原图，无法查看原图。'),
          viewer.error ? m('p.XNC-modalError', { role: 'alert' }, viewer.error) : null,
        ]),
      ]));
  }

  syncScroll() {
    if (!this.chat) return;
    const messages = this.chat.messages || [];
    const last = messages[messages.length - 1];
    const key = `${this.chat.selectedId || ''}:${messages.length}:${last ? last.id : ''}`;
    if (this.messagePane && (key !== this.lastScrollKey || this.forceScroll)) {
      if (this.shouldFollow || this.forceScroll || this.scrollConversation !== this.chat.selectedId) {
        this.messagePane.scrollTop = this.messagePane.scrollHeight;
      }
      this.scrollConversation = this.chat.selectedId;
      this.lastScrollKey = key;
      this.forceScroll = false;
    }
  }

  openModal(kind) {
    this.modal = kind;
    this.searchQuery = '';
    this.searchResults = [];
    this.chosen = [];
    this.searching = false;
    this.groupTitle = '';
    this.createType = 'direct';
    this.searchVersion++;
    this.previousFocus = typeof document !== 'undefined' ? document.activeElement : null;
  }

  closeModal() {
    if (this.pending) return;
    this.modal = null;
    this.searchVersion++;
    clearTimeout(this.searchTimer);
    if (this.previousFocus && this.previousFocus.isConnected) this.previousFocus.focus();
  }

  search(value) {
    this.searchQuery = value;
    clearTimeout(this.searchTimer);
    const version = ++this.searchVersion;
    this.searchResults = [];
    this.searching = !!value.trim();
    if (!value.trim()) return;
    this.searchTimer = setTimeout(async () => {
      try {
        const results = await this.chat.searchUsers(value.trim());
        if (version !== this.searchVersion || !this.alive) return;
        const existing = this.modal === 'members' ? this.members(this.selected()) : [];
        this.searchResults = (results || []).filter((user) => !sameId(user.id, this.ownId()) && !existing.some((member) => sameId(member.id, user.id)));
      } catch (error) {
        if (version === this.searchVersion) this.localError = this.errorText(error, '搜索失败，请稍后重试。');
      } finally {
        if (version === this.searchVersion) this.searching = false;
        if (this.alive) m.redraw();
      }
    }, 280);
  }

  toggleUser(user) {
    const found = this.chosen.some((item) => sameId(item.id, user.id));
    if (found) this.chosen = this.chosen.filter((item) => !sameId(item.id, user.id));
    else this.chosen = this.modal === 'create' && this.createType === 'direct' ? [user] : [...this.chosen, user];
  }

  async submitModal() {
    if (!this.chosen.length) return;
    if (this.modal === 'create' && this.createType === 'group' && !this.groupTitle.trim()) return;
    const kind = this.modal;
    const ids = this.chosen.map((user) => user.id);
    const selected = this.selected();
    const success = await this.run(() => kind === 'members'
      ? this.chat.updateGroup(selected.id, { addMemberIds: ids })
      : this.chat.create({ type: this.createType, title: this.createType === 'group' ? this.groupTitle.trim() : '', memberIds: ids }));
    if (success) {
      this.closeModal();
      this.clearImage();
      this.closeImageViewer();
      this.mobileChat = true;
      this.forceScroll = true;
    }
  }

  date(value) {
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? null : date;
  }

  dayLabel(value) {
    const date = this.date(value);
    if (!date) return '时间未知';
    const today = new Date();
    const yesterday = new Date(today.getFullYear(), today.getMonth(), today.getDate() - 1);
    if (date.toDateString() === today.toDateString()) return '今天';
    if (date.toDateString() === yesterday.toDateString()) return '昨天';
    return date.toLocaleDateString('zh-CN', { year: 'numeric', month: 'long', day: 'numeric' });
  }

  timeLabel(value) {
    const date = this.date(value);
    return date ? date.toLocaleTimeString('zh-CN', { hour: '2-digit', minute: '2-digit', hour12: false }) : '';
  }

  button(label, name, onclick, attrs = {}) {
    return m('button.XNC-iconButton', { type: 'button', title: label, 'aria-label': label, onclick, ...attrs }, icon(name));
  }

  view() {
    if (this.chat && peekChat() !== this.chat) this.chat = null;
    if (!this.chat) {
      return m('div.XNC-page', m('div.XNC-shell.XNC-shell--guest', m('main.XNC-welcome', [
        m('div.XNC-welcomeMark', { 'aria-hidden': 'true' }, [m('span', 'XN'), m('i')]),
        m('div.XNC-eyebrow', 'WELCOME TO XN CHAT'),
        m('h1', '登录，开启你的社区对话'),
        m('p', '使用社区账号登录后，即可发起私信或群组交流。'),
        m('button.XNC-primary', { type: 'button', onclick: () => app.modal?.show?.(LogInModal) }, [icon('sign-in-alt'), '登录社区账号']),
        m('div.XNC-welcomeNote', '消息在设备端加密，服务器限时中转密文；加密实现尚未经过独立安全审计。'),
      ])));
    }
    const selected = this.selected();
    const totalUnread = Object.values(this.chat.unread || {}).reduce((sum, value) => sum + (Number(value) || 0), 0);
    const error = this.localError || this.chat.error;
    return m('div.XNC-page', { className: this.mobileChat && selected ? 'XNC-page--conversation' : '' }, [
      m('div.XNC-shell', [
        m('nav.XNC-rail', { 'aria-label': '聊天导航' }, [
          m('div.XNC-brand', { title: 'XN Chat', 'aria-label': 'XN Chat' }, [m('span', 'XN'), m('span.XNC-brandDot')]),
          this.button('会话列表', 'comment-dots', () => { this.mobileChat = false; this.settingsOpen = false; }, { className: 'XNC-iconButton XNC-railActive', 'aria-current': 'page' }),
          this.button('好友：搜索与申请', 'user-friends', () => m.route.set(app.route('xnFriends'))),
          m('span.XNC-railSpacer'),
          this.button('本地记录与隐私', 'shield-alt', () => { this.settingsOpen = !this.settingsOpen; }, { 'aria-expanded': this.settingsOpen }),
          m('span.XNC-railUser', { title: '当前账号' }, this.avatar({ displayName: app.session?.user ? app.session?.user.displayName() : '我', avatarUrl: app.session?.user ? app.session?.user.avatarUrl() : null })),
        ]),
        m('aside.XNC-sidebar', { 'aria-label': '会话列表' }, [
          m('header.XNC-sidebarHeader', [
            m('div', [m('div.XNC-eyebrow', '让交流，更近一点'), m('h1', ['XN Chat', totalUnread > 0 ? m('span.XNC-totalBadge', totalUnread > 99 ? '99+' : totalUnread) : null])]),
            this.button('发起会话', 'plus', () => this.openModal('create'), { disabled: !this.chat.ready, className: 'XNC-iconButton XNC-newButton' }),
          ]),
          m('label.XNC-search', [icon('search'), m('input', { type: 'search', placeholder: '搜索会话', 'aria-label': '搜索会话标题', value: this.filter, oninput: (event) => { this.filter = event.target.value; } })]),
          m('div.XNC-listCaption', [m('span', '消息'), this.button('刷新消息', 'sync-alt', () => this.run(() => this.chat.refresh()), { disabled: this.pending || this.chat.busy || !this.chat.ready })]),
          this.initializing ? m('div.XNC-listNotice', { role: 'status' }, [m('span.XNC-spinner'), '正在连接会话…']) : null,
          !this.initializing && !this.chat.ready ? m('div.XNC-listNotice', [m('p', '暂时无法连接'), m('button.XNC-secondary', { type: 'button', onclick: () => this.initialize() }, '重新连接')]) : null,
          m('div.XNC-conversationList', this.conversations().filter((conversation) => this.title(conversation).toLocaleLowerCase().includes(this.filter.toLocaleLowerCase())).map((conversation) => {
            const unread = (this.chat.unread || {})[conversation.id] || 0;
            return m('button.XNC-conversation', { key: conversation.id, type: 'button', className: sameId(conversation.id, this.chat.selectedId) ? 'is-active' : '', onclick: () => this.select(conversation), 'aria-current': sameId(conversation.id, this.chat.selectedId) ? 'true' : undefined }, [
              this.conversationAvatar(conversation),
              m('span.XNC-conversationCopy', [m('span.XNC-conversationTitle', this.title(conversation)), m('span.XNC-conversationMeta', conversation.type === 'group' ? `${this.members(conversation).length} 位成员 · 群聊` : '私信 · 图文会话')]),
              unread > 0 ? m('span.XNC-unread', { 'aria-label': `${unread} 条未读消息` }, unread > 99 ? '99+' : unread) : null,
            ]);
          })),
          this.chat.ready && !this.conversations().length ? m('div.XNC-listNotice', [icon('comments'), m('p', '还没有会话'), m('span', '点击右上角 ＋，开始第一次交流')]) : null,
          this.filter && !this.conversations().some((conversation) => this.title(conversation).toLocaleLowerCase().includes(this.filter.toLocaleLowerCase())) ? m('div.XNC-listNotice', '没有找到匹配的会话') : null,
          m('footer.XNC-sidebarFooter', [m('span.XNC-statusDot'), '图文交流 · 简单而专注']),
        ]),
        m('main.XNC-main', [
          error ? m('div.XNC-error', { role: 'alert' }, [icon('exclamation-circle'), m('span', error), this.button('关闭错误提示', 'times', () => { this.localError = ''; this.chat.clearError(); })]) : null,
          selected ? this.renderChat(selected) : this.renderWelcome(),
          this.settingsOpen ? this.renderSettings(selected) : null,
        ]),
      ]),
      this.modal ? this.renderModal() : null,
      this.imageViewer ? this.renderImageViewer() : null,
      this.groupCallPicker ? this.renderGroupCallPicker() : null,
    ]);
  }

  renderWelcome() {
    return m('section.XNC-welcome', [
      m('div.XNC-welcomeMark', { 'aria-hidden': 'true' }, [m('span', 'XN'), m('i')]),
      m('div.XNC-eyebrow', 'YOUR SPACE TO CONNECT'),
      m('h2', '每一次交流，都值得认真对待'),
      m('p', '选择左侧会话，或与社区里的朋友开启新对话。'),
      m('button.XNC-primary', { type: 'button', disabled: !this.chat.ready, onclick: () => this.openModal('create') }, [icon('plus'), '发起新会话']),
      m('div.XNC-welcomeNote', [icon('shield-alt'), '消息在设备端加密，服务器限时中转密文；加密实现尚未经过独立安全审计。']),
    ]);
  }

  renderChat(conversation) {
    const messages = (this.chat.messages || []).filter((message) => sameId(message.conversationId, conversation.id));
    const canCall = conversation.type === 'group' || (conversation.type === 'direct' && this.members(conversation).length === 2);
    const calls = getCalls();
    const callDisabled = !this.chat.ready || this.pending || this.sending || (calls && (calls.busy || !['idle', 'ended'].includes(calls.phase)));
    let previousDay = '';
    return [
      m('header.XNC-chatHeader', [
        this.button('返回会话列表', 'chevron-left', () => { this.mobileChat = false; }, { className: 'XNC-iconButton XNC-mobileBack' }),
        this.conversationAvatar(conversation),
        m('div.XNC-chatHeading', [m('h2', this.title(conversation)), m('span', conversation.type === 'group' ? `${this.members(conversation).length} 位成员 · 群组会话` : '私信会话 · 支持图文')]),
        canCall ? m('div.XNC-callLaunch', [
          this.button('发起语音通话', 'phone', () => this.startCall(conversation, 'audio'), { disabled: callDisabled }),
          this.button('发起视频通话', 'video', () => this.startCall(conversation, 'video'), { disabled: callDisabled }),
        ]) : null,
        this.button('会话设置', 'ellipsis-h', () => { this.settingsOpen = !this.settingsOpen; this.editTitle = this.title(conversation); }, { 'aria-expanded': this.settingsOpen }),
      ]),
      m('div.XNC-messages', { role: 'log', 'aria-label': '聊天消息', 'aria-live': 'polite', 'aria-relevant': 'additions', oncreate: (vnode) => { this.messagePane = vnode.dom; this.forceScroll = true; }, onremove: () => { this.messagePane = null; } }, [
        m('div.XNC-historyNotice', [icon('lock'), '记录保存在本机浏览器，清理站点数据可能导致丢失']),
        !messages.length ? m('div.XNC-chatEmpty', [icon('comment'), m('p', this.chat.busy ? '正在读取消息…' : '从一句「你好」开始吧'), m('span', '这里还没有聊天记录')]) : null,
        m('div.XNC-messageItems', messages.map((message) => {
          const day = this.dayLabel(message.createdAt);
          const separator = day !== previousDay ? m('div.XNC-day', m('span', day)) : null;
          previousDay = day;
          const own = sameId(message.senderId, this.ownId());
          const sender = this.members(conversation).find((member) => sameId(member.id, message.senderId)) || { displayName: own ? '我' : '用户' };
          return m('div.XNC-messageBlock', { key: message.id }, [separator,
            m('div.XNC-message', { className: own ? 'is-own' : '' }, [
              this.avatar(sender),
              m('div.XNC-messageBody', [
                !own && conversation.type === 'group' ? m('span.XNC-sender', sender.displayName) : null,
                message.type === 'image' ? this.renderImage(message) : m('div.XNC-bubble', message.text),
                m('div.XNC-messageMeta', [m('time', { datetime: this.date(message.createdAt) ? this.date(message.createdAt).toISOString() : undefined }, this.timeLabel(message.createdAt)), own ? m('span', { className: message.status === 'failed' ? 'XNC-failed' : '', title: message.status === 'sent' ? '服务器已接受密文，不代表对方已收到或已读；暂不提供送达或已读回执。' : undefined }, message.status === 'sending' ? '发送中' : message.status === 'failed' ? '发送失败' : '已提交') : null]),
              ]),
            ]),
          ]);
        })),
      ]),
      m('form.XNC-composer', { onsubmit: (event) => { event.preventDefault(); this.send(); } }, [
        m('div.XNC-composerLabel', [icon('pen'), m('span', '图文消息'), m('span.XNC-composerScope', '文字与图片分别发送')]),
        m('div.XNC-imagePicker', [
          m('button.XNC-secondary', { type: 'button', disabled: this.sending || this.pending || this.chat.busy || !this.chat.ready, onclick: () => this.imageInput && this.imageInput.click() }, [icon('image'), '选择图片']),
          m('input.XNC-fileInput', { type: 'file', accept: 'image/jpeg,image/png,image/webp', 'aria-label': '选择图片（JPEG、PNG、WebP，最大 10 MiB）', disabled: this.sending, oncreate: (vnode) => { this.imageInput = vnode.dom; }, onremove: () => { this.imageInput = null; }, onchange: (event) => this.pickImage(event) }),
          m('span', 'JPEG / PNG / WebP · 最大 10 MiB'),
        ]),
        this.pendingImage ? m('div.XNC-pendingImage', [
          m('img', { src: this.pendingImageUrl, alt: '待发送图片预览' }),
          m('div.XNC-pendingImageDetails', [
            m('span.XNC-pendingImageName', this.pendingImage.name),
            m('span', `${(this.pendingImage.size / 1024 / 1024).toFixed(2)} MiB`),
            m('label.XNC-originalOption', [m('input', { type: 'checkbox', checked: this.sendOriginal, disabled: this.sending, 'aria-describedby': 'xnc-original-help', onchange: (event) => { this.sendOriginal = event.target.checked; } }), '原图']),
            m('p#xnc-original-help', '不勾选时只上传压缩预览图，不上传原图，接收方无法查看原图。'),
          ]),
          this.button('取消图片选择', 'times', () => this.clearImage(), { disabled: this.sending }),
          m('button.XNC-primary', { type: 'button', disabled: this.sending || this.pending || this.chat.busy || !this.chat.ready, onclick: () => this.sendImage() }, this.sendingImage ? '正在压缩 / 传输…' : '发送图片'),
        ]) : null,
        this.sendingImage ? m('p.XNC-imageBusy', { role: 'status' }, [m('span.XNC-spinner'), '正在压缩、加密并传输图片，请稍候…']) : null,
        m('textarea', { 'aria-label': '输入消息', placeholder: '写点什么，让对话继续…', value: this.draft, rows: 3, disabled: !this.chat.ready, oninput: (event) => { this.draft = event.target.value; }, oncompositionstart: () => { this.composing = true; }, oncompositionend: () => { this.composing = false; }, onkeydown: (event) => { if (event.key === 'Enter' && !event.shiftKey && !event.isComposing && !this.composing && event.keyCode !== 229) { event.preventDefault(); this.send(); } } }),
        m('div.XNC-composerBottom', [m('span', 'Enter 发送 · Shift + Enter 换行'), m('button.XNC-primary.XNC-send', { type: 'submit', disabled: !this.draft.trim() || this.sending || this.pending || this.chat.busy || !this.chat.ready }, [this.sending ? '发送中…' : '发送', icon('arrow-up')])]),
      ]),
    ];
  }

  renderSettings(conversation) {
    const owner = conversation && conversation.type === 'group' && sameId(conversation.ownerId, this.ownId());
    return m('section.XNC-settings', { 'aria-label': '会话与记录设置' }, [
      m('header', [m('h2', '会话与记录'), this.button('关闭设置', 'times', () => { this.settingsOpen = false; })]),
      m('div.XNC-settingsScroll', [
        conversation ? m('section.XNC-settingSection', [
          m('h3', conversation.type === 'group' ? '群组信息' : '会话成员'),
          owner ? m('form.XNC-rename', { onsubmit: (event) => { event.preventDefault(); const title = (this.editTitle || '').trim(); if (title) this.run(() => this.chat.updateGroup(conversation.id, { title })); } }, [
            m('label', { for: 'xnc-group-title' }, '群组名称'),
            m('input#xnc-group-title', { value: this.editTitle == null ? this.title(conversation) : this.editTitle, maxlength: 100, oninput: (event) => { this.editTitle = event.target.value; } }),
            m('button.XNC-secondary', { type: 'submit', disabled: this.pending || !(this.editTitle || '').trim() }, '保存名称'),
          ]) : null,
          m('div.XNC-memberList', this.members(conversation).map((member) => m('div.XNC-member', { key: member.id }, [this.avatar(member), m('span.XNC-memberName', member.displayName || '用户'), sameId(member.id, conversation.ownerId) ? m('span.XNC-owner', '群主') : null, owner && !sameId(member.id, this.ownId()) ? this.button(`移除 ${member.displayName || '成员'}`, 'minus', () => { if (window.confirm(`确定将「${member.displayName || '该成员'}」移出群组？`)) this.run(() => this.chat.updateGroup(conversation.id, { removeMemberIds: [member.id] })); }, { disabled: this.pending }) : null]))),
          owner ? m('button.XNC-secondary.XNC-fullWidth', { type: 'button', onclick: () => this.openModal('members'), disabled: this.pending }, [icon('user-plus'), '添加成员']) : null,
          conversation.type === 'group' && !owner ? m('p.XNC-help', '仅群主可以更名、添加或移除成员。') : null,
        ]) : null,
        m('section.XNC-settingSection', [m('h3', '本地聊天记录'), m('p.XNC-help', '记录保存在当前设备的浏览器中，不会自动跨设备同步。导出的 JSON 包含明文聊天内容和图片密钥，但不包含图片文件本身；图片已过期时无法仅靠此备份恢复。请妥善保管，切勿上传或分享给不可信的人。'),
          m('button.XNC-settingAction', { type: 'button', onclick: () => this.run(() => this.chat.exportHistory()), disabled: this.pending }, [icon('download'), '导出记录', icon('chevron-right')]),
          m('button.XNC-settingAction', { type: 'button', onclick: () => this.importInput && this.importInput.click(), disabled: this.pending }, [icon('upload'), '导入记录', icon('chevron-right')]),
          m('input.XNC-fileInput', { type: 'file', accept: '.json,application/json', 'aria-label': '选择聊天记录 JSON 文件', tabindex: -1, oncreate: (vnode) => { this.importInput = vnode.dom; }, onchange: (event) => { const file = event.target.files && event.target.files[0]; if (file && window.confirm('导入文件将更新本机聊天记录。请仅导入可信的 XN Chat 备份，是否继续？')) this.run(() => this.chat.importHistory(file)); event.target.value = ''; } }),
          m('button.XNC-settingAction.XNC-danger', { type: 'button', disabled: this.pending, onclick: () => { if (window.confirm('确定清空本机的全部聊天记录？此操作不可撤销，也不会删除其他设备上的记录。建议先导出备份。')) this.run(() => this.chat.clearHistory()); } }, [icon('trash-alt'), '清空本机记录']),
        ]),
        m('section.XNC-settingSection', [m('h3', '隐私与保留'), m('p.XNC-help', '消息在设备端加密，服务器限时中转密文；加密实现尚未经过独立安全审计。请勿发送密码、支付信息或其他敏感内容。密文中转的具体保留期限以站点政策为准。'), m('div.XNC-storageStatus', [icon('database'), this.chat.persistence ? '已启用持久存储保护' : '浏览器可能自动回收本机记录']), !this.chat.persistence ? m('button.XNC-secondary.XNC-fullWidth', { type: 'button', onclick: () => this.run(() => this.chat.requestPersistence()), disabled: this.pending }, '请求保留本机记录') : null, m('p.XNC-help', '持久存储不能替代备份；退出无痕模式或清理浏览器数据仍可能丢失记录。')]),
      ]),
    ]);
  }

  renderModal() {
    const adding = this.modal === 'members';
    const enabled = this.chosen.length > 0 && (adding || this.createType !== 'group' || !!this.groupTitle.trim());
    return m('div.XNC-modalBackdrop', { onclick: (event) => { if (event.target === event.currentTarget) this.closeModal(); } }, m('section.XNC-modal', {
      role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'xnc-modal-title', tabindex: -1,
      oncreate: (vnode) => { const input = vnode.dom.querySelector('input'); (input || vnode.dom).focus(); },
      onkeydown: (event) => {
        if (event.key === 'Escape') { event.preventDefault(); this.closeModal(); }
        if (event.key === 'Tab') {
          const items = Array.from(event.currentTarget.querySelectorAll('button:not(:disabled), input:not(:disabled), [tabindex="0"]'));
          if (!items.length) return;
          const first = items[0]; const last = items[items.length - 1];
          if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
          else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
        }
      },
    }, [
      m('header.XNC-modalHeader', [m('div', [m('div.XNC-eyebrow', 'XN CHAT'), m('h2#xnc-modal-title', adding ? '添加群组成员' : '开启新的交流')]), this.button('关闭对话框', 'times', () => this.closeModal(), { disabled: this.pending })]),
      !adding ? m('div.XNC-typePicker', { role: 'group', 'aria-label': '会话类型' }, [
        m('button', { type: 'button', className: this.createType === 'direct' ? 'is-active' : '', 'aria-pressed': this.createType === 'direct', onclick: () => { this.createType = 'direct'; this.chosen = this.chosen.slice(0, 1); } }, [icon('user'), '私信']),
        m('button', { type: 'button', className: this.createType === 'group' ? 'is-active' : '', 'aria-pressed': this.createType === 'group', onclick: () => { this.createType = 'group'; } }, [icon('users'), '群组']),
      ]) : null,
      !adding && this.createType === 'group' ? m('label.XNC-field', [m('span', '群组名称'), m('input', { placeholder: '给这个小圈子起个名字', value: this.groupTitle, maxlength: 100, oninput: (event) => { this.groupTitle = event.target.value; } })]) : null,
      m('label.XNC-field', [m('span', adding ? '搜索要添加的成员' : '搜索社区用户'), m('div.XNC-search', [icon('search'), m('input', { type: 'search', placeholder: '输入用户名开始搜索', value: this.searchQuery, oninput: (event) => this.search(event.target.value) })])]),
      this.chosen.length ? m('div.XNC-chosen', this.chosen.map((user) => m('button', { type: 'button', key: user.id, onclick: () => this.toggleUser(user), 'aria-label': `取消选择 ${user.displayName}` }, [user.displayName || '用户', icon('times')]))) : null,
      m('div.XNC-userResults', { 'aria-label': '用户搜索结果', 'aria-busy': this.searching }, [
        this.searching ? m('p.XNC-help', { role: 'status' }, '正在搜索…') : null,
        !this.searching && !this.searchQuery.trim() ? m('div.XNC-searchHint', [icon('user-friends'), m('p', '找到想聊的人，让连接从这里开始')]) : null,
        !this.searching && this.searchQuery.trim() && !this.searchResults.length ? m('p.XNC-help', '没有找到可添加的用户，请换个关键词。') : null,
        m('div', this.searchResults.map((user) => { const chosen = this.chosen.some((item) => sameId(item.id, user.id)); return m('button.XNC-userResult', { key: user.id, type: 'button', 'aria-pressed': chosen, onclick: () => this.toggleUser(user) }, [this.avatar(user), m('span', user.displayName || '用户'), m('span.XNC-check', { className: chosen ? 'is-checked' : '' }, chosen ? icon('check') : null)]); })), 
      ]),
      this.localError || this.chat.error ? m('p.XNC-modalError', { role: 'alert' }, this.localError || this.chat.error) : null,
      m('footer.XNC-modalFooter', [m('span.XNC-help', `已选择 ${this.chosen.length} 人`), m('button.XNC-secondary', { type: 'button', onclick: () => this.closeModal(), disabled: this.pending }, '取消'), m('button.XNC-primary', { type: 'button', disabled: !enabled || this.pending, onclick: () => this.submitModal() }, this.pending ? '请稍候…' : adding ? '添加成员' : '开始聊天')]),
    ]));
  }
}
