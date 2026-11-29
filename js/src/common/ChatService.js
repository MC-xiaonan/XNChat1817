import { LocalStore } from './storage.js';
import { prepareImage, encryptImage, decryptImage, validateImage } from './images.js';
import { generateIdentity, encryptFor, decryptEnvelope, publicIdentity } from './crypto.js';

export class ChatService {
  constructor({ userId, scope, request, onChange = () => {}, isAuthenticated = () => true }) {
    this.userId = String(userId); this.request = request; this.onChange = onChange;
    this.isAuthenticated = isAuthenticated;
    this.store = new LocalStore(scope); this.ready = false; this.error = ''; this.busy = false;
    this.conversations = []; this.messages = []; this.unread = {}; this.selectedId = null;
    this.generation = 0; this.stopped = false; this.deviceId = ''; this.persistence = false; this.polling = false;
    this.imageUrls = new Map(); this.imageLoads = new Map();
  }
  changed() { this.onChange(); }
  clearError() { this.error = ''; this.changed(); }
  async init() {
    if (this.ready) return;
    if (this.initializing) return this.initializing;
    this.stopped = false;
    const generation = this.generation;
    this.initializing = this.initialize(generation).catch(error => { this.error = error.message; this.changed(); throw error; }).finally(() => { this.initializing = null; });
    return this.initializing;
  }
  assertActive(generation) {
    if (this.stopped || generation !== this.generation || !this.isAuthenticated()) throw new Error('聊天初始化已取消，请重新打开聊天');
  }
  async initialize(generation) {
    if (!globalThis.crypto?.subtle || !globalThis.indexedDB || !globalThis.TextEncoder || !globalThis.TextDecoder || !globalThis.crypto.randomUUID) throw new Error('需要 HTTPS 和支持本地数据库的现代浏览器');
    await this.store.open(); this.assertActive(generation);
    const bootstrap = await this.request('GET', '/bootstrap');
    this.assertActive(generation); this.limits = bootstrap.limits;
    let identity = await this.store.getMeta('identity');
    if (!identity) {
      identity = { ...await generateIdentity(), id: crypto.randomUUID() };
      await this.store.setMeta('identity', identity);
    }
    this.assertActive(generation); this.identity = identity; this.deviceId = identity.id;
    await this.request('POST', '/devices', { id: this.deviceId, label: '网页浏览器', publicKey: identity.publicKey });
    this.unread = await this.store.getMeta('unread') || {};
    this.persistence = !!(await globalThis.navigator?.storage?.persisted?.());
    this.assertActive(generation); await this.refresh(); this.assertActive(generation); this.ready = true; this.changed();
    this.schedule(0);
  }
  schedule(delay = 3000) {
    clearTimeout(this.timer);
    if (this.stopped) return;
    const generation = this.generation;
    this.timer = setTimeout(async () => {
      if (!this.isAuthenticated()) { this.stop(); return; }
      try { await this.receive(); this.failures = 0; }
      catch (error) { this.failures = (this.failures || 0) + 1; this.error = error.message; this.changed(); }
      if (this.stopped || generation !== this.generation || !this.isAuthenticated()) return;
      this.schedule(Math.min(60000, 3000 * 2 ** Math.min(this.failures || 0, 4)));
    }, delay);
  }
  stop() {
    this.stopped = true; this.generation++; clearTimeout(this.timer); this.ready = false;
    for (const url of this.imageUrls.values()) URL.revokeObjectURL(url);
    this.imageUrls.clear();
  }
  async refresh() {
    const response = await this.request('GET', '/conversations');
    this.conversations = response.conversations.map(c => ({ ...c, id: String(c.id), ownerId: String(c.ownerId), members: c.members.map(u => ({ ...u, id: String(u.id) })) }));
    this.changed();
  }
  async select(id) {
    this.selectedId = String(id);
    this.unread[this.selectedId] = 0;
    await this.store.setMeta('unread', this.unread);
    const messages = await this.store.messages(this.selectedId);
    // A second selection may have happened while IndexedDB was reading.
    if (this.selectedId === String(id)) this.messages = messages.sort((a, b) => a.createdAt.localeCompare(b.createdAt) || a.id.localeCompare(b.id)).map(message => {
      if (message.image) {
        message.previewUrl = this.imageUrls.get(message.image.preview.id);
        message.originalUrl = this.imageUrls.get(message.image.original?.id);
      }
      return message;
    });
    this.changed();
  }
  getTitle(conversation) {
    if (conversation.type === 'group') return conversation.title || '群聊';
    return conversation.members.filter(u => String(u.id) !== this.userId).map(u => u.displayName).join('、') || '私聊';
  }
  async searchUsers(q) { return (await this.request('GET', '/users?q=' + encodeURIComponent(q))).users; }
  async create(input) {
    const { conversation } = await this.request('POST', '/conversations', input);
    await this.refresh(); await this.select(conversation.id);
  }
  async updateGroup(id, changes) {
    await this.request('PATCH', `/conversations/${encodeURIComponent(id)}`, changes);
    await this.refresh();
  }
  async pinKey(deviceId, publicKey) {
    const identity = publicIdentity(publicKey);
    const old = await this.store.getMeta(`peer:${deviceId}`);
    if (old && old !== identity) throw new Error('检测到设备密钥变化，已阻止消息传输。请通过可信渠道核实。');
    if (!old) await this.store.setMeta(`peer:${deviceId}`, identity);
  }
  async send(text) { return this.sendPayload(text); }
  async sendImage(file, { sendOriginal = false } = {}) {
    if (typeof sendOriginal !== 'boolean') throw new Error('原图选项必须是布尔值');
    return this.sendPayload('', { file, sendOriginal });
  }
  async sendPayload(text, imageInput = null) {
    if (this.busy) throw new Error('上一条消息仍在发送');
    if (!this.selectedId || (!imageInput && !text.trim())) return;
    if (text.length > 16000) throw new Error('消息不能超过 16000 个字符');
    const conversationId = this.selectedId;
    this.busy = true; this.changed();
    let message;
    try {
      const { devices } = await this.request('GET', `/conversations/${encodeURIComponent(conversationId)}/devices`);
      const recipients = devices.filter(d => d.id !== this.deviceId);
      const conversation = this.conversations.find(c => c.id === conversationId);
      if (!conversation) throw new Error('会话不可用，请刷新');
      const withoutDevice = conversation.members.filter(u => u.id !== this.userId && !devices.some(d => String(d.userId) === u.id));
      if (withoutDevice.length) throw new Error(`${withoutDevice.map(u => u.displayName).join('、')} 尚未启用聊天设备，暂时无法可靠投递`);
      if (!recipients.length) throw new Error('对方尚未启用聊天设备，请先让对方打开聊天页面');
      const id = crypto.randomUUID();
      const createdAt = new Date().toISOString();
      const context = { messageId: id, conversationId, senderId: this.userId, senderDeviceId: this.deviceId };
      let image = null;
      const assets = [];
      if (imageInput) {
        const prepared = await prepareImage(imageInput.file);
        assets.push({ ...await encryptImage(prepared.preview, conversationId, 'preview', prepared.previewDimensions), blob: prepared.preview });
        if (imageInput.sendOriginal) assets.push({ ...await encryptImage(imageInput.file, conversationId, 'original', prepared.originalDimensions), blob: imageInput.file });
        image = { preview: assets[0].descriptor, original: assets[1]?.descriptor || null, sendOriginal: imageInput.sendOriginal };
        validateImage(image);
        for (const asset of assets) {
          // Commit local pixels before any network upload; keys travel only inside encrypted messages.
          await this.store.putImage(asset.descriptor.id, asset.blob);
          await this.request('POST', '/attachments', { ...asset.upload, senderDeviceId: this.deviceId });
        }
      }
      const payload = { version: 1, type: image ? 'image' : 'text', text, createdAt, ...(image ? { image } : {}) };
      const envelopes = [];
      for (const recipient of recipients) {
        await this.pinKey(recipient.id, recipient.publicKey);
        const envelope = await encryptFor(this.identity, recipient, context, payload);
        if (envelope.ciphertext.length * 3 / 4 > (this.limits.maxMessageBytes || 65536)) throw new Error('消息加密后超出大小限制');
        envelopes.push(envelope);
      }
      message = { id, conversationId, senderId: this.userId, text, createdAt, type: payload.type, ...(image ? { image } : {}), status: 'sending' };
      // Save locally before network delivery; never acknowledge local writes early.
      await this.store.putMessage(message);
      if (this.selectedId === conversationId) await this.select(conversationId);
      await this.request('POST', '/messages', { id, conversationId, senderDeviceId: this.deviceId, envelopes, attachmentIds: assets.map(a => a.descriptor.id), sendOriginal: !!image?.sendOriginal });
      message.status = 'sent'; await this.store.putMessage(message);
    } catch (error) {
      if (message) { message.status = 'failed'; await this.store.putMessage(message); }
      this.error = error.message; throw error;
    } finally {
      this.busy = false;
      if (this.selectedId === conversationId) await this.select(conversationId);
      this.changed();
    }
  }
  async receive() {
    if (this.polling) return;
    this.polling = true;
    try {
      const { messages } = await this.request('GET', '/inbox?deviceId=' + encodeURIComponent(this.deviceId));
      const acknowledgements = [];
      let messageError;
      for (const envelope of messages) {
        try {
        await this.pinKey(envelope.senderDeviceId, envelope.senderPublicKey);
        const payload = await decryptEnvelope(this.identity, this.deviceId, envelope);
        const existing = await this.store.getMessage(envelope.messageId);
        const conversationId = String(envelope.conversationId);
        if (!existing) {
          await this.store.putMessage({ id: envelope.messageId, conversationId, senderId: String(envelope.senderId), text: payload.text, type: payload.type || 'text', ...(payload.type === 'image' ? { image: payload.image } : {}), createdAt: envelope.createdAt, status: 'received' });
          if (String(envelope.senderId) !== this.userId && this.selectedId !== conversationId) {
            this.unread[conversationId] = (this.unread[conversationId] || 0) + 1;
            await this.store.setMeta('unread', this.unread);
          }
        }
        if (payload.type === 'image') {
          // Preview only: original must never be fetched by inbox processing.
          try { await this.ensurePreview(envelope.messageId); }
          catch (_) { /* Keep the descriptor so the UI can show/retry expired or failed images. */ }
        }
        // ACK only after the local transaction has completed successfully.
        acknowledgements.push(envelope.id);
        } catch (error) { messageError = error; }
      }
      if (acknowledgements.length) {
        await this.request('POST', '/ack', { deviceId: this.deviceId, deliveryIds: acknowledgements });
        await this.refresh();
        if (this.selectedId) await this.select(this.selectedId);
      }
      this.changed();
      if (messageError) throw messageError;
    } finally { this.polling = false; }
  }
  ensurePreview(messageId) { return this.loadImage(messageId, 'preview'); }
  loadOriginal(messageId) { return this.loadImage(messageId, 'original'); }
  async loadImage(messageId, variant) {
    const token = `${messageId}:${variant}`;
    if (this.imageLoads.has(token)) return this.imageLoads.get(token);
    const task = this.fetchImage(messageId, variant).finally(() => this.imageLoads.delete(token));
    this.imageLoads.set(token, task);
    return task;
  }
  async fetchImage(messageId, variant) {
    const message = await this.store.getMessage(messageId);
    if (!message || message.type !== 'image') throw new Error('图片消息不可用');
    validateImage(message.image);
    const descriptor = message.image[variant];
    if (!descriptor) throw new Error('发送方未发送原图，无法获取');
    const field = variant === 'preview' ? 'previewUrl' : 'originalUrl';
    try {
      let blob = await this.store.getImage(descriptor.id);
      if (!blob) {
        const { attachment } = await this.request('GET', `/attachments/${descriptor.id}?deviceId=${encodeURIComponent(this.deviceId)}`);
        blob = await decryptImage(attachment, descriptor, message.conversationId, variant);
        await this.store.putImage(descriptor.id, blob);
      }
      // Retry-safe: if ACK failed previously, local pixels remain available.
      try { await this.request('POST', `/attachments/${descriptor.id}/ack`, { deviceId: this.deviceId }); }
      catch (_) { /* Cleanup TTL is the fallback; do not hide a successfully saved local image. */ }
      let url = this.imageUrls.get(descriptor.id);
      if (!url) { url = URL.createObjectURL(blob); this.imageUrls.set(descriptor.id, url); }
      const current = this.messages.find(m => m.id === messageId);
      if (current) { current[field] = url; if (variant === 'preview') current.imageError = ''; }
      this.changed(); return url;
    } catch (error) {
      const current = this.messages.find(m => m.id === messageId);
      if (current && variant === 'preview') current.imageError = '图片不可用，可能已过期或无访问权限：' + error.message;
      this.changed(); throw error;
    }
  }
  async requestPersistence() {
    this.persistence = !!(await globalThis.navigator?.storage?.persist?.()); this.changed();
  }
  async exportHistory() {
    const payload = { format: 'xn-chat-history', version: 1, userId: this.userId, exportedAt: new Date().toISOString(), messages: await this.store.allMessages() };
    const url = URL.createObjectURL(new Blob([JSON.stringify(payload)], { type: 'application/json' }));
    const a = document.createElement('a'); a.href = url; a.download = `xn-chat-${new Date().toISOString().slice(0, 10)}.json`; a.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }
  async importHistory(file) {
    if (file.size > 50 * 1024 * 1024) throw new Error('导入文件不能超过 50 MB');
    const data = JSON.parse(await file.text());
    if (data.format !== 'xn-chat-history' || data.version !== 1 || String(data.userId) !== this.userId || !Array.isArray(data.messages) || data.messages.length > 100000) throw new Error('不是当前账号的有效聊天记录');
    const messages = data.messages.map(m => {
      if (typeof m.id !== 'string' || !/^[0-9a-f-]{36}$/i.test(m.id) || typeof m.conversationId !== 'string' || typeof m.senderId !== 'string' || typeof m.text !== 'string' || m.text.length > 16000 || typeof m.createdAt !== 'string' || !Number.isFinite(Date.parse(m.createdAt))) throw new Error('聊天记录包含无效消息');
      if (m.type === 'image') validateImage(m.image);
      else if (m.image || (m.type && m.type !== 'text')) throw new Error('导入图片类型无效');
      return { id: m.id, conversationId: m.conversationId, senderId: m.senderId, text: m.text, createdAt: m.createdAt, type: m.type || 'text', ...(m.type === 'image' ? { image: m.image } : {}), status: 'received' };
    });
    await this.store.importMessages(messages);
    if (this.selectedId) await this.select(this.selectedId);
  }
  async clearHistory() {
    if (this.busy || this.polling || this.imageLoads.size) throw new Error('请等待当前收发和图片加载完成后清理');
    await this.store.clearMessages(); await this.store.clearImages();
    for (const url of this.imageUrls.values()) URL.revokeObjectURL(url);
    this.imageUrls.clear(); this.messages = []; this.unread = {}; await this.store.setMeta('unread', {}); this.changed();
  }
}
