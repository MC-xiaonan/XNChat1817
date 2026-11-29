# MC-xiaonan / XNChat1817 发布说明

仓库：https://github.com/MC-xiaonan/XNChat1817
Composer 包：mc-xiaonan/xnchat1817
作者：MC-xiaonan
目标：Flarum1.8.17，PHP8.1+。开发测试版，未实际安装验收。

1. GitHub 新建公开仓库 XNChat1817，不自动添加 README 或 License。
2. 将本目录的插件文件直接放到仓库根目录，不要再套 FlarumXNChat-1.8.17 文件夹。
3. 必须包含 composer.json、extend.php、src、migrations、locale、less、js/dist、构建源码和 package-lock.json。
4. 不要上传 node_modules、vendor、.npm-cache、reference、tools、build。original-2.1-sha256.json 与 scripts/verify-original.mjs 是历史审计辅助，不用于服务器安装；发布更名后原版也有明确的发布修改，不再宣称与旧哈希一致。
5. 上传后先在隔离测试论坛使用（默认分支main）：

```sh
composer config repositories.xnchat1817 vcs https://github.com/MC-xiaonan/XNChat1817
composer require "mc-xiaonan/xnchat1817:dev-main"
```

6. 后台启用，执行 php flarum migrate 和 php flarum cache:clear，配置每分钟 php flarum schedule:run。测试清单见 README。
7. 通过实机验收后创建 v0.1.0-beta.1 标签，发布为预发行版。不要手工添加 Composer version。
8. 在 https://packagist.org/ 用 GitHub 登录，Submit 仓库 URL 并按提示配置自动同步。提交成功且版本同步后，才可以：

```sh
composer require "mc-xiaonan/xnchat1817:^0.1@beta"
```

此版本按用户请求发布到独立XNChat1817公开仓库；Packagist提交与版本标签需另行完成。不要同时安装21、18和1817版本。包名调整使扩展 ID 成为mc-xiaonan-xnchat1817，旧xn/chat安装的迁移记录不自动转移；若已有旧版数据，应在测试站规划迁移，不直接切换。
