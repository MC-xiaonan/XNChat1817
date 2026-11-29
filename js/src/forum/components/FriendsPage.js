import Page from 'flarum/common/components/Page';
import LogInModal from 'flarum/forum/components/LogInModal';
import app from 'flarum/forum/app';
import m from 'mithril';
import { getFriends, getChat, peekChat } from '../runtime';

const icon = (name) => m('i', { className: `fas fa-${name}`, 'aria-hidden': 'true' });
const sameId = (left, right) => String(left) === String(right);

export default class FriendsPage extends Page {
  oninit(vnode) {
    super.oninit(vnode);
    this.alive = true;
    this.pending = false;
    this.initializing = false;
    this.localError = '';
    this.notice = '';
    this.query = '';
    this.results = [];
    this.searching = false;
    this.searched = false;
    this.searchError = '';
    this.searchVersion = 0;
    this.friends = null;
    try { this.friends = app.session?.user ? getFriends() : null; } catch (error) { this.localError = this.errorText(error); }
    if (this.friends) this.load(false);
  }

  oncreate(vnode) {
    super.oncreate(vnode);
    app.setTitle('好友');
  }

  onremove(vnode) {
    this.alive = false;
    clearTimeout(this.searchTimer);
    this.searchVersion++;
    if (super.onremove) super.onremove(vnode);
  }

  errorText(error, fallback = '操作未完成，请稍后重试。') {
    const message = typeof error === 'string' ? error : error && error.message;
    return typeof message === 'string' && message.trim() ? message.trim().slice(0, 300) : fallback;
  }

  redraw() {
    if (this.alive) m.redraw();
  }

  async load(refresh) {
    if (this.pending || this.initializing) return;
    this.initializing = true;
    this.localError = '';
    this.notice = '';
    this.friends.clearError();
    try {
      if (refresh && this.friends.ready) await this.friends.refresh();
      else await this.friends.init();
    } catch (error) {
      this.localError = this.errorText(error, '好友列表加载失败，请点击刷新重试。');
    } finally {
      this.initializing = false;
      this.redraw();
    }
  }

  async run(action, notice) {
    if (this.disabled()) return;
    this.pending = true;
    this.localError = '';
    this.notice = '';
    this.friends.clearError();
    try {
      await action();
      if (this.alive) this.notice = notice || '';
    } catch (error) {
      this.localError = this.errorText(error);
    } finally {
      this.pending = false;
      this.redraw();
    }
  }

  disabled() {
    return this.pending || this.initializing || !this.friends || !this.friends.ready || this.friends.busy;
  }

  list(name) {
    return this.friends && Array.isArray(this.friends[name]) ? this.friends[name] : [];
  }

  name(user) {
    return user && user.displayName ? String(user.displayName) : '用户';
  }

  avatar(user) {
    const name = this.name(user);
    return m('span.XNF-avatar', { 'aria-hidden': 'true' }, [
      m('span', name.trim().slice(0, 1).toUpperCase() || '人'),
      user && user.avatarUrl ? m('img', {
        src: user.avatarUrl, alt: '', loading: 'lazy',
        onerror: (event) => { event.currentTarget.hidden = true; },
      }) : null,
    ]);
  }

  button(label, action, options = {}) {
    return m('button.Button', { type: 'button', onclick: action, disabled: this.disabled(), ...options }, label);
  }

  updateSearch(value) {
    this.query = value;
    clearTimeout(this.searchTimer);
    const version = ++this.searchVersion;
    this.results = [];
    this.searchError = '';
    this.searched = false;
    this.searching = Boolean(value.trim());
    if (value.trim()) this.searchTimer = setTimeout(() => this.search(value.trim(), version), 350);
  }

  async search(query, version) {
    try {
      const users = await this.friends.search(query);
      if (!this.alive || version !== this.searchVersion) return;
      const ownId = app.session?.user && app.session?.user.id();
      const seen = new Set();
      this.results = (Array.isArray(users) ? users : []).filter((user) => {
        if (!user || user.id == null || sameId(user.id, ownId) || seen.has(String(user.id))) return false;
        seen.add(String(user.id));
        return true;
      });
      this.searched = true;
    } catch (error) {
      if (!this.alive || version !== this.searchVersion) return;
      this.searchError = this.errorText(error, '搜索失败，请重试。');
    } finally {
      if (this.alive && version === this.searchVersion) {
        this.searching = false;
        this.redraw();
      }
    }
  }

