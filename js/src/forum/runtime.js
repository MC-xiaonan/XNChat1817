import app from 'flarum/forum/app';
import m from 'mithril';
import { ChatService } from '../common/ChatService.js';
import { CallManager } from '../common/CallManager.js';
import { FriendService } from '../common/FriendService.js';
let friendService;
let instance;
let calls;
let owner;
let panel;
let mountPanel = () => {};
export function configureRealtimePanel(mount) { mountPanel = mount; }
export function stopRuntime() {
  calls?.stop(); instance?.stop();
  calls = null; instance = null; friendService = null; owner = null;
  if (panel) {
    const remove = panel; panel = null;
    // Session changes may be discovered inside this root's own view. Unmount
    // after the render finishes, not recursively inside Mithril's render lock.
    Promise.resolve().then(remove).catch(() => {});
  }
}
function currentUserId() { return app.session?.user?.id?.() == null ? null : String(app.session.user.id()); }
function syncSession() {
  const id = currentUserId();
  if (owner && owner !== id) stopRuntime();
  return id;
}
export function peekChat() { syncSession(); return instance; }
export function peekCalls() { syncSession(); return calls; }
export function getChat() {
  const userId = syncSession();
  if (!userId) throw new Error('请先登录后使用聊天');
  if (!instance) {
    const apiUrl = app.forum?.attribute?.('apiUrl');
    if (!apiUrl || typeof app.request !== 'function') throw new Error('聊天 API 尚未就绪，请刷新页面重试');
    owner = userId;
    instance = new ChatService({
      userId, scope: `${apiUrl}:${userId}`,
      isAuthenticated: () => currentUserId() === userId,
      onChange: () => { syncSession(); m.redraw(); },
      request: async (method, path, body) => {
        if (currentUserId() !== userId) { stopRuntime(); throw new Error('登录状态已改变，请重新打开聊天'); }
        try {
          const response = await app.request({ method, url: `${apiUrl}/xn-chat/v1${path}`, body });
          if (currentUserId() !== userId) { stopRuntime(); throw new Error('登录状态已改变，请重新打开聊天'); }
          return response;
        } catch (error) {
          const message = error?.response?.error?.message || error?.response?.errors?.[0]?.detail || error?.message || '网络请求失败，请稍后重试';
          throw new Error(message);
        }
      }
    });
  }
  return instance;
}
export function getCalls() {
  const chat = getChat();
  if (!calls || calls.chat !== chat) {
    calls?.stop();
    calls = new CallManager({ chat, request: chat.request,
      onChange: () => m.redraw(),
      isAuthenticated: () => currentUserId() === chat.userId
    });
  }
  return calls;
}
// Opening chat is the explicit opt-in. Ordinary forum rendering never initializes
// crypto, IndexedDB, devices, inbox or call polling. No background startup retry.
export async function enableRealtime() {
  const chat = getChat();
  await chat.init();
  if (peekChat() !== chat) throw new Error('登录状态已改变，请重新打开聊天');
  if (!panel) panel = mountPanel() || null;
  await getCalls().enable();
  return chat;
}
export function getFriends() {
  const chat = getChat();
  if (!friendService) {
    friendService = new FriendService({ request: chat.request, onChange: () => m.redraw() });
    friendService.userId = chat.userId;
  }
  return friendService;
}
