import app from 'flarum/forum/app';
import LogInModal from 'flarum/forum/components/LogInModal';
import { extend } from 'flarum/common/extend';
import HeaderSecondary from 'flarum/forum/components/HeaderSecondary';
import IndexPage from 'flarum/forum/components/IndexPage';
import LinkButton from 'flarum/common/components/LinkButton';
import m from 'mithril';
import ChatPage from './components/ChatPage.js';
import { peekChat, configureRealtimePanel, stopRuntime } from './runtime.js';
import CallPanel from './components/CallPanel.js';
import FriendsPage from './components/FriendsPage.js';
import FriendCodeModal from './components/FriendCodeModal.js';
import UserCard from 'flarum/forum/components/UserCard';
import Button from 'flarum/common/components/Button';

app.initializers.add('mc-xiaonan-xnchat1817', () => {
  app.routes.xnChat = { path: '/chat', component: ChatPage };
  app.routes.xnFriends = { path: '/chat/friends', component: FriendsPage };
  const qrButton = user => m(Button, {
    className: 'Button XNC-profileQR', icon: 'fas fa-qrcode',
    onclick: () => app.session?.user
      ? app.modal?.show?.(FriendCodeModal, { user })
      : app.modal?.show?.(LogInModal)
  }, '扫码加好友');
  if (typeof UserCard.prototype.infoItems === 'function') {
    extend(UserCard.prototype, 'infoItems', function (items) {
      if (this.attrs.user) items.add('xnFriendQr', qrButton(this.attrs.user), 100);
    });
  }
  // Verified against the exact 1.8.17 UserCard.infoItems extension point.
  const addEntry = items => {
    if (!app.session?.user) return;
    items.add('xnFriends', m(LinkButton, { href: app.route('xnFriends'), icon: 'fas fa-user-friends', className: 'Button Button--link' }, '好友'), 14);
    let unread = 0;
    try { unread = Object.values(peekChat()?.unread || {}).reduce((n, count) => n + count, 0); } catch (_) { /* not initialized */ }
    items.add('xnChat', m(LinkButton, { href: app.route('xnChat'), icon: 'fas fa-comment-dots', className: 'Button Button--link XNChat-entry' }, [
      '聊天', unread > 0 ? m('span.XNChat-entryBadge', { 'aria-label': `${unread} 条未读消息` }, unread > 99 ? '99+' : unread) : null
    ]), 15);
  };
  extend(HeaderSecondary.prototype, 'items', addEntry);
  extend(IndexPage.prototype, 'navItems', addEntry);
  // No root or network work during core boot (session is constructed afterwards).
  configureRealtimePanel(() => {
    if (!document.body || typeof m.mount !== 'function') throw new Error('通话界面尚未就绪');
    const root = document.createElement('div');
    root.className = 'XNC-callRoot'; document.body.appendChild(root);
    try { m.mount(root, CallPanel); }
    catch (error) { root.remove(); throw error; }
    return () => { m.mount(root, null); root.remove(); };
  });
  window.addEventListener('pagehide', stopRuntime);
});