  retrySearch() {
    clearTimeout(this.searchTimer);
    const query = this.query.trim();
    if (!query) return;
    this.searchError = '';
    this.searching = true;
    this.search(query, ++this.searchVersion);
  }

  request(user) {
    if (this.disabled() || !window.confirm(`向「${this.name(user)}」发送好友申请？`)) return;
    this.run(() => this.friends.request(user.id), '好友申请已发送，等待对方确认。');
  }

  remove(user) {
    if (this.disabled() || !window.confirm(`确定移除好友「${this.name(user)}」？`)) return;
    this.run(() => this.friends.remove(user.id), '已移除好友。');
  }

  openChat(user) {
    this.run(async () => {
      const chat = getChat();
      await chat.init();
      if (!this.alive) return;
      await chat.create({ type: 'direct', memberIds: [user.id], title: '' });
      if (this.alive) m.route.set(app.route('xnChat'));
    });
  }

  async login() {
    if (this.loginPending) return;
    this.loginPending = true;
    this.localError = '';
    try {
      if (this.alive) app.modal?.show?.(LogInModal);
    } catch (error) {
      this.localError = this.errorText(error, '登录窗口打开失败，请刷新页面重试。');
    } finally {
      this.loginPending = false;
      this.redraw();
    }
  }

  empty(title, detail, symbol = 'user-friends') {
    return m('div.XNF-empty', [icon(symbol), m('strong', title), m('p', detail)]);
  }

  searchAction(user) {
    if (this.list('friends').some((friend) => sameId(friend.id, user.id))) {
      return m('span.XNF-status', [icon('check'), ' 已是好友']);
    }
    if (this.list('outgoing').some((request) => request.toUser && sameId(request.toUser.id, user.id))) {
      return m('span.XNF-status', '已发送申请');
    }
    if (this.list('incoming').some((request) => request.fromUser && sameId(request.fromUser.id, user.id))) {
      return m('span.XNF-status', '待你确认');
    }
    return this.button('添加好友', () => this.request(user), { className: 'Button Button--primary' });
  }

  renderSearch() {
    return m('section.XNF-panel', { 'aria-labelledby': 'xnf-search-title' }, [
      m('div.XNF-panelHeading', [m('h2#xnf-search-title', '寻找新朋友'), icon('user-plus')]),
      m('label.XNF-label', { for: 'xnf-user-search' }, '搜索用户'),
      m('div.XNF-search', [icon('search'), m('input#xnf-user-search.FormControl', {
        type: 'search', placeholder: '输入用户名，搜索并添加好友', value: this.query,
        maxlength: 100, autocomplete: 'off', disabled: !this.friends.ready,
        oninput: (event) => this.updateSearch(event.target.value),
        onkeydown: (event) => { if (event.key === 'Enter') { event.preventDefault(); this.retrySearch(); } },
        'aria-describedby': 'xnf-search-help', 'aria-controls': 'xnf-search-results',
      })]),
      m('p#xnf-search-help.XNF-help', '二维码可在个人主页展示，扫码添加仅在 App 中使用；网页可搜索添加。'),
      m('div#xnf-search-results', { 'aria-busy': this.searching }, [
        this.searching ? m('p.XNF-help', { role: 'status' }, [icon('spinner fa-spin'), ' 正在搜索…']) : null,
        this.searchError ? m('div.XNF-searchError', { role: 'alert' }, [m('p', this.searchError), this.button('重试搜索', () => this.retrySearch())]) : null,
        !this.searching && !this.searchError && this.searched && !this.results.length
          ? this.empty('没有找到用户', '试试其他关键词。', 'search') : null,
        !this.searching && !this.searchError && this.results.length ? m('ul.XNF-list', this.results.map((user) => m('li.XNF-row', { key: user.id }, [
          this.avatar(user), m('div.XNF-person', m('strong', this.name(user))), m('div.XNF-actions', this.searchAction(user)),
        ]))) : null,
      ]),
    ]);
  }

