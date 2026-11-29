import Modal from 'flarum/common/components/Modal';
import m from 'mithril';
import QRCode from 'qrcode';
import { getFriends } from '../runtime';

export default class FriendCodeModal extends Modal {
  oninit(vnode) {
    super.oninit(vnode); this.loading = true; this.error = ''; this.image = ''; this.code = null; this.alive = true;
    this.load();
  }
  className() { return 'FriendCodeModal Modal--small'; }
  title() { return '扫码加好友'; }
  async load() {
    this.loading = true; this.error = '';
    try {
      const code = await getFriends().code(this.attrs.user.id());
      // Generate entirely locally: do not disclose profile tokens to a QR image service.
      const image = await QRCode.toDataURL(code.payload, { errorCorrectionLevel: 'M', width: 320, margin: 4, color: { dark: '#14241b', light: '#ffffff' } });
      if (this.alive) { this.code = code; this.image = image; }
    } catch (error) { if (this.alive) this.error = error.message; }
    finally { if (this.alive) { this.loading = false; m.redraw(); } }
  }
  content() {
    return m('div.Modal-body.XNC-friendCode', [
      m('p.XNC-friendCodeName', this.attrs.user.displayName()),
      this.loading ? m('p', { role: 'status' }, '正在生成好友二维码…') : null,
      this.error ? m('div', { role: 'alert' }, [m('p', this.error), m('button.Button', { type: 'button', onclick: () => this.load() }, '重试')]) : null,
      this.image ? m('img.XNC-friendCodeImage', { src: this.image, width: 320, height: 320, alt: `${this.attrs.user.displayName()} 的好友二维码，请使用 XN Chat App 扫描` }) : null,
      m('p', '请使用接入本站的 App 扫码，登录并发送好友申请。扫码不会自动成为好友。'),
      m('p.XNC-friendCodeHint', '电脑网页可在“好友”中搜索添加；网页端不提供扫码入口。'),
      this.code ? m('p.XNC-friendCodeExpiry', `有效期至 ${new Date(this.code.expiresAt).toLocaleString('zh-CN')}，请勿用于登录。`) : null
    ]);
  }
  onremove(vnode) { this.alive = false; if (super.onremove) super.onremove(vnode); }
}
