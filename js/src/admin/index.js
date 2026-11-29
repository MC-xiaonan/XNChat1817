import app from 'flarum/admin/app';
app.initializers.add('mc-xiaonan-xnchat1817', () => {
  app.extensionData.for('mc-xiaonan-xnchat1817').registerPermission({
    icon: 'fas fa-comment-dots', label: '使用私聊和群聊', permission: 'xnChat.use'
  }, 'start');
});
