export class FriendService {
  constructor({ request, onChange = () => {} }) {
    this.api = request; this.onChange = onChange; this.ready = false; this.busy = false; this.error = '';
    this.friends = []; this.incoming = []; this.outgoing = [];
  }
  changed() { this.onChange(); }
  clearError() { this.error = ''; this.changed(); }
  async init() { if (!this.ready) await this.refresh(); }
  async refresh() {
    try {
      const [friends, requests] = await Promise.all([this.api('GET', '/friends'), this.api('GET', '/friend-requests')]);
      this.friends = friends.friends; this.incoming = requests.incoming; this.outgoing = requests.outgoing; this.ready = true;
    } catch (error) { this.error = error.message; throw error; }
    finally { this.changed(); }
  }
  async search(q) {
    if (!q.trim()) return [];
    return (await this.api('GET', '/users?q=' + encodeURIComponent(q.trim()))).users;
  }
  async mutate(method, path, body) {
    if (this.busy) throw new Error('正在处理上一项操作');
    this.busy = true; this.error = ''; this.changed();
    try { const result = await this.api(method, path, body); await this.refresh(); return result; }
    catch (error) { this.error = error.message; throw error; }
    finally { this.busy = false; this.changed(); }
  }
  request(userId) { return this.mutate('POST', '/friend-requests', { userId: String(userId) }); }
  act(id, action) {
    if (!['accept', 'reject', 'cancel'].includes(action)) return Promise.reject(new Error('无效的好友申请操作'));
    return this.mutate('POST', `/friend-requests/${encodeURIComponent(id)}/action`, { action });
  }
  remove(userId) { return this.mutate('DELETE', `/friends/${encodeURIComponent(userId)}`); }
  async code(userId) { return (await this.api('GET', `/users/${encodeURIComponent(userId)}/friend-code`)).code; }
}

export function parseFriendCode(payload, expectedServer) {
  if (typeof payload !== 'string' || payload.length > 2048) throw new Error('无效的好友二维码');
  const code = JSON.parse(payload);
  if (code.type !== 'xn-chat/friend' || code.version !== 1 || typeof code.server !== 'string' || !/^[A-Za-z0-9_-]{43}$/.test(code.token)) throw new Error('不是受支持的好友二维码');
  const url = new URL(code.server);
  if (!['https:', 'http:'].includes(url.protocol) || url.username || url.password || url.search || url.hash) throw new Error('二维码站点地址无效');
  if (expectedServer && code.server.replace(/\/$/, '') !== expectedServer.replace(/\/$/, '')) throw new Error('该二维码属于其他论坛，请在对应站点登录');
  return code;
}