  renderRequests() {
    const incoming = this.list('incoming');
    const outgoing = this.list('outgoing');
    return m('section.XNF-panel', { 'aria-labelledby': 'xnf-requests-title' }, [
      m('div.XNF-panelHeading', [m('h2#xnf-requests-title', '好友申请'), m('span.XNF-count', incoming.length + outgoing.length)]),
      m('h3.XNF-subheading', ['收到的申请', m('span.XNF-count', incoming.length)]),
      incoming.length ? m('ul.XNF-list', incoming.map((request) => m('li.XNF-row', { key: request.id }, [
        this.avatar(request.fromUser), m('div.XNF-person', [m('strong', this.name(request.fromUser)), m('span.XNF-help', '希望添加你为好友')]),
        m('div.XNF-actions', [
          this.button('接受', () => this.run(() => this.friends.act(request.id, 'accept'), '已接受好友申请。'), { className: 'Button Button--primary', 'aria-label': `接受${this.name(request.fromUser)}的好友申请` }),
          this.button('拒绝', () => this.run(() => this.friends.act(request.id, 'reject'), '已拒绝好友申请。'), { 'aria-label': `拒绝${this.name(request.fromUser)}的好友申请` }),
        ]),
      ]))) : m('p.XNF-help', '暂无待处理的申请。'),
      m('h3.XNF-subheading.XNF-subheading--separated', ['已发送的申请', m('span.XNF-count', outgoing.length)]),
      outgoing.length ? m('ul.XNF-list', outgoing.map((request) => m('li.XNF-row', { key: request.id }, [
        this.avatar(request.toUser), m('div.XNF-person', [m('strong', this.name(request.toUser)), m('span.XNF-help', '等待对方确认')]),
        m('div.XNF-actions', this.button('取消申请', () => this.run(() => this.friends.act(request.id, 'cancel'), '已取消好友申请。'), { 'aria-label': `取消发给${this.name(request.toUser)}的好友申请` })),
      ]))) : m('p.XNF-help', '暂无等待确认的申请。'),
    ]);
  }

  view() {
    const chat = peekChat();
    if (!app.session?.user || (this.friends && (!chat || this.friends.userId !== chat.userId))) this.friends = null;
    const friends = this.list('friends');
    const error = this.localError || (this.friends && this.friends.error);
    return m('div.FriendsPage', m('div.container.XNF-container', [
      m('header.XNF-header', [
        m('div', [m('div.XNF-eyebrow', 'CONTACTS'), m('h1', ['好友', this.friends ? m('span.XNF-count', friends.length) : null]), m('p', '连接熟悉的人，让每一次交流更近一步。')]),
        this.friends ? this.button([icon('sync-alt'), ' 刷新'], () => this.load(true), { disabled: this.pending || this.initializing || this.friends.busy, 'aria-label': '刷新好友与申请列表' }) : null,
      ]),
      error ? m('div.XNF-alert', { role: 'alert' }, [
        m('span', this.errorText(error)),
        m('button.Button.Button--link', { type: 'button', 'aria-label': '关闭错误提示', onclick: () => { this.localError = ''; if (this.friends) this.friends.clearError(); } }, icon('times')),
      ]) : null,
      this.notice ? m('p.XNF-notice', { role: 'status' }, [icon('check-circle'), ' ', this.notice]) : null,
      !this.friends ? m('section.XNF-panel.XNF-guest', [
        this.empty('登录后管理好友', '搜索用户、处理好友申请，并与好友开始私聊。'),
        m('button.Button.Button--primary', { type: 'button', disabled: this.loginPending, onclick: () => this.login() }, this.loginPending ? '正在打开…' : '登录'),
      ]) : [
        this.initializing ? m('p.XNF-loading', { role: 'status' }, [icon('spinner fa-spin'), ' 正在加载好友…']) : null,
        !this.initializing && !this.friends.ready ? m('section.XNF-panel', [this.empty('暂时无法加载好友', '点击上方刷新按钮重试。', 'exclamation-circle')]) : null,
        this.friends.ready ? m('div.XNF-grid', [
          m('section.XNF-panel.XNF-friends', { 'aria-labelledby': 'xnf-friends-title', 'aria-busy': this.initializing || this.pending }, [
            m('div.XNF-panelHeading', [m('h2#xnf-friends-title', '我的好友'), m('span.XNF-count', friends.length)]),
            friends.length ? m('ul.XNF-list', friends.map((user) => m('li.XNF-row', { key: user.id }, [
              this.avatar(user), m('div.XNF-person', [m('strong', this.name(user)), m('span.XNF-help', '已成为好友')]),
              m('div.XNF-actions', [
                this.button([icon('comment'), ' 私聊'], () => this.openChat(user), { className: 'Button Button--primary', 'aria-label': `与${this.name(user)}私聊` }),
                this.button('移除', () => this.remove(user), { className: 'Button XNF-remove', 'aria-label': `移除好友${this.name(user)}` }),
              ]),
            ]))) : this.empty('还没有好友', '在右侧搜索用户，发送你的第一份好友申请。'),
          ]),
          m('aside.XNF-sidebar', [this.renderSearch(), this.renderRequests()]),
        ]) : null,
      ],
    ]));
  }
}
